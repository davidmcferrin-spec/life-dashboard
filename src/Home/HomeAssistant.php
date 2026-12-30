<?php

declare(strict_types=1);

namespace Dashboard\Home;

use Dashboard\DB\Database;
use Dashboard\Homelab\HomelabException;
use Dashboard\Support\Clock;
use Dashboard\Support\ForbiddenException;
use Dashboard\Support\JsonHttp;
use Dashboard\Support\NotFoundException;
use Dashboard\Support\ValidationException;

/**
 * Home Assistant's whole API for the page, the dashboard's own API, and MCP. Each documented call has a
 * method. request() and command() reach the rest. Home Assistant has one login for the whole server, so
 * all of it is for admins.
 *
 * What is easy to undo runs at once. Anything else, such as unlocking a door, needs confirm.
 */
final class HomeAssistant
{
    private const ENTITY = '/^[a-z0-9_]+\.[a-z0-9_]+$/';

    /** Services in these domains run without confirm. Switches are not here, since one can power a server. */
    private const EASY = [
        'light', 'fan', 'media_player', 'climate', 'humidifier', 'vacuum', 'input_boolean', 'input_number', 'input_select', 'input_text', 'input_datetime',
        'number', 'select', 'text', 'timer', 'counter', 'todo',
    ];

    /** And these, which close or lock something or only read. */
    private const EASY_SERVICES = ['lock.lock', 'cover.close_cover', 'cover.stop_cover', 'valve.close_valve', 'weather.get_forecasts', 'calendar.get_events', 'homeassistant.update_entity'];

    /** WebSocket commands that only read. */
    private const READS = '#^(get_[a-z_]+|ping|validate_config|system_log/list|search/related|recorder/(info|statistics_during_period|list_statistic_ids|get_statistics_metadata)|history/history_during_period|logbook/get_events|[a-z0-9_]+(/[a-z0-9_]+)*/(list|get|info|list_for_display|get_prefs|contexts)|([a-z0-9_]+/)*subscribe[a-z_]*|render_template)$#';

    private const AREAS = '[{% for a in areas() %}{{ {"id": a, "name": area_name(a), "entities": area_entities(a) | list} | to_json }}{% if not loop.last %},{% endif %}{% endfor %}]';

    private const POINTS = 1000;

    /** Services the House page, automations, and MCP may call without the Settings allowlist. */
    public const CONTROLS = [
        'light' => ['turn_on', 'turn_off', 'toggle'],
        'switch' => ['turn_on', 'turn_off', 'toggle'],
        'fan' => ['turn_on', 'turn_off', 'toggle'],
        'media_player' => ['turn_on', 'turn_off', 'toggle', 'media_play', 'media_pause', 'media_next_track', 'volume_set', 'select_source'],
        'input_boolean' => ['turn_on', 'turn_off', 'toggle'],
        'script' => ['turn_on', 'turn_off', 'toggle'],
        'climate' => ['set_temperature', 'set_hvac_mode'],
        'cover' => ['set_cover_position', 'open_cover', 'close_cover', 'stop_cover'],
        'lock' => ['lock', 'unlock'],
        'scene' => ['turn_on'],
        'automation' => ['trigger'],
    ];

    public function __construct(private readonly Database $db, private readonly Clock $clock) {}

    public function check(int $userId): void
    {
        if ((int) $this->db->fetchScalar('SELECT is_admin FROM users WHERE id = ?', [$userId]) !== 1) {
            throw new ForbiddenException('Only an admin can use Home Assistant.');
        }
    }

    /** @return array<string, mixed> */
    public function config(): array
    {
        return ['config' => $this->json('GET', '/api/config')];
    }

    /**
     * People, zones, Travel Mode, and how many entities answered. Nothing is invented.
     *
     * @return array<string, mixed>
     */
    public function summary(): array
    {
        $read = $this->reader();
        $bits = $read->summaryBits();
        $people = [];
        foreach (array_merge(self::ids($bits['people'] ?? []), self::ids($bits['trackers'] ?? [])) as $id) {
            if (count($people) >= 8) {
                break;
            }
            $people[] = $this->briefPerson($read->entity($id));
        }
        $zones = [];
        foreach (self::ids($bits['zones'] ?? []) as $id) {
            $row = $read->entity($id);
            $zones[] = [
                'entity_id' => $id,
                'name' => self::friendly($row),
                'state' => mb_substr(trim((string) ($row['state'] ?? '')), 0, 40),
            ];
        }
        $travel = [];
        foreach (self::ids($bits['travel'] ?? []) as $id) {
            $row = $read->entity($id);
            $travel[] = [
                'entity_id' => $id,
                'name' => self::friendly($row),
                'state' => mb_substr(trim((string) ($row['state'] ?? '')), 0, 40),
            ];
        }

        return [
            'entity_count' => is_numeric($bits['count'] ?? null) ? (int) $bits['count'] : 0,
            'people' => $people,
            'zones' => $zones,
            'travel' => $travel,
        ];
    }

    /** @return array<string, mixed> */
    public function components(): array
    {
        $rows = $this->json('GET', '/api/components');
        sort($rows);

        return ['components' => $rows];
    }

    /** @return array{areas: list<array{id: string, name: string, entities: list<string>}>} */
    public function areas(): array
    {
        $rows = json_decode($this->send('POST', '/api/template', ['template' => self::AREAS])['body'], true);
        if (!is_array($rows)) {
            throw new HomelabException('Home Assistant did not list its areas.', 'bad_answer', 502);
        }
        usort($rows, static fn (array $a, array $b): int => strnatcasecmp((string) $a['name'], (string) $b['name']));

        return ['areas' => $rows];
    }

    /**
     * Every entity in short, or the ones that match.
     *
     * @param array<string, mixed> $query domain (comma separated), q, area, areas (adds each one's area), limit, offset
     * @return array<string, mixed>
     */
    public function states(array $query): array
    {
        $domains = self::list($query['domain'] ?? '');
        $find = mb_strtolower(self::text($query, 'q'));
        $area = self::text($query, 'area');
        $limit = self::number($query, 'limit', 200, 1, 5000);
        $offset = self::number($query, 'offset', 0, 0, 100_000);
        $areas = [];
        $wanted = null;
        try {
            $rooms = $area === '' && ($query['areas'] ?? '') === '' ? [] : $this->areas()['areas'];
        } catch (HomelabException|ValidationException $e) {
            if ($area !== '') {
                throw $e;
            }
            // The list is still useful without its rooms.
            $rooms = [];
        }
        foreach ($rooms as $one) {
            if ($area !== '' && ($one['id'] === $area || mb_strtolower($one['name']) === mb_strtolower($area))) {
                $wanted = $one['name'];
            }
            foreach ($one['entities'] as $id) {
                $areas[$id] = $one['name'];
            }
        }
        if ($area !== '' && $wanted === null) {
            throw new NotFoundException('Home Assistant has no area named ' . mb_substr($area, 0, 60) . '.');
        }
        $rows = [];
        $shown = (new HomeSettings($this->db))->shown();
        foreach ($this->reader()->states() as $state) {
            $row = self::brief($state);
            if ($shown !== [] && !in_array($row['entity_id'], $shown, true)) {
                continue;
            }
            if (($domains !== [] && !in_array(strstr($row['entity_id'], '.', true), $domains, true))
                || ($find !== '' && !str_contains(mb_strtolower($row['name'] . ' ' . $row['entity_id']), $find))
                || ($wanted !== null && ($areas[$row['entity_id']] ?? null) !== $wanted)) {
                continue;
            }
            $rows[] = $areas === [] ? $row : $row + ['area' => $areas[$row['entity_id']] ?? ''];
        }
        usort($rows, static fn (array $a, array $b): int => strnatcasecmp($a['name'], $b['name']) ?: strcmp($a['entity_id'], $b['entity_id']));

        return ['total' => count($rows), 'states' => array_slice($rows, $offset, $limit)];
    }

    /**
     * One entity or several, with every attribute.
     *
     * @param array<string, mixed> $query
     * @return array<string, mixed>
     */
    public function state(array $query): array
    {
        $ids = self::entities($query, 50);
        $found = [];
        $missing = [];
        foreach ($ids as $id) {
            try {
                $found[] = $this->reader()->entity($id);
            } catch (HomelabException $e) {
                if ($e->status !== 404) {
                    throw $e;
                }
                $missing[] = $id;
            }
        }
        if (count($ids) === 1 && $found === []) {
            throw new NotFoundException('Home Assistant does not have that.');
        }

        return count($ids) === 1 ? ['states' => $found] : ['states' => $found, 'missing' => $missing];
    }

    /**
     * @param array<string, mixed> $query entity_id, start, end, attributes
     * @return array<string, mixed>
     */
    public function history(array $query): array
    {
        $ids = self::entities($query, 20);
        [$start, $end] = $this->span($query);
        $more = filter_var($query['attributes'] ?? false, FILTER_VALIDATE_BOOL);
        $rows = $this->json('GET', '/api/history/period/' . rawurlencode($start), null, ['filter_entity_id' => implode(',', $ids), 'end_time' => $end] + ($more ? [] : ['minimal_response' => '', 'no_attributes' => '']));
        $out = [];
        foreach ($rows as $points) {
            $list = [];
            foreach ($points as $point) {
                $list[] = ['at' => $point['last_changed'] ?? $point['last_updated'] ?? null, 'state' => $point['state'] ?? null] + ($more ? ['attributes' => $point['attributes'] ?? []] : []);
            }
            // The newest are kept, and total says when some were left out.
            $out[] = ['entity_id' => $points[0]['entity_id'] ?? '', 'total' => count($list), 'points' => array_slice($list, -self::POINTS)];
        }

        return ['start' => $start, 'end' => $end, 'history' => $out];
    }

    /**
     * @param array<string, mixed> $query entity_id, start, end
     * @return array<string, mixed>
     */
    public function logbook(array $query): array
    {
        [$start, $end] = $this->span($query);
        $ids = ($query['entity_id'] ?? '') === '' ? [] : self::entities($query, 20);
        $rows = $this->json('GET', '/api/logbook/' . rawurlencode($start), null, ['end_time' => $end] + ($ids === [] ? [] : ['entity' => implode(',', $ids)]));

        return ['start' => $start, 'end' => $end, 'total' => count($rows), 'entries' => array_slice($rows, -self::POINTS)];
    }

    /**
     * @param array<string, mixed> $query
     * @return array<string, mixed>
     */
    public function errorLog(array $query): array
    {
        $lines = explode("\n", rtrim($this->hide($this->send('GET', '/api/error_log')['body'])));

        return ['total' => count($lines), 'lines' => array_slice($lines, -self::number($query, 'lines', 100, 1, 2000))];
    }

    /**
     * The services by domain, or everything about one domain's.
     *
     * @param array<string, mixed> $query
     * @return array<string, mixed>
     */
    public function services(array $query): array
    {
        $domain = self::text($query, 'domain');
        $rows = $this->json('GET', '/api/services');
        if ($domain !== '') {
            $one = array_column($rows, 'services', 'domain')[$domain] ?? throw new NotFoundException('Home Assistant has no services for ' . mb_substr($domain, 0, 60) . '.');
            foreach ($one as $name => $service) {
                $one[$name] = (array) $service + ['needs_confirm' => self::needsConfirm($domain, (string) $name, ['entity_id' => $domain . '.x'])];
            }

            return ['domain' => $domain, 'services' => $one];
        }
        $out = [];
        foreach ($rows as $row) {
            $out[(string) $row['domain']] = array_keys((array) $row['services']);
        }
        ksort($out);

        return ['services' => $out];
    }

    /**
     * @param array<string, mixed> $body domain, service, data, return_response, confirm
     * @return array<string, mixed>
     */
    public function call(array $body): array
    {
        $domain = self::slug($body, 'domain');
        $service = self::slug($body, 'service');
        $data = self::object($body, 'data');
        $name = $domain . '.' . $service;
        $open = self::dedicated($domain, $service) || in_array($domain, self::EASY, true) || in_array($name, self::EASY_SERVICES, true);
        if (!$open) {
            if (!in_array($name, (new HomeSettings($this->db))->allowlist(), true)) {
                throw ValidationException::withFields(['service' => $name . ' is not on the Home Assistant allowlist in Settings.']);
            }
            self::confirmed($body, $name);
        } elseif (self::needsConfirm($domain, $service, $data)) {
            self::confirmed($body, $name);
        }
        $reply = $this->json('POST', '/api/services/' . $domain . '/' . $service, $data, ($body['return_response'] ?? false) === true ? ['return_response' => ''] : []);
        $changed = $reply['changed_states'] ?? $reply;
        $target = $data['entity_id'] ?? '';

        return ['did' => trim($name . ' ' . mb_substr(is_array($target) ? implode(' ', array_filter($target, 'is_string')) : (string) $target, 0, 200)), 'changed' => array_map(self::brief(...), array_values(array_filter($changed, 'is_array')))]
            + (array_key_exists('service_response', $reply) ? ['response' => $reply['service_response']] : []);
    }

    /**
     * Whether a call needs a person's yes. One with no single target could reach the whole house.
     *
     * @param array<string, mixed> $data
     */
    public static function needsConfirm(string $domain, string $service, array $data): bool
    {
        $target = $data['entity_id'] ?? null;
        $ids = is_array($target) ? $target : (is_string($target) ? explode(',', $target) : []);
        foreach ($ids as $id) {
            if (!is_string($id) || preg_match(self::ENTITY, trim($id)) !== 1) {
                return true;
            }
        }
        if ($ids === [] || array_intersect_key($data, ['area_id' => 1, 'device_id' => 1, 'floor_id' => 1, 'label_id' => 1]) !== []) {
            return true;
        }

        return !in_array($domain, self::EASY, true) && !in_array($domain . '.' . $service, self::EASY_SERVICES, true);
    }

    public static function dedicated(string $domain, string $service): bool
    {
        return in_array($service, self::CONTROLS[$domain] ?? [], true);
    }

    /**
     * Change what Home Assistant shows for an entity. The device itself is not touched.
     *
     * @param array<string, mixed> $body entity_id, state, attributes, confirm
     * @return array<string, mixed>
     */
    public function setState(array $body): array
    {
        $id = self::entities($body, 1)[0];
        if (!is_scalar($body['state'] ?? null)) {
            throw ValidationException::withFields(['state' => 'state is needed.']);
        }
        self::confirmed($body, 'Setting a state');
        $data = ['state' => (string) $body['state']] + (isset($body['attributes']) ? ['attributes' => self::object($body, 'attributes')] : []);

        return ['did' => 'set state ' . $id, 'state' => $this->json('POST', '/api/states/' . $id, $data)];
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    public function deleteState(array $body): array
    {
        $id = self::entities($body, 1)[0];
        self::confirmed($body, 'Deleting a state');
        $this->send('DELETE', '/api/states/' . $id);

        return ['did' => 'delete state ' . $id];
    }

    /** @return array<string, mixed> */
    public function events(): array
    {
        return ['events' => $this->json('GET', '/api/events')];
    }

    /**
     * @param array<string, mixed> $body event_type, data, confirm
     * @return array<string, mixed>
     */
    public function fire(array $body): array
    {
        $type = self::text($body, 'event_type');
        if (preg_match('/^[A-Za-z0-9_.\-]{1,64}$/', $type) !== 1) {
            throw ValidationException::withFields(['event_type' => 'event_type is letters, digits, dots, dashes, and underscores.']);
        }
        self::confirmed($body, 'Firing an event');

        return ['did' => 'fire ' . $type] + $this->json('POST', '/api/events/' . rawurlencode($type), self::object($body, 'data'));
    }

    /**
     * @param array<string, mixed> $body template, variables
     * @return array{text: string}
     */
    public function template(array $body): array
    {
        $template = is_string($body['template'] ?? null) ? $body['template'] : '';
        if (trim($template) === '' || strlen($template) > 50_000) {
            throw ValidationException::withFields(['template' => 'template is needed, up to 50,000 characters.']);
        }

        return ['text' => $this->send('POST', '/api/template', ['template' => $template] + (isset($body['variables']) ? ['variables' => self::object($body, 'variables')] : []))['body']];
    }

    /** @return array<string, mixed> */
    public function calendars(): array
    {
        return ['calendars' => $this->json('GET', '/api/calendars')];
    }

    /**
     * @param array<string, mixed> $query entity_id, start, end
     * @return array<string, mixed>
     */
    public function calendarEvents(array $query): array
    {
        $id = self::entities($query, 1)[0];
        [$start, $end] = $this->span($query, 30);

        return ['start' => $start, 'end' => $end, 'events' => $this->json('GET', '/api/calendars/' . $id, null, ['start' => $start, 'end' => $end])];
    }

    /**
     * A still picture, as base64.
     *
     * @param array<string, mixed> $query entity_id, width
     * @return array{entity_id: string, image: array{type: string, data: string}}
     */
    public function camera(array $query): array
    {
        $id = self::entities($query, 1)[0];
        $width = self::number($query, 'width', 960, 160, 3840);
        $reply = $this->send('GET', '/api/camera_proxy/' . $id, null, ['width' => $width, 'height' => intdiv($width * 9, 16)]);
        $type = strtolower(trim(explode(';', $reply['type'])[0]));
        if (!in_array($type, ['image/jpeg', 'image/png', 'image/webp', 'image/gif'], true)) {
            throw new HomelabException('That camera did not send a picture.', 'bad_answer', 502);
        }

        return ['entity_id' => $id, 'image' => ['type' => $type, 'data' => base64_encode($reply['body'])]];
    }

    /** @return array<string, mixed> */
    public function checkConfig(): array
    {
        return $this->json('POST', '/api/config/core/check_config');
    }

    /**
     * @param array<string, mixed> $body name, data, confirm
     * @return array<string, mixed>
     */
    public function intent(array $body): array
    {
        $name = self::text($body, 'name');
        if (preg_match('/^[A-Za-z0-9_]{1,80}$/', $name) !== 1) {
            throw ValidationException::withFields(['name' => 'name is an intent, such as HassTurnOn.']);
        }
        self::confirmed($body, 'An intent');

        return ['did' => 'intent ' . $name, 'response' => $this->json('POST', '/api/intent/handle', ['name' => $name, 'data' => self::object($body, 'data')])];
    }

    /**
     * Any address under /api/, for what has no method here.
     *
     * @param array<string, mixed> $body method, path, body, confirm
     * @return array<string, mixed>
     */
    public function request(array $body): array
    {
        $method = strtoupper(self::text($body, 'method') ?: 'GET');
        $path = self::text($body, 'path');
        if (!in_array($method, ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            throw ValidationException::withFields(['method' => 'method must be GET, POST, PUT, PATCH, or DELETE.']);
        }
        $clean = rawurldecode(explode('?', $path, 2)[0]);
        if (preg_match('#^/api/[\x21-\x7E]{0,2000}$#', $path) !== 1 || preg_match('#(^|/)\.{1,2}(/|$)|//|\\\\|%|\#|[\x00-\x20]#', $clean) === 1 || str_contains($path, '#')) {
            throw ValidationException::withFields(['path' => 'path starts with /api/, such as /api/config.']);
        }
        if (preg_match('#^/api/(websocket|stream|camera_proxy_stream)(/|$)#', $clean) === 1) {
            throw ValidationException::withFields(['path' => 'That address never ends its answer. Use a WebSocket command, such as subscribe_events.']);
        }
        // Calling a webhook runs it, whatever the method.
        if ($method !== 'GET' || str_starts_with($clean, '/api/webhook')) {
            self::confirmed($body, $method . ' ' . $clean);
        }
        $reply = $this->send($method, $path, isset($body['body']) ? self::object($body, 'body') : null);
        $json = json_decode($reply['body'], true);
        $text = str_starts_with($reply['type'], 'text/') || $reply['type'] === '' || str_contains($reply['type'], 'json');

        return ['did' => $method . ' ' . mb_substr($clean, 0, 160), 'status' => $reply['status']]
            + ($json !== null ? ['result' => $json] : ($text ? ['text' => $this->hide($reply['body'])] : ['type' => $reply['type'], 'base64' => base64_encode($reply['body'])]));
    }

    /**
     * One WebSocket command. One that keeps sending is listened to for a few seconds.
     *
     * @param array<string, mixed> $body type, data, seconds, confirm
     * @return array<string, mixed>
     */
    public function command(array $body): array
    {
        $type = self::text($body, 'type');
        if (preg_match('#^[a-z0-9_]+(/[a-z0-9_]+)*$#', $type) !== 1 || strlen($type) > 120) {
            throw ValidationException::withFields(['type' => 'type is a WebSocket command, such as config/device_registry/list.']);
        }
        $listen = self::number($body, 'seconds', preg_match('#(^|/)subscribe|^render_template$#', $type) === 1 ? 5 : 0, 0, 20);
        if (preg_match(self::READS, $type) !== 1) {
            self::confirmed($body, $type);
        }
        $data = self::object($body, 'data');
        unset($data['id'], $data['type']);
        $connection = $this->connection();
        try {
            $reply = HomeSocket::ask($connection['base'], $connection['token'], ['type' => $type] + $data, $listen);
        } catch (\RuntimeException $e) {
            throw new HomelabException($e->getMessage(), 'unreachable', 502);
        }
        if (($reply['success'] ?? false) !== true) {
            throw ValidationException::withFields(['type' => 'Home Assistant said: ' . $this->said($reply['error']['message'] ?? 'no reason')]);
        }

        return ['did' => $type, 'result' => $reply['result'] ?? null] + (isset($reply['events']) ? ['events' => $reply['events']] : []);
    }

    /**
     * @param array<string, mixed>|null $body
     * @param array<string, scalar> $query
     * @return array<mixed>
     */
    private function json(string $method, string $path, ?array $body = null, array $query = []): array
    {
        $json = json_decode($this->send($method, $path, $body, $query)['body'], true);

        return is_array($json) ? $json : throw new HomelabException('Home Assistant gave an answer that was not expected.', 'bad_answer', 502);
    }

    /**
     * @param array<string, mixed>|null $body
     * @param array<string, scalar> $query
     * @return array{status: int, body: string, type: string}
     */
    private function send(string $method, string $path, ?array $body = null, array $query = []): array
    {
        $connection = $this->connection();
        // An empty list would be sent as [], and Home Assistant wants an object.
        $data = $body === null ? null : json_encode($body === [] ? new \stdClass() : $body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $read = new HomeRead($connection['base'], $connection['token'], $connection['timeout']);
        $reply = $read->send($method, $path . ($query === [] ? '' : '?' . http_build_query($query)), $data);
        $reply = ['status' => $reply['status'], 'body' => $reply['body'], 'type' => $reply['type'], 'cut' => $reply['cut'], 'error' => $reply['error']];
        if ($reply['status'] === 0) {
            throw new HomelabException($reply['error'] . ($method === 'GET' ? '' : ' It may still have been done, so look before you try again.'), 'unreachable', 502);
        }
        if ($reply['cut']) {
            throw new HomelabException('Home Assistant sent more than 8 MB. Ask for less at a time.', 'too_large', 502);
        }
        if ($reply['status'] >= 200 && $reply['status'] < 300) {
            return ['status' => $reply['status'], 'body' => $reply['body'], 'type' => $reply['type']];
        }
        $json = json_decode($reply['body'], true);
        $said = $this->said(is_array($json) ? ($json['message'] ?? '') : (str_contains($reply['type'], 'html') ? '' : $reply['body']));
        throw match ($reply['status']) {
            401, 403 => new HomelabException('Home Assistant refused the token. It needs one from an administrator.', 'refused', 502),
            404 => new NotFoundException('Home Assistant does not have that.' . ($said === '' ? '' : ' It said: ' . $said)),
            400, 405, 422 => ValidationException::withFields(['home_assistant' => 'Home Assistant said: ' . ($said === '' ? 'that request is not valid' : $said)]),
            default => new HomelabException('Home Assistant answered ' . $reply['status'] . '.' . ($said === '' ? '' : ' It said: ' . $said), 'failed', 502),
        };
    }

    /** @return array{base: string, token: string, timeout: int, allow: list<string>, entities: list<string>} */
    private function connection(): array
    {
        return (new HomeSettings($this->db))->connection() ?? throw new HomelabException('Home Assistant is not connected. Add its address and token in Settings.', 'not_configured', 409);
    }

    private function reader(): HomeRead
    {
        $connection = $this->connection();

        return new HomeRead($connection['base'], $connection['token'], $connection['timeout']);
    }

    /**
     * @param array<string, mixed> $row
     * @return array{entity_id: string, name: string, state: string}
     */
    private function briefPerson(array $row): array
    {
        return [
            'entity_id' => mb_substr((string) ($row['entity_id'] ?? ''), 0, 80),
            'name' => self::friendly($row),
            'state' => mb_substr(trim((string) ($row['state'] ?? '')), 0, 40),
        ];
    }

    /** @param array<string, mixed> $row */
    private static function friendly(array $row): string
    {
        $attributes = is_array($row['attributes'] ?? null) ? $row['attributes'] : [];
        $name = $attributes['friendly_name'] ?? '';

        return is_string($name) && trim($name) !== '' ? mb_substr(trim($name), 0, 80) : mb_substr((string) ($row['entity_id'] ?? ''), 0, 80);
    }

    /** @return list<string> */
    private static function ids(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }
        $out = [];
        foreach ($value as $id) {
            if (is_string($id) && preg_match(self::ENTITY, $id) === 1) {
                $out[] = $id;
            }
        }

        return $out;
    }

    private function said(mixed $text): string
    {
        return mb_substr(trim($this->hide(is_string($text) ? $text : '')), 0, 300);
    }

    private function hide(string $text): string
    {
        $text = str_replace($this->connection()['token'], '[hidden]', $text);

        return (string) preg_replace('/\b(access_token|token|password|api_?key|secret)(["\']?\s*[:=]\s*["\']?)[^\s"\',&]+/i', '$1$2[hidden]', $text);
    }

    /**
     * A time with no offset is the person's local time. A date alone starts at midnight.
     *
     * @param array<string, mixed> $query
     * @return array{0: string, 1: string}
     */
    private function span(array $query, int $ahead = 0): array
    {
        $read = function (string $key) use ($query): ?\DateTimeImmutable {
            $text = self::text($query, $key);
            if ($text === '') {
                return null;
            }
            if (preg_match('/^\d{4}-\d{2}-\d{2}([T ]\d{2}:\d{2}(:\d{2}(\.\d+)?)?(Z|[+-]\d{2}:?\d{2})?)?$/', $text) !== 1) {
                throw ValidationException::withFields([$key => $key . ' is a date or a time, such as 2026-01-31 or 2026-01-31T08:00.']);
            }
            try {
                return new \DateTimeImmutable($text, $this->clock->timezone());
            } catch (\Exception) {
                throw ValidationException::withFields([$key => $key . ' is not a real date.']);
            }
        };
        $now = $this->clock->now()->setTimezone($this->clock->timezone());
        $start = $read('start');
        $end = $read('end');
        if ($ahead > 0) {
            $start ??= $now;
            $end ??= $start->modify('+' . $ahead . ' days');
        } else {
            $end ??= $now;
            $start ??= $end->modify('-1 day');
        }
        if ($end <= $start) {
            throw ValidationException::withFields(['end' => 'end must be after start.']);
        }

        return [$start->format('Y-m-d\TH:i:sP'), $end->format('Y-m-d\TH:i:sP')];
    }

    /**
     * @param array<string, mixed> $state
     * @return array<string, mixed>
     */
    private static function brief(array $state): array
    {
        $attributes = is_array($state['attributes'] ?? null) ? $state['attributes'] : [];
        $id = (string) ($state['entity_id'] ?? '');
        $name = $attributes['friendly_name'] ?? '';

        return array_filter([
            'entity_id' => $id, 'name' => is_string($name) && trim($name) !== '' ? trim($name) : $id, 'state' => (string) ($state['state'] ?? ''),
            'unit' => $attributes['unit_of_measurement'] ?? null, 'class' => $attributes['device_class'] ?? null, 'changed' => $state['last_changed'] ?? null,
        ], static fn (mixed $value): bool => $value !== null);
    }

    /** @param array<string, mixed> $body */
    private static function confirmed(array $body, string $what): void
    {
        if (($body['confirm'] ?? false) !== true) {
            throw ValidationException::withFields(['confirm' => $what . ' needs confirm set to true. Ask the person first.']);
        }
    }

    /**
     * @param array<string, mixed> $input
     * @return list<string>
     */
    private static function entities(array $input, int $most): array
    {
        $ids = self::list($input['entity_id'] ?? '');
        if ($ids === [] || count($ids) > $most) {
            throw ValidationException::withFields(['entity_id' => $most === 1 ? 'Give one entity_id, such as light.kitchen.' : 'Give 1 to ' . $most . ' entity ids, separated by commas.']);
        }
        foreach ($ids as $id) {
            if (strlen($id) > 255 || preg_match(self::ENTITY, $id) !== 1) {
                throw ValidationException::withFields(['entity_id' => 'An entity id looks like light.kitchen.']);
            }
        }

        return $ids;
    }

    /** @return list<string> */
    private static function list(mixed $value): array
    {
        return is_string($value) ? array_values(array_unique(array_filter(array_map('trim', explode(',', $value)), static fn (string $one): bool => $one !== ''))) : [];
    }

    /** @param array<string, mixed> $input */
    private static function text(array $input, string $key): string
    {
        return is_string($input[$key] ?? null) ? trim($input[$key]) : '';
    }

    /** @param array<string, mixed> $input */
    private static function slug(array $input, string $key): string
    {
        $text = self::text($input, $key);

        return preg_match('/^[a-z0-9_]{1,64}$/', $text) === 1 ? $text : throw ValidationException::withFields([$key => $key . ' is needed, such as ' . ($key === 'domain' ? 'light' : 'turn_on') . '.']);
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private static function object(array $input, string $key): array
    {
        $value = $input[$key] ?? [];
        if (!is_array($value) || ($value !== [] && array_is_list($value))) {
            throw ValidationException::withFields([$key => $key . ' must be an object.']);
        }

        return $value;
    }

    /** @param array<string, mixed> $input */
    private static function number(array $input, string $key, int $default, int $min, int $max): int
    {
        $value = ($input[$key] ?? '') === '' ? $default : filter_var($input[$key], FILTER_VALIDATE_INT);
        if ($value === false || $value < $min || $value > $max) {
            throw ValidationException::withFields([$key => $key . ' must be ' . $min . ' to ' . $max . '.']);
        }

        return $value;
    }
}
