<?php

declare(strict_types=1);

namespace Dashboard\Tests\Unit;

use Dashboard\Api\V1\Scope;
use Dashboard\Health\HealthIngest;
use Dashboard\Health\SameWorkout;
use Dashboard\Health\StravaActivity;
use Dashboard\Health\StravaClient;
use Dashboard\Health\StravaService;
use Dashboard\Health\StravaWebhook;
use Dashboard\Support\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class HealthIngestRulesTest extends TestCase
{
    public function testDedupeUsesTheRecordIdWhenOneIsPresent(): void
    {
        $key = HealthIngest::dedupeKey('health_connect', 'sleep', '2026-12-08 06:00:00', 'abc-123');
        self::assertSame('health_connect:sleep:abc-123', $key);
        $again = HealthIngest::dedupeKey('health_connect', 'sleep', '2026-12-09 06:00:00', 'abc-123');
        self::assertSame($key, $again);
    }

    public function testInstantKeepsTheZoneOffsetAndStoresUtc(): void
    {
        $parsed = HealthIngest::instant('2026-12-08T00:00:00-06:00', 0);
        self::assertNotNull($parsed);
        self::assertSame('2026-12-08 06:00:00', $parsed['utc']);
        self::assertSame(-360, $parsed['offset']);
        self::assertSame('2026-12-08', HealthIngest::localDay($parsed['utc'], $parsed['offset']));
    }

    public static function fractionalInstants(): array
    {
        return [
            ['2026-12-28T05:54:12.1Z', -360, '2026-12-28 05:54:12', -360],
            ['2026-12-28T05:54:12.123Z', -360, '2026-12-28 05:54:12', -360],
            ['2026-12-28T05:54:12.123456Z', 0, '2026-12-28 05:54:12', 0],
            ['2026-12-28T05:54:12.123456789Z', -360, '2026-12-28 05:54:12', -360],
            ['2026-12-28T05:54:12.1z', -360, '2026-12-28 05:54:12', -360],
            ['2026-12-28T05:54:12.123z', 0, '2026-12-28 05:54:12', 0],
            ['2026-12-28T05:54:12.123456z', -360, '2026-12-28 05:54:12', -360],
            ['2026-12-28T05:54:12.123456789z', -360, '2026-12-28 05:54:12', -360],
            ['2026-12-28T05:54:12.1-06:00', 0, '2026-12-28 11:54:12', -360],
            ['2026-12-28T05:54:12.123-06:00', -360, '2026-12-28 11:54:12', -360],
            ['2026-12-28T05:54:12.123456+00:00', -360, '2026-12-28 05:54:12', 0],
            ['2026-12-28T05:54:12.123456789-06:00', 0, '2026-12-28 11:54:12', -360],
            ['2026-12-28T05:54:12.1', -360, '2026-12-28 11:54:12', -360],
            ['2026-12-28T05:54:12.123', -360, '2026-12-28 11:54:12', -360],
            ['2026-12-28 05:54:12.123456', -360, '2026-12-28 11:54:12', -360],
            ['2026-12-28T05:54:12.123456789', 0, '2026-12-28 05:54:12', 0],
        ];
    }

    #[DataProvider('fractionalInstants')]
    public function testInstantAcceptsFractionalSeconds(string $text, int $fallback, string $utc, int $offset): void
    {
        $parsed = HealthIngest::instant($text, $fallback);
        self::assertNotNull($parsed);
        self::assertSame($utc, $parsed['utc']);
        self::assertSame($offset, $parsed['offset']);
    }

    public function testInstantZKeepsUtcClockAndFallbackOffset(): void
    {
        $parsed = HealthIngest::instant('2026-12-28T05:54:12Z', -360);
        self::assertNotNull($parsed);
        self::assertSame('2026-12-28 05:54:12', $parsed['utc']);
        self::assertSame(-360, $parsed['offset']);
        self::assertSame('2026-12-27', HealthIngest::localDay($parsed['utc'], $parsed['offset']));

        $beforeMidnight = HealthIngest::instant('2026-12-28T04:00:00.123Z', -360);
        self::assertNotNull($beforeMidnight);
        self::assertSame('2026-12-28 04:00:00', $beforeMidnight['utc']);
        self::assertSame(-360, $beforeMidnight['offset']);
        self::assertSame('2026-12-27', HealthIngest::localDay($beforeMidnight['utc'], $beforeMidnight['offset']));

        $afterMidnight = HealthIngest::instant('2026-12-28T06:00:00z', -360);
        self::assertNotNull($afterMidnight);
        self::assertSame('2026-12-28 06:00:00', $afterMidnight['utc']);
        self::assertSame(-360, $afterMidnight['offset']);
        self::assertSame('2026-12-28', HealthIngest::localDay($afterMidnight['utc'], $afterMidnight['offset']));
    }

    public function testInstantExplicitOffsetOverridesFallback(): void
    {
        $parsed = HealthIngest::instant('2026-12-28T05:54:12-05:00', -360);
        self::assertNotNull($parsed);
        self::assertSame('2026-12-28 10:54:12', $parsed['utc']);
        self::assertSame(-300, $parsed['offset']);
        self::assertSame('2026-12-28', HealthIngest::localDay($parsed['utc'], $parsed['offset']));

        $ahead = HealthIngest::instant('2026-12-28T05:54:12.123456789+05:30', -360);
        self::assertNotNull($ahead);
        self::assertSame('2026-12-28 00:24:12', $ahead['utc']);
        self::assertSame(330, $ahead['offset']);
    }

    public function testInstantRejectsBadFractionsOffsetsAndDates(): void
    {
        self::assertNull(HealthIngest::instant('2026-12-28T05:54:12.1234567890Z', -360));
        self::assertNull(HealthIngest::instant('2026-12-28T05:54:12.Z', 0));
        self::assertNull(HealthIngest::instant('2026-12-28T05:54:12+01:60', 0));
        self::assertNull(HealthIngest::instant('2026-12-28T05:54:12-00:60', 0));
        self::assertNull(HealthIngest::instant('2026-12-28T05:54:12+14:01', 0));
        self::assertNull(HealthIngest::instant('2026-12-28T05:54:12-14:01', 0));
        self::assertNull(HealthIngest::instant('2026-12-28T05:54:12+15:00', 0));
        self::assertNull(HealthIngest::instant('2026-12-28T05:54:12UTC', 0));
        self::assertNull(HealthIngest::instant('2026-12-28T05:54:12Zulu', 0));
        self::assertNull(HealthIngest::instant('2026-12-28T05:54:12+0600', 0));
        self::assertNull(HealthIngest::instant('not-a-timestamp', 0));
        self::assertNull(HealthIngest::instant('2026-02-31T00:00:00Z', 0));
        self::assertNull(HealthIngest::instant('2026-13-01T00:00:00-06:00', 0));
        self::assertNull(HealthIngest::instant('2026-12-28T24:00:00Z', 0));
        self::assertNotNull(HealthIngest::instant('2026-12-28T05:54:12.123456789-14:00', 0));
        self::assertNotNull(HealthIngest::instant('2026-12-28T05:54:12+14:00', 0));
    }

    public function testParseAndWindowsAcceptAndroidIsoInstantPayloads(): void
    {
        $rows = HealthIngest::parse([
            'source' => 'health_connect',
            'zone_offset_minutes' => -360,
            'records' => [
                [
                    'type' => 'steps',
                    'id' => 'steps-2026-12-28',
                    'start' => '2026-12-28T06:00:00.123Z',
                    'end' => '2026-12-29T06:00:00.123456789Z',
                    'zone_offset_minutes' => -360,
                    'count' => 8421,
                    'buckets' => [
                        [
                            'start' => '2026-12-28T14:00:00.1Z',
                            'end' => '2026-12-28T15:00:00.12Z',
                            'count' => 400,
                        ],
                    ],
                ],
                [
                    'type' => 'sleep',
                    'id' => 'sleep-iso',
                    'start' => '2026-12-28T04:30:00.123456Z',
                    'end' => '2026-12-28T12:00:00.123456789Z',
                    'zone_offset_minutes' => -360,
                    'stages' => [
                        [
                            'stage' => 'deep',
                            'start' => '2026-12-28T07:00:00.5Z',
                            'end' => '2026-12-28T08:00:00.50Z',
                        ],
                    ],
                ],
                [
                    'type' => 'heart_rate',
                    'start' => '2026-12-28T18:00:00.123Z',
                    'end' => '2026-12-28T18:05:00.123Z',
                    'zone_offset_minutes' => -360,
                    'mean' => 72,
                    'min' => 60,
                    'max' => 90,
                    'samples' => 4,
                ],
                [
                    'type' => 'resting_heart_rate',
                    'id' => 'rhr-iso',
                    'start' => '2026-12-28T14:00:00.123456789Z',
                    'zone_offset_minutes' => -360,
                    'bpm' => 58,
                ],
                [
                    'type' => 'weight',
                    'id' => 'w-iso',
                    'start' => '2026-12-28T13:00:00Z',
                    'zone_offset_minutes' => -360,
                    'kg' => 82.4,
                ],
            ],
        ]);
        self::assertSame(['steps_day', 'steps_bucket', 'sleep', 'heart_rate', 'resting_hr', 'weight'], array_column($rows, 'kind'));
        self::assertSame('2026-12-28 06:00:00', $rows[0]['started_at']);
        self::assertSame(-360, $rows[0]['zone_offset_minutes']);
        self::assertSame('2026-12-28', $rows[0]['local_day']);
        self::assertSame('2026-12-28 04:30:00', $rows[2]['started_at']);
        self::assertSame('2026-12-28 12:00:00', $rows[2]['ended_at']);
        self::assertSame(-360, $rows[2]['zone_offset_minutes']);
        self::assertSame('2026-12-28', $rows[2]['local_day']);
        self::assertSame(60.0, $rows[2]['detail']['deep_min']);
        self::assertSame('2026-12-28 14:00:00', $rows[4]['started_at']);
        self::assertSame('2026-12-28', $rows[4]['local_day']);

        $windows = HealthIngest::windows([
            'source' => 'health_connect',
            'replace' => [[
                'kind' => 'sleep',
                'start' => '2026-12-21T06:00:00.123456789Z',
                'end' => '2026-12-28T06:00:00.123Z',
            ]],
        ]);
        self::assertSame('sleep', $windows[0]['kind']);
        self::assertSame('2026-12-21 06:00:00', $windows[0]['start']);
        self::assertSame('2026-12-28 06:00:00', $windows[0]['end']);
    }

    public function testBatchParsesStepsSleepHeartAndWeight(): void
    {
        $rows = HealthIngest::parse([
            'source' => 'health_connect',
            'records' => [
                [
                    'type' => 'steps',
                    'id' => 'steps-2026-12-08',
                    'start' => '2026-12-08T00:00:00-06:00',
                    'end' => '2026-12-09T00:00:00-06:00',
                    'count' => 8421,
                    'buckets' => [
                        ['start' => '2026-12-08T08:00:00-06:00', 'end' => '2026-12-08T09:00:00-06:00', 'count' => 400],
                    ],
                ],
                [
                    'type' => 'sleep',
                    'id' => 'sleep-1',
                    'start' => '2026-12-07T22:30:00-06:00',
                    'end' => '2026-12-08T06:00:00-06:00',
                    'stages' => [
                        ['stage' => 'deep', 'start' => '2026-12-08T01:00:00-06:00', 'end' => '2026-12-08T02:00:00-06:00'],
                        ['stage' => 'rem', 'start' => '2026-12-08T04:00:00-06:00', 'end' => '2026-12-08T05:00:00-06:00'],
                    ],
                ],
                [
                    'type' => 'heart_rate',
                    'start' => '2026-12-08T12:00:00Z',
                    'end' => '2026-12-08T12:05:00Z',
                    'mean' => 72,
                    'min' => 60,
                    'max' => 90,
                    'samples' => 4,
                ],
                [
                    'type' => 'resting_heart_rate',
                    'id' => 'rhr-1',
                    'start' => '2026-12-08T08:00:00Z',
                    'bpm' => 58,
                ],
                [
                    'type' => 'weight',
                    'id' => 'w-1',
                    'start' => '2026-12-08T07:00:00Z',
                    'kg' => 82.4,
                ],
            ],
        ]);
        $kinds = array_column($rows, 'kind');
        self::assertSame(['steps_day', 'steps_bucket', 'sleep', 'heart_rate', 'resting_hr', 'weight'], $kinds);
        $sleep = $rows[2];
        self::assertSame('2026-12-08', $sleep['local_day']);
        self::assertSame(60.0, $sleep['detail']['deep_min']);
        self::assertSame(60.0, $sleep['detail']['rem_min']);
        self::assertSame(72.0, $rows[3]['value']);
        self::assertSame(60.0, $rows[3]['value_min']);
        self::assertSame(90.0, $rows[3]['value_max']);
    }

    public function testASecondParseOfTheSameRecordKeepsTheKey(): void
    {
        $body = [
            'source' => 'health_connect',
            'records' => [[
                'type' => 'resting_heart_rate',
                'id' => 'rhr-1',
                'start' => '2026-12-08T08:00:00Z',
                'bpm' => 58,
            ]],
        ];
        $first = HealthIngest::parse($body)[0]['dedupe_key'];
        $body['records'][0]['bpm'] = 57;
        $second = HealthIngest::parse($body)[0]['dedupe_key'];
        self::assertSame($first, $second);
    }

    public function testOversizedBatchAndBadHeartRateAreRejected(): void
    {
        $records = [];
        for ($i = 0; $i < 501; $i++) {
            $records[] = ['type' => 'weight', 'start' => '2026-12-08T07:00:00Z', 'kg' => 80];
        }
        try {
            HealthIngest::parse(['records' => $records]);
            self::fail('Expected a size error.');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('records', $e->fields());
        }
        try {
            HealthIngest::parse(['records' => [[
                'type' => 'heart_rate',
                'start' => '2026-12-08T12:00:00Z',
                'mean' => 10,
                'min' => 10,
                'max' => 10,
            ]]]);
            self::fail('Expected a range error.');
        } catch (ValidationException $e) {
            self::assertStringContainsString('out of range', $e->getMessage());
        }
    }

    public function testDeleteNeedsAnIdAndReplaceWindowIsOrdered(): void
    {
        $rows = HealthIngest::parse(['records' => [[
            'type' => 'sleep',
            'id' => 'sleep-9',
            'deleted' => true,
        ]]]);
        self::assertSame('delete', $rows[0]['op']);
        self::assertSame('health_connect:sleep:sleep-9', $rows[0]['dedupe_key']);
        $windows = HealthIngest::windows([
            'source' => 'health_connect',
            'replace' => [[
                'kind' => 'sleep',
                'start' => '2026-12-01T00:00:00Z',
                'end' => '2026-12-08T00:00:00Z',
            ]],
        ]);
        self::assertSame('sleep', $windows[0]['kind']);
        self::assertTrue($windows[0]['start'] < $windows[0]['end']);
    }

    public function testNewRecordTypesParseNormalizeAndKeepDedupeKeys(): void
    {
        $rows = HealthIngest::parse([
            'source' => 'health_connect',
            'records' => [
                ['type' => 'body_fat', 'id' => 'bf-1', 'start' => '2026-12-08T07:00:00Z', 'percent' => 18.5],
                ['type' => 'lean_body_mass', 'id' => 'lm-1', 'start' => '2026-12-08T07:00:00Z', 'kg' => 64.2],
                ['type' => 'bone_mass', 'id' => 'bn-1', 'start' => '2026-12-08T07:00:00Z', 'kg' => 3.1],
                ['type' => 'body_water', 'id' => 'bw-1', 'start' => '2026-12-08T07:00:00Z', 'kg' => 42.0],
                ['type' => 'bmr', 'id' => 'bmr-1', 'start' => '2026-12-08T07:00:00Z', 'kcal' => 1680],
                ['type' => 'height', 'id' => 'ht-1', 'start' => '2026-12-08T07:00:00Z', 'meters' => 1.78],
                ['type' => 'hrv', 'id' => 'hrv-1', 'start' => '2026-12-08T07:00:00Z', 'ms' => 42],
                ['type' => 'oxygen_saturation', 'id' => 'o2-1', 'start' => '2026-12-08T07:00:00Z', 'percent' => 97],
                ['type' => 'respiratory_rate', 'id' => 'rr-1', 'start' => '2026-12-08T07:00:00Z', 'rate' => 14],
                ['type' => 'blood_pressure', 'id' => 'bp-1', 'start' => '2026-12-08T07:00:00Z', 'systolic' => 118, 'diastolic' => 76],
                ['type' => 'body_temperature', 'id' => 'bt-1', 'start' => '2026-12-08T07:00:00Z', 'celsius' => 36.6],
                ['type' => 'skin_temperature', 'id' => 'st-1', 'start' => '2026-12-08T01:00:00Z', 'end' => '2026-12-08T06:00:00Z', 'baseline_c' => 33.4, 'delta_c' => -0.2],
                ['type' => 'basal_body_temperature', 'id' => 'bbt-1', 'start' => '2026-12-08T07:00:00Z', 'celsius' => 36.4],
                ['type' => 'vo2_max', 'id' => 'vo-1', 'start' => '2026-12-08T07:00:00Z', 'vo2' => 44.5],
                ['type' => 'blood_glucose', 'id' => 'gl-1', 'start' => '2026-12-08T07:00:00Z', 'mmol' => 5.5],
                ['type' => 'active_calories', 'id' => 'ac-1', 'start' => '2026-12-08T08:00:00Z', 'end' => '2026-12-08T09:00:00Z', 'kcal' => 220],
                ['type' => 'total_calories', 'id' => 'tc-1', 'start' => '2026-12-08T08:00:00Z', 'end' => '2026-12-08T09:00:00Z', 'kcal' => 310],
                ['type' => 'distance', 'id' => 'ds-1', 'start' => '2026-12-08T08:00:00Z', 'end' => '2026-12-08T09:00:00Z', 'meters' => 1500],
                ['type' => 'floors_climbed', 'id' => 'fl-1', 'start' => '2026-12-08T08:00:00Z', 'end' => '2026-12-08T09:00:00Z', 'floors' => 8],
                ['type' => 'hydration', 'id' => 'hy-1', 'start' => '2026-12-08T08:00:00Z', 'end' => '2026-12-08T08:05:00Z', 'liters' => 0.5],
                ['type' => 'elevation', 'id' => 'el-1', 'start' => '2026-12-08T08:00:00Z', 'end' => '2026-12-08T09:00:00Z', 'meters' => 42],
                ['type' => 'wheelchair_pushes', 'id' => 'wh-1', 'start' => '2026-12-08T08:00:00Z', 'end' => '2026-12-08T09:00:00Z', 'count' => 120],
                ['type' => 'speed', 'id' => 'sp-1', 'start' => '2026-12-08T08:00:00Z', 'end' => '2026-12-08T09:00:00Z', 'mean' => 2.4, 'min' => 1.1, 'max' => 3.2],
                ['type' => 'power', 'id' => 'pw-1', 'start' => '2026-12-08T08:00:00Z', 'end' => '2026-12-08T09:00:00Z', 'mean' => 180, 'min' => 90, 'max' => 240],
                ['type' => 'cycling_cadence', 'id' => 'cd-1', 'start' => '2026-12-08T08:00:00Z', 'end' => '2026-12-08T09:00:00Z', 'mean' => 82],
                ['type' => 'steps_cadence', 'id' => 'sc-1', 'start' => '2026-12-08T08:00:00Z', 'end' => '2026-12-08T09:00:00Z', 'mean' => 110],
                ['type' => 'nutrition', 'id' => 'nu-1', 'start' => '2026-12-08T12:00:00Z', 'end' => '2026-12-08T12:20:00Z', 'kcal' => 640, 'protein_g' => 32, 'carb_g' => 70, 'fat_g' => 18, 'fiber_g' => 8, 'sugar_g' => 12, 'sodium_g' => 1.2, 'vitamin_c_g' => 0.04, 'name' => 'Lunch', 'meal_type' => 'lunch'],
                ['type' => 'exercise', 'id' => 'ex-1', 'start' => '2026-12-08T17:00:00Z', 'end' => '2026-12-08T17:40:00Z', 'exercise_type' => 'running', 'title' => 'Evening run'],
                ['type' => 'mindfulness', 'id' => 'mf-1', 'start' => '2026-12-08T21:00:00Z', 'end' => '2026-12-08T21:12:00Z', 'session_type' => 'meditation', 'title' => 'Sit'],
                ['type' => 'planned_exercise', 'id' => 'pe-1', 'start' => '2026-12-09T07:00:00Z', 'end' => '2026-12-09T07:45:00Z', 'exercise_type' => 'walking', 'title' => 'Walk'],
            ],
        ]);
        $byKind = [];
        foreach ($rows as $row) {
            $byKind[$row['kind']] = $row;
        }
        self::assertSame(178.0, $byKind['height']['value']);
        self::assertSame(500.0, $byKind['hydration']['value']);
        self::assertEqualsWithDelta(99.1, $byKind['glucose']['value'], 0.05);
        self::assertSame(118.0, $byKind['blood_pressure']['value']);
        self::assertSame(76.0, $byKind['blood_pressure']['value_min']);
        self::assertNull($byKind['blood_pressure']['value_max']);
        self::assertNull($byKind['blood_pressure']['detail']['pulse']);
        self::assertSame(-0.2, $byKind['skin_temp']['value']);
        self::assertSame(-0.2, $byKind['skin_temp']['detail']['delta_c']);
        self::assertSame(33.4, $byKind['skin_temp']['detail']['baseline_c']);
        self::assertSame('running', $byKind['exercise']['detail']['exercise_type']);
        self::assertSame(40.0, $byKind['exercise']['detail']['duration_min']);
        self::assertSame('Lunch', $byKind['nutrition']['detail']['name']);
        self::assertSame(32.0, $byKind['nutrition']['detail']['protein_g']);
        self::assertSame(0.04, $byKind['nutrition']['detail']['vitamin_c_g']);
        self::assertSame('health_connect:body_fat:bf-1', $byKind['body_fat']['dedupe_key']);
        self::assertSame('health_connect:exercise:ex-1', $byKind['exercise']['dedupe_key']);
        $origin = HealthIngest::parse([
            'source' => 'health_connect',
            'records' => [[
                'type' => 'exercise',
                'id' => 'ex-origin',
                'start' => '2026-12-08T17:00:00Z',
                'end' => '2026-12-08T17:40:00Z',
                'exercise_type' => 'walking',
                'origin_pkg' => 'com.withings.wiscale2',
            ]],
        ]);
        self::assertSame('com.withings.wiscale2', $origin[0]['detail']['origin_pkg']);
        $windows = HealthIngest::windows([
            'source' => 'health_connect',
            'replace' => [
                ['kind' => 'glucose', 'start' => '2026-12-01T00:00:00Z', 'end' => '2026-12-08T00:00:00Z'],
                ['kind' => 'exercise', 'start' => '2026-12-01T00:00:00Z', 'end' => '2026-12-08T00:00:00Z'],
                ['kind' => 'nutrition', 'start' => '2026-12-01T00:00:00Z', 'end' => '2026-12-08T00:00:00Z'],
            ],
        ]);
        self::assertSame(['glucose', 'exercise', 'nutrition'], array_column($windows, 'kind'));
    }

    public function testNewRecordRangesAreRejected(): void
    {
        $oxygen = HealthIngest::parseBatch(['records' => [[
            'type' => 'oxygen_saturation',
            'start' => '2026-12-08T07:00:00Z',
            'percent' => 20,
        ]]]);
        self::assertSame([], $oxygen['records']);
        self::assertSame(1, $oxygen['rejected']);
        $pressure = HealthIngest::parseBatch(['records' => [[
            'type' => 'blood_pressure',
            'start' => '2026-12-08T07:00:00Z',
            'systolic' => 110,
            'diastolic' => 120,
        ]]]);
        self::assertSame([], $pressure['records']);
        self::assertSame(1, $pressure['rejected']);
        $withPulse = HealthIngest::parse([
            'source' => 'health_connect',
            'records' => [[
                'type' => 'blood_pressure',
                'id' => 'bp-pulse',
                'start' => '2026-12-08T07:00:00Z',
                'systolic' => 156,
                'diastolic' => 108,
                'pulse' => 74,
            ]],
        ]);
        self::assertSame(74.0, $withPulse[0]['value_max']);
        self::assertSame(74.0, $withPulse[0]['detail']['pulse']);
        $heart = HealthIngest::parse([
            'source' => 'samsung_health',
            'records' => [[
                'type' => 'blood_pressure',
                'start' => '2026-12-08T07:00:00Z',
                'systolic' => 156,
                'diastolic' => 108,
                'heart_rate' => 74,
            ]],
        ]);
        self::assertSame(74.0, $heart[0]['detail']['pulse']);
    }

    public function testUnknownRecordTypesStayAHardError(): void
    {
        try {
            HealthIngest::parseBatch(['records' => [[
                'type' => 'not_a_health_type',
                'start' => '2026-12-08T07:00:00Z',
                'value' => 1,
            ]]]);
            self::fail('Expected an unknown type error.');
        } catch (ValidationException $e) {
            self::assertStringContainsString('unknown type', strtolower($e->getMessage()));
        }
    }

    public function testMicronutrientsKeepMicrogramPrecision(): void
    {
        $rows = HealthIngest::parse(['records' => [[
            'type' => 'nutrition',
            'id' => 'nu-micro',
            'start' => '2026-12-08T12:00:00Z',
            'end' => '2026-12-08T12:20:00Z',
            'kcal' => 10,
            'vitamin_d_g' => 0.0000004,
            'vitamin_b12_g' => 0.0000024,
        ]]]);
        self::assertSame(0.0000004, $rows[0]['detail']['vitamin_d_g']);
        self::assertSame(0.0000024, $rows[0]['detail']['vitamin_b12_g']);
    }

    public function testUserStringsStayValidUtf8WhenClipped(): void
    {
        $title = str_repeat('é', 90);
        $rows = HealthIngest::parse(['records' => [[
            'type' => 'exercise',
            'id' => 'ex-utf',
            'start' => '2026-12-08T17:00:00Z',
            'end' => '2026-12-08T17:40:00Z',
            'exercise_type' => 'running',
            'title' => $title,
            'notes' => str_repeat('ñ', 210),
        ]]]);
        self::assertSame(80, mb_strlen($rows[0]['detail']['title'], 'UTF-8'));
        self::assertSame(200, mb_strlen($rows[0]['detail']['notes'], 'UTF-8'));
        self::assertNotFalse(json_encode($rows[0]['detail']));
    }

    public function testHealthReadStaysOnExistingTokensAndIngestDoesNot(): void
    {
        $read = Scope::normalize(['read']);
        $write = Scope::normalize(['write']);
        self::assertContains('health:read', $read);
        self::assertNotContains('health:write', $read);
        self::assertContains('health:read', $write);
        self::assertNotContains('health:write', $write);
        self::assertNotContains('strava:read', $read);
        self::assertNotContains('strava:read', $write);
        self::assertNotContains('strava:write', $write);
        self::assertTrue(Scope::allows(['*'], 'health:read'));
        self::assertTrue(Scope::allows($read, 'health:read'));
        self::assertTrue(Scope::allows($write, 'health:read'));
        self::assertTrue(Scope::allows(['*'], Scope::forPath('/api/v1/health/status', false)));
        self::assertTrue(Scope::allows($read, Scope::forPath('/api/v1/health/sleep', false)));
        self::assertFalse(Scope::allows(['*'], 'health:write'));
        self::assertFalse(Scope::allows($read, 'health:write'));
        self::assertFalse(Scope::allows($write, 'health:write'));
        self::assertFalse(Scope::allows(['*'], Scope::forPath('/api/v1/health/ingest', true)));
        self::assertFalse(Scope::allows($write, Scope::forPath('/api/v1/health/ingest', true)));
        self::assertSame(['health:read'], Scope::normalize(['health:read']));
        self::assertSame(['todos:read', 'health:read'], Scope::normalize(['todos:read', 'health:read']));
        self::assertSame(['todos:read'], Scope::normalize(['todos:read']));
        self::assertSame(['health:write'], Scope::normalize(['health:write']));
        self::assertTrue(Scope::allows(['health:write'], 'health:read'));
        self::assertTrue(Scope::allows(['health:write'], Scope::forPath('/api/v1/health/ingest', true)));
        self::assertFalse(Scope::allows(['*'], 'strava:read'));
        self::assertFalse(Scope::allows(['*'], 'strava:write'));
        self::assertFalse(Scope::allows($write, 'strava:write'));
        self::assertSame('health:read', Scope::forPath('/api/v1/health/status', false));
        self::assertSame('health:write', Scope::forPath('/api/v1/health/ingest', true));
        self::assertSame('strava:read', Scope::forPath('/api/v1/strava/activities', false));
        self::assertSame('strava:write', Scope::forPath('/api/v1/strava/sync', true));
    }

    public function testStarKeepsExplicitScopesAndStillGrantsHealthRead(): void
    {
        $normalized = Scope::normalize([
            '*',
            'health:read',
            'sonarr:read',
            'pages:bulk',
            'health:write',
            'strava:read',
            'strava:write',
            'agents:read',
            'agents:write',
        ]);
        self::assertSame([
            '*',
            'sonarr:read',
            'pages:bulk',
            'health:write',
            'strava:read',
            'strava:write',
            'agents:read',
            'agents:write',
        ], $normalized);
        self::assertTrue(Scope::allows($normalized, 'health:read'));
        self::assertFalse(Scope::allows(['*'], 'health:write'));
        self::assertFalse(Scope::allows(['*'], 'strava:read'));
        self::assertFalse(Scope::allows(['*'], 'strava:write'));
        self::assertFalse(Scope::allows(['*'], 'agents:read'));
        self::assertFalse(Scope::allows(['*'], 'agents:write'));
        self::assertFalse(Scope::allows(['todos:read'], 'health:read'));
        self::assertTrue(Scope::allows(['todos:read', 'health:read'], 'health:read'));
        $coreRead = [];
        $coreWrite = [];
        foreach (Scope::CORE as $area) {
            $coreRead[] = $area . ':read';
            $coreWrite[] = $area . ':write';
        }
        self::assertTrue(Scope::allows($coreRead, 'health:read'));
        self::assertTrue(Scope::allows($coreWrite, 'health:read'));
        self::assertFalse(Scope::allows($coreRead, 'health:write'));
        self::assertFalse(Scope::allows($coreWrite, 'strava:read'));
    }

    public function testWebhookEventsNeedTheStoredSubscription(): void
    {
        self::assertFalse(StravaService::sameSubscription(null, 4));
        self::assertFalse(StravaService::sameSubscription(4, null));
        self::assertFalse(StravaService::sameSubscription(4, 5));
        self::assertFalse(StravaService::sameSubscription(4, 'nope'));
        self::assertTrue(StravaService::sameSubscription(4, 4));
        self::assertTrue(StravaService::sameSubscription(4, '4'));
    }

    public function testStravaActivityMapsTheFieldsWeStore(): void
    {
        $row = StravaActivity::fromApi([
            'id' => 99,
            'name' => 'Morning ride',
            'sport_type' => 'Ride',
            'start_date' => '2026-12-08T14:00:00Z',
            'moving_time' => 3600,
            'distance' => 32186.8,
            'total_elevation_gain' => 120.5,
            'average_heartrate' => 142,
        ]);
        self::assertNotNull($row);
        self::assertSame('strava:99', $row['dedupe_key']);
        self::assertSame('ride', $row['sport']);
        self::assertSame(60.0, $row['minutes']);
        self::assertSame(32186.8, $row['distance_m']);
        self::assertSame(142.0, $row['avg_hr']);
        self::assertSame('strava', $row['authority']);
        $again = StravaActivity::fromApi([
            'id' => 99,
            'name' => 'Morning ride',
            'type' => 'Ride',
            'start_date' => '2026-12-08T14:00:00Z',
            'moving_time' => 1800,
        ]);
        self::assertSame($row['dedupe_key'], $again['dedupe_key']);
        // An evening ride belongs to the day it was where it was ridden.
        $evening = StravaActivity::fromApi(['id' => 5, 'start_date' => '2026-12-09T01:00:00Z', 'utc_offset' => -21600.0]);
        self::assertSame(['2026-12-09 01:00:00', -360], [$evening['started_at'], $evening['zone_offset_minutes']]);
    }

    public function testAWorkoutFromStravaAndThePhoneShowsOnce(): void
    {
        $row = static fn (string $authority, string $start, ?string $end, ?float $minutes = null): array => ['authority' => $authority, 'started_at' => '2026-12-08 ' . $start, 'ended_at' => $end === null ? null : '2026-12-08 ' . $end, 'minutes' => $minutes];
        $strava = $row('strava', '14:00:00', '15:00:00');
        $later = $row('samsung', '15:10:00', '15:40:00');
        $manual = $row('manual', '14:00:00', null, 60.0);
        $open = $row('health_connect', '14:00:00', null);
        self::assertSame(
            [$strava, $later, $manual, $open],
            SameWorkout::once([$row('health_connect', '13:58:00', '15:05:00'), $strava, $row('samsung', '14:01:00', null, 55.0), $later, $manual, $open])
        );
        self::assertCount(2, SameWorkout::once([$later, $manual]));

        // Several apps wrote one walk to the phone: the same times, and rounded ones. The longest stays, in its place.
        $walk = $row('health_connect', '16:41:12', '16:54:00');
        $long = $row('health_connect', '16:41:00', '17:13:00');
        $next = $row('health_connect', '17:12:00', '17:30:00');
        self::assertSame([$later, $long, $next], SameWorkout::once([$later, $walk, $walk, $long, $next]));
        self::assertSame([$walk], SameWorkout::once([$walk, $walk, $walk]));
        $midnight = ['authority' => 'health_connect', 'started_at' => '2026-12-08 23:50:00', 'ended_at' => '2026-12-09 00:20:00', 'minutes' => 30.0];
        $after = ['authority' => 'samsung', 'started_at' => '2026-12-09 00:00:00', 'ended_at' => '2026-12-09 00:19:00', 'minutes' => 19.0];
        self::assertSame([$midnight], SameWorkout::once([$after, $midnight]));
    }

    public function testWebhookChallengeMatchesTheVerifyToken(): void
    {
        $query = 'hub.mode=subscribe&hub.challenge=abc_123&hub.verify_token=secret-token';
        self::assertSame('abc_123', StravaWebhook::challenge($query, 'secret-token'));
        self::assertNull(StravaWebhook::challenge($query, 'other'));
        self::assertSame('abc', StravaWebhook::challenge('hub_mode=subscribe&hub_challenge=abc&hub_verify_token=secret-token', 'secret-token'));
        self::assertFalse(StravaClient::rateLimited(['x-ratelimit-usage' => '10,20']));
        self::assertTrue(StravaClient::rateLimited(['x-ratelimit-usage' => '90,10']));
        self::assertTrue(StravaClient::rateLimited(['x-ratelimit-usage' => '1,900']));
    }
}
