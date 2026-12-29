<?php

declare(strict_types=1);

namespace Dashboard\Tests\Unit;

use Dashboard\Health\HealthRanges;
use Dashboard\Health\HealthUnits;
use PHPUnit\Framework\TestCase;

final class HealthRangesTest extends TestCase
{
    public function testBloodPressureFollowsAhaAcc(): void
    {
        self::assertSame('normal', HealthRanges::bloodPressure(118, 76)['status']);
        self::assertSame('elevated', HealthRanges::bloodPressure(124, 76)['status']);
        self::assertSame('stage1', HealthRanges::bloodPressure(132, 78)['status']);
        self::assertSame('stage1', HealthRanges::bloodPressure(118, 84)['status']);
        self::assertSame('stage2', HealthRanges::bloodPressure(151, 101)['status']);
        self::assertSame('Stage 2', HealthRanges::bloodPressure(151, 101)['label']);
        self::assertSame('crisis', HealthRanges::bloodPressure(182, 90)['status']);
    }

    public function testGlucoseIsARangeNotADiagnosis(): void
    {
        $pre = HealthRanges::glucose(122);
        self::assertSame('prediabetes', $pre['status']);
        self::assertSame('Prediabetes range', $pre['label']);
        self::assertStringContainsString('fasting unknown', $pre['note']);
        self::assertSame('normal', HealthRanges::glucose(99)['status']);
        self::assertSame('low', HealthRanges::glucose(69)['status']);
        self::assertSame('Low range', HealthRanges::glucose(69)['label']);
        self::assertNotSame('Normal range', HealthRanges::glucose(69)['label']);
        self::assertSame('diabetes', HealthRanges::glucose(126)['status']);
        self::assertSame('Diabetes range', HealthRanges::glucose(140)['label']);
    }

    public function testRestingHrSleepStepsAndBodyFat(): void
    {
        self::assertSame('in_range', HealthRanges::restingHr(70)['status']);
        self::assertSame('low', HealthRanges::restingHr(58)['status']);
        self::assertSame('short', HealthRanges::sleep(382)['status']);
        self::assertSame('in_range', HealthRanges::sleep(450)['status']);
        self::assertSame('low', HealthRanges::steps(1665)['status']);
        self::assertSame('low_active', HealthRanges::steps(7053)['status']);
        self::assertSame('Low active', HealthRanges::steps(7053)['label']);
        self::assertSame('obese', HealthRanges::bodyFat(52.4)['status']);
        self::assertSame('Obese range', HealthRanges::bodyFat(52.4)['label']);
        self::assertSame('trend', HealthRanges::forMetric('weight', 180)['status']);
        self::assertSame('trend', HealthRanges::forMetric('bp', 151, 101, 'trend')['status']);
    }

    public function testStaleAfterSevenDays(): void
    {
        self::assertTrue(HealthRanges::isStale('2026-10-24', '2026-12-28'));
        self::assertFalse(HealthRanges::isStale('2026-12-25', '2026-12-28'));
        self::assertFalse(HealthRanges::isStale('2026-12-21', '2026-12-28'));
    }

    public function testSpeedAndWeightFollowUnits(): void
    {
        self::assertSame(1.3, HealthUnits::speedFromMs(1.3 / HealthUnits::MPH_PER_MS, 'imperial'));
        self::assertSame('mph', HealthUnits::pack('imperial')['speed']);
        self::assertSame('km/h', HealthUnits::pack('metric')['speed']);
        self::assertEqualsWithDelta(2.1, HealthUnits::speedFromMs(2.1 / 3.6, 'metric'), 0.05);
        self::assertSame(180.0, HealthUnits::weightFromLb(180, 'imperial'));
        self::assertEqualsWithDelta(81.6, HealthUnits::weightFromLb(180, 'metric'), 0.05);
        self::assertSame('6 h 22 min', HealthUnits::sleepLabel(382));
    }
}
