<?php

declare(strict_types=1);

namespace Dashboard\WakeHub;

use Dashboard\Audit\AuditLog;
use Dashboard\DB\Database;
use Dashboard\Support\ValidationException;

/**
 * Dashboard-facing Wake Hub calls. Writes are audited with the device and the action.
 */
final class WakeHubService
{
    public function __construct(
        private readonly Database $db,
        private readonly AuditLog $audit,
        private readonly WakeHubSettings $settings,
        private readonly mixed $transport = null,
    ) {}

    public static function fromDatabase(Database $db): self
    {
        return new self($db, new AuditLog($db), new WakeHubSettings($db));
    }

    /**
     * @return array{base_url: string, token_hint: string, configured: bool}
     */
    public function view(int $userId): array
    {
        return $this->settings->view($userId);
    }

    /**
     * @param array<string, mixed> $input
     * @return array{base_url: string, token_hint: string, configured: bool}
     */
    public function save(int $userId, array $input): array
    {
        return $this->settings->save($userId, $input);
    }

    /**
     * @return array{ok: true, configured: true, devices: int}
     */
    public function test(int $userId): array
    {
        $devices = $this->devices($userId)['devices'];

        return [
            'ok'         => true,
            'configured' => true,
            'devices'    => count($devices),
        ];
    }

    /**
     * @return array{configured: true, devices: list<array<string, mixed>>}
     */
    public function devices(int $userId): array
    {
        $client = $this->client($userId);
        $out = [];
        foreach ($this->rows($client, '/api/v1/devices') as $row) {
            $item = $this->item('device', $row, true);
            if ($item === null) {
                continue;
            }
            $methods = [];
            foreach (is_array($row['methods'] ?? null) ? $row['methods'] : [] as $method) {
                if (is_array($method) && isset($method['kind'])) {
                    $methods[] = (string) $method['kind'];
                }
            }
            $item['methods'] = $methods;
            $out[] = $item;
        }
        foreach (['amt' => '/api/v1/amt', 'plug' => '/api/v1/plugs', 'jetkvm' => '/api/v1/jetkvm', 'ups' => '/api/v1/ups', 'roku' => '/api/v1/rokus'] as $kind => $path) {
            foreach ($this->rows($client, $path) as $row) {
                $item = $this->item($kind, $row, false);
                if ($item !== null) {
                    $out[] = $item;
                }
            }
        }
        foreach ($this->rows($client, '/api/v1/pdus') as $row) {
            $pdu = $this->item('pdu', $row, false);
            if ($pdu === null) {
                continue;
            }
            $outlets = is_array($row['outlets'] ?? null) ? $row['outlets'] : [];
            $out[] = $pdu;
            foreach ($outlets as $outlet) {
                if (!is_array($outlet)) {
                    continue;
                }
                $number = (int) ($outlet['number'] ?? 0);
                if ($number < 1) {
                    continue;
                }
                $label = trim((string) ($outlet['name'] ?? ''));
                $out[] = [
                    'id'        => 'pdu:' . $pdu['hub_id'] . ':' . $number,
                    'type'      => 'outlet',
                    'hub_id'    => $number,
                    'pdu_id'    => $pdu['hub_id'],
                    'name'      => $pdu['name'] . ' · ' . ($label !== '' ? $label : 'Outlet ' . $number),
                    'host'      => $pdu['host'],
                    'enabled'   => true,
                    'reachable' => null,
                ];
            }
        }

        return ['configured' => true, 'devices' => $out];
    }

    /**
     * Wake Hub's probes, its own alerts about them, and whether a full disk has paused both.
     * active is null when this Wake Hub is too old to have alerts.
     *
     * @return array{probes: list<array<string, mixed>>, active: ?list<array<string, mixed>>, history: list<array<string, mixed>>, paused: ?bool}
     */
    public function watch(int $userId): array
    {
        $client = $this->client($userId);
        $probes = [];
        foreach ($this->rows($client, '/api/v1/plugs') as $plug) {
            $name = trim((string) ($plug['name'] ?? ''));
            foreach (WakeHubSensors::of($plug) as $sensor) {
                if ($sensor['kind'] !== 'temperature') {
                    continue;
                }
                $rule = $plug['sensor_alerts'][$sensor['key']] ?? null;
                $limit = static fn (string $key): ?float => is_array($rule) && is_numeric($rule[$key] ?? null) ? (float) $rule[$key] : null;
                $probes[] = [
                    'key' => 'plug:' . (int) ($plug['id'] ?? 0) . '|' . $sensor['key'],
                    'plug' => $name,
                    'name' => $sensor['name'] !== '' ? $sensor['name'] : trim($name . ' ' . lcfirst($sensor['label'])),
                    'high' => $limit('high_c'),
                    'low' => $limit('low_c'),
                    'value' => $sensor['stale'] ? null : $sensor['value'],
                    'show' => $sensor['show'],
                ];
            }
        }
        try {
            $active = self::hubAlerts($client->list('/api/v1/alerts'));
            $history = self::hubAlerts($client->list('/api/v1/alerts/history?limit=200'));
        } catch (WakeHubException $e) {
            if ($e->status !== 404) {
                throw $e;
            }
            $active = null;
            $history = [];
        }
        $paused = $client->health()['logging_paused'] ?? null;

        return ['probes' => $probes, 'active' => $active, 'history' => $history, 'paused' => is_bool($paused) ? $paused : null];
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private static function hubAlerts(array $rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            if (!in_array($row['kind'] ?? null, ['high', 'low', 'stale'], true) || !is_string($row['started_at'] ?? null) || !is_numeric($row['id'] ?? null)) {
                continue;
            }
            $out[] = [
                'id' => (int) $row['id'],
                'plug_id' => (int) ($row['plug_id'] ?? 0),
                'plug_name' => trim((string) ($row['plug_name'] ?? '')),
                'sensor_key' => mb_substr((string) ($row['sensor_key'] ?? ''), 0, 40),
                'kind' => (string) $row['kind'],
                'started_at' => mb_substr($row['started_at'], 0, 40),
                'cleared_at' => is_string($row['cleared_at'] ?? null) ? $row['cleared_at'] : null,
                'reading_c' => is_numeric($row['reading_c'] ?? null) ? (float) $row['reading_c'] : null,
            ];
        }

        return $out;
    }

    /**
     * @return array{configured: bool, hub_url: string, salvos: list<array<string, mixed>>}
     */
    public function salvos(int $userId): array
    {
        $view = $this->settings->view($userId);
        $rows = $this->rows($this->client($userId), '/api/v1/salvos');
        $salvos = [];
        foreach ($rows as $row) {
            $salvo = $this->salvo($row);
            if ($salvo !== null) {
                $salvos[] = $salvo;
            }
        }

        return [
            'configured' => true,
            'hub_url'    => (string) ($view['base_url'] ?? ''),
            'salvos'     => $salvos,
        ];
    }

    /**
     * @param array{key_id?: int|null, ip?: string|null, user_agent?: string|null} $stamp
     * @return array<string, mixed>
     */
    public function runSalvo(int $userId, string $slug, bool $confirm, string $actor, ?string $tool, array $stamp): array
    {
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9-]{0,80}$/', $slug) !== 1) {
            throw ValidationException::withFields(['salvo' => 'salvo must be the slug Wake Hub returned.']);
        }
        if ($confirm !== true) {
            $this->auditSalvo($userId, $actor, $tool, $slug, false, $stamp, 'confirmation_required');
            throw new WakeHubException(
                'Running a salvo needs confirm set to true.',
                'confirmation_required',
                409,
                ['salvo' => $slug]
            );
        }

        try {
            $result = $this->client($userId)->runSalvo($slug);
        } catch (WakeHubException $e) {
            $this->auditSalvo($userId, $actor, $tool, $slug, false, $stamp, $e->getMessage());
            throw $e;
        }
        $this->auditSalvo($userId, $actor, $tool, $slug, true, $stamp, '');

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    public function status(int $userId, int|string $target): array
    {
        $parsed = WakeHubTarget::parse($target);
        $status = $this->client($userId)->statusOf($parsed);

        $out = $this->outcome($parsed, 'status', $status);
        $out['state'] = WakeHubState::of($parsed->kind, $status);
        if ($parsed->kind === 'pdu') {
            // One PDU read answers for every outlet, so the page does not ask per outlet.
            $out['outlets'] = [];
            foreach (is_array($status['outlets'] ?? null) ? $status['outlets'] : [] as $row) {
                if (is_array($row) && (int) ($row['number'] ?? 0) > 0) {
                    $out['outlets'][] = [
                        'device_id' => $parsed->ref . ':' . (int) $row['number'],
                        'state' => WakeHubState::of('outlet', $row),
                    ];
                }
            }
        }

        return $out;
    }

    /**
     * Wake Hub keeps the plug power log. This reads that log and does not store a copy.
     *
     * @param array<string, mixed> $query
     * @return array<string, mixed>
     */
    public function powerLog(int $userId, int|string $target, array $query): array
    {
        $parsed = WakeHubTarget::parse($target);
        if ($parsed->kind !== 'plug') {
            throw ValidationException::withFields(['device_id' => 'Power history is for a plug, such as plug:2.']);
        }
        $window = $this->powerWindow($query);
        $log = $this->client($userId)->powerLog($parsed->id, $window);

        return [
            'device_id' => $parsed->ref,
            'type'      => 'plug',
            'hub_id'    => $parsed->id,
        ] + $log;
    }

    /**
     * @param array<string, mixed> $stamp
     * @return array<string, mixed>
     */
    public function wake(int $userId, int|string $target, string $actor, ?string $tool, array $stamp): array
    {
        $parsed = WakeHubTarget::parse($target);
        try {
            $result = $this->client($userId)->wake($parsed);
        } catch (WakeHubException $e) {
            $this->record($userId, $actor, $tool, $parsed, 'wake', false, $stamp, $e->getMessage());
            throw $e;
        }
        $this->record($userId, $actor, $tool, $parsed, 'wake', true, $stamp, (string) ($result['name'] ?? ''));

        return $this->outcome($parsed, 'wake', $result);
    }

    /**
     * @param array<string, mixed> $stamp
     * @param array<string, mixed> $light channel, component, brightness, rgb, white, or ct for a light controller
     * @return array<string, mixed>
     */
    public function power(int $userId, int|string $target, string $action, bool $confirm, string $method, string $actor, ?string $tool, array $stamp, array $light = []): array
    {
        $parsed = WakeHubTarget::parse($target);
        $action = WakeHubActions::normalize($action);
        $light = WakeHubActions::light($parsed->kind, $action, $light);
        if ($action !== 'set' && !in_array($action, WakeHubActions::DEVICE, true)) {
            throw ValidationException::withFields(['action' => 'action must be on, off, cycle, reboot, or shutdown.']);
        }
        $method = strtolower(trim($method));
        if ($method === '') {
            $method = 'auto';
        }
        if ($parsed->kind === 'device' && !in_array($method, WakeHubActions::METHODS, true)) {
            throw ValidationException::withFields(['method' => 'method must be auto, wol, pdu, amt, jetkvm, plug, ups, or roku.']);
        }
        if (WakeHubActions::destructive($action) && $confirm !== true) {
            $this->record($userId, $actor, $tool, $parsed, $action, false, $stamp, 'confirmation_required');
            throw new WakeHubException(
                $action . ' can turn a machine off or cycle its power. Set confirm to true to send it.',
                'confirmation_required',
                409,
                ['device_id' => $parsed->ref, 'type' => $parsed->kind, 'action' => $action]
            );
        }
        try {
            $result = $this->client($userId)->power($parsed, $action, $confirm, $method, $light);
        } catch (WakeHubException $e) {
            $this->record($userId, $actor, $tool, $parsed, $action, false, $stamp, $e->getMessage());
            throw $e;
        }
        $this->record($userId, $actor, $tool, $parsed, $action, true, $stamp, $method);

        return $this->outcome($parsed, $action, $result);
    }

    private function client(int $userId): WakeHubClient
    {
        $creds = $this->settings->credentials($userId);
        if ($creds === null) {
            throw new WakeHubException(
                'Wake Hub is not configured. Save the base URL and token under Settings → Wake Hub.',
                'wakehub_unconfigured',
                409
            );
        }

        return new WakeHubClient($creds['base_url'], $creds['token'], $this->transport);
    }

    /**
     * @return array{device_id: string, metrics: list<array<string, mixed>>}
     */
    public function metrics(int $userId, int $deviceId): array
    {
        $parsed = WakeHubTarget::parse($deviceId);

        return [
            'device_id' => $parsed->ref,
            'metrics'   => $this->client($userId)->metrics($parsed->id),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function rows(WakeHubClient $client, string $path): array
    {
        try {
            return $client->list($path);
        } catch (WakeHubException $e) {
            $hub = (int) ($e->extra['hub_status'] ?? 0);
            if ($e->status === 404 || $hub === 404) {
                return [];
            }
            throw $e;
        }
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>|null
     */
    private function item(string $kind, array $row, bool $enabledFlag): ?array
    {
        $id = (int) ($row['id'] ?? 0);
        if ($id < 1) {
            return null;
        }

        $item = [
            'id'        => $kind . ':' . $id,
            'type'      => $kind,
            'hub_id'    => $id,
            'name'      => (string) ($row['name'] ?? ''),
            'host'      => isset($row['host']) && $row['host'] !== null ? (string) $row['host'] : '',
            'enabled'   => $enabledFlag ? (bool) ($row['enabled'] ?? false) : true,
            'reachable' => null,
        ];
        if ($kind === 'plug') {
            $item['plug_kind'] = (string) ($row['kind'] ?? '');
            $item['firmware'] = (string) ($row['firmware'] ?? '');
            $item['firmware_id'] = (string) ($row['firmware_id'] ?? '');
            $item['firmware_status'] = (string) ($row['firmware_status'] ?? '');
            if (isset($row['power_w']) && is_numeric($row['power_w'])) {
                $item['power_w'] = (float) $row['power_w'];
            }
            if (isset($row['power_w_at']) && is_string($row['power_w_at']) && $row['power_w_at'] !== '') {
                $item['power_w_at'] = $row['power_w_at'];
            }
            $sensors = WakeHubSensors::of($row);
            if ($sensors !== []) {
                $item['sensors'] = $sensors;
            }
            // Which Pill modes have an output is only in its status.
            $item['pill'] = ($row['shelly_profile'] ?? '') === 'pill';
        }

        return $item;
    }

    /**
     * @param array<string, mixed> $query
     * @return array{since?: string, until?: string, limit: int, offset: int, newest?: true}
     */
    private function powerWindow(array $query): array
    {
        $window = [
            'limit'  => $this->countField($query['limit'] ?? 2000, 'limit', 1, 30000),
            'offset' => $this->countField($query['offset'] ?? 0, 'offset', 0, 1000000),
        ];
        if ($this->flagField($query['newest'] ?? false)) {
            $window['newest'] = true;
        }
        foreach (['since', 'until'] as $field) {
            if (!array_key_exists($field, $query) || $query[$field] === '' || $query[$field] === null) {
                continue;
            }
            $window[$field] = $this->utcStamp($query[$field], $field);
        }

        return $window;
    }

    private function utcStamp(mixed $value, string $field): string
    {
        if (!is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}(?::\d{2}(?:\.\d+)?)?(?:Z|[+-]\d{2}:?\d{2})$/', $value) !== 1) {
            throw ValidationException::withFields([$field => $field . ' must be a UTC time.']);
        }
        try {
            $when = new \DateTimeImmutable($value);
        } catch (\Throwable) {
            // PHP 8.3 throws DateMalformedStringException. PHP 8.2 throws Exception.
            throw ValidationException::withFields([$field => $field . ' must be a UTC time.']);
        }

        return $when->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }

    private function flagField(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value) && ($value === 0 || $value === 1)) {
            return $value === 1;
        }
        if (is_string($value)) {
            $text = strtolower($value);
            if (in_array($text, ['1', 'true', 'yes'], true)) {
                return true;
            }
            if (in_array($text, ['', '0', 'false', 'no'], true)) {
                return false;
            }
        }

        throw ValidationException::withFields(['newest' => 'newest must be true or false.']);
    }

    private function countField(mixed $value, string $field, int $min, int $max): int
    {
        if (is_int($value)) {
            $number = $value;
        } elseif (is_string($value) && preg_match('/^\d+$/', $value) === 1) {
            $number = (int) $value;
        } else {
            throw ValidationException::withFields([$field => $field . ' must be a whole number.']);
        }
        if ($number < $min || $number > $max) {
            $message = $field === 'limit' ? 'limit must be from 1 to 30000.' : 'offset must be from 0 to 1000000.';
            throw ValidationException::withFields([$field => $message]);
        }

        return $number;
    }

    /**
     * @param array<string, mixed> $result
     * @return array<string, mixed>
     */
    private function outcome(WakeHubTarget $target, string $action, array $result): array
    {
        return [
            'device_id'  => $target->ref,
            'type'       => $target->kind,
            'hub_id'     => $target->outlet ?? $target->id,
            'action'     => $action,
            'device'     => (string) ($result['name'] ?? $result['target_name'] ?? ''),
            'sent'       => $result['sent'] ?? null,
            'reachable'  => $result['reachable'] ?? null,
            'elapsed_s'  => $result['elapsed_s'] ?? null,
            'result'     => $result,
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>|null
     */
    private function salvo(array $row): ?array
    {
        $slug = (string) ($row['slug'] ?? '');
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9-]{0,80}$/', $slug) !== 1) {
            return null;
        }
        $steps = [];
        foreach (is_array($row['steps'] ?? null) ? $row['steps'] : [] as $step) {
            if (is_array($step)) {
                $steps[] = $step;
            }
        }

        return [
            'id'         => (int) ($row['id'] ?? 0),
            'name'       => (string) ($row['name'] ?? $slug),
            'slug'       => $slug,
            'steps'      => $steps,
            'on_error'   => (string) ($row['on_error'] ?? ''),
            'schedule'   => $row['schedule'] ?? null,
            'last_run'   => is_array($row['last_run'] ?? null) ? $row['last_run'] : null,
            'created_at' => isset($row['created_at']) ? (string) $row['created_at'] : null,
            'updated_at' => isset($row['updated_at']) ? (string) $row['updated_at'] : null,
        ];
    }

    /**
     * @param array{key_id?: int|null, ip?: string|null, user_agent?: string|null} $stamp
     */
    private function auditSalvo(int $userId, string $actor, ?string $tool, string $slug, bool $ok, array $stamp, string $detail): void
    {
        $extra = $stamp;
        unset($extra['verb']);
        $extra['entity'] = 'wake_hub';
        $extra['salvo'] = $slug;
        $extra['action'] = 'run';
        $extra['ok'] = $ok;
        $note = trim($detail);
        if ($note !== '' && !str_contains($note, 'Bearer ')) {
            $extra['detail'] = mb_substr($this->redactNote($note), 0, 160);
        }
        $this->audit->record($userId, $actor, $tool, 'wakehub.run', 'wakehub:salvo:' . $slug, $extra);
    }

    private function record(int $userId, string $actor, ?string $tool, WakeHubTarget $target, string $action, bool $ok, array $stamp, string $detail): void
    {
        $extra = $stamp;
        unset($extra['verb']);
        $extra['entity'] = 'wake_hub';
        $extra['device_id'] = $target->ref;
        $extra['type'] = $target->kind;
        $extra['hub_id'] = $target->outlet ?? $target->id;
        $extra['action'] = $action;
        $extra['ok'] = $ok;
        $note = trim($detail);
        if ($note !== '' && !str_contains($note, 'Bearer ')) {
            $extra['detail'] = mb_substr($this->redactNote($note), 0, 160);
        }
        $this->audit->record($userId, $actor, $tool, 'wakehub.' . $action, 'wakehub:' . $target->ref, $extra);
    }

    private function redactNote(string $note): string
    {
        return (string) (preg_replace('/Bearer\s+\S+/i', 'Bearer [redacted]', $note) ?? $note);
    }
}
