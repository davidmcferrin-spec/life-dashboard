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
            $item['tags'] = self::tagsOf($row);
            $out[] = $item;
        }
        foreach (['amt' => '/api/v1/amt', 'plug' => '/api/v1/plugs', 'jetkvm' => '/api/v1/jetkvm', 'ups' => '/api/v1/ups', 'roku' => '/api/v1/rokus', 'samsung' => '/api/v1/samsung', 'android_tv' => '/api/v1/android-tvs'] as $kind => $path) {
            foreach ($this->rows($client, $path) as $row) {
                $item = $this->item($kind, $row, false);
                if ($item !== null) {
                    $item['tags'] = self::tagsOf($row);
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
            $pdu['tags'] = self::tagsOf($row);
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
                    'tags'      => self::tagsOf($outlet),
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
        try {
            $status = $this->client($userId)->statusOf($parsed);
        } catch (WakeHubException $e) {
            if (in_array($parsed->kind, ['samsung', 'android_tv'], true)) {
                throw $this->olderOr($e);
            }
            throw $e;
        }

        $out = $this->outcome($parsed, 'status', $status);
        $out['state'] = WakeHubState::of($parsed->kind, $status);
        $audio = WakeHubVolume::of($parsed->kind, $status);
        $out['volume'] = $audio['volume'];
        $out['mute'] = $audio['mute'];
        $out['supports_volume'] = $audio['supports'];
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
        $out = $this->outcome($parsed, 'wake', $result);
        $out['attempts'] = (int) ($result['attempts'] ?? 1);

        return $out;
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
            throw ValidationException::withFields(['method' => 'method must be auto, wol, pdu, amt, jetkvm, plug, ups, roku, samsung, or android_tv.']);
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
            if (in_array($parsed->kind, ['samsung', 'android_tv'], true)) {
                throw $this->olderOr($e);
            }
            throw $e;
        }
        $this->record($userId, $actor, $tool, $parsed, $action, true, $stamp, $method);
        $out = $this->outcome($parsed, $action, $result);
        if ($action === 'on') {
            $out['attempts'] = (int) ($result['attempts'] ?? 1);
        }

        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    public function apps(int $userId, int|string $target): array
    {
        $parsed = $this->tv($target, ['roku', 'android_tv'], 'Apps');
        $path = $parsed->kind === 'roku'
            ? '/api/v1/rokus/' . $parsed->id . '/apps'
            : '/api/v1/android-tvs/' . $parsed->id . '/apps';

        return $this->remoteRead($userId, $parsed, $path);
    }

    /**
     * @return array<string, mixed>
     */
    public function activeApp(int $userId, int|string $target): array
    {
        $parsed = $this->tv($target, ['roku'], 'The active app');

        return $this->remoteRead($userId, $parsed, '/api/v1/rokus/' . $parsed->id . '/active-app');
    }

    /**
     * @return array<string, mixed>
     */
    public function media(int $userId, int|string $target): array
    {
        $parsed = $this->tv($target, ['roku'], 'Now playing');

        return $this->remoteRead($userId, $parsed, '/api/v1/rokus/' . $parsed->id . '/media');
    }

    /**
     * @return array<string, mixed>
     */
    public function channels(int $userId, int|string $target): array
    {
        $parsed = $this->tv($target, ['roku'], 'Channels');

        return $this->remoteRead($userId, $parsed, '/api/v1/rokus/' . $parsed->id . '/channels');
    }

    /**
     * @return array<string, mixed>
     */
    public function deviceInfo(int $userId, int|string $target): array
    {
        $parsed = $this->tv($target, ['roku', 'android_tv'], 'Device info');
        $path = $parsed->kind === 'roku'
            ? '/api/v1/rokus/' . $parsed->id . '/device-info'
            : '/api/v1/android-tvs/' . $parsed->id . '/device-info';

        return $this->remoteRead($userId, $parsed, $path);
    }

    /**
     * @return array{device_id: string, type: string, hub_id: int, app_id: string, content_type: string, size: int, data_base64: string}
     */
    public function icon(int $userId, int|string $target, mixed $appId): array
    {
        $parsed = $this->tv($target, ['roku'], 'App icons');
        $checked = WakeHubRemote::rokuAppId($appId);
        $cached = $this->iconCache($userId, $parsed->id, $checked);
        if ($cached !== null) {
            return ['device_id' => $parsed->ref, 'type' => $parsed->kind, 'hub_id' => $parsed->id] + $cached;
        }
        $payload = $this->remoteRead($userId, $parsed, '/api/v1/rokus/' . $parsed->id . '/icon?app_id=' . rawurlencode($checked), WakeHubClient::ICON_HTTP_MAX);
        $icon = WakeHubRemote::icon($payload + ['app_id' => $checked]);
        $this->storeIcon($userId, $parsed->id, $icon);

        return [
            'device_id' => $parsed->ref,
            'type' => $parsed->kind,
            'hub_id' => $parsed->id,
            'app_id' => $icon['app_id'],
            'content_type' => $icon['content_type'],
            'size' => $icon['size'],
            'data_base64' => base64_encode($icon['bytes']),
        ];
    }

    /**
     * @param array<string, mixed> $input
     * @param array<string, mixed> $stamp
     * @return array<string, mixed>
     */
    public function key(int $userId, int|string $target, array $input, string $actor, ?string $tool, array $stamp): array
    {
        $parsed = $this->tv($target, ['roku', 'samsung', 'android_tv'], 'Remote keys');
        $packed = WakeHubRemote::keys($parsed->kind, $input);
        if ($parsed->kind === 'samsung') {
            $result = [];
            foreach ($packed['keys'] as $one) {
                $result = $this->remoteWrite($userId, $parsed, '/api/v1/samsung/' . $parsed->id . '/key', ['key' => $one], 'key', $actor, $tool, $stamp);
            }

            return $result + ['device_id' => $parsed->ref, 'keys' => $packed['keys']];
        }
        $body = [
            'event' => $packed['event'],
            'delay_ms' => $packed['delay_ms'],
            'confirm' => $packed['confirm'],
        ];
        if (count($packed['keys']) === 1) {
            $body['key'] = $packed['keys'][0];
        } else {
            $body['keys'] = $packed['keys'];
        }
        $path = $parsed->kind === 'roku'
            ? '/api/v1/rokus/' . $parsed->id . '/key'
            : '/api/v1/android-tvs/' . $parsed->id . '/key';

        return $this->remoteWrite($userId, $parsed, $path, $body, 'key', $actor, $tool, $stamp);
    }

    /**
     * @param array<string, mixed> $input
     * @param array<string, mixed> $stamp
     * @return array<string, mixed>
     */
    public function text(int $userId, int|string $target, array $input, string $actor, ?string $tool, array $stamp): array
    {
        $parsed = $this->tv($target, ['roku', 'android_tv'], 'Text');
        $text = WakeHubRemote::text($parsed->kind, $input['text'] ?? '');
        $body = ['text' => $text];
        if ($parsed->kind === 'roku') {
            $body['delay_ms'] = WakeHubRemote::delay('roku', $input['delay_ms'] ?? null, 40, 100);
        }
        $path = $parsed->kind === 'roku'
            ? '/api/v1/rokus/' . $parsed->id . '/text'
            : '/api/v1/android-tvs/' . $parsed->id . '/text';

        return $this->remoteWrite($userId, $parsed, $path, $body, 'text', $actor, $tool, $stamp);
    }

    /**
     * @param array<string, mixed> $input
     * @param array<string, mixed> $stamp
     * @return array<string, mixed>
     */
    public function launch(int $userId, int|string $target, array $input, string $actor, ?string $tool, array $stamp): array
    {
        $parsed = $this->tv($target, ['roku', 'android_tv'], 'Launch');
        $asked = trim((string) ($input['app_id'] ?? $input['app'] ?? ''));
        if (!WakeHubRemote::looksLikeAppId($parsed->kind, $asked)) {
            $listed = $this->apps($userId, $parsed->ref);
            $asked = WakeHubRemote::resolveApp($parsed->kind, is_array($listed['apps'] ?? null) ? $listed['apps'] : [], $asked);
        }
        if ($parsed->kind === 'roku') {
            $body = ['app_id' => WakeHubRemote::rokuAppId($asked)];
            if (isset($input['content_id']) && $input['content_id'] !== '' && $input['content_id'] !== null) {
                $body['content_id'] = WakeHubRemote::contentId($input['content_id']);
            }
            if (isset($input['media_type']) && $input['media_type'] !== '' && $input['media_type'] !== null) {
                $body['media_type'] = WakeHubRemote::mediaType($input['media_type']);
            }

            return $this->remoteWrite($userId, $parsed, '/api/v1/rokus/' . $parsed->id . '/launch', $body, 'launch', $actor, $tool, $stamp);
        }

        return $this->remoteWrite(
            $userId,
            $parsed,
            '/api/v1/android-tvs/' . $parsed->id . '/launch',
            ['app' => WakeHubRemote::androidLaunch($asked)],
            'launch',
            $actor,
            $tool,
            $stamp
        );
    }

    /**
     * @param array<string, mixed> $stamp
     * @return array<string, mixed>
     */
    public function install(int $userId, int|string $target, mixed $appId, string $actor, ?string $tool, array $stamp): array
    {
        $parsed = $this->tv($target, ['roku'], 'Install');

        return $this->remoteWrite($userId, $parsed, '/api/v1/rokus/' . $parsed->id . '/install', ['app_id' => WakeHubRemote::rokuAppId($appId)], 'install', $actor, $tool, $stamp);
    }

    /**
     * @param array<string, mixed> $input
     * @param array<string, mixed> $stamp
     * @return array<string, mixed>
     */
    public function input(int $userId, int|string $target, array $input, string $actor, ?string $tool, array $stamp): array
    {
        $parsed = $this->tv($target, ['roku'], 'Input');

        return $this->remoteWrite($userId, $parsed, '/api/v1/rokus/' . $parsed->id . '/input', ['params' => WakeHubRemote::inputParams($input['params'] ?? null)], 'input', $actor, $tool, $stamp);
    }

    /**
     * @param array<string, mixed> $input
     * @param array<string, mixed> $stamp
     * @return array<string, mixed>
     */
    public function search(int $userId, int|string $target, array $input, string $actor, ?string $tool, array $stamp): array
    {
        $parsed = $this->tv($target, ['roku'], 'Search');
        $body = WakeHubRemote::search($input['keyword'] ?? '', $input['type'] ?? null, $input['title'] ?? null, $input['season'] ?? null);

        return $this->remoteWrite($userId, $parsed, '/api/v1/rokus/' . $parsed->id . '/search', $body, 'search', $actor, $tool, $stamp);
    }

    /**
     * @param array<string, mixed> $input
     * @param array<string, mixed> $stamp
     * @return array<string, mixed>
     */
    public function tune(int $userId, int|string $target, array $input, string $actor, ?string $tool, array $stamp): array
    {
        $parsed = WakeHubTarget::parse($target);
        if (!in_array($parsed->kind, ['roku', 'samsung', 'android_tv'], true)) {
            throw ValidationException::withFields(['device_id' => WakeHubRemote::CANNOT_TUNE]);
        }
        $channel = WakeHubRemote::channel($input['channel'] ?? '');
        $app = trim((string) ($input['app'] ?? $input['app_id'] ?? ''));
        if ($app !== '' && $parsed->kind !== 'samsung') {
            $this->launch($userId, $parsed->ref, ['app' => $app, 'app_id' => $app], $actor, $tool, $stamp);
        }
        if ($parsed->kind === 'roku') {
            // Lit_ keys type into an on-screen keyboard. The hub launches tvinput.dtv with the channel.
            try {
                $result = $this->client($userId)->post('/api/v1/rokus/' . $parsed->id . '/tune', ['channel' => $channel], WakeHubClient::TIMEOUT_POWER);
            } catch (WakeHubException $e) {
                $this->record($userId, $actor, $tool, $parsed, 'tune', false, $stamp, $e->getMessage());
                throw WakeHubRemote::rokuTuneOlder($e) ? WakeHubRemote::rokuTuneMissing() : $e;
            }
            $this->record($userId, $actor, $tool, $parsed, 'tune', true, $stamp, 'tune');

            return ['device_id' => $parsed->ref, 'type' => $parsed->kind, 'hub_id' => $parsed->id] + $result + ['channel' => $channel, 'method' => 'hub'];
        }
        $keys = WakeHubRemote::tuneKeys($parsed->kind, $channel);
        if ($parsed->kind === 'android_tv' && str_contains($channel, '.')) {
            $this->text($userId, $parsed->ref, ['text' => $channel], $actor, $tool, $stamp);

            return $this->key($userId, $parsed->ref, ['key' => 'Enter', 'confirm' => false], $actor, $tool, $stamp) + ['channel' => $channel, 'method' => 'text'];
        }
        $result = $this->key($userId, $parsed->ref, ['keys' => $keys, 'confirm' => false], $actor, $tool, $stamp);

        return $result + ['channel' => $channel, 'method' => $parsed->kind === 'android_tv' && str_contains($channel, '.') ? 'text' : 'keys'];
    }

    /**
     * @param array<string, mixed> $stamp
     * @return array<string, mixed>
     */
    public function pair(int $userId, int|string $target, string $actor, ?string $tool, array $stamp): array
    {
        $parsed = $this->tv($target, ['samsung', 'android_tv'], 'Pairing');
        $path = $parsed->kind === 'samsung'
            ? '/api/v1/samsung/' . $parsed->id . '/pair'
            : '/api/v1/android-tvs/' . $parsed->id . '/pair';

        return $this->remoteWrite($userId, $parsed, $path, [], 'pair', $actor, $tool, $stamp);
    }

    /**
     * @param array<string, mixed> $input
     * @param array<string, mixed> $stamp
     * @return array<string, mixed>
     */
    public function remotePair(int $userId, int|string $target, array $input, string $actor, ?string $tool, array $stamp): array
    {
        $parsed = $this->tv($target, ['android_tv'], 'Remote pairing');
        $code = WakeHubRemote::pairCode($input['code'] ?? null);
        $body = $code === null ? [] : ['code' => $code];

        return $this->remoteWrite($userId, $parsed, '/api/v1/android-tvs/' . $parsed->id . '/remote-pair', $body, 'remote-pair', $actor, $tool, $stamp);
    }

    /**
     * @param list<string> $kinds
     */
    private function tv(int|string $target, array $kinds, string $what): WakeHubTarget
    {
        $parsed = WakeHubTarget::parse($target);
        if (!in_array($parsed->kind, $kinds, true)) {
            throw ValidationException::withFields(['device_id' => $what . ' is for ' . implode(' or ', $kinds) . '.']);
        }

        return $parsed;
    }

    /**
     * @return array<string, mixed>
     */
    private function remoteRead(int $userId, WakeHubTarget $parsed, string $path, ?int $maxBody = null): array
    {
        try {
            $result = $this->client($userId)->get($path, $maxBody);
        } catch (WakeHubException $e) {
            throw $this->olderOr($e);
        }

        return ['device_id' => $parsed->ref, 'type' => $parsed->kind, 'hub_id' => $parsed->id] + $result;
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, mixed> $stamp
     * @return array<string, mixed>
     */
    private function remoteWrite(int $userId, WakeHubTarget $parsed, string $path, array $body, string $action, string $actor, ?string $tool, array $stamp): array
    {
        try {
            $result = $this->client($userId)->post($path, $body, WakeHubClient::TIMEOUT_POWER);
        } catch (WakeHubException $e) {
            $this->record($userId, $actor, $tool, $parsed, $action, false, $stamp, $e->getMessage());
            throw $this->olderOr($e);
        }
        $this->record($userId, $actor, $tool, $parsed, $action, true, $stamp, $action);

        return ['device_id' => $parsed->ref, 'type' => $parsed->kind, 'hub_id' => $parsed->id] + $result;
    }

    private function olderOr(WakeHubException $e): WakeHubException
    {
        return WakeHubRemote::older($e) ? WakeHubRemote::missing() : $e;
    }

    /**
     * @return array{app_id: string, content_type: string, size: int, data_base64: string}|null
     */
    private function iconCache(int $userId, int $rokuId, string $appId): ?array
    {
        $file = $this->iconPath($userId, $rokuId, $appId);
        if (is_file($file) && (time() - (int) filemtime($file)) > 86400) {
            @unlink($file);
            @unlink($file . '.type');
        }
        if (!is_file($file)) {
            return null;
        }
        $bytes = (string) file_get_contents($file);
        $typeFile = $file . '.type';
        $type = is_file($typeFile) ? trim((string) file_get_contents($typeFile)) : '';
        try {
            $icon = WakeHubRemote::icon(['app_id' => $appId, 'content_type' => $type, 'data_base64' => base64_encode($bytes)]);
        } catch (WakeHubException) {
            return null;
        }

        return [
            'app_id' => $icon['app_id'],
            'content_type' => $icon['content_type'],
            'size' => $icon['size'],
            'data_base64' => base64_encode($icon['bytes']),
        ];
    }

    /**
     * @param array{app_id: string, content_type: string, size: int, bytes: string} $icon
     */
    private function storeIcon(int $userId, int $rokuId, array $icon): void
    {
        $file = $this->iconPath($userId, $rokuId, $icon['app_id']);
        $dir = dirname($file);
        if (!is_dir($dir) && !@mkdir($dir, 0770, true) && !is_dir($dir)) {
            return;
        }
        @file_put_contents($file, $icon['bytes']);
        @file_put_contents($file . '.type', $icon['content_type']);
        $this->trimIconCache($userId);
    }

    private function trimIconCache(int $userId): void
    {
        $root = defined('STORAGE_DIR') ? STORAGE_DIR : sys_get_temp_dir();
        $dir = $root . '/cache/wakehub-icons/' . $userId;
        if (!is_dir($dir)) {
            return;
        }
        $files = [];
        $bytes = 0;
        $walk = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
        foreach ($walk as $one) {
            if (!$one->isFile() || str_ends_with($one->getFilename(), '.type')) {
                continue;
            }
            $path = $one->getPathname();
            if ((time() - (int) $one->getMTime()) > 86400) {
                @unlink($path);
                @unlink($path . '.type');
                continue;
            }
            $size = (int) $one->getSize() + (is_file($path . '.type') ? (int) filesize($path . '.type') : 0);
            $files[] = ['path' => $path, 'mtime' => (int) $one->getMTime(), 'size' => $size];
            $bytes += $size;
        }
        usort($files, static fn (array $a, array $b): int => $a['mtime'] <=> $b['mtime']);
        while ($files !== [] && (count($files) > 64 || $bytes > 2097152)) {
            $old = array_shift($files);
            @unlink($old['path']);
            @unlink($old['path'] . '.type');
            $bytes -= $old['size'];
        }
    }

    private function iconPath(int $userId, int $rokuId, string $appId): string
    {
        $root = defined('STORAGE_DIR') ? STORAGE_DIR : sys_get_temp_dir();

        return $root . '/cache/wakehub-icons/' . $userId . '/' . $rokuId . '/' . $appId;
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

        return new WakeHubClient($creds['base_url'], $creds['token'], $this->transport, [
            'attempts' => $creds['retry_attempts'],
            'backoff_ms' => $creds['retry_backoff_ms'],
            'budget_ms' => $creds['retry_budget_s'] * 1000,
        ]);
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
     * Which devices belong to a salvo or a tag, and which salvos and tags a device is in.
     *
     * @param array<string, mixed> $query
     * @return array<string, mixed>
     */
    public function membership(int $userId, array $query): array
    {
        $devices = $this->devices($userId)['devices'];
        $salvos = $this->salvos($userId)['salvos'];
        $tags = $this->client($userId)->tags();
        foreach ($devices as $device) {
            foreach ($device['tags'] ?? [] as $tag) {
                if (is_string($tag) && $tag !== '' && !in_array($tag, $tags, true)) {
                    $tags[] = $tag;
                }
            }
        }
        $deviceId = trim((string) ($query['device_id'] ?? ''));
        $salvo = trim((string) ($query['salvo'] ?? ''));
        $tag = trim((string) ($query['tag'] ?? ''));
        $byId = [];
        foreach ($devices as $device) {
            $byId[(string) $device['id']] = $device;
        }
        if ($deviceId !== '') {
            $parsed = WakeHubTarget::parse($deviceId);
            $row = $byId[$parsed->ref] ?? throw new WakeHubException('That Wake Hub device was not found.', 'not_found', 404);
            $inSalvos = [];
            foreach ($salvos as $one) {
                if ($this->salvoHas($one, $parsed->ref, $row['tags'] ?? [])) {
                    $inSalvos[] = ['slug' => $one['slug'], 'name' => $one['name']];
                }
            }

            return ['device_id' => $parsed->ref, 'tags' => $row['tags'] ?? [], 'salvos' => $inSalvos];
        }
        if ($salvo !== '') {
            $found = null;
            foreach ($salvos as $one) {
                if ($one['slug'] === $salvo) {
                    $found = $one;
                    break;
                }
            }
            if ($found === null) {
                throw new WakeHubException('That Wake Hub salvo was not found.', 'not_found', 404);
            }

            return ['salvo' => $found['slug'], 'name' => $found['name'], 'devices' => $this->salvoDevices($found, $devices), 'tags' => $this->salvoTags($found)];
        }
        if ($tag !== '') {
            $want = mb_strtolower(ltrim($tag, '#'));
            $members = [];
            foreach ($devices as $device) {
                foreach ($device['tags'] ?? [] as $owned) {
                    if (mb_strtolower(ltrim((string) $owned, '#')) === $want) {
                        $members[] = ['id' => $device['id'], 'name' => $device['name'], 'type' => $device['type']];
                        break;
                    }
                }
            }
            $inSalvos = [];
            foreach ($salvos as $one) {
                if (in_array($want, array_map(static fn (string $one): string => mb_strtolower(ltrim($one, '#')), $this->salvoTags($one)), true)) {
                    $inSalvos[] = ['slug' => $one['slug'], 'name' => $one['name']];
                }
            }

            return ['tag' => $tag, 'devices' => $members, 'salvos' => $inSalvos];
        }

        return [
            'tags' => array_map(function (string $name) use ($devices, $salvos): array {
                $want = mb_strtolower(ltrim($name, '#'));
                $members = [];
                foreach ($devices as $device) {
                    foreach ($device['tags'] ?? [] as $owned) {
                        if (mb_strtolower(ltrim((string) $owned, '#')) === $want) {
                            $members[] = $device['id'];
                            break;
                        }
                    }
                }
                $in = [];
                foreach ($salvos as $one) {
                    if (in_array($want, array_map(static fn (string $tag): string => mb_strtolower(ltrim($tag, '#')), $this->salvoTags($one)), true)) {
                        $in[] = $one['slug'];
                    }
                }

                return ['tag' => $name, 'devices' => $members, 'salvos' => $in];
            }, $tags),
            'salvos' => array_map(fn (array $one): array => ['slug' => $one['slug'], 'name' => $one['name'], 'devices' => array_column($this->salvoDevices($one, $devices), 'id'), 'tags' => $this->salvoTags($one)], $salvos),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function volume(int $userId, int|string $target): array
    {
        $status = $this->status($userId, $target);
        if (!in_array($status['type'], WakeHubVolume::TV, true) && ($status['supports_volume'] ?? false) !== true) {
            throw ValidationException::withFields(['device_id' => 'Volume is for a Roku, Samsung, or Android TV.']);
        }

        return [
            'device_id' => $status['device_id'],
            'type' => $status['type'],
            'volume' => $status['volume'],
            'mute' => $status['mute'],
            'supports_volume' => $status['supports_volume'],
        ];
    }

    /**
     * @param array<string, mixed> $input
     * @param array<string, mixed> $stamp
     * @return array<string, mixed>
     */
    public function setVolume(int $userId, int|string $target, array $input, string $actor, ?string $tool, array $stamp): array
    {
        $parsed = $this->tv($target, WakeHubVolume::TV, 'Volume');
        $action = strtolower(trim((string) ($input['action'] ?? '')));
        if (!in_array($action, WakeHubVolume::ACTIONS, true)) {
            throw ValidationException::withFields(['action' => 'action must be set, up, down, mute, or unmute.']);
        }
        $now = $this->volume($userId, $parsed->ref);
        if ($action === 'mute' && $now['mute'] === true) {
            return $now + ['action' => $action, 'unchanged' => true];
        }
        if ($action === 'unmute' && $now['mute'] === false) {
            return $now + ['action' => $action, 'unchanged' => true];
        }
        if (($action === 'mute' || $action === 'unmute') && $now['mute'] === null) {
            throw new WakeHubException('This TV does not report mute, so a mute key could turn the sound the wrong way.', 'wakehub_invalid', 422);
        }
        if ($action === 'set') {
            return $this->stepVolume($userId, $parsed, $now, $input, $actor, $tool, $stamp);
        }
        $this->key($userId, $parsed->ref, ['keys' => [WakeHubVolume::key($parsed->kind, $action)], 'confirm' => true], $actor, $tool, $stamp);
        $after = $this->volume($userId, $parsed->ref);

        return $after + ['action' => $action, 'unchanged' => false];
    }

    /**
     * A remote accepts at most 16 keys at once, so a longer move is sent in batches.
     *
     * @param array<string, mixed> $now
     * @param array<string, mixed> $input
     * @param array<string, mixed> $stamp
     * @return array<string, mixed>
     */
    private function stepVolume(int $userId, WakeHubTarget $parsed, array $now, array $input, string $actor, ?string $tool, array $stamp): array
    {
        $want = filter_var($input['volume'] ?? null, FILTER_VALIDATE_INT);
        if ($want === false || $want < 0 || $want > 100) {
            throw ValidationException::withFields(['volume' => 'volume must be 0 to 100.']);
        }
        if ($now['volume'] === null) {
            throw new WakeHubException('This TV does not report its volume. Use up, down, mute, or unmute.', 'wakehub_invalid', 422);
        }
        if ($now['volume'] === $want) {
            return $now + ['action' => 'set', 'unchanged' => true];
        }
        $after = $now;
        for ($batch = 0; $batch < 8 && $after['volume'] !== $want; $batch++) {
            $step = $want > $after['volume'] ? 'up' : 'down';
            $keys = array_fill(0, min(WakeHubRemote::KEY_SEQUENCE_MAX, abs($want - $after['volume'])), WakeHubVolume::key($parsed->kind, $step));
            $this->key($userId, $parsed->ref, ['keys' => $keys, 'confirm' => true], $actor, $tool, $stamp);
            $seen = $this->volume($userId, $parsed->ref);
            if ($seen['volume'] === null || $seen['volume'] === $after['volume']) {
                throw new WakeHubException(
                    'The volume reached ' . ($seen['volume'] ?? $after['volume']) . ', not ' . $want . '.',
                    'wakehub_invalid',
                    422,
                    ['volume' => $seen['volume'] ?? $after['volume'], 'wanted' => $want]
                );
            }
            $after = $seen;
        }
        if ($after['volume'] !== $want) {
            throw new WakeHubException(
                'The volume reached ' . $after['volume'] . ', not ' . $want . '.',
                'wakehub_invalid',
                422,
                ['volume' => $after['volume'], 'wanted' => $want]
            );
        }

        return $after + ['action' => 'set', 'unchanged' => false];
    }

    /**
     * @param array<string, mixed> $row
     * @return list<string>
     */
    private static function tagsOf(array $row): array
    {
        $tags = [];
        foreach (is_array($row['tags'] ?? null) ? $row['tags'] : [] as $tag) {
            if (is_string($tag) && trim($tag) !== '') {
                $tags[] = trim($tag);
            }
        }

        return $tags;
    }

    /**
     * @param array<string, mixed> $salvo
     * @param list<string> $tags
     */
    private function salvoHas(array $salvo, string $deviceId, array $tags): bool
    {
        foreach ($this->salvoDevices($salvo, [['id' => $deviceId, 'name' => '', 'type' => '', 'tags' => $tags]]) as $one) {
            if ($one['id'] === $deviceId) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $salvo
     * @param list<array<string, mixed>> $devices
     * @return list<array{id: string, name: string, type: string}>
     */
    private function salvoDevices(array $salvo, array $devices): array
    {
        $want = [];
        $tags = array_map(static fn (string $tag): string => mb_strtolower(ltrim($tag, '#')), $this->salvoTags($salvo));
        foreach (is_array($salvo['steps'] ?? null) ? $salvo['steps'] : [] as $step) {
            if (!is_array($step)) {
                continue;
            }
            $kind = (string) ($step['target_kind'] ?? '');
            $id = $step['target_id'] ?? null;
            if ($kind !== '' && $kind !== 'tag' && is_numeric($id)) {
                $want[] = $kind === 'device' ? (string) (int) $id : $kind . ':' . (int) $id;
                if ($kind === 'outlet' && isset($step['pdu_id'])) {
                    $want[] = 'pdu:' . (int) $step['pdu_id'] . ':' . (int) $id;
                }
            }
        }
        $out = [];
        $seen = [];
        foreach ($devices as $device) {
            $id = (string) ($device['id'] ?? '');
            $owned = array_map(static fn (string $tag): string => mb_strtolower(ltrim($tag, '#')), is_array($device['tags'] ?? null) ? $device['tags'] : []);
            if ($id === '' || isset($seen[$id])) {
                continue;
            }
            if (in_array($id, $want, true) || array_intersect($tags, $owned) !== []) {
                $seen[$id] = true;
                $out[] = ['id' => $id, 'name' => (string) ($device['name'] ?? ''), 'type' => (string) ($device['type'] ?? '')];
            }
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $salvo
     * @return list<string>
     */
    private function salvoTags(array $salvo): array
    {
        $tags = [];
        foreach (is_array($salvo['steps'] ?? null) ? $salvo['steps'] : [] as $step) {
            if (!is_array($step) || ($step['target_kind'] ?? '') !== 'tag') {
                continue;
            }
            foreach (is_array($step['tags'] ?? null) ? $step['tags'] : [] as $tag) {
                if (is_string($tag) && trim($tag) !== '' && !in_array($tag, $tags, true)) {
                    $tags[] = trim($tag);
                }
            }
        }

        return $tags;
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
