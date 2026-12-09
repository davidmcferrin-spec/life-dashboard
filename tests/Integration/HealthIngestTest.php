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
}
