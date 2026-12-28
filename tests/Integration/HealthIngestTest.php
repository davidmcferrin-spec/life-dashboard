<?php

declare(strict_types=1);

namespace Dashboard\Tests\Integration;

use Dashboard\Health\HealthIngest;
use Dashboard\Support\Clock;

final class HealthIngestTest extends PgsqlTestCase
{
    private int $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->migrate();
        $this->db->execute(
            'INSERT INTO users (username, email, password_hash) VALUES (?, ?, ?)',
            ['ada', 'ada@x', 'h']
        );
        $this->user = (int) $this->db->lastInsertId();
    }

    public function testTheSameRecordUpdatesInsteadOfDuplicating(): void
    {
        $clock = new Clock('America/Chicago', new \DateTimeImmutable('2026-12-08 18:00:00', new \DateTimeZone('UTC')));
        $ingest = new HealthIngest($this->db, $clock);
        $body = [
            'source' => 'health_connect',
            'records' => [[
                'type' => 'steps',
                'id' => 'steps-2026-12-08',
                'start' => '2026-12-08T00:00:00-06:00',
                'end' => '2026-12-09T00:00:00-06:00',
                'count' => 1000,
            ], [
                'type' => 'sleep',
                'id' => 'sleep-1',
                'start' => '2026-12-07T22:00:00-06:00',
                'end' => '2026-12-08T06:00:00-06:00',
                'stages' => [
                    ['stage' => 'deep', 'start' => '2026-12-08T01:00:00-06:00', 'end' => '2026-12-08T02:30:00-06:00'],
                ],
            ], [
                'type' => 'resting_heart_rate',
                'id' => 'rhr-1',
                'start' => '2026-12-08T08:00:00-06:00',
                'bpm' => 58,
            ]],
        ];
        $first = $ingest->ingest($this->user, $body);
        self::assertSame(1, $first['counts']['steps_day']);
        $body['records'][0]['count'] = 1500;
        $second = $ingest->ingest($this->user, $body);
        self::assertSame(1, $second['counts']['steps_day']);
        $samples = (int) $this->db->fetchScalar('SELECT COUNT(*) FROM health_samples WHERE user_id = ?', [$this->user]);
        self::assertSame(3, $samples);
        $steps = $this->db->fetchOne(
            'SELECT steps, sleep_minutes, sleep_deep_min, resting_hr FROM health_daily WHERE user_id = ? AND day = ?',
            [$this->user, '2026-12-08']
        );
        self::assertNotNull($steps);
        self::assertSame(1500.0, (float) $steps['steps']);
        self::assertSame(480.0, (float) $steps['sleep_minutes']);
        self::assertSame(90.0, (float) $steps['sleep_deep_min']);
        self::assertSame(58.0, (float) $steps['resting_hr']);
        $status = $ingest->status($this->user);
        self::assertGreaterThan(0, $status['counts']['steps_day']);
        self::assertArrayNotHasKey('bpm', $status['counts']);
    }

    public function testNewMetricsRollUpAndStayQueryable(): void
    {
        $clock = new Clock('America/Chicago', new \DateTimeImmutable('2026-12-08 18:00:00', new \DateTimeZone('UTC')));
        $ingest = new HealthIngest($this->db, $clock);
        $ingest->ingest($this->user, [
            'source' => 'health_connect',
            'replace' => [
                ['kind' => 'glucose', 'start' => '2026-12-08T00:00:00-06:00', 'end' => '2026-12-09T00:00:00-06:00'],
                ['kind' => 'exercise', 'start' => '2026-12-08T00:00:00-06:00', 'end' => '2026-12-09T00:00:00-06:00'],
            ],
            'records' => [
                ['type' => 'body_fat', 'id' => 'bf-1', 'start' => '2026-12-08T07:00:00-06:00', 'percent' => 18.2],
                ['type' => 'blood_glucose', 'id' => 'gl-1', 'start' => '2026-12-08T07:10:00-06:00', 'mg_dl' => 92],
                ['type' => 'blood_glucose', 'id' => 'gl-2', 'start' => '2026-12-08T18:10:00-06:00', 'mg_dl' => 110],
                ['type' => 'blood_pressure', 'id' => 'bp-1', 'start' => '2026-12-08T07:20:00-06:00', 'systolic' => 122, 'diastolic' => 78],
                ['type' => 'hydration', 'id' => 'hy-1', 'start' => '2026-12-08T09:00:00-06:00', 'end' => '2026-12-08T09:05:00-06:00', 'ml' => 400],
                ['type' => 'hydration', 'id' => 'hy-2', 'start' => '2026-12-08T15:00:00-06:00', 'end' => '2026-12-08T15:05:00-06:00', 'ml' => 350],
                ['type' => 'nutrition', 'id' => 'nu-1', 'start' => '2026-12-08T12:00:00-06:00', 'end' => '2026-12-08T12:30:00-06:00', 'kcal' => 700, 'protein_g' => 40],
                ['type' => 'exercise', 'id' => 'ex-1', 'start' => '2026-12-08T17:00:00-06:00', 'end' => '2026-12-08T17:45:00-06:00', 'exercise_type' => 'running', 'title' => 'Run'],
                ['type' => 'hrv', 'id' => 'hrv-1', 'start' => '2026-12-08T06:30:00-06:00', 'ms' => 48],
            ],
        ]);
        $daily = $this->db->fetchOne(
            'SELECT extras, hrv_ms FROM health_daily WHERE user_id = ? AND day = ?',
            [$this->user, '2026-12-08']
        );
        self::assertNotNull($daily);
        $extras = is_string($daily['extras']) ? json_decode($daily['extras'], true) : $daily['extras'];
        self::assertSame(18.2, (float) $extras['body_fat']);
        self::assertSame(110.0, (float) $extras['glucose']);
        self::assertSame(122.0, (float) $extras['bp_sys']);
        self::assertSame(78.0, (float) $extras['bp_dia']);
        self::assertSame(750.0, (float) $extras['hydration']);
        self::assertSame(700.0, (float) $extras['nutrition_kcal']);
        self::assertSame(40.0, (float) $extras['protein_g']);
        self::assertSame(45.0, (float) $extras['exercise_min']);
        self::assertSame(48.0, (float) $daily['hrv_ms']);
        $health = new \Dashboard\Health\HealthService($this->db, $clock);
        $glucose = $health->metrics($this->user, 'glucose', '2026-12-08', '2026-12-08');
        self::assertSame(110.0, $glucose['points'][0]['value']);
        $summary = (new \Dashboard\Health\HealthSummary($this->db, $clock))->summary($this->user, 7);
        self::assertSame(110.0, $summary['metrics']['glucose'][0]['value']);
        self::assertSame('Run', $summary['exercise'][0]['title']);
        self::assertSame('running', $summary['exercise'][0]['exercise_type']);
        self::assertArrayHasKey('steps', $summary);
        self::assertArrayHasKey('weight', $summary);
        $workouts = $health->workouts($this->user, '2026-12-08', '2026-12-08');
        self::assertSame('health_connect', $workouts['workouts'][0]['authority']);
        $ingest->ingest($this->user, [
            'source' => 'health_connect',
            'replace' => [
                ['kind' => 'glucose', 'start' => '2026-12-08T00:00:00-06:00', 'end' => '2026-12-09T00:00:00-06:00'],
            ],
            'records' => [
                ['type' => 'blood_glucose', 'id' => 'gl-3', 'start' => '2026-12-08T20:00:00-06:00', 'mg_dl' => 101],
            ],
        ]);
        $again = $health->metrics($this->user, 'glucose', '2026-12-08', '2026-12-08');
        self::assertSame(101.0, $again['points'][0]['value']);
        $left = (int) $this->db->fetchScalar(
            'SELECT COUNT(*) FROM health_samples WHERE user_id = ? AND kind = ?',
            [$this->user, 'glucose']
        );
        self::assertSame(1, $left);
    }
}
