<?php

declare(strict_types=1);

namespace Dashboard\Tests\Unit;

use Dashboard\Api\V1\Scope;
use Dashboard\Health\HealthIngest;
use Dashboard\Health\StravaActivity;
use Dashboard\Health\StravaClient;
use Dashboard\Health\StravaService;
use Dashboard\Health\StravaWebhook;
use Dashboard\Support\ValidationException;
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
