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
}
