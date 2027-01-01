<?php

declare(strict_types=1);

namespace Dashboard\Tests\Unit;

use Dashboard\Api\V1\Scope;
use Dashboard\Health\HealthIngest;
use Dashboard\Health\HealthKinds;
use Dashboard\Health\HealthPage;
use Dashboard\Health\HealthReadings;
use Dashboard\Support\ValidationException;
use PHPUnit\Framework\TestCase;

final class HealthBatch2RulesTest extends TestCase
{
    public function testPagingKeepsTheOldCapAndReturnsTheNextCursor(): void
    {
        $page = HealthPage::parse(null, null, null, 100, 100);
        self::assertSame(['limit' => 100, 'offset' => 0], $page);
        $cut = HealthPage::slice([['id' => 1], ['id' => 2], ['id' => 3]], 2, 0);
        self::assertCount(2, $cut['rows']);
        self::assertSame('2', $cut['next_cursor']);
        $next = HealthPage::parse(2, null, '2', 100, 100);
        self::assertSame(2, $next['offset']);
        $this->expectException(ValidationException::class);
        HealthPage::parse(0, null, null, 100, 100);
    }

    public function testOffsetIsCapped(): void
    {
        $page = HealthPage::parse(10, 100000, null, 100, 100);
        self::assertSame(100000, $page['offset']);
        $this->expectException(ValidationException::class);
        HealthPage::parse(10, 100001, null, 100, 100);
    }

    public function testDedupeUsesTheExternalIdThenTheExactSecond(): void
    {
        self::assertSame('withings:weight:w-1', HealthIngest::dedupeKey('withings', 'weight', '2026-12-18 08:00:00', 'w-1'));
        self::assertSame('withings:weight:20261218080000', HealthIngest::dedupeKey('withings', 'weight', '2026-12-18 08:00:00', null));
        self::assertSame(
            HealthIngest::dedupeKey('withings', 'weight', '2026-12-18 08:00:00', null),
            HealthIngest::dedupeKey('withings', 'weight', '2026-12-18 08:00:00', '')
        );
        self::assertSame('import:withings:weight:w-1', HealthIngest::importKey('withings:weight:w-1'));
        self::assertSame('manual', HealthIngest::normalizeSource(' Manual '));
        self::assertSame('manual', HealthIngest::normalizeSource('man-ual'));
        self::assertSame(
            'manual:workout:' . hash('sha256', '2026-12-15|old walk|25'),
            HealthIngest::workoutKey('manual', null, 'manual:exercise:x', '2026-12-15', 'Old walk', 25)
        );
        self::assertSame(
            HealthIngest::workoutKey('manual', null, 'manual:exercise:x', '2026-12-15', 'Old walk', 25),
            HealthIngest::workoutKey('manual', null, 'manual:exercise:x', '2026-12-15', 'Old walk', 25.0)
        );
        try {
            HealthIngest::parse(['source' => ' Manual ', 'records' => [[
                'type' => 'blood_glucose', 'start' => '2026-12-30T07:10:00-06:00', 'mg_dl' => 180,
            ]]]);
            self::fail('Parse accepted source=Manual.');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('source', $e->fields());
        }
    }

    public function testGlucoseContextAcceptsTheMealFlags(): void
    {
        self::assertSame('fasting', HealthReadings::context('fasting'));
        self::assertSame('pre_meal', HealthReadings::context('before meal'));
        self::assertSame('post_meal', HealthReadings::context('after-meal'));
        self::assertSame('bedtime', HealthReadings::context('bedtime'));
        self::assertSame('random', HealthReadings::context(''));
        self::assertSame('fasting', HealthReadings::context('RELATION_TO_MEAL_FASTING'));
        $this->expectException(ValidationException::class);
        HealthReadings::context('brunch');
    }

    public function testSnoreAndApneaAreStoredKinds(): void
    {
        self::assertSame('snore', HealthKinds::kindForType('snoring'));
        self::assertSame('apnea', HealthKinds::kindForType('sleep_apnea'));
        self::assertSame('snore_min', HealthKinds::metricForKind('snore'));
        self::assertSame('apnea_ahi', HealthKinds::metricForKind('apnea'));
        self::assertContains('snore_min', HealthKinds::METRICS);
        self::assertContains('apnea_ahi', HealthKinds::METRICS);
    }

    public function testANamedImportIsAnImportAndHealthConnectIsNot(): void
    {
        self::assertTrue(HealthIngest::isImport(['source' => 'withings']));
        self::assertTrue(HealthIngest::isImport(['source' => 'health_connect', 'import' => true]));
        self::assertFalse(HealthIngest::isImport(['source' => 'health_connect']));
        $parsed = HealthIngest::parse([
            'source' => 'health_connect',
            'records' => [[
                'type' => 'blood_glucose',
                'id' => 'gl-ctx',
                'start' => '2026-12-30T07:00:00Z',
                'mg_dl' => 95,
                'context' => 'fasting',
                'origin_pkg' => 'com.example.meter',
            ], [
                'type' => 'snore',
                'id' => 'sn-1',
                'start' => '2026-12-29T22:00:00Z',
                'end' => '2026-12-30T06:00:00Z',
                'snore_min' => 18,
            ]],
        ]);
        self::assertSame('fasting', $parsed[0]['detail']['context']);
        self::assertSame('com.example.meter', $parsed[0]['origin_pkg']);
        self::assertSame('snore', $parsed[1]['kind']);
        self::assertSame('2026-12-30', $parsed[1]['local_day']);
    }

    public function testNewHealthRoutesKeepTheHealthScopes(): void
    {
        self::assertSame('health:read', Scope::forPath('/api/v1/health/samples', false));
        self::assertSame('health:write', Scope::forPath('/api/v1/health/import', true));
        self::assertSame('health:write', Scope::forPath('/api/v1/health/readings/hide', true));
        self::assertSame('health:write', Scope::forPath('/api/v1/health/readings/restore', true));
        self::assertSame('health:read', Scope::forPath('/api/v1/health/glucose', false));
        self::assertSame('health:write', Scope::forPath('/api/v1/health/glucose', true));
        self::assertSame('health:read', Scope::forPath('/api/v1/health/sleep-nights', false));
        self::assertSame('health:write', Scope::forPath('/api/v1/health/sleep-nights', true));
        self::assertFalse(Scope::allows(['read'], 'health:write'));
        self::assertTrue(Scope::allows(['health:write'], 'health:read'));
    }
}
