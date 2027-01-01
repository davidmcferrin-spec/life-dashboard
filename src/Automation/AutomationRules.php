<?php

declare(strict_types=1);

namespace Dashboard\Automation;

use Dashboard\Alerts\AlertReadings;
use Dashboard\DB\Database;
use Dashboard\Home\HomeAssistant;
use Dashboard\Home\HomeStates;
use Dashboard\Homelab\HomelabService;
use Dashboard\Support\NotFoundException;
use Dashboard\Support\ValidationException;
use Dashboard\WakeHub\WakeHubService;

/**
 * The saved automations and blocks: when any of these happens, only if this is so, do these steps.
 * Running them is AutomationRunner. Triggers, Conditions, Steps, and Actions each check their own part.
 */
final class AutomationRules
{
    private const MAX_RULES = 100;

    private const MAX_BLOCKS = 60;

    public function __construct(private readonly Database $db, private readonly Facts $facts) {}

    /** @return array<string, mixed> */
    public function list(int $userId): array
    {
        $known = new Known($this->db, $userId);
        $last = [];
        foreach ($this->db->fetchAll('SELECT DISTINCT ON (r.automation_id) r.* FROM automation_runs r JOIN automations a ON a.id = r.automation_id WHERE a.user_id = ? ORDER BY r.automation_id, r.id DESC', [$userId]) as $run) {
            $last[(int) $run['automation_id']] = self::run($run);
        }

        return [
            'automations' => array_map(
                static fn (array $row): array => self::present($row, $known) + ['last_run' => $last[(int) $row['id']] ?? null],
                $this->db->fetchAll('SELECT * FROM automations WHERE user_id = ? AND steps IS NOT NULL ORDER BY lower(name), id', [$userId])
            ),
            'blocks' => $this->blocks($userId, $known),
            'asks' => $this->asks($userId),
            'live' => $this->live(),
        ];
    }

    /** @return array<string, mixed> */
    public function get(int $userId, int $id): array
    {
        return ['automation' => self::present($this->row($userId, $id), new Known($this->db, $userId))];
    }

    /**
     * The ones picked for the phone app. asks says that a step asks first, so the phone asks before it runs one.
     *
     * @return list<array{id: int, name: string, does: list<string>, asks: bool}>
     */
    public function onPhone(int $userId): array
    {
        $known = new Known($this->db, $userId);

        return array_map(static function (array $row) use ($known): array {
            $one = self::decode($row);

            return ['id' => $one['id'], 'name' => (string) $one['name'], 'does' => Steps::say($one['steps'], $known), 'asks' => Steps::ask($one['steps'], $known)];
        }, $this->db->fetchAll('SELECT * FROM automations WHERE user_id = ? AND on_phone AND steps IS NOT NULL ORDER BY lower(name), id', [$userId]));
    }

    /** @return array{runs: list<array<string, mixed>>} */
    public function runs(int $userId, int $limit = 30, ?int $id = null): array
    {
        return ['runs' => array_map(static fn (array $row): array => ['name' => (string) $row['name']] + self::run($row), $this->db->fetchAll(
            'SELECT r.*, a.name FROM automation_runs r JOIN automations a ON a.id = r.automation_id WHERE a.user_id = ? AND (?::bigint IS NULL OR a.id = ?) ORDER BY r.id DESC LIMIT ?',
            [$userId, $id, $id, max(1, min(200, $limit))]
        ))];
    }

    /** @return list<array<string, mixed>> what waits for a yes or a no */
    public function asks(int $userId): array
    {
        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'], 'run_id' => (int) $row['run_id'], 'name' => (string) $row['name'], 'says' => (string) $row['says'], 'why' => (string) $row['why'],
            'asked_at' => self::stamp($row['asked_at']), 'expires_at' => self::stamp($row['expires_at']),
        ], $this->db->fetchAll(
            'SELECT q.*, a.name, r.why FROM automation_asks q JOIN automation_runs r ON r.id = q.run_id JOIN automations a ON a.id = r.automation_id WHERE q.user_id = ? AND q.answer IS NULL ORDER BY q.id',
            [$userId]
        ));
    }

    /**
     * Whether Home Assistant is heard at once. Without that, everything is looked at every 2 minutes.
     *
     * @return array{running: bool, home: bool}
     */
    public function live(): array
    {
        $row = $this->db->fetchOne("SELECT home, beat_at > (now() AT TIME ZONE 'UTC') - interval '90 seconds' AS fresh FROM automation_live WHERE id = 1");
        $fresh = $row !== null && self::truthy($row['fresh']);

        return ['running' => $fresh, 'home' => $fresh && self::truthy($row['home'])];
    }

    /**
     * @param array<string, mixed> $input
     * @param callable(string): bool $can whether the caller holds a scope
     * @return array<string, mixed> automation, and hook once when its web address was just made
     */
    public function save(int $userId, ?int $id, array $input, callable $can): array
    {
        $old = $id === null ? null : self::decode($this->row($userId, $id));
        if ($id === null && (int) $this->db->fetchScalar('SELECT COUNT(*) FROM automations WHERE user_id = ?', [$userId]) >= self::MAX_RULES) {
            throw ValidationException::withFields(['name' => 'There are already ' . self::MAX_RULES . ' automations. Delete one first.']);
        }
        if (isset($input['trigger']) || isset($input['actions']) || isset($input['conditions'])) {
            throw ValidationException::withFields(['triggers' => 'Automations now take triggers, only_if, and steps. list_automation_options says what each can be.']);
        }
        $clean = $this->clean($userId, $input, $old, $can);
        $known = new Known($this->db, $userId);
        $name = $input['name'] ?? $old['name'] ?? '';
        $name = is_string($name) ? trim($name) : '';
        if ($name === '') {
            $name = $clean['triggers'] === [] ? 'Run by hand' : ucfirst(Triggers::say($clean['triggers'][0], $known));
        }
        $numbers = [];
        // A place's edge and a number near its limit can flicker, so those rest. A room is left and entered often, and each counts.
        $kinds = array_column($clean['triggers'], 'kind');
        $rest = array_intersect($kinds, ['arrive', 'leave', 'both_home', 'both_away']) !== [] ? 10 : (array_intersect(array_column($clean['triggers'], 'op'), ['over', 'under']) !== [] ? 5 : 0);
        foreach (['cooldown_minutes' => [$old['cooldown_minutes'] ?? $rest, 0], 'ask_minutes' => [$old['ask_minutes'] ?? 60, 1]] as $key => [$default, $min]) {
            $value = filter_var($input[$key] ?? $default, FILTER_VALIDATE_INT);
            if ($value === false || $value < $min || $value > 1440) {
                throw ValidationException::withFields([$key => $key . ' must be ' . $min . ' to 1440.']);
            }
            $numbers[$key] = $value;
        }
        $again = $input['again'] ?? $old['again'] ?? 'skip';
        $enabled = $input['enabled'] ?? $old['enabled'] ?? true;
        $onPhone = $input['on_phone'] ?? $old['on_phone'] ?? false;
        if (!is_bool($onPhone)) {
            throw ValidationException::withFields(['on_phone' => 'on_phone must be true or false.']);
        }
        if (!in_array($again, ['skip', 'restart'], true) || !is_bool($enabled)) {
            throw ValidationException::withFields(['again' => 'again must be skip or restart, and enabled must be true or false.']);
        }
        $hook = null;
        $hash = $old['hook_hash'] ?? null;
        if (!in_array('webhook', $kinds, true)) {
            $hash = null;
        } elseif ($hash === null || ($input['new_hook'] ?? false) === true) {
            $hook = bin2hex(random_bytes(24));
            $hash = hash('sha256', $hook);
        }
        $values = [
            mb_substr($name, 0, 80), (int) $enabled, self::json($clean['triggers']), $clean['only_if'] === null ? null : self::json($clean['only_if']), self::json($clean['steps']),
            $again, $numbers['cooldown_minutes'], $numbers['ask_minutes'], $hash, (int) $onPhone,
        ];
        $id = $this->db->transaction(function () use ($userId, $id, $values, $old, $clean, $enabled): int {
            if ($id === null) {
                return (int) $this->db->fetchScalar(
                    'INSERT INTO automations (name, enabled, triggers, only_if, steps, again, cooldown_minutes, ask_minutes, hook_hash, on_phone, user_id) VALUES (?, ?::int::boolean, ?::jsonb, ?::jsonb, ?::jsonb, ?, ?, ?, ?, ?::int::boolean, ?) RETURNING id',
                    [...$values, $userId]
                );
            }
            $this->db->execute(
                "UPDATE automations SET name = ?, enabled = ?::int::boolean, triggers = ?::jsonb, only_if = ?::jsonb, steps = ?::jsonb, again = ?, cooldown_minutes = ?, ask_minutes = ?, hook_hash = ?, on_phone = ?::int::boolean, saved_at = (now() AT TIME ZONE 'UTC') WHERE id = ? AND user_id = ?",
                [...$values, $id, $userId]
            );
            // Changed triggers start over, so one that was waiting does not run as the new one.
            if ($old['triggers'] != $clean['triggers'] || !$old['enabled'] || !$enabled) {
                $this->db->execute('DELETE FROM automation_seen WHERE automation_id = ?', [$id]);
            }

            return $id;
        });

        return $this->get($userId, $id) + ($hook === null ? [] : ['hook' => '/hooks/' . $hook]);
    }

    /**
     * The three parts, checked. A dry run uses this for one that is not saved.
     *
     * @param array<string, mixed> $input
     * @param array<string, mixed>|null $old
     * @param callable(string): bool $can
     * @return array{triggers: list<array<string, mixed>>, only_if: array<string, mixed>|null, steps: list<array<string, mixed>>}
     */
    public function clean(int $userId, array $input, ?array $old, callable $can): array
    {
        $known = new Known($this->db, $userId, $this->facts, $can);
        $known->keep($old);
        $only = array_key_exists('only_if', $input) ? $input['only_if'] : $old['only_if'] ?? null;
        $steps = Steps::clean($input['steps'] ?? $old['steps'] ?? null, $known);
        Steps::allowed($steps, $known);

        return [
            'triggers' => Triggers::clean($input['triggers'] ?? $old['triggers'] ?? [], $known),
            'only_if' => $only === null || $only === [] ? null : Conditions::clean($only, $known, 'only_if'),
            'steps' => $steps,
        ];
    }

    /** @return array{ok: true, id: int} */
    public function delete(int $userId, int $id, bool $confirm): array
    {
        $this->row($userId, $id);
        self::confirmed($confirm, 'Deleting an automation');
        $this->db->execute('DELETE FROM automations WHERE id = ? AND user_id = ?', [$id, $userId]);

        return ['ok' => true, 'id' => $id];
    }

    /** @return array<string, mixed> one automation with its parts decoded */
    public function find(int $userId, int $id): array
    {
        return self::decode($this->row($userId, $id));
    }

    /** @param callable(string): bool $can */
    public function allowed(int $userId, int $id, callable $can): void
    {
        Steps::allowed($this->find($userId, $id)['steps'], new Known($this->db, $userId, $this->facts, $can));
    }

    /** @return list<array<string, mixed>> */
    public function blocks(int $userId, ?Known $known = null): array
    {
        $known ??= new Known($this->db, $userId);
        $used = $this->db->fetchAll('SELECT name, steps::text AS steps FROM automations WHERE user_id = ? AND steps IS NOT NULL UNION ALL SELECT name, steps::text FROM automation_blocks WHERE user_id = ?', [$userId, $userId]);

        return array_map(static fn (array $one): array => $one + [
            'does' => Steps::say($one['steps'], $known),
            'used_by' => array_values(array_column(array_filter($used, static fn (array $row): bool => preg_match('/"block_id": ' . $one['id'] . '\b/', (string) $row['steps']) === 1), 'name')),
        ], $known->blocks());
    }

    /**
     * @param array<string, mixed> $input
     * @param callable(string): bool $can
     * @return array{block: array<string, mixed>}
     */
    public function saveBlock(int $userId, ?int $id, array $input, callable $can): array
    {
        $known = new Known($this->db, $userId, $this->facts, $can);
        $old = $id === null ? null : ($known->block($id) ?? throw new NotFoundException('That block is not here.'));
        if ($id === null && count($known->blocks()) >= self::MAX_BLOCKS) {
            throw ValidationException::withFields(['name' => 'There are already ' . self::MAX_BLOCKS . ' blocks.']);
        }
        $known->keep($old);
        $name = is_string($input['name'] ?? $old['name'] ?? null) ? trim($input['name'] ?? $old['name']) : '';
        $about = is_string($input['about'] ?? $old['about'] ?? '') ? trim($input['about'] ?? $old['about'] ?? '') : '';
        if ($name === '' || mb_strlen($name) > 80 || mb_strlen($about) > 300) {
            throw ValidationException::withFields(['name' => 'A block needs a name of up to 80 characters, and about is up to 300.']);
        }
        foreach ($known->blocks() as $other) {
            if ($other['id'] !== $id && mb_strtolower($other['name']) === mb_strtolower($name)) {
                throw ValidationException::withFields(['name' => 'There is already a block with that name.']);
            }
        }
        $steps = Steps::clean($input['steps'] ?? $old['steps'] ?? null, $known, $id);
        Steps::allowed($steps, $known);
        if ($id === null) {
            $id = (int) $this->db->fetchScalar('INSERT INTO automation_blocks (user_id, name, about, steps) VALUES (?, ?, ?, ?::jsonb) RETURNING id', [$userId, $name, $about, self::json($steps)]);
        } else {
            $this->db->execute("UPDATE automation_blocks SET name = ?, about = ?, steps = ?::jsonb, saved_at = (now() AT TIME ZONE 'UTC') WHERE id = ? AND user_id = ?", [$name, $about, self::json($steps), $id, $userId]);
        }

        return ['block' => array_column($this->blocks($userId), null, 'id')[$id]];
    }

    /** @return array{ok: true, id: int} */
    public function deleteBlock(int $userId, int $id, bool $confirm): array
    {
        $block = array_column($this->blocks($userId), null, 'id')[$id] ?? throw new NotFoundException('That block is not here.');
        if ($block['used_by'] !== []) {
            throw ValidationException::withFields(['id' => 'It is used by ' . implode(', ', $block['used_by']) . '. Take it out there first.']);
        }
        self::confirmed($confirm, 'Deleting a block');
        $this->db->execute('DELETE FROM automation_blocks WHERE id = ? AND user_id = ?', [$id, $userId]);

        return ['ok' => true, 'id' => $id];
    }

    /**
     * What a form or an assistant can pick from. A source that does not answer is named in problems.
     * With find, only the entities and readings that match. most cuts those lists, since a house can have thousands.
     *
     * @param callable(string): bool $can
     * @return array<string, mixed>
     */
    public function options(int $userId, callable $can, string $find = '', int $most = PHP_INT_MAX): array
    {
        $admin = $this->facts->admin($userId);
        $sun = $this->facts->sun($userId);
        $clock = fn (int $at): string => (new \DateTimeImmutable('@' . $at))->setTimezone($this->facts->clock->timezone())->format('g:i A');
        $problems = [];
        $ask = static function (string $what, callable $read, array $empty = []) use (&$problems): array {
            try {
                return $read();
            } catch (\Throwable $e) {
                $problems[] = $what . ': ' . ($e instanceof \PDOException ? 'not answering' : mb_substr($e->getMessage(), 0, 200));

                return $empty;
            }
        };
        $hub = (new \Dashboard\WakeHub\WakeHubSettings($this->db))->credentials($userId) !== null && $can('wakehub:read');
        $wake = WakeHubService::fromDatabase($this->db);
        $states = $admin && $can('homeassistant:read') ? $this->facts->states() : null;
        if ($states === null && $admin && $can('homeassistant:read') && (new HomeStates($this->db))->configured()) {
            $problems[] = 'Home Assistant did not answer.';
        }
        $choices = array_column(HomeStates::catalog($states ?? []), null, 'id');
        $entities = [];
        foreach ($states ?? [] as $row) {
            $id = is_string($row['entity_id'] ?? null) ? $row['entity_id'] : '';
            $said = HomeStates::reading([$row], $id);
            $name = $row['attributes']['friendly_name'] ?? '';
            $entities[] = [
                'id' => $id, 'name' => is_string($name) && $name !== '' ? $name : $id, 'choices' => $choices[$id]['choices'] ?? [], 'unit' => $choices[$id]['unit'] ?? '',
                'now' => $said === null ? mb_substr(is_scalar($row['state'] ?? null) ? (string) $row['state'] : '', 0, 40) : Facts::say($said + ['raw' => '']),
            ];
        }
        $match = static fn (string $text): bool => $find === '' || mb_stripos($text, $find) !== false;
        $entities = array_values(array_filter($entities, static fn (array $one): bool => $match($one['name'] . ' ' . $one['id'])));
        usort($entities, static fn (array $a, array $b): int => strnatcasecmp($a['name'], $b['name']));
        $unraid = $admin && $can('unraid:read') && trim((string) ((new \Dashboard\Homelab\Settings($this->db))->stored($userId, 'unraid')['base_url'] ?? '')) !== '';
        $short = static fn (array $rows): array => array_map(static fn (array $one): array => ['id' => (string) ($one['id'] ?? ''), 'name' => (string) ($one['name'] ?? $one['id'] ?? '')], $rows);
        $readings = $ask('Readings', fn (): array => (new AlertReadings($this->db, $wake, $userId, $admin && $can('system:read')))->catalog()['readings']);

        return [
            'triggers' => Triggers::KINDS,
            'conditions' => Conditions::KINDS,
            'sun' => $sun === null ? null : ['rise' => $clock($sun[0]), 'set' => $clock($sun[1])],
            'actions' => array_map(static fn (string $do, array $one): array => ['do' => $do, 'label' => $one['label'], 'can' => $can($one['scope'] === '' ? 'automations:write' : $one['scope']) && (!($one['admin'] ?? false) || $admin), 'asks' => Actions::asks(['do' => $do, 'method' => 'POST']), 'fields' => array_map(static fn (array $field): array => ['key' => $field[0], 'label' => $field[1], 'type' => is_array($field[2]) ? 'choice' : $field[2], 'choices' => is_array($field[2]) ? $field[2] : null, 'need' => $field[3]], $one['fields'])], array_keys(Actions::KINDS), Actions::KINDS),
            'places' => array_map(static fn (array $one): array => ['id' => $one['id'], 'name' => $one['name'], 'kind' => $one['kind']], $this->facts->location()->places($userId)),
            'alerts' => array_map(static fn (array $one): array => ['id' => (int) $one['id'], 'name' => (string) $one['name']], $this->db->fetchAll('SELECT id, name FROM alert_rules WHERE user_id = ? ORDER BY lower(name)', [$userId])),
            'blocks' => array_map(static fn (array $one): array => ['id' => $one['id'], 'name' => $one['name'], 'about' => $one['about']], $this->blocks($userId)),
            'readings' => array_values(array_filter(
                array_merge($readings, $can('health:read') ? array_map(static fn (string $key, array $one): array => ['key' => 'health|' . $key . '|today', 'group' => 'Health', 'subject' => '', 'label' => $one[0], 'unit' => $one[1], 'choices' => []], array_keys(Facts::HEALTH), Facts::HEALTH) : []),
                static fn (array $one): bool => !str_starts_with($one['key'], 'ha|') && ($hub || !str_starts_with($one['key'], 'wake|')) && $match($one['subject'] . ' ' . $one['label'] . ' ' . $one['key'])
            )),
            'entities' => array_slice($entities, 0, $most),
            'entities_total' => count($entities),
            'services' => $states === null ? new \stdClass() : (object) $ask('Home Assistant', fn (): array => (new HomeAssistant($this->db, $this->facts->clock))->services([])['services']),
            'salvos' => $hub ? $ask('Wake Hub', static fn (): array => array_map(static fn (array $one): array => ['id' => (string) ($one['slug'] ?? ''), 'name' => (string) ($one['name'] ?? $one['slug'] ?? '')], $wake->salvos($userId)['salvos'])) : [],
            'targets' => $hub ? $ask('Wake Hub', static fn (): array => array_map(static fn (array $one): array => ['id' => (string) ($one['id'] ?? ''), 'name' => (string) ($one['name'] ?? $one['id'] ?? ''), 'type' => (string) ($one['type'] ?? '')], $wake->devices($userId)['devices'])) : [],
            'containers' => $unraid ? $ask('Unraid', fn (): array => $short(HomelabService::fromDatabase($this->db)->unraidDocker($userId)['containers'] ?? [])) : [],
            'vms' => $unraid ? $ask('Unraid', fn (): array => $short(HomelabService::fromDatabase($this->db)->unraidVms($userId)['vms'] ?? [])) : [],
            'problems' => array_values(array_unique($problems)),
        ];
    }

    /** @return array<string, mixed> */
    public static function decode(array $row): array
    {
        foreach (['triggers', 'only_if', 'steps'] as $key) {
            $row[$key] = $row[$key] === null ? null : json_decode((string) $row[$key], true);
        }
        foreach (['id', 'user_id', 'cooldown_minutes', 'ask_minutes'] as $key) {
            $row[$key] = (int) $row[$key];
        }
        $row['enabled'] = self::truthy($row['enabled']);
        $row['on_phone'] = self::truthy($row['on_phone']);

        return $row;
    }

    public static function truthy(mixed $value): bool
    {
        return in_array($value, [true, 1, '1', 't', 'true'], true);
    }

    public static function json(mixed $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    private static function confirmed(bool $confirm, string $what): void
    {
        if (!$confirm) {
            throw ValidationException::withFields(['confirm' => $what . ' needs confirm set to true.']);
        }
    }

    /** @return array<string, mixed> */
    private function row(int $userId, int $id): array
    {
        return $this->db->fetchOne('SELECT * FROM automations WHERE id = ? AND user_id = ? AND steps IS NOT NULL', [$id, $userId]) ?? throw new NotFoundException('That automation is not here.');
    }

    /** @return array<string, mixed> */
    private static function present(array $row, Known $known): array
    {
        $one = self::decode($row);

        return [
            'id' => $one['id'], 'name' => (string) $one['name'], 'enabled' => $one['enabled'], 'on_phone' => $one['on_phone'],
            'triggers' => $one['triggers'], 'only_if' => $one['only_if'], 'steps' => $one['steps'],
            'again' => (string) $one['again'], 'cooldown_minutes' => $one['cooldown_minutes'], 'ask_minutes' => $one['ask_minutes'],
            'when' => array_map(static fn (array $trigger): string => Triggers::say($trigger, $known), $one['triggers']),
            'only' => $one['only_if'] === null ? null : Conditions::say($one['only_if'], $known),
            'does' => Steps::say($one['steps'], $known),
        ];
    }

    /** @return array<string, mixed> */
    public static function run(array $row): array
    {
        return [
            'id' => (int) $row['id'], 'automation_id' => (int) $row['automation_id'], 'at' => self::stamp($row['at']), 'why' => (string) $row['why'], 'status' => (string) $row['status'],
            'ok' => self::truthy($row['ok']), 'until' => $row['status'] === 'waiting' || $row['status'] === 'asking' ? self::stamp($row['due_at']) : null, 'results' => json_decode((string) $row['results'], true) ?? [],
        ];
    }

    private static function stamp(mixed $at): ?string
    {
        return $at === null ? null : str_replace(' ', 'T', (string) $at) . 'Z';
    }
}
