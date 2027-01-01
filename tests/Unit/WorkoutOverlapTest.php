<?php

declare(strict_types=1);

namespace Dashboard\Tests\Unit;

use Dashboard\Health\WorkoutOverlap;
use PHPUnit\Framework\TestCase;

final class WorkoutOverlapTest extends TestCase
{
    public function testExactDuplicatesKeepOne(): void
    {
        $plan = WorkoutOverlap::plan([
            $this->row(1, 'health_connect', 'walking', '2026-03-21 15:00:00', '2026-03-21 15:30:00', 30),
            $this->row(2, 'health_connect', 'walking', '2026-03-21 15:00:00', '2026-03-21 15:30:00', 30),
            $this->row(3, 'health_connect', 'walking', '2026-03-21 15:00:00', '2026-03-21 15:30:00', 30),
        ]);
        self::assertCount(1, $plan['keep']);
        self::assertCount(2, $plan['drop']);
    }

    public function testAMinuteRoundedCopyYieldsToThePreciseOne(): void
    {
        $plan = WorkoutOverlap::plan([
            $this->row(1, 'health_connect', 'walking', '2026-07-16 14:00:00', '2026-07-16 14:15:00', 15),
            $this->row(2, 'health_connect', 'walking', '2026-07-16 14:00:23', '2026-07-16 14:15:41', 15.3),
        ]);
        self::assertSame([2], $plan['keep']);
        self::assertArrayHasKey(1, $plan['drop']);
        self::assertSame(2, $plan['drop'][1]['by']);
    }

    public function testALongWalkKeepsTheShortOneInsideIt(): void
    {
        $plan = WorkoutOverlap::plan([
            $this->row(1, 'health_connect', 'walking', '2026-03-21 14:00:00', '2026-03-21 16:00:00', 120),
            $this->row(2, 'health_connect', 'walking', '2026-03-21 14:20:00', '2026-03-21 14:40:00', 20),
        ]);
        self::assertSame([1], $plan['keep']);
        self::assertSame(1, $plan['drop'][2]['by']);
        self::assertSame('contains', $plan['drop'][2]['reason']);
    }

    public function testAPartialOverlapKeepsBothAndTheUnionIsShorterThanTheSum(): void
    {
        $a = $this->row(1, 'health_connect', 'walking', '2026-03-21 14:00:00', '2026-03-21 14:30:00', 30);
        $b = $this->row(2, 'health_connect', 'walking', '2026-03-21 14:20:00', '2026-03-21 14:50:00', 30);
        $plan = WorkoutOverlap::plan([$a, $b]);
        self::assertSame([1, 2], $plan['keep']);
        self::assertSame([], $plan['drop']);
        $union = WorkoutOverlap::unionMinutes([WorkoutOverlap::span($a), WorkoutOverlap::span($b)]);
        self::assertSame(50.0, $union);
    }

    public function testManualAndSamsungRowsStayUnlessTheyMatchAHealthConnectCopy(): void
    {
        $plan = WorkoutOverlap::plan([
            $this->row(1, 'samsung', 'walking', '2026-03-21 14:00:00', '2026-03-21 14:30:00', 30),
            $this->row(2, 'samsung', 'walking', '2026-03-21 14:00:00', '2026-03-21 14:30:00', 30),
            $this->row(3, 'manual', 'Walk', '2026-03-21 12:00:00', null, 25),
            $this->row(4, 'health_connect', 'walking', '2026-03-21 14:00:10', '2026-03-21 14:30:05', 29.9),
            $this->row(5, 'health_connect', 'walking', '2026-03-21 18:00:00', '2026-03-21 19:00:00', 60),
            $this->row(6, 'manual', 'walking', '2026-03-21 18:05:00', '2026-03-21 18:20:00', 15),
        ]);
        self::assertContains(1, $plan['keep']);
        self::assertContains(2, $plan['keep']);
        self::assertContains(3, $plan['keep']);
        self::assertContains(5, $plan['keep']);
        self::assertContains(6, $plan['keep']);
        self::assertArrayHasKey(4, $plan['drop']);
        self::assertContains($plan['drop'][4]['by'], [1, 2]);
        self::assertArrayNotHasKey(6, $plan['drop']);
    }

    public function testAHealthConnectCopyInsideAManualLogIsHiddenAndTheLogStays(): void
    {
        $plan = WorkoutOverlap::plan([
            $this->row(1, 'manual', 'ride', '2026-03-21 12:12:00', '2026-03-21 13:04:00', 52),
            $this->row(2, 'health_connect', 'ride', '2026-03-21 12:13:00', '2026-03-21 13:03:00', 50),
            $this->row(3, 'samsung', 'ride', '2026-03-21 12:12:00', '2026-03-21 13:05:00', 53),
        ]);
        self::assertContains(1, $plan['keep']);
        self::assertContains(3, $plan['keep']);
        self::assertArrayHasKey(2, $plan['drop']);
        self::assertArrayNotHasKey(1, $plan['drop']);
        self::assertArrayNotHasKey(3, $plan['drop']);
    }

    public function testPlanningTwiceGivesTheSameKeepers(): void
    {
        $rows = [
            $this->row(1, 'health_connect', 'walking', '2026-03-21 15:00:00', '2026-03-21 15:30:00', 30),
            $this->row(2, 'health_connect', 'walking', '2026-03-21 15:00:00', '2026-03-21 15:30:00', 30),
        ];
        self::assertSame(WorkoutOverlap::plan($rows), WorkoutOverlap::plan($rows));
    }

    /**
     * @return array<string, mixed>
     */
    private function row(int $id, string $authority, string $sport, string $start, ?string $end, float $minutes): array
    {
        return [
            'id' => $id,
            'authority' => $authority,
            'sport' => $sport,
            'title' => $sport,
            'started_at' => $start,
            'ended_at' => $end,
            'minutes' => $minutes,
            'zone_offset_minutes' => 0,
            'avg_hr' => null,
            'distance_m' => null,
            'elevation_m' => null,
            'origin_pkg' => null,
            'provenance' => [],
        ];
    }
}
