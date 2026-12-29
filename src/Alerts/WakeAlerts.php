<?php

declare(strict_types=1);

namespace Dashboard\Alerts;

use Dashboard\DB\Database;
use Dashboard\Notification\NotificationService;
use Dashboard\WakeHub\WakeHubException;
use Dashboard\WakeHub\WakeHubSensors;
use Dashboard\WakeHub\WakeHubService;
use Dashboard\WakeHub\WakeHubSettings;

/**
 * Passes Wake Hub's own temperature alerts on as notifications. Wake Hub owns the limits and decides
 * when one is over. It has no login on its webhook and never tries twice, so this asks instead.
 */
final class WakeAlerts
{
    public const LEVELS = ['off', 'notify', 'popup'];

    /** Besides the phone, and whether it goes there until someone picks. */
    private const CHANNELS = ['web' => true, 'pod' => false];

    /** What Wake Hub calls it => [words after the probe's name, whether the phone notifies or pops up] */
    private const KINDS = ['high' => ['is too warm', 'popup'], 'low' => ['is too cold', 'notify'], 'stale' => ['stopped reporting', 'notify']];

    private const HUB = ['hub|offline' => 'notify', 'hub|disk' => 'notify'];

    private const LOCK = 0x4c41;

    public function __construct(
        private readonly Database $db,
        private readonly WakeHubService $wake,
        private readonly NotificationService $notifications,
    ) {}

    public static function fromDatabase(Database $db): self
    {
        return new self($db, WakeHubService::fromDatabase($db), new NotificationService($db));
    }

    /**
     * Read Wake Hub once, for everyone who has one or for one person.
     *
     * @return array{hubs: int, fired: int, cleared: int, unread: int, busy: bool}
     */
    public function run(?int $onlyUserId = null, ?int $now = null): array
    {
        $now ??= time();
        $out = ['hubs' => 0, 'fired' => 0, 'cleared' => 0, 'unread' => 0, 'busy' => false];
        if (!self::truthy($this->db->fetchScalar('SELECT pg_try_advisory_lock(?, 1)', [self::LOCK]))) {
            return ['busy' => true] + $out;
        }
        try {
            $settings = new WakeHubSettings($this->db);
            foreach ($this->db->fetchAll('SELECT id FROM users WHERE ?::bigint = 0 OR id = ?::bigint ORDER BY id', [$onlyUserId ?? 0, $onlyUserId ?? 0]) as $user) {
                $userId = (int) $user['id'];
                $credentials = $settings->credentials($userId);
                if ($credentials === null) {
                    continue;
                }
                $out['hubs']++;
                $this->db->execute('INSERT INTO wake_watch (user_id) VALUES (?) ON CONFLICT (user_id) DO NOTHING', [$userId]);
                try {
                    $seen = $this->wake->watch($userId);
                } catch (WakeHubException) {
                    $this->away($userId, $now);
                    $out['unread']++;
                    continue;
                }
                [$fired, $cleared] = $this->db->transaction(fn (): array => $this->take($userId, hash('sha256', $credentials['base_url']), $seen));
                $out['fired'] += $fired;
                $out['cleared'] += $cleared;
            }
        } finally {
            $this->db->fetchScalar('SELECT pg_advisory_unlock(?, 1)', [self::LOCK]);
        }

        return $out;
    }

    /**
     * Every choice about Wake Hub's alerts, as it stands.
     *
     * @return list<array{key: string, group: string, label: string, detail: string, level: string, levels: list<string>, web: bool, pod: bool, active: bool}>
     */
    public function choices(int $userId): array
    {
        $row = $this->row($userId);
        if ($row === null || (new WakeHubSettings($this->db))->credentials($userId) === null) {
            return [];
        }
        $chosen = self::chosen($row);
        $open = [];
        foreach ($this->db->fetchAll('SELECT plug_id, sensor_key, kind FROM wake_alerts WHERE user_id = ?', [$userId]) as $one) {
            $open['plug:' . $one['plug_id'] . '|' . $one['sensor_key'] . '|' . $one['kind']] = true;
        }
        $out = [];
        foreach (self::json($row['probes']) as $probe) {
            foreach (self::KINDS as $kind => [$words]) {
                $key = $probe['key'] . '|' . $kind;
                $limit = $kind === 'stale' ? null : ($probe[$kind] ?? null);
                // Without a limit in Wake Hub it cannot happen.
                if ($kind !== 'stale' && $limit === null && !isset($open[$key])) {
                    continue;
                }
                $out[] = [
                    'key' => 'wake:' . $key,
                    'group' => 'Wake Hub probes',
                    'label' => $probe['name'] . ' ' . $words,
                    'detail' => match (true) {
                        $limit !== null => ($kind === 'high' ? 'Over ' : 'Under ') . self::degrees((float) $limit, $probe['show']),
                        $kind === 'stale' && $probe['high'] === null && $probe['low'] === null => 'No temperature limit is set for it in Wake Hub',
                        default => '',
                    },
                    'level' => self::level($chosen, $key),
                    'levels' => self::LEVELS,
                    'web' => self::goes($chosen, $key, 'web'),
                    'pod' => self::goes($chosen, $key, 'pod'),
                    'active' => isset($open[$key]),
                ];
            }
        }
        foreach (['hub|offline' => ['Wake Hub stops answering', 'After 30 minutes, when it has probes', 'blind_told'], 'hub|disk' => ['Wake Hub\'s disk is full', 'It pauses its temperature alerts then', 'paused_told']] as $key => [$label, $detail, $flag]) {
            $out[] = [
                'key' => 'wake:' . $key, 'group' => 'Wake Hub itself', 'label' => $label, 'detail' => $detail,
                'level' => self::level($chosen, $key), 'levels' => self::LEVELS,
                'web' => self::goes($chosen, $key, 'web'), 'pod' => self::goes($chosen, $key, 'pod'), 'active' => self::truthy($row[$flag]),
            ];
        }

        return $out;
    }

    /**
     * @param string $key a key from choices() without its wake:
     * @param array{level?: string, web?: bool, pod?: bool} $set
     */
    public function choose(int $userId, string $key, array $set): void
    {
        if (isset($set['level'])) {
            $this->db->execute(
                'UPDATE wake_watch SET choices = choices || jsonb_build_object(?::text, ?::text) WHERE user_id = ?',
                [$key, $set['level'], $userId]
            );
        }
        $channels = array_intersect_key($set, self::CHANNELS);
        if ($channels !== []) {
            $this->db->execute(
                "UPDATE wake_watch SET channels = channels || jsonb_build_object(?::text, COALESCE(channels -> ?::text, '{}'::jsonb) || ?::jsonb) WHERE user_id = ?",
                [$key, $key, json_encode($channels, JSON_THROW_ON_ERROR), $userId]
            );
        }
    }

    /**
     * @param array{probes: list<array<string, mixed>>, active: ?list<array<string, mixed>>, history: list<array<string, mixed>>, paused: ?bool} $seen
     * @return array{0: int, 1: int} fired and cleared
     */
    private function take(int $userId, string $hub, array $seen): array
    {
        $row = $this->row($userId, true) ?? [];
        $chosen = self::chosen($row);
        $last = $row['last_started'];
        if ($row['hub'] !== $hub) {
            // Another Wake Hub counts its alerts from 1 again.
            $this->db->execute('DELETE FROM wake_alerts WHERE user_id = ?', [$userId]);
            $last = null;
        }
        $this->itself($userId, $row, $chosen, 'blind', false, 'hub|offline', '', '', 'Wake Hub answers again', '');
        if ($seen['paused'] !== null) {
            $this->itself(
                $userId,
                $row,
                $chosen,
                'paused',
                $seen['paused'],
                'hub|disk',
                'Wake Hub\'s disk is full',
                'Its temperature alerts and power logs are paused. Free some space on its server to start them again.',
                'Wake Hub is logging again',
                'Its temperature alerts work again.'
            );
        }

        $probes = [];
        foreach ($seen['probes'] as $probe) {
            $probes[$probe['key']] = $probe;
        }
        $counts = [0, 0];
        if ($seen['active'] !== null) {
            $counts = $this->compare($userId, $chosen, $probes, $seen['active'], $seen['history'], $last);
            $last = max(['', (string) $last, ...array_column($seen['active'], 'started_at'), ...array_column($seen['history'], 'started_at')]);
        }
        $this->db->execute(
            'UPDATE wake_watch SET hub = ?, probes = ?::jsonb, last_started = ?, blind_since = NULL WHERE user_id = ?',
            [$hub, json_encode(array_values($probes), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), $last, $userId]
        );

        return $counts;
    }

    /**
     * @param array{levels: array<string, string>, channels: array<string, array<string, bool>>} $chosen
     * @param array<string, array<string, mixed>> $probes
     * @param list<array<string, mixed>> $active
     * @param list<array<string, mixed>> $history
     * @return array{0: int, 1: int}
     */
    private function compare(int $userId, array $chosen, array $probes, array $active, array $history, ?string $last): array
    {
        $fired = 0;
        $cleared = 0;
        $known = [];
        foreach ($this->db->fetchAll('SELECT * FROM wake_alerts WHERE user_id = ? ORDER BY hub_id', [$userId]) as $one) {
            $known[$one['hub_id'] . '@' . $one['started_at']] = $one;
        }
        $open = [];
        $new = [];
        foreach ($active as $alert) {
            $id = $alert['id'] . '@' . $alert['started_at'];
            $open[$id] = true;
            if (!isset($known[$id])) {
                $new[self::group($alert)][] = $alert;
            }
        }
        foreach ($new as $alerts) {
            $first = $alerts[0];
            $names = $this->names($chosen, $probes, $alerts);
            [$words] = self::KINDS[$first['kind']];
            $note = $this->tell(
                $userId,
                (count($names) === 1 ? $names[0] : $first['plug_name']) . ' ' . $words,
                count($names) > 1 ? implode(', ', $names) . '.' : ($first['kind'] === 'stale' ? 'Wake Hub has no new reading from it.' : self::reading($probes, $first)),
                $this->where($chosen, $alerts)
            );
            foreach ($alerts as $one) {
                $this->db->execute(
                    'INSERT INTO wake_alerts (user_id, hub_id, started_at, plug_id, sensor_key, kind, notification_id) VALUES (?, ?, ?, ?, ?, ?, ?)',
                    [$userId, $one['id'], $one['started_at'], $one['plug_id'], $one['sensor_key'], $one['kind'], $note]
                );
            }
            $fired++;
        }

        // One that came and went between two reads still happened.
        foreach ($history as $alert) {
            $id = $alert['id'] . '@' . $alert['started_at'];
            if ($last === null || $alert['cleared_at'] === null || $alert['started_at'] <= $last || isset($known[$id]) || $alert['kind'] === 'stale') {
                continue;
            }
            $minutes = max(1, (int) round((strtotime($alert['cleared_at']) - strtotime($alert['started_at'])) / 60));
            $this->tell(
                $userId,
                self::name($probes, $alert) . ' ' . str_replace('is ', 'was ', self::KINDS[$alert['kind']][0]),
                'It is over now, after ' . ($minutes === 1 ? '1 minute' : $minutes . ' minutes') . '.',
                $this->where($chosen, [$alert])
            );
            $fired++;
        }

        $over = [];
        $still = [];
        foreach ($known as $id => $one) {
            if (isset($open[$id])) {
                $still[self::group($one)] = true;
            } else {
                $over[self::group($one)][] = $one;
            }
        }
        foreach ($over as $group => $alerts) {
            foreach ($alerts as $one) {
                $this->db->execute('DELETE FROM wake_alerts WHERE user_id = ? AND hub_id = ? AND started_at = ?', [$userId, $one['hub_id'], $one['started_at']]);
            }
            // A Pill that is back brings its probes back together. Wait for the last one.
            if (isset($still[$group])) {
                continue;
            }
            $first = $alerts[0];
            $probe = $probes['plug:' . $first['plug_id'] . '|' . $first['sensor_key']] ?? null;
            // Taking the limit away in Wake Hub, or removing the probe, ends the alert without fixing anything.
            $gone = $probe === null || ($first['kind'] !== 'stale' && $probe[$first['kind']] === null);
            foreach (array_unique(array_filter(array_column($alerts, 'notification_id'))) as $note) {
                $this->notifications->close($userId, (int) $note, $gone ? 'No longer watched.' : 'Back to normal.');
            }
            $cleared++;
            if (!$gone) {
                $names = $this->names($chosen, $probes, $alerts);
                $this->tell(
                    $userId,
                    (count($names) === 1 ? $names[0] : $probe['plug']) . ': back to normal',
                    $first['kind'] === 'stale' ? 'It is reporting again.' : ($probe['value'] === null ? '' : 'Now ' . self::degrees((float) $probe['value'], $probe['show']) . '.'),
                    self::quietly($this->where($chosen, $alerts))
                );
            }
        }

        return [$fired, $cleared];
    }

    /** Wake Hub did not answer. Its alerts cannot arrive, so silence would look like all is well. */
    private function away(int $userId, int $now): void
    {
        $this->db->transaction(function () use ($userId, $now): void {
            $row = $this->row($userId, true) ?? [];
            if (self::json($row['probes']) === []) {
                return;
            }
            $since = $row['blind_since'] === null ? $now : (int) strtotime($row['blind_since'] . ' UTC');
            $this->db->execute('UPDATE wake_watch SET blind_since = ? WHERE user_id = ?', [gmdate('Y-m-d H:i:s', $since), $userId]);
            if ($now - $since >= AlertState::BLIND_AFTER - 60) {
                $this->itself($userId, $row, self::chosen($row), 'blind', true, 'hub|offline', 'Wake Hub is not answering', 'Its temperature alerts cannot arrive until it does.', '', '');
            }
        });
    }

    /**
     * Say once that something about Wake Hub itself is wrong, and once that it is over.
     *
     * @param array<string, mixed> $row
     * @param array{levels: array<string, string>, channels: array<string, array<string, bool>>} $chosen
     * @param 'blind'|'paused' $what
     */
    private function itself(int $userId, array $row, array $chosen, string $what, bool $wrong, string $key, string $title, string $body, string $overTitle, string $overBody): void
    {
        if (self::truthy($row[$what . '_told']) === $wrong) {
            return;
        }
        $where = ['level' => self::level($chosen, $key), 'web' => self::goes($chosen, $key, 'web'), 'pod' => self::goes($chosen, $key, 'pod')];
        $note = null;
        if ($wrong) {
            $note = $this->tell($userId, $title, $body, $where);
        } else {
            if ($row[$what . '_note'] !== null) {
                $this->notifications->close($userId, (int) $row[$what . '_note'], 'It is over.');
            }
            $this->tell($userId, $overTitle, $overBody, self::quietly($where));
        }
        $this->db->execute(
            $what === 'blind'
                ? 'UPDATE wake_watch SET blind_told = ?::int::boolean, blind_note = ? WHERE user_id = ?'
                : 'UPDATE wake_watch SET paused_told = ?::int::boolean, paused_note = ? WHERE user_id = ?',
            [(int) $wrong, $note, $userId]
        );
    }

    /** @param array{level: string, web: bool, pod: bool} $where */
    private function tell(int $userId, string $title, string $body, array $where): int
    {
        return (int) $this->notifications->create(
            $userId,
            mb_substr($title, 0, 160),
            mb_substr($body, 0, 2000),
            '/alerts',
            'alert',
            $where['level'] === 'popup',
            $where['level'] !== 'off',
            $where['web'],
            $where['pod']
        )['id'];
    }

    /** @param array<string, mixed> $alert */
    private static function group(array $alert): string
    {
        // One Pill that goes away silences all its probes at once. That is one thing to say.
        return $alert['kind'] === 'stale' ? 'plug:' . $alert['plug_id'] : 'alert:' . ($alert['hub_id'] ?? $alert['id']) . '@' . $alert['started_at'];
    }

    /**
     * @param array{levels: array<string, string>, channels: array<string, array<string, bool>>} $chosen
     * @param list<array<string, mixed>> $alerts
     * @return array{level: string, web: bool, pod: bool} everywhere any of them goes, as loud as the loudest
     */
    private function where(array $chosen, array $alerts): array
    {
        $out = ['level' => 0, 'web' => false, 'pod' => false];
        foreach (array_map(self::key(...), $alerts) as $key) {
            $out['level'] = max($out['level'], (int) array_search(self::level($chosen, $key), self::LEVELS, true));
            $out['web'] = $out['web'] || self::goes($chosen, $key, 'web');
            $out['pod'] = $out['pod'] || self::goes($chosen, $key, 'pod');
        }

        return ['level' => self::LEVELS[$out['level']], 'web' => $out['web'], 'pod' => $out['pod']];
    }

    /**
     * The probes to name. One that goes nowhere stays out of the text for the others.
     *
     * @param array{levels: array<string, string>, channels: array<string, array<string, bool>>} $chosen
     * @param array<string, array<string, mixed>> $probes
     * @param list<array<string, mixed>> $alerts
     * @return list<string>
     */
    private function names(array $chosen, array $probes, array $alerts): array
    {
        $told = array_filter($alerts, fn (array $one): bool => $this->where($chosen, [$one]) !== ['level' => 'off', 'web' => false, 'pod' => false]);

        return array_values(array_map(static fn (array $one): string => self::name($probes, $one), $told === [] ? $alerts : $told));
    }

    /** @param array<string, mixed> $alert */
    private static function key(array $alert): string
    {
        return 'plug:' . $alert['plug_id'] . '|' . $alert['sensor_key'] . '|' . $alert['kind'];
    }

    /**
     * @param array{level: string, web: bool, pod: bool} $where
     * @return array{level: string, web: bool, pod: bool} the same places, never a pop up
     */
    private static function quietly(array $where): array
    {
        return ['level' => $where['level'] === 'off' ? 'off' : 'notify'] + $where;
    }

    /**
     * @param array<string, mixed> $row
     * @return array{levels: array<string, string>, channels: array<string, array<string, bool>>}
     */
    private static function chosen(array $row): array
    {
        return ['levels' => self::json($row['choices']), 'channels' => self::json($row['channels'])];
    }

    /** @param array{levels: array<string, string>, channels: array<string, array<string, bool>>} $chosen */
    private static function goes(array $chosen, string $key, string $channel): bool
    {
        return (bool) ($chosen['channels'][$key][$channel] ?? self::CHANNELS[$channel]);
    }

    /** @param array{levels: array<string, string>, channels: array<string, array<string, bool>>} $chosen */
    private static function level(array $chosen, string $key): string
    {
        $kind = substr($key, (int) strrpos($key, '|') + 1);

        return in_array($chosen['levels'][$key] ?? null, self::LEVELS, true) ? $chosen['levels'][$key] : (self::HUB[$key] ?? self::KINDS[$kind][1] ?? 'notify');
    }

    /**
     * @param array<string, array<string, mixed>> $probes
     * @param array<string, mixed> $alert
     */
    private static function name(array $probes, array $alert): string
    {
        return $probes['plug:' . $alert['plug_id'] . '|' . $alert['sensor_key']]['name'] ?? trim(($alert['plug_name'] ?? '') . ' ' . $alert['sensor_key']);
    }

    /**
     * @param array<string, array<string, mixed>> $probes
     * @param array<string, mixed> $alert
     */
    private static function reading(array $probes, array $alert): string
    {
        $probe = $probes['plug:' . $alert['plug_id'] . '|' . $alert['sensor_key']] ?? ['show' => '°F'];
        $limit = $probe[$alert['kind']] ?? null;
        $bits = array_filter([
            is_numeric($alert['reading_c']) ? self::degrees((float) $alert['reading_c'], $probe['show']) : '',
            $limit === null ? '' : 'the limit is ' . self::degrees((float) $limit, $probe['show']),
        ]);

        return $bits === [] ? '' : ucfirst(implode(', ', $bits)) . '.';
    }

    private static function degrees(float $celsius, string $unit): string
    {
        return AlertState::amount(round(AlertState::convert($celsius, '°C', $unit), 1), $unit);
    }

    /** @return array<string, mixed>|null */
    private function row(int $userId, bool $lock = false): ?array
    {
        return $this->db->fetchOne('SELECT * FROM wake_watch WHERE user_id = ?' . ($lock ? ' FOR UPDATE' : ''), [$userId]);
    }

    /** @return array<array-key, mixed> */
    private static function json(mixed $value): array
    {
        $read = is_string($value) ? json_decode($value, true) : $value;

        return is_array($read) ? $read : [];
    }

    private static function truthy(mixed $value): bool
    {
        return in_array($value, [true, 1, '1', 't', 'true'], true);
    }
}
