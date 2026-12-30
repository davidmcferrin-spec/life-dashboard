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
        'salvo' => ['label' => 'Wake Hub salvo', 'scope' => 'wakehub:write', 'fields' => [['slug', 'Salvo', 'salvo', true]]],
        'wake' => ['label' => 'Wake Hub device', 'scope' => 'wakehub:write', 'fields' => [['target', 'Device', 'target', true], ['action', 'Do', ['wake' => 'Wake', 'on' => 'Turn on', 'off' => 'Turn off', 'cycle' => 'Power cycle', 'reboot' => 'Reboot', 'shutdown' => 'Shut down'], true]]],
        'music' => ['label' => 'Spotify', 'scope' => 'spotify:write', 'fields' => [['command', 'Do', ['play' => 'Play', 'pause' => 'Pause', 'next' => 'Next song', 'previous' => 'Previous song', 'volume' => 'Set the volume'], true], ['uri', 'Playlist, album, or artist link', 'text', false], ['volume', 'Volume, 0 to 100', 'number', false], ['device', 'On the device named', 'text', false]]],
        'timer' => ['label' => 'Start a timer', 'scope' => 'timers:write', 'fields' => [['name', 'Name', 'text', true], ['minutes', 'Minutes', 'number', true]]],
        'todo' => ['label' => 'Add a todo', 'scope' => 'todos:write', 'fields' => [['title', 'What to do', 'text', true]]],
        'shopping' => ['label' => 'Add to shopping', 'scope' => 'shopping:write', 'fields' => [['title', 'What to buy', 'text', true]]],
        'note' => ['label' => 'Write in the vault', 'scope' => 'pages:write', 'fields' => [['page', 'Page', 'text', true], ['text', 'Text to add', 'long', true]]],
        'water' => ['label' => 'Log water', 'scope' => 'health:write', 'fields' => [['ml', 'Milliliters', 'number', true]]],
        'ai' => ['label' => 'Ask the assistant', 'scope' => 'assist:write', 'fields' => [['ask', 'Question', 'long', true], ['save_as', 'Name for the answer', 'name', false]]],
        'docker' => ['label' => 'Unraid container', 'scope' => 'unraid:write', 'admin' => true, 'fields' => [['id', 'Container', 'container', true], ['action', 'Do', ['start' => 'Start', 'stop' => 'Stop', 'restart' => 'Restart'], true]]],
        'vm' => ['label' => 'Unraid VM', 'scope' => 'unraid:write', 'admin' => true, 'fields' => [['id', 'VM', 'vm', true], ['action', 'Do', ['start' => 'Start', 'stop' => 'Stop'], true]]],
        'api' => ['label' => 'Any dashboard call', 'scope' => '', 'admin' => true, 'fields' => [['method', 'Method', ['GET' => 'Read', 'POST' => 'Write'], true], ['path', 'Address', 'path', true], ['data', 'Body', 'data', false], ['save_as', 'Name for the answer', 'name', false]]],
    ];

    /** These change nothing, so there is nothing to allow. */
    private const FREE = ['notify', 'ai'];

    /** Keys, files, code, deploys, money, and automations themselves stay out of reach of something that runs alone. */
    private const API_CLOSED = '#^/api/v1/(tokens|oauth|hermes|settings|system|fs|repos|opencode|agents|ollama|money|invest|automations|phone|preferences|audit|homelab|homeassistant)(/|$)|/settings(/|$)|\.\.|//#';

    /** One that a stopped server left behind runs out in a day, and AutomationRunner clears it away. */
    public const KEY_NAME = 'Automation step';

    /** Names a saved answer cannot take. */
    private const TAKEN = ['trigger', 'with', 'now'];

    public function __construct(private readonly Database $db, private readonly Clock $clock) {}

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
        $kind = self::KINDS[$do] ?? throw $bad('do must be ' . implode(', ', [...Steps::FLOW, ...array_keys(self::KINDS)]) . '.');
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
        $kind = self::KINDS[$step['do']];
        $scope = $step['do'] === 'api' ? self::apiScope($step) : $kind['scope'];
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
        $labels = static fn (string $key): string => lcfirst((string) (array_column(array_map(static fn (array $f): array => ['key' => $f[0], 'of' => $f[2]], self::KINDS[$step['do']]['fields']), 'of', 'key')[$key][$step[$key]] ?? $step[$key]));
        $target = $step['name'] ?? $step['entity_id'] ?? $step['target'] ?? $step['id'] ?? '';

        return match ($step['do']) {
            'notify' => 'tell me "' . $step['title'] . '"',
            'home' => rtrim(str_replace('_', ' ', substr($step['service'], (int) strpos($step['service'], '.') + 1)) . ' ' . $target),
            'salvo' => 'run the Wake Hub salvo ' . $step['slug'],
            'wake', 'docker', 'vm' => $labels('action') . ' ' . $target,
            'music' => 'Spotify: ' . $labels('command') . (isset($step['volume']) ? ' to ' . $step['volume'] : '') . (isset($step['device']) ? ' on ' . $step['device'] : ''),
            'timer' => 'start the timer "' . $step['name'] . '" for ' . (is_numeric($step['minutes']) ? Known::span((int) round($step['minutes'] * 60)) : $step['minutes'] . ' minutes'),
            'todo' => 'add the todo "' . $step['title'] . '"',
            'shopping' => 'add "' . $step['title'] . '" to shopping',
            'note' => 'write in the vault page ' . $step['page'],
            'water' => 'log ' . $step['ml'] . ' ml of water',
            'ai' => 'ask the assistant "' . mb_strimwidth($step['ask'], 0, 80, '…') . '"',
            default => ($step['method'] === 'GET' ? 'read ' : 'call ') . strtok($step['path'], '?'),
        };
    }

    /**
     * Do it. The text in the step has its values filled in already.
     *
     * @param array<string, mixed> $step
     * @return mixed what it answered, for a step that saves it
     */
    public function run(int $userId, array $step, string $why): mixed
    {
        $kind = self::KINDS[$step['do']];
        if (($kind['admin'] ?? false) && (int) $this->db->fetchScalar('SELECT is_admin FROM users WHERE id = ?', [$userId]) !== 1) {
            throw new \RuntimeException('Only an admin\'s automation can do this');
        }
        switch ($step['do']) {
            case 'notify':
                (new NotificationService($this->db))->create($userId, mb_substr($step['title'], 0, 160), mb_substr($step['body'] ?? $why . '.', 0, 2000), '/automations', 'alert', $step['urgent'], $step['phone'], $step['web'], $step['pod']);

                return null;
            case 'home':
                [$domain, $service] = explode('.', $step['service'], 2);
                $data = ($step['data'] ?? []) + (isset($step['entity_id']) ? ['entity_id' => array_map('trim', explode(',', $step['entity_id']))] : []);
                (new HomeAssistant($this->db, $this->clock))->call(['domain' => $domain, 'service' => $service, 'data' => $data, 'confirm' => true]);

                return null;
            case 'salvo':
                WakeHubService::fromDatabase($this->db)->runSalvo($userId, $step['slug'], true, 'system', null, []);

                return null;
            case 'wake':
                $hub = WakeHubService::fromDatabase($this->db);
                $step['action'] === 'wake' ? $hub->wake($userId, $step['target'], 'system', null, []) : $hub->power($userId, $step['target'], WakeHubActions::normalize($step['action']), true, 'auto', 'system', null, []);

                return null;
            case 'docker':
                HomelabService::fromDatabase($this->db)->unraidDockerAct($userId, $step['action'], Unraid::target($step['id']), true, 'system', null, []);

                return null;
            case 'vm':
                HomelabService::fromDatabase($this->db)->unraidVmAct($userId, $step['action'], Unraid::target($step['id']), true, 'system', null, []);

                return null;
            case 'music':
                $this->music($userId, $step);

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
                $this->note($userId, $step['page'], $step['text']);

                return null;
            case 'water':
                (new WaterLog($this->services()))->add($userId, ['ml' => (int) round(self::number($step['ml'], 'Milliliters'))]);

                return null;
            case 'ai':
                // It gets no facts of its own. What it may know is what the question says.
                $answer = (new AssistService($this->db))->ask($userId, $step['ask'], 'command', FactAccess::token(['assist:write']), false);

                return $answer['ok'] ? ['text' => trim((string) $answer['text'])] : throw new \RuntimeException('No assistant answered');
            default:
                return $this->api($userId, $step);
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

    private function note(int $userId, string $title, string $text): void
    {
        $pages = $this->services()->pages;
        try {
            $page = (int) $pages->find($userId, null, $title, null)['id'];
        } catch (NotFoundException) {
            $page = (int) $pages->create($userId, ['title' => $title, 'body' => ''], 'system', null)['id'];
        }
        $pages->append($userId, ['page_id' => $page, 'text' => $text, 'allow_escaped_newlines' => true, 'return_body' => false], 'system', null);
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

    private function services(): Services
    {
        return new Services($this->db, $this->clock);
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
