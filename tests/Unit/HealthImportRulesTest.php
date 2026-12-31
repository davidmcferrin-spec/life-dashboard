<?php

declare(strict_types=1);

namespace Dashboard\Tests\Unit;

use Dashboard\Api\V1\Scope;
use Dashboard\Health\HealthImport;
use PHPUnit\Framework\TestCase;

final class HealthImportRulesTest extends TestCase
{
    public function testImportPathNeedsHealthWrite(): void
    {
        self::assertSame('health:write', Scope::forPath('/api/v1/health/import', true));
        self::assertSame('health:write', Scope::forPath('/api/v1/health/import', false));
        self::assertFalse(Scope::allows(['health:read'], 'health:write'));
        self::assertTrue(Scope::allows(['health:write'], 'health:write'));
    }

    public function testSleepStagesAreCappedToTheTotal(): void
    {
        $stages = HealthImport::cappedStages([
            'value' => 100.0,
            'values' => ['deep_min' => 40.0, 'light_min' => 50.0, 'rem_min' => 30.0, 'awake_min' => 10.0],
        ]);
        self::assertEqualsWithDelta(100.0, $stages['deep_min'] + $stages['light_min'] + $stages['rem_min'], 0.02);
        self::assertSame(10.0, $stages['awake_min']);
        self::assertSame(100.0, $stages['total_min']);
    }
}
