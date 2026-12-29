<?php

declare(strict_types=1);

namespace Dashboard\Automation;

use Dashboard\Audit\AuditLog;
use Dashboard\DB\Database;
use Dashboard\Home\HomeSettings;
use Dashboard\Home\HomeStates;
use Dashboard\Location\LocationService;
use Dashboard\Notification\NotificationService;
use Dashboard\Support\Clock;
use Dashboard\Support\HttpClient;
use Dashboard\Todo\TodoService;
use Dashboard\WakeHub\WakeHubService;

/**
 * Runs the rules. A trigger marks its rules as pending, and settle() runs the ones whose wait is over and
 * whose conditions hold. Each run is claimed first, so two checks at once run a rule once.
 */
final class AutomationRunner
{
    /** A time rule still runs when the check is this late, and not after. */
    private const LATE_MINUTES = 10;

    private const UTC = 'Y-m-d H:i:s';

    private const KEEP_DAYS = 90;

    /** @var list<array<string, mixed>>|null what Home Assistant answered in this check */
    private ?array $states = null;

    private bool $asked = false;

    /** @var \Closure(int, array<string, mixed>): void */
    private readonly \Closure $act;

    /** @param (callable(int, array<string, mixed>): void)|null $act does one salvo or Home Assistant action, or throws */
    public function __construct(
        private readonly Database $db,
        private readonly Clock $clock,
        private readonly LocationService $location,
        ?callable $act = null,
        private readonly ?HomeStates $home = null,
    ) {
        $this->act = $act === null ? $this->control(...) : $act(...);
    }

    public static function fromDatabase(Database $db, ?Clock $clock = null): self
    {
        $clock ??= Clock::fromConfig();

        $home = new HomeStates($db);

        return new self($db, $clock, new LocationService($db, $clock, $home), null, $home);
    }

    /**
     * The regular check: read the person and the car, look at times and alerts, and run what is due.
     *
     * @return array{people: int, ran: int, failed: int}
     */
    public function tick(): array
    {
        $this->asked = false;
        $out = ['people' => 0, 'ran' => 0, 'failed' => 0];
        $users = $this->db->fetchAll(
            "SELECT id, is_admin FROM users WHERE id IN (SELECT user_id FROM automations WHERE enabled UNION SELECT user_id FROM places UNION SELECT user_id FROM location_points) ORDER BY id"
        );
        foreach ($users as $user) {
            $userId = (int) $user['id'];
            $out['people']++;
            // Home Assistant is one login for the whole server, so only an admin's rules read it.
            if ((int) $user['is_admin'] === 1) {
                $this->changed($userId, $this->location->poll($userId));
                $this->sensors($userId);
            }
            $this->times($userId);
            $this->alerts($userId);
            $ran = $this->settle($userId);
            $out['ran'] += $ran['ran'];
            $out['failed'] += $ran['failed'];
            $this->location->prune($userId);
        }
        $this->db->execute('DELETE FROM automation_runs WHERE at < ?', [$this->stamp($this->now() - self::KEEP_DAYS * 86400)]);

        return $out;
    }

    /**
     * Someone moved. Mark the rules that wait for it, and run what is due now.
     *
     * @param list<array{who: string, kind: string, place_id: int}> $events
     * @return array{ran: int, failed: int}
     */
    public function moved(int $userId, array $events): array
    {
        if ($events === []) {
            return ['ran' => 0, 'failed' => 0];
        }
        $this->asked = false;
        $this->changed($userId, $events);

        return $this->settle($userId);
    }

    /**
     * Do a rule's actions now, whatever its trigger and conditions say.
     *
     * @return array{ok: bool, results: list<array{does: string, ok: bool, error: string}>}
     */
    public function runNow(int $userId, int $id): array
    {
        return $this->perform((new AutomationRules($this->db))->find($userId, $id), 'Run by hand');
    }

    /** @param list<array{who: string, kind: string, place_id: int}> $events */
    private function changed(int $userId, array $events): void
    {
        foreach ($events as $event) {
            $this->db->execute(
                "UPDATE automations SET pending_at = ? WHERE user_id = ? AND enabled AND pending_at IS NULL
                 AND trigger->>'kind' = ? AND trigger->>'who' = ? AND trigger->>'place_id' = ?",
                [$this->stamp($this->now()), $userId, $event['kind'], $event['who'], (string) $event['place_id']]
            );
        }
    }

    private function times(int $userId): void
    {
        $local = $this->clock->now()->setTimezone($this->clock->timezone());
        $today = $local->format('Y-m-d');
        foreach ($this->db->fetchAll("SELECT id, trigger, seen, EXTRACT(EPOCH FROM saved_at)::bigint AS saved_at FROM automations WHERE user_id = ? AND enabled AND trigger->>'kind' = 'time'", [$userId]) as $row) {
            $trigger = json_decode((string) $row['trigger'], true);
            $due = (new \DateTimeImmutable($today . ' ' . $trigger['at'], $this->clock->timezone()))->getTimestamp();
            $late = ($local->getTimestamp() - $due) / 60;
            // A rule saved at 5:05 for 5:00 starts tomorrow.
            if ($row['seen'] === $today || $due < (int) $row['saved_at'] || $late < 0 || $late > self::LATE_MINUTES || ($trigger['days'] !== [] && !in_array((int) $local->format('N'), $trigger['days'], true))) {
                continue;
            }
            $this->db->execute('UPDATE automations SET seen = ?, pending_at = ? WHERE id = ? AND seen IS DISTINCT FROM ?', [$today, $this->stamp($this->now()), (int) $row['id'], $today]);
        }
    }

    private function alerts(int $userId): void
    {
        $rows = $this->db->fetchAll(
            "SELECT a.id, a.seen, a.trigger->>'kind' AS kind, CASE WHEN r.enabled AND r.state = 'firing' THEN 'firing' ELSE 'ok' END AS state
             FROM automations a JOIN alert_rules r ON r.id = (a.trigger->>'alert_id')::bigint AND r.user_id = a.user_id
             WHERE a.user_id = ? AND a.enabled AND a.trigger->>'kind' IN ('alert_on', 'alert_off')",
            [$userId]
        );
        foreach ($rows as $row) {
            if ($row['seen'] === $row['state']) {
                continue;
            }
            // The first look only learns the state. A new rule does not act on an alert that was already on.
            $hit = $row['seen'] !== null && $row['state'] === ($row['kind'] === 'alert_on' ? 'firing' : 'ok');
            $this->db->execute('UPDATE automations SET seen = ?, pending_at = ? WHERE id = ? AND seen IS NOT DISTINCT FROM ?', [$row['state'], $hit ? $this->stamp($this->now()) : null, (int) $row['id'], $row['seen']]);
        }
    }

    private function sensors(int $userId): void
    {
        foreach ($this->db->fetchAll("SELECT id, trigger, seen FROM automations WHERE user_id = ? AND enabled AND trigger->>'kind' = 'state'", [$userId]) as $row) {
            $is = $this->is(json_decode((string) $row['trigger'], true));
            // A sensor that does not answer has not changed.
            if ($is === null || $row['seen'] === ($seen = $is ? 'yes' : 'no')) {
                continue;
            }
            // The first look only learns the state, as with an alert.
            $this->db->execute(
                'UPDATE automations SET seen = ?, pending_at = ? WHERE id = ? AND seen IS NOT DISTINCT FROM ?',
                [$seen, $is && $row['seen'] !== null ? $this->stamp($this->now()) : null, (int) $row['id'], $row['seen']]
            );
        }
    }

    /**
     * Whether a Home Assistant sensor says this now, or null when that is not known.
     *
     * @param array<string, mixed> $sensor
     */
    private function is(array $sensor): ?bool
    {
        if (!$this->asked) {
            $this->asked = true;
            $this->states = $this->home?->all();
        }
        $text = HomeStates::reading($this->states ?? [], (string) $sensor['entity_id'])['text'] ?? null;

        return $text === null ? null : $text === $sensor['is'];
    }

    /** @return array{ran: int, failed: int} */
    private function settle(int $userId): array
    {
        $out = ['ran' => 0, 'failed' => 0];
        $now = $this->now();
        $rules = new AutomationRules($this->db);
        $names = null;
        foreach ($this->db->fetchAll('SELECT * FROM automations WHERE user_id = ? AND enabled AND pending_at IS NOT NULL ORDER BY pending_at, id', [$userId]) as $row) {
            $rule = AutomationRules::decode($row);
            if (!$this->mayRead($rule)) {
                $this->db->execute('UPDATE automations SET pending_at = NULL WHERE id = ?', [$rule['id']]);
                continue;
            }
            $holds = $this->holds($rule);
            if ($holds === null) {
                continue;
            }
            if ($holds && $now - (int) strtotime($row['pending_at'] . ' UTC') < $rule['wait_minutes'] * 60) {
                continue;
            }
            $rested = $row['last_run_at'] === null || $now - (int) strtotime($row['last_run_at'] . ' UTC') >= $rule['cooldown_minutes'] * 60;
            $run = $holds && $rested && $this->only($userId, $rule['conditions']);
            $claimed = $this->db->execute(
                'UPDATE automations SET pending_at = NULL, last_run_at = CASE WHEN ? = 1 THEN ?::timestamp ELSE last_run_at END WHERE id = ? AND pending_at = ?',
                [(int) $run, $this->stamp($now), $rule['id'], $row['pending_at']]
            );
            if (!$run || $claimed === 0) {
                continue;
            }
            $names ??= $rules->names($userId);
            $done = $this->perform($rule, ucfirst(AutomationRules::when($rule['trigger'], $names)));
            $out['ran']++;
            $out['failed'] += $done['ok'] ? 0 : 1;
        }

        return $out;
    }

    /**
     * Whether what set the rule off is still so. After a wait, someone who came straight back has not left.
     * It is null when a sensor does not answer, and the rule waits for the next check.
     *
     * @param array<string, mixed> $rule
     */
    private function holds(array $rule): ?bool
    {
        $trigger = $rule['trigger'];
        if ($trigger['kind'] === 'arrive' || $trigger['kind'] === 'leave') {
            $at = $this->location->at($rule['user_id'], $trigger['who']);

            return $at !== null && ($at === (int) $trigger['place_id']) === ($trigger['kind'] === 'arrive');
        }
        if ($trigger['kind'] === 'time') {
            return true;
        }

        if ($trigger['kind'] === 'state') {
            return $this->is($trigger);
        }

        return $rule['seen'] === ($trigger['kind'] === 'alert_on' ? 'firing' : 'ok');
    }

    /**
     * Home Assistant is for admins. Someone who no longer is one keeps the rule, and it stays quiet.
     *
     * @param array<string, mixed> $rule
     */
    private function mayRead(array $rule): bool
    {
        return ($rule['trigger']['kind'] !== 'state' && !isset($rule['conditions']['state'])) || (new AutomationRules($this->db))->admin($rule['user_id']);
    }

    /** @param array<string, mixed> $conditions */
    private function only(int $userId, array $conditions): bool
    {
        foreach ($conditions['where'] ?? [] as $one) {
            $at = $this->location->at($userId, $one['who']);
            // Not knowing where someone is does not count as being away.
            if ($at === null || ($at === (int) $one['place_id']) !== $one['there']) {
                return false;
            }
        }
        if (isset($conditions['state']) && $this->is($conditions['state']) !== true) {
            return false;
        }
        $local = $this->clock->now()->setTimezone($this->clock->timezone());
        if (isset($conditions['after'], $conditions['before'])) {
            $time = $local->format('H:i');
            $overnight = $conditions['after'] > $conditions['before'];
            $in = $overnight ? $time >= $conditions['after'] || $time < $conditions['before'] : $time >= $conditions['after'] && $time < $conditions['before'];
            if (!$in) {
                return false;
            }
        }

        return ($conditions['days'] ?? []) === [] || in_array((int) $local->format('N'), $conditions['days'], true);
    }

    /**
     * @param array<string, mixed> $rule
     * @return array{ok: bool, results: list<array{does: string, ok: bool, error: string}>}
     */
    private function perform(array $rule, string $why): array
    {
        $results = [];
        foreach ($rule['actions'] as $action) {
            $error = '';
            try {
                match ($action['do']) {
                    'notify' => (new NotificationService($this->db))->create($rule['user_id'], $action['title'], $why . '.', '/automations', 'alert', $action['urgent'], $action['phone'], $action['web'], $action['pod']),
                    'todo' => $this->todo($rule['user_id'], $action['title']),
                    default => ($this->act)($rule['user_id'], $action),
                };
            } catch (\Throwable $e) {
                $error = $e instanceof \PDOException || trim($e->getMessage()) === '' ? 'It could not be done.' : mb_substr($e->getMessage(), 0, 200);
            }
            $results[] = ['does' => AutomationRules::does($action), 'ok' => $error === '', 'error' => $error];
        }
        $failed = array_values(array_filter($results, static fn (array $one): bool => !$one['ok']));
        $this->db->execute(
            'INSERT INTO automation_runs (automation_id, at, why, ok, results) VALUES (?, ?, ?, ?::int::boolean, ?::jsonb)',
            [$rule['id'], $this->stamp($this->now()), mb_substr($why, 0, 200), (int) ($failed === []), json_encode($results, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)]
        );
        (new AuditLog($this->db))->record($rule['user_id'], 'system', null, 'run', 'automation/' . $rule['id'], ['entity' => 'automation', 'name' => (string) $rule['name'], 'why' => $why, 'ok' => $failed === []]);
        if ($failed !== []) {
            $text = implode(' ', array_map(static fn (array $one): string => ucfirst($one['does']) . ': ' . rtrim($one['error'], '.') . '.', $failed));
            (new NotificationService($this->db))->create($rule['user_id'], mb_substr('"' . $rule['name'] . '" did not finish', 0, 160), mb_substr($text, 0, 1000), '/automations', 'alert');
        }

        return ['ok' => $failed === [], 'results' => $results];
    }

    private function todo(int $userId, string $title): void
    {
        TodoService::fromDatabase($this->db)->agentCreate($userId, ['title' => $title, 'due_date' => $this->clock->today()]);
    }

    /** @param array<string, mixed> $action */
    private function control(int $userId, array $action): void
    {
        if ($action['do'] === 'salvo') {
            WakeHubService::fromDatabase($this->db)->runSalvo($userId, $action['slug'], true, 'system', null, []);

            return;
        }
        if (!(new AutomationRules($this->db))->admin($userId)) {
            throw new \RuntimeException('Only an admin\'s rule can control Home Assistant');
        }
        $connection = (new HomeSettings($this->db))->connection() ?? throw new \RuntimeException('Home Assistant is not connected');
        [$domain] = explode('.', $action['entity_id'], 2);
        try {
            $status = (new HttpClient())->request(
                'POST',
                $connection['base'] . '/api/services/' . $domain . '/' . $action['service'],
                json_encode(['entity_id' => $action['entity_id']], JSON_THROW_ON_ERROR),
                ['Authorization' => 'Bearer ' . $connection['token'], 'Content-Type' => 'application/json'],
                10
            )['status'];
        } catch (\RuntimeException) {
            throw new \RuntimeException('Home Assistant did not answer');
        }
        if ($status < 200 || $status >= 300) {
            throw new \RuntimeException('Home Assistant answered ' . $status);
        }
    }

    private function now(): int
    {
        return $this->clock->now()->getTimestamp();
    }

    private function stamp(int $at): string
    {
        return gmdate(self::UTC, $at);
    }
}
