<?php

declare(strict_types=1);

namespace Dashboard\Automation;

use Dashboard\Api\V1\Scope;
use Dashboard\Assist\AssistService;
use Dashboard\Assist\FactAccess;
use Dashboard\Auth\ApiTokenService;
use Dashboard\Clock\TimerService;
use Dashboard\Config;
use Dashboard\DB\Database;
use Dashboard\Health\WaterLog;
use Dashboard\Home\HomeAssistant;
use Dashboard\Homelab\HomelabService;
use Dashboard\Homelab\Unraid;
use Dashboard\Notification\NotificationService;
use Dashboard\Spotify\SpotifyException;
use Dashboard\Spotify\SpotifyService;
use Dashboard\Support\Clock;
use Dashboard\Support\HttpClient;
use Dashboard\Support\NotFoundException;
use Dashboard\Support\ValidationException;
use Dashboard\Tracking\Services;
use Dashboard\WakeHub\WakeHubActions;
use Dashboard\WakeHub\WakeHubService;
use Dashboard\WakeHub\WakeHubTarget;

/**
 * What a step can do. Each asks the person first unless the step says just_do. Telling them something and
 * asking the assistant change nothing, so they never ask. To add one: a row in KINDS, a case in run(), and
 * words in say(). The page draws its form from KINDS.
 */
final class Actions
{
    /**
     * A field is [key, label, type, required]. Types text and long can hold {values}. The rest is picked.
     */
    public const KINDS = [
        'notify' => ['label' => 'Tell me', 'scope' => 'notifications:write', 'fields' => [['title', 'What to say', 'text', true], ['body', 'More text', 'long', false], ['web', 'Dashboard', 'on', false], ['phone', 'Phone', 'on', false], ['urgent', 'Pop up on the phone', 'off', false], ['pod', 'Voice pod', 'off', false]]],
        'home' => ['label' => 'Home Assistant', 'scope' => 'homeassistant:write', 'admin' => true, 'fields' => [['entity_id', 'What', 'entity', false], ['service', 'Do', 'service', true], ['data', 'Settings', 'data', false]]],
        'ha_set_state' => ['label' => 'Set a Home Assistant state', 'scope' => 'homeassistant:write', 'admin' => true, 'fields' => [['entity_id', 'Entity', 'entity', true], ['state', 'State', 'text', true], ['data', 'Attributes', 'data', false]]],
        'ha_delete_state' => ['label' => 'Delete a Home Assistant state', 'scope' => 'homeassistant:write', 'admin' => true, 'fields' => [['entity_id', 'Entity', 'entity', true]]],
        'ha_event' => ['label' => 'Fire a Home Assistant event', 'scope' => 'homeassistant:write', 'admin' => true, 'fields' => [['event_type', 'Event', 'text', true], ['data', 'Data', 'data', false]]],
        'ha_template' => ['label' => 'Render a Home Assistant template', 'scope' => 'homeassistant:write', 'admin' => true, 'fields' => [['template', 'Template', 'long', true], ['save_as', 'Name for the answer', 'name', false]]],
        'ha_check_config' => ['label' => 'Check Home Assistant config', 'scope' => 'homeassistant:write', 'admin' => true, 'fields' => []],
        'ha_intent' => ['label' => 'Run a Home Assistant intent', 'scope' => 'homeassistant:write', 'admin' => true, 'fields' => [['name', 'Intent', 'text', true], ['data', 'Data', 'data', false]]],
        'ha_request' => ['label' => 'Call a Home Assistant address', 'scope' => 'homeassistant:write', 'admin' => true, 'fields' => [['method', 'Method', ['GET' => 'Read', 'POST' => 'Write', 'PUT' => 'Put', 'PATCH' => 'Patch', 'DELETE' => 'Delete'], true], ['path', 'Address', 'text', true], ['data', 'Body', 'data', false]]],
        'ha_command' => ['label' => 'Send a Home Assistant command', 'scope' => 'homeassistant:write', 'admin' => true, 'fields' => [['type', 'Command', 'text', true], ['data', 'Data', 'data', false]]],
        'salvo' => ['label' => 'Wake Hub salvo', 'scope' => 'wakehub:write', 'fields' => [['slug', 'Salvo', 'salvo', true]]],
        'wake' => ['label' => 'Wake Hub device', 'scope' => 'wakehub:write', 'fields' => [['target', 'Device', 'target', true], ['action', 'Do', ['wake' => 'Wake', 'on' => 'Turn on', 'off' => 'Turn off', 'cycle' => 'Power cycle', 'reboot' => 'Reboot', 'shutdown' => 'Shut down', 'set' => 'Set the light'], true], ['method', 'How', ['auto' => 'Auto', 'wol' => 'Wake-on-LAN', 'pdu' => 'PDU', 'amt' => 'AMT', 'jetkvm' => 'JetKVM', 'plug' => 'Plug', 'ups' => 'UPS', 'roku' => 'Roku', 'samsung' => 'Samsung', 'android_tv' => 'Android TV'], false], ['light', 'Light settings', 'data', false]]],
        'wake_read' => ['label' => 'Read Wake Hub', 'scope' => 'wakehub:read', 'fields' => [['what', 'Read', ['settings' => 'Settings', 'test' => 'Test the connection', 'devices' => 'Devices', 'salvos' => 'Salvos', 'membership' => 'Salvo and tag membership', 'status' => 'Status', 'volume' => 'Volume', 'power_log' => 'Power log', 'metrics' => 'Metrics', 'apps' => 'Apps', 'active_app' => 'Active app', 'icon' => 'App icon', 'media' => 'Now playing', 'channels' => 'Channels', 'device_info' => 'Device info'], true], ['target', 'Device', 'target', false], ['salvo', 'Salvo', 'text', false], ['tag', 'Tag', 'text', false], ['app_id', 'App id', 'text', false], ['save_as', 'Name for the answer', 'name', false]]],
        'tv_key' => ['label' => 'TV remote key', 'scope' => 'wakehub:write', 'fields' => [['target', 'TV', 'target', true], ['key', 'Key', 'text', false], ['keys', 'Key sequence', 'text', false]]],
        'tv_text' => ['label' => 'TV text', 'scope' => 'wakehub:write', 'fields' => [['target', 'TV', 'target', true], ['text', 'Text', 'text', true]]],
        'tv_launch' => ['label' => 'Open a TV app', 'scope' => 'wakehub:write', 'fields' => [['target', 'TV', 'target', true], ['app', 'App id, package, or name', 'text', true]]],
        'tv_install' => ['label' => 'Install a Roku channel', 'scope' => 'wakehub:write', 'fields' => [['target', 'TV', 'target', true], ['app_id', 'App id', 'text', true]]],
        'tv_input' => ['label' => 'Roku input', 'scope' => 'wakehub:write', 'fields' => [['target', 'TV', 'target', true], ['params', 'Parameters', 'data', true]]],
        'tv_search' => ['label' => 'Roku search', 'scope' => 'wakehub:write', 'fields' => [['target', 'TV', 'target', true], ['keyword', 'Keyword', 'text', true], ['type', 'Type', 'text', false], ['title', 'Title', 'text', false], ['season', 'Season', 'text', false]]],
        'tv_tune' => ['label' => 'Tune a channel', 'scope' => 'wakehub:write', 'fields' => [['target', 'TV', 'target', true], ['channel', 'Channel', 'text', true], ['app', 'App, if the channel is in one', 'text', false]]],
        'tv_volume' => ['label' => 'TV volume', 'scope' => 'wakehub:write', 'fields' => [['target', 'TV', 'target', true], ['action', 'Do', ['set' => 'Set', 'up' => 'Up', 'down' => 'Down', 'mute' => 'Mute', 'unmute' => 'Unmute'], true], ['volume', 'Volume, 0 to 100', 'number', false]]],
        'music' => ['label' => 'Spotify', 'scope' => 'spotify:write', 'fields' => [['command', 'Do', ['play' => 'Play', 'pause' => 'Pause', 'next' => 'Next song', 'previous' => 'Previous song', 'volume' => 'Set the volume'], true], ['uri', 'Playlist, album, or artist link', 'text', false], ['volume', 'Volume, 0 to 100', 'number', false], ['device', 'On the device named', 'text', false]]],
        'mixtape_draft' => ['label' => 'Save a mixtape draft', 'scope' => 'spotify:write', 'fields' => [['theme', 'Theme', 'text', false], ['uris', 'Track URIs in order', 'long', true], ['prompt_id', 'Prompt id', 'number', false]]],
        'playlist_privacy' => ['label' => 'Set playlist privacy', 'scope' => 'spotify:write', 'fields' => [['playlist', 'Playlist id', 'text', true], ['public', 'Public', ['false' => 'Private', 'true' => 'Public'], true]]],
        'playlist_clear_failed' => ['label' => 'Clear failed playlist edits', 'scope' => 'spotify:write', 'fields' => [['playlist', 'Playlist id, or blank for every playlist', 'text', false]]],
        'spotify_playlist' => ['label' => 'Create a playlist', 'scope' => 'spotify:write', 'fields' => [['name', 'Name', 'text', true], ['prompt', 'Prompt', 'long', false], ['skip_prompt', 'Skip the automatic prompt', 'off', false]]],
        'timer' => ['label' => 'Start a timer', 'scope' => 'timers:write', 'fields' => [['name', 'Name', 'text', true], ['minutes', 'Minutes', 'number', true]]],
        'todo' => ['label' => 'Add a todo', 'scope' => 'todos:write', 'fields' => [['title', 'What to do', 'text', true]]],
        'shopping' => ['label' => 'Add to shopping', 'scope' => 'shopping:write', 'fields' => [['title', 'What to buy', 'text', true]]],
        'note' => ['label' => 'Write in the vault', 'scope' => 'pages:write', 'fields' => [['page', 'Page', 'text', true], ['text', 'Text to add', 'long', true], ['changelog', 'Also add a changelog line', 'off', false]]],
        'water' => ['label' => 'Log water', 'scope' => 'health:write', 'fields' => [['ml', 'Milliliters', 'number', true]]],
        'blood_pressure_update' => ['label' => 'Update a blood pressure reading', 'scope' => 'health:write', 'fields' => [['id', 'Reading id', 'number', true], ['pulse', 'Pulse', 'number', false], ['clear_pulse', 'Clear the pulse', 'off', false], ['arm', 'Arm', ['left' => 'Left', 'right' => 'Right'], false], ['position', 'Position', ['sitting' => 'Sitting', 'standing' => 'Standing', 'lying' => 'Lying'], false], ['notes', 'Notes', 'text', false], ['dry_run', 'Preview only', 'on', false]]],
        'stay' => ['label' => 'Log a hotel stay', 'scope' => 'location:write', 'fields' => [['name', 'Hotel', 'text', true], ['check_in', 'Check in', 'text', true], ['check_out', 'Check out', 'text', true], ['chain', 'Chain', 'text', false], ['confirmation', 'Confirmation', 'text', false]]],
        'pantry_order' => ['label' => 'Import a grocery order', 'scope' => 'pantry:write', 'fields' => [['text', 'Order text, CSV, or JSON', 'long', true], ['order_ref', 'Order number', 'text', false], ['store', 'Store', 'text', false]]],
        'mark_bills_paid' => ['label' => 'Mark bills paid', 'scope' => 'money:write', 'fields' => [['items', 'Bills as JSON', 'long', true], ['dry_run', 'Dry run only', 'on', false]]],
        'set_account_balances' => ['label' => 'Set account balances', 'scope' => 'money:write', 'fields' => [['items', 'Balances as JSON', 'long', true], ['dry_run', 'Dry run only', 'on', false]]],
        'trip_dedupe' => ['label' => 'Merge duplicate trips', 'scope' => 'trips:write', 'fields' => [['dry_run', 'Preview only', 'on', false], ['skip', 'Confirmations to leave', 'text', false]]],
        'trip_hide' => ['label' => 'Hide a trip', 'scope' => 'trips:write', 'fields' => [['trip_id', 'Trip id', 'text', true]]],
        'ai' => ['label' => 'Ask the assistant', 'scope' => 'assist:write', 'fields' => [['ask', 'Question', 'long', true], ['save_as', 'Name for the answer', 'name', false]]],
        'docker' => ['label' => 'Unraid container', 'scope' => 'unraid:write', 'admin' => true, 'fields' => [['id', 'Container', 'container', true], ['action', 'Do', ['start' => 'Start', 'stop' => 'Stop', 'restart' => 'Restart'], true]]],
        'vm' => ['label' => 'Unraid VM', 'scope' => 'unraid:write', 'admin' => true, 'fields' => [['id', 'VM', 'vm', true], ['action', 'Do', ['start' => 'Start', 'stop' => 'Stop'], true]]],
        'api' => ['label' => 'Any dashboard call', 'scope' => '', 'admin' => true, 'fields' => [['method', 'Method', ['GET' => 'Read', 'POST' => 'Write'], true], ['path', 'Address', 'path', true], ['data', 'Body', 'data', false], ['save_as', 'Name for the answer', 'name', false]]],
    ];

    /** These change nothing, so there is nothing to allow. */
    private const FREE = ['notify', 'ai', 'ha_template', 'ha_check_config', 'wake_read'];

    /** Keys, files, code, deploys, money, and automations themselves stay out of reach of something that runs alone. */
    private const API_CLOSED = '#^/api/v1/(tokens|oauth|hermes|settings|system|fs|repos|opencode|agents|ollama|money|invest|automations|phone|preferences|audit|homelab|homeassistant)(/|$)|/settings(/|$)|\.\.|//#';

    /** One that a stopped server left behind runs out in a day, and AutomationRunner clears it away. */
    public const KEY_NAME = 'Automation step';

    /** Names a saved answer cannot take. */
    private const TAKEN = ['trigger', 'with', 'now'];

    public function __construct(private readonly Database $db, private readonly Clock $clock, private readonly ?WakeHubService $hub = null) {}

    private function hub(): WakeHubService
    {
        return $this->hub ?? WakeHubService::fromDatabase($this->db);
    }

    /** @param array<string, mixed> $step */
    public static function asks(array $step): bool
    {
        return !in_array($step['do'], self::FREE, true) && !($step['do'] === 'api' && $step['method'] === 'GET') && ($step['just_do'] ?? false) !== true;
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public static function clean(array $input, Known $known): array
    {
        $bad = static fn (string $text): ValidationException => ValidationException::withFields(['steps' => $text]);
        $do = $input['do'];
        $kind = self::KINDS[$do] ?? throw $bad('This automation cannot do "' . $do . '". That step is not known.');
        $out = ['do' => $do];
        foreach ($kind['fields'] as [$key, $label, $type, $need]) {
            $value = $input[$key] ?? null;
            if ($type === 'on' || $type === 'off') {
                $out[$key] = is_bool($value) ? $value : $type === 'on';
                continue;
            }
            if ($type === 'data') {
                $value = $value instanceof \stdClass ? (array) $value : ($value ?? []);
                if (!is_array($value) || ($value !== [] && array_is_list($value)) || strlen((string) json_encode($value)) > 8000) {
                    throw $bad($label . ' must be names and values.');
                }
                if (array_intersect(['code', 'pin', 'password', 'token'], array_map('strtolower', array_map('strval', array_keys($value)))) !== []) {
                    throw $bad('A code or a password would be stored where others can read it. Set the default code on the lock or alarm in Home Assistant.');
                }
                if (str_contains((string) json_encode(array_intersect_key($value, ['entity_id' => 1, 'area_id' => 1, 'device_id' => 1, 'floor_id' => 1, 'label_id' => 1])), '{')) {
                    throw $bad('What it acts on cannot hold a {value}. It has to be the same each time.');
                }
                if ($value !== []) {
                    $out[$key] = $value;
                }
                continue;
            }
            $value = is_int($value) || is_float($value) ? (string) $value : $value;
            $value = is_string($value) ? trim($value) : '';
            if ($value === '') {
                if ($need) {
                    throw $bad(self::KINDS[$do]['label'] . ': ' . $label . ' is needed.');
                }
                continue;
            }
            if (mb_strlen($value) > ($type === 'long' ? 4000 : 500)) {
                throw $bad($label . ' is too long.');
            }
            if (is_array($type) && !isset($type[$value])) {
                throw $bad($label . ' must be ' . implode(', ', array_keys($type)) . '.');
            }
            if ($type === 'name' && (preg_match('/^[a-z][a-z0-9_]{0,30}$/', $value) !== 1 || in_array($value, self::TAKEN, true))) {
                throw $bad('The name for the answer is small letters, digits, and _, and not ' . implode(', ', self::TAKEN) . '.');
            }
            if (!in_array($type, ['text', 'long', 'number'], true) && str_contains($value, '{')) {
                throw $bad($label . ' cannot hold a {value}. It has to be the same each time.');
            }
            $out[$key] = $type === 'number' && is_numeric($value) ? $value + 0 : $value;
        }
        $out = self::special($out, $input, $bad);
        if (($input['just_do'] ?? false) === true && !in_array($do, self::FREE, true)) {
            $out['just_do'] = true;
        }
        self::values($out, $known);
        self::allowed($out, $known);

        return $out;
    }

    /**
     * @param array<string, mixed> $out
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private static function special(array $out, array $input, \Closure $bad): array
    {
        switch ($out['do']) {
            case 'notify':
                if (mb_strlen($out['title']) > 160) {
                    throw $bad('What to say is 160 characters or fewer. More text can hold the rest.');
                }
                if (!$out['web'] && !$out['phone'] && !$out['pod']) {
                    throw $bad('Pick where to tell you: the dashboard, the phone, or the voice pod.');
                }
                break;
            case 'home':
                if (preg_match('/^[a-z0-9_]+\.[a-z0-9_]+$/', $out['service']) !== 1) {
                    throw $bad('service must be a domain and a name, such as light.turn_on.');
                }
                foreach (explode(',', $out['entity_id'] ?? '') as $id) {
                    if ($id !== '' && preg_match('/^[a-z0-9_]+\.[a-z0-9_]+$/', trim($id)) !== 1) {
                        throw $bad('entity_id must be like light.kitchen. Separate more than one with commas.');
                    }
                }
                $name = is_string($input['name'] ?? null) ? mb_substr(trim($input['name']), 0, 100) : '';
                $out += $name === '' ? [] : ['name' => $name];
                break;
            case 'ha_set_state':
            case 'ha_delete_state':
                if (preg_match('/^[a-z0-9_]+\.[a-z0-9_]+$/', $out['entity_id']) !== 1) {
                    throw $bad('entity_id must be like light.kitchen.');
                }
                break;
            case 'ha_template':
                $out += ['save_as' => 'ha'];
                break;
            case 'salvo':
                if (preg_match('/^[A-Za-z0-9][A-Za-z0-9-]{0,80}$/', $out['slug']) !== 1) {
                    throw $bad('Pick a Wake Hub salvo.');
                }
                break;
            case 'wake':
            case 'docker':
            case 'vm':
                try {
                    $out['do'] === 'wake' ? WakeHubTarget::parse($out['target']) : Unraid::target($out['id']);
                } catch (\InvalidArgumentException | \RuntimeException $e) {
                    throw $e instanceof ValidationException ? $e : $bad($e->getMessage());
                }
                if ($out['do'] === 'wake') {
                    if (($out['action'] ?? '') === 'set' && ($out['light'] ?? []) === []) {
                        throw $bad('Set the light needs brightness, color, white, or color temperature.');
                    }
                }
                $name = is_string($input['name'] ?? null) ? mb_substr(trim($input['name']), 0, 100) : '';
                $out += $name === '' ? [] : ['name' => $name];
                break;
            case 'wake_read':
                $needTarget = !in_array($out['what'], ['settings', 'test', 'devices', 'salvos', 'membership'], true);
                if ($needTarget && !isset($out['target'])) {
                    throw $bad('Read Wake Hub: Device is needed.');
                }
                if (isset($out['target'])) {
                    try {
                        WakeHubTarget::parse($out['target']);
                    } catch (\InvalidArgumentException | \RuntimeException $e) {
                        throw $e instanceof ValidationException ? $e : $bad($e->getMessage());
                    }
                }
                if ($out['what'] === 'icon' && !isset($out['app_id'])) {
                    throw $bad('Read Wake Hub: App id is needed.');
                }
                $out += ['save_as' => 'wake'];
                break;
            case 'tv_key':
            case 'tv_text':
            case 'tv_launch':
            case 'tv_install':
            case 'tv_input':
            case 'tv_search':
            case 'tv_tune':
            case 'tv_volume':
                try {
                    $parsed = WakeHubTarget::parse($out['target']);
                } catch (\InvalidArgumentException | \RuntimeException $e) {
                    throw $e instanceof ValidationException ? $e : $bad($e->getMessage());
                }
                try {
                    self::tvStep($out, $parsed->kind);
                } catch (ValidationException $e) {
                    throw $bad(implode(' ', $e->fields()) ?: $e->getMessage());
                } catch (\Dashboard\WakeHub\WakeHubException $e) {
                    throw $bad($e->getMessage());
                }
                $name = is_string($input['name'] ?? null) ? mb_substr(trim($input['name']), 0, 100) : '';
                $out += $name === '' ? [] : ['name' => $name];
                break;
            case 'music':
                if ($out['command'] === 'volume' && !isset($out['volume'])) {
                    throw $bad('Enter a volume from 0 to 100.');
                }
                if (isset($out['uri']) && !str_contains($out['uri'], '{') && self::uri($out['uri']) === null) {
                    throw $bad('Paste a Spotify link to a playlist, an album, or an artist.');
                }
                break;
            case 'ai':
                $out += ['save_as' => 'ai'];
                break;
            case 'api':
                if (preg_match('#^/api/v1/[A-Za-z0-9/_.-]+(\?[A-Za-z0-9=&%_.,:+-]*)?$#', $out['path']) !== 1 || preg_match(self::API_CLOSED, strtok($out['path'], '?')) === 1) {
                    throw $bad('An automation cannot call that address. Money, files, code, settings, keys, and deploys are closed to it.');
                }
                break;
        }

        return $out;
    }

    /** Readings named in a text need the scope to read them, as anywhere else. */
    public static function values(mixed $value, Known $known): void
    {
        if (is_array($value)) {
            foreach ($value as $one) {
                self::values($one, $known);
            }

            return;
        }
        if (is_string($value) && preg_match_all('/\{([a-z]+\|[^{}]+)\}/', $value, $found) > 0) {
            foreach ($found[1] as $key) {
                $known->reading(['key' => $key], 'steps');
            }
        }
    }

    /** @param array<string, mixed> $step */
    public static function allowed(array $step, Known $known): void
    {
        $do = (string) ($step['do'] ?? '');
        $kind = self::KINDS[$do] ?? throw ValidationException::withFields(['steps' => 'This automation cannot do "' . $do . '". That step is not known.']);
        $scope = $do === 'api' ? self::apiScope($step) : $kind['scope'];
        $known->allow($scope, $kind['admin'] ?? false, 'uses ' . $kind['label']);
    }

    /** @param array<string, mixed> $step */
    private static function apiScope(array $step): string
    {
        $scope = Scope::forPath((string) strtok($step['path'], '?'), $step['method'] !== 'GET');

        return is_array($scope) ? $scope[0] : $scope;
    }

    /** @param array<string, mixed> $step */
    public static function say(array $step): string
    {
        $do = (string) ($step['do'] ?? '');
        if (!isset(self::KINDS[$do])) {
            return 'unknown step "' . $do . '"';
        }
        $labels = static fn (string $key): string => lcfirst((string) (array_column(array_map(static fn (array $f): array => ['key' => $f[0], 'of' => $f[2]], self::KINDS[$do]['fields']), 'of', 'key')[$key][$step[$key]] ?? $step[$key]));
        $target = $step['name'] ?? $step['entity_id'] ?? $step['target'] ?? $step['id'] ?? '';

        return match ($step['do']) {
            'notify' => 'tell me "' . $step['title'] . '"',
            'home' => rtrim(str_replace('_', ' ', substr($step['service'], (int) strpos($step['service'], '.') + 1)) . ' ' . $target),
            'ha_set_state' => 'set ' . ($step['entity_id'] ?? '') . ' to ' . ($step['state'] ?? ''),
            'ha_delete_state' => 'delete the state of ' . ($step['entity_id'] ?? ''),
            'ha_event' => 'fire ' . ($step['event_type'] ?? ''),
            'ha_template' => 'render a Home Assistant template',
            'ha_check_config' => 'check Home Assistant config',
            'ha_intent' => 'run the intent ' . ($step['name'] ?? ''),
            'ha_request' => ($step['method'] ?? 'GET') . ' ' . ($step['path'] ?? ''),
            'ha_command' => 'send ' . ($step['type'] ?? ''),
            'salvo' => 'run the Wake Hub salvo ' . $step['slug'],
            'wake', 'docker', 'vm' => $labels('action') . ' ' . $target,
            'wake_read' => 'read Wake Hub ' . str_replace('_', ' ', (string) $step['what']),
            'tv_key' => 'send ' . ($step['key'] ?? $step['keys'] ?? 'a key') . ' to ' . $target,
            'tv_text' => 'type on ' . $target,
            'tv_launch' => 'open ' . $step['app'] . ' on ' . $target,
            'tv_install' => 'install ' . $step['app_id'] . ' on ' . $target,
            'tv_input' => 'send input to ' . $target,
            'tv_search' => 'search ' . $target . ' for ' . $step['keyword'],
            'tv_tune' => 'tune ' . $target . ' to ' . $step['channel'],
            'tv_volume' => $labels('action') . ' the volume on ' . $target . (isset($step['volume']) ? ' to ' . $step['volume'] : ''),
            'music' => 'Spotify: ' . $labels('command') . (isset($step['volume']) ? ' to ' . $step['volume'] : '') . (isset($step['device']) ? ' on ' . $step['device'] : ''),
            'mixtape_draft' => 'save a mixtape draft' . (isset($step['theme']) ? ' for ' . $step['theme'] : ''),
            'playlist_privacy' => 'make playlist ' . $step['playlist'] . ' ' . ($step['public'] === 'true' ? 'public' : 'private'),
            'playlist_clear_failed' => 'clear failed edits' . (isset($step['playlist']) ? ' on playlist ' . $step['playlist'] : ''),
            'spotify_playlist' => 'create the playlist "' . $step['name'] . '"',
            'timer' => 'start the timer "' . $step['name'] . '" for ' . (is_numeric($step['minutes']) ? Known::span((int) round($step['minutes'] * 60)) : $step['minutes'] . ' minutes'),
            'todo' => 'add the todo "' . $step['title'] . '"',
            'shopping' => 'add "' . $step['title'] . '" to shopping',
            'note' => 'write in the vault page ' . $step['page'],
            'water' => 'log ' . $step['ml'] . ' ml of water',
            'blood_pressure_update' => (self::bulkDryRun($step) ? 'preview updating' : 'update') . ' blood pressure reading ' . $step['id'],
            'stay' => 'log the hotel ' . $step['name'],
            'pantry_order' => 'import a grocery order',
            'mark_bills_paid' => self::bulkDryRun($step) ? 'preview marking bills paid' : 'mark bills paid',
            'set_account_balances' => self::bulkDryRun($step) ? 'preview account balances' : 'set account balances',
            'trip_dedupe' => (($step['dry_run'] ?? true) ? 'preview duplicate trips' : 'merge duplicate trips'),
            'trip_hide' => 'hide trip ' . $step['trip_id'],
            'ai' => 'ask the assistant "' . mb_strimwidth($step['ask'], 0, 80, '…') . '"',
            'api' => ($step['method'] === 'GET' ? 'read ' : 'call ') . strtok($step['path'], '?'),
            default => 'unknown step "' . $do . '"',
        };
    }

    /**
     * Do it. The text in the step has its values filled in already. The person said yes to it, or saved it to be done
     * without asking, so Home Assistant and Wake Hub are told it is confirmed.
     *
     * @param array<string, mixed> $step
     * @return mixed what it answered, for a step that saves it
     */
    public function run(int $userId, array $step, string $why): mixed
    {
        $do = (string) ($step['do'] ?? '');
        $kind = self::KINDS[$do] ?? throw new \RuntimeException('This automation cannot do "' . $do . '". That step is not known.');
        if (($kind['admin'] ?? false) && (int) $this->db->fetchScalar('SELECT is_admin FROM users WHERE id = ?', [$userId]) !== 1) {
            throw new \RuntimeException('Only an admin\'s automation can do this');
        }
        switch ($do) {
            case 'notify':
                (new NotificationService($this->db))->create($userId, mb_substr($step['title'], 0, 160), mb_substr($step['body'] ?? $why . '.', 0, 2000), '/automations', 'alert', $step['urgent'], $step['phone'], $step['web'], $step['pod']);

                return null;
            case 'home':
                [$domain, $service] = explode('.', $step['service'], 2);
                $data = ($step['data'] ?? []) + (isset($step['entity_id']) ? ['entity_id' => array_map('trim', explode(',', $step['entity_id']))] : []);
                (new HomeAssistant($this->db, $this->clock))->call(['domain' => $domain, 'service' => $service, 'data' => $data, 'confirm' => true]);

                return null;
            case 'ha_set_state':
                (new HomeAssistant($this->db, $this->clock))->setState(['entity_id' => $step['entity_id'], 'state' => $step['state'], 'attributes' => $step['data'] ?? [], 'confirm' => true]);

                return null;
            case 'ha_delete_state':
                (new HomeAssistant($this->db, $this->clock))->deleteState(['entity_id' => $step['entity_id'], 'confirm' => true]);

                return null;
            case 'ha_event':
                (new HomeAssistant($this->db, $this->clock))->fire(['event_type' => $step['event_type'], 'data' => $step['data'] ?? [], 'confirm' => true]);

                return null;
            case 'ha_template':
                $text = (new HomeAssistant($this->db, $this->clock))->template(['template' => $step['template']])['text'];

                return ['text' => $text];
            case 'ha_check_config':
                (new HomeAssistant($this->db, $this->clock))->checkConfig();

                return null;
            case 'ha_intent':
                (new HomeAssistant($this->db, $this->clock))->intent(['name' => $step['name'], 'data' => $step['data'] ?? [], 'confirm' => true]);

                return null;
            case 'ha_request':
                (new HomeAssistant($this->db, $this->clock))->request(['method' => $step['method'], 'path' => $step['path'], 'body' => $step['data'] ?? [], 'confirm' => true]);

                return null;
            case 'ha_command':
                (new HomeAssistant($this->db, $this->clock))->command(['type' => $step['type'], 'data' => $step['data'] ?? [], 'confirm' => true]);

                return null;
            case 'salvo':
                $this->hub()->runSalvo($userId, $step['slug'], true, 'system', null, []);

                return null;
            case 'wake':
                $hub = $this->hub();
                if ($step['action'] === 'wake') {
                    $hub->wake($userId, $step['target'], 'system', null, []);

                    return null;
                }
                $hub->power($userId, $step['target'], WakeHubActions::normalize($step['action']), true, (string) ($step['method'] ?? 'auto'), 'system', null, [], is_array($step['light'] ?? null) ? $step['light'] : []);

                return null;
            case 'wake_read':
                return $this->wakeRead($userId, $step);
            case 'tv_key':
                $body = ['confirm' => true];
                if (isset($step['keys'])) {
                    $body['keys'] = array_values(array_filter(array_map('trim', explode(',', (string) $step['keys'])), static fn (string $one): bool => $one !== ''));
                }
                if (isset($step['key'])) {
                    $body['key'] = $step['key'];
                }

                return $this->hub()->key($userId, $step['target'], $body, 'system', null, []);
            case 'tv_text':
                return $this->hub()->text($userId, $step['target'], ['text' => $step['text']], 'system', null, []);
            case 'tv_launch':
                return $this->hub()->launch($userId, $step['target'], ['app' => $step['app'], 'app_id' => $step['app']], 'system', null, []);
            case 'tv_install':
                return $this->hub()->install($userId, $step['target'], $step['app_id'], 'system', null, []);
            case 'tv_input':
                return $this->hub()->input($userId, $step['target'], ['params' => $step['params'] ?? []], 'system', null, []);
            case 'tv_search':
                return $this->hub()->search($userId, $step['target'], $step, 'system', null, []);
            case 'tv_tune':
                return $this->hub()->tune($userId, $step['target'], $step, 'system', null, []);
            case 'tv_volume':
                return $this->hub()->setVolume($userId, $step['target'], $step, 'system', null, []);
            case 'docker':
                HomelabService::fromDatabase($this->db)->unraidDockerAct($userId, $step['action'], Unraid::target($step['id']), true, 'system', null, []);

                return null;
            case 'vm':
                HomelabService::fromDatabase($this->db)->unraidVmAct($userId, $step['action'], Unraid::target($step['id']), true, 'system', null, []);

                return null;
            case 'music':
                $this->music($userId, $step);

                return null;
            case 'mixtape_draft':
                $uris = preg_split('/[\s,]+/', (string) $step['uris']) ?: [];
                SpotifyService::fromDatabase($this->db, $this->clock)->library()->mixtape()->saveDraft($userId, [
                    'theme' => (string) ($step['theme'] ?? ''),
                    'name' => (string) ($step['theme'] ?? ''),
                    'prompt_id' => $step['prompt_id'] ?? null,
                    'uris' => array_values(array_filter($uris)),
                ]);

                return null;
            case 'playlist_privacy':
                $spotify = SpotifyService::fromDatabase($this->db, $this->clock);
                $library = $spotify->library();
                $id = $library->resolvePlaylistId($userId, $step['playlist']);
                $library->setPrivacy($userId, $id, $step['public'] === 'true', 'ai');
                try {
                    $pushed = $spotify->sync()->pushInline($userId, $id);
                } catch (SpotifyException $e) {
                    throw new \RuntimeException($e->getMessage(), 0, $e);
                }
                if (!empty($pushed['queued']) || empty($pushed['verified'])) {
                    throw new \RuntimeException((string) ($pushed['error'] ?? 'Spotify has not confirmed this privacy change.'));
                }

                return null;
            case 'playlist_clear_failed':
                $library = SpotifyService::fromDatabase($this->db, $this->clock)->library();
                $playlist = isset($step['playlist']) && $step['playlist'] !== '' ? $library->resolvePlaylistId($userId, $step['playlist']) : null;
                $library->clearFailed($userId, $playlist);

                return null;
            case 'spotify_playlist':
                SpotifyService::fromDatabase($this->db, $this->clock)->library()->createPlaylist($userId, [
                    'name' => $step['name'],
                    'prompt' => (string) ($step['prompt'] ?? ''),
                    'skip_prompt' => !empty($step['skip_prompt']),
                ], 'ai');

                return null;
            case 'timer':
                (new TimerService($this->db, $this->clock))->create($userId, ['name' => mb_substr($step['name'], 0, 80), 'mode' => 'down', 'duration_seconds' => (int) round(self::number($step['minutes'], 'Minutes') * 60), 'keep' => false, 'start' => true]);

                return null;
            case 'todo':
                $this->services()->todos->agentCreate($userId, ['title' => mb_substr($step['title'], 0, 250), 'due_date' => $this->clock->today()]);

                return null;
            case 'shopping':
                $shopping = $this->services()->shopping;
                $shopping->addItems($userId, (int) ($shopping->lists($userId)[0]['id'] ?? 0), [['name' => mb_substr($step['title'], 0, 200)]], 'user', true);

                return null;
            case 'note':
                $this->note($userId, $step['page'], $step['text'], !empty($step['changelog']));

                return null;
            case 'water':
                (new WaterLog($this->services()))->add($userId, ['ml' => (int) round(self::number($step['ml'], 'Milliliters'))]);

                return null;
            case 'blood_pressure_update':
                $body = ['dry_run' => self::bulkDryRun($step)];
                if (!empty($step['clear_pulse'])) {
                    $body['pulse'] = null;
                } elseif (isset($step['pulse'])) {
                    $body['pulse'] = $step['pulse'];
                }
                foreach (['arm', 'position', 'notes'] as $key) {
                    if (isset($step[$key])) {
                        $body[$key] = $step[$key];
                    }
                }

                return (new \Dashboard\Health\HealthLogService($this->db, $this->clock))
                    ->updateBloodPressure($userId, (int) $step['id'], $body, 'system', 'automation');
            case 'stay':
                (new \Dashboard\Location\TravelMap($this->db, $this->clock))->saveStay($userId, null, [
                    'name' => $step['name'],
                    'check_in' => $step['check_in'],
                    'check_out' => $step['check_out'],
                    'chain' => $step['chain'] ?? '',
                    'confirmation' => $step['confirmation'] ?? '',
                ]);

                return null;
            case 'pantry_order':
                $this->services()->pantry->importOrder($userId, [
                    'text' => $step['text'],
                    'order_ref' => $step['order_ref'] ?? null,
                    'store' => $step['store'] ?? 'Walmart',
                ], 'automation');

                return null;
            case 'mark_bills_paid':
                $items = json_decode((string) $step['items'], true);
                if (!is_array($items)) {
                    throw new \RuntimeException('Bills must be a JSON list.');
                }

                return $this->services()->bills->markPaidBulk($userId, [
                    'items' => $items,
                    'dry_run' => self::bulkDryRun($step),
                ], 'ai', 'automation');
            case 'set_account_balances':
                $items = json_decode((string) $step['items'], true);
                if (!is_array($items)) {
                    throw new \RuntimeException('Balances must be a JSON list.');
                }

                return $this->services()->money->setBalances($userId, [
                    'items' => $items,
                    'dry_run' => self::bulkDryRun($step),
                ], 'ai', 'automation');
            case 'trip_dedupe':
                $dry = ($step['dry_run'] ?? true) !== false;
                $skip = [];
                if (isset($step['skip']) && is_string($step['skip']) && trim($step['skip']) !== '') {
                    $skip = array_map('trim', explode(',', $step['skip']));
                } elseif (isset($step['skip']) && is_array($step['skip'])) {
                    $skip = $step['skip'];
                }
                $this->services()->trips->dedupe($userId, $dry, !$dry, false, $skip);

                return null;
            case 'trip_hide':
                $this->services()->trips->delete($userId, (int) $step['trip_id'], ['confirm' => true]);

                return null;
            case 'ai':
                // It gets no facts of its own. What it may know is what the question says.
                $answer = (new AssistService($this->db))->ask($userId, $step['ask'], 'command', FactAccess::token(['assist:write']), false);

                return $answer['ok'] ? ['text' => trim((string) $answer['text'])] : throw new \RuntimeException('No assistant answered');
            case 'api':
                return $this->api($userId, $step);
            default:
                throw new \RuntimeException('This automation cannot do "' . $do . '". That step is not known.');
        }
    }

    /** @param array<string, mixed> $step */
    private function music(int $userId, array $step): void
    {
        $player = SpotifyService::fromDatabase($this->db, $this->clock)->playback();
        $body = [];
        if (isset($step['device'])) {
            foreach ($player->devices($userId)['devices'] ?? [] as $device) {
                if (mb_strtolower((string) ($device['name'] ?? '')) === mb_strtolower($step['device'])) {
                    $body['device_id'] = $device['id'];
                }
            }
            if ($body === []) {
                throw new \RuntimeException('Spotify does not see a device named ' . $step['device']);
            }
        }
        if ($step['command'] === 'play' && isset($step['uri'])) {
            $body['context_uri'] = self::uri($step['uri']) ?? throw new \RuntimeException('That is not a Spotify link');
        }
        if ($step['command'] === 'volume') {
            $body['volume_percent'] = max(0, min(100, (int) round(self::number($step['volume'], 'Volume'))));
        }
        $player->command($userId, $step['command'], $body);
    }

    private function note(int $userId, string $title, string $text, bool $changelog = false): void
    {
        $pages = $this->services()->pages;
        try {
            $page = (int) $pages->find($userId, null, $title, null)['id'];
        } catch (NotFoundException) {
            $page = (int) $pages->create($userId, ['title' => $title, 'body' => ''], 'system', null)['id'];
        }
        $pages->append($userId, ['page_id' => $page, 'text' => $text, 'allow_escaped_newlines' => true, 'return_body' => false], 'system', null);
        if ($changelog) {
            $pages->changelogAdd($userId, [
                'bot'    => 'Automation',
                'folder' => $title,
                'text'   => trim(str_replace(["\r", "\n"], ' ', $text)),
            ], 'system', null);
        }
    }

    /**
     * One call to the dashboard's own API, with a key made for it that has that one scope and is gone after.
     *
     * @param array<string, mixed> $step
     */
    private function api(int $userId, array $step): mixed
    {
        $tokens = new ApiTokenService($this->db);
        $key = $tokens->create($userId, self::KEY_NAME, [self::apiScope($step)], gmdate('Y-m-d', time() + 86400), true);
        try {
            $answer = (new HttpClient())->request(
                $step['method'],
                rtrim((string) Config::get('MCP_API_BASE', 'http://127.0.0.1'), '/') . $step['path'],
                $step['method'] === 'GET' ? null : json_encode((object) ($step['data'] ?? []), JSON_THROW_ON_ERROR),
                ['Authorization' => 'Bearer ' . $key['token'], 'Content-Type' => 'application/json', 'Accept' => 'application/json'],
                30
            );
        } catch (\RuntimeException) {
            throw new \RuntimeException('The dashboard did not answer its own call');
        } finally {
            $tokens->revoke($userId, (int) $key['id']);
            $tokens->delete($userId, (int) $key['id']);
        }
        $data = json_decode($answer['body'], true);
        if ($answer['status'] < 200 || $answer['status'] >= 300) {
            throw new \RuntimeException(is_string($data['error'] ?? null) ? $data['error'] : 'The dashboard answered ' . $answer['status']);
        }

        return strlen($answer['body']) <= 100_000 ? $data : null;
    }

    /**
     * @param array<string, mixed> $out
     */
    private static function tvStep(array $out, string $kind): void
    {
        $bad = static fn (string $text): ValidationException => ValidationException::withFields(['steps' => $text]);
        if (!in_array($kind, ['roku', 'samsung', 'android_tv'], true)) {
            throw $bad('That step is for a Roku, Samsung, or Android TV.');
        }
        switch ($out['do']) {
            case 'tv_key':
                $body = ['confirm' => true];
                if (isset($out['keys'])) {
                    $body['keys'] = array_values(array_filter(array_map('trim', explode(',', (string) $out['keys'])), static fn (string $one): bool => $one !== ''));
                }
                if (isset($out['key'])) {
                    $body['key'] = $out['key'];
                }
                \Dashboard\WakeHub\WakeHubRemote::keys($kind, $body);
                break;
            case 'tv_text':
                \Dashboard\WakeHub\WakeHubRemote::text($kind, $out['text']);
                break;
            case 'tv_launch':
                if ($kind === 'samsung') {
                    throw $bad('Opening an app is for a Roku or Android TV.');
                }
                if (trim((string) $out['app']) === '') {
                    throw $bad('Name an app.');
                }
                break;
            case 'tv_install':
                if ($kind !== 'roku') {
                    throw $bad('Install is for a Roku.');
                }
                \Dashboard\WakeHub\WakeHubRemote::rokuAppId($out['app_id']);
                break;
            case 'tv_input':
                if ($kind !== 'roku') {
                    throw $bad('Input is for a Roku.');
                }
                \Dashboard\WakeHub\WakeHubRemote::inputParams($out['params'] ?? null);
                break;
            case 'tv_search':
                if ($kind !== 'roku') {
                    throw $bad('Search is for a Roku.');
                }
                \Dashboard\WakeHub\WakeHubRemote::search($out['keyword'], $out['type'] ?? null, $out['title'] ?? null, $out['season'] ?? null);
                break;
            case 'tv_tune':
                if (!in_array($kind, ['roku', 'samsung', 'android_tv'], true)) {
                    throw $bad(\Dashboard\WakeHub\WakeHubRemote::CANNOT_TUNE);
                }
                \Dashboard\WakeHub\WakeHubRemote::channel($out['channel']);
                break;
            case 'tv_volume':
                if (!in_array($kind, ['roku', 'samsung', 'android_tv'], true)) {
                    throw $bad('Volume is for a Roku, Samsung, or Android TV.');
                }
                if (($out['action'] ?? '') === 'set' && !isset($out['volume'])) {
                    throw $bad('Enter a volume from 0 to 100.');
                }
                break;
        }
    }

    /**
     * @param array<string, mixed> $step
     * @return array<string, mixed>
     */
    private function wakeRead(int $userId, array $step): array
    {
        $hub = $this->hub();
        $target = $step['target'] ?? '';

        return match ($step['what']) {
            'settings' => (static function () use ($hub, $userId): array {
                $view = $hub->view($userId);

                return ['base_url' => $view['base_url'], 'configured' => $view['configured']];
            })(),
            'test' => $hub->test($userId),
            'devices' => $hub->devices($userId),
            'salvos' => $hub->salvos($userId),
            'membership' => $hub->membership($userId, array_filter([
                'device_id' => $target !== '' ? $target : null,
                'salvo' => $step['salvo'] ?? null,
                'tag' => $step['tag'] ?? null,
            ], static fn (mixed $one): bool => $one !== null && $one !== '')),
            'status' => $hub->status($userId, $target),
            'volume' => $hub->volume($userId, $target),
            'power_log' => $hub->powerLog($userId, $target, []),
            'metrics' => $hub->metrics($userId, (int) (WakeHubTarget::parse($target)->id)),
            'apps' => $hub->apps($userId, $target),
            'active_app' => $hub->activeApp($userId, $target),
            'icon' => $hub->icon($userId, $target, $step['app_id'] ?? ''),
            'media' => $hub->media($userId, $target),
            'channels' => $hub->channels($userId, $target),
            'device_info' => $hub->deviceInfo($userId, $target),
            default => throw new \RuntimeException('That Wake Hub read is not known'),
        };
    }

    private function services(): Services
    {
        return new Services($this->db, $this->clock);
    }

    /** Bulk money writes stay a preview unless the step turns dry run off. */
    private static function bulkDryRun(array $step): bool
    {
        if (!array_key_exists('dry_run', $step)) {
            return true;
        }
        $value = $step['dry_run'];

        return $value !== false && $value !== 0 && $value !== '0' && $value !== 'false';
    }

    private static function number(mixed $value, string $label): float
    {
        return is_numeric($value) ? (float) $value : throw new \RuntimeException($label . ' was not a number');
    }

    private static function uri(string $link): ?string
    {
        return preg_match('#^(?:spotify:|https://open\.spotify\.com/(?:intl-[a-z]+/)?)(playlist|album|artist)[:/]([A-Za-z0-9]{10,40})#', $link, $m) === 1 ? 'spotify:' . $m[1] . ':' . $m[2] : null;
    }
}
