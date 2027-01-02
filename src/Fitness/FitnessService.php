<?php

declare(strict_types=1);

namespace Dashboard\Fitness;

use Dashboard\DB\Database;
use Dashboard\Health\HealthCanonical;
use Dashboard\Health\HealthSources;
use Dashboard\Health\SameWorkout;
use Dashboard\Settings\SettingsRegistry;
use Dashboard\Support\Clock;
use Dashboard\Support\NotFoundException;
use Dashboard\Support\ValidationException;

final class FitnessService
{
    /** The numbers on a fitness day that Health keeps, and what Health calls them. */
    private const HEALTH_FIELDS = [
        'steps' => 'steps', 'sleep_hours' => 'sleep', 'hrv_ms' => 'hrv', 'rhr_bpm' => 'resting_hr', 'weight' => 'body', 'protein_g' => 'protein_g',
    ];

    private const DAILY_AUTHORITY = [
        'steps' => 'steps_authority', 'sleep_hours' => 'sleep_authority', 'hrv_ms' => 'hrv_authority', 'rhr_bpm' => 'resting_authority', 'weight' => 'weight_authority',
    ];

    private const TREND_FIELDS = [
        'steps' => 'steps', 'sleep' => 'sleep_hours', 'hrv' => 'hrv_ms', 'resting_hr' => 'rhr_bpm', 'weight' => 'weight', 'protein' => 'protein_g',
    ];

    private const SESSION_TYPES = ['strength', 'zone2', 'walk', 'mobility', 'benchmark', 'easy', 'results'];

    public function __construct(
        private readonly Database $db,
        private readonly Clock $clock,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function profile(int $userId): array
    {
        $row = (new SettingsRegistry($this->db))->getUserJson($userId, 'fitness.profile');

        return ['profile' => $row === null ? $this->emptyProfile() : $this->profileRow($row)];
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    public function saveProfile(int $userId, array $body): array
    {
        $this->rejectMedical($body);
        $current = $this->profile($userId)['profile'];
        $next = $this->mergeProfile($current, $body);
        $this->db->transaction(function () use ($userId, $next): void {
            (new SettingsRegistry($this->db))->setUserJson($userId, 'fitness.profile', [
                'goals' => $next['goals'],
                'experience' => $next['experience'],
                'equipment' => $next['equipment'],
                'days_per_week' => $next['days_per_week'],
                'session_min' => $next['session_min'],
                'preferred_time' => $next['preferred_time'],
                'units' => $next['units'],
                'height' => $next['height'],
                'weight' => $next['weight'],
                'food_restrictions' => $next['food']['restrictions'],
                'prep_day' => $next['food']['prep_day'],
                'protein_mode' => $next['food']['protein_mode'],
                'protein_target_g' => $next['food']['protein_target_g'],
                'grocery_budget' => $next['budget']['amount'],
                'grocery_period' => $next['budget']['period'],
                'wearable' => $next['wearable'],
                'bedtime' => $next['bedtime'],
                'wake' => $next['wake'],
                'morning_messages' => $next['morning_messages'],
                'start_date' => $next['start_date'],
                'limits' => $next['limits'],
                'safety_screen' => $next['safety_screen'],
            ], 'fitness');
            if ($next['start_date'] !== null) {
                $cycle = $this->currentCycle($userId);
                if ($cycle === null) {
                    $this->newCycle($userId, ['start_date' => $next['start_date']]);
                } elseif ((string) $cycle['start_date'] !== $next['start_date']) {
                    $taken = $this->db->fetchOne(
                        'SELECT id FROM fitness_cycles WHERE user_id = ? AND start_date = ? AND id <> ?',
                        [$userId, $next['start_date'], (int) $cycle['id']]
                    );
                    if ($taken !== null) {
                        throw ValidationException::withFields(['start_date' => 'A cycle already starts on that date.']);
                    }
                    $this->db->execute(
                        'UPDATE fitness_cycles SET start_date = ? WHERE id = ? AND user_id = ?',
                        [$next['start_date'], (int) $cycle['id'], $userId]
                    );
                }
            }
        });

        return $this->profile($userId);
    }

    /**
     * @return array<string, mixed>
     */
    public function program(int $userId, ?int $cycleId = null): array
    {
        $cycle = $cycleId !== null ? $this->cycle($userId, $cycleId) : $this->currentCycle($userId);
        $cycles = $this->db->fetchAll(
            'SELECT id, start_date, created_at FROM fitness_cycles WHERE user_id = ? ORDER BY start_date DESC, id DESC',
            [$userId]
        );
        if ($cycle === null) {
            return ['cycle' => null, 'days' => [], 'changes' => [], 'cycles' => $cycles];
        }
        $days = $this->db->fetchAll(
            'SELECT day, session_type, session_text, floor_text, focus_text
             FROM fitness_program_days WHERE cycle_id = ? ORDER BY day',
            [(int) $cycle['id']]
        );
        $changes = $this->db->fetchAll(
            'SELECT id, changed_on, reason, detail, created_at
             FROM fitness_program_changes WHERE cycle_id = ? ORDER BY id',
            [(int) $cycle['id']]
        );

        return [
            'cycle' => $cycle,
            'days' => array_map(fn (array $row): array => $this->dayPlan($row), $days),
            'changes' => array_map(fn (array $row): array => $this->changeRow($row), $changes),
            'cycles' => $cycles,
        ];
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    public function replaceProgram(int $userId, array $body): array
    {
        $cycle = isset($body['cycle_id']) ? $this->cycle($userId, (int) $body['cycle_id']) : $this->requireCycle($userId);
        $days = $body['days'] ?? null;
        if (!is_array($days) || count($days) !== 30) {
            throw ValidationException::withFields(['days' => 'Send all 30 days.']);
        }
        $reason = trim((string) ($body['reason'] ?? 'Replaced the cycle plan.'));
        $this->db->transaction(function () use ($cycle, $days, $reason): void {
            $this->db->execute('DELETE FROM fitness_program_days WHERE cycle_id = ?', [(int) $cycle['id']]);
            foreach ($days as $row) {
                if (!is_array($row)) {
                    throw ValidationException::withFields(['days' => 'Each day must be an object.']);
                }
                $this->insertDay((int) $cycle['id'], $row);
            }
            $this->appendChange((int) $cycle['id'], $reason, ['action' => 'replace']);
        });

        return $this->program($userId, (int) $cycle['id']);
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    public function changeProgram(int $userId, array $body): array
    {
        $cycle = isset($body['cycle_id']) ? $this->cycle($userId, (int) $body['cycle_id']) : $this->requireCycle($userId);
        $reason = trim((string) ($body['reason'] ?? ''));
        if ($reason === '') {
            throw ValidationException::withFields(['reason' => 'A reason is required.']);
        }
        $days = $body['days'] ?? null;
        if (!is_array($days) || $days === []) {
            throw ValidationException::withFields(['days' => 'Send one or more days to edit.']);
        }
        $edited = [];
        $this->db->transaction(function () use ($cycle, $days, $reason, &$edited): void {
            foreach ($days as $row) {
                if (!is_array($row)) {
                    throw ValidationException::withFields(['days' => 'Each day must be an object.']);
                }
                $day = (int) ($row['day'] ?? 0);
                $existing = $this->db->fetchOne(
                    'SELECT day, session_type, session_text, floor_text, focus_text
                     FROM fitness_program_days WHERE cycle_id = ? AND day = ?',
                    [(int) $cycle['id'], $day]
                );
                if ($existing === null) {
                    throw ValidationException::withFields(['day' => 'Day must be 1 to 30 on this cycle.']);
                }
                $merged = array_merge($this->dayPlan($existing), $row);
                $this->db->execute('DELETE FROM fitness_program_days WHERE cycle_id = ? AND day = ?', [(int) $cycle['id'], $day]);
                $this->insertDay((int) $cycle['id'], $merged);
                $edited[] = $day;
            }
            $this->appendChange((int) $cycle['id'], $reason, ['action' => 'change', 'days' => $edited]);
        });

        return $this->program($userId, (int) $cycle['id']);
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    public function newCycle(int $userId, array $body): array
    {
        $start = $this->day((string) ($body['start_date'] ?? $this->clock->today()));
        $exists = $this->db->fetchOne(
            'SELECT id FROM fitness_cycles WHERE user_id = ? AND start_date = ?',
            [$userId, $start]
        );
        if ($exists !== null) {
            throw ValidationException::withFields(['start_date' => 'A cycle already starts on that date.']);
        }
        $profile = $this->profile($userId)['profile'];
        $id = 0;
        $this->db->transaction(function () use ($userId, $start, $body, $profile, &$id): void {
            $id = (int) $this->db->fetchScalar(
                'INSERT INTO fitness_cycles (user_id, start_date) VALUES (?, ?) RETURNING id',
                [$userId, $start]
            );
            $days = $body['days'] ?? null;
            if ($days === null) {
                $days = FitnessPlan::days($profile);
            } elseif (!is_array($days) || count($days) !== 30) {
                throw ValidationException::withFields(['days' => 'Send all 30 days.']);
            }
            foreach ($days as $row) {
                if (!is_array($row)) {
                    throw ValidationException::withFields(['days' => 'Each day must be an object.']);
                }
                $this->insertDay($id, $row);
            }
            $this->appendChange($id, 'Started a new cycle.', ['action' => 'new_cycle', 'start_date' => $start]);
            $profile = $this->profile($userId)['profile'];
            (new SettingsRegistry($this->db))->setUserJson($userId, 'fitness.profile', [
                'goals' => $profile['goals'],
                'experience' => $profile['experience'],
                'equipment' => $profile['equipment'],
                'days_per_week' => $profile['days_per_week'],
                'session_min' => $profile['session_min'],
                'preferred_time' => $profile['preferred_time'],
                'units' => $profile['units'],
                'height' => $profile['height'],
                'weight' => $profile['weight'],
                'food_restrictions' => $profile['food']['restrictions'],
                'prep_day' => $profile['food']['prep_day'],
                'protein_mode' => $profile['food']['protein_mode'],
                'protein_target_g' => $profile['food']['protein_target_g'],
                'grocery_budget' => $profile['budget']['amount'],
                'grocery_period' => $profile['budget']['period'],
                'wearable' => $profile['wearable'],
                'bedtime' => $profile['bedtime'],
                'wake' => $profile['wake'],
                'morning_messages' => $profile['morning_messages'],
                'start_date' => $start,
                'limits' => $profile['limits'],
                'safety_screen' => $profile['safety_screen'],
            ], 'fitness');
        });

        return $this->program($userId, $id);
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    public function logDay(int $userId, array $body): array
    {
        $day = $this->day((string) ($body['date'] ?? $body['day'] ?? $this->clock->today()));
        $workouts = [];
        $this->db->transaction(function () use ($userId, $day, $body, &$workouts): void {
            // Insert first so two writers lock the same row instead of racing a missing day.
            $this->db->execute(
                'INSERT INTO fitness_days (user_id, day) VALUES (?, ?) ON CONFLICT (user_id, day) DO NOTHING',
                [$userId, $day]
            );
            $existing = $this->db->fetchOne(
                'SELECT * FROM fitness_days WHERE user_id = ? AND day = ? FOR UPDATE',
                [$userId, $day]
            );
            $profile = $this->profile($userId)['profile'];
            $units = (string) $profile['units'];
            $base = $existing === null ? $this->emptyLog($day) : $this->logRow($existing);
            $stored = $this->overlayHealth($userId, $base, $units);
            $storedProvenance = is_array($base['provenance'] ?? null) ? $base['provenance'] : [];
            foreach (['steps', 'sleep_hours', 'hrv_ms', 'rhr_bpm', 'weight', 'protein_g'] as $healthKey) {
                $base[$healthKey] = null;
            }
            $supplied = [];
            foreach ($body as $key => $value) {
                if (array_key_exists($key, $base) && !in_array($key, ['provenance', 'square', 'date', 'cycle_id', 'challenge_day'], true)) {
                    $base[$key] = $value;
                    // An unchanged resubmit is not a new log entry, so the stored source stays.
                    if (!$this->sameLogValue($stored[$key] ?? null, $value)) {
                        $supplied[] = $key;
                    }
                }
            }
            $health = $this->healthDaily($userId, $day);
            $workouts = $this->workoutsOn($userId, $day);
            $this->writeHealthFields($userId, $day, $base, $supplied, $units);
            $health = $this->healthDaily($userId, $day);
            $filled = FitnessRules::prefill($base, $health, $workouts, $units, $storedProvenance, $supplied);
            $fields = $filled['fields'];
            $fields['square'] = FitnessRules::square($fields);
            $cycle = $this->currentCycle($userId);
            $start = $cycle['start_date'] ?? $profile['start_date'];
            $fields['challenge_day'] = FitnessRules::challengeDay(is_string($start) ? $start : null, $day);
            $fields['cycle_id'] = $cycle['id'] ?? null;
            $this->upsertLog($userId, $day, $fields, $filled['provenance']);
        });

        return ['day' => $this->logged($userId, $day), 'workouts' => $workouts];
    }

    /**
     * @return array<string, mixed>
     */
    public function days(int $userId, string $from, string $to): array
    {
        [$from, $to] = $this->range($from, $to);
        $rows = $this->db->fetchAll(
            'SELECT * FROM fitness_days WHERE user_id = ? AND day >= ? AND day <= ? ORDER BY day',
            [$userId, $from, $to]
        );

        $units = (string) $this->profile($userId)['profile']['units'];
        $days = array_map(fn (array $row): array => $this->overlayHealth($userId, $this->logRow($row), $units), $rows);
        // The log form asks for one date. Health for that date still shows before a coaching row exists.
        if ($days === [] && $from === $to) {
            $days = [$this->overlayHealth($userId, $this->emptyLog($from), $units)];
        }

        return ['from' => $from, 'to' => $to, 'days' => $days];
    }

    /**
     * @return array<string, mixed>
     */
    public function grid(int $userId): array
    {
        $cycle = $this->currentCycle($userId);
        $profile = $this->profile($userId)['profile'];
        $start = $cycle['start_date'] ?? $profile['start_date'];
        if (!is_string($start) || $start === '') {
            return ['start_date' => null, 'squares' => [], 'rows' => [], 'streak' => 0, 'warning' => false, 'reset' => false];
        }
        $today = $this->clock->today();
        $cycleEnd = (new \DateTimeImmutable($start))->modify('+29 days')->format('Y-m-d');
        $logged = [];
        foreach ($this->days($userId, $start, $cycleEnd)['days'] as $row) {
            $logged[$row['date']] = $row;
        }
        $squares = [];
        $elapsed = [];
        $cursor = new \DateTimeImmutable($start);
        $last = new \DateTimeImmutable($cycleEnd);
        while ($cursor <= $last) {
            $date = $cursor->format('Y-m-d');
            $row = $logged[$date] ?? null;
            $cell = [
                'date' => $date,
                'challenge_day' => FitnessRules::challengeDay($start, $date),
                'square' => $row['square'] ?? 'blank',
            ];
            $squares[] = $cell;
            // A blank today is still open, so it does not warn or reset the streak yet.
            if ($date < $today || ($date === $today && ($cell['square'] ?? 'blank') !== 'blank')) {
                $elapsed[] = $cell;
            }
            $cursor = $cursor->modify('+1 day');
        }
        $streak = FitnessRules::streak(array_map(static fn (array $row): string => (string) $row['square'], $elapsed));

        return [
            'start_date' => $start,
            'squares' => $squares,
            'rows' => FitnessRules::gridRows($squares),
            'streak' => $streak['streak'],
            'warning' => $streak['warning'],
            'reset' => $streak['reset'],
        ];
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    public function saveBenchmark(int $userId, array $body): array
    {
        $cycle = isset($body['cycle_id']) ? $this->cycle($userId, (int) $body['cycle_id']) : $this->requireCycle($userId);
        $which = (string) ($body['which'] ?? '');
        if ($which !== 'day1' && $which !== 'day29') {
            throw ValidationException::withFields(['which' => 'which must be day1 or day29.']);
        }
        $existing = $this->db->fetchOne(
            'SELECT taken_on, pushups, pushup_version, sit_to_stand, plank_sec, mile_time, mile_avg_hr,
                    lift_name, lift_load, lift_reps
             FROM fitness_benchmarks WHERE user_id = ? AND cycle_id = ? AND which = ?',
            [$userId, (int) $cycle['id'], $which]
        );
        $merged = $existing === null ? [
            'taken_on' => null,
            'pushups' => null,
            'pushup_version' => null,
            'sit_to_stand' => null,
            'plank_sec' => null,
            'mile_time' => null,
            'mile_avg_hr' => null,
            'lift_name' => null,
            'lift_load' => null,
            'lift_reps' => null,
        ] : $existing;
        if (array_key_exists('date', $body) || array_key_exists('taken_on', $body)) {
            $merged['taken_on'] = $this->optionalDay($body['date'] ?? $body['taken_on'] ?? null);
        }
        if (array_key_exists('pushups', $body)) {
            $merged['pushups'] = $this->boundedInt($body['pushups'], 'pushups', 0, 500);
        }
        if (array_key_exists('pushup_version', $body)) {
            $version = $body['pushup_version'];
            if ($version !== null && $version !== '' && !in_array($version, ['wall', 'incline', 'floor'], true)) {
                throw ValidationException::withFields(['pushup_version' => 'pushup_version must be wall, incline, or floor.']);
            }
            $merged['pushup_version'] = $version === '' ? null : $version;
        }
        if (array_key_exists('sit_to_stand', $body)) {
            $merged['sit_to_stand'] = $this->boundedInt($body['sit_to_stand'], 'sit_to_stand', 0, 300);
        }
        if (array_key_exists('plank_sec', $body)) {
            $merged['plank_sec'] = $this->boundedInt($body['plank_sec'], 'plank_sec', 0, 3600);
        }
        if (array_key_exists('mile_time', $body)) {
            $merged['mile_time'] = $this->optionalText($body['mile_time'], 16);
        }
        if (array_key_exists('mile_avg_hr', $body)) {
            $merged['mile_avg_hr'] = $this->boundedInt($body['mile_avg_hr'], 'mile_avg_hr', 30, 230);
        }
        $lift = is_array($body['lift'] ?? null) ? $body['lift'] : [];
        if (array_key_exists('lift_name', $body) || array_key_exists('name', $lift)) {
            $merged['lift_name'] = $this->optionalText($body['lift_name'] ?? $lift['name'] ?? null, 80);
        }
        if (array_key_exists('lift_load', $body) || array_key_exists('load', $lift)) {
            $merged['lift_load'] = $this->nonNegative($body['lift_load'] ?? $lift['load'] ?? null, 'lift_load');
        }
        if (array_key_exists('lift_reps', $body) || array_key_exists('reps', $lift)) {
            $merged['lift_reps'] = $this->boundedInt($body['lift_reps'] ?? $lift['reps'] ?? null, 'lift_reps', 0, 500);
        }
        $this->db->execute(
            'INSERT INTO fitness_benchmarks (
                user_id, cycle_id, which, taken_on, pushups, pushup_version, sit_to_stand, plank_sec,
                mile_time, mile_avg_hr, lift_name, lift_load, lift_reps
             ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
             ON CONFLICT (user_id, cycle_id, which) DO UPDATE SET
                taken_on = EXCLUDED.taken_on, pushups = EXCLUDED.pushups, pushup_version = EXCLUDED.pushup_version,
                sit_to_stand = EXCLUDED.sit_to_stand, plank_sec = EXCLUDED.plank_sec, mile_time = EXCLUDED.mile_time,
                mile_avg_hr = EXCLUDED.mile_avg_hr, lift_name = EXCLUDED.lift_name, lift_load = EXCLUDED.lift_load,
                lift_reps = EXCLUDED.lift_reps',
            [
                $userId,
                (int) $cycle['id'],
                $which,
                $merged['taken_on'],
                $merged['pushups'] !== null ? (int) $merged['pushups'] : null,
                $merged['pushup_version'],
                $merged['sit_to_stand'] !== null ? (int) $merged['sit_to_stand'] : null,
                $merged['plank_sec'] !== null ? (int) $merged['plank_sec'] : null,
                $merged['mile_time'],
                $merged['mile_avg_hr'] !== null ? (int) $merged['mile_avg_hr'] : null,
                $merged['lift_name'],
                $merged['lift_load'] !== null ? (float) $merged['lift_load'] : null,
                $merged['lift_reps'] !== null ? (int) $merged['lift_reps'] : null,
            ]
        );

        return $this->benchmarks($userId, (int) $cycle['id']);
    }

    /**
     * @return array<string, mixed>
     */
    public function benchmarks(int $userId, ?int $cycleId = null): array
    {
        $cycle = $cycleId !== null ? $this->cycle($userId, $cycleId) : $this->currentCycle($userId);
        if ($cycle === null) {
            return ['cycle' => null, 'day1' => null, 'day29' => null, 'comparison' => null];
        }
        $rows = $this->db->fetchAll(
            'SELECT which, taken_on, pushups, pushup_version, sit_to_stand, plank_sec, mile_time, mile_avg_hr,
                    lift_name, lift_load, lift_reps
             FROM fitness_benchmarks WHERE user_id = ? AND cycle_id = ?',
            [$userId, (int) $cycle['id']]
        );
        $by = ['day1' => null, 'day29' => null];
        foreach ($rows as $row) {
            $by[(string) $row['which']] = $this->benchmarkRow($row);
        }

        return [
            'cycle' => $cycle,
            'day1' => $by['day1'],
            'day29' => $by['day29'],
            'comparison' => $this->compare($by['day1'], $by['day29']),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function trends(int $userId): array
    {
        $today = $this->clock->today();
        $from = (new \DateTimeImmutable($today))->modify('-34 days')->format('Y-m-d');
        $health = $this->db->fetchAll(
            'SELECT day, sleep_minutes, hrv_ms, resting_hr, steps, readiness_score, weight_kg, extras
             FROM health_daily WHERE user_id = ? AND day >= ? AND day <= ? ORDER BY day',
            [$userId, $from, $today]
        );
        $logs = $this->db->fetchAll(
            'SELECT day, session_done, zone2_min
             FROM fitness_days WHERE user_id = ? AND day >= ? AND day <= ? ORDER BY day',
            [$userId, $from, $today]
        );
        $units = (string) $this->profile($userId)['profile']['units'];
        $sleep = $this->healthSeries($health, 'sleep_minutes', true);
        $hrv = $this->healthSeries($health, 'hrv_ms');
        $rhr = $this->healthSeries($health, 'resting_hr');
        $ready = $this->healthSeries($health, 'readiness_score');
        $steps = $this->healthSeries($health, 'steps');
        $weight = [];
        foreach ($health as $row) {
            if ($row['weight_kg'] === null) {
                continue;
            }
            $kg = (float) $row['weight_kg'];
            $weight[] = [
                'day' => (string) $row['day'],
                'value' => $units === 'kg' ? $kg : round($kg * 2.2046226218, 1),
            ];
        }
        $protein = [];
        $sessions = [];
        $zone2 = [];
        foreach ($health as $row) {
            $extras = is_string($row['extras'] ?? null) ? json_decode((string) $row['extras'], true) : ($row['extras'] ?? []);
            if (is_array($extras) && isset($extras['protein_g']) && is_numeric($extras['protein_g'])) {
                $protein[] = ['day' => (string) $row['day'], 'value' => (float) $extras['protein_g']];
            }
        }
        foreach ($logs as $row) {
            $day = (string) $row['day'];
            $sessions[] = ['day' => $day, 'value' => ($row['session_done'] ?? '') === 'yes' ? 1 : 0];
            if ($row['zone2_min'] !== null) {
                $zone2[] = ['day' => $day, 'value' => (float) $row['zone2_min']];
            }
        }

        $trends = [
            'today' => $today,
            'sleep' => FitnessRules::trend($sleep, $today),
            'hrv' => FitnessRules::trend($hrv, $today),
            'resting_hr' => FitnessRules::trend($rhr, $today),
            'readiness' => FitnessRules::trend($ready, $today),
            'weight' => FitnessRules::trend($weight, $today, true),
            'protein' => FitnessRules::trend($protein, $today),
            'steps' => FitnessRules::trend($steps, $today),
            'sessions' => FitnessRules::trend($sessions, $today),
            'zone2_min' => FitnessRules::trend($zone2, $today),
        ];
        $sources = $this->trendSources($userId, $today);
        foreach (self::TREND_FIELDS as $key => $field) {
            $trends[$key]['from'] = $sources[$field] ?? [];
        }

        return $trends;
    }

    /**
     * @return array<string, mixed>
     */
    public function today(int $userId): array
    {
        $today = $this->clock->today();
        $profile = $this->profile($userId)['profile'];
        $program = $this->program($userId);
        $cycle = $program['cycle'];
        $start = is_array($cycle) ? (string) $cycle['start_date'] : ($profile['start_date'] ?? null);
        $challenge = FitnessRules::challengeDay(is_string($start) ? $start : null, $today);
        $plan = null;
        if ($challenge !== null && $challenge >= 1 && $challenge <= 30) {
            foreach ($program['days'] as $day) {
                if ((int) $day['day'] === $challenge) {
                    $plan = $day;
                    break;
                }
            }
        }
        $log = $this->db->fetchOne('SELECT * FROM fitness_days WHERE user_id = ? AND day = ?', [$userId, $today]);
        $health = $this->healthDaily($userId, $today);
        $logged = $log === null ? $this->emptyLog($today) : $this->logRow($log);
        $logged = $this->overlayHealth($userId, $logged, (string) $profile['units']);

        return [
            'date' => $today,
            'challenge_day' => $challenge,
            'session' => $plan,
            'floor' => $plan['floor_text'] ?? '10 minute walk',
            'focus' => $plan['focus_text'] ?? null,
            'daily3' => [
                'move' => $logged['move'],
                'fuel' => $logged['fuel'],
                'recover' => $logged['recover'],
                'square' => $logged['square'],
            ],
            'log' => $logged,
            'units' => (string) $profile['units'],
            'protein_target_g' => $profile['food']['protein_target_g'] ?? null,
            'readiness' => $health['readiness_score'] ?? null,
            'milestone' => FitnessRules::milestone($challenge !== null && $challenge <= 30 ? $challenge : null),
            'safety_screen' => $profile['safety_screen'],
        ];
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    public function addFlag(int $userId, array $body): array
    {
        $slot = (string) ($body['slot'] ?? '');
        $status = (string) ($body['status'] ?? '');
        $topic = trim((string) ($body['topic'] ?? ''));
        $gist = trim((string) ($body['gist'] ?? ''));
        if (!in_array($slot, ['AM', 'midday', 'PM', 'recap'], true)) {
            throw ValidationException::withFields(['slot' => 'slot must be AM, midday, PM, or recap.']);
        }
        if ($status !== 'sent' && $status !== 'held') {
            throw ValidationException::withFields(['status' => 'status must be sent or held.']);
        }
        if ($topic === '' || $gist === '') {
            throw ValidationException::withFields(['topic' => 'topic and gist are required.']);
        }
        $day = $this->day((string) ($body['date'] ?? $body['day'] ?? $this->clock->today()));
        $id = (int) $this->db->fetchScalar(
            'INSERT INTO fitness_flags (user_id, day, slot, topic, status, gist) VALUES (?, ?, ?, ?, ?, ?) RETURNING id',
            [$userId, $day, $slot, mb_substr($topic, 0, 80), $status, $gist]
        );

        return ['flag' => $this->flag($userId, $id)];
    }

    /**
     * @return array<string, mixed>
     */
    public function flags(int $userId, ?string $since, ?string $topic, ?string $recentTopic, int $days = 3): array
    {
        $sql = 'SELECT id, day, slot, topic, status, gist, created_at FROM fitness_flags WHERE user_id = ?';
        $params = [$userId];
        if ($since !== null && $since !== '') {
            $sql .= ' AND day >= ?';
            $params[] = $this->day($since);
        }
        if ($topic !== null && $topic !== '') {
            $sql .= ' AND topic = ?';
            $params[] = $topic;
        }
        $sql .= ' ORDER BY day DESC, id DESC LIMIT 200';
        $rows = $this->db->fetchAll($sql, $params);
        $recent = null;
        if ($recentTopic !== null && $recentTopic !== '') {
            $all = $this->db->fetchAll(
                'SELECT day, topic, status FROM fitness_flags WHERE user_id = ? AND topic = ?',
                [$userId, $recentTopic]
            );
            $recent = [
                'topic' => $recentTopic,
                'days' => max(1, $days),
                'sent' => FitnessRules::topicSentRecently($all, $recentTopic, $this->clock->today(), $days),
            ];
        }

        return ['flags' => $rows, 'recent' => $recent];
    }

    /**
     * @return array<string, mixed>
     */
    public function workoutSeen(int $userId, string $workoutId): array
    {
        $workoutId = $this->workoutId($workoutId);
        $row = $this->db->fetchOne(
            'SELECT workout_id, seen_at FROM fitness_workouts_seen WHERE user_id = ? AND workout_id = ?',
            [$userId, $workoutId]
        );

        return ['workout_id' => $workoutId, 'seen' => $row !== null, 'seen_at' => $row['seen_at'] ?? null];
    }

    /**
     * @return array<string, mixed>
     */
    public function markWorkout(int $userId, string $workoutId): array
    {
        $workoutId = $this->workoutId($workoutId);
        $this->db->execute(
            'INSERT INTO fitness_workouts_seen (user_id, workout_id) VALUES (?, ?)
             ON CONFLICT (user_id, workout_id) DO NOTHING',
            [$userId, $workoutId]
        );

        return $this->workoutSeen($userId, $workoutId);
    }

    /**
     * @return array<string, mixed>
     */
    public function widget(int $userId): array
    {
        $today = $this->today($userId);
        $grid = $this->grid($userId);
        $current = [];
        foreach ($grid['rows'] as $row) {
            foreach ($row as $cell) {
                if (($cell['date'] ?? '') === $today['date']) {
                    $current = $row;
                    break 2;
                }
            }
        }
        if ($current === [] && $grid['rows'] !== []) {
            $current = $grid['rows'][0];
        }

        return [
            'metric_ids' => [],
            'today' => $today,
            'row' => $current,
            'streak' => $grid['streak'],
            'warning' => $grid['warning'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function emptyProfile(): array
    {
        return [
            'goals' => [],
            'experience' => null,
            'equipment' => [],
            'days_per_week' => null,
            'session_min' => null,
            'preferred_time' => null,
            'units' => 'lb',
            'height' => null,
            'weight' => null,
            'food' => [
                'restrictions' => [],
                'prep_day' => null,
                'protein_mode' => null,
                'protein_target_g' => null,
            ],
            'budget' => ['amount' => null, 'period' => null],
            'wearable' => null,
            'bedtime' => null,
            'wake' => null,
            'morning_messages' => 'on_change',
            'start_date' => null,
            'limits' => [],
            'safety_screen' => null,
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function profileRow(array $row): array
    {
        return [
            'goals' => $this->jsonList($row['goals'] ?? []),
            'experience' => $row['experience'],
            'equipment' => $this->jsonList($row['equipment'] ?? []),
            'days_per_week' => $row['days_per_week'] !== null ? (int) $row['days_per_week'] : null,
            'session_min' => $row['session_min'] !== null ? (int) $row['session_min'] : null,
            'preferred_time' => $row['preferred_time'],
            'units' => $row['units'] ?? 'lb',
            'height' => $row['height'] !== null ? (float) $row['height'] : null,
            'weight' => $row['weight'] !== null ? (float) $row['weight'] : null,
            'food' => [
                'restrictions' => $this->jsonList($row['food_restrictions'] ?? []),
                'prep_day' => $row['prep_day'],
                'protein_mode' => $row['protein_mode'],
                'protein_target_g' => $row['protein_target_g'] !== null ? (float) $row['protein_target_g'] : null,
            ],
            'budget' => [
                'amount' => $row['grocery_budget'] !== null ? (float) $row['grocery_budget'] : null,
                'period' => $row['grocery_period'],
            ],
            'wearable' => $row['wearable'],
            'bedtime' => $row['bedtime'],
            'wake' => $row['wake'],
            'morning_messages' => $row['morning_messages'] ?? 'on_change',
            'start_date' => $row['start_date'],
            'limits' => $this->jsonList($row['limits'] ?? []),
            'safety_screen' => $row['safety_screen'],
        ];
    }

    /**
     * @param array<string, mixed> $current
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function mergeProfile(array $current, array $body): array
    {
        $next = $current;
        if (isset($body['goals'])) {
            $goals = $this->stringList($body['goals'], 2);
            $next['goals'] = $goals;
        }
        if (array_key_exists('experience', $body)) {
            $exp = $body['experience'];
            if ($exp !== null && $exp !== '' && !in_array($exp, ['new', 'returning', 'intermediate'], true)) {
                throw ValidationException::withFields(['experience' => 'experience must be new, returning, or intermediate.']);
            }
            $next['experience'] = $exp === '' ? null : $exp;
        }
        if (isset($body['equipment'])) {
            $next['equipment'] = $this->stringList($body['equipment'], 20);
        }
        if (array_key_exists('days_per_week', $body)) {
            $next['days_per_week'] = $this->optionalInt($body['days_per_week']);
            if ($next['days_per_week'] !== null && ($next['days_per_week'] < 1 || $next['days_per_week'] > 7)) {
                throw ValidationException::withFields(['days_per_week' => 'days_per_week must be 1 to 7.']);
            }
        }
        if (array_key_exists('session_min', $body)) {
            $next['session_min'] = $this->optionalInt($body['session_min']);
            if ($next['session_min'] !== null && ($next['session_min'] < 10 || $next['session_min'] > 180)) {
                throw ValidationException::withFields(['session_min' => 'session_min must be 10 to 180.']);
            }
        }
        if (array_key_exists('preferred_time', $body)) {
            $next['preferred_time'] = $this->optionalText($body['preferred_time'], 32);
        }
        if (isset($body['units'])) {
            if (!in_array($body['units'], ['lb', 'kg'], true)) {
                throw ValidationException::withFields(['units' => 'units must be lb or kg.']);
            }
            $next['units'] = $body['units'];
        }
        foreach (['height', 'weight'] as $numKey) {
            if (array_key_exists($numKey, $body)) {
                $next[$numKey] = $this->optionalNum($body[$numKey]);
            }
        }
        $food = is_array($body['food'] ?? null) ? $body['food'] : $body;
        if (isset($food['restrictions']) || isset($body['food_restrictions'])) {
            $next['food']['restrictions'] = $this->stringList($food['restrictions'] ?? $body['food_restrictions'], 20);
        }
        if (array_key_exists('prep_day', $food) || array_key_exists('prep_day', $body)) {
            $next['food']['prep_day'] = $this->optionalText($food['prep_day'] ?? $body['prep_day'] ?? null, 16);
        }
        if (array_key_exists('protein_mode', $food) || array_key_exists('protein_mode', $body)) {
            $mode = $food['protein_mode'] ?? $body['protein_mode'] ?? null;
            if ($mode !== null && $mode !== '' && !in_array($mode, ['grams', 'simple'], true)) {
                throw ValidationException::withFields(['protein_mode' => 'protein_mode must be grams or simple.']);
            }
            $next['food']['protein_mode'] = $mode === '' ? null : $mode;
        }
        if (array_key_exists('protein_target_g', $food) || array_key_exists('protein_target_g', $body)) {
            $next['food']['protein_target_g'] = $this->optionalNum($food['protein_target_g'] ?? $body['protein_target_g'] ?? null);
        }
        $budget = is_array($body['budget'] ?? null) ? $body['budget'] : [];
        if (array_key_exists('grocery_budget', $body) || array_key_exists('amount', $budget)) {
            $next['budget']['amount'] = $this->optionalNum($budget['amount'] ?? $body['grocery_budget'] ?? null);
        }
        if (array_key_exists('period', $budget) || array_key_exists('grocery_period', $body)) {
            $period = $budget['period'] ?? $body['grocery_period'] ?? null;
            if ($period !== null && $period !== '' && !in_array($period, ['week', 'month'], true)) {
                throw ValidationException::withFields(['grocery_period' => 'period must be week or month.']);
            }
            $next['budget']['period'] = $period === '' ? null : $period;
        }
        foreach (['wearable', 'bedtime', 'wake'] as $textKey) {
            if (array_key_exists($textKey, $body)) {
                $next[$textKey] = $this->optionalText($body[$textKey], 64);
            }
        }
        if (array_key_exists('morning_messages', $body)) {
            if (!in_array($body['morning_messages'], ['daily', 'on_change'], true)) {
                throw ValidationException::withFields(['morning_messages' => 'morning_messages must be daily or on_change.']);
            }
            $next['morning_messages'] = $body['morning_messages'];
        }
        if (array_key_exists('start_date', $body)) {
            $next['start_date'] = $body['start_date'] === null || $body['start_date'] === '' ? null : $this->day((string) $body['start_date']);
        }
        if (isset($body['limits'])) {
            $next['limits'] = $this->stringList($body['limits'], 20);
        }
        if (array_key_exists('safety_screen', $body) || array_key_exists('screen', $body)) {
            $screen = $body['safety_screen'] ?? $body['screen'];
            if ($screen !== null && $screen !== '' && !in_array($screen, ['clear', 'needs_clearance'], true)) {
                throw ValidationException::withFields(['safety_screen' => 'safety_screen must be clear or needs_clearance.']);
            }
            $next['safety_screen'] = $screen === '' ? null : $screen;
        }

        return $next;
    }

    /**
     * @param array<string, mixed> $body
     */
    private function rejectMedical(array $body): void
    {
        foreach (['answers', 'questions', 'screen_answers', 'medical', 'conditions'] as $banned) {
            if (array_key_exists($banned, $body)) {
                throw ValidationException::withFields(['safety_screen' => 'Store only clear or needs_clearance.']);
            }
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function currentCycle(int $userId): ?array
    {
        $row = $this->db->fetchOne(
            'SELECT id, start_date, created_at FROM fitness_cycles WHERE user_id = ? ORDER BY start_date DESC, id DESC LIMIT 1',
            [$userId]
        );

        return $row;
    }

    /**
     * @return array<string, mixed>
     */
    private function requireCycle(int $userId): array
    {
        $cycle = $this->currentCycle($userId);
        if ($cycle === null) {
            throw new NotFoundException('No fitness cycle yet.');
        }

        return $cycle;
    }

    /**
     * @return array<string, mixed>
     */
    private function cycle(int $userId, int $cycleId): array
    {
        $row = $this->db->fetchOne(
            'SELECT id, start_date, created_at FROM fitness_cycles WHERE user_id = ? AND id = ?',
            [$userId, $cycleId]
        );
        if ($row === null) {
            throw new NotFoundException('Cycle not found.');
        }

        return $row;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function insertDay(int $cycleId, array $row): void
    {
        $day = (int) ($row['day'] ?? 0);
        if ($day < 1 || $day > 30) {
            throw ValidationException::withFields(['day' => 'Day must be 1 to 30.']);
        }
        $type = (string) ($row['session_type'] ?? '');
        if (!in_array($type, self::SESSION_TYPES, true)) {
            throw ValidationException::withFields(['session_type' => 'Unknown session type.']);
        }
        $session = trim((string) ($row['session_text'] ?? $row['session'] ?? ''));
        if ($session === '') {
            throw ValidationException::withFields(['session_text' => 'session_text is required.']);
        }
        $floor = trim((string) ($row['floor_text'] ?? $row['floor'] ?? '10 minute walk'));
        if ($floor === '') {
            $floor = '10 minute walk';
        }
        $focus = trim((string) ($row['focus_text'] ?? $row['focus'] ?? ''));
        $this->db->execute(
            'INSERT INTO fitness_program_days (cycle_id, day, session_type, session_text, floor_text, focus_text)
             VALUES (?, ?, ?, ?, ?, ?)',
            [$cycleId, $day, $type, $session, $floor, $focus]
        );
    }

    /**
     * @param array<string, mixed> $detail
     */
    private function appendChange(int $cycleId, string $reason, array $detail): void
    {
        $this->db->execute(
            'INSERT INTO fitness_program_changes (cycle_id, changed_on, reason, detail) VALUES (?, ?, ?, ?::jsonb)',
            [$cycleId, $this->clock->today(), $reason, json_encode($detail, JSON_THROW_ON_ERROR)]
        );
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function dayPlan(array $row): array
    {
        return [
            'day' => (int) $row['day'],
            'session_type' => (string) $row['session_type'],
            'session_text' => (string) $row['session_text'],
            'floor_text' => (string) $row['floor_text'],
            'focus_text' => (string) $row['focus_text'],
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function changeRow(array $row): array
    {
        $detail = $row['detail'];
        if (is_string($detail)) {
            $detail = json_decode($detail, true) ?: [];
        }

        return [
            'id' => (int) $row['id'],
            'changed_on' => (string) $row['changed_on'],
            'reason' => (string) $row['reason'],
            'detail' => $detail,
            'created_at' => (string) $row['created_at'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function emptyLog(string $day): array
    {
        return [
            'date' => $day,
            'challenge_day' => null,
            'square' => 'blank',
            'move' => 'unknown',
            'fuel' => 'unknown',
            'recover' => 'unknown',
            'session_type' => null,
            'session_done' => null,
            'floor_day' => null,
            'top_set' => null,
            'zone2_min' => null,
            'mobility_min' => null,
            'bedtime_hit' => null,
            'protein_g' => null,
            'steps' => null,
            'sleep_hours' => null,
            'readiness_1to5' => null,
            'recovery_pct' => null,
            'hrv_ms' => null,
            'rhr_bpm' => null,
            'weight' => null,
            'notes' => null,
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function logRow(array $row): array
    {
        $prov = $row['provenance'] ?? [];
        if (is_string($prov)) {
            $prov = json_decode($prov, true) ?: [];
        }

        return [
            'date' => (string) $row['day'],
            'cycle_id' => $row['cycle_id'] !== null ? (int) $row['cycle_id'] : null,
            'challenge_day' => $row['challenge_day'] !== null ? (int) $row['challenge_day'] : null,
            'square' => (string) $row['square'],
            'move' => (string) $row['move'],
            'fuel' => (string) $row['fuel'],
            'recover' => (string) $row['recover'],
            'session_type' => $row['session_type'],
            'session_done' => $row['session_done'],
            'floor_day' => $row['floor_day'],
            'top_set' => $row['top_set'],
            'zone2_min' => $row['zone2_min'] !== null ? (float) $row['zone2_min'] : null,
            'mobility_min' => $row['mobility_min'] !== null ? (float) $row['mobility_min'] : null,
            'bedtime_hit' => $row['bedtime_hit'],
            'protein_g' => null,
            'steps' => null,
            'sleep_hours' => null,
            'readiness_1to5' => $row['readiness_1to5'] !== null ? (int) $row['readiness_1to5'] : null,
            'recovery_pct' => $row['recovery_pct'] !== null ? (float) $row['recovery_pct'] : null,
            'hrv_ms' => null,
            'rhr_bpm' => null,
            'weight' => null,
            'notes' => $row['notes'],
            'provenance' => $prov,
        ];
    }

    /**
     * @param array<string, mixed> $fields
     * @param array<string, string> $provenance
     */
    private function upsertLog(int $userId, string $day, array $fields, array $provenance): void
    {
        foreach (['move', 'fuel', 'recover'] as $key) {
            $val = $fields[$key] ?? 'unknown';
            if (!in_array($val, FitnessRules::YESNO, true)) {
                throw ValidationException::withFields([$key => $key . ' must be yes, no, or unknown.']);
            }
            $fields[$key] = $val;
        }
        $this->db->execute(
            'INSERT INTO fitness_days (
                user_id, day, cycle_id, challenge_day, square, move, fuel, recover, session_type, session_done,
                floor_day, top_set, zone2_min, mobility_min, bedtime_hit,
                readiness_1to5, recovery_pct, notes, provenance, updated_at
             ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?::jsonb, ?)
             ON CONFLICT (user_id, day) DO UPDATE SET
                cycle_id = EXCLUDED.cycle_id, challenge_day = EXCLUDED.challenge_day, square = EXCLUDED.square,
                move = EXCLUDED.move, fuel = EXCLUDED.fuel, recover = EXCLUDED.recover,
                session_type = EXCLUDED.session_type, session_done = EXCLUDED.session_done, floor_day = EXCLUDED.floor_day,
                top_set = EXCLUDED.top_set, zone2_min = EXCLUDED.zone2_min, mobility_min = EXCLUDED.mobility_min,
                bedtime_hit = EXCLUDED.bedtime_hit, readiness_1to5 = EXCLUDED.readiness_1to5,
                recovery_pct = EXCLUDED.recovery_pct, notes = EXCLUDED.notes, provenance = EXCLUDED.provenance,
                updated_at = EXCLUDED.updated_at',
            [
                $userId,
                $day,
                $fields['cycle_id'] ?? null,
                $fields['challenge_day'] ?? null,
                $fields['square'],
                $fields['move'],
                $fields['fuel'],
                $fields['recover'],
                $this->optionalText($fields['session_type'] ?? null, 16),
                $this->yesNo($fields['session_done'] ?? null),
                $this->yesNo($fields['floor_day'] ?? null),
                $this->optionalText($fields['top_set'] ?? null, 200),
                $this->nonNegative($fields['zone2_min'] ?? null, 'zone2_min'),
                $this->nonNegative($fields['mobility_min'] ?? null, 'mobility_min'),
                $this->yesNo($fields['bedtime_hit'] ?? null),
                $this->boundedInt($fields['readiness_1to5'] ?? null, 'readiness_1to5', 1, 5),
                $this->boundedNum($fields['recovery_pct'] ?? null, 'recovery_pct', 0, 100),
                $this->optionalText($fields['notes'] ?? null, 2000),
                json_encode($provenance, JSON_THROW_ON_ERROR),
                $this->now(),
            ]
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function logged(int $userId, string $day): array
    {
        $row = $this->db->fetchOne('SELECT * FROM fitness_days WHERE user_id = ? AND day = ?', [$userId, $day]);
        if ($row === null) {
            throw new NotFoundException('Day not found.');
        }

        $units = (string) $this->profile($userId)['profile']['units'];

        return $this->overlayHealth($userId, $this->logRow($row), $units);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function healthDaily(int $userId, string $day): ?array
    {
        return $this->db->fetchOne(
            'SELECT day, sleep_minutes, hrv_ms, resting_hr, steps, readiness_score, weight_kg, extras,
                    steps_authority, sleep_authority, hrv_authority, resting_authority, weight_authority
             FROM health_daily WHERE user_id = ? AND day = ?',
            [$userId, $day]
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function workoutsOn(int $userId, string $day): array
    {
        $noon = new \DateTimeImmutable($day . ' 12:00:00', $this->clock->timezone());
        $fallback = (int) ($noon->getOffset() / 60);

        return SameWorkout::once($this->db->fetchAll(
            'SELECT id, title, minutes, sport, started_at, ended_at, authority FROM health_workouts
             WHERE user_id = ? AND superseded_by IS NULL AND hidden_at IS NULL
               AND (started_at + (COALESCE(zone_offset_minutes, ?) * INTERVAL \'1 minute\'))::date = ?::date
             ORDER BY started_at',
            [$userId, $fallback, $day]
        ));
    }

    /**
     * @param array<string, mixed>|null $day1
     * @param array<string, mixed>|null $day29
     * @return array<string, mixed>|null
     */
    private function compare(?array $day1, ?array $day29): ?array
    {
        if ($day1 === null || $day29 === null) {
            return null;
        }
        $keys = ['pushups', 'sit_to_stand', 'plank_sec', 'mile_avg_hr', 'lift_load', 'lift_reps'];
        $out = [];
        foreach ($keys as $key) {
            $a = $day1[$key] ?? null;
            $b = $day29[$key] ?? null;
            $out[$key] = [
                'day1' => $a,
                'day29' => $b,
                'delta' => is_numeric($a) && is_numeric($b) ? (float) $b - (float) $a : null,
            ];
        }
        $out['mile_time'] = ['day1' => $day1['mile_time'] ?? null, 'day29' => $day29['mile_time'] ?? null];
        $out['pushup_version'] = ['day1' => $day1['pushup_version'] ?? null, 'day29' => $day29['pushup_version'] ?? null];

        return $out;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function benchmarkRow(array $row): array
    {
        return [
            'date' => $row['taken_on'],
            'pushups' => $row['pushups'] !== null ? (int) $row['pushups'] : null,
            'pushup_version' => $row['pushup_version'],
            'sit_to_stand' => $row['sit_to_stand'] !== null ? (int) $row['sit_to_stand'] : null,
            'plank_sec' => $row['plank_sec'] !== null ? (int) $row['plank_sec'] : null,
            'mile_time' => $row['mile_time'],
            'mile_avg_hr' => $row['mile_avg_hr'] !== null ? (int) $row['mile_avg_hr'] : null,
            'lift' => $row['lift_name'] === null ? null : [
                'name' => $row['lift_name'],
                'load' => $row['lift_load'] !== null ? (float) $row['lift_load'] : null,
                'reps' => $row['lift_reps'] !== null ? (int) $row['lift_reps'] : null,
            ],
            'lift_name' => $row['lift_name'],
            'lift_load' => $row['lift_load'] !== null ? (float) $row['lift_load'] : null,
            'lift_reps' => $row['lift_reps'] !== null ? (int) $row['lift_reps'] : null,
        ];
    }

    /**
     * @param list<array<string, mixed>> $health
     * @return list<array{day: string, value: float}>
     */
    private function healthSeries(array $health, string $key, bool $sleepHours = false): array
    {
        $out = [];
        foreach ($health as $row) {
            if ($row[$key] === null) {
                continue;
            }
            $value = (float) $row[$key];
            if ($sleepHours) {
                $value = round($value / 60, 2);
            }
            $out[] = ['day' => (string) $row['day'], 'value' => $value];
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $fields
     * @param list<string> $supplied
     */
    private function writeHealthFields(int $userId, string $day, array $fields, array $supplied, string $units): void
    {
        $canonical = new HealthCanonical($this->db, $this->clock);
        $map = [
            'steps' => ['steps', 'count', 1.0],
            'sleep_hours' => ['sleep', 'min', 60.0],
            'hrv_ms' => ['hrv', 'ms', 1.0],
            'rhr_bpm' => ['resting_hr', 'bpm', 1.0],
            'protein_g' => ['protein_g', 'g', 1.0],
            'weight' => ['body', 'lb', $units === 'kg' ? HealthCanonical::LB_PER_KG : 1.0],
        ];
        foreach ($map as $field => [$metric, $unit, $scale]) {
            if (!in_array($field, $supplied, true) || $fields[$field] === null || $fields[$field] === '') {
                continue;
            }
            $value = match ($field) {
                'sleep_hours' => $this->boundedNum($fields[$field], $field, 0, 24),
                'rhr_bpm' => $this->boundedNum($fields[$field], $field, 20, 230),
                default => $this->nonNegative($fields[$field], $field),
            };
            if ($value === null) {
                continue;
            }
            $canonical->put($userId, $metric, $day, $value * $scale, $unit);
        }
    }

    /**
     * @param array<string, mixed> $log
     * @return array<string, mixed>
     */
    private function overlayHealth(int $userId, array $log, string $units): array
    {
        $day = (string) $log['date'];
        $canonical = new HealthCanonical($this->db, $this->clock);
        $won = [];
        foreach (self::HEALTH_FIELDS as $field => $metric) {
            $won[$field] = $canonical->winner($userId, $metric, $day);
        }
        $value = static fn (string $field): ?float => $won[$field] === null ? null : (float) $won[$field]['value'];
        $steps = $value('steps');
        $sleep = $value('sleep_hours');
        $hrv = $value('hrv_ms');
        $rhr = $value('rhr_bpm');
        $body = $won['weight'];
        $protein = $value('protein_g');
        $health = $this->healthDaily($userId, $day);
        if ($steps === null && $health !== null && $health['steps'] !== null) {
            $steps = (float) $health['steps'];
        }
        if ($sleep === null && $health !== null && $health['sleep_minutes'] !== null) {
            $sleep = (float) $health['sleep_minutes'];
        }
        if ($hrv === null && $health !== null && $health['hrv_ms'] !== null) {
            $hrv = (float) $health['hrv_ms'];
        }
        if ($rhr === null && $health !== null && $health['resting_hr'] !== null) {
            $rhr = (float) $health['resting_hr'];
        }
        $log['steps'] = $steps;
        $log['sleep_hours'] = $sleep !== null ? round($sleep / 60, 2) : null;
        $log['hrv_ms'] = $hrv;
        $log['rhr_bpm'] = $rhr;
        $provenance = is_array($log['provenance'] ?? null) ? $log['provenance'] : [];
        if ($steps !== null && !isset($provenance['steps'])) {
            $provenance['steps'] = 'health_daily.steps';
        }
        if ($sleep !== null && !isset($provenance['sleep_hours'])) {
            $provenance['sleep_hours'] = 'health_daily.sleep_minutes';
        }
        if ($hrv !== null && !isset($provenance['hrv_ms'])) {
            $provenance['hrv_ms'] = 'health_daily.hrv_ms';
        }
        if ($rhr !== null && !isset($provenance['rhr_bpm'])) {
            $provenance['rhr_bpm'] = 'health_daily.resting_hr';
        }
        if ($body !== null) {
            $lb = (float) $body['value'];
            if (strtolower((string) $body['unit']) === 'kg') {
                $lb *= HealthCanonical::LB_PER_KG;
            }
            $log['weight'] = $units === 'kg' ? round($lb / HealthCanonical::LB_PER_KG, 2) : round($lb, 1);
        } elseif ($health !== null && $health['weight_kg'] !== null) {
            $kg = (float) $health['weight_kg'];
            $log['weight'] = $units === 'kg' ? round($kg, 2) : round($kg * HealthCanonical::LB_PER_KG, 1);
        } else {
            $log['weight'] = null;
        }
        if ($protein === null && $health !== null) {
            $extras = is_string($health['extras'] ?? null) ? json_decode((string) $health['extras'], true) : ($health['extras'] ?? []);
            $protein = is_array($extras) && isset($extras['protein_g']) && is_numeric($extras['protein_g'])
                ? (float) $extras['protein_g']
                : null;
        }
        $log['protein_g'] = $protein;
        if ($log['weight'] !== null && !isset($provenance['weight'])) {
            $provenance['weight'] = $units === 'kg' ? 'health_daily.weight_kg' : 'health_daily.weight_kg as lb';
        }
        if ($protein !== null && !isset($provenance['protein_g'])) {
            $provenance['protein_g'] = 'health_daily.extras.protein_g';
        }
        $log['provenance'] = $provenance;
        $log['sources'] = [];
        foreach (array_keys(self::HEALTH_FIELDS) as $field) {
            $name = $log[$field] === null ? null : HealthSources::name(
                $won[$field]['authority'] ?? ($health[self::DAILY_AUTHORITY[$field] ?? ''] ?? null),
                $won[$field]['origin_pkg'] ?? null
            );
            if ($name !== null) {
                $log['sources'][$field] = $name;
            }
        }

        return $log;
    }

    /**
     * The apps behind the last 28 days of each average, the most used first.
     *
     * @return array<string, list<string>>
     */
    private function trendSources(int $userId, string $today): array
    {
        $names = array_flip(self::HEALTH_FIELDS);
        $marks = implode(',', array_fill(0, count($names), '?'));
        $rows = $this->db->fetchAll(
            "SELECT metric, authority, origin_pkg, COUNT(*) AS n FROM health_points
             WHERE user_id = ? AND metric IN ({$marks}) AND day > ?::date - 28 AND day <= ? AND value IS NOT NULL AND hidden_at IS NULL
             GROUP BY metric, authority, origin_pkg ORDER BY n DESC, origin_pkg",
            [$userId, ...array_keys($names), $today, $today]
        );
        $out = [];
        foreach ($rows as $row) {
            $name = HealthSources::name((string) $row['authority'], $row['origin_pkg']);
            if ($name !== null) {
                $out[$names[(string) $row['metric']]][$name] = true;
            }
        }

        return array_map('array_keys', $out);
    }

    /**
     * @return array<string, mixed>
     */
    private function flag(int $userId, int $id): array
    {
        $row = $this->db->fetchOne(
            'SELECT id, day, slot, topic, status, gist, created_at FROM fitness_flags WHERE user_id = ? AND id = ?',
            [$userId, $id]
        );
        if ($row === null) {
            throw new NotFoundException('Flag not found.');
        }

        return $row;
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function range(string $from, string $to): array
    {
        $today = $this->clock->today();
        if ($from === '') {
            $from = (new \DateTimeImmutable($today))->modify('-29 days')->format('Y-m-d');
        }
        if ($to === '') {
            $to = $today;
        }

        return [$this->day($from), $this->day($to)];
    }

    private function day(string $day): string
    {
        $dt = \DateTimeImmutable::createFromFormat('Y-m-d', $day);
        if ($dt === false || $dt->format('Y-m-d') !== $day) {
            throw ValidationException::withFields(['date' => 'Use YYYY-MM-DD.']);
        }

        return $day;
    }

    private function optionalDay(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return $this->day((string) $value);
    }

    private function optionalInt(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_numeric($value) || (float) $value != (int) $value) {
            throw ValidationException::withFields(['number' => 'Expected a whole number.']);
        }

        return (int) $value;
    }

    private function boundedInt(mixed $value, string $field, int $min, int $max): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_numeric($value) || (float) $value != (int) $value) {
            throw ValidationException::withFields([$field => $field . ' must be a whole number.']);
        }
        $n = (int) $value;
        if ($n < $min || $n > $max) {
            throw ValidationException::withFields([$field => $field . ' must be ' . $min . ' to ' . $max . '.']);
        }

        return $n;
    }

    private function boundedNum(mixed $value, string $field, float $min, float $max): ?float
    {
        $n = $this->optionalNum($value);
        if ($n !== null && ($n < $min || $n > $max)) {
            throw ValidationException::withFields([$field => $field . ' must be ' . $min . ' to ' . $max . '.']);
        }

        return $n;
    }

    private function sameLogValue(mixed $stored, mixed $incoming): bool
    {
        if (($stored === null || $stored === '') && ($incoming === null || $incoming === '')) {
            return true;
        }
        if (is_numeric($stored) && is_numeric($incoming)) {
            return (float) $stored === (float) $incoming;
        }

        return (string) $stored === (string) $incoming;
    }

    private function workoutId(string $workoutId): string
    {
        $workoutId = trim($workoutId);
        if ($workoutId === '') {
            throw ValidationException::withFields(['workout_id' => 'workout_id is required.']);
        }
        if (mb_strlen($workoutId) > 80) {
            throw ValidationException::withFields(['workout_id' => 'workout_id must be 80 characters or fewer.']);
        }

        return $workoutId;
    }

    private function optionalNum(mixed $value): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_numeric($value)) {
            throw ValidationException::withFields(['number' => 'Expected a number.']);
        }

        return (float) $value;
    }

    private function nonNegative(mixed $value, string $field): ?float
    {
        $n = $this->optionalNum($value);
        if ($n !== null && $n < 0) {
            throw ValidationException::withFields([$field => $field . ' cannot be negative.']);
        }

        return $n;
    }

    private function optionalText(mixed $value, int $max): ?string
    {
        if ($value === null) {
            return null;
        }
        $text = trim((string) $value);
        if ($text === '') {
            return null;
        }

        return mb_substr($text, 0, $max);
    }

    private function yesNo(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (!in_array($value, FitnessRules::YESNO, true)) {
            throw ValidationException::withFields(['yesno' => 'Use yes, no, or unknown.']);
        }

        return (string) $value;
    }

    /**
     * @return list<string>
     */
    private function jsonList(mixed $value): array
    {
        if (is_string($value)) {
            $value = json_decode($value, true);
        }
        if (!is_array($value)) {
            return [];
        }
        $out = [];
        foreach ($value as $item) {
            $out[] = (string) $item;
        }

        return $out;
    }

    /**
     * @return list<string>
     */
    private function stringList(mixed $value, int $max): array
    {
        if (is_string($value)) {
            $value = array_map('trim', explode(',', $value));
        }
        if (!is_array($value)) {
            throw ValidationException::withFields(['list' => 'Expected a list.']);
        }
        $out = [];
        foreach ($value as $item) {
            $text = trim((string) $item);
            if ($text === '') {
                continue;
            }
            $out[] = mb_substr($text, 0, 80);
            if (count($out) >= $max) {
                break;
            }
        }

        return $out;
    }

    private function now(): string
    {
        return $this->clock->now()->format('Y-m-d H:i:s');
    }
}
