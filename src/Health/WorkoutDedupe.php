<?php

declare(strict_types=1);

namespace Dashboard\Health;

use Dashboard\Audit\AuditLog;
use Dashboard\DB\Database;
use Dashboard\Support\Clock;
use Dashboard\Support\ValidationException;

/**
 * Marks duplicate workouts superseded and recomputes daily exercise_min from the kept intervals.
 * A sync supersedes nothing unless the person turned auto-dedupe on.
 */
final class WorkoutDedupe
{
    public function __construct(
        private readonly Database $db,
        private readonly Clock $clock,
        private readonly ?HealthService $health = null,
        private readonly ?AuditLog $audit = null,
    ) {}

    /**
     * @return array{auto: bool}
     */
    public function settings(int $userId): array
    {
        return ['auto' => $this->autoOn($userId)];
    }

    /**
     * @param array<string, mixed> $input
     * @return array{auto: bool}
     */
    public function saveSettings(int $userId, array $input, string $actor = 'user', ?string $tool = null): array
    {
        if (!array_key_exists('auto', $input)) {
            throw ValidationException::withFields(['auto' => 'auto must be true or false.']);
        }
        $auto = self::flag($input['auto'], 'auto');
        $this->db->execute(
            'INSERT INTO health_display (user_id, workout_dedupe_auto) VALUES (?, ?)
             ON CONFLICT (user_id) DO UPDATE SET workout_dedupe_auto = EXCLUDED.workout_dedupe_auto, updated_at = NOW()',
            [$userId, $auto ? 't' : 'f']
        );
        if ($this->audit !== null) {
            $this->audit->record($userId, $actor, $tool, 'health.workouts.dedupe_settings', 'health_workout', [
                'auto' => $auto,
            ]);
        }

        return $this->settings($userId);
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function run(int $userId, array $input, bool $apply, string $actor = 'user', ?string $tool = null): array
    {
        $dry = array_key_exists('dry_run', $input) ? self::flag($input['dry_run'], 'dry_run') : true;
        if ($apply) {
            $dry = false;
        }
        if (!$dry && !$apply && ($input['confirm'] ?? false) !== true) {
            throw ValidationException::withFields(['confirm' => 'A live apply needs confirm true.']);
        }
        $since = self::day($input['since'] ?? null, 'since');
        $until = self::day($input['until'] ?? null, 'until');
        if ($since !== null && $until !== null && $since > $until) {
            throw ValidationException::withFields(['since' => 'The start day is after the end day.']);
        }

        return $this->db->transaction(function () use ($userId, $since, $until, $dry, $actor, $tool): array {
            $rows = $this->load($userId, $since, $until);
            $offset = (int) ($this->clock->now()->getOffset() / 60);
            $days = $this->daysOf($rows, $offset);
            $this->lockDays($userId, $days);
            $rows = $this->load($userId, $since, $until);
            $plan = WorkoutOverlap::plan($rows, $offset);
            $plan = $this->withoutSkipped($plan, $input['skip'] ?? []);
            $report = $this->report($userId, $rows, $plan, $since, $until);
            $report['clusters'] = $this->clusterCards($rows, $plan);
            $report['manual_kept'] = $this->manualKept($rows);
            $report['dry_run'] = $dry;
            $report['run'] = null;
            if ($dry) {
                return $report;
            }
            $run = $this->commit($userId, $plan, $days, $actor, $tool, $since, $until, $report['totals']['superseded_count']);
            foreach ($days as $day) {
                $this->db->execute('DELETE FROM health_workout_exercise_keep WHERE user_id = ? AND day = ?', [$userId, $day]);
            }
            $this->rewriteMinutes($userId, $days);
            $report['dry_run'] = false;
            $report['run'] = $run;

            return $report;
        });
    }

    /**
     * After a sync: upsert already happened. Supersede only when auto-dedupe is on.
     *
     * @param list<string> $days
     */
    public function afterIngest(int $userId, array $days): void
    {
        $days = array_values(array_unique(array_filter($days, static fn (string $day): bool => $day !== '')));
        if ($days === []) {
            return;
        }
        $this->db->transaction(function () use ($userId, $days): void {
            $this->lockDays($userId, $days);
            if ($this->autoOn($userId)) {
                $this->replan($userId, $days, 'system', 'ingest');
            }
        });
    }

    /**
     * A kept row was deleted, so copies that pointed at it are live again.
     */
    public function afterKeeperGone(int $userId, string $day): void
    {
        if ($day === '') {
            return;
        }
        $this->db->transaction(function () use ($userId, $day): void {
            $this->lockDays($userId, [$day]);
            if ($this->autoOn($userId)) {
                $this->replan($userId, [$day], 'system', 'strava');

                return;
            }
            if ($this->audit !== null) {
                $this->audit->record($userId, 'system', 'strava', 'health.workouts.revive', 'health_workout', [
                    'day' => $day,
                    'auto' => false,
                ]);
            }
        });
    }

    /**
     * An upsert moved a record. Links that pointed at it are cleared, then the day is planned again.
     *
     * @param list<string> $days
     */
    public function afterTimesChanged(int $userId, array $days): void
    {
        $days = array_values(array_unique(array_filter($days, static fn (string $day): bool => $day !== '')));
        if ($days === []) {
            return;
        }
        $this->afterIngest($userId, $days);
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function restore(int $userId, array $input, string $actor = 'user', ?string $tool = null): array
    {
        $id = isset($input['id']) ? (int) $input['id'] : 0;
        $run = isset($input['run']) ? trim((string) $input['run']) : '';
        $ids = [];
        if (isset($input['ids']) && is_array($input['ids'])) {
            foreach ($input['ids'] as $one) {
                $n = (int) $one;
                if ($n > 0) {
                    $ids[] = $n;
                }
            }
            $ids = array_values(array_unique($ids));
        }
        if ($id < 1 && $run === '' && $ids === []) {
            throw ValidationException::withFields(['id' => 'Give a workout id, ids, or a run.']);
        }
        if (($id > 0 ? 1 : 0) + ($run !== '' ? 1 : 0) + ($ids !== [] ? 1 : 0) > 1) {
            throw ValidationException::withFields(['id' => 'Give a workout id, ids, or a run, not more than one.']);
        }
        if ($ids !== []) {
            $cleared = [];
            foreach ($ids as $one) {
                $part = $this->restore($userId, ['id' => $one], $actor, $tool);
                foreach ($part['restored'] as $rid) {
                    $cleared[] = $rid;
                }
            }

            return ['restored' => $cleared, 'run' => null];
        }

        return $this->db->transaction(function () use ($userId, $id, $run, $actor, $tool): array {
            $offset = (int) ($this->clock->now()->getOffset() / 60);
            if ($id > 0) {
                $row = $this->db->fetchOne(
                    'SELECT id, started_at, zone_offset_minutes, superseded_by, superseded_run FROM health_workouts WHERE user_id = ? AND id = ?',
                    [$userId, $id]
                );
                if ($row === null) {
                    throw ValidationException::withFields(['id' => 'No workout with that id.']);
                }
                $days = [WorkoutOverlap::localDay($row, $offset)];
                $this->lockDays($userId, $days);
                $this->db->execute(
                    'UPDATE health_workouts SET superseded_by = NULL, superseded_reason = NULL, superseded_at = NULL, superseded_run = NULL, dedupe_keep = TRUE
                     WHERE user_id = ? AND id = ?',
                    [$userId, $id]
                );
                $cleared = [$id];
                $priorRun = $row['superseded_run'] !== null ? (string) $row['superseded_run'] : '';
            } else {
                $rows = $this->db->fetchAll(
                    'SELECT id, started_at, zone_offset_minutes FROM health_workouts WHERE user_id = ? AND superseded_run = ?',
                    [$userId, $run]
                );
                $days = [];
                $cleared = [];
                foreach ($rows as $row) {
                    $cleared[] = (int) $row['id'];
                    $days[] = WorkoutOverlap::localDay($row, $offset);
                }
                $days = array_values(array_unique($days));
                $this->lockDays($userId, $days);
                $this->db->execute(
                    'UPDATE health_workouts SET superseded_by = NULL, superseded_reason = NULL, superseded_at = NULL, superseded_run = NULL, dedupe_keep = TRUE
                     WHERE user_id = ? AND superseded_run = ?',
                    [$userId, $run]
                );
                $priorRun = $run;
            }
            $this->putBackMinutes($userId, $priorRun, $days);
            foreach ($days as $day) {
                $this->db->execute(
                    'INSERT INTO health_workout_exercise_keep (user_id, day) VALUES (?, ?) ON CONFLICT DO NOTHING',
                    [$userId, $day]
                );
            }
            if ($this->audit !== null) {
                $this->audit->record($userId, $actor, $tool, 'health.workouts.restore', 'health_workout', [
                    'ids' => $cleared,
                    'run' => $priorRun !== '' ? $priorRun : null,
                ]);
            }

            return ['restored' => $cleared, 'run' => $run !== '' ? $run : null];
        });
    }

    /**
     * The one writer of stored exercise_min from live workouts.
     *
     * @param list<string> $days
     */
    public function rewriteMinutes(int $userId, array $days): void
    {
        $days = array_values(array_unique(array_filter($days, static fn (string $day): bool => $day !== '')));
        if ($days === []) {
            return;
        }
        $offset = (int) ($this->clock->now()->getOffset() / 60);
        foreach ($days as $day) {
            if ($this->exerciseKept($userId, $day)) {
                continue;
            }
            $manual = $this->db->fetchOne(
                'SELECT id FROM health_points WHERE user_id = ? AND metric = \'exercise_min\' AND day = ? AND authority = \'manual\' AND value IS NOT NULL',
                [$userId, $day]
            );
            $minutes = $this->unionOn($userId, $day, $offset);
            if ($manual !== null) {
                continue;
            }
            $others = $this->db->fetchAll(
                'SELECT id FROM health_points WHERE user_id = ? AND metric = \'exercise_min\' AND day = ? AND authority <> \'manual\'',
                [$userId, $day]
            );
            if ($minutes <= 0) {
                $this->db->execute(
                    'DELETE FROM health_points WHERE user_id = ? AND metric = \'exercise_min\' AND day = ? AND authority <> \'manual\'',
                    [$userId, $day]
                );
                continue;
            }
            if ($others === []) {
                $this->db->execute(
                    'INSERT INTO health_points (user_id, metric, day, value, unit, authority, provenance, note, dedupe_key)
                     VALUES (?, \'exercise_min\', ?, ?, \'min\', \'health_connect\', ?::jsonb, NULL, ?)
                     ON CONFLICT (user_id, dedupe_key) DO UPDATE SET
                        value = EXCLUDED.value, unit = EXCLUDED.unit, authority = EXCLUDED.authority, provenance = EXCLUDED.provenance',
                    [
                        $userId,
                        $day,
                        $minutes,
                        json_encode(['provider' => 'Health Connect', 'source' => 'workouts'], JSON_THROW_ON_ERROR),
                        'hc:health_connect:exercise_min:' . $day,
                    ]
                );
                continue;
            }
            $this->db->execute(
                'UPDATE health_points SET value = ? WHERE user_id = ? AND metric = \'exercise_min\' AND day = ? AND authority <> \'manual\'',
                [$minutes, $userId, $day]
            );
        }
        $health = $this->health ?? new HealthService($this->db, $this->clock);
        $health->rebuildDays($userId, $days);
    }

    public function unionOn(int $userId, string $day, ?int $offset = null): float
    {
        $offset ??= (int) ($this->clock->now()->getOffset() / 60);
        $rows = $this->db->fetchAll(
            'SELECT started_at, ended_at, minutes, zone_offset_minutes
             FROM health_workouts
             WHERE user_id = ? AND superseded_by IS NULL AND hidden_at IS NULL',
            [$userId]
        );
        $spans = [];
        foreach ($rows as $row) {
            if (WorkoutOverlap::localDay($row, $offset) !== $day) {
                continue;
            }
            $span = WorkoutOverlap::span($row);
            if ($span !== null) {
                $spans[] = $span;
            }
        }

        return WorkoutOverlap::unionMinutes($spans);
    }

    /**
     * Clear supersede links that point at this workout, and its own mark, so the day can be planned again.
     *
     * @return list<string> local days touched
     */
    public function clearLinksFor(int $userId, int $workoutId): array
    {
        $offset = (int) ($this->clock->now()->getOffset() / 60);
        $rows = $this->db->fetchAll(
            'SELECT id, started_at, zone_offset_minutes FROM health_workouts
             WHERE user_id = ? AND (id = ? OR superseded_by = ?)',
            [$userId, $workoutId, $workoutId]
        );
        $this->db->execute(
            'UPDATE health_workouts SET superseded_by = NULL, superseded_reason = NULL, superseded_at = NULL, superseded_run = NULL
             WHERE user_id = ? AND (id = ? OR superseded_by = ?)',
            [$userId, $workoutId, $workoutId]
        );
        $days = [];
        foreach ($rows as $row) {
            $days[] = WorkoutOverlap::localDay($row, $offset);
        }

        return array_values(array_unique($days));
    }

    /**
     * @param list<string> $days
     */
    private function replan(int $userId, array $days, string $actor, string $tool): void
    {
        $since = min($days);
        $until = max($days);
        $rows = $this->load($userId, $since, $until);
        $offset = (int) ($this->clock->now()->getOffset() / 60);
        $plan = WorkoutOverlap::plan($rows, $offset);
        $report = $this->report($userId, $rows, $plan, $since, $until);
        $this->commit($userId, $plan, $days, $actor, $tool, $since, $until, $report['totals']['superseded_count']);
    }

    /**
     * @param array{keep: list<int>, drop: array<int, array{by: int, reason: string}>, clusters: list<array{kept: list<int>, superseded: list<int>}>} $plan
     * @param list<string> $days
     */
    private function commit(int $userId, array $plan, array $days, string $actor, ?string $tool, ?string $since, ?string $until, int $superseded): string
    {
        $run = bin2hex(random_bytes(16));
        $prior = [];
        foreach ($days as $day) {
            $prior[$day] = $this->storedExercise($userId, $day);
            $this->db->execute(
                'INSERT INTO health_workout_dedupe_prior (user_id, run, day, exercise_min) VALUES (?, ?, ?, ?)',
                [$userId, $run, $day, $prior[$day]]
            );
        }
        $this->apply($userId, $plan, $run);
        $this->rewriteMinutes($userId, $days);
        if ($this->audit !== null) {
            $this->audit->record($userId, $actor, $tool, 'health.workouts.dedupe', 'health_workout', [
                'run' => $run,
                'superseded' => $superseded,
                'since' => $since,
                'until' => $until,
                'prior_exercise' => $prior,
            ]);
        }

        return $run;
    }

    /**
     * @param list<string> $days
     */
    private function putBackMinutes(int $userId, string $run, array $days): void
    {
        if ($run === '' || $days === []) {
            $this->rewriteMinutes($userId, $days);

            return;
        }
        $restored = false;
        foreach ($days as $day) {
            if ($this->manualExercise($userId, $day)) {
                continue;
            }
            $prior = $this->db->fetchOne(
                'SELECT exercise_min FROM health_workout_dedupe_prior WHERE user_id = ? AND run = ? AND day = ?',
                [$userId, $run, $day]
            );
            if ($prior === null) {
                continue;
            }
            $restored = true;
            $value = $prior['exercise_min'];
            if ($value === null || !is_numeric($value) || (float) $value <= 0) {
                $this->db->execute(
                    'DELETE FROM health_points WHERE user_id = ? AND metric = \'exercise_min\' AND day = ? AND authority <> \'manual\'',
                    [$userId, $day]
                );
                continue;
            }
            $this->db->execute(
                'UPDATE health_points SET value = ? WHERE user_id = ? AND metric = \'exercise_min\' AND day = ? AND authority <> \'manual\'',
                [(float) $value, $userId, $day]
            );
        }
        if (!$restored) {
            $this->rewriteMinutes($userId, $days);

            return;
        }
        $health = $this->health ?? new HealthService($this->db, $this->clock);
        $health->rebuildDays($userId, $days);
    }

    /**
     * @param list<string> $days
     */
    private function lockDays(int $userId, array $days): void
    {
        $days = array_values(array_unique($days));
        sort($days);
        foreach ($days as $day) {
            $key = (int) str_replace('-', '', $day);
            $this->db->execute('SELECT pg_advisory_xact_lock(?, ?)', [$userId, $key]);
        }
    }

    public function autoEnabled(int $userId): bool
    {
        return $this->autoOn($userId);
    }

    public function exerciseKept(int $userId, string $day): bool
    {
        return $this->db->fetchOne(
            'SELECT day FROM health_workout_exercise_keep WHERE user_id = ? AND day = ?',
            [$userId, $day]
        ) !== null;
    }

    /**
     * Recount one day with the union, saving the prior value and auditing the change.
     */
    public function recountUnion(int $userId, string $day): bool
    {
        return (bool) $this->db->transaction(function () use ($userId, $day): bool {
            $this->lockDays($userId, [$day]);
            if ($this->exerciseKept($userId, $day) || $this->manualExercise($userId, $day)) {
                return false;
            }
            $minutes = $this->unionOn($userId, $day);
            $stored = $this->storedExercise($userId, $day);
            if (abs($stored - $minutes) < 0.02) {
                return false;
            }
            $run = bin2hex(random_bytes(16));
            $this->db->execute(
                'INSERT INTO health_workout_dedupe_prior (user_id, run, day, exercise_min) VALUES (?, ?, ?, ?)',
                [$userId, $run, $day, $stored]
            );
            $this->rewriteMinutes($userId, [$day]);
            if ($this->audit !== null) {
                $this->audit->record($userId, 'system', 'recount', 'health.workouts.dedupe', 'health_workout', [
                    'run' => $run,
                    'day' => $day,
                    'prior_exercise' => [$day => $stored],
                ]);
            }

            return true;
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function hidden(int $userId, array $filters = []): array
    {
        $source = isset($filters['source']) ? trim((string) $filters['source']) : '';
        $run = isset($filters['run']) ? trim((string) $filters['run']) : '';
        $rows = $this->db->fetchAll(
            'SELECT w.id, w.title, w.started_at, w.ended_at, w.minutes, w.authority, w.distance_m, w.origin_pkg,
                    w.superseded_by, w.superseded_reason, w.superseded_at, w.superseded_run,
                    k.title AS kept_title, k.authority AS kept_authority, k.origin_pkg AS kept_origin
             FROM health_workouts w
             LEFT JOIN health_workouts k ON k.id = w.superseded_by AND k.user_id = w.user_id
             WHERE w.user_id = ? AND w.superseded_by IS NOT NULL AND w.hidden_at IS NULL
             ORDER BY w.superseded_at DESC NULLS LAST, w.started_at DESC, w.id DESC',
            [$userId]
        );
        $workouts = [];
        $hiddenTotal = 0;
        foreach ($rows as $row) {
            $hiddenTotal++;
            $authority = (string) $row['authority'];
            if ($source !== '' && strcasecmp($authority, $source) !== 0 && strcasecmp(self::sourceLabel($authority), $source) !== 0) {
                continue;
            }
            if ($run !== '' && (string) ($row['superseded_run'] ?? '') !== $run) {
                continue;
            }
            $workouts[] = [
                'id' => (int) $row['id'],
                'title' => (string) $row['title'],
                'started_at' => (string) $row['started_at'],
                'ended_at' => $row['ended_at'] !== null ? (string) $row['ended_at'] : null,
                'minutes' => $row['minutes'] !== null ? (float) $row['minutes'] : null,
                'authority' => $authority,
                'from' => HealthSources::name($authority, $row['origin_pkg']),
                'distance_m' => $row['distance_m'] !== null ? (float) $row['distance_m'] : null,
                'origin_pkg' => $row['origin_pkg'] !== null ? (string) $row['origin_pkg'] : null,
                'kept_id' => (int) $row['superseded_by'],
                'kept_title' => $row['kept_title'] !== null ? (string) $row['kept_title'] : '',
                'kept_authority' => $row['kept_authority'] !== null ? (string) $row['kept_authority'] : '',
                'kept_from' => HealthSources::name($row['kept_authority'], $row['kept_origin']),
                'reason' => $row['superseded_reason'] !== null ? (string) $row['superseded_reason'] : '',
                'hidden_at' => $row['superseded_at'] !== null ? (string) $row['superseded_at'] : null,
                'run' => $row['superseded_run'] !== null ? (string) $row['superseded_run'] : '',
            ];
        }
        $runs = $this->db->fetchAll(
            "SELECT detail->>'run' AS run, MIN(created_at) AS started_at, MAX(actor) AS actor
             FROM audit_events
             WHERE user_id = ? AND action = 'health.workouts.dedupe' AND detail->>'run' IS NOT NULL
             GROUP BY detail->>'run'
             ORDER BY MIN(created_at) DESC",
            [$userId]
        );
        if ($runs === []) {
            $runs = $this->db->fetchAll(
                'SELECT superseded_run AS run, MIN(superseded_at) AS started_at, NULL AS actor
                 FROM health_workouts
                 WHERE user_id = ? AND superseded_run IS NOT NULL
                 GROUP BY superseded_run
                 ORDER BY MIN(superseded_at) DESC NULLS LAST',
                [$userId]
            );
        }
        $runCards = [];
        foreach ($runs as $row) {
            $runId = (string) $row['run'];
            $still = (int) $this->db->fetchScalar(
                'SELECT COUNT(*) FROM health_workouts WHERE user_id = ? AND superseded_run = ? AND superseded_by IS NOT NULL',
                [$userId, $runId]
            );
            $restoredInRun = 0;
            foreach ($this->db->fetchAll(
                "SELECT detail FROM audit_events WHERE user_id = ? AND action = 'health.workouts.restore'",
                [$userId]
            ) as $event) {
                $detail = is_string($event['detail']) ? json_decode($event['detail'], true) : $event['detail'];
                if (is_array($detail) && (string) ($detail['run'] ?? '') === $runId && isset($detail['ids']) && is_array($detail['ids'])) {
                    $restoredInRun += count($detail['ids']);
                }
            }
            $runCards[] = [
                'run' => $runId,
                'started_at' => $row['started_at'] !== null ? (string) $row['started_at'] : null,
                'actor' => (string) ($row['actor'] ?? ''),
                'hidden' => $still,
                'restored' => $restoredInRun,
            ];
        }
        $restored = 0;
        foreach ($this->db->fetchAll(
            "SELECT detail FROM audit_events WHERE user_id = ? AND action = 'health.workouts.restore'",
            [$userId]
        ) as $event) {
            $detail = is_string($event['detail']) ? json_decode($event['detail'], true) : $event['detail'];
            if (is_array($detail) && isset($detail['ids']) && is_array($detail['ids'])) {
                $restored += count($detail['ids']);
            }
        }

        return [
            'workouts' => $workouts,
            'runs' => $runCards,
            'hidden' => $hiddenTotal,
            'shown' => count($workouts),
            'run_count' => count($runCards),
            'restored' => $restored,
            'last_run' => $runCards[0] ?? null,
        ];
    }

    private static function sourceLabel(string $authority): string
    {
        $key = strtolower($authority);
        if ($key === 'manual') {
            return 'Manual';
        }
        if (str_contains($key, 'samsung')) {
            return 'Samsung Health';
        }
        if (str_contains($key, 'withings')) {
            return 'Withings';
        }
        if (str_contains($key, 'strava')) {
            return 'Strava';
        }
        if ($key === '' || str_contains($key, 'health')) {
            return 'Health Connect';
        }

        return $authority;
    }

    /**
     * @param array{keep: list<int>, drop: array<int, array{by: int, reason: string}>, clusters: list<array{kept: list<int>, superseded: list<int>}>} $plan
     * @return array{keep: list<int>, drop: array<int, array{by: int, reason: string}>, clusters: list<array{kept: list<int>, superseded: list<int>}>}
     */
    private function withoutSkipped(array $plan, mixed $skip): array
    {
        if (!is_array($skip) || $skip === []) {
            return $plan;
        }
        $ids = [];
        foreach ($skip as $one) {
            $ids[(int) $one] = true;
        }
        $drop = [];
        foreach ($plan['drop'] as $id => $info) {
            $root = $info['by'];
            while (isset($plan['drop'][$root])) {
                $root = $plan['drop'][$root]['by'];
            }
            if (isset($ids[$root]) || isset($ids[$id])) {
                continue;
            }
            $drop[$id] = $info;
        }
        $keep = $plan['keep'];
        foreach ($plan['drop'] as $id => $info) {
            if (!isset($drop[$id])) {
                $keep[] = (int) $id;
            }
        }
        $keep = array_values(array_unique($keep));
        sort($keep);
        $clusters = [];
        foreach ($plan['clusters'] as $cluster) {
            $left = array_values(array_filter($cluster['superseded'], static fn (int $id): bool => isset($drop[$id])));
            if ($left === []) {
                continue;
            }
            $clusters[] = ['kept' => $cluster['kept'], 'superseded' => $left];
        }

        return ['keep' => $keep, 'drop' => $drop, 'clusters' => $clusters];
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @param array{keep: list<int>, drop: array<int, array{by: int, reason: string}>, clusters: list<array{kept: list<int>, superseded: list<int>}>} $plan
     * @return list<array<string, mixed>>
     */
    private function clusterCards(array $rows, array $plan): array
    {
        $byId = [];
        foreach ($rows as $row) {
            $byId[(int) $row['id']] = $row;
        }
        $out = [];
        foreach ($plan['clusters'] as $cluster) {
            $kept = [];
            $seen = [];
            foreach ($cluster['kept'] as $id) {
                if (isset($byId[$id])) {
                    $kept[] = $this->workoutCard($byId[$id], true, $plan);
                    $seen[$id] = true;
                }
            }
            $hide = [];
            foreach ($cluster['superseded'] as $id) {
                if (isset($byId[$id])) {
                    $hide[] = $this->workoutCard($byId[$id], false, $plan);
                    $seen[$id] = true;
                }
            }
            foreach ($byId as $id => $row) {
                if (isset($seen[$id]) || isset($plan['drop'][$id])) {
                    continue;
                }
                if ($this->overlapsCluster($row, $cluster, $byId)) {
                    $kept[] = $this->workoutCard($row, true, $plan);
                }
            }
            $out[] = ['kept' => $kept, 'hide' => $hide, 'kept_ids' => $cluster['kept']];
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $row
     * @param array{kept: list<int>, superseded: list<int>} $cluster
     * @param array<int, array<string, mixed>> $byId
     */
    private function overlapsCluster(array $row, array $cluster, array $byId): bool
    {
        $span = WorkoutOverlap::span($row);
        if ($span === null) {
            return false;
        }
        $offset = (int) ($this->clock->now()->getOffset() / 60);
        $day = WorkoutOverlap::localDay($row, $offset);
        $type = strtolower(trim((string) (($row['sport'] ?? '') !== '' ? $row['sport'] : ($row['title'] ?? ''))));
        foreach (array_merge($cluster['kept'], $cluster['superseded']) as $id) {
            if (!isset($byId[$id])) {
                continue;
            }
            $other = $byId[$id];
            $otherSpan = WorkoutOverlap::span($other);
            if ($otherSpan === null) {
                continue;
            }
            $otherType = strtolower(trim((string) (($other['sport'] ?? '') !== '' ? $other['sport'] : ($other['title'] ?? ''))));
            if ($otherType !== $type || WorkoutOverlap::localDay($other, $offset) !== $day) {
                continue;
            }
            if ($span[0] < $otherSpan[1] && $otherSpan[0] < $span[1]) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $row
     * @param array{keep: list<int>, drop: array<int, array{by: int, reason: string}>, clusters: list<array{kept: list<int>, superseded: list<int>}>} $plan
     * @return array<string, mixed>
     */
    private function workoutCard(array $row, bool $kept, array $plan): array
    {
        $id = (int) $row['id'];
        $authority = (string) ($row['authority'] ?? '');
        $manual = $authority === 'manual';

        return [
            'id' => $id,
            'title' => (string) ($row['title'] ?? ''),
            'started_at' => (string) ($row['started_at'] ?? ''),
            'ended_at' => isset($row['ended_at']) && $row['ended_at'] !== null ? (string) $row['ended_at'] : null,
            'minutes' => isset($row['minutes']) && $row['minutes'] !== null ? (float) $row['minutes'] : null,
            'distance_m' => isset($row['distance_m']) && $row['distance_m'] !== null ? (float) $row['distance_m'] : null,
            'authority' => $authority,
            'from' => HealthSources::name($authority, $row['origin_pkg'] ?? null),
            'origin_pkg' => isset($row['origin_pkg']) && $row['origin_pkg'] !== null ? (string) $row['origin_pkg'] : null,
            'manual' => $manual,
            'kept' => $kept,
            'reason' => $kept ? ($manual ? 'Manual, always kept' : '') : (string) ($plan['drop'][$id]['reason'] ?? ''),
        ];
    }

    /**
     * @param list<array<string, mixed>> $rows
     */
    private function manualKept(array $rows): int
    {
        $n = 0;
        foreach ($rows as $row) {
            if ((string) ($row['authority'] ?? '') === 'manual') {
                $n++;
            }
        }

        return $n;
    }

    private function autoOn(int $userId): bool
    {
        $value = $this->db->fetchScalar('SELECT workout_dedupe_auto FROM health_display WHERE user_id = ?', [$userId]);

        return $value === true || $value === 1 || $value === '1' || $value === 't' || $value === 'true';
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function load(int $userId, ?string $since, ?string $until): array
    {
        $rows = $this->db->fetchAll(
            'SELECT id, title, started_at, ended_at, minutes, authority, provenance, sport,
                    distance_m, elevation_m, avg_hr, zone_offset_minutes, origin_pkg, dedupe_keep,
                    superseded_by, superseded_reason, superseded_at, superseded_run
             FROM health_workouts WHERE user_id = ? AND superseded_by IS NULL AND hidden_at IS NULL ORDER BY started_at, id',
            [$userId]
        );
        $offset = (int) ($this->clock->now()->getOffset() / 60);
        $out = [];
        foreach ($rows as $row) {
            $day = WorkoutOverlap::localDay($row, $offset);
            if ($since !== null && $day < $since) {
                continue;
            }
            if ($until !== null && $day > $until) {
                continue;
            }
            $out[] = $row;
        }

        return $out;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @param array{keep: list<int>, drop: array<int, array{by: int, reason: string}>, clusters: list<array{kept: list<int>, superseded: list<int>}>} $plan
     * @return array<string, mixed>
     */
    private function report(int $userId, array $rows, array $plan, ?string $since, ?string $until): array
    {
        $offset = (int) ($this->clock->now()->getOffset() / 60);
        $byDay = [];
        foreach ($rows as $row) {
            $day = WorkoutOverlap::localDay($row, $offset);
            $byDay[$day][] = $row;
        }
        ksort($byDay);
        $days = [];
        $totals = self::emptyTotals();
        foreach ($byDay as $day => $dayRows) {
            $line = $this->dayReport($userId, $day, $dayRows, $plan, $offset);
            $days[] = $line;
            foreach (['workouts_before', 'workouts_after', 'superseded_count'] as $key) {
                $totals[$key] += $line[$key];
            }
            foreach (['minutes_recorded', 'minutes_unique', 'exercise_min_before', 'exercise_min_after'] as $key) {
                $totals[$key] = round($totals[$key] + $line[$key], 2);
            }
        }

        return [
            'since' => $since,
            'until' => $until,
            'days' => $days,
            'totals' => $totals,
            'clusters' => $plan['clusters'],
        ];
    }

    /**
     * @param list<array<string, mixed>> $dayRows
     * @param array{keep: list<int>, drop: array<int, array{by: int, reason: string}>, clusters: list<array{kept: list<int>, superseded: list<int>}>} $plan
     * @return array<string, mixed>
     */
    private function dayReport(int $userId, string $day, array $dayRows, array $plan, int $offset): array
    {
        $before = 0;
        $after = 0;
        $recorded = 0.0;
        $keptSpans = [];
        $clusters = [];
        foreach ($dayRows as $row) {
            $id = (int) $row['id'];
            $live = $row['superseded_by'] === null;
            if ($live) {
                $before++;
                $recorded += (float) ($row['minutes'] ?? 0);
            }
            $willKeep = !isset($plan['drop'][$id]);
            if ($willKeep) {
                $after++;
                $span = WorkoutOverlap::span($row);
                if ($span !== null) {
                    $keptSpans[] = $span;
                }
            }
        }
        foreach ($plan['clusters'] as $cluster) {
            $ids = array_merge($cluster['kept'], $cluster['superseded']);
            foreach ($dayRows as $row) {
                if (in_array((int) $row['id'], $ids, true)) {
                    $clusters[] = $cluster;
                    break;
                }
            }
        }
        $unique = WorkoutOverlap::unionMinutes($keptSpans);
        $stored = $this->storedExercise($userId, $day);

        return [
            'day' => $day,
            'workouts_before' => $before,
            'workouts_after' => $after,
            'superseded_count' => count(array_filter($dayRows, static fn (array $row): bool => isset($plan['drop'][(int) $row['id']]))),
            'minutes_recorded' => round($recorded, 2),
            'minutes_unique' => $unique,
            'exercise_min_before' => $stored,
            'exercise_min_after' => $this->manualExercise($userId, $day) ? $stored : $unique,
            'clusters' => $clusters,
        ];
    }

    /**
     * @param array{keep: list<int>, drop: array<int, array{by: int, reason: string}>, clusters: list<array{kept: list<int>, superseded: list<int>}>} $plan
     */
    private function apply(int $userId, array $plan, string $run): void
    {
        foreach ($plan['keep'] as $id) {
            $this->db->execute(
                'UPDATE health_workouts SET superseded_by = NULL, superseded_reason = NULL, superseded_at = NULL, superseded_run = NULL
                 WHERE user_id = ? AND id = ? AND superseded_by IS NOT NULL AND dedupe_keep = FALSE',
                [$userId, $id]
            );
        }
        $now = gmdate('Y-m-d H:i:s');
        foreach ($plan['drop'] as $id => $info) {
            $this->db->execute(
                'UPDATE health_workouts
                 SET superseded_by = ?, superseded_reason = ?, superseded_at = COALESCE(superseded_at, ?), superseded_run = COALESCE(superseded_run, ?)
                 WHERE user_id = ? AND id = ? AND dedupe_keep = FALSE',
                [$info['by'], $info['reason'], $now, $run, $userId, $id]
            );
        }
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<string>
     */
    private function daysOf(array $rows, int $offset): array
    {
        $days = [];
        foreach ($rows as $row) {
            $days[WorkoutOverlap::localDay($row, $offset)] = true;
        }

        return array_keys($days);
    }

    private function storedExercise(int $userId, string $day): float
    {
        $value = $this->db->fetchScalar(
            'SELECT value FROM health_points WHERE user_id = ? AND metric = \'exercise_min\' AND day = ? AND value IS NOT NULL
             ORDER BY CASE authority WHEN \'manual\' THEN 0 ELSE 1 END, id DESC LIMIT 1',
            [$userId, $day]
        );

        return is_numeric($value) ? round((float) $value, 2) : 0.0;
    }

    private function manualExercise(int $userId, string $day): bool
    {
        return $this->db->fetchOne(
            'SELECT id FROM health_points WHERE user_id = ? AND metric = \'exercise_min\' AND day = ? AND authority = \'manual\' AND value IS NOT NULL',
            [$userId, $day]
        ) !== null;
    }

    /**
     * @return array{workouts_before: int, workouts_after: int, superseded_count: int, minutes_recorded: float, minutes_unique: float, exercise_min_before: float, exercise_min_after: float}
     */
    private static function emptyTotals(): array
    {
        return [
            'workouts_before' => 0,
            'workouts_after' => 0,
            'superseded_count' => 0,
            'minutes_recorded' => 0.0,
            'minutes_unique' => 0.0,
            'exercise_min_before' => 0.0,
            'exercise_min_after' => 0.0,
        ];
    }

    private static function flag(mixed $value, string $field): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if ($value === 1 || $value === '1' || $value === 'true') {
            return true;
        }
        if ($value === 0 || $value === '0' || $value === 'false') {
            return false;
        }
        throw ValidationException::withFields([$field => $field . ' must be true or false.']);
    }

    private static function day(mixed $value, string $field): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        $text = trim((string) $value);
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $text) !== 1) {
            throw ValidationException::withFields([$field => 'Use YYYY-MM-DD.']);
        }

        return $text;
    }
}
