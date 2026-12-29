<?php

declare(strict_types=1);

namespace Dashboard\Alerts;

use Dashboard\DB\Database;
use Dashboard\Home\HomeStates;
use Dashboard\Notification\NotificationService;
use Dashboard\Support\NotFoundException;
use Dashboard\Support\ValidationException;
use Dashboard\WakeHub\WakeHubService;

/**
 * Alert rules: saving them, and checking them. A rule that fires leaves a dashboard notification,
 * and the phone app picks that up on its next read.
 */
final class AlertRules
{
    public const MAX_RULES = 50;

    public const TESTS = ['above', 'below', 'is', 'silent'];

    private const LOCK = 0x4c41;

    public function __construct(
        private readonly Database $db,
        private readonly WakeHubService $wake,
        private readonly NotificationService $notifications,
        private readonly ?HomeStates $home = null,
    ) {}

    public static function fromDatabase(Database $db): self
    {
        return new self($db, WakeHubService::fromDatabase($db), new NotificationService($db), new HomeStates($db));
    }

    /** @return array{alerts: list<array<string, mixed>>, firing: int} */
    public function list(int $userId): array
    {
        $rows = $this->db->fetchAll('SELECT * FROM alert_rules WHERE user_id = ? ORDER BY lower(name), id', [$userId]);
        $alerts = array_map(self::present(...), $rows);

        return ['alerts' => $alerts, 'firing' => count(array_filter($alerts, static fn (array $one): bool => $one['enabled'] && $one['state'] === 'firing'))];
    }

    /** @return array{readings: list<array<string, mixed>>, problems: list<string>} */
    public function catalog(int $userId, bool $host): array
    {
        return $this->readings($userId, $host)->catalog();
    }

    /** @return array{reading: string, answered: bool, value: ?float, text: string} */
    public function readNow(int $userId, string $key, bool $host): array
    {
        $now = $this->readings($userId, $host)->now($key);

        return ['reading' => $key, 'answered' => $now !== null, 'value' => $now['value'] ?? null, 'text' => $now === null ? '' : self::shown($now, $now['unit'])];
    }

    /**
     * @param array<string, mixed> $input
     * @return array{alert: array<string, mixed>}
     */
    public function create(int $userId, array $input, bool $host): array
    {
        if ((int) $this->db->fetchScalar('SELECT COUNT(*) FROM alert_rules WHERE user_id = ?', [$userId]) >= self::MAX_RULES) {
            throw ValidationException::withFields(['alert' => 'There are already ' . self::MAX_RULES . ' alerts. Delete one first.']);
        }
        $rule = $this->clean($userId, $input, null, $host);
        $columns = array_keys($rule);
        $row = $this->db->fetchOne(
            'INSERT INTO alert_rules (user_id, ' . implode(', ', $columns) . ') VALUES (?' . str_repeat(', ?', count($columns)) . ') RETURNING *',
            [$userId, ...array_values($rule)]
        );

        return ['alert' => self::present($row ?? [])];
    }

    /**
     * @param array<string, mixed> $input
     * @return array{alert: array<string, mixed>}
     */
    public function update(int $userId, int $id, array $input, bool $host): array
    {
        $old = $this->find($userId, $id);
        $rule = $this->clean($userId, $input, $old, $host);
        // A rule about something else, or turned back on, starts over. A new name does not.
        $restart = false;
        foreach (['reading', 'test', 'threshold', 'want', 'unit', 'for_minutes', 'enabled'] as $key) {
            $was = $key === 'enabled' ? (int) self::truthy($old[$key]) : $old[$key];
            $restart = $restart || (string) $was !== (string) $rule[$key];
        }
        $sets = implode(', ', array_map(static fn (string $column): string => $column . ' = ?', array_keys($rule)));
        if ($restart) {
            $sets .= ", state = 'new', since = NULL, ok_checks = 0, blind_since = NULL, blind_told = false, last_value = NULL, last_text = NULL, checked_at = NULL, notified_at = NULL, notification_id = NULL";
        }
        $row = $this->db->fetchOne(
            'UPDATE alert_rules SET ' . $sets . ", updated_at = (now() AT TIME ZONE 'UTC') WHERE id = ? AND user_id = ? RETURNING *",
            [...array_values($rule), $id, $userId]
        );
        if ($restart && $old['notification_id'] !== null) {
            $this->notifications->markRead($userId, (int) $old['notification_id']);
        }

        return ['alert' => self::present($row ?? [])];
    }

    /** @return array{ok: true, id: int} */
    public function delete(int $userId, int $id, bool $confirm): array
    {
        $old = $this->find($userId, $id);
        if (!$confirm) {
            throw ValidationException::withFields(['confirm' => 'Deleting an alert needs confirm set to true.']);
        }
        if ($old['notification_id'] !== null) {
            $this->notifications->markRead($userId, (int) $old['notification_id']);
        }
        $this->db->execute('DELETE FROM alert_rules WHERE id = ? AND user_id = ?', [$id, $userId]);

        return ['ok' => true, 'id' => $id];
    }

    /**
     * Check every rule that is on, for everyone or for one person.
     *
     * @return array{checked: int, fired: int, cleared: int, unread: int, busy: bool}
     */
    public function run(?int $onlyUserId = null, ?int $now = null): array
    {
        $now ??= time();
        $out = ['checked' => 0, 'fired' => 0, 'cleared' => 0, 'unread' => 0, 'busy' => false];
        // Two checks at once would send the same alert twice.
        if (!self::truthy($this->db->fetchScalar('SELECT pg_try_advisory_lock(?, 0)', [self::LOCK]))) {
            return ['busy' => true] + $out;
        }
        try {
            $rows = $this->db->fetchAll(
                'SELECT r.*, u.is_admin FROM alert_rules r JOIN users u ON u.id = r.user_id
                 WHERE r.enabled AND (?::bigint = 0 OR r.user_id = ?::bigint) ORDER BY r.user_id, r.id',
                [$onlyUserId ?? 0, $onlyUserId ?? 0]
            );
            $readings = [];
            $blind = [];
            foreach ($rows as $row) {
                $userId = (int) $row['user_id'];
                $readings[$userId] ??= $this->readings($userId, (int) $row['is_admin'] === 1);
                $event = $this->check($row, $readings[$userId]->now((string) $row['reading']), $now);
                $out['checked']++;
                $out['fired'] += $event === 'fire' || $event === 'again' ? 1 : 0;
                $out['cleared'] += $event === 'clear' ? 1 : 0;
                if ($event === 'blind') {
                    $blind[$userId][] = $row;
                    $out['unread']++;
                }
            }
            foreach ($blind as $userId => $rules) {
                $this->tellBlind($userId, $rules);
            }
        } finally {
            $this->db->fetchScalar('SELECT pg_advisory_unlock(?, 0)', [self::LOCK]);
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $row
     * @param array{value: ?float, text: ?string, unit: string}|null $reading
     */
    private function check(array $row, ?array $reading, int $now): string
    {
        $next = AlertState::next([
            'test' => (string) $row['test'], 'threshold' => $row['threshold'] === null ? null : (float) $row['threshold'],
            'want' => $row['want'], 'unit' => (string) $row['unit'], 'for_minutes' => (int) $row['for_minutes'], 'repeat_minutes' => (int) $row['repeat_minutes'],
            'state' => (string) $row['state'], 'since' => self::time($row['since']), 'ok_checks' => (int) $row['ok_checks'],
            'blind_since' => self::time($row['blind_since']), 'blind_told' => self::truthy($row['blind_told']), 'notified_at' => self::time($row['notified_at']),
        ], $reading, $now);

        return $this->db->transaction(function () use ($row, $reading, $next, $now): string {
            // A slow hub leaves time to edit or delete the rule. The next check uses the new one.
            $current = $this->db->fetchOne('SELECT * FROM alert_rules WHERE id = ? FOR UPDATE', [(int) $row['id']]);
            foreach (['reading', 'test', 'threshold', 'want', 'unit', 'for_minutes', 'enabled', 'state', 'notification_id'] as $key) {
                if ($current === null || $current[$key] !== $row[$key]) {
                    return '';
                }
            }
            $note = $row['notification_id'] === null ? null : (int) $row['notification_id'];
            $userId = (int) $row['user_id'];
            if ($next['event'] === 'fire' || $next['event'] === 'again') {
                if ($note !== null) {
                    $this->notifications->markRead($userId, $note);
                }
                $note = (int) $this->notifications->create(
                    $userId,
                    (string) $row['name'],
                    self::words($row, $reading, $next, $now),
                    '/alerts',
                    'alert',
                    self::truthy($row['urgent']),
                    self::truthy($row['phone']),
                    self::truthy($row['web']),
                    self::truthy($row['pod'])
                )['id'];
            } elseif ($next['event'] === 'clear') {
                if ($note !== null) {
                    $this->notifications->close($userId, $note, 'Back to normal.');
                    $note = null;
                }
                if (self::truthy($row['tell_clear'])) {
                    $this->notifications->create(
                        $userId,
                        mb_substr($row['name'] . ': back to normal', 0, 160),
                        $row['reading_label'] . ($reading === null ? ' answers again.' : ' is ' . self::shown($reading, (string) $row['unit']) . '.'),
                        '/alerts',
                        'alert',
                        false,
                        self::truthy($row['phone']),
                        self::truthy($row['web']),
                        self::truthy($row['pod'])
                    );
                }
            }
            $this->db->execute(
                'UPDATE alert_rules SET state = ?, since = ?, ok_checks = ?, blind_since = ?, blind_told = ?::int::boolean, notified_at = ?,
                        last_value = ?, last_text = ?, checked_at = ?, notification_id = ?
                 WHERE id = ?',
                [
                    $next['state'], self::stamp($next['since']), $next['ok_checks'], self::stamp($next['blind_since']), $next['blind_told'], self::stamp($next['notified_at']),
                    $reading['value'] ?? null, $reading === null ? null : self::shown($reading, (string) $row['unit']), self::stamp($now), $note, (int) $row['id'],
                ]
            );

            return $next['event'];
        });
    }

    /**
     * One notification for all of them, since one hub that is down silences every rule about it.
     *
     * @param list<array<string, mixed>> $rules
     */
    private function tellBlind(int $userId, array $rules): void
    {
        // One that goes nowhere stays out of the text for the others.
        $rules = array_filter($rules, static fn (array $row): bool => self::truthy($row['web']) || self::truthy($row['phone']) || self::truthy($row['pod']));
        if ($rules === []) {
            return;
        }
        $any = static fn (string $channel): bool => array_filter($rules, static fn (array $row): bool => self::truthy($row[$channel])) !== [];
        $names = array_values(array_map(static fn (array $row): string => (string) $row['name'], $rules));
        $more = count($names) - 5;
        $this->notifications->create(
            $userId,
            count($names) === 1 ? 'An alert cannot be checked' : count($names) . ' alerts cannot be checked',
            'No reading for 30 minutes: ' . implode(', ', array_slice($names, 0, 5)) . ($more > 0 ? ', and ' . $more . ' more' : '') . '.',
            '/alerts',
            'alert',
            false,
            $any('phone'),
            $any('web'),
            $any('pod')
        );
    }

    /**
     * @param array<string, mixed> $row
     * @param array{value: ?float, text: ?string, unit: string}|null $reading
     * @param array<string, mixed> $next
     */
    private static function words(array $row, ?array $reading, array $next, int $now): string
    {
        $label = (string) $row['reading_label'];
        $unit = (string) $row['unit'];
        $text = match ($row['test']) {
            'silent' => $label . ' is not answering',
            'is' => $label . ' is ' . ($reading['text'] ?? $row['want']),
            default => $label . ' is ' . ($reading === null ? '' : self::shown($reading, $unit)) . ', '
                . ($row['test'] === 'above' ? 'over ' : 'under ') . AlertState::amount((float) $row['threshold'], $unit),
        };
        $minutes = (int) round(($now - (int) $next['since']) / 60);

        return $text . ($minutes >= 5 ? ', for ' . self::span($minutes) : '') . '.';
    }

    private static function span(int $minutes): string
    {
        if ($minutes < 120) {
            return $minutes . ' minutes';
        }

        return $minutes < 2880 ? intdiv($minutes, 60) . ' hours' : intdiv($minutes, 1440) . ' days';
    }

    /** @param array{value: ?float, text: ?string, unit: string} $reading */
    private static function shown(array $reading, string $unit): string
    {
        if ($reading['text'] !== null) {
            return $reading['text'];
        }
        $unit = $unit === '' ? $reading['unit'] : $unit;

        return AlertState::amount(AlertState::convert((float) $reading['value'], $reading['unit'], $unit), $unit);
    }

    /**
     * @param array<string, mixed> $input
     * @param array<string, mixed>|null $old
     * @return array<string, mixed> the columns to save
     */
    private function clean(int $userId, array $input, ?array $old, bool $host): array
    {
        $take = static fn (string $key, mixed $default): mixed => array_key_exists($key, $input) ? $input[$key] : ($old[$key] ?? $default);
        $errors = [];

        $reading = is_string($take('reading', '')) ? trim((string) $take('reading', '')) : '';
        $label = (string) ($old['reading_label'] ?? '');
        $unit = (string) ($old['unit'] ?? '');
        $choices = null;
        if ($old === null || $reading !== $old['reading'] || array_key_exists('unit', $input) || array_key_exists('want', $input) || array_key_exists('test', $input)) {
            $found = null;
            foreach ($this->catalog($userId, $host)['readings'] as $one) {
                if ($one['key'] === $reading) {
                    $found = $one;
                    break;
                }
            }
            if ($found !== null) {
                // Home Assistant names the sensor and what it reads at once.
                $label = str_starts_with($reading, 'ha|') ? $found['subject'] : $found['subject'] . ' ' . mb_strtolower($found['label']);
                $choices = $found['choices'];
                $units = $found['unit'] === '°C' ? ['°C', '°F'] : [$found['unit']];
                $unit = is_string($input['unit'] ?? null) && $input['unit'] !== '' ? $input['unit'] : ($reading === ($old['reading'] ?? null) ? $unit : $units[0]);
                if (!in_array($unit, $units, true)) {
                    $errors['unit'] = 'The unit must be ' . implode(' or ', $units) . '.';
                }
            } elseif ($old === null || $reading !== $old['reading']) {
                $errors['reading'] = 'Pick a reading from the list.';
            }
        }

        $test = $take('test', 'above');
        $threshold = null;
        $want = null;
        if (!in_array($test, self::TESTS, true)) {
            $errors['test'] = 'test must be above, below, is, or silent.';
        } elseif ($test === 'above' || $test === 'below') {
            $threshold = $take('threshold', null);
            if ($choices !== null && $choices !== []) {
                $errors['test'] = 'This reading is a state. Use is or silent.';
            } elseif (!is_numeric($threshold) || !is_finite((float) $threshold)) {
                $errors['threshold'] = 'Enter a number.';
            } else {
                $threshold = (float) $threshold;
            }
        } elseif ($test === 'is') {
            $want = $take('want', null);
            if ($choices === []) {
                $errors['test'] = 'This reading is a number. Use above, below, or silent.';
            } elseif (!is_string($want) || trim($want) === '' || ($choices !== null && !in_array($want, $choices, true))) {
                $errors['want'] = 'Pick a state' . ($choices === null ? '.' : ': ' . implode(', ', $choices) . '.');
            }
        }

        $name = $take('name', '');
        $name = is_scalar($name) ? trim((string) $name) : '';
        // A name written from the rule follows the rule.
        if ($errors === [] && ($name === '' || ($old !== null && $name === self::autoName($old)))) {
            $name = self::autoName(['reading_label' => $label, 'test' => $test, 'threshold' => $threshold, 'want' => $want, 'unit' => $unit]);
        }
        if (mb_strlen($name) > 80) {
            $errors['name'] = 'Keep the name to 80 characters.';
        }
        $whole = static function (string $key, int $max, string $what) use ($take, &$errors): int {
            $value = $take($key, 0);
            if (filter_var($value, FILTER_VALIDATE_INT) === false || (int) $value < 0 || (int) $value > $max) {
                $errors[$key] = $what . ' must be 0 to ' . $max . ' minutes.';

                return 0;
            }

            return (int) $value;
        };
        $for = $whole('for_minutes', 1440, 'How long');
        $repeat = $whole('repeat_minutes', 10080, 'Repeat');
        if ($errors !== []) {
            throw ValidationException::withFields($errors);
        }

        return [
            'name' => $name, 'reading' => $reading, 'reading_label' => mb_substr($label, 0, 200), 'test' => $test, 'threshold' => $threshold, 'want' => $want, 'unit' => $unit,
            'for_minutes' => $for, 'repeat_minutes' => $repeat,
            'urgent' => (int) self::truthy($take('urgent', false)), 'phone' => (int) self::truthy($take('phone', true)),
            'web' => (int) self::truthy($take('web', true)), 'pod' => (int) self::truthy($take('pod', false)),
            'tell_clear' => (int) self::truthy($take('tell_clear', true)), 'enabled' => (int) self::truthy($take('enabled', true)),
        ];
    }

    /** @param array<string, mixed> $rule */
    private static function autoName(array $rule): string
    {
        return mb_substr($rule['reading_label'] . ' ' . match ($rule['test']) {
            'above' => 'over ' . AlertState::amount((float) $rule['threshold'], (string) $rule['unit']),
            'below' => 'under ' . AlertState::amount((float) $rule['threshold'], (string) $rule['unit']),
            'is' => 'is ' . $rule['want'],
            default => 'not answering',
        }, 0, 80);
    }

    /** @return array<string, mixed> */
    private function find(int $userId, int $id): array
    {
        return $this->db->fetchOne('SELECT * FROM alert_rules WHERE id = ? AND user_id = ?', [$id, $userId])
            ?? throw new NotFoundException('That alert is not here.');
    }

    private function readings(int $userId, bool $host): AlertReadings
    {
        return new AlertReadings($this->db, $this->wake, $userId, $host, $this->home);
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function present(array $row): array
    {
        $unit = (string) $row['unit'];
        $blind = $row['blind_since'] !== null;

        return [
            'id' => (int) $row['id'],
            'name' => (string) $row['name'],
            'reading' => (string) $row['reading'],
            'reading_label' => (string) $row['reading_label'],
            'test' => (string) $row['test'],
            'threshold' => $row['threshold'] === null ? null : (float) $row['threshold'],
            'want' => $row['want'],
            'unit' => $unit,
            'condition' => match ($row['test']) {
                'above' => 'over ' . AlertState::amount((float) $row['threshold'], $unit),
                'below' => 'under ' . AlertState::amount((float) $row['threshold'], $unit),
                'is' => 'is ' . $row['want'],
                default => 'stops answering',
            },
            'for_minutes' => (int) $row['for_minutes'],
            'repeat_minutes' => (int) $row['repeat_minutes'],
            'urgent' => self::truthy($row['urgent']),
            'web' => self::truthy($row['web']),
            'phone' => self::truthy($row['phone']),
            'pod' => self::truthy($row['pod']),
            'tell_clear' => self::truthy($row['tell_clear']),
            'enabled' => self::truthy($row['enabled']),
            'state' => (string) $row['state'],
            'readable' => !$blind,
            'now' => $row['last_text'],
            'since' => self::iso($row['since']),
            'checked_at' => self::iso($row['checked_at']),
            'notified_at' => self::iso($row['notified_at']),
        ];
    }

    private static function truthy(mixed $value): bool
    {
        return in_array($value, [true, 1, '1', 't', 'true', 'on'], true);
    }

    private static function time(mixed $stamp): ?int
    {
        return $stamp === null ? null : (int) strtotime($stamp . ' UTC');
    }

    private static function stamp(?int $time): ?string
    {
        return $time === null ? null : gmdate('Y-m-d H:i:s', $time);
    }

    private static function iso(mixed $stamp): ?string
    {
        return $stamp === null ? null : str_replace(' ', 'T', (string) $stamp) . 'Z';
    }
}
