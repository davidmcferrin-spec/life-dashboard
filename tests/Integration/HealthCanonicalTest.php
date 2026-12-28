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
        $canonical = new HealthCanonical($this->db, $this->clock);
        self::assertSame(750.0, $canonical->value($this->user, 'hydration', '2026-12-08'));
        self::assertSame(6400.0, $canonical->value($this->user, 'steps', '2026-12-08'));
    }

    public function testWaterTapAndFitnessEditsWinOnHealthConnectDays(): void
    {
        $water = $this->svc->metrics->create($this->user, [
            'name' => 'Water', 'key' => 'water_ml', 'kind' => 'number', 'unit' => 'ml', 'config' => ['goal' => 3000],
        ]);
        $widget = $this->svc->widgets->create($this->user, 'goal', 'Water', ['metric_id' => $water['id']]);
        (new HealthIngest($this->db, $this->clock))->ingest($this->user, [
            'source' => 'health_connect',
            'records' => [
                ['type' => 'hydration', 'id' => 'hy-hc', 'start' => '2026-12-08T09:00:00-06:00', 'end' => '2026-12-08T09:05:00-06:00', 'ml' => 400],
                ['type' => 'steps', 'id' => 'st-hc', 'start' => '2026-12-08T00:00:00-06:00', 'end' => '2026-12-09T00:00:00-06:00', 'count' => 9000],
            ],
        ]);
        $canonical = new HealthCanonical($this->db, $this->clock);
        self::assertSame(400.0, $canonical->value($this->user, 'hydration', '2026-12-08'));

        $this->svc->widgetData->adjustGoal($this->user, $widget['id'], 250, 'widget');
        self::assertSame(650.0, $canonical->value($this->user, 'hydration', '2026-12-08'));
        $shown = $this->svc->widgetData->forWidget($this->user, $widget['id']);
        self::assertSame(650.0, (float) $shown['value']);

        $fitness = new FitnessService($this->db, $this->clock);
        $fitness->saveProfile($this->user, ['start_date' => '2026-12-08', 'safety_screen' => 'clear', 'units' => 'lb']);
        $logged = $fitness->logDay($this->user, [
            'date' => '2026-12-08',
            'steps' => 9100,
            'sleep_hours' => 7.5,
            'hrv_ms' => 48,
            'rhr_bpm' => 54,
            'protein_g' => 130,
        ]);
        self::assertSame(9100.0, $logged['day']['steps']);
        self::assertSame(7.5, $logged['day']['sleep_hours']);
        self::assertSame(48.0, $logged['day']['hrv_ms']);
        self::assertSame(54.0, $logged['day']['rhr_bpm']);
        self::assertSame(130.0, $logged['day']['protein_g']);
        self::assertSame(9100.0, $canonical->value($this->user, 'steps', '2026-12-08'));
    }

    public function testHealthDatapointReadsDeletesAndSeriesUseCanonicalRows(): void
    {
        $steps = $this->svc->metrics->create($this->user, [
            'name' => 'Steps', 'key' => 'steps', 'kind' => 'number',
        ]);
        $stored = $this->svc->points->record($this->user, $steps['id'], ['value' => 6400, 'date' => '2026-12-08', 'source' => 'manual']);
        self::assertLessThan(0, (int) $stored['id']);
        $got = $this->svc->points->get($this->user, (int) $stored['id']);
        self::assertSame(6400.0, (float) $got['value']);
        self::assertSame('2026-12-08', $got['date']);
        self::assertSame((int) $stored['id'], (int) $got['id']);

        $this->svc->points->record($this->user, $steps['id'], ['value' => 7000, 'date' => '2026-12-07', 'source' => 'manual']);
        $week = $this->svc->points->series($this->user, $steps['id'], 'week', 'sum', '2026-12-07', '2026-12-08');
        self::assertSame('2026-12-07', $week[0]['bucket']);
        self::assertSame(13400.0, $week[0]['value']);
        $dates = $this->svc->points->datesWithValue($this->user, $steps['id'], '2026-12-07', '2026-12-08');
        self::assertSame(['2026-12-07', '2026-12-08'], $dates);

        $this->svc->points->delete($this->user, (int) $stored['id']);
        self::assertNull((new HealthCanonical($this->db, $this->clock))->value($this->user, 'steps', '2026-12-08'));
        $removed = $this->svc->points->deleteForDay($this->user, $steps['id'], '2026-12-07');
        self::assertSame(1, $removed);
    }

    public function testSharedTableIdsDoNotCrossGetOrDelete(): void
    {
        $mood = $this->svc->metrics->create($this->user, [
            'name' => 'Mood', 'key' => 'mood', 'kind' => 'scale', 'config' => ['min' => 1, 'max' => 5],
        ]);
        $steps = $this->svc->metrics->create($this->user, [
            'name' => 'Steps', 'key' => 'steps', 'kind' => 'number',
        ]);
        $moodPoint = $this->svc->points->record($this->user, $mood['id'], ['value' => 4, 'date' => '2026-12-08', 'source' => 'manual']);
        $stepPoint = $this->svc->points->record($this->user, $steps['id'], ['value' => 6400, 'date' => '2026-12-08', 'source' => 'manual']);
        $moodId = (int) $moodPoint['id'];
        $healthId = (int) $this->db->fetchScalar(
            'SELECT id FROM health_points WHERE user_id = ? AND metric = ? AND day = ?',
            [$this->user, 'steps', '2026-12-08']
        );
        self::assertGreaterThan(0, $moodId);
        self::assertGreaterThan(0, $healthId);
        if ($moodId !== $healthId) {
            $this->db->execute('UPDATE datapoints SET id = ? WHERE id = ? AND user_id = ?', [$healthId, $moodId, $this->user]);
            $moodId = $healthId;
        }
        self::assertSame($healthId, $moodId);
        self::assertSame(-$healthId, (int) $stepPoint['id']);

        $gotMood = $this->svc->points->get($this->user, $moodId);
        self::assertSame(4.0, (float) $gotMood['value']);
        self::assertSame($mood['id'], (int) $gotMood['metric_id']);
        $gotSteps = $this->svc->points->get($this->user, -$healthId);
        self::assertSame(6400.0, (float) $gotSteps['value']);
        self::assertSame($steps['id'], (int) $gotSteps['metric_id']);
        $listed = $this->svc->points->list($this->user, $steps['id'], '2026-12-08', '2026-12-08', 10);
        self::assertSame(-$healthId, (int) $listed[0]['id']);

        $this->svc->points->delete($this->user, $moodId);
        self::assertNull($this->db->fetchOne('SELECT id FROM datapoints WHERE id = ? AND user_id = ?', [$moodId, $this->user]));
        self::assertSame(6400.0, (new HealthCanonical($this->db, $this->clock))->value($this->user, 'steps', '2026-12-08'));

        $moodPoint = $this->svc->points->record($this->user, $mood['id'], ['value' => 3, 'date' => '2026-12-08', 'source' => 'manual']);
        $moodId = (int) $moodPoint['id'];
        if ($moodId !== $healthId) {
            $this->db->execute('UPDATE datapoints SET id = ? WHERE id = ? AND user_id = ?', [$healthId, $moodId, $this->user]);
            $moodId = $healthId;
        }

        $token = (string) $this->svc->tokens->create($this->user, 'metrics', ['metrics:write'])['token'];
        $deletedMood = $this->deleteDatapoint($token, $moodId);
        self::assertSame(200, $deletedMood->status);
        self::assertNull($this->db->fetchOne('SELECT id FROM datapoints WHERE id = ? AND user_id = ?', [$moodId, $this->user]));
        self::assertSame(6400.0, (new HealthCanonical($this->db, $this->clock))->value($this->user, 'steps', '2026-12-08'));

        $moodPoint = $this->svc->points->record($this->user, $mood['id'], ['value' => 2, 'date' => '2026-12-08', 'source' => 'manual']);
        $moodId = (int) $moodPoint['id'];
        if ($moodId !== $healthId) {
            $this->db->execute('UPDATE datapoints SET id = ? WHERE id = ? AND user_id = ?', [$healthId, $moodId, $this->user]);
            $moodId = $healthId;
        }
        $deletedSteps = $this->deleteDatapoint($token, -$healthId);
        self::assertSame(200, $deletedSteps->status);
        self::assertNull((new HealthCanonical($this->db, $this->clock))->value($this->user, 'steps', '2026-12-08'));
        $kept = $this->svc->points->get($this->user, $moodId);
        self::assertSame(2.0, (float) $kept['value']);
    }

    private function deleteDatapoint(string $token, int $id): \Dashboard\Support\CapturedResponse
    {
        $saved = [
            'REQUEST_METHOD' => $_SERVER['REQUEST_METHOD'] ?? null,
            'REQUEST_URI' => $_SERVER['REQUEST_URI'] ?? null,
            'HTTP_AUTHORIZATION' => $_SERVER['HTTP_AUTHORIZATION'] ?? null,
            'HTTP_X_LIFEDASH_TOOL' => $_SERVER['HTTP_X_LIFEDASH_TOOL'] ?? null,
        ];
        $capture = getenv('LIFEDASH_TEST_CAPTURE');
        putenv('LIFEDASH_TEST_CAPTURE=1');
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['REQUEST_URI'] = '/api/v1/datapoints/' . $id . '/delete';
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $token;
        $_SERVER['HTTP_X_LIFEDASH_TOOL'] = 'record_datapoint';
        try {
            $router = new \Dashboard\Router\Router();
            (new \Dashboard\Api\V1\ApiV1(new \Dashboard\Auth\Auth($this->db), $this->svc))->register($router);
            $router->dispatch();
            self::fail('The datapoint delete route did not return JSON.');
        } catch (\Dashboard\Support\CapturedResponse $response) {
            return $response;
        } finally {
            foreach ($saved as $key => $value) {
                if ($value === null) {
                    unset($_SERVER[$key]);
                } else {
                    $_SERVER[$key] = $value;
                }
            }
            if ($capture === false) {
                putenv('LIFEDASH_TEST_CAPTURE');
            } else {
                putenv('LIFEDASH_TEST_CAPTURE=' . $capture);
            }
        }
    }

    public function testBackdatedBloodPressureKeepsTheLaterReading(): void
    {
        $this->svc->healthLog->logBloodPressure($this->user, [
            'systolic' => 122,
            'diastolic' => 80,
            'taken_at' => '2026-12-08T11:00:00-06:00',
        ]);
        $this->svc->healthLog->logBloodPressure($this->user, [
            'systolic' => 118,
            'diastolic' => 76,
            'taken_at' => '2026-12-08T08:00:00-06:00',
        ]);
        $canonical = new HealthCanonical($this->db, $this->clock);
        self::assertSame(122.0, $canonical->value($this->user, 'bp_sys', '2026-12-08'));
        self::assertSame(80.0, $canonical->value($this->user, 'bp_dia', '2026-12-08'));
    }

    public function testFitnessHealthFieldsKeepTheirBounds(): void
    {
        $fitness = new FitnessService($this->db, $this->clock);
        $fitness->saveProfile($this->user, ['start_date' => '2026-12-08', 'safety_screen' => 'clear', 'units' => 'lb']);
        $this->expectException(\Dashboard\Support\ValidationException::class);
        $fitness->logDay($this->user, ['date' => '2026-12-08', 'sleep_hours' => 25]);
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
