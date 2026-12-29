<?php

declare(strict_types=1);

namespace Dashboard\Tests\Integration;

use Dashboard\Health\HealthBoard;
use Dashboard\Health\HealthCanonical;
use Dashboard\Health\HealthDisplay;
use Dashboard\Health\HealthIngest;
use Dashboard\Support\Clock;
use DateTimeImmutable;
use DateTimeZone;

final class HealthBoardTest extends PgsqlTestCase
{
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
        $this->clock = new Clock('America/Chicago', new DateTimeImmutable('2026-12-28 18:00:00', new DateTimeZone('UTC')));
    }

    public function testSettingsRoundTrip(): void
    {
        $display = new HealthDisplay($this->db);
        $saved = $display->save($this->user, [
            'units' => 'metric',
            'ranges_source' => 'cited',
            'goal_steps' => 8000,
            'goal_sleep_hours' => 8,
            'goal_water_l' => 3,
            'show_stale' => false,
        ]);
        self::assertSame('metric', $saved['units']);
        self::assertSame(8000, $saved['goal_steps']);
        self::assertSame(8.0, $saved['goal_sleep_hours']);
        self::assertSame(3000, $saved['goal_water_ml']);
        self::assertFalse($saved['show_stale']);
        self::assertSame($saved, $display->get($this->user));
        self::assertSame($saved, (new HealthBoard($this->db, $this->clock))->display($this->user));
    }

    public function testDayModalRecordedVersusLastKnown(): void
    {
        $canonical = new HealthCanonical($this->db, $this->clock);
        $canonical->put($this->user, 'steps', '2026-12-25', 7053, 'count', 'manual');
        $canonical->put($this->user, 'hydration', '2026-10-24', 1500, 'ml', 'manual');
        $canonical->put($this->user, 'body', '2026-12-18', 285.2, 'lb', 'manual');

        $board = new HealthBoard($this->db, $this->clock);
        $recorded = $board->day($this->user, '2026-12-25', false);
        $metrics = array_column($recorded['cards'], 'metric');
        self::assertContains('steps', $metrics);
        self::assertNotContains('hydration', $metrics);
        self::assertNotContains('body', $metrics);

        $asOf = $board->day($this->user, '2026-12-25', true);
        $by = [];
        foreach ($asOf['cards'] as $card) {
            $by[$card['metric']] = $card;
        }
        self::assertTrue($by['steps']['recorded']);
        self::assertTrue($by['hydration']['last_known']);
        self::assertSame('2026-10-24', $by['hydration']['as_of']);
        self::assertTrue($by['body']['last_known']);
        self::assertSame('2026-12-18', $by['body']['as_of']);
        self::assertContains('hydration', $asOf['last_known_metrics']);
        foreach ($recorded['cards'] as $card) {
            self::assertNotSame('Today so far', $card['note']);
        }
    }

    public function testSpeedUsesImperialPreferenceAndHydrationStaysOnItsDay(): void
    {
        (new HealthDisplay($this->db))->save($this->user, ['units' => 'imperial']);
        (new HealthIngest($this->db, $this->clock))->ingest($this->user, [
            'source' => 'health_connect',
            'records' => [
                [
                    'type' => 'speed',
                    'id' => 'spd-1',
                    'start' => '2026-12-28T12:00:00-06:00',
                    'end' => '2026-12-28T12:10:00-06:00',
                    'mean' => 0.581,
                ],
                [
                    'type' => 'hydration',
                    'id' => 'hy-1',
                    'start' => '2026-10-24T09:00:00-06:00',
                    'end' => '2026-10-24T09:05:00-06:00',
                    'ml' => 1500,
                ],
            ],
        ]);

        $summary = (new HealthBoard($this->db, $this->clock))->statusSummary($this->user);
        $by = [];
        foreach ($summary['metrics'] as $row) {
            $by[$row['metric']] = $row;
        }
        self::assertSame('mph', $by['speed']['unit']);
        self::assertEqualsWithDelta(1.3, $by['speed']['value'], 0.05);
        self::assertStringNotContainsString('m/s', (string) $by['speed']['display'] . $by['speed']['unit']);
        self::assertSame('2026-10-24', $by['hydration']['as_of']);
        self::assertTrue($by['hydration']['stale']);
        self::assertSame('stale', $by['hydration']['status']);
    }
}
