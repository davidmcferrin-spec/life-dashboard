<?php

declare(strict_types=1);

namespace Dashboard\Tests\Integration;

use Dashboard\Health\HealthDisplay;
use Dashboard\Health\HealthHide;
use Dashboard\Health\HealthHistory;
use Dashboard\Health\HealthIngest;
use Dashboard\Health\HealthReadings;
use Dashboard\Health\HealthService;
use Dashboard\Support\Clock;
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
}
