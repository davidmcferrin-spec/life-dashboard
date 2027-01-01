<?php

declare(strict_types=1);

namespace Dashboard\Automation;

use Dashboard\Audit\AuditLog;
use Dashboard\Clock\TimerService;
use Dashboard\DB\Database;
use Dashboard\Home\HomeStates;
use Dashboard\Location\LocationService;
use Dashboard\Notification\NotificationService;
use Dashboard\Support\Clock;
use Dashboard\Support\ConflictException;
use Dashboard\Support\NotFoundException;
use Dashboard\Support\ValidationException;

/**
 * Watches the triggers and runs the steps. A trigger that happened starts a run, which keeps its own copy of
 * the steps and where it is in them. Whoever leases a due run goes on with it, so two checks at once do each
 * step once. A step is counted as done before it is tried: one that was cut off is never done twice.
 */
final class AutomationRunner
{
    /** A time still counts when the check is this late, and not after. */
    private const LATE = 600;

    private const UTC = 'Y-m-d H:i:s';

    private const KEEP_DAYS = 90;

    /** One that starts this often in 10 minutes is going in circles. */
    private const MOST_STARTS = 30;

    private const MOST_OPS = 2000;

    /** How often a wait until looks again. */
    private const LOOK = 10;

    private const LEASE = 600;

    /** @var \Closure(int, array<string, mixed>, string): mixed */
    private readonly \Closure $act;

    /** @param (callable(int, array<string, mixed>, string): mixed)|null $act does one action, or throws */
    public function __construct(private readonly Database $db, private readonly Facts $facts, ?callable $act = null)
    {
        $this->act = $act === null ? (new Actions($db, $facts->clock))->run(...) : $act(...);
    }

    public static function fromDatabase(Database $db, ?Clock $clock = null, ?HomeStates $home = null): self
    {
        return new self($db, Facts::fromDatabase($db, $clock ?? Clock::fromConfig(), $home));
    }

    /**
     * The regular check: read the person and the car, look at every trigger, and go on with what is due.
     *
     * @return array{people: int, started: int, ran: int, failed: int}
     */
    public function tick(): array
    {
        $this->facts->forget();
        $out = ['people' => 0, 'started' => 0, 'ran' => 0, 'failed' => 0];
        foreach ($this->db->fetchAll('SELECT id FROM users WHERE id IN (SELECT user_id FROM automations WHERE enabled UNION SELECT user_id FROM places UNION SELECT user_id FROM location_points) ORDER BY id') as $user) {
            $userId = (int) $user['id'];
            $out['people']++;
            if ($this->facts->admin($userId)) {
                $this->changed($userId, $this->facts->location()->poll($userId));
            }
            $out['started'] += $this->look($userId, true);
            $this->facts->location()->prune($userId);
        }
        foreach ($this->due() as $id) {
            $run = $this->advance($id);
            $out['ran'] += $run === null ? 0 : 1;
            $out['failed'] += ($run['status'] ?? '') === 'failed' ? 1 : 0;
        }
        $this->db->execute('DELETE FROM automation_runs WHERE at < ? AND program IS NULL', [$this->stamp($this->now() - self::KEEP_DAYS * 86400)]);

        $this->db->execute('DELETE FROM api_tokens WHERE name = ? AND expires_at < ?', [Actions::KEY_NAME, $this->stamp($this->now())]);

        return $out;
    }

    /**
     * The quick look the live connection makes every few seconds: what costs no request to another machine.
     * With an entity, only what watches that one.
     */
    public function glance(?string $entity = null): int
    {
        $this->facts->forget();
        $started = 0;
        foreach ($this->db->fetchAll('SELECT DISTINCT user_id FROM automations WHERE enabled AND steps IS NOT NULL') as $row) {
            $started += $this->look((int) $row['user_id'], false, $entity);
        }

        return $started;
    }

    /** Home Assistant says that a person or the car it follows moved. */
    public function followed(string $entity): void
    {
        foreach ($this->db->fetchAll("SELECT id FROM users WHERE is_admin = 1") as $row) {
            $settings = \Dashboard\Settings\ToolPrefs::read($this->db, (int) $row['id'], 'location');
            if (in_array($entity, [$settings['person_entity'] ?? '', $settings['car_entity'] ?? ''], true)) {
                $this->facts->forget();
                $this->changed((int) $row['id'], $this->facts->location()->poll((int) $row['id']));
                $this->look((int) $row['id'], false);
            }
        }
    }

    /**
     * Someone moved. Start what waits for it, and run it now.
     *
     * @param list<array{who: string, kind: string, place_id: int}> $events
     * @return array{ran: int, failed: int}
     */
    public function moved(int $userId, array $events): array
    {
        $out = ['ran' => 0, 'failed' => 0];
        if ($events === []) {
            return $out;
        }
        $this->facts->forget();
        $this->changed($userId, $events);
        $this->look($userId, false);
        foreach ($this->due($userId) as $id) {
            $run = $this->advance($id);
            $out['ran'] += $run === null ? 0 : 1;
            $out['failed'] += ($run['status'] ?? '') === 'failed' ? 1 : 0;
        }

        return $out;
    }

    /**
     * Its web address was called.
     *
     * @param array<string, mixed> $data
     */
    public function hook(string $token, array $data): bool
    {
        if (preg_match('/^[0-9a-f]{48}$/', $token) !== 1) {
            return false;
        }
        $row = $this->db->fetchOne('SELECT * FROM automations WHERE hook_hash = ? AND enabled AND steps IS NOT NULL', [hash('sha256', $token)]);
        if ($row === null) {
            return false;
        }
        $rule = AutomationRules::decode($row);
        foreach ($rule['triggers'] as $trigger) {
            if ($trigger['kind'] === 'webhook') {
                $this->start($rule, $trigger, ['data' => self::small($data)]);
            }
        }

        return true;
    }

    /**
     * An event Home Assistant sent.
     *
     * @param array<string, mixed> $data
     */
    public function event(string $type, array $data): int
    {
        $started = 0;
        foreach ($this->db->fetchAll("SELECT a.* FROM automations a JOIN users u ON u.id = a.user_id WHERE a.enabled AND u.is_admin = 1 AND a.triggers @> ?::jsonb", [AutomationRules::json([['kind' => 'event', 'type' => $type]])]) as $row) {
            $rule = AutomationRules::decode($row);
            foreach ($rule['triggers'] as $trigger) {
                if ($trigger['kind'] !== 'event' || $trigger['type'] !== $type) {
                    continue;
                }
                foreach ($trigger['data'] as $key => $want) {
                    $is = $data[$key] ?? null;
                    if (!is_scalar($is) || mb_strtolower(self::text($is)) !== mb_strtolower(self::text($want))) {
                        continue 2;
                    }
                }
                $started += $this->start($rule, $trigger, ['data' => self::small($data)]) ? 1 : 0;
            }
        }

        return $started;
    }

    /** @return list<string> the event types that something waits for */
    public function eventTypes(): array
    {
        return array_column($this->db->fetchAll("SELECT DISTINCT t->>'type' AS type FROM automations a, jsonb_array_elements(a.triggers) t WHERE a.enabled AND t->>'kind' = 'event'"), 'type');
    }

    /** @return list<string> the Home Assistant entities that a trigger or the location settings watch */
    public function entities(): array
    {
        $out = [];
        foreach ($this->db->fetchAll("SELECT DISTINCT t->>'key' AS key FROM automations a, jsonb_array_elements(a.triggers) t WHERE a.enabled AND t->>'kind' = 'reading' AND t->>'key' LIKE 'ha|%'") as $row) {
            $out[] = \Dashboard\Alerts\AlertReadings::parts((string) $row['key'])[1];
        }

        return array_values(array_unique($out));
    }

    /**
     * Do its steps now, whatever its triggers and Only if say.
     *
     * @param bool $allowed the person pressed it, so nothing is asked again
     * @return array<string, mixed>
     */
    public function runNow(int $userId, int $id, bool $allowed): array
    {
        $rule = (new AutomationRules($this->db, $this->facts))->find($userId, $id);
        $run = $this->open($rule, 'Run by hand', ['value' => '', 'name' => 'Run by hand'], $allowed);

        return $this->advance($run) ?? throw new \RuntimeException('It did not start.');
    }

    /**
     * A tap in the phone app or on its widget. Only one picked for the phone runs, so the phone's key reaches no other.
     * The phone sends the tap again until it is answered, so its client_id counts once.
     *
     * @param bool $sure the person was shown the steps and said yes. One that asks first does not run without it.
     * @return array{ok: true, again: bool, run: array<string, mixed>|null}
     */
    public function fromPhone(int $userId, int $id, string $uid, bool $sure): array
    {
        if (preg_match('/^[A-Za-z0-9-]{8,64}$/', $uid) !== 1) {
            throw ValidationException::withFields(['client_id' => 'client_id must be 8 to 64 letters, digits, or dashes.']);
        }
        $rule = (new AutomationRules($this->db, $this->facts))->find($userId, $id);
        if (!$rule['on_phone']) {
            throw new NotFoundException('That automation is not picked for the phone.');
        }
        if (!$sure && Steps::ask($rule['steps'], new Known($this->db, $userId))) {
            throw new ConflictException('It has steps that ask first. Run it again and say yes.', 'needs_yes');
        }
        $run = $this->db->transaction(function () use ($userId, $uid, $rule): ?int {
            if ($this->db->execute('INSERT INTO phone_taps (user_id, client_id) VALUES (?, ?) ON CONFLICT DO NOTHING', [$userId, $uid]) === 0) {
                return null;
            }

            return $this->open($rule, 'Run from the phone', ['value' => '', 'name' => 'Run from the phone'], true);
        });

        return ['ok' => true, 'again' => $run === null, 'run' => $run === null ? null : $this->advance($run)];
    }

    /**
     * Yes or no to what a run asks. The first answer counts.
     *
     * @return array<string, mixed>
     */
    public function answer(int $userId, int $askId, bool $yes): array
    {
        $ask = $this->db->fetchOne('SELECT * FROM automation_asks WHERE id = ? AND user_id = ?', [$askId, $userId]) ?? throw new NotFoundException('That question is not here.');
        $late = $this->now() >= (int) strtotime($ask['expires_at'] . ' UTC');
        if ($ask['answer'] !== null || $late || $this->db->execute('UPDATE automation_asks SET answer = ?, answered_at = ? WHERE id = ? AND answer IS NULL', [$yes ? 'yes' : 'no', $this->stamp($this->now()), $askId]) === 0) {
            return ['ok' => true, 'again' => true, 'answer' => (string) ($ask['answer'] ?? 'late')];
        }
        if ($ask['notification_id'] !== null) {
            (new NotificationService($this->db))->close($userId, (int) $ask['notification_id'], $yes ? 'You said yes.' : 'You said no.');
        }
        $runId = (int) $ask['run_id'];
        if (!$yes) {
            $run = $this->row($runId);
            $run['results'][] = ['does' => $ask['says'], 'ok' => true, 'error' => '', 'note' => 'You said no'];
            $this->end($run, 'stopped');

            return ['ok' => true, 'again' => false, 'answer' => 'no', 'run' => AutomationRules::run($this->raw($runId))];
        }
        $this->db->execute("UPDATE automation_runs SET status = 'ready', allowed_to = ?, due_at = ? WHERE id = ? AND status = 'asking'", [(int) $ask['up_to'], $this->stamp($this->now()), $runId]);

        return ['ok' => true, 'again' => false, 'answer' => 'yes', 'run' => $this->advance($runId)];
    }

    /** @return array<string, mixed> */
    public function stop(int $userId, int $runId): array
    {
        $row = $this->db->fetchOne('SELECT r.* FROM automation_runs r JOIN automations a ON a.id = r.automation_id WHERE r.id = ? AND a.user_id = ?', [$runId, $userId]) ?? throw new NotFoundException('That run is not here.');
        if ($row['program'] !== null) {
            $this->end($this->row($runId), 'stopped');
        }

        return ['run' => AutomationRules::run($this->raw($runId))];
    }

    /**
     * A dry run of a saved or unsaved automation. Fire runs the saved one only.
     *
     * @param array<string, mixed> $body
     * @param callable(string): bool $can
     * @return array<string, mixed>
     */
    public function test(int $userId, array $body, callable $can, bool $userRun): array
    {
        $rules = new AutomationRules($this->db, $this->facts);
        $id = filter_var($body['id'] ?? null, FILTER_VALIDATE_INT);
        $fire = ($body['fire'] ?? false) === true;
        if ($fire && ($body['confirm'] ?? false) !== true) {
            throw ValidationException::withFields(['confirm' => 'Firing the actions needs confirm set to true.']);
        }
        if ($fire && $id === false) {
            throw ValidationException::withFields(['id' => 'Firing needs a saved automation.']);
        }
        if ($fire) {
            foreach (['triggers', 'only_if', 'steps'] as $key) {
                if (array_key_exists($key, $body)) {
                    throw ValidationException::withFields([$key => 'Firing uses the saved automation. Leave that field out.']);
                }
            }
        }
        $old = $id === false ? null : $rules->find($userId, $id);
        $parts = $fire
            ? ['triggers' => $old['triggers'], 'only_if' => $old['only_if'], 'steps' => $old['steps']]
            : $rules->clean($userId, $body, $old, $can);
        $dry = $this->rehearse($userId, $parts);
        if (!$fire) {
            return $dry;
        }
        $rules->allowed($userId, $id, $can);
        if ($dry['would_run'] !== true) {
            $dry['fired'] = false;

            return $dry;
        }
        $dry['fired'] = true;
        $dry['run'] = $this->runNow($userId, $id, $userRun);

        return $dry;
    }

    /**
     * What the steps would do now. Nothing is done, no time is waited, and each test is really looked at.
     *
     * @param array{triggers: list<array<string, mixed>>, only_if: array<string, mixed>|null, steps: list<array<string, mixed>>} $parts
     * @return array<string, mixed>
     */
    public function rehearse(int $userId, array $parts): array
    {
        $this->facts->forget();
        $known = new Known($this->db, $userId);
        $value = fn (string $name): mixed => $this->value($userId, ['trigger' => []], $name);
        $test = fn (array $when): array => ['is' => Conditions::holds($when, $this->facts, $userId, $value), 'says' => Conditions::say($when, $known)];
        $program = Steps::program($parts['steps'], $known);
        $path = [];
        $loops = [];
        $pc = 0;
        for ($n = 0; $n < 300 && isset($program[$pc]); $n++) {
            $op = $program[$pc];
            $next = $pc + 1;
            switch ($op['op']) {
                case 'act':
                    $path[] = ['kind' => 'act', 'says' => $this->fill($userId, ['trigger' => []], Actions::say($op['step']), true), 'asks' => Actions::asks($op['step'])];
                    break;
                case 'test':
                    $is = $test($op['when']);
                    $path[] = ['kind' => 'if'] + $is;
                    if ($is['is'] === null) {
                        $path[] = ['kind' => 'end', 'says' => 'That is not known now, so a real run would stop here.'];
                        break 2;
                    }
                    $next = $is['is'] ? $next : $op['to'];
                    break;
                case 'loop':
                    // Once through is enough to see what it does.
                    $enter = !isset($loops[$pc]) && (!isset($op['when']) || $test($op['when'])['is'] === true);
                    $loops[$pc] = true;
                    if ($enter) {
                        $path[] = ['kind' => 'note', 'says' => 'repeat up to ' . $op['times'] . ' times:'];
                    }
                    $next = $enter ? $next : $op['to'];
                    break;
                case 'jump':
                    $next = $op['to'];
                    break;
                case 'wait':
                    $path[] = ['kind' => 'note', 'says' => 'wait ' . Known::span($op['seconds'])];
                    break;
                case 'until':
                    $path[] = ['kind' => 'until'] + $test($op['when']);
                    break;
                case 'stop':
                    $path[] = ['kind' => 'end', 'says' => 'stop'];
                    break 2;
            }
            $pc = $next;
        }

        $triggers = [];
        $any = false;
        $unknown = false;
        foreach ($parts['triggers'] as $trigger) {
            $now = $this->triggerNow($userId, $trigger);
            $triggers[] = ['says' => Triggers::say($trigger, $known), 'is' => $now];
            $any = $any || $now === true;
            $unknown = $unknown || $now === null;
        }
        $only = $parts['only_if'] === null ? null : $test($parts['only_if']);
        $would = ($parts['triggers'] === [] || $any) && ($only === null || $only['is'] === true);

        return [
            'triggers' => $triggers,
            'only_if' => $only,
            'path' => $path,
            'would_run' => $would,
            'unknown' => $unknown || ($only !== null && $only['is'] === null),
        ];
    }

    /**
     * Whether a trigger is so now. Event triggers that are not a current state answer null.
     *
     * @param array<string, mixed> $trigger
     */
    public function triggerNow(int $userId, array $trigger): ?bool
    {
        $kind = $trigger['kind'] ?? '';
        if (in_array($kind, ['arrive', 'leave', 'both_home', 'both_away'], true)) {
            $is = $this->placeNow($userId, $trigger);
            if ($is === null) {
                return null;
            }
            $want = in_array($kind, ['arrive', 'both_home'], true);
            if ($is !== $want) {
                return false;
            }
            $need = (int) ($trigger['for_minutes'] ?? 0);
            if ($need < 1) {
                return true;
            }
            $held = $kind === 'both_home' || $kind === 'both_away'
                ? $this->facts->bothHeldFor($userId, $kind === 'both_home')
                : $this->facts->heldFor($userId, $trigger['who'], $trigger['place_id'], $kind === 'arrive');

            return $held === null ? null : $held >= $need * 60;
        }
        if ($kind === 'reading') {
            $reading = $this->facts->reading($userId, $trigger['key']);
            if ($reading === null || ($trigger['op'] ?? '') === 'changes') {
                return $reading === null ? null : false;
            }

            return Conditions::test($reading, $trigger['op'], (string) $trigger['value']);
        }
        if ($kind === 'alert') {
            $is = $this->facts->alert($userId, $trigger['alert_id']);

            return $is === null ? null : $is === $trigger['on'];
        }

        return false;
    }

    /** @param array<string, mixed> $trigger */
    private function placeNow(int $userId, array $trigger): ?bool
    {
        if (($trigger['kind'] ?? '') === 'both_home' || ($trigger['kind'] ?? '') === 'both_away') {
            return $this->facts->bothAtHome($userId, $trigger['kind'] === 'both_home');
        }

        return $this->facts->isAt($userId, $trigger['who'], $trigger['place_id']);
    }

    /** @return list<int> the runs to go on with. One whose question was not answered in time, or that was cut off, ends here. */
    public function due(?int $userId = null): array
    {
        $now = $this->stamp($this->now());
        foreach ($this->db->fetchAll("SELECT id FROM automation_runs WHERE status = 'asking' AND due_at <= ?", [$now]) as $row) {
            $this->late((int) $row['id']);
        }
        foreach ($this->db->fetchAll('SELECT id FROM automation_runs WHERE program IS NOT NULL AND leased_at < ?', [$this->stamp($this->now() - self::LEASE)]) as $row) {
            $run = $this->row((int) $row['id']);
            $run['results'][] = ['does' => 'go on', 'ok' => false, 'error' => 'It was cut off in the middle of a step.'];
            $this->end($run, 'failed');
        }

        return array_map('intval', array_column($this->db->fetchAll(
            "SELECT r.id FROM automation_runs r JOIN automations a ON a.id = r.automation_id WHERE r.status IN ('ready', 'waiting') AND r.leased_at IS NULL AND r.due_at <= ? AND (?::bigint IS NULL OR a.user_id = ?) ORDER BY r.due_at, r.id LIMIT 50",
            [$now, $userId, $userId]
        ), 'id'));
    }

    /**
     * Go on with a run until it ends, waits, or asks.
     *
     * @return array<string, mixed>|null null when someone else has it
     */
    public function advance(int $id): ?array
    {
        $now = $this->stamp($this->now());
        if ($this->db->execute("UPDATE automation_runs SET leased_at = ? WHERE id = ? AND leased_at IS NULL AND status IN ('ready', 'waiting') AND due_at <= ?", [$now, $id, $now]) === 0) {
            return null;
        }
        $run = $this->row($id);
        $rule = AutomationRules::decode($this->db->fetchOne('SELECT * FROM automations WHERE id = ?', [$run['automation_id']]));
        $userId = $rule['user_id'];
        $known = new Known($this->db, $userId);
        $value = fn (string $name): mixed => $this->value($userId, $run['vars'], $name);
        $program = $run['program'];
        while (isset($program[$run['pc']])) {
            $pc = $run['pc'];
            $op = $program[$pc];
            if (($run['vars']['_ops'] = ($run['vars']['_ops'] ?? 0) + 1) > self::MOST_OPS) {
                $run['results'][] = ['does' => 'go on', 'ok' => false, 'error' => 'It took more than ' . self::MOST_OPS . ' steps.'];

                return $this->end($run, 'failed', $rule);
            }
            $run['pc'] = $pc + 1;
            switch ($op['op']) {
                case 'act':
                    if (Actions::asks($op['step']) && $pc >= $run['allowed_to'] && ($run['vars']['_free'] ?? false) !== true) {
                        $run['pc'] = $pc;

                        return $this->ask($run, $rule);
                    }
                    // Counted before it is tried.
                    if (!$this->keep($run)) {
                        return AutomationRules::run($this->raw($id));
                    }
                    $step = $op['step'];
                    $error = '';
                    try {
                        $step = $this->fill($userId, $run['vars'], $step);
                        $got = ($this->act)($userId, $step, (string) $run['why']);
                        if (isset($step['save_as']) && $got !== null) {
                            $run['vars'][$step['save_as']] = $got;
                        }
                    } catch (\Throwable $e) {
                        $error = $e instanceof \PDOException || $e instanceof \TypeError || trim($e->getMessage()) === '' ? 'It could not be done.' : mb_substr($e->getMessage(), 0, 200);
                    }
                    $run['results'][] = ['does' => mb_strimwidth(Actions::say($step), 0, 300, '…'), 'ok' => $error === '', 'error' => $error];
                    // What it did may have changed what is read next.
                    $this->facts->forget();
                    break;
                case 'test':
                    $is = Conditions::holds($op['when'], $this->facts, $userId, $value);
                    $run['results'][] = ['does' => 'if ' . Conditions::say($op['when'], $known), 'ok' => $is !== null, 'error' => $is === null ? 'That was not known, so it stopped.' : '', 'note' => $is === null ? '' : ($is ? 'yes' : 'no')];
                    if ($is === null) {
                        return $this->end($run, 'failed', $rule);
                    }
                    $run['pc'] = $is ? $pc + 1 : $op['to'];
                    break;
                case 'jump':
                    $run['pc'] = $op['to'];
                    // The next time around is a new thing to ask.
                    $run['allowed_to'] = $op['to'] < $pc ? 0 : $run['allowed_to'];
                    break;
                case 'loop':
                    $count = $run['vars']['_loops'][$pc] ?? 0;
                    $is = !isset($op['when']) || $count >= $op['times'] ? true : Conditions::holds($op['when'], $this->facts, $userId, $value);
                    if ($count < $op['times'] && $is === true) {
                        $run['vars']['_loops'][$pc] = $count + 1;
                    } else {
                        unset($run['vars']['_loops'][$pc]);
                        $run['pc'] = $op['to'];
                    }
                    break;
                case 'with':
                    $run['vars']['_outer'][] = $run['vars']['with'] ?? [];
                    $run['vars']['with'] = $this->fill($userId, $run['vars'], $op['set']);
                    break;
                case 'endwith':
                    $run['vars']['with'] = array_pop($run['vars']['_outer']);
                    break;
                case 'wait':
                    $run['results'][] = ['does' => 'wait ' . Known::span($op['seconds']), 'ok' => true, 'error' => ''];

                    return $this->pause($run, $op['seconds']);
                case 'until':
                    $end = $run['vars']['_until'] ?? $this->now() + $op['seconds'];
                    $is = Conditions::holds($op['when'], $this->facts, $userId, $value);
                    if ($is !== true && $this->now() < $end) {
                        $run['pc'] = $pc;
                        $run['vars']['_until'] = $end;

                        return $this->pause($run, min(self::LOOK, $end - $this->now()));
                    }
                    unset($run['vars']['_until']);
                    $run['results'][] = ['does' => 'wait until ' . Conditions::say($op['when'], $known), 'ok' => true, 'error' => '', 'note' => $is === true ? 'yes' : 'the time was up'];
                    if ($is !== true && $op['then'] === 'stop') {
                        return $this->end($run, 'done', $rule);
                    }
                    break;
                case 'stop':
                    return $this->end($run, 'done', $rule);
            }
        }

        return $this->end($run, 'done', $rule);
    }

    /** @param list<array{who: string, kind: string, place_id: int}> $events */
    private function changed(int $userId, array $events): void
    {
        foreach ($events as $event) {
            foreach ($this->rules($userId) as $rule) {
                foreach ($rule['triggers'] as $idx => $trigger) {
                    $placeHit = in_array($trigger['kind'], ['arrive', 'leave'], true) && $trigger['kind'] === $event['kind'] && ($trigger['who'] ?? '') === $event['who'] && ($trigger['place_id'] ?? 0) === $event['place_id'];
                    $bothHit = in_array($trigger['kind'], ['both_home', 'both_away'], true) && in_array($event['who'], ['me', 'them'], true);
                    if ($placeHit || $bothHit) {
                        $this->db->execute(
                            'INSERT INTO automation_seen (automation_id, idx, pending_at) VALUES (?, ?, ?) ON CONFLICT (automation_id, idx) DO UPDATE SET pending_at = COALESCE(automation_seen.pending_at, excluded.pending_at)',
                            [$rule['id'], $idx, $this->stamp($this->now())]
                        );
                    }
                }
            }
        }
    }

    /** @return list<array<string, mixed>> */
    private function rules(int $userId): array
    {
        return array_map(AutomationRules::decode(...), $this->db->fetchAll('SELECT * FROM automations WHERE user_id = ? AND enabled AND steps IS NOT NULL ORDER BY id', [$userId]));
    }

    private function look(int $userId, bool $all, ?string $entity = null): int
    {
        $started = 0;
        $rules = $this->rules($userId);
        $seen = [];
        foreach ($this->db->fetchAll('SELECT s.* FROM automation_seen s JOIN automations a ON a.id = s.automation_id WHERE a.user_id = ?', [$userId]) as $row) {
            $seen[(int) $row['automation_id']][(int) $row['idx']] = $row;
        }
        $timers = false;
        foreach ($rules as $rule) {
            foreach ($rule['triggers'] as $idx => $trigger) {
                $key = $trigger['key'] ?? '';
                if (($entity !== null && !str_starts_with($key, 'ha|' . $entity . '|')) || (!$all && $key !== '' && !str_starts_with($key, 'ha|'))) {
                    continue;
                }
                if ($trigger['kind'] === 'timer' && !$timers) {
                    // Reading the timers is what settles one that is over.
                    $timers = true;
                    (new TimerService($this->db, $this->facts->clock))->list($userId);
                }
                foreach ($this->happened($rule, $idx, $trigger, $seen[$rule['id']][$idx] ?? null) as $data) {
                    $started += $this->start($rule, $trigger, $data) ? 1 : 0;
                }
            }
        }

        return $started;
    }

    /**
     * What a trigger says now, against what it said last. The first look only learns, so a new automation does
     * not act on what was already so.
     *
     * @param array<string, mixed> $rule
     * @param array<string, mixed> $trigger
     * @param array<string, mixed>|null $was
     * @return list<array<string, mixed>> one for each time it happened, with what is known of it
     */
    private function happened(array $rule, int $idx, array $trigger, ?array $was): array
    {
        $now = $this->now();
        $seen = $was['seen'] ?? null;
        $pending = ($was['pending_at'] ?? null) === null ? null : (int) strtotime($was['pending_at'] . ' UTC');
        $userId = $rule['user_id'];
        $data = [];
        switch ($trigger['kind']) {
            case 'arrive':
            case 'leave':
            case 'both_home':
            case 'both_away':
                if ($pending === null) {
                    return [];
                }
                $is = $this->placeNow($userId, $trigger);
                $want = in_array($trigger['kind'], ['arrive', 'both_home'], true);
                if ($is === null || ($is === $want && $now - $pending < $trigger['for_minutes'] * 60)) {
                    return [];
                }

                return $this->mark($rule['id'], $idx, $was, null, null) && $is === $want ? [[]] : [];
            case 'reading':
                $reading = $this->facts->reading($userId, $trigger['key']);
                // One that does not answer has not changed.
                if ($reading === null) {
                    return [];
                }
                $data = ['value' => $reading['value'] ?? $reading['text'], 'was' => $trigger['op'] === 'changes' ? $seen : null, 'name' => $trigger['name'], 'unit' => $trigger['unit']];
                if ($trigger['op'] === 'changes') {
                    $raw = mb_substr($reading['raw'], 0, 200);

                    return $seen !== $raw && $this->mark($rule['id'], $idx, $was, $raw, null) && $seen !== null ? [$data] : [];
                }
                $is = Conditions::test($reading, $trigger['op'], (string) $trigger['value']);
                break;
            case 'alert':
                $is = $this->facts->alert($userId, $trigger['alert_id']);
                $is = $is === null ? null : $is === $trigger['on'];
                break;
            case 'time':
            case 'sun':
                $local = $this->facts->local();
                $today = $local->format('Y-m-d');
                if ($trigger['kind'] === 'time') {
                    $due = (new \DateTimeImmutable($today . ' ' . $trigger['at'], $this->facts->clock->timezone()))->getTimestamp();
                } else {
                    $sun = $this->facts->sun($userId, $today);
                    if ($sun === null) {
                        return [];
                    }
                    $due = $sun[$trigger['is'] === 'rise' ? 0 : 1] + $trigger['offset_minutes'] * 60;
                }
                // One saved at 5:05 for 5:00 starts tomorrow.
                if ($seen === $today || $due < (int) strtotime($rule['saved_at'] . ' UTC') || $now < $due || $now - $due > self::LATE || ($trigger['days'] !== [] && !in_array((int) $local->format('N'), $trigger['days'], true))) {
                    return [];
                }

                return $this->mark($rule['id'], $idx, $was, $today, null) ? [[]] : [];
            case 'every':
                $slot = (string) intdiv($now + $this->facts->local()->getOffset(), $trigger['minutes'] * 60);

                return $seen !== $slot && $this->mark($rule['id'], $idx, $was, $slot, null) && $seen !== null ? [[]] : [];
            case 'calendar':
            case 'timer':
                if (!$this->mark($rule['id'], $idx, $was, (string) $now, null) || $seen === null) {
                    return [];
                }

                return $this->since($userId, $trigger, max((int) $seen, $now - self::LATE), $now);
            default:
                return [];
        }
        if ($is === null) {
            return [];
        }
        $word = $is ? 'yes' : 'no';
        $begins = $is && $seen === 'no';
        $from = $begins ? $now : ($is ? $pending : null);
        $ripe = $from !== null && $now - $from >= $trigger['for_minutes'] * 60;
        if ($word === $seen && ($ripe ? null : $from) === $pending) {
            return [];
        }

        return $this->mark($rule['id'], $idx, $was, $word, $ripe ? null : $from) && $ripe ? [$data] : [];
    }

    /**
     * @param array<string, mixed> $trigger
     * @return list<array<string, mixed>>
     */
    private function since(int $userId, array $trigger, int $from, int $to): array
    {
        $like = '%' . addcslashes($trigger['match'], '\\%_') . '%';
        if ($trigger['kind'] === 'timer') {
            return array_map(static fn (array $row): array => ['value' => (string) $row['name'], 'name' => (string) $row['name']], $this->db->fetchAll(
                "SELECT name FROM timers WHERE user_id = ? AND state = 'done' AND finished_ms > ? AND finished_ms <= ? AND name ILIKE ? ORDER BY finished_ms",
                [$userId, $from * 1000, $to * 1000, $like]
            ));
        }
        $before = $trigger['before_minutes'] * 60;
        $zone = $this->facts->clock->timezone();

        return array_map(static fn (array $row): array => [
            'value' => (string) $row['title'], 'name' => (string) $row['title'], 'location' => (string) $row['location'],
            'time' => (new \DateTimeImmutable($row['starts_at'] . ' UTC'))->setTimezone($zone)->format('g:i A'),
        ], $this->db->fetchAll(
            'SELECT DISTINCT e.title, e.location, e.starts_at FROM calendar_events e JOIN calendar_sources s ON s.id = e.source_id WHERE s.user_id = ? AND s.enabled AND NOT e.all_day AND e.starts_at > ? AND e.starts_at <= ? AND e.title ILIKE ? ORDER BY e.starts_at',
            [$userId, $this->stamp($from + $before), $this->stamp($to + $before), $like]
        ));
    }

    /**
     * Write what was seen, unless another check was first.
     *
     * @param array<string, mixed>|null $was
     */
    private function mark(int $id, int $idx, ?array $was, ?string $seen, ?int $pending): bool
    {
        $at = $pending === null ? null : $this->stamp($pending);
        if ($was === null) {
            return $this->db->execute('INSERT INTO automation_seen (automation_id, idx, seen, pending_at) VALUES (?, ?, ?, ?) ON CONFLICT DO NOTHING', [$id, $idx, $seen, $at]) === 1;
        }

        return $this->db->execute(
            'UPDATE automation_seen SET seen = ?, pending_at = ? WHERE automation_id = ? AND idx = ? AND seen IS NOT DISTINCT FROM ? AND pending_at IS NOT DISTINCT FROM ?',
            [$seen, $at, $id, $idx, $was['seen'], $was['pending_at']]
        ) === 1;
    }

    /**
     * It happened. Whether that starts a run depends on Only if, the rest after the last one, and one still going.
     *
     * @param array<string, mixed> $rule
     * @param array<string, mixed> $trigger
     * @param array<string, mixed> $data
     */
    private function start(array $rule, array $trigger, array $data): bool
    {
        $known = new Known($this->db, $rule['user_id']);
        $why = ucfirst(Triggers::say($trigger, $known));
        $data += ['value' => '', 'name' => $why];
        $value = fn (string $name): mixed => $this->value($rule['user_id'], ['trigger' => $data], $name);
        // Not knowing is no reason to act.
        if ($rule['only_if'] !== null && Conditions::holds($rule['only_if'], $this->facts, $rule['user_id'], $value) !== true) {
            return false;
        }

        return $this->db->transaction(function () use ($rule, $why, $data): bool {
            $row = $this->db->fetchOne('SELECT last_run_at FROM automations WHERE id = ? AND enabled FOR UPDATE', [$rule['id']]);
            $now = $this->now();
            if ($row === null || ($row['last_run_at'] !== null && $now - (int) strtotime($row['last_run_at'] . ' UTC') < $rule['cooldown_minutes'] * 60)) {
                return false;
            }
            $going = $this->db->fetchAll('SELECT id FROM automation_runs WHERE automation_id = ? AND program IS NOT NULL', [$rule['id']]);
            if ($going !== [] && $rule['again'] === 'skip') {
                return false;
            }
            foreach ($going as $one) {
                $run = $this->row((int) $one['id']);
                $run['results'][] = ['does' => 'start again', 'ok' => true, 'error' => '', 'note' => 'It was set off again'];
                $this->end($run, 'stopped');
            }
            if ((int) $this->db->fetchScalar('SELECT COUNT(*) FROM automation_runs WHERE automation_id = ? AND at > ?', [$rule['id'], $this->stamp($now - 600)]) >= self::MOST_STARTS) {
                $this->db->execute('UPDATE automations SET enabled = false WHERE id = ?', [$rule['id']]);
                (new NotificationService($this->db))->create($rule['user_id'], mb_substr('"' . $rule['name'] . '" was turned off', 0, 160), 'It ran ' . self::MOST_STARTS . ' times in 10 minutes. It may be setting itself off.', '/automations', 'alert');

                return false;
            }
            $this->db->execute('UPDATE automations SET last_run_at = ? WHERE id = ?', [$this->stamp($now), $rule['id']]);
            $this->open($rule, $why, $data, false);

            return true;
        });
    }

    /**
     * @param array<string, mixed> $rule
     * @param array<string, mixed> $data
     */
    private function open(array $rule, string $why, array $data, bool $free): int
    {
        try {
            $program = Steps::program($rule['steps'], new Known($this->db, $rule['user_id']));
        } catch (ValidationException) {
            // A block it uses is gone. One failed step says so in the history.
            $program = [];
        }
        $now = $this->stamp($this->now());

        return (int) $this->db->fetchScalar(
            "INSERT INTO automation_runs (automation_id, at, why, ok, status, program, vars, due_at) VALUES (?, ?, ?, true, 'ready', ?::jsonb, ?::jsonb, ?) RETURNING id",
            [$rule['id'], $now, mb_substr($why, 0, 200), AutomationRules::json($program), AutomationRules::json(['trigger' => $data] + ($free ? ['_free' => true] : [])), $now]
        );
    }

    /**
     * Ask about this step and the ones right after it that would ask as well, in one question.
     *
     * @param array<string, mixed> $run
     * @param array<string, mixed> $rule
     * @return array<string, mixed>
     */
    private function ask(array $run, array $rule): array
    {
        $says = [];
        $to = $run['pc'];
        while (($run['program'][$to]['op'] ?? '') === 'act' && Actions::asks($run['program'][$to]['step'])) {
            $says[] = $this->fill($rule['user_id'], $run['vars'], Actions::say($run['program'][$to]['step']), true);
            $to++;
        }
        $text = mb_strimwidth(implode(', then ', $says), 0, 1000, '…');
        $ends = $this->now() + $rule['ask_minutes'] * 60;
        $until = (new \DateTimeImmutable('@' . $ends))->setTimezone($this->facts->clock->timezone())->format('g:i A');
        $this->db->transaction(function () use ($run, $rule, $text, $to, $ends, $until): void {
            if (!$this->keep($run, 'asking', $ends)) {
                return;
            }
            $ask = (int) $this->db->fetchScalar('INSERT INTO automation_asks (run_id, user_id, says, up_to, asked_at, expires_at) VALUES (?, ?, ?, ?, ?, ?) RETURNING id', [$run['id'], $rule['user_id'], $text, $to, $this->stamp($this->now()), $this->stamp($ends)]);
            $note = (new NotificationService($this->db))->create($rule['user_id'], mb_strimwidth('OK to ' . $text . '?', 0, 160, '…'), mb_substr('"' . $rule['name'] . '" asks. ' . $run['why'] . '. No answer by ' . $until . ' means no.' . (mb_strlen($text) > 150 ? ' It would ' . $text . '.' : ''), 0, 2000), '/automations', 'alert', true);
            $this->db->execute('UPDATE notifications SET ask_id = ? WHERE id = ?', [$ask, (int) $note['id']]);
            $this->db->execute('UPDATE automation_asks SET notification_id = ? WHERE id = ?', [(int) $note['id'], $ask]);
        });

        return AutomationRules::run($this->raw($run['id']));
    }

    private function late(int $runId): void
    {
        $ask = $this->db->fetchOne('SELECT * FROM automation_asks WHERE run_id = ? AND answer IS NULL', [$runId]);
        if ($ask !== null && $this->db->execute("UPDATE automation_asks SET answer = 'late', answered_at = ? WHERE id = ? AND answer IS NULL", [$this->stamp($this->now()), (int) $ask['id']]) === 0) {
            return;
        }
        $run = $this->row($runId);
        $run['results'][] = ['does' => $ask['says'] ?? 'ask', 'ok' => true, 'error' => '', 'note' => 'Nobody answered in time'];
        if (($ask['notification_id'] ?? null) !== null) {
            $user = (int) $ask['user_id'];
            (new NotificationService($this->db))->close($user, (int) $ask['notification_id'], 'Nobody answered in time.');
        }
        $this->end($run, 'stopped');
    }

    /**
     * @param array<string, mixed> $run
     * @return array<string, mixed>
     */
    private function pause(array $run, int $seconds): array
    {
        $this->keep($run, 'waiting', $this->now() + $seconds);

        return AutomationRules::run($this->raw($run['id']));
    }

    /**
     * Save where it is. False when it was stopped meanwhile.
     *
     * @param array<string, mixed> $run
     */
    private function keep(array $run, string $status = 'ready', ?int $due = null): bool
    {
        return $this->db->execute(
            'UPDATE automation_runs SET pc = ?, vars = ?::jsonb, results = ?::jsonb, allowed_to = ?, status = ?, due_at = COALESCE(?::timestamp, due_at), leased_at = ? WHERE id = ? AND program IS NOT NULL',
            [$run['pc'], AutomationRules::json($run['vars']), AutomationRules::json(array_slice($run['results'], -200)), $run['allowed_to'], $status, $due === null ? null : $this->stamp($due), $status === 'ready' ? $this->stamp($this->now()) : null, $run['id']]
        ) === 1;
    }

    /**
     * @param array<string, mixed> $run
     * @param array<string, mixed>|null $rule
     * @return array<string, mixed>
     */
    private function end(array $run, string $status, ?array $rule = null): array
    {
        if ($run['program'] === [] && $status === 'done') {
            $run['results'][] = ['does' => 'start', 'ok' => false, 'error' => 'It uses a block that was deleted.'];
        }
        $rule ??= AutomationRules::decode($this->db->fetchOne('SELECT * FROM automations WHERE id = ?', [$run['automation_id']]));
        $failed = array_values(array_filter($run['results'], static fn (array $one): bool => !$one['ok']));
        $status = $status === 'done' && $failed !== [] ? 'failed' : $status;
        // What it held goes, since an answer or a web call can be private.
        $done = $this->db->execute(
            'UPDATE automation_runs SET status = ?, ok = ?::int::boolean, results = ?::jsonb, program = NULL, vars = NULL, leased_at = NULL, ended_at = ? WHERE id = ? AND program IS NOT NULL',
            [$status, (int) ($status !== 'failed'), AutomationRules::json(array_slice($run['results'], -200)), $this->stamp($this->now()), $run['id']]
        );
        if ($done === 1) {
            foreach ($this->db->fetchAll("UPDATE automation_asks SET answer = 'late', answered_at = ? WHERE run_id = ? AND answer IS NULL RETURNING notification_id", [$this->stamp($this->now()), $run['id']]) as $ask) {
                if ($ask['notification_id'] !== null) {
                    (new NotificationService($this->db))->close($rule['user_id'], (int) $ask['notification_id'], 'It was stopped.');
                }
            }
            (new AuditLog($this->db))->record($rule['user_id'], 'system', null, 'run', 'automation/' . $rule['id'], ['entity' => 'automation', 'name' => (string) $rule['name'], 'why' => $run['why'], 'ok' => $status !== 'failed', 'status' => $status]);
            if ($status === 'failed') {
                $text = implode(' ', array_map(static fn (array $one): string => ucfirst($one['does']) . ': ' . rtrim($one['error'], '.') . '.', $failed));
                (new NotificationService($this->db))->create($rule['user_id'], mb_substr('"' . $rule['name'] . '" did not finish', 0, 160), mb_substr($text, 0, 1000), '/automations', 'alert');
            }
        }

        return AutomationRules::run($this->raw($run['id']));
    }

    /** @return array<string, mixed> */
    private function raw(int $id): array
    {
        return $this->db->fetchOne('SELECT * FROM automation_runs WHERE id = ?', [$id]) ?? throw new NotFoundException('That run is not here.');
    }

    /** @return array<string, mixed> */
    private function row(int $id): array
    {
        $row = $this->raw($id);

        return [
            'id' => $id, 'automation_id' => (int) $row['automation_id'], 'why' => (string) $row['why'], 'pc' => (int) $row['pc'], 'allowed_to' => (int) $row['allowed_to'],
            'program' => json_decode((string) $row['program'], true) ?? [], 'vars' => json_decode((string) $row['vars'], true) ?? [], 'results' => json_decode((string) $row['results'], true) ?? [],
        ];
    }

    /**
     * Put values into {trigger.value}, {ai.text}, {with.room}, {now.time}, and {a reading's key}. Other braces stay.
     *
     * @param array<string, mixed> $vars
     */
    private function fill(int $userId, array $vars, mixed $in, bool $rehearsal = false): mixed
    {
        if (is_array($in)) {
            return array_map(fn (mixed $one): mixed => $this->fill($userId, $vars, $one, $rehearsal), $in);
        }
        if (!is_string($in) || !str_contains($in, '{')) {
            return $in;
        }

        return preg_replace_callback('/\{([a-z][^{}\n]{0,300})\}/', function (array $m) use ($userId, $vars, $rehearsal): string {
            $name = $m[1];
            $root = explode('.', $name, 2)[0];
            if (!str_contains($name, '|') && $root !== 'now' && !array_key_exists($root, $vars)) {
                return $m[0];
            }
            $value = $this->value($userId, $vars, $name);

            return is_scalar($value) && $value !== '' ? self::text($value) : ($rehearsal ? $m[0] : 'unknown');
        }, $in);
    }

    /** @param array<string, mixed> $vars */
    private function value(int $userId, array $vars, string $name): mixed
    {
        if (str_contains($name, '|')) {
            $now = $this->facts->reading($userId, $name);

            return $now === null ? null : Facts::say($now);
        }
        $local = $this->facts->local();
        $at = ['now' => ['time' => $local->format('g:i A'), 'date' => $local->format('F j'), 'day' => $local->format('l')]] + $vars;
        foreach (explode('.', $name) as $part) {
            if (!is_array($at) || !array_key_exists($part, $at) || str_starts_with($part, '_')) {
                return null;
            }
            $at = $at[$part];
        }

        return $at;
    }

    /**
     * What came from outside is kept while the run lasts, so it is cut to a size.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private static function small(array $data): array
    {
        return strlen((string) json_encode($data, JSON_INVALID_UTF8_SUBSTITUTE)) <= 20_000 ? $data : [];
    }

    private static function text(mixed $value): string
    {
        return is_bool($value) ? ($value ? 'true' : 'false') : (is_float($value) ? Facts::plain($value) : (string) $value);
    }

    private function now(): int
    {
        return $this->facts->clock->now()->getTimestamp();
    }

    private function stamp(int $at): string
    {
        return gmdate(self::UTC, $at);
    }
}
