<?php

declare(strict_types=1);

namespace Dashboard\Automation;

use Dashboard\Alerts\AlertRules;
use Dashboard\DB\Database;
use Dashboard\Home\HomeStates;
use Dashboard\Location\LocationService;
use Dashboard\Support\ForbiddenException;
use Dashboard\Support\NotFoundException;
use Dashboard\Support\ValidationException;

/** The saved rules: when this happens, if that is so, do these. Running them is AutomationRunner. */
final class AutomationRules
{
    public const TRIGGERS = ['arrive', 'leave', 'alert_on', 'alert_off', 'state', 'time'];

    /**
     * What a rule may do to a Home Assistant entity. Nothing here unlocks or opens anything, since a
     * location can be wrong and nobody is asked at the time.
     */
    public const HOME = [
        'light' => ['turn_on', 'turn_off'], 'switch' => ['turn_on', 'turn_off'], 'fan' => ['turn_on', 'turn_off'], 'input_boolean' => ['turn_on', 'turn_off'],
        'scene' => ['turn_on'], 'script' => ['turn_on'], 'lock' => ['lock'], 'cover' => ['close_cover'], 'media_player' => ['turn_off'],
    ];

    /** The scope a key needs before it can save or run a rule that does this. */
    private const NEEDS = ['notify' => 'notifications:write', 'todo' => 'todos:write', 'salvo' => 'wakehub:write', 'home' => 'homeassistant:write'];

    private const MAX_RULES = 60;

    private const MAX_ACTIONS = 6;

    /** @param HomeStates|null $home checks a Home Assistant sensor when a rule starts to use it */
    public function __construct(private readonly Database $db, private readonly ?HomeStates $home = null) {}

    /** @return array{automations: list<array<string, mixed>>} */
    public function list(int $userId): array
    {
        $rows = $this->db->fetchAll('SELECT * FROM automations WHERE user_id = ? ORDER BY lower(name), id', [$userId]);
        $names = $this->names($userId);
        $last = [];
        foreach ($this->db->fetchAll('SELECT DISTINCT ON (r.automation_id) r.* FROM automation_runs r JOIN automations a ON a.id = r.automation_id WHERE a.user_id = ? ORDER BY r.automation_id, r.id DESC', [$userId]) as $run) {
            $last[(int) $run['automation_id']] = self::run($run);
        }

        return ['automations' => array_map(static fn (array $row): array => self::present($row, $names) + ['last_run' => $last[(int) $row['id']] ?? null], $rows)];
    }

    /** @return array{runs: list<array<string, mixed>>} */
    public function runs(int $userId, int $limit = 30): array
    {
        return ['runs' => array_map(static fn (array $row): array => ['name' => (string) $row['name']] + self::run($row), $this->db->fetchAll(
            'SELECT r.*, a.name FROM automation_runs r JOIN automations a ON a.id = r.automation_id WHERE a.user_id = ? ORDER BY r.id DESC LIMIT ?',
            [$userId, max(1, min(200, $limit))]
        ))];
    }

    /**
     * @param array<string, mixed> $input
     * @param callable(string): bool $can whether the caller holds a scope
     * @return array{automation: array<string, mixed>}
     */
    public function save(int $userId, ?int $id, array $input, callable $can): array
    {
        $old = $id === null ? null : $this->find($userId, $id);
        if ($id === null && (int) $this->db->fetchScalar('SELECT COUNT(*) FROM automations WHERE user_id = ?', [$userId]) >= self::MAX_RULES) {
            throw ValidationException::withFields(['name' => 'There are already ' . self::MAX_RULES . ' rules. Delete one first.']);
        }
        $names = $this->names($userId);
        $watched = $old === null ? [] : self::sensors($old['trigger'], $old['conditions']);
        $trigger = $this->trigger($input['trigger'] ?? $old['trigger'] ?? null, $names, $watched);
        $conditions = $this->conditions($input['conditions'] ?? $old['conditions'] ?? [], $names, $watched);
        $actions = $this->actions($input['actions'] ?? $old['actions'] ?? null);
        $this->allowed($userId, $actions, $can);
        if (self::sensors($trigger, $conditions) !== []) {
            if (!$can('homeassistant:read')) {
                throw new ForbiddenException('This key also needs homeassistant:read for a rule that reads Home Assistant.');
            }
            if (!$this->admin($userId)) {
                throw new ForbiddenException('Only an admin can make a rule that reads Home Assistant.');
            }
        }
        $name = is_string($input['name'] ?? $old['name'] ?? '') ? trim((string) ($input['name'] ?? $old['name'] ?? '')) : '';
        if ($name === '') {
            $name = ucfirst(self::when($trigger, $names));
        }
        $numbers = [];
        // A room is left and entered often, and each change counts. A place's edge can flicker, so that rests.
        $rest = $trigger['kind'] === 'state' ? 0 : 10;
        $same = $old !== null && ($old['trigger']['kind'] === 'state') === ($trigger['kind'] === 'state');
        foreach (['wait_minutes' => [$old['wait_minutes'] ?? 0, 240], 'cooldown_minutes' => [$same ? $old['cooldown_minutes'] : $rest, 1440]] as $key => [$default, $max]) {
            $value = filter_var($input[$key] ?? $default, FILTER_VALIDATE_INT);
            if ($value === false || $value < 0 || $value > $max) {
                throw ValidationException::withFields([$key => $key . ' must be 0 to ' . $max . '.']);
            }
            $numbers[$key] = $value;
        }
        $enabled = $input['enabled'] ?? $old['enabled'] ?? true;
        if (!is_bool($enabled)) {
            throw ValidationException::withFields(['enabled' => 'enabled must be true or false.']);
        }
        $values = [mb_substr($name, 0, 80), (int) $enabled, self::json($trigger), self::json($conditions === [] ? new \stdClass() : $conditions), self::json($actions), $numbers['wait_minutes'], $numbers['cooldown_minutes']];
        if ($id === null) {
            $id = (int) $this->db->fetchScalar(
                'INSERT INTO automations (name, enabled, trigger, conditions, actions, wait_minutes, cooldown_minutes, user_id) VALUES (?, ?::int::boolean, ?::jsonb, ?::jsonb, ?::jsonb, ?, ?, ?) RETURNING id',
                [...$values, $userId]
            );
        } else {
            // A changed rule starts over, so one that was waiting does not run as the new one.
            $this->db->execute(
                "UPDATE automations SET name = ?, enabled = ?::int::boolean, trigger = ?::jsonb, conditions = ?::jsonb, actions = ?::jsonb, wait_minutes = ?, cooldown_minutes = ?, pending_at = NULL, seen = NULL, saved_at = (now() AT TIME ZONE 'UTC') WHERE id = ? AND user_id = ?",
                [...$values, $id, $userId]
            );
        }

        return ['automation' => self::present($this->row($userId, $id), $names)];
    }

    /** @return array{ok: true, id: int} */
    public function delete(int $userId, int $id, bool $confirm): array
    {
        $this->row($userId, $id);
        if (!$confirm) {
            throw ValidationException::withFields(['confirm' => 'Deleting a rule needs confirm set to true.']);
        }
        $this->db->execute('DELETE FROM automations WHERE id = ? AND user_id = ?', [$id, $userId]);

        return ['ok' => true, 'id' => $id];
    }

    /** @return array<string, mixed> one rule with its parts decoded */
    public function find(int $userId, int $id): array
    {
        return self::decode($this->row($userId, $id));
    }

    /**
     * @param list<array<string, mixed>> $actions
     * @param callable(string): bool $can
     */
    public function allowed(int $userId, array $actions, callable $can): void
    {
        foreach ($actions as $action) {
            $scope = self::NEEDS[$action['do']];
            if (!$can($scope)) {
                throw new ForbiddenException('This key also needs ' . $scope . ' for a rule that does this.');
            }
            if ($action['do'] === 'home' && !$this->admin($userId)) {
                throw new ForbiddenException('Only an admin can make a rule that controls Home Assistant.');
            }
        }
    }

    public function admin(int $userId): bool
    {
        return (int) $this->db->fetchScalar('SELECT is_admin FROM users WHERE id = ?', [$userId]) === 1;
    }

    /**
     * What a form or an assistant can pick from.
     *
     * @param list<array<string, mixed>> $salvos
     * @return array<string, mixed>
     */
    public function options(int $userId, array $salvos, ?HomeStates $home): array
    {
        $entities = [];
        $sensors = [];
        $answered = true;
        if ($home !== null && $this->admin($userId) && $home->configured()) {
            $states = $home->all();
            $answered = $states !== null;
            foreach ($states ?? [] as $row) {
                $id = is_string($row['entity_id'] ?? null) ? $row['entity_id'] : '';
                $domain = (string) strstr($id, '.', true);
                if (isset(self::HOME[$domain])) {
                    $name = $row['attributes']['friendly_name'] ?? '';
                    $entities[] = ['id' => $id, 'name' => is_string($name) && $name !== '' ? $name : $id, 'services' => self::HOME[$domain]];
                }
            }
            $sensors = array_map(
                static fn (array $one): array => ['id' => $one['id'], 'name' => $one['name'], 'choices' => $one['choices']],
                HomeStates::catalog($states ?? [], static fn (array $one): bool => $one['choices'] !== [])
            );
            usort($entities, static fn (array $a, array $b): int => strnatcasecmp($a['name'], $b['name']));
        }

        return [
            'places' => array_map(static fn (array $one): array => ['id' => $one['id'], 'name' => $one['name'], 'kind' => $one['kind']], (new LocationService($this->db, new \Dashboard\Support\Clock('UTC')))->places($userId)),
            'alerts' => array_map(static fn (array $one): array => ['id' => $one['id'], 'name' => $one['name']], AlertRules::fromDatabase($this->db)->list($userId)['alerts']),
            'salvos' => array_map(static fn (array $one): array => ['slug' => (string) ($one['slug'] ?? ''), 'name' => (string) ($one['name'] ?? $one['slug'] ?? '')], $salvos),
            'entities' => $entities,
            'sensors' => $sensors,
            'home_answered' => $answered,
        ];
    }

    /** @return array<string, mixed> */
    public static function decode(array $row): array
    {
        foreach (['trigger', 'conditions', 'actions'] as $key) {
            $row[$key] = json_decode((string) $row[$key], true) ?? [];
        }
        $row['id'] = (int) $row['id'];
        $row['user_id'] = (int) $row['user_id'];
        $row['enabled'] = in_array($row['enabled'], [true, 1, '1', 't', 'true'], true);
        $row['wait_minutes'] = (int) $row['wait_minutes'];
        $row['cooldown_minutes'] = (int) $row['cooldown_minutes'];

        return $row;
    }

    /**
     * "the car leaves Home"
     *
     * @param array<string, mixed> $trigger
     * @param array{places: array<int, string>, alerts: array<int, string>} $names
     */
    public static function when(array $trigger, array $names): string
    {
        $place = $names['places'][$trigger['place_id'] ?? 0] ?? 'a deleted place';
        $alert = $names['alerts'][$trigger['alert_id'] ?? 0] ?? 'a deleted alert';
        $me = ($trigger['who'] ?? '') === 'me';

        return match ($trigger['kind'] ?? '') {
            'arrive' => ($me ? 'I arrive at ' : 'the car arrives at ') . $place,
            'leave' => ($me ? 'I leave ' : 'the car leaves ') . $place,
            'alert_on' => $alert . ' starts',
            'alert_off' => $alert . ' is over',
            'state' => $trigger['name'] . ' changes to ' . $trigger['is'],
            'time' => 'it is ' . self::clock((string) $trigger['at']) . self::days($trigger['days'] ?? []),
            default => 'nothing',
        };
    }

    /**
     * @param array<string, mixed> $conditions
     * @param array{places: array<int, string>, alerts: array<int, string>} $names
     * @return list<string>
     */
    public static function only(array $conditions, array $names): array
    {
        $out = [];
        foreach ($conditions['where'] ?? [] as $one) {
            $out[] = ($one['who'] === 'me' ? 'I am ' : 'the car is ') . ($one['there'] ? 'at ' : 'not at ') . ($names['places'][$one['place_id']] ?? 'a deleted place');
        }
        if (isset($conditions['state'])) {
            $out[] = $conditions['state']['name'] . ' is ' . $conditions['state']['is'];
        }
        if (isset($conditions['after'], $conditions['before'])) {
            $out[] = 'it is between ' . self::clock($conditions['after']) . ' and ' . self::clock($conditions['before']);
        }
        if (($conditions['days'] ?? []) !== []) {
            $out[] = 'it is' . self::days($conditions['days']);
        }

        return $out;
    }

    /** @param array<string, mixed> $action */
    public static function does(array $action): string
    {
        return match ($action['do']) {
            'notify' => 'tell me "' . $action['title'] . '"',
            'todo' => 'add the todo "' . $action['title'] . '"',
            'salvo' => 'run the Wake Hub salvo ' . $action['slug'],
            'home' => self::VERBS[$action['service']] . ' ' . ($action['name'] ?? $action['entity_id']),
            default => '',
        };
    }

    private const VERBS = ['turn_on' => 'turn on', 'turn_off' => 'turn off', 'lock' => 'lock', 'close_cover' => 'close'];

    /** @return array{places: array<int, string>, alerts: array<int, string>} */
    public function names(int $userId): array
    {
        $map = static fn (array $rows): array => array_column($rows, 'name', 'id');

        return ['places' => $map($this->db->fetchAll('SELECT id, name FROM places WHERE user_id = ?', [$userId])), 'alerts' => $map($this->db->fetchAll('SELECT id, name FROM alert_rules WHERE user_id = ?', [$userId]))];
    }

    /**
     * The Home Assistant sensors a rule reads.
     *
     * @param array<string, mixed> $trigger
     * @param array<string, mixed> $conditions
     * @return list<array{entity_id: string, name: string, is: string}>
     */
    private static function sensors(array $trigger, array $conditions): array
    {
        $out = isset($conditions['state']) ? [$conditions['state']] : [];
        if ($trigger['kind'] === 'state') {
            unset($trigger['kind']);
            $out[] = $trigger;
        }

        return $out;
    }

    /**
     * A sensor and a state it can be in. One the rule already had is kept without asking, so a rule can be
     * changed while Home Assistant is down.
     *
     * @param list<array{entity_id: string, name: string, is: string}> $watched
     * @return array{entity_id: string, name: string, is: string}
     */
    private function sensor(mixed $input, string $field, array $watched): array
    {
        $bad = static fn (string $text): ValidationException => ValidationException::withFields([$field => $text]);
        $id = is_array($input) ? ($input['entity_id'] ?? null) : null;
        $is = is_array($input) ? ($input['is'] ?? null) : null;
        if (!is_string($id) || $id === '' || !is_string($is)) {
            throw $bad('Pick a Home Assistant sensor and what it says.');
        }
        foreach ($watched as $one) {
            if ($one['entity_id'] === $id && $one['is'] === $is) {
                return $one;
            }
        }
        $states = $this->home?->all() ?? throw $bad('Home Assistant did not answer, so that sensor could not be checked. Try again in a minute.');
        $found = HomeStates::catalog($states, static fn (array $one): bool => $one['id'] === $id && $one['choices'] !== [])[0] ?? throw $bad('Home Assistant has no sensor ' . mb_substr($id, 0, 100) . ' with states to pick from.');
        if (!in_array($is, $found['choices'], true)) {
            throw $bad($found['name'] . ' can be ' . implode(' or ', $found['choices']) . '.');
        }

        return ['entity_id' => $id, 'name' => $found['name'], 'is' => $is];
    }

    /**
     * @param array{places: array<int, string>, alerts: array<int, string>} $names
     * @param list<array{entity_id: string, name: string, is: string}> $watched
     * @return array<string, mixed>
     */
    private function trigger(mixed $input, array $names, array $watched): array
    {
        $bad = static fn (string $text): ValidationException => ValidationException::withFields(['trigger' => $text]);
        $kind = is_array($input) ? ($input['kind'] ?? '') : '';
        if (!is_array($input) || !in_array($kind, self::TRIGGERS, true)) {
            throw $bad('trigger needs a kind: ' . implode(', ', self::TRIGGERS) . '.');
        }
        if ($kind === 'time') {
            return ['kind' => 'time', 'at' => self::time($input['at'] ?? null) ?? throw $bad('Pick a time, such as 17:30.'), 'days' => self::weekdays($input['days'] ?? [], 'trigger')];
        }
        if ($kind === 'arrive' || $kind === 'leave') {
            if (!in_array($input['who'] ?? '', LocationService::WHO, true)) {
                throw $bad('who must be me or car.');
            }
            $place = filter_var($input['place_id'] ?? null, FILTER_VALIDATE_INT);
            if ($place === false || !isset($names['places'][$place])) {
                throw $bad('Pick one of the saved places.');
            }

            return ['kind' => $kind, 'who' => $input['who'], 'place_id' => $place];
        }
        if ($kind === 'state') {
            return ['kind' => 'state'] + $this->sensor($input, 'trigger', $watched);
        }
        $alert = filter_var($input['alert_id'] ?? null, FILTER_VALIDATE_INT);
        if ($alert === false || !isset($names['alerts'][$alert])) {
            throw $bad('Pick one of the alerts.');
        }

        return ['kind' => $kind, 'alert_id' => $alert];
    }

    /**
     * @param array{places: array<int, string>, alerts: array<int, string>} $names
     * @param list<array{entity_id: string, name: string, is: string}> $watched
     * @return array<string, mixed>
     */
    private function conditions(mixed $input, array $names, array $watched): array
    {
        $bad = static fn (string $text): ValidationException => ValidationException::withFields(['conditions' => $text]);
        if (!is_array($input)) {
            throw $bad('conditions must be an object.');
        }
        $out = [];
        $where = $input['where'] ?? [];
        if (!is_array($where) || !array_is_list($where) || count($where) > 4) {
            throw $bad('where must be a list of up to 4.');
        }
        foreach ($where as $one) {
            $place = is_array($one) ? filter_var($one['place_id'] ?? null, FILTER_VALIDATE_INT) : false;
            if ($place === false || !isset($names['places'][$place]) || !in_array($one['who'] ?? '', LocationService::WHO, true) || !is_bool($one['there'] ?? null)) {
                throw $bad('Each where needs who (me or car), one of the saved places, and there as true or false.');
            }
            $out['where'][] = ['who' => $one['who'], 'place_id' => $place, 'there' => $one['there']];
        }
        if (($input['state'] ?? null) !== null) {
            $out['state'] = $this->sensor($input['state'], 'conditions', $watched);
        }
        $after = $input['after'] ?? '';
        $before = $input['before'] ?? '';
        if ($after !== '' || $before !== '') {
            $after = self::time($after);
            $before = self::time($before);
            if ($after === null || $before === null || $after === $before) {
                throw $bad('Pick both times, and make them different.');
            }
            $out += ['after' => $after, 'before' => $before];
        }
        $days = self::weekdays($input['days'] ?? [], 'conditions');

        return $days === [] ? $out : $out + ['days' => $days];
    }

    /** @return list<array<string, mixed>> */
    private function actions(mixed $input): array
    {
        $bad = static fn (string $text): ValidationException => ValidationException::withFields(['actions' => $text]);
        if (!is_array($input) || !array_is_list($input) || $input === [] || count($input) > self::MAX_ACTIONS) {
            throw $bad('Pick 1 to ' . self::MAX_ACTIONS . ' things to do.');
        }
        $out = [];
        foreach ($input as $one) {
            $do = is_array($one) ? ($one['do'] ?? '') : '';
            if (!is_array($one) || !is_string($do) || !isset(self::NEEDS[$do])) {
                throw $bad('do must be ' . implode(', ', array_keys(self::NEEDS)) . '.');
            }
            if ($do === 'notify' || $do === 'todo') {
                $title = is_string($one['title'] ?? null) ? trim($one['title']) : '';
                if ($title === '' || mb_strlen($title) > 160) {
                    throw $bad('Enter 1 to 160 characters for what to say.');
                }
                $out[] = $do === 'todo' ? ['do' => 'todo', 'title' => $title] : [
                    'do' => 'notify', 'title' => $title, 'web' => ($one['web'] ?? true) !== false, 'phone' => ($one['phone'] ?? true) !== false, 'pod' => ($one['pod'] ?? false) === true, 'urgent' => ($one['urgent'] ?? false) === true,
                ];
            } elseif ($do === 'salvo') {
                $slug = is_string($one['slug'] ?? null) ? $one['slug'] : '';
                if (preg_match('/^[A-Za-z0-9][A-Za-z0-9-]{0,80}$/', $slug) !== 1) {
                    throw $bad('Pick a Wake Hub salvo.');
                }
                $out[] = ['do' => 'salvo', 'slug' => $slug];
            } else {
                $entity = is_string($one['entity_id'] ?? null) ? $one['entity_id'] : '';
                $service = $one['service'] ?? '';
                if (preg_match('/^([a-z_]+)\.[a-z0-9_]{1,200}$/', $entity, $m) !== 1 || !in_array($service, self::HOME[$m[1]] ?? [], true)) {
                    throw $bad('A rule can turn on or off a light, switch, fan, or toggle, run a scene or script, lock a lock, close a cover, or turn off a player. It cannot unlock or open.');
                }
                $name = is_string($one['name'] ?? null) ? mb_substr(trim($one['name']), 0, 100) : '';
                $out[] = ['do' => 'home', 'entity_id' => $entity, 'service' => $service] + ($name === '' ? [] : ['name' => $name]);
            }
        }

        return $out;
    }

    /** @return list<int> 1 is Monday. Every day is an empty list. */
    private static function weekdays(mixed $input, string $field): array
    {
        $days = is_array($input) ? array_values(array_unique(array_map(static fn (mixed $one): int => is_numeric($one) ? (int) $one : 0, $input))) : [0];
        sort($days);
        if (array_filter($days, static fn (int $one): bool => $one < 1 || $one > 7) !== []) {
            throw ValidationException::withFields([$field => 'days are 1 for Monday to 7 for Sunday.']);
        }

        return count($days) === 7 ? [] : $days;
    }

    private static function time(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $value) === 1 ? $value : null;
    }

    private static function clock(string $time): string
    {
        return (new \DateTimeImmutable('2000-01-01 ' . $time))->format('g:i A');
    }

    /** @param list<int> $days */
    private static function days(array $days): string
    {
        $names = [1 => 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];

        return match ($days) {
            [] => '',
            [1, 2, 3, 4, 5] => ' on a weekday',
            [6, 7] => ' on a weekend',
            default => ' on ' . implode(', ', array_map(static fn (int $day): string => $names[$day], $days)),
        };
    }

    /** @return array<string, mixed> */
    private function row(int $userId, int $id): array
    {
        return $this->db->fetchOne('SELECT * FROM automations WHERE id = ? AND user_id = ?', [$id, $userId]) ?? throw new NotFoundException('That rule is not here.');
    }

    /**
     * @param array<string, mixed> $row
     * @param array{places: array<int, string>, alerts: array<int, string>} $names
     * @return array<string, mixed>
     */
    private static function present(array $row, array $names): array
    {
        $rule = self::decode($row);

        return [
            'id' => $rule['id'], 'name' => (string) $rule['name'], 'enabled' => $rule['enabled'],
            'trigger' => $rule['trigger'], 'conditions' => (object) $rule['conditions'], 'actions' => $rule['actions'],
            'wait_minutes' => $rule['wait_minutes'], 'cooldown_minutes' => $rule['cooldown_minutes'],
            'when' => self::when($rule['trigger'], $names), 'only' => self::only($rule['conditions'], $names), 'does' => array_map(self::does(...), $rule['actions']),
            'waiting' => $rule['pending_at'] !== null,
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array{automation_id: int, at: string, why: string, ok: bool, results: list<array{does: string, ok: bool, error: string}>}
     */
    private static function run(array $row): array
    {
        return [
            'automation_id' => (int) $row['automation_id'], 'at' => str_replace(' ', 'T', (string) $row['at']) . 'Z', 'why' => (string) $row['why'],
            'ok' => in_array($row['ok'], [true, 1, '1', 't', 'true'], true), 'results' => json_decode((string) $row['results'], true) ?? [],
        ];
    }

    private static function json(mixed $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
