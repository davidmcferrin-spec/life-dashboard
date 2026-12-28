<?php

declare(strict_types=1);

namespace Dashboard\Tests\Unit;

use Dashboard\Health\HealthCanonical;
use PHPUnit\Framework\TestCase;

final class HealthCanonicalTest extends TestCase
{
    public function testMappedKeysCoverWidgetAndFitnessFields(): void
    {
        self::assertTrue(HealthCanonical::isHealthKey('water_ml'));
        self::assertTrue(HealthCanonical::isHealthKey('steps'));
        self::assertTrue(HealthCanonical::isHealthKey('sleep_hours'));
        self::assertTrue(HealthCanonical::isHealthKey('weight'));
        self::assertFalse(HealthCanonical::isHealthKey('mood'));

        $sleep = HealthCanonical::forMetric(['key' => 'sleep_hours', 'kind' => 'number', 'unit' => 'h']);
        self::assertSame('sleep', $sleep['metric']);
        self::assertSame(60.0, $sleep['scale']);

        $exercise = HealthCanonical::forMetric(['key' => 'exercise_min', 'kind' => 'duration']);
        self::assertEqualsWithDelta(1 / 60, $exercise['scale'], 0.000001);

        $kg = HealthCanonical::forMetric(['key' => 'weight', 'unit' => 'kg']);
        self::assertSame(HealthCanonical::LB_PER_KG, $kg['scale']);

        $bodyKg = HealthCanonical::forMetric(['key' => 'body', 'unit' => 'kg']);
        self::assertSame(HealthCanonical::LB_PER_KG, $bodyKg['scale']);

        $sleepHours = HealthCanonical::forMetric(['key' => 'sleep', 'unit' => 'hours']);
        self::assertSame(60.0, $sleepHours['scale']);
    }

    public function testHealthDatapointIdsAreNegative(): void
    {
        self::assertSame(-4, HealthCanonical::datapointId(4));
        self::assertSame(4, HealthCanonical::healthPointId(-4));
        self::assertNull(HealthCanonical::healthPointId(4));
        self::assertSame(0, HealthCanonical::datapointId(0));
    }
}
