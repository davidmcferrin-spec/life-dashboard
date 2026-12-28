<?php

declare(strict_types=1);

namespace Dashboard\Tests\Integration;

use Dashboard\Fitness\FitnessService;
use Dashboard\Health\HealthCanonical;
use Dashboard\Health\HealthDays;
use Dashboard\Health\HealthIngest;
use Dashboard\Health\HealthSummary;
use Dashboard\Support\Clock;
use Dashboard\Tracking\Services;
use DateTimeImmutable;
use DateTimeZone;

final class HealthCanonicalTest extends PgsqlTestCase
{
    private Services $svc;
    private int $user;
    private Clock $clock;

    protected function setUp(): void
    {
        parent::setUp();
        $this->migrate();
        $this->db->execute(
            'INSERT INTO users (username, email, password_hash) VALUES (?, ?, ?)',
            ['david', 'david@x', 'h']
        );
        $this->user = (int) $this->db->lastInsertId();
        $this->clock = new Clock('America/Chicago', new DateTimeImmutable('2026-12-08 18:00:00', new DateTimeZone('UTC')));
        $this->svc = new Services($this->db, $this->clock);
    }

    public function testManualWaterAndStepsShowEverywhereAndHealthConnectKeepsManual(): void
    {
        $water = $this->svc->metrics->create($this->user, [
            'name' => 'Water', 'key' => 'water_ml', 'kind' => 'number', 'unit' => 'ml', 'config' => ['goal' => 3000],
        ]);
        $steps = $this->svc->metrics->create($this->user, [
            'name' => 'Steps', 'key' => 'steps', 'kind' => 'number', 'config' => ['goal' => 8000],
        ]);
        $waterWidget = $this->svc->widgets->create($this->user, 'goal', 'Water', ['metric_id' => $water['id']]);
        $stepWidget = $this->svc->widgets->create($this->user, 'goal', 'Steps', ['metric_id' => $steps['id']]);

        $this->svc->widgetData->adjustGoal($this->user, $waterWidget['id'], 750, 'widget');
        $this->svc->points->record($this->user, $steps['id'], ['value' => 6400, 'date' => '2026-12-08', 'source' => 'manual']);

        $waterData = $this->svc->widgetData->forWidget($this->user, $waterWidget['id']);
        $stepData = $this->svc->widgetData->forWidget($this->user, $stepWidget['id']);
        self::assertSame(750.0, (float) $waterData['value']);
        self::assertSame(6400.0, (float) $stepData['value']);

        $summary = (new HealthSummary($this->db, $this->clock))->summary($this->user, 7);
        self::assertSame(6400.0, $summary['steps'][0]['value']);
        self::assertSame(750.0, $summary['metrics']['hydration'][0]['value']);

        $day = (new HealthDays($this->db, $this->clock))->oneDay($this->user, '2026-12-08');
        $byMetric = [];
        foreach ($day['recorded'] as $row) {
            $byMetric[$row['metric']] = $row['value'];
        }
        self::assertSame(6400.0, $byMetric['steps']);
        self::assertSame(750.0, $byMetric['hydration']);

        $fitness = new FitnessService($this->db, $this->clock);
        $fitness->saveProfile($this->user, ['start_date' => '2026-12-08', 'safety_screen' => 'clear', 'units' => 'lb']);
        $logged = $fitness->logDay($this->user, ['date' => '2026-12-08', 'move' => 'yes', 'fuel' => 'yes', 'recover' => 'yes']);
        self::assertSame(6400.0, $logged['day']['steps']);
        $stored = $this->db->fetchOne('SELECT steps, sleep_hours, weight FROM fitness_days WHERE user_id = ? AND day = ?', [$this->user, '2026-12-08']);
        self::assertNull($stored['steps']);
        self::assertNull($stored['sleep_hours']);
        self::assertNull($stored['weight']);

        $manual = (int) $this->db->fetchScalar(
            'SELECT COUNT(*) FROM health_points WHERE user_id = ? AND metric = ? AND authority = ? AND day = ?',
            [$this->user, 'hydration', 'manual', '2026-12-08']
        );
        self::assertSame(1, $manual);

        (new HealthIngest($this->db, $this->clock))->ingest($this->user, [
            'source' => 'health_connect',
            'replace' => [
                ['kind' => 'hydration', 'start' => '2026-12-08T00:00:00-06:00', 'end' => '2026-12-09T00:00:00-06:00'],
                ['kind' => 'steps_day', 'start' => '2026-12-08T00:00:00-06:00', 'end' => '2026-12-09T00:00:00-06:00'],
            ],
            'records' => [
                ['type' => 'hydration', 'id' => 'hy-hc', 'start' => '2026-12-08T09:00:00-06:00', 'end' => '2026-12-08T09:05:00-06:00', 'ml' => 400],
                ['type' => 'steps', 'id' => 'st-hc', 'start' => '2026-12-08T00:00:00-06:00', 'end' => '2026-12-09T00:00:00-06:00', 'count' => 9000],
            ],
        ]);
        $kept = (int) $this->db->fetchScalar(
            'SELECT COUNT(*) FROM health_points WHERE user_id = ? AND metric = ? AND authority = ? AND day = ?',
            [$this->user, 'hydration', 'manual', '2026-12-08']
        );
        self::assertSame(1, $kept);
        $manualSteps = (int) $this->db->fetchScalar(
            'SELECT COUNT(*) FROM health_points WHERE user_id = ? AND metric = ? AND authority = ? AND day = ?',
            [$this->user, 'steps', 'manual', '2026-12-08']
        );
        self::assertSame(1, $manualSteps);
    }

    public function testFitnessReadsHealthByDateAndDoesNotKeepASecondCopy(): void
    {
        $fitness = new FitnessService($this->db, $this->clock);
        $fitness->saveProfile($this->user, ['start_date' => '2026-12-08', 'safety_screen' => 'clear', 'units' => 'lb']);
        $this->db->execute(
            'INSERT INTO fitness_days (user_id, day, steps, sleep_hours, weight, protein_g) VALUES (?, ?, ?, ?, ?, ?)',
            [$this->user, '2026-12-08', 1111, 4, 150, 10]
        );
        (new HealthCanonical($this->db, $this->clock))->put($this->user, 'steps', '2026-12-08', 7200, 'count');
        (new HealthCanonical($this->db, $this->clock))->put($this->user, 'sleep', '2026-12-08', 450, 'min');
        (new HealthCanonical($this->db, $this->clock))->put($this->user, 'body', '2026-12-08', 180, 'lb');
        (new HealthCanonical($this->db, $this->clock))->put($this->user, 'protein_g', '2026-12-08', 140, 'g');

        $days = $fitness->days($this->user, '2026-12-08', '2026-12-08');
        self::assertSame(7200.0, $days['days'][0]['steps']);
        self::assertSame(7.5, $days['days'][0]['sleep_hours']);
        self::assertSame(180.0, $days['days'][0]['weight']);
        self::assertSame(140.0, $days['days'][0]['protein_g']);

        $logged = $fitness->logDay($this->user, [
            'date' => '2026-12-08',
            'steps' => 8000,
            'sleep_hours' => 8,
            'weight' => 181,
            'notes' => 'felt good',
        ]);
        self::assertSame(8000.0, $logged['day']['steps']);
        self::assertSame(8.0, $logged['day']['sleep_hours']);
        self::assertSame('felt good', $logged['day']['notes']);
        $row = $this->db->fetchOne(
            'SELECT steps, sleep_hours, weight, protein_g, notes FROM fitness_days WHERE user_id = ? AND day = ?',
            [$this->user, '2026-12-08']
        );
        self::assertSame(1111.0, (float) $row['steps']);
        self::assertSame('felt good', $row['notes']);
        $healthSteps = (new HealthCanonical($this->db, $this->clock))->value($this->user, 'steps', '2026-12-08');
        self::assertSame(8000.0, $healthSteps);

        $trends = $fitness->trends($this->user);
        self::assertSame(8000.0, $trends['steps']['avg_7']);
    }

    public function testFitnessDayWithoutACoachingRowStillReadsHealth(): void
    {
        $fitness = new FitnessService($this->db, $this->clock);
        $fitness->saveProfile($this->user, ['start_date' => '2026-12-08', 'safety_screen' => 'clear', 'units' => 'lb']);
        (new HealthCanonical($this->db, $this->clock))->put($this->user, 'steps', '2026-12-07', 5100, 'count');
        (new HealthCanonical($this->db, $this->clock))->put($this->user, 'sleep', '2026-12-07', 420, 'min');

        $days = $fitness->days($this->user, '2026-12-07', '2026-12-07');
        self::assertCount(1, $days['days']);
        self::assertSame(5100.0, $days['days'][0]['steps']);
        self::assertSame(7.0, $days['days'][0]['sleep_hours']);
        self::assertSame('health_daily.steps', $days['days'][0]['provenance']['steps']);
        self::assertSame('health_daily.sleep_minutes', $days['days'][0]['provenance']['sleep_hours']);
        self::assertNull($days['days'][0]['notes']);
        $stored = $this->db->fetchOne('SELECT day FROM fitness_days WHERE user_id = ? AND day = ?', [$this->user, '2026-12-07']);
        self::assertNull($stored);
    }
}
