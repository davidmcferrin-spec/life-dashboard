<?php

declare(strict_types=1);

namespace Dashboard\Tests\Integration;

use Dashboard\Fitness\FitnessService;
use Dashboard\Support\Clock;
use Dashboard\Support\ValidationException;

final class FitnessCycleTest extends PgsqlTestCase
{
    private int $user;
    private FitnessService $fitness;

    protected function setUp(): void
    {
        parent::setUp();
        $this->migrate();
        $this->db->execute(
            'INSERT INTO users (username, email, password_hash) VALUES (?, ?, ?)',
            ['bea', 'bea@x', 'h']
        );
        $this->user = (int) $this->db->fetchScalar('SELECT id FROM users WHERE username = ?', ['bea']);
        $clock = new Clock('America/Chicago', new \DateTimeImmutable('2026-12-08 18:00:00', new \DateTimeZone('UTC')));
        $this->fitness = new FitnessService($this->db, $clock);
    }

    public function testProfileStartsACycleAndLogPrefillsHealth(): void
    {
        $this->fitness->saveProfile($this->user, [
            'goals' => ['get_stronger'],
            'experience' => 'new',
            'days_per_week' => 3,
            'session_min' => 40,
            'units' => 'lb',
            'start_date' => '2026-12-08',
            'safety_screen' => 'clear',
        ]);
        $program = $this->fitness->program($this->user);
        self::assertCount(30, $program['days']);
        self::assertSame('Started a new cycle.', $program['changes'][0]['reason']);

        $this->db->execute(
            'INSERT INTO health_daily (user_id, day, sleep_minutes, hrv_ms, resting_hr, steps, weight_kg)
             VALUES (?, ?, ?, ?, ?, ?, ?)',
            [$this->user, '2026-12-08', 480, 40, 55, 7000, 70]
        );
        $logged = $this->fitness->logDay($this->user, [
            'date' => '2026-12-08',
            'move' => 'yes',
            'fuel' => 'yes',
            'recover' => 'yes',
        ]);
        self::assertSame(8.0, $logged['day']['sleep_hours']);
        self::assertSame(40.0, $logged['day']['hrv_ms']);
        self::assertSame('health_daily.sleep_minutes', $logged['day']['provenance']['sleep_hours']);
        self::assertSame('green', $logged['day']['square']);

        $again = $this->fitness->logDay($this->user, ['date' => '2026-12-08', 'notes' => 'same day']);
        self::assertSame('same day', $again['day']['notes']);
        self::assertSame(8.0, $again['day']['sleep_hours']);
        self::assertSame('health_daily.sleep_minutes', $again['day']['provenance']['sleep_hours']);

        $same = $this->fitness->logDay($this->user, [
            'date' => '2026-12-08',
            'sleep_hours' => 8,
            'hrv_ms' => 40,
            'move' => 'yes',
        ]);
        self::assertSame('health_daily.sleep_minutes', $same['day']['provenance']['sleep_hours']);
        self::assertSame('health_daily.hrv_ms', $same['day']['provenance']['hrv_ms']);

        $today = $this->fitness->today($this->user);
        self::assertSame(1, $today['challenge_day']);
        self::assertTrue($today['milestone']);
        self::assertSame('yes', $today['daily3']['move']);
        $grid = $this->fitness->grid($this->user);
        self::assertCount(30, $grid['squares']);
        self::assertSame(1, $grid['streak']);
        $widget = $this->fitness->widget($this->user);
        self::assertSame('2026-12-08', $widget['row'][0]['date']);
        self::assertSame('green', $widget['row'][0]['square']);
    }

    public function testOutOfRangeSessionMinutesAreRejected(): void
    {
        $this->expectException(ValidationException::class);
        $this->fitness->saveProfile($this->user, ['session_min' => 5000]);
    }

    public function testSafetyScreenRejectsQuestionDetail(): void
    {
        $this->expectException(ValidationException::class);
        $this->fitness->saveProfile($this->user, [
            'safety_screen' => 'needs_clearance',
            'answers' => ['chest pain'],
        ]);
    }

    public function testFlagsAndSeenWorkouts(): void
    {
        $this->fitness->addFlag($this->user, [
            'date' => '2026-12-08',
            'slot' => 'AM',
            'topic' => 'sleep',
            'status' => 'sent',
            'gist' => 'Short night',
        ]);
        $flags = $this->fitness->flags($this->user, '2026-12-01', null, 'sleep', 3);
        self::assertTrue($flags['recent']['sent']);
        self::assertFalse($this->fitness->workoutSeen($this->user, 'w1')['seen']);
        $this->fitness->markWorkout($this->user, 'w1');
        self::assertTrue($this->fitness->workoutSeen($this->user, 'w1')['seen']);
        $this->fitness->markWorkout($this->user, 'w1');
        self::assertTrue($this->fitness->workoutSeen($this->user, 'w1')['seen']);
    }

    public function testBlankTodayDoesNotBreakTheStreak(): void
    {
        $this->fitness->saveProfile($this->user, ['start_date' => '2026-12-07', 'safety_screen' => 'clear']);
        $this->fitness->logDay($this->user, [
            'date' => '2026-12-07',
            'move' => 'yes',
            'fuel' => 'yes',
            'recover' => 'yes',
        ]);
        $grid = $this->fitness->grid($this->user);
        self::assertSame(1, $grid['streak']);
        self::assertFalse($grid['warning']);
        self::assertFalse($grid['reset']);
    }

    public function testChangingStartDateMovesTheCurrentCycle(): void
    {
        $this->fitness->saveProfile($this->user, ['start_date' => '2026-12-08', 'safety_screen' => 'clear']);
        $this->fitness->saveProfile($this->user, ['start_date' => '2026-12-06']);
        $grid = $this->fitness->grid($this->user);
        self::assertSame('2026-12-06', $grid['start_date']);
        self::assertSame(3, $this->fitness->today($this->user)['challenge_day']);
    }

    public function testNewCycleRejectsAShortDayList(): void
    {
        $this->fitness->saveProfile($this->user, ['start_date' => '2026-12-01', 'safety_screen' => 'clear']);
        $this->expectException(ValidationException::class);
        $this->fitness->newCycle($this->user, [
            'start_date' => '2026-12-08',
            'days' => [['day' => 1, 'session_type' => 'walk', 'session_text' => 'Walk']],
        ]);
    }

    public function testRangeErrorsAreValidationFailures(): void
    {
        $this->expectException(ValidationException::class);
        $this->fitness->logDay($this->user, ['date' => '2026-12-08', 'readiness_1to5' => 9]);
    }

    public function testLongWorkoutIdsAreRejected(): void
    {
        $this->expectException(ValidationException::class);
        $this->fitness->markWorkout($this->user, str_repeat('w', 81));
    }

    public function testEveningChicagoWorkoutStaysOnTheLocalDay(): void
    {
        $this->db->execute(
            'INSERT INTO health_workouts (user_id, title, started_at, minutes, authority, provenance, dedupe_key, zone_offset_minutes)
             VALUES (?, ?, ?, ?, ?, ?::jsonb, ?, ?)',
            [$this->user, 'Evening walk', '2026-12-09 01:00:00', 30, 'manual', '{}', 'walk-evening', -360]
        );
        $logged = $this->fitness->logDay($this->user, ['date' => '2026-12-08']);
        self::assertSame('yes', $logged['day']['session_done']);
        self::assertSame('health_workouts', $logged['day']['provenance']['session_done']);
        self::assertCount(1, $logged['workouts']);

        $next = $this->fitness->logDay($this->user, ['date' => '2026-12-09']);
        self::assertNull($next['day']['session_done']);
        self::assertCount(0, $next['workouts']);
    }

    public function testTrendsUseOneWeightPerDayAndScoreReadiness(): void
    {
        $this->fitness->saveProfile($this->user, [
            'start_date' => '2026-12-08',
            'units' => 'lb',
            'safety_screen' => 'clear',
        ]);
        $this->db->execute(
            'INSERT INTO health_daily (user_id, day, weight_kg, readiness_score) VALUES (?, ?, ?, ?), (?, ?, ?, ?)',
            [$this->user, '2026-12-07', 70, 80, $this->user, '2026-12-08', 80, 60]
        );
        $this->fitness->logDay($this->user, ['date' => '2026-12-07', 'readiness_1to5' => 4]);
        $this->fitness->logDay($this->user, ['date' => '2026-12-08', 'weight' => 160, 'readiness_1to5' => 2]);
        $trends = $this->fitness->trends($this->user);
        self::assertSame(157.15, $trends['weight']['avg_7']);
        self::assertSame(70.0, $trends['readiness']['avg_7']);
    }

    public function testBenchmarkSaveMergesUnspecifiedFields(): void
    {
        $this->fitness->saveProfile($this->user, ['start_date' => '2026-12-08', 'safety_screen' => 'clear']);
        $this->fitness->saveBenchmark($this->user, [
            'which' => 'day1',
            'date' => '2026-12-08',
            'pushups' => 12,
            'pushup_version' => 'floor',
            'sit_to_stand' => 18,
            'plank_sec' => 45,
        ]);
        $saved = $this->fitness->saveBenchmark($this->user, [
            'which' => 'day1',
            'pushups' => 20,
        ]);
        self::assertSame(20, $saved['day1']['pushups']);
        self::assertSame('floor', $saved['day1']['pushup_version']);
        self::assertSame(18, $saved['day1']['sit_to_stand']);
        self::assertSame(45, $saved['day1']['plank_sec']);
        self::assertSame('2026-12-08', $saved['day1']['date']);
    }
}
