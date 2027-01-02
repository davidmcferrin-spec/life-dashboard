<?php

declare(strict_types=1);

namespace Dashboard\Alerts;

use Dashboard\DB\Database;
use Dashboard\Home\HomeStates;
use Dashboard\Host\HostReadings;
use Dashboard\Host\HostStore;
use Dashboard\Ping\PingRepository;
use Dashboard\WakeHub\WakeHubException;
use Dashboard\WakeHub\WakeHubSensors;
use Dashboard\WakeHub\WakeHubService;
use Dashboard\WakeHub\WakeHubSettings;
use Dashboard\WakeHub\WakeHubState;
use Dashboard\WakeHub\WakeHubTarget;

/**
 * What a rule can watch. A key is source|subject|field, such as wake|pdu:1|temperature_c.
 * To add a source, add its rows to catalog() and its answer to now().
 */
final class AlertReadings
{
    /** field => [label, unit]. An empty unit with choices is a state. */
    private const WAKE = [
        'plug' => [
            'power_w' => ['Watts', 'W'], 'voltage_v' => ['Voltage', 'V'], 'current_a' => ['Current', 'A'],
        ],
        'pdu' => [
            'temperature_c' => ['Temperature', '°C'], 'amps' => ['Total current', 'A'], 'bank1_amps' => ['Bank 1 current', 'A'], 'bank2_amps' => ['Bank 2 current', 'A'],
        ],
        'ups' => [
            'power_w' => ['Watts', 'W'], 'load_pct' => ['Load', '%'], 'capacity_pct' => ['Battery', '%'], 'runtime_s' => ['Runtime left', 'min'],
        ],
    ];

    private const WAKE_STATES = [
        'device' => ['Up', 'Down'],
        'ups' => ['On line', 'On battery', 'Off'],
        'plug' => ['On', 'Off'], 'outlet' => ['On', 'Off'], 'amt' => ['On', 'Off'], 'roku' => ['On', 'Off', 'Standby'], 'samsung' => ['On', 'Off', 'Standby'], 'android_tv' => ['On', 'Off', 'Standby'], 'jetkvm' => ['On', 'Off'], 'pdu' => ['Up'],
    ];

    /** A sample older than this is no answer. The host is sampled every 5 to 60 minutes. */
    private const HOST_FRESH = 5400;

    /** Pings are checked every 15 to 30 minutes. */
    private const PING_FRESH = 5400;

    /** One slow target must not hide the others. This many means the hub itself is stuck. */
    private const WAKE_SLOW = 3;

    /** @var array<string, array<string, mixed>|null> one status read per target and run */
    private array $wakeSeen = [];

    private bool $wakeDown = false;

    private int $wakeSlow = 0;

    /** @var list<array<string, mixed>>|null|false false until Home Assistant is asked, once per run */
    private array|null|false $homeSeen = false;

    /** @param bool $host whether this caller may see the server's own readings and Home Assistant */
    public function __construct(
        private readonly Database $db,
        private readonly WakeHubService $wake,
        private readonly int $userId,
        private readonly bool $host,
        private readonly ?HomeStates $home = null,
    ) {}

    /**
     * @return array{readings: list<array{key: string, group: string, subject: string, label: string, unit: string, choices: list<string>}>, problems: list<string>}
     */
    public function catalog(): array
    {
        $rows = [];
        $problems = [];
        if ((new WakeHubSettings($this->db))->credentials($this->userId) !== null) {
            try {
                foreach ($this->wake->devices($this->userId)['devices'] as $device) {
                    $rows = array_merge($rows, self::wakeRows($device));
                }
            } catch (WakeHubException $e) {
                $problems[] = 'Wake Hub: ' . $e->getMessage();
            }
        }
        foreach ((new PingRepository($this->db))->listForUser($this->userId) as $ping) {
            $label = (string) $ping['label'];
            $rows[] = self::row('ping|' . (int) $ping['id'] . '|state', 'Uptime checks', $label, 'State', '', ['Up', 'Down']);
            $rows[] = self::row('ping|' . (int) $ping['id'] . '|latency_ms', 'Uptime checks', $label, 'Latency', 'ms');
        }
        if ($this->host && $this->home?->configured()) {
            $states = $this->homeStates();
            if ($states === null) {
                $problems[] = 'Home Assistant did not answer.';
            }
            foreach (HomeStates::catalog($states ?? []) as $one) {
                $rows[] = self::row('ha|' . $one['id'] . '|state', 'Home Assistant', $one['name'], $one['choices'] === [] ? 'Value' : 'State', $one['unit'], $one['choices']);
            }
        }
        $rows[] = self::row('trip|next|days_until', 'Travel', 'Next trip', 'Days until', 'days');
        $rows[] = self::row('stay|next|check_in', 'Travel', 'Next hotel', 'Check-in', '');
        $rows[] = self::row('spotify|drafts|count', 'Spotify', 'Mixtape drafts', 'Count', '');
        $rows[] = self::row('spotify|playlists|count', 'Spotify', 'Playlists', 'Count', '');
        $rows[] = self::row('spotify|prompts|count', 'Spotify', 'Prompts', 'Count', '');
        $rows[] = self::row('money|balances|stale', 'Money', 'Balances', 'Stale', '', ['Yes', 'No']);
        $rows[] = self::row('money|safe_to_spend|amount', 'Money', 'Safe to spend', 'Amount', '');
        $rows[] = self::row('money|bills|past_due_count', 'Money', 'Bills', 'Past due', '');
        try {
            foreach ($this->db->fetchAll('SELECT id, name FROM spotify_playlists WHERE user_id = ? ORDER BY name, id LIMIT 80', [$this->userId]) as $playlist) {
                $label = (string) $playlist['name'];
                $id = (string) $playlist['id'];
                $rows[] = self::row('spotify|' . $id . '|public', 'Spotify', $label, 'Public', '', ['Yes', 'No']);
                $rows[] = self::row('spotify|' . $id . '|track_count', 'Spotify', $label, 'Tracks', '');
                $rows[] = self::row('spotify|' . $id . '|failed', 'Spotify', $label, 'Failed edits', '');
            }
        } catch (\Throwable) {
            // A database without the Spotify tables still lists the other readings.
        }
        if ($this->host) {
            foreach ((new HostStore($this->db))->catalog() as $metric) {
                foreach ($metric['subjects'] as $subject) {
                    $rows[] = self::row(
                        'host|' . $subject['subject'] . '|' . $metric['metric'],
                        'This server',
                        $subject['subject'] === '' ? 'Server' : $subject['label'],
                        $metric['label'],
                        $metric['unit']
                    );
                }
            }
        }

        return ['readings' => $rows, 'problems' => $problems];
    }

    /**
     * The reading now, or null when nothing answered.
     *
     * @return array{value: ?float, text: ?string, unit: string}|null
     */
    public function now(string $key): ?array
    {
        [$source, $subject, $field] = self::parts($key);

        return match ($source) {
            'wake' => $this->wakeNow($subject, $field),
            'ping' => $this->pingNow((int) $subject, $field),
            'ha' => $this->host && ($states = $this->homeStates()) !== null ? HomeStates::reading($states, $subject) : null,
            'host' => $this->host ? $this->hostNow($subject, $field) : null,
            'trip' => $this->tripNow($subject, $field),
            'stay' => $this->stayNow($subject, $field),
            'spotify' => $this->spotifyNow($subject, $field),
            'money' => $this->moneyNow($subject, $field),
            default => null,
        };
    }

    /** @return list<array<string, mixed>>|null */
    private function homeStates(): ?array
    {
        if ($this->homeSeen === false) {
            $this->homeSeen = $this->home?->all();
        }

        return $this->homeSeen;
    }

    /** @return array{0: string, 1: string, 2: string} */
    public static function parts(string $key): array
    {
        $first = strpos($key, '|');
        $last = strrpos($key, '|');
        if ($first === false || $last === $first) {
            return ['', '', ''];
        }

        return [substr($key, 0, $first), substr($key, $first + 1, $last - $first - 1), substr($key, $last + 1)];
    }

    /**
     * @param array<string, mixed> $device
     * @return list<array{key: string, group: string, subject: string, label: string, unit: string, choices: list<string>}>
     */
    private static function wakeRows(array $device): array
    {
        $type = (string) $device['type'];
        $id = (string) $device['id'];
        $name = trim((string) $device['name']) !== '' ? (string) $device['name'] : $id;
        $rows = [];
        foreach ($device['sensors'] ?? [] as $one) {
            $rows[] = self::row(
                'wake|' . $id . '|' . $one['key'],
                'Wake Hub',
                $one['name'] !== '' ? $one['name'] : $name,
                $one['name'] !== '' ? ucfirst($one['kind']) : $one['label'],
                $one['unit']
            );
        }
        if (($device['pill'] ?? false) === true) {
            return $rows;
        }
        foreach (self::WAKE[$type] ?? [] as $field => [$label, $unit]) {
            $rows[] = self::row('wake|' . $id . '|' . $field, 'Wake Hub', $name, $label, $unit);
        }
        if (isset(self::WAKE_STATES[$type])) {
            $rows[] = self::row('wake|' . $id . '|state', 'Wake Hub', $name, 'State', '', self::WAKE_STATES[$type]);
        }
        if ($type === 'roku' || $type === 'android_tv') {
            $rows[] = self::row('wake|' . $id . '|app', 'Wake Hub', $name, 'App', '');
        }
        if ($type === 'roku') {
            $rows[] = self::row('wake|' . $id . '|media', 'Wake Hub', $name, 'Now playing', '');
            $rows[] = self::row('wake|' . $id . '|channel', 'Wake Hub', $name, 'Channel', '');
        }
        if (in_array($type, ['roku', 'samsung', 'android_tv'], true)) {
            $rows[] = self::row('wake|' . $id . '|volume', 'Wake Hub', $name, 'Volume', '');
            $rows[] = self::row('wake|' . $id . '|mute', 'Wake Hub', $name, 'Mute', '', ['Muted', 'Unmuted']);
        }

        return $rows;
    }

    /**
     * @param list<string> $choices
     * @return array{key: string, group: string, subject: string, label: string, unit: string, choices: list<string>}
     */
    private static function row(string $key, string $group, string $subject, string $label, string $unit, array $choices = []): array
    {
        return ['key' => $key, 'group' => $group, 'subject' => $subject, 'label' => $label, 'unit' => $unit, 'choices' => $choices];
    }

    /** @return array{value: ?float, text: ?string, unit: string}|null */
    private function wakeNow(string $target, string $field): ?array
    {
        if (in_array($field, ['app', 'media', 'channel'], true)) {
            return $this->wakeTvNow($target, $field);
        }
        if ($field === 'volume' || $field === 'mute') {
            $status = $this->wakeStatus($target);
            if ($status === null) {
                return null;
            }
            $audio = \Dashboard\WakeHub\WakeHubVolume::of((string) $status['type'], is_array($status['result'] ?? null) ? $status['result'] : []);
            if ($field === 'volume') {
                return $audio['volume'] === null ? null : ['value' => (float) $audio['volume'], 'text' => null, 'unit' => ''];
            }

            return $audio['mute'] === null ? null : ['value' => null, 'text' => $audio['mute'] ? 'Muted' : 'Unmuted', 'unit' => ''];
        }
        $status = $this->wakeStatus($target);
        if ($status === null) {
            return null;
        }
        $kind = (string) $status['type'];
        $result = is_array($status['result'] ?? null) ? $status['result'] : [];
        if ($field === 'state') {
            return WakeHubSensors::only($result) ? null : self::wakeState($kind, $result);
        }
        if (str_contains($field, ':')) {
            foreach (WakeHubSensors::of($result) as $one) {
                if ($one['key'] === $field) {
                    // Wake Hub repeats the last value when a probe goes quiet. That is not a reading.
                    return $one['stale'] || $one['value'] === null ? null : ['value' => $one['value'], 'text' => null, 'unit' => $one['unit']];
                }
            }

            return null;
        }
        $banks = is_array($result['bank_amps'] ?? null) ? array_values(array_filter($result['bank_amps'], 'is_numeric')) : [];
        $value = match ($field) {
            'amps' => $banks === [] ? null : array_sum($banks),
            'bank1_amps' => $banks[0] ?? null,
            'bank2_amps' => $banks[1] ?? null,
            'runtime_s' => is_numeric($result['runtime_s'] ?? null) ? $result['runtime_s'] / 60 : null,
            default => $result[$field] ?? null,
        };

        return is_numeric($value) ? ['value' => (float) $value, 'text' => null, 'unit' => self::WAKE[$kind][$field][1] ?? ''] : null;
    }

    /**
     * @param array<string, mixed> $result
     * @return array{value: ?float, text: ?string, unit: string}|null
     */
    private static function wakeState(string $kind, array $result): ?array
    {
        $state = WakeHubState::of($kind, $result);
        $choices = self::WAKE_STATES[$kind] ?? [];
        $text = match ($state['level']) {
            'up' => $choices[0] ?? $state['label'],
            'down' => $kind === 'ups' ? 'Off' : (in_array($state['label'], ['Standby', 'Asleep'], true) && in_array($state['label'], $choices, true) ? $state['label'] : ($choices[1] ?? $state['label'])),
            'warn' => $state['label'],
            default => null,
        };

        return $text === null ? null : ['value' => null, 'text' => $text, 'unit' => ''];
    }

    /** @return array{value: ?float, text: ?string, unit: string}|null */
    private function wakeTvNow(string $target, string $field): ?array
    {
        try {
            if ($field === 'app') {
                $kind = WakeHubTarget::parse($target)->kind;
                if ($kind === 'roku') {
                    $row = $this->wake->activeApp($this->userId, $target);
                    $app = is_array($row['app'] ?? null) ? $row['app'] : [];
                    $name = trim((string) ($app['name'] ?? $app['id'] ?? ''));
                } else {
                    $status = $this->wakeStatus($target);
                    $name = trim((string) (($status['result']['app'] ?? '') ?: ''));
                }

                return $name === '' ? null : ['value' => null, 'text' => $name, 'unit' => ''];
            }
            if ($field === 'media') {
                $row = $this->wake->media($this->userId, $target);
                $state = is_string($row['state'] ?? null) ? trim($row['state']) : '';
                if ($state === '') {
                    $plugin = $row['plugin'] ?? null;
                    $state = is_array($plugin) && is_string($plugin['name'] ?? null) ? trim($plugin['name']) : '';
                }

                return $state === '' ? null : ['value' => null, 'text' => $state, 'unit' => ''];
            }
            $row = $this->wake->channels($this->userId, $target);
            $active = is_array($row['active'] ?? null) ? $row['active'] : [];
            $channel = trim((string) ($active['number'] ?? $active['name'] ?? ''));

            return $channel === '' ? null : ['value' => null, 'text' => $channel, 'unit' => ''];
        } catch (WakeHubException | \InvalidArgumentException | \Dashboard\Support\ValidationException) {
            return null;
        }
    }

    /** @return array<string, mixed>|null */
    private function wakeStatus(string $target): ?array
    {
        // One read of a PDU answers for each of its outlets.
        $outlet = preg_match('/^(pdu:\d+):(\d+)$/', $target, $m) === 1 ? (int) $m[2] : null;
        $ask = $outlet === null ? $target : $m[1];
        if (!array_key_exists($ask, $this->wakeSeen)) {
            $this->wakeSeen[$ask] = null;
            // When the hub itself is down, asking about each target would only wait out each timeout.
            if (!$this->wakeDown) {
                try {
                    $this->wakeSeen[$ask] = $this->wake->status($this->userId, $ask);
                } catch (WakeHubException $e) {
                    $this->wakeSlow += $e->codeName === 'wakehub_timeout' ? 1 : 0;
                    $this->wakeDown = $this->wakeSlow >= self::WAKE_SLOW || in_array($e->codeName, ['wakehub_unreachable', 'wakehub_unconfigured'], true);
                } catch (\InvalidArgumentException) {
                    // The key names no target Wake Hub could have.
                }
            }
        }
        $status = $this->wakeSeen[$ask];
        if ($status === null || $outlet === null) {
            return $status;
        }
        foreach (is_array($status['result']['outlets'] ?? null) ? $status['result']['outlets'] : [] as $row) {
            if (is_array($row) && (int) ($row['number'] ?? 0) === $outlet) {
                return ['type' => 'outlet', 'result' => $row];
            }
        }

        return null;
    }

    /** @return array{value: ?float, text: ?string, unit: string}|null */
    private function pingNow(int $id, string $field): ?array
    {
        $row = (new PingRepository($this->db))->findByIdForUser($id, $this->userId);
        if ($row === null || (int) $row['is_active'] !== 1 || $row['is_up'] === null || self::age($row['last_checked_at']) > self::PING_FRESH) {
            return null;
        }
        if ($field === 'state') {
            return ['value' => null, 'text' => (int) $row['is_up'] === 1 ? 'Up' : 'Down', 'unit' => ''];
        }

        return $row['latency_ms'] === null ? null : ['value' => (float) $row['latency_ms'], 'text' => null, 'unit' => 'ms'];
    }

    /** @return array{value: ?float, text: ?string, unit: string}|null */
    private function hostNow(string $subject, string $metric): ?array
    {
        $row = $this->db->fetchOne(
            'SELECT value, sampled_at FROM host_samples WHERE metric = ? AND subject = ? ORDER BY sampled_at DESC LIMIT 1',
            [$metric, $subject]
        );
        if ($row === null || !isset(HostReadings::METRICS[$metric]) || self::age($row['sampled_at']) > self::HOST_FRESH) {
            return null;
        }

        return ['value' => (float) $row['value'], 'text' => null, 'unit' => HostReadings::METRICS[$metric]['unit']];
    }

    /** @return array{value: ?float, text: ?string, unit: string}|null */
    private function tripNow(string $subject, string $field): ?array
    {
        if ($subject !== 'next' || $field !== 'days_until') {
            return null;
        }
        $today = (new \DateTimeImmutable('now', new \DateTimeZone(\Dashboard\Config::get('APP_TIMEZONE', 'America/Chicago'))))->format('Y-m-d');
        $row = $this->db->fetchOne(
            "SELECT start_date FROM trips
             WHERE user_id = ? AND hidden_at IS NULL AND start_date IS NOT NULL
               AND status IN ('idea', 'planning', 'booked')
               AND (end_date IS NULL OR end_date >= ?::date)
             ORDER BY start_date, id LIMIT 1",
            [$this->userId, $today]
        );
        if ($row === null || $row['start_date'] === null) {
            return null;
        }
        $days = (int) (new \DateTimeImmutable($today))->diff(new \DateTimeImmutable((string) $row['start_date']))->format('%r%a');

        return ['value' => (float) $days, 'text' => null, 'unit' => 'days'];
    }

    /** @return array{value: ?float, text: ?string, unit: string}|null */
    private function stayNow(string $subject, string $field): ?array
    {
        if ($subject !== 'next' || $field !== 'check_in') {
            return null;
        }
        $today = (new \DateTimeImmutable('now', new \DateTimeZone(\Dashboard\Config::get('APP_TIMEZONE', 'America/Chicago'))))->format('Y-m-d');
        $row = $this->db->fetchOne(
            'SELECT check_in FROM travel_stays WHERE user_id = ? AND check_out >= ?::date ORDER BY check_in, id LIMIT 1',
            [$this->userId, $today]
        );
        if ($row === null) {
            return null;
        }

        return ['value' => null, 'text' => (string) $row['check_in'], 'unit' => ''];
    }

    /** @return array{value: ?float, text: ?string, unit: string}|null */
    private function spotifyNow(string $subject, string $field): ?array
    {
        if ($subject === 'drafts' && $field === 'count') {
            $n = (int) $this->db->fetchScalar('SELECT COUNT(*) FROM spotify_mixtape_drafts WHERE user_id = ?', [$this->userId]);

            return ['value' => (float) $n, 'text' => null, 'unit' => ''];
        }
        if ($subject === 'playlists' && $field === 'count') {
            $n = (int) $this->db->fetchScalar('SELECT COUNT(*) FROM spotify_playlists WHERE user_id = ?', [$this->userId]);

            return ['value' => (float) $n, 'text' => null, 'unit' => ''];
        }
        if ($subject === 'prompts' && $field === 'count') {
            $n = (int) $this->db->fetchScalar('SELECT COUNT(*) FROM spotify_prompts WHERE user_id = ?', [$this->userId]);

            return ['value' => (float) $n, 'text' => null, 'unit' => ''];
        }
        if (!ctype_digit($subject)) {
            return null;
        }
        $library = new \Dashboard\Spotify\SpotifyLibrary($this->db);
        try {
            $id = $library->resolvePlaylistId($this->userId, $subject);
            $row = $library->playlist($this->userId, $id)['playlist'];
        } catch (\Throwable) {
            return null;
        }
        if ($field === 'public') {
            $yes = !empty($row['public']);

            return ['value' => $yes ? 1.0 : 0.0, 'text' => $yes ? 'Yes' : 'No', 'unit' => ''];
        }
        if ($field === 'track_count') {
            $n = (int) ($row['track_count'] ?? 0);

            return ['value' => (float) $n, 'text' => null, 'unit' => ''];
        }
        if ($field === 'failed') {
            $n = (int) $this->db->fetchScalar(
                "SELECT COUNT(*) FROM spotify_playlist_changes WHERE user_id = ? AND playlist_id = ? AND status = 'failed'",
                [$this->userId, $id]
            );

            return ['value' => (float) $n, 'text' => null, 'unit' => ''];
        }

        return null;
    }

    /** @return array{value: ?float, text: ?string, unit: string}|null */
    private function moneyNow(string $subject, string $field): ?array
    {
        $svc = \Dashboard\Tracking\Services::fromDatabase($this->db);
        if ($subject === 'balances' && $field === 'stale') {
            $summary = $svc->ledger->summary($this->userId);
            $yes = !empty($summary['stale']);

            return ['value' => $yes ? 1.0 : 0.0, 'text' => $yes ? 'Yes' : 'No', 'unit' => ''];
        }
        if ($subject === 'safe_to_spend' && $field === 'amount') {
            $summary = $svc->ledger->summary($this->userId);
            $amount = (float) ($summary['safe_to_spend']['result'] ?? 0);

            return ['value' => $amount, 'text' => null, 'unit' => ''];
        }
        if ($subject === 'bills' && $field === 'past_due_count') {
            $bills = $svc->bills->bills($this->userId);
            $n = 0;
            foreach ($bills['bills'] as $bill) {
                $n += (int) ($bill['past_due_count'] ?? 0);
            }

            return ['value' => (float) $n, 'text' => null, 'unit' => ''];
        }

        return null;
    }

    private static function age(mixed $stamp): int
    {
        $at = is_string($stamp) ? strtotime($stamp . ' UTC') : false;

        return $at === false ? PHP_INT_MAX : time() - $at;
    }
}
