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

    public function testANightWrittenByTwoAppsIsCountedOnce(): void
    {
        $clock = new Clock('America/Chicago', new \DateTimeImmutable('2026-12-08 18:00:00', new \DateTimeZone('UTC')));
        $ingest = new HealthIngest($this->db, $clock);
        $sleep = static fn (string $id, string $start, string $end, array $stages = []): array => ['type' => 'sleep', 'id' => $id, 'start' => $start, 'end' => $end, 'stages' => $stages];
        $ingest->ingest($this->user, ['source' => 'health_connect', 'records' => [
            $sleep('watch', '2026-12-07T23:00:00-06:00', '2026-12-08T06:00:00-06:00', [['stage' => 'light', 'start' => '2026-12-07T23:00:00-06:00', 'end' => '2026-12-08T05:00:00-06:00']]),
            $sleep('phone', '2026-12-07T22:00:00-06:00', '2026-12-08T07:00:00-06:00'),
            $sleep('nap', '2026-12-08T11:00:00-06:00', '2026-12-08T11:30:00-06:00'),
        ]]);
        $read = fn (): array => array_map('floatval', $this->db->fetchOne('SELECT sleep_minutes, sleep_light_min FROM health_daily WHERE user_id = ? AND day = ?', [$this->user, '2026-12-08']) ?? []);
        self::assertSame(['sleep_minutes' => 450.0, 'sleep_light_min' => 360.0], $read());

        // A day stored before this rule is corrected once.
        $this->db->execute("UPDATE health_points SET value = 990 WHERE metric = 'sleep'");
        $this->db->execute('UPDATE health_daily SET sleep_minutes = 990');
        self::assertSame(1, $ingest->recountSleep());
        self::assertSame(['sleep_minutes' => 450.0, 'sleep_light_min' => 360.0], $read());
        self::assertSame(0, $ingest->recountSleep());
    }

    public function testAWalkWrittenByTwoAppsIsCountedOnce(): void
    {
        $clock = new Clock('America/Chicago', new \DateTimeImmutable('2026-12-08 23:00:00', new \DateTimeZone('UTC')));
        $ingest = new HealthIngest($this->db, $clock);
        $walk = static fn (string $id, string $start, string $end): array => ['type' => 'exercise', 'id' => $id, 'start' => '2026-12-08T' . $start . '-06:00', 'end' => '2026-12-08T' . $end . '-06:00', 'exercise_type' => 'walking'];
        $ingest->ingest($this->user, ['source' => 'health_connect', 'records' => [
            $walk('a', '09:00:00', '09:20:00'), $walk('b', '09:00:00', '09:20:00'), $walk('c', '08:59:00', '09:21:00'), $walk('d', '15:00:00', '15:10:00'),
        ]]);
        $read = fn (): array => [
            (float) $this->db->fetchScalar("SELECT value FROM health_points WHERE user_id = ? AND metric = 'exercise_min'", [$this->user]),
            (float) $this->db->fetchScalar("SELECT extras->>'exercise_min' FROM health_daily WHERE user_id = ? AND day = '2026-12-08'", [$this->user]),
        ];
        self::assertSame([32.0, 32.0], $read());
        self::assertCount(2, (new \Dashboard\Health\HealthService($this->db, $clock))->workouts($this->user, '2026-12-08', '2026-12-08')['workouts']);

        // A day stored before this rule is corrected once.
        $this->db->execute("UPDATE health_points SET value = 72 WHERE metric = 'exercise_min'");
        $this->db->execute("UPDATE health_daily SET extras = jsonb_set(extras, '{exercise_min}', '72')");
        self::assertSame(1, $ingest->recountExercise());
        self::assertSame([32.0, 32.0], $read());
        self::assertSame(0, $ingest->recountExercise());
    }

    public function testAnImportNeverCountsOnTopOfThePhoneWhicheverComesFirst(): void
    {
        $clock = new Clock('America/Chicago', new \DateTimeImmutable('2026-12-08 18:00:00', new \DateTimeZone('UTC')));
        $ingest = new HealthIngest($this->db, $clock);
        $batch = static fn (string $source, string $day, int $steps, string $id): array => ['source' => $source, 'records' => [
            ['type' => 'steps', 'id' => 'steps-' . $day, 'start' => $day . 'T00:00:00Z', 'end' => date('Y-m-d', strtotime($day . ' +1 day')) . 'T00:00:00Z', 'count' => $steps],
            ['type' => 'exercise', 'id' => $id, 'start' => $day . 'T15:00:00Z', 'end' => $day . 'T15:30:00Z', 'zone_offset_minutes' => -360, 'exercise_type' => 'walking', 'title' => 'Walking'],
        ]];
        $weight = static fn (string $day): array => ['type' => 'weight', 'id' => 'w-' . $day, 'start' => $day . 'T13:00:00Z', 'zone_offset_minutes' => -360, 'kg' => 80];
        $steps = fn (string $day): ?float => ($v = $this->db->fetchScalar('SELECT steps FROM health_daily WHERE user_id = ? AND day = ?', [$this->user, $day])) === null ? null : (float) $v;
        $workouts = fn (): array => array_map(static fn (array $r): array => array_values($r), $this->db->fetchAll('SELECT authority, minutes::int AS m, started_at::date AS d FROM health_workouts WHERE user_id = ? ORDER BY started_at', [$this->user]));

        // The phone first.
        $ingest->ingest($this->user, $batch('health_connect', '2026-12-05', 5000, 'hc-a'));
        $synced = $ingest->status($this->user);
        $body = $batch('samsung_health', '2026-12-05', 5100, 'sh-a');
        $body['records'][] = $weight('2026-12-05');
        $old = $batch('samsung_health', '2019-03-01', 7000, 'sh-old');
        $answer = $ingest->ingest($this->user, ['source' => 'samsung_health', 'records' => [...$old['records'], ...$body['records']]]);
        self::assertSame(2, $answer['covered']);
        self::assertSame([7000.0, 5000.0], [$steps('2019-03-01'), $steps('2026-12-05')]);
        self::assertSame(80.0, (float) $this->db->fetchScalar('SELECT weight_kg FROM health_daily WHERE user_id = ? AND day = ?', [$this->user, '2026-12-05']));
        self::assertSame([['samsung', 30, '2019-03-01'], ['health_connect', 30, '2026-12-05']], $workouts());
        self::assertSame('Samsung Health export', $this->db->fetchScalar("SELECT provenance->>'provider' FROM health_points WHERE user_id = ? AND metric = 'steps' AND day = '2019-03-01'", [$this->user]));
        // The last phone sync is still the phone's.
        self::assertSame($synced, $ingest->status($this->user));

        // The same import again.
        $ingest->ingest($this->user, $old);
        self::assertSame(7000.0, $steps('2019-03-01'));
        self::assertCount(2, $workouts());

        // Then the phone loads the same old day.
        $ingest->ingest($this->user, $batch('health_connect', '2019-03-01', 6990, 'hc-old'));
        self::assertSame(6990.0, $steps('2019-03-01'));
        self::assertSame([['health_connect', 30, '2019-03-01'], ['health_connect', 30, '2026-12-05']], $workouts());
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

    public function testOpenWearablesWorkoutsSurviveAnExerciseReplace(): void
    {
        $clock = new Clock('America/Chicago', new \DateTimeImmutable('2026-12-08 18:00:00', new \DateTimeZone('UTC')));
        $ingest = new HealthIngest($this->db, $clock);
        $this->db->execute(
            'INSERT INTO health_workouts (user_id, title, started_at, ended_at, minutes, authority, provenance, dedupe_key)
             VALUES (?, ?, ?, ?, ?, ?, ?::jsonb, ?)',
            [
                $this->user,
                'Wearable ride',
                '2026-12-08 15:00:00',
                '2026-12-08 16:00:00',
                60,
                'health_connect',
                json_encode(['provider' => 'Open Wearables'], JSON_THROW_ON_ERROR),
                'ow:workout:abc',
            ]
        );
        $ingest->ingest($this->user, [
            'source' => 'health_connect',
            'replace' => [
                ['kind' => 'exercise', 'start' => '2026-12-08T00:00:00-06:00', 'end' => '2026-12-09T00:00:00-06:00'],
            ],
            'records' => [
                ['type' => 'exercise', 'id' => 'ex-keep', 'start' => '2026-12-08T17:00:00-06:00', 'end' => '2026-12-08T17:30:00-06:00', 'exercise_type' => 'walking', 'title' => 'Walk'],
            ],
        ]);
        $keys = $this->db->fetchAll('SELECT dedupe_key FROM health_workouts WHERE user_id = ? ORDER BY dedupe_key', [$this->user]);
        self::assertSame(['hc:health_connect:exercise:ex-keep', 'ow:workout:abc'], array_column($keys, 'dedupe_key'));
        $ingest->ingest($this->user, [
            'source' => 'health_connect',
            'records' => [
                ['type' => 'blood_glucose', 'id' => 'gl-keep', 'start' => '2026-12-08T18:00:00-06:00', 'mg_dl' => 99],
            ],
        ]);
        $again = $this->db->fetchAll('SELECT dedupe_key FROM health_workouts WHERE user_id = ? ORDER BY dedupe_key', [$this->user]);
        self::assertSame(['hc:health_connect:exercise:ex-keep', 'ow:workout:abc'], array_column($again, 'dedupe_key'));
    }

    public function testRejectedExtrasAndBridgeWarningsAreRecorded(): void
    {
        $clock = new Clock('America/Chicago', new \DateTimeImmutable('2026-12-08 18:00:00', new \DateTimeZone('UTC')));
        $ingest = new HealthIngest($this->db, $clock);
        $result = $ingest->ingest($this->user, [
            'source' => 'health_connect',
            'records' => [
                ['type' => 'oxygen_saturation', 'id' => 'o2-bad', 'start' => '2026-12-08T07:00:00-06:00', 'percent' => 20],
                ['type' => 'oxygen_saturation', 'id' => 'o2-ok', 'start' => '2026-12-08T08:00:00-06:00', 'percent' => 97],
            ],
        ]);
        self::assertSame(1, $result['rejected']);
        self::assertSame(1, $result['counts']['oxygen_sat']);
        $ingest->ingest($this->user, [
            'source' => 'health_connect',
            'records' => [],
            'skipped_types' => ['sleep', 'weight'],
            'bridge_warning' => 'Health Connect skipped some types.',
        ]);
        $status = $ingest->status($this->user);
        self::assertNotNull($status['last_error']);
        self::assertStringContainsString('sleep', (string) $status['last_error']);
        try {
            $ingest->ingest($this->user, [
                'source' => 'health_connect',
                'records' => [[
                    'type' => 'heart_rate',
                    'start' => '2026-12-08T12:00:00-06:00',
                    'mean' => 10,
                    'min' => 10,
                    'max' => 10,
                ]],
            ]);
            self::fail('Expected a core range error.');
        } catch (\Dashboard\Support\ValidationException $e) {
            $ingest->rememberError($this->user, $e->getMessage());
        }
        $failed = $ingest->status($this->user);
        self::assertStringContainsString('out of range', (string) $failed['last_error']);
    }
}
