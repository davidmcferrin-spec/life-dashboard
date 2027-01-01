<?php

declare(strict_types=1);

namespace Dashboard\Tests\Integration;

use Dashboard\Health\HealthDays;
use Dashboard\Health\HealthDisplay;
use Dashboard\Health\HealthHide;
use Dashboard\Health\HealthHistory;
use Dashboard\Health\HealthIngest;
use Dashboard\Health\HealthReadings;
use Dashboard\Health\HealthService;
use Dashboard\Health\HealthSummary;
use Dashboard\Support\Clock;
use Dashboard\Support\ValidationException;
use Dashboard\Tracking\Services;

final class HealthBatch2Test extends PgsqlTestCase
{
    private int $user;

    private Clock $clock;

    protected function setUp(): void
    {
        parent::setUp();
        $this->migrate();
        $this->db->execute(
            'INSERT INTO users (username, email, password_hash) VALUES (?, ?, ?)',
            ['jim', 'jim@x', 'h']
        );
        $this->user = (int) $this->db->lastInsertId();
        $this->clock = new Clock('America/Chicago', new \DateTimeImmutable('2026-12-31 18:00:00', new \DateTimeZone('UTC')));
    }

    public function testSyncedBloodPressureShowsInTheLog(): void
    {
        $ingest = new HealthIngest($this->db, $this->clock);
        $ingest->ingest($this->user, [
            'source' => 'health_connect',
            'records' => [[
                'type' => 'blood_pressure',
                'id' => 'bp-hc-28',
                'start' => '2026-12-28T08:00:00-06:00',
                'systolic' => 128,
                'diastolic' => 82,
                'origin_pkg' => 'com.samsung.health',
            ]],
        ]);
        $log = (new Services($this->db, $this->clock))->healthLog;
        $listed = $log->listBloodPressure($this->user, '2026-12-28', '2026-12-31');
        self::assertCount(1, $listed['readings']);
        self::assertSame(128, $listed['readings'][0]['systolic']);
        self::assertSame('health_connect', $listed['readings'][0]['source']);
        self::assertSame('com.samsung.health', $listed['readings'][0]['origin_pkg']);
        $metrics = (new HealthService($this->db, $this->clock))->metrics($this->user, 'bp_sys', '2026-12-28', '2026-12-28');
        self::assertSame(128.0, $metrics['points'][0]['value']);
    }

    public function testHealthListsPageWithACursor(): void
    {
        $health = new HealthService($this->db, $this->clock);
        for ($i = 1; $i <= 3; $i++) {
            $health->logBody($this->user, ['weight_lb' => 180 + $i, 'day' => sprintf('2026-12-%02d', 20 + $i)]);
        }
        $first = $health->metrics($this->user, 'body', '2026-12-01', '2026-12-31', 2);
        self::assertCount(2, $first['points']);
        self::assertSame('2', $first['next_cursor']);
        $second = $health->metrics($this->user, 'body', '2026-12-01', '2026-12-31', 2, null, $first['next_cursor']);
        self::assertCount(1, $second['points']);
        self::assertNull($second['next_cursor']);
        $health->logWorkout($this->user, ['title' => 'Walk', 'minutes' => 20, 'day' => '2026-12-21']);
        $health->logWorkout($this->user, ['title' => 'Ride', 'minutes' => 30, 'day' => '2026-12-22']);
        $page = $health->workouts($this->user, '2026-12-01', '2026-12-31', false, 1);
        self::assertCount(1, $page['workouts']);
        self::assertSame('1', $page['next_cursor']);
        $summary = (new \Dashboard\Health\HealthSummary($this->db, $this->clock))->summary($this->user, 30, 1);
        self::assertCount(1, $summary['exercise']);
        self::assertSame('1', $summary['exercise_next_cursor']);
    }

    public function testARevisedReadingKeepsThePriorValue(): void
    {
        $ingest = new HealthIngest($this->db, $this->clock);
        $body = [
            'source' => 'health_connect',
            'records' => [[
                'type' => 'oxygen_saturation',
                'id' => 'spo2-30',
                'start' => '2026-12-30T07:00:00-06:00',
                'percent' => 95,
            ]],
        ];
        $ingest->ingest($this->user, $body);
        $body['records'][0]['percent'] = 89;
        $ingest->ingest($this->user, $body);
        $row = $this->db->fetchOne(
            'SELECT value, previous_value, revised_at FROM health_samples WHERE user_id = ? AND kind = ?',
            [$this->user, 'oxygen_sat']
        );
        self::assertSame(89.0, (float) $row['value']);
        self::assertSame(95.0, (float) $row['previous_value']);
        self::assertNotNull($row['revised_at']);
        $point = $this->db->fetchOne(
            'SELECT value, previous_value, revised_at FROM health_points WHERE user_id = ? AND metric = ? AND day = ?',
            [$this->user, 'oxygen_sat', '2026-12-30']
        );
        self::assertSame(89.0, (float) $point['value']);
        self::assertSame(95.0, (float) $point['previous_value']);
        self::assertNotNull($point['revised_at']);
    }

    public function testPreferredOriginWinsTheDailyValue(): void
    {
        $ingest = new HealthIngest($this->db, $this->clock);
        $ingest->ingest($this->user, [
            'source' => 'health_connect',
            'records' => [[
                'type' => 'weight',
                'id' => 'watch',
                'start' => '2026-12-18T07:00:00-06:00',
                'kg' => 90,
                'origin_pkg' => 'com.samsung.health',
            ], [
                'type' => 'weight',
                'id' => 'scale',
                'start' => '2026-12-18T07:05:00-06:00',
                'kg' => 80,
                'origin_pkg' => 'com.renpho.health',
            ]],
        ]);
        (new HealthDisplay($this->db))->save($this->user, ['preferred_body' => 'com.renpho.health']);
        $ingest->reroll($this->user, ['2026-12-18']);
        $lb = (float) $this->db->fetchScalar(
            'SELECT value FROM health_points WHERE user_id = ? AND metric = ? AND day = ? ORDER BY id DESC LIMIT 1',
            [$this->user, 'body', '2026-12-18']
        );
        self::assertEqualsWithDelta(80 * 2.2046226218, $lb, 0.05);
        $origin = $this->db->fetchScalar(
            'SELECT origin_pkg FROM health_samples WHERE user_id = ? AND external_id = ?',
            [$this->user, 'scale']
        );
        self::assertSame('com.renpho.health', $origin);
    }

    public function testHideAndRestoreLeaveTheRowInPlace(): void
    {
        $ingest = new HealthIngest($this->db, $this->clock);
        $ingest->ingest($this->user, [
            'source' => 'health_connect',
            'records' => [[
                'type' => 'weight',
                'id' => 'fit-bad',
                'start' => '2026-12-18T08:00:00-06:00',
                'kg' => 129.4,
                'origin_pkg' => 'com.google.android.apps.fitness',
            ]],
        ]);
        $hide = new HealthHide($this->db, $this->clock, $ingest);
        $hidden = $hide->hide($this->user, [
            'kind' => 'weight',
            'day' => '2026-12-18',
            'origin_pkg' => 'com.google.android.apps.fitness',
            'reason' => 'Bad Google Fit reading',
        ]);
        self::assertTrue($hidden['readings'][0]['hidden']);
        self::assertSame(1, (int) $this->db->fetchScalar('SELECT COUNT(*) FROM health_samples WHERE user_id = ? AND kind = ?', [$this->user, 'weight']));
        self::assertNull($this->db->fetchScalar(
            'SELECT value FROM health_points WHERE user_id = ? AND metric = ? AND day = ? AND hidden_at IS NULL',
            [$this->user, 'body', '2026-12-18']
        ));
        $hide->restore($this->user, ['id' => $hidden['readings'][0]['id']]);
        self::assertNotNull($this->db->fetchScalar(
            'SELECT value FROM health_points WHERE user_id = ? AND metric = ? AND day = ?',
            [$this->user, 'body', '2026-12-18']
        ));
        $hide->hide($this->user, ['id' => $hidden['readings'][0]['id']]);
        $ingest->ingest($this->user, [
            'source' => 'health_connect',
            'replace' => [['kind' => 'weight', 'start' => '2026-12-18T00:00:00-06:00', 'end' => '2026-12-19T00:00:00-06:00']],
            'records' => [],
        ]);
        self::assertSame(1, (int) $this->db->fetchScalar('SELECT COUNT(*) FROM health_samples WHERE user_id = ? AND hidden_at IS NOT NULL', [$this->user]));
    }

    public function testAManualWorkoutFeedsExerciseMinutes(): void
    {
        $health = new HealthService($this->db, $this->clock);
        $logged = $health->logWorkout($this->user, [
            'title' => 'Evening walk',
            'minutes' => 40,
            'day' => '2026-12-29',
            'start' => '2026-12-29T18:00:00-06:00',
            'end' => '2026-12-29T18:40:00-06:00',
            'type' => 'walking',
            'distance_m' => 3200,
            'calories' => 180,
            'notes' => 'Around the block',
            'origin_pkg' => 'manual',
        ]);
        self::assertSame('walking', $logged['workout']['sport'] ?? $logged['workout']['type'] ?? 'walking');
        $exercise = (float) $this->db->fetchScalar(
            'SELECT extras->>\'exercise_min\' FROM health_daily WHERE user_id = ? AND day = ?',
            [$this->user, '2026-12-29']
        );
        self::assertSame(40.0, $exercise);
        $again = $health->logWorkout($this->user, [
            'title' => 'Evening walk',
            'minutes' => 40,
            'start' => '2026-12-29T18:00:00-06:00',
            'end' => '2026-12-29T18:40:00-06:00',
            'external_id' => 'walk-29',
        ]);
        $health->logWorkout($this->user, [
            'title' => 'Evening walk',
            'minutes' => 42,
            'start' => '2026-12-29T18:00:00-06:00',
            'end' => '2026-12-29T18:42:00-06:00',
            'external_id' => 'walk-29',
        ]);
        self::assertSame(2, (int) $this->db->fetchScalar('SELECT COUNT(*) FROM health_workouts WHERE user_id = ?', [$this->user]));
        self::assertNotSame($again['workout']['id'], 0);
    }

    public function testBulkImportDedupesBySourceAndId(): void
    {
        $ingest = new HealthIngest($this->db, $this->clock);
        $batch = [
            'source' => 'withings',
            'import' => true,
            'records' => [[
                'type' => 'weight',
                'id' => 'w-1',
                'start' => '2026-12-20T07:00:00-06:00',
                'kg' => 81,
                'origin_pkg' => 'com.withings.wiscale2',
            ]],
        ];
        $ingest->ingest($this->user, $batch);
        $batch['records'][0]['kg'] = 81.4;
        $ingest->ingest($this->user, $batch);
        self::assertSame(1, (int) $this->db->fetchScalar('SELECT COUNT(*) FROM health_samples WHERE user_id = ? AND kind = ?', [$this->user, 'weight']));
        $health = new HealthService($this->db, $this->clock);
        $health->logBody($this->user, [
            'weight_lb' => 180,
            'day' => '2026-12-21',
            'source' => 'withings',
            'origin_pkg' => 'com.withings.wiscale2',
        ]);
        $point = $this->db->fetchOne(
            'SELECT authority, origin_pkg FROM health_points WHERE user_id = ? AND metric = ? AND day = ?',
            [$this->user, 'body', '2026-12-21']
        );
        self::assertSame('other', $point['authority']);
        self::assertSame('com.withings.wiscale2', $point['origin_pkg']);
    }

    public function testGlucoseKeepsItsContext(): void
    {
        $readings = new HealthReadings($this->db, $this->clock, new HealthIngest($this->db, $this->clock));
        $saved = $readings->logGlucose($this->user, [
            'mg_dl' => 92,
            'context' => 'fasting',
            'taken_at' => '2026-12-30T07:10:00-06:00',
        ]);
        self::assertSame('fasting', $saved['reading']['context']);
        $listed = $readings->listGlucose($this->user, '2026-12-30', '2026-12-30', null, null, null, false);
        self::assertSame('fasting', $listed['readings'][0]['context']);
        $ingest = new HealthIngest($this->db, $this->clock);
        $ingest->ingest($this->user, [
            'source' => 'health_connect',
            'records' => [[
                'type' => 'blood_glucose',
                'id' => 'gl-post',
                'start' => '2026-12-30T13:00:00-06:00',
                'mg_dl' => 130,
                'relation' => 'after_meal',
            ]],
        ]);
        $detail = $this->db->fetchScalar(
            'SELECT detail FROM health_samples WHERE user_id = ? AND external_id = ?',
            [$this->user, 'gl-post']
        );
        $decoded = is_string($detail) ? json_decode($detail, true) : $detail;
        self::assertSame('post_meal', $decoded['context']);
    }

    public function testSnoreAndApneaAreStoredPerNightAndShowInHistory(): void
    {
        $readings = new HealthReadings($this->db, $this->clock, new HealthIngest($this->db, $this->clock));
        $night = $readings->logSleepNight($this->user, [
            'day' => '2026-12-30',
            'snore_min' => 22,
            'apnea_ahi' => 6.5,
            'origin_pkg' => 'com.samsung.health',
        ]);
        self::assertSame(22.0, $night['night']['snore_min']);
        self::assertSame(6.5, $night['night']['apnea_ahi']);
        $history = (new HealthHistory($this->db, $this->clock))->read($this->user, 'snore_min', 30);
        self::assertSame('Snoring', $history['label']);
        self::assertNotSame([], $history['points']);
        $metrics = array_column($history['metrics'], 'metric');
        self::assertContains('snore_min', $metrics);
        self::assertContains('apnea_ahi', $metrics);
    }

    public function testManualSamplesWinEachRolledMetric(): void
    {
        $ingest = new HealthIngest($this->db, $this->clock);
        $readings = new HealthReadings($this->db, $this->clock, $ingest);
        $display = new HealthDisplay($this->db);
        $cases = [
            ['metric' => 'glucose', 'prefer' => 'preferred_glucose', 'device' => [
                'type' => 'blood_glucose', 'id' => 'g-dev', 'start' => '2026-12-18T08:00:00-06:00', 'mg_dl' => 140, 'origin_pkg' => 'com.other.meter',
            ], 'manual' => function () use ($readings): void {
                $readings->logGlucose($this->user, ['mg_dl' => 92, 'context' => 'fasting', 'taken_at' => '2026-12-18T07:10:00-06:00']);
            }, 'want' => 92.0],
            ['metric' => 'oxygen_sat', 'prefer' => 'preferred_oxygen_sat', 'device' => [
                'type' => 'oxygen_saturation', 'id' => 'o-dev', 'start' => '2026-12-18T08:00:00-06:00', 'percent' => 91, 'origin_pkg' => 'com.other.meter',
            ], 'manual' => function (): void {
                $this->storeManual('oxygen_sat', '2026-12-18 13:10:00', 98);
            }, 'want' => 98.0],
            ['metric' => 'body_fat', 'prefer' => 'preferred_body_fat', 'device' => [
                'type' => 'body_fat', 'id' => 'f-dev', 'start' => '2026-12-18T08:00:00-06:00', 'percent' => 30, 'origin_pkg' => 'com.other.scale',
            ], 'manual' => function (): void {
                $this->storeManual('body_fat', '2026-12-18 13:10:00', 18);
            }, 'want' => 18.0],
            ['metric' => 'body', 'prefer' => 'preferred_body', 'device' => [
                'type' => 'weight', 'id' => 'w-dev', 'start' => '2026-12-18T08:00:00-06:00', 'kg' => 90, 'origin_pkg' => 'com.other.scale',
            ], 'manual' => function (): void {
                $this->storeManual('weight', '2026-12-18 13:10:00', 80);
            }, 'want' => 80 * 2.2046226218],
            ['metric' => 'bp_sys', 'prefer' => 'preferred_bp', 'device' => [
                'type' => 'blood_pressure', 'id' => 'b-dev', 'start' => '2026-12-18T08:00:00-06:00', 'systolic' => 150, 'diastolic' => 95, 'origin_pkg' => 'com.other.cuff',
            ], 'manual' => function (): void {
                (new Services($this->db, $this->clock))->healthLog->logBloodPressure($this->user, [
                    'systolic' => 118,
                    'diastolic' => 76,
                    'taken_at' => '2026-12-18T07:10:00-06:00',
                ]);
            }, 'want' => 118.0],
            ['metric' => 'snore_min', 'prefer' => null, 'device' => [
                'type' => 'snore', 'id' => 's-dev', 'start' => '2026-12-17T22:00:00-06:00', 'end' => '2026-12-18T06:00:00-06:00', 'snore_min' => 40, 'origin_pkg' => 'com.other.sleep',
            ], 'manual' => function () use ($readings): void {
                $readings->logSleepNight($this->user, ['day' => '2026-12-18', 'snore_min' => 12]);
            }, 'want' => 12.0],
            ['metric' => 'apnea_ahi', 'prefer' => null, 'device' => [
                'type' => 'apnea', 'id' => 'a-dev', 'start' => '2026-12-17T22:00:00-06:00', 'end' => '2026-12-18T06:00:00-06:00', 'events_per_hour' => 18, 'origin_pkg' => 'com.other.sleep',
            ], 'manual' => function () use ($readings): void {
                $readings->logSleepNight($this->user, ['day' => '2026-12-18', 'apnea_ahi' => 4.5]);
            }, 'want' => 4.5],
        ];
        foreach ($cases as $case) {
            $this->db->execute('DELETE FROM health_samples WHERE user_id = ?', [$this->user]);
            $this->db->execute('DELETE FROM health_points WHERE user_id = ?', [$this->user]);
            $ingest->ingest($this->user, ['source' => 'health_connect', 'records' => [$case['device']]]);
            if ($case['prefer'] !== null) {
                $display->save($this->user, [$case['prefer'] => $case['device']['origin_pkg']]);
            }
            ($case['manual'])();
            $ingest->reroll($this->user, ['2026-12-18']);
            $value = (float) $this->db->fetchScalar(
                'SELECT value FROM health_points WHERE user_id = ? AND metric = ? AND day = ? AND hidden_at IS NULL ORDER BY id DESC LIMIT 1',
                [$this->user, $case['metric'], '2026-12-18']
            );
            self::assertEqualsWithDelta($case['want'], $value, 0.05, $case['metric']);
        }
    }

    public function testHiddenExerciseAndMindfulnessStayOutOfHistory(): void
    {
        $ingest = new HealthIngest($this->db, $this->clock);
        $ingest->ingest($this->user, [
            'source' => 'health_connect',
            'records' => [[
                'type' => 'exercise',
                'id' => 'ex-hide',
                'start' => '2026-12-11T15:00:00-06:00',
                'end' => '2026-12-11T15:30:00-06:00',
                'exercise_type' => 'walking',
                'title' => 'Walk',
            ], [
                'type' => 'mindfulness',
                'id' => 'mind-hide',
                'start' => '2026-12-12T07:00:00-06:00',
                'end' => '2026-12-12T07:10:00-06:00',
                'minutes' => 10,
            ]],
        ]);
        $hide = new HealthHide($this->db, $this->clock, $ingest);
        $exerciseId = (int) $this->db->fetchScalar('SELECT id FROM health_samples WHERE user_id = ? AND external_id = ?', [$this->user, 'ex-hide']);
        $mindId = (int) $this->db->fetchScalar('SELECT id FROM health_samples WHERE user_id = ? AND external_id = ?', [$this->user, 'mind-hide']);
        $hide->hide($this->user, ['id' => $exerciseId]);
        $hide->hide($this->user, ['id' => $mindId]);
        $days = (new HealthDays($this->db, $this->clock))->listDays($this->user, 30);
        $listed = array_column($days['days'], 'day');
        self::assertNotContains('2026-12-11', $listed);
        self::assertNotContains('2026-12-12', $listed);
        $one = (new HealthDays($this->db, $this->clock))->oneDay($this->user, '2026-12-11');
        self::assertSame([], $one['exercise']);
        $mind = (new HealthDays($this->db, $this->clock))->oneDay($this->user, '2026-12-12');
        self::assertSame([], $mind['mindfulness']);
        $summary = (new HealthSummary($this->db, $this->clock))->summary($this->user, 30);
        self::assertSame([], $summary['exercise']);
        self::assertSame([], $summary['mindfulness']);
    }

    public function testALegacyManualWorkoutKeepsItsKeyAndDoesNotBackfillExercise(): void
    {
        $day = '2026-12-15';
        $title = 'Old walk';
        $minutes = 25;
        $dedupe = 'manual:workout:' . hash('sha256', $day . '|' . mb_strtolower($title) . '|' . $minutes);
        $this->db->execute(
            'INSERT INTO health_workouts (user_id, title, started_at, ended_at, minutes, authority, provenance, dedupe_key)
             VALUES (?, ?, ?, ?, ?, ?, ?::jsonb, ?)',
            [$this->user, $title, $day . ' 12:00:00', $day . ' 12:25:00', $minutes, 'manual', '{}', $dedupe]
        );
        $health = new HealthService($this->db, $this->clock);
        $health->logWorkout($this->user, ['title' => $title, 'minutes' => $minutes, 'day' => $day]);
        self::assertSame(1, (int) $this->db->fetchScalar('SELECT COUNT(*) FROM health_workouts WHERE user_id = ?', [$this->user]));
        self::assertSame($dedupe, $this->db->fetchScalar('SELECT dedupe_key FROM health_workouts WHERE user_id = ?', [$this->user]));
        self::assertSame(0, (int) $this->db->fetchScalar('SELECT COUNT(*) FROM health_samples WHERE user_id = ? AND kind = ?', [$this->user, 'exercise']));
        $exercise = $this->db->fetchScalar(
            'SELECT extras->>\'exercise_min\' FROM health_daily WHERE user_id = ? AND day = ?',
            [$this->user, $day]
        );
        self::assertTrue($exercise === null || (float) $exercise === 0.0);
    }

    public function testImportRefusesManualAndCannotReviseAManualGlucose(): void
    {
        $readings = new HealthReadings($this->db, $this->clock, new HealthIngest($this->db, $this->clock));
        $saved = $readings->logGlucose($this->user, [
            'mg_dl' => 92,
            'context' => 'fasting',
            'taken_at' => '2026-12-30T07:10:00-06:00',
        ]);
        self::assertSame(92.0, (float) $saved['reading']['value']);
        $ingest = new HealthIngest($this->db, $this->clock);
        try {
        $ingest->ingest($this->user, [
            'source' => ' Manual ',
            'import' => true,
            'records' => [[
                'type' => 'blood_glucose',
                'start' => '2026-12-30T07:10:00-06:00',
                'mg_dl' => 180,
            ]],
        ]);
            self::fail('Import accepted source=manual.');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('source', $e->fields());
        }
        $ingest->ingest($this->user, [
            'source' => 'withings',
            'import' => true,
            'records' => [[
                'type' => 'blood_glucose',
                'start' => '2026-12-30T07:10:00-06:00',
                'mg_dl' => 180,
            ]],
        ]);
        $manual = $this->db->fetchOne(
            'SELECT value, source FROM health_samples WHERE user_id = ? AND source = ? AND kind = ?',
            [$this->user, 'manual', 'glucose']
        );
        self::assertSame(92.0, (float) $manual['value']);
        $imported = $this->db->fetchOne(
            'SELECT value, dedupe_key FROM health_samples WHERE user_id = ? AND source = ? AND kind = ?',
            [$this->user, 'withings', 'glucose']
        );
        self::assertSame(180.0, (float) $imported['value']);
        self::assertStringStartsWith('import:', (string) $imported['dedupe_key']);
        $health = new HealthService($this->db, $this->clock);
        $logged = $health->logWorkout($this->user, [
            'title' => 'Bot walk',
            'minutes' => 20,
            'day' => '2026-12-16',
            'source' => 'manual',
        ]);
        self::assertSame('manual', $logged['workout']['authority']);
    }

    public function testSummaryListsBreakTiesById(): void
    {
        $ingest = new HealthIngest($this->db, $this->clock);
        $ingest->ingest($this->user, [
            'source' => 'health_connect',
            'records' => [[
                'type' => 'exercise',
                'id' => 'ex-a',
                'start' => '2026-12-29T15:00:00-06:00',
                'end' => '2026-12-29T15:20:00-06:00',
                'exercise_type' => 'walking',
                'title' => 'First',
            ], [
                'type' => 'exercise',
                'id' => 'ex-b',
                'start' => '2026-12-29T15:00:00-06:00',
                'end' => '2026-12-29T15:25:00-06:00',
                'exercise_type' => 'walking',
                'title' => 'Second',
            ]],
        ]);
        $summary = (new HealthSummary($this->db, $this->clock))->summary($this->user, 30, 10);
        self::assertSame('Second', $summary['exercise'][0]['title']);
        self::assertSame('First', $summary['exercise'][1]['title']);
    }

    public function testAManualWorkoutStaysOneRowThroughSyncHideAndRestore(): void
    {
        $health = new HealthService($this->db, $this->clock);
        $ingest = new HealthIngest($this->db, $this->clock);
        $logged = $health->logWorkout($this->user, [
            'title' => 'Evening walk',
            'minutes' => 25,
            'day' => '2026-12-20',
            'distance_m' => 1800,
            'calories' => 140,
            'notes' => 'easy pace',
        ]);
        $key = 'manual:workout:' . hash('sha256', '2026-12-20|evening walk|25');
        $workoutId = (int) $logged['workout']['id'];
        self::assertSame($key, $this->db->fetchScalar('SELECT dedupe_key FROM health_workouts WHERE user_id = ?', [$this->user]));
        $before = $this->db->fetchOne(
            'SELECT id, authority, distance_m, provenance FROM health_workouts WHERE id = ?',
            [$workoutId]
        );
        $ingest->ingest($this->user, [
            'source' => 'health_connect',
            'records' => [[
                'type' => 'exercise',
                'id' => 'ex-near',
                'start' => '2026-12-20T16:00:00-06:00',
                'end' => '2026-12-20T16:20:00-06:00',
                'exercise_type' => 'walking',
                'title' => 'Phone walk',
            ]],
        ]);
        $afterSync = $this->db->fetchOne(
            'SELECT id, authority, distance_m, provenance FROM health_workouts WHERE user_id = ? AND dedupe_key = ?',
            [$this->user, $key]
        );
        self::assertSame($workoutId, (int) $afterSync['id']);
        self::assertSame('manual', $afterSync['authority']);
        self::assertEqualsWithDelta(1800.0, (float) $afterSync['distance_m'], 0.01);
        $provenance = is_string($afterSync['provenance']) ? json_decode($afterSync['provenance'], true) : $afterSync['provenance'];
        self::assertSame('life-dashboard', $provenance['source']);
        self::assertSame('manual', $provenance['provider']);
        self::assertEqualsWithDelta(140.0, (float) $provenance['calories'], 0.01);
        self::assertSame('easy pace', $provenance['note']);
        self::assertSame(1, (int) $this->db->fetchScalar(
            'SELECT COUNT(*) FROM health_workouts WHERE user_id = ? AND dedupe_key = ?',
            [$this->user, $key]
        ));
        self::assertSame(0, (int) $this->db->fetchScalar(
            'SELECT COUNT(*) FROM health_workouts WHERE user_id = ? AND dedupe_key LIKE ?',
            [$this->user, 'hc:manual:exercise:%']
        ));
        $sampleId = (int) $this->db->fetchScalar(
            'SELECT id FROM health_samples WHERE user_id = ? AND kind = ? AND source = ?',
            [$this->user, 'exercise', 'manual']
        );
        $hide = new HealthHide($this->db, $this->clock, $ingest);
        $hide->hide($this->user, ['id' => $sampleId]);
        $hidden = $this->db->fetchOne(
            'SELECT id, hidden_at, distance_m, provenance FROM health_workouts WHERE user_id = ? AND dedupe_key = ?',
            [$this->user, $key]
        );
        self::assertSame($workoutId, (int) $hidden['id']);
        self::assertNotNull($hidden['hidden_at']);
        self::assertEqualsWithDelta(1800.0, (float) $hidden['distance_m'], 0.01);
        $hiddenProv = is_string($hidden['provenance']) ? json_decode($hidden['provenance'], true) : $hidden['provenance'];
        self::assertEqualsWithDelta(140.0, (float) $hiddenProv['calories'], 0.01);
        self::assertSame('easy pace', $hiddenProv['note']);
        $visibleWorkouts = (new HealthDays($this->db, $this->clock))->oneDay($this->user, '2026-12-20')['workouts'];
        self::assertSame(['health_connect'], array_column($visibleWorkouts, 'authority'));
        $hiddenDay = (new HealthDays($this->db, $this->clock))->oneDay($this->user, '2026-12-20', false, false, true);
        $hiddenSessions = array_values(array_filter($hiddenDay['exercise'], static fn (array $row): bool => !empty($row['hidden'])));
        self::assertCount(1, $hiddenSessions);
        self::assertSame($sampleId, $hiddenSessions[0]['id']);
        $hide->restore($this->user, ['id' => $sampleId]);
        $restored = $this->db->fetchOne(
            'SELECT id, hidden_at, authority, distance_m, provenance, dedupe_key FROM health_workouts WHERE user_id = ? AND authority = ?',
            [$this->user, 'manual']
        );
        self::assertSame($workoutId, (int) $restored['id']);
        self::assertNull($restored['hidden_at']);
        self::assertSame($key, $restored['dedupe_key']);
        self::assertEqualsWithDelta(1800.0, (float) $restored['distance_m'], 0.01);
        $restoredProv = is_string($restored['provenance']) ? json_decode($restored['provenance'], true) : $restored['provenance'];
        self::assertSame('life-dashboard', $restoredProv['source']);
        self::assertEqualsWithDelta(140.0, (float) $restoredProv['calories'], 0.01);
        self::assertSame('easy pace', $restoredProv['note']);
        self::assertSame(2, (int) $this->db->fetchScalar('SELECT COUNT(*) FROM health_workouts WHERE user_id = ?', [$this->user]));
        self::assertSame('manual', $logged['workout']['authority']);
        self::assertSame((int) $before['id'], $workoutId);
    }

    public function testHidingAWithingsWorkoutSetsHiddenAtAndRestoreClearsIt(): void
    {
        $ingest = new HealthIngest($this->db, $this->clock);
        $ingest->ingest($this->user, [
            'source' => 'withings',
            'import' => true,
            'records' => [[
                'type' => 'exercise',
                'id' => 'w-walk',
                'start' => '2026-12-18T16:00:00-06:00',
                'end' => '2026-12-18T16:30:00-06:00',
                'exercise_type' => 'walking',
                'title' => 'Withings walk',
            ]],
        ]);
        $key = 'hc:withings:exercise:w-walk';
        $row = $this->db->fetchOne(
            'SELECT id, hidden_at FROM health_workouts WHERE user_id = ? AND dedupe_key = ?',
            [$this->user, $key]
        );
        self::assertNotNull($row);
        self::assertNull($row['hidden_at']);
        $sampleId = (int) $this->db->fetchScalar(
            'SELECT id FROM health_samples WHERE user_id = ? AND kind = ? AND source = ?',
            [$this->user, 'exercise', 'withings']
        );
        $hide = new HealthHide($this->db, $this->clock, $ingest);
        $hide->hide($this->user, ['id' => $sampleId]);
        $hidden = $this->db->fetchOne(
            'SELECT id, hidden_at FROM health_workouts WHERE user_id = ? AND dedupe_key = ?',
            [$this->user, $key]
        );
        self::assertSame((int) $row['id'], (int) $hidden['id']);
        self::assertNotNull($hidden['hidden_at']);
        self::assertSame(1, (int) $this->db->fetchScalar(
            'SELECT COUNT(*) FROM health_workouts WHERE user_id = ? AND dedupe_key = ?',
            [$this->user, $key]
        ));
        $hide->restore($this->user, ['id' => $sampleId]);
        $restored = $this->db->fetchOne(
            'SELECT id, hidden_at FROM health_workouts WHERE user_id = ? AND dedupe_key = ?',
            [$this->user, $key]
        );
        self::assertSame((int) $row['id'], (int) $restored['id']);
        self::assertNull($restored['hidden_at']);
    }

    public function testALegacyManualWorkoutSurvivesAnExerciseSync(): void
    {
        $day = '2026-12-15';
        $title = 'Old walk';
        $minutes = 25;
        $dedupe = 'manual:workout:' . hash('sha256', $day . '|' . mb_strtolower($title) . '|' . $minutes);
        $this->db->execute(
            'INSERT INTO health_workouts (user_id, title, started_at, ended_at, minutes, authority, provenance, dedupe_key)
             VALUES (?, ?, ?, ?, ?, ?, ?::jsonb, ?)',
            [$this->user, $title, $day . ' 12:00:00', $day . ' 12:25:00', $minutes, 'manual', '{}', $dedupe]
        );
        (new HealthIngest($this->db, $this->clock))->ingest($this->user, [
            'source' => 'health_connect',
            'records' => [[
                'type' => 'exercise',
                'id' => 'ex-legacy-near',
                'start' => '2026-12-15T16:00:00-06:00',
                'end' => '2026-12-15T16:20:00-06:00',
                'exercise_type' => 'walking',
                'title' => 'Phone walk',
            ]],
        ]);
        self::assertSame($dedupe, $this->db->fetchScalar(
            'SELECT dedupe_key FROM health_workouts WHERE user_id = ? AND authority = ?',
            [$this->user, 'manual']
        ));
        self::assertSame(1, (int) $this->db->fetchScalar(
            'SELECT COUNT(*) FROM health_workouts WHERE user_id = ? AND authority = ?',
            [$this->user, 'manual']
        ));
    }

    public function testBulkWritesRefuseManualAfterNormalizing(): void
    {
        $ingest = new HealthIngest($this->db, $this->clock);
        foreach (['Manual', ' manual', 'man-ual', 'manual!'] as $source) {
            try {
                $ingest->ingest($this->user, [
                    'source' => $source,
                    'records' => [[
                        'type' => 'blood_glucose',
                        'start' => '2026-12-30T07:10:00-06:00',
                        'mg_dl' => 180,
                    ]],
                ]);
                self::fail('Ingest accepted source=' . $source);
            } catch (ValidationException $e) {
                self::assertArrayHasKey('source', $e->fields());
            }
        }
        self::assertSame(0, (int) $this->db->fetchScalar('SELECT COUNT(*) FROM health_samples WHERE user_id = ?', [$this->user]));
    }

    public function testHiddenSessionsComeBackWhenTheDayAsksForThem(): void
    {
        $ingest = new HealthIngest($this->db, $this->clock);
        $ingest->ingest($this->user, [
            'source' => 'health_connect',
            'records' => [[
                'type' => 'exercise',
                'id' => 'ex-show',
                'start' => '2026-12-11T15:00:00-06:00',
                'end' => '2026-12-11T15:30:00-06:00',
                'exercise_type' => 'walking',
                'title' => 'Walk',
            ], [
                'type' => 'mindfulness',
                'id' => 'mind-show',
                'start' => '2026-12-12T07:00:00-06:00',
                'end' => '2026-12-12T07:10:00-06:00',
                'minutes' => 10,
            ]],
        ]);
        $hide = new HealthHide($this->db, $this->clock, $ingest);
        $exerciseId = (int) $this->db->fetchScalar('SELECT id FROM health_samples WHERE user_id = ? AND external_id = ?', [$this->user, 'ex-show']);
        $mindId = (int) $this->db->fetchScalar('SELECT id FROM health_samples WHERE user_id = ? AND external_id = ?', [$this->user, 'mind-show']);
        $hide->hide($this->user, ['id' => $exerciseId]);
        $hide->hide($this->user, ['id' => $mindId]);
        $days = new HealthDays($this->db, $this->clock);
        self::assertSame([], $days->oneDay($this->user, '2026-12-11')['exercise']);
        self::assertSame([], $days->oneDay($this->user, '2026-12-12')['mindfulness']);
        $shownExercise = $days->oneDay($this->user, '2026-12-11', false, false, true)['exercise'];
        $shownMind = $days->oneDay($this->user, '2026-12-12', false, false, true)['mindfulness'];
        self::assertCount(1, $shownExercise);
        self::assertTrue($shownExercise[0]['hidden']);
        self::assertSame($exerciseId, $shownExercise[0]['id']);
        self::assertCount(1, $shownMind);
        self::assertTrue($shownMind[0]['hidden']);
        self::assertSame($mindId, $shownMind[0]['id']);
    }

    public function testDeployRecountLeavesManualDaysAndCorrectsDeviceOnlyDays(): void
    {
        $ingest = new HealthIngest($this->db, $this->clock);
        $health = new HealthService($this->db, $this->clock);
        $sleep = static fn (string $id, string $start, string $end, array $stages = []): array => [
            'type' => 'sleep', 'id' => $id, 'start' => $start, 'end' => $end, 'stages' => $stages,
        ];
        $point = fn (string $metric, string $day): float => (float) $this->db->fetchScalar(
            'SELECT value FROM health_points WHERE user_id = ? AND metric = ? AND day = ?',
            [$this->user, $metric, $day]
        );

        $ingest->ingest($this->user, ['source' => 'health_connect', 'records' => [
            $sleep('watch', '2026-12-07T23:00:00-06:00', '2026-12-08T06:00:00-06:00', [['stage' => 'light', 'start' => '2026-12-07T23:00:00-06:00', 'end' => '2026-12-08T05:00:00-06:00']]),
            $sleep('phone', '2026-12-07T22:00:00-06:00', '2026-12-08T07:00:00-06:00'),
        ]]);
        self::assertEqualsWithDelta(420.0, $point('sleep', '2026-12-08'), 0.02);
        $this->db->execute('UPDATE health_points SET value = 1 WHERE user_id = ? AND metric = ? AND day = ?', [$this->user, 'sleep', '2026-12-08']);
        self::assertSame(1, $ingest->recountSleep());
        self::assertEqualsWithDelta(420.0, $point('sleep', '2026-12-08'), 0.02);

        $this->storeManual('sleep', '2026-12-08 04:00:00', 480, '2026-12-08 12:00:00');
        $ingest->reroll($this->user, ['2026-12-08']);
        self::assertEqualsWithDelta(480.0, $point('sleep', '2026-12-08'), 0.02);
        $this->db->execute('UPDATE health_points SET value = 333 WHERE user_id = ? AND metric = ? AND day = ?', [$this->user, 'sleep', '2026-12-08']);
        self::assertSame(0, $ingest->recountSleep());
        self::assertEqualsWithDelta(333.0, $point('sleep', '2026-12-08'), 0.02);

        $this->storeManual('sleep', '2026-12-14 05:00:00', 390, '2026-12-14 11:30:00');
        $this->storeManual('sleep', '2026-12-14 06:00:00', 240, '2026-12-14 10:00:00');
        $ingest->reroll($this->user, ['2026-12-14']);
        self::assertEqualsWithDelta(390.0, $point('sleep', '2026-12-14'), 0.02);
        $this->db->execute('UPDATE health_points SET value = 222 WHERE user_id = ? AND metric = ? AND day = ?', [$this->user, 'sleep', '2026-12-14']);
        self::assertSame(0, $ingest->recountSleep());
        self::assertEqualsWithDelta(222.0, $point('sleep', '2026-12-14'), 0.02);

        $walk = static fn (string $id, string $day, string $start, string $end): array => [
            'type' => 'exercise', 'id' => $id, 'start' => $day . 'T' . $start . '-06:00', 'end' => $day . 'T' . $end . '-06:00', 'exercise_type' => 'walking',
        ];
        $ingest->ingest($this->user, ['source' => 'health_connect', 'records' => [
            $walk('a', '2026-12-09', '09:00:00', '09:20:00'),
            $walk('b', '2026-12-09', '09:00:00', '09:20:00'),
            $walk('c', '2026-12-09', '08:59:00', '09:21:00'),
            $walk('d', '2026-12-09', '15:00:00', '15:10:00'),
        ]]);
        self::assertEqualsWithDelta(32.0, $point('exercise_min', '2026-12-09'), 0.02);
        $this->db->execute('UPDATE health_points SET value = 1 WHERE user_id = ? AND metric = ? AND day = ?', [$this->user, 'exercise_min', '2026-12-09']);
        self::assertSame(1, $ingest->recountExercise());
        self::assertEqualsWithDelta(32.0, $point('exercise_min', '2026-12-09'), 0.02);

        $ingest->ingest($this->user, ['source' => 'health_connect', 'records' => [
            $walk('mixed-a', '2026-12-10', '09:00:00', '09:20:00'),
            $walk('mixed-b', '2026-12-10', '09:00:00', '09:20:00'),
            $walk('mixed-c', '2026-12-10', '08:59:00', '09:21:00'),
            $walk('mixed-d', '2026-12-10', '15:00:00', '15:10:00'),
        ]]);
        $health->logWorkout($this->user, [
            'title' => 'Logged walk',
            'minutes' => 12,
            'day' => '2026-12-10',
            'start' => '2026-12-10T18:00:00-06:00',
        ]);
        self::assertEqualsWithDelta(12.0, $point('exercise_min', '2026-12-10'), 0.02);
        $this->db->execute('UPDATE health_points SET value = 77 WHERE user_id = ? AND metric = ? AND day = ?', [$this->user, 'exercise_min', '2026-12-10']);
        self::assertSame(0, $ingest->recountExercise());
        self::assertEqualsWithDelta(77.0, $point('exercise_min', '2026-12-10'), 0.02);

        $health->logWorkout($this->user, [
            'title' => 'Only manual',
            'minutes' => 18,
            'day' => '2026-12-13',
            'start' => '2026-12-13T18:00:00-06:00',
        ]);
        $health->logWorkout($this->user, [
            'title' => 'Second manual',
            'minutes' => 10,
            'day' => '2026-12-13',
            'start' => '2026-12-13T19:00:00-06:00',
        ]);
        self::assertEqualsWithDelta(28.0, $point('exercise_min', '2026-12-13'), 0.02);
        $this->db->execute('UPDATE health_points SET value = 55 WHERE user_id = ? AND metric = ? AND day = ?', [$this->user, 'exercise_min', '2026-12-13']);
        self::assertSame(0, $ingest->recountExercise());
        self::assertEqualsWithDelta(55.0, $point('exercise_min', '2026-12-13'), 0.02);
    }

    private function storeManual(string $kind, string $startedAt, float $value, ?string $endedAt = null): void
    {
        $this->db->execute(
            'INSERT INTO health_samples (user_id, kind, source, started_at, ended_at, zone_offset_minutes, value, detail, dedupe_key)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?::jsonb, ?)',
            [
                $this->user,
                $kind,
                'manual',
                $startedAt,
                $endedAt,
                -360,
                $value,
                '{}',
                'manual:' . $kind . ':' . $startedAt,
            ]
        );
    }
}
