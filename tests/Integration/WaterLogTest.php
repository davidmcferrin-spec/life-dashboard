<?php

declare(strict_types=1);

namespace Dashboard\Tests\Integration;

use Dashboard\Api\V1\Scope;
use Dashboard\Health\BridgeToken;
use Dashboard\Health\WaterLog;
use Dashboard\Support\Clock;
use Dashboard\Support\ValidationException;
use Dashboard\Tracking\Services;
use DateTimeImmutable;
use DateTimeZone;

final class WaterLogTest extends PgsqlTestCase
{
    private int $user;

    private Services $svc;

    private WaterLog $water;

    protected function setUp(): void
    {
        parent::setUp();
        $this->migrate();
        $this->db->execute("INSERT INTO users (username, email, password_hash) VALUES ('ada', 'a@x', 'h')");
        $this->user = (int) $this->db->lastInsertId();
        $this->svc = new Services($this->db, new Clock('America/Chicago', new DateTimeImmutable('2026-11-27 16:00:00', new DateTimeZone('UTC'))));
        $this->water = new WaterLog($this->svc);
    }

    protected function tearDown(): void
    {
        \Dashboard\Config::overlay('APP_SECRET', null);
        parent::tearDown();
    }

    public function testATapIsCountedOnceAndCanBeTakenBack(): void
    {
        self::assertSame(0, $this->water->today($this->user)['total_ml']);
        $first = $this->water->add($this->user, ['ml' => 250, 'client_id' => 'phone-tap-1']);
        self::assertSame([250, 250, false], [$first['total_ml'], $first['added_ml'], $first['repeated']]);
        $retry = $this->water->add($this->user, ['ml' => 250, 'client_id' => 'phone-tap-1']);
        self::assertSame([250, 0, true], [$retry['total_ml'], $retry['added_ml'], $retry['repeated']]);

        self::assertSame(750, $this->water->add($this->user, ['ml' => 500])['total_ml']);
        self::assertSame(0, $this->water->add($this->user, ['ml' => -1000])['total_ml']);
    }

    public function testTheTotalIsTheTrackerThatHomeUses(): void
    {
        $this->water->add($this->user, ['ml' => 300]);
        $metric = $this->svc->metrics->findByKey($this->user, WaterLog::KEY);
        self::assertNotNull($metric);
        $this->svc->habits->incrementDatapoint($this->user, (int) $metric['id'], null, 200.0, null, 'widget');
        self::assertSame(500, $this->water->today($this->user)['total_ml']);
        $this->svc->metrics->update($this->user, (int) $metric['id'], ['config' => ['goal' => 2500] + $metric['config']]);
        self::assertSame(2500, $this->water->today($this->user)['goal_ml']);
    }

    public function testAnOfflineTapKeepsItsDay(): void
    {
        self::assertSame(0, $this->water->add($this->user, ['ml' => 250, 'date' => '2026-11-26'])['total_ml']);
        foreach (['2026-11-01', '2026-12-05', 'soon'] as $date) {
            try {
                $this->water->add($this->user, ['ml' => 250, 'date' => $date]);
                self::fail($date . ' was accepted.');
            } catch (ValidationException $e) {
                self::assertArrayHasKey('date', $e->fields());
            }
        }
        $this->expectException(ValidationException::class);
        $this->water->add($this->user, ['ml' => 0]);
    }

    public function testThePhoneTokenReachesWaterAndTimersOnly(): void
    {
        \Dashboard\Config::overlay('APP_SECRET', 'water-test-secret-water-test-secret');
        $created = (new BridgeToken($this->db))->mint($this->user);
        $scopes = $created['scopes'] ?? $created['record']['scopes'];
        foreach ([['/api/v1/health/water', false], ['/api/v1/health/water', true], ['/api/v1/health/ingest', true], ['/api/v1/timers', false], ['/api/v1/timers/4/start', true]] as [$path, $write]) {
            self::assertTrue(Scope::allowsRequired($scopes, Scope::forPath($path, $write)), $path);
        }
        foreach (['/api/v1/todos', '/api/v1/money/summary', '/api/v1/pages'] as $path) {
            self::assertFalse(Scope::allowsRequired($scopes, Scope::forPath($path, false)), $path);
        }
    }
}
