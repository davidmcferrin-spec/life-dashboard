<?php

declare(strict_types=1);

namespace Dashboard\Tests\Integration;

use Dashboard\Config;
use Dashboard\Health\StravaClient;
use Dashboard\Health\StravaException;
use Dashboard\Health\StravaService;
use Dashboard\Health\StravaSettings;
use Dashboard\Support\Clock;
use Dashboard\Support\ValidationException;

final class StravaHistoryTest extends PgsqlTestCase
{
    protected function tearDown(): void
    {
        Config::overlay('APP_SECRET', null);
        parent::tearDown();
    }

    public function testHistoryGoesBackToTheFirstActivityAndCountsNothingTwice(): void
    {
        Config::overlay('APP_SECRET', 'integration-test-app-secret-value');
        $this->migrate();
        $this->db->execute('INSERT INTO users (username, email, password_hash) VALUES (?, ?, ?)', ['ada', 'ada@x', 'h']);
        $user = (int) $this->db->lastInsertId();
        // Five activities, two in the same second, and pages of at most three.
        $client = new class extends StravaClient {
            public ?int $fail = null;
            public string $usage = '1,1';

            public function activitiesBefore(string $access, int $before): array
            {
                if ($this->fail !== null) {
                    throw new StravaException('Strava said no.', $this->fail);
                }
                $all = [];
                foreach (['2026-06-01T10:00:00Z', '2024-06-01T10:00:00Z', '2021-06-01T10:00:00Z', '2021-06-01T10:00:00Z', '2019-06-01T10:00:00Z'] as $i => $start) {
                    if (strtotime($start) < $before) {
                        $all[] = ['id' => 100 + $i, 'name' => 'Walk', 'sport_type' => 'Walk', 'start_date' => $start, 'moving_time' => 1200, 'utc_offset' => -18000];
                    }
                }

                return ['status' => 200, 'json' => array_slice($all, 0, 3), 'headers' => ['x-ratelimit-usage' => $this->usage]];
            }
        };
        $service = new StravaService($this->db, new Clock('America/Chicago'), $client);
        $settings = new StravaSettings($this->db);
        $settings->saveApp(['client_id' => '12', 'client_secret' => 'sample'], $user);
        try {
            $service->history($user);
            self::fail('Not connected yet.');
        } catch (ValidationException $e) {
            self::assertSame('Connect Strava first.', $e->getMessage());
        }
        $settings->saveTokens(['access_token' => 'a', 'refresh_token' => 'r', 'expires_at' => time() + 9999], $user);

        for ($run = 0; $run < 2; $run++) {
            $before = null;
            $steps = 0;
            do {
                $step = $service->history($user, $before);
                $before = $step['before'];
                self::assertLessThan(10, ++$steps);
            } while (!$step['done']);
            self::assertSame('2019-06-01 10:00:00', $step['from']);
            self::assertSame(5, (int) $this->db->fetchScalar('SELECT count(*) FROM health_workouts WHERE user_id = ? AND authority = ?', [$user, 'strava']));
        }
        // The next normal sync still starts where it did.
        self::assertNull($this->db->fetchOne('SELECT synced_after FROM strava_state WHERE user_id = ?', [$user])['synced_after'] ?? null);

        $client->usage = '95,95';
        $step = $service->history($user);
        self::assertSame([true, false, 3], [$step['held'], $step['done'], $step['activities']]);
        $client->fail = 429;
        self::assertSame(['activities' => 0, 'from' => null, 'before' => $step['before'], 'done' => false, 'held' => true], $service->history($user, $step['before']));
        $client->fail = 401;
        $this->expectException(StravaException::class);
        $service->history($user);
    }
}
