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

    public function testUnpairedBloodPressureDayDoesNotBorrowAnEarlierPair(): void
    {
        $canonical = new HealthCanonical($this->db, $this->clock);
        $canonical->put($this->user, 'bp_sys', '2026-12-20', 138, 'mmHg', 'manual');
        $canonical->put($this->user, 'bp_dia', '2026-12-20', 86, 'mmHg', 'manual');
        $canonical->put($this->user, 'bp_sys', '2026-12-26', 122, 'mmHg', 'manual');

        $board = new HealthBoard($this->db, $this->clock);
        $recorded = $board->day($this->user, '2026-12-26', false);
        self::assertNotContains('bp', array_column($recorded['cards'], 'metric'));

        $asOf = $board->day($this->user, '2026-12-26', true);
        $bp = null;
        foreach ($asOf['cards'] as $card) {
            if ($card['metric'] === 'bp') {
                $bp = $card;
            }
        }
        self::assertNotNull($bp);
        self::assertSame('138/86', $bp['display']);
        self::assertSame('2026-12-20', $bp['as_of']);
        self::assertFalse($bp['recorded']);
        self::assertTrue($bp['last_known']);
        self::assertSame('Last known', $bp['status_label']);
        self::assertSame('From Dec 20', $bp['delta']);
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
        self::assertSame('trend', $by['hydration']['status']);
        self::assertSame('trend', $by['hydration']['range_status']);
    }

    public function testStaleBloodPressureKeepsClinicalStatusInTheVerdict(): void
    {
        $canonical = new HealthCanonical($this->db, $this->clock);
        $canonical->put($this->user, 'bp_sys', '2026-12-20', 138, 'mmHg', 'manual');
        $canonical->put($this->user, 'bp_dia', '2026-12-20', 86, 'mmHg', 'manual');
        (new HealthDisplay($this->db))->save($this->user, ['show_stale' => false]);

        $board = (new HealthBoard($this->db, $this->clock))->board($this->user, 30);
        $metrics = array_column($board['cards'], 'metric');
        self::assertNotContains('bp', $metrics);
        $bp = null;
        foreach ($board['all_cards'] as $card) {
            if ($card['metric'] === 'bp') {
                $bp = $card;
            }
        }
        self::assertNotNull($bp);
        self::assertSame('stage1', $bp['status']);
        self::assertSame('stage1', $bp['range_status']);
        self::assertTrue($bp['stale']);
        self::assertSame('Stale', $bp['status_label']);
        $chipText = array_column($board['verdict']['chips'], 'text');
        self::assertContains('BP Stage 1 · stale', $chipText);
        self::assertStringContainsString('Blood pressure was 138/86 (Stage 1) on Dec 20', $board['verdict']['sentence']);
    }

    public function testBloodPressurePairsTheSameReadingAndCountsStoredDays(): void
    {
        $canonical = new HealthCanonical($this->db, $this->clock);
        $canonical->put($this->user, 'bp_sys', '2026-12-18', 118, 'mmHg', 'manual');
        $canonical->put($this->user, 'bp_dia', '2026-12-18', 70, 'mmHg', 'manual');
        $canonical->put($this->user, 'bp_sys', '2026-12-20', 138, 'mmHg', 'manual');
        $canonical->put($this->user, 'bp_dia', '2026-12-20', 86, 'mmHg', 'manual');
        $canonical->put($this->user, 'bp_sys', '2026-12-28', 122, 'mmHg', 'manual');

        $boardSvc = new HealthBoard($this->db, $this->clock);
        $board = $boardSvc->board($this->user, 30);
        $bp = null;
        foreach ($board['cards'] as $card) {
            if ($card['metric'] === 'bp') {
                $bp = $card;
            }
        }
        self::assertNotNull($bp);
        self::assertSame('138/86', $bp['display']);
        self::assertSame('2026-12-20', $bp['as_of']);
        self::assertSame(2, $board['bp']['count']);
        self::assertSame('2 readings stored', $board['bp']['note']);
    }

    public function testWaterSleepAndRingsStayOnToday(): void
    {
        $canonical = new HealthCanonical($this->db, $this->clock);
        $canonical->put($this->user, 'hydration', '2026-12-28', 1000, 'ml', 'manual');
        $canonical->put($this->user, 'sleep', '2026-12-20', 382, 'min', 'manual');
        $canonical->put($this->user, 'steps', '2026-12-20', 4000, 'count', 'manual');

        $board = (new HealthBoard($this->db, $this->clock))->board($this->user, 1);
        $water = null;
        $sleep = null;
        foreach ($board['reminders'] as $row) {
            if ($row['key'] === 'water') {
                $water = $row;
            }
            if ($row['key'] === 'sleep') {
                $sleep = $row;
            }
        }
        self::assertNotNull($water);
        self::assertNotSame('Stale', $water['pill']);
        self::assertSame('warn', $water['tone']);
        self::assertNotNull($sleep);
        self::assertStringContainsString('on Dec 20', $sleep['detail']);
        self::assertStringNotContainsString('last night', $sleep['detail']);
        $rings = [];
        foreach ($board['rings'] as $ring) {
            $rings[$ring['key']] = $ring;
        }
        self::assertSame('—', $rings['sleep']['value']);
        self::assertSame('No sleep today', $rings['sleep']['delta']);
        self::assertSame('—', $rings['steps']['value']);
        self::assertSame('No steps today', $rings['steps']['delta']);
    }
}
