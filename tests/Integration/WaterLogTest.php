<?php

declare(strict_types=1);

namespace Dashboard\Tests\Integration;

use Dashboard\Api\V1\Scope;
use Dashboard\Health\BridgeToken;
use Dashboard\Health\HealthBoard;
use Dashboard\Health\HealthDisplay;
use Dashboard\Health\WaterLog;
use Dashboard\Home\HomeBriefing;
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

    public function testTheUnitAndTheGoalAreTheSameEverywhere(): void
    {
        $this->water->add($this->user, ['ml' => 473]);
        $metric = $this->svc->metrics->findByKey($this->user, WaterLog::KEY);
        self::assertNotNull($metric);
        $display = new HealthDisplay($this->db);
        self::assertSame('oz', $this->water->today($this->user)['water_unit']);

        // 85 is what 2,500 ml reads as, so sending it back changes nothing.
        self::assertSame(2500, $display->save($this->user, ['goal_water' => 85, 'goal_water_unit' => 'oz', 'water_unit' => 'l'])['goal_water_ml']);
        self::assertSame('l', $this->water->today($this->user)['water_unit']);
        self::assertSame(2957, $display->save($this->user, ['goal_water' => 100, 'goal_water_unit' => 'oz'])['goal_water_ml']);
        self::assertSame(2957, $this->water->today($this->user)['goal_ml']);

        $this->svc->metrics->update($this->user, (int) $metric['id'], ['config' => ['goal' => 3000] + $metric['config']]);
        self::assertSame(3000, $display->get($this->user)['goal_water_ml']);

        $home = (new HomeBriefing($this->db, $this->svc->clock, $this->svc))->assemble($this->user);
        $shown = $home['log']['water'] ?? null;
        self::assertIsArray($shown);
        self::assertSame('0.47 of 3 L', $shown['text']);
        self::assertSame([['amount' => 250, 'label' => '0.25 L'], ['amount' => 500, 'label' => '0.5 L']], $shown['buttons']);
        $board = (new HealthBoard($this->db, $this->svc->clock))->board($this->user, 1);
        self::assertSame('Drink 3 L of water', array_column($board['reminders'], 'title', 'key')['water']);
        $display->save($this->user, ['water_unit' => 'oz']);
        $board = (new HealthBoard($this->db, $this->svc->clock))->board($this->user, 1);
        self::assertSame('16 oz logged today', array_column($board['reminders'], 'detail', 'key')['water']);

        foreach ([['water_unit' => 'cups'], ['goal_water' => 2, 'goal_water_unit' => 'oz']] as $bad) {
            try {
                $display->save($this->user, $bad);
                self::fail('A bad water setting was saved.');
            } catch (ValidationException) {
                self::assertSame(3000, $display->get($this->user)['goal_water_ml']);
            }
        }
        $this->expectException(ValidationException::class);
        $this->svc->metrics->update($this->user, (int) $metric['id'], ['unit' => 'oz']);
    }

    public function testTheMigrationTakesTheTrackersGoal(): void
    {
        $this->water->add($this->user, ['ml' => 250]);
        $this->db->execute("INSERT INTO health_display (user_id, units, goal_water_ml) VALUES (?, 'metric', 2500)", [$this->user]);
        $this->db->execute("UPDATE metrics SET config = '{\"goal\": 3000}' WHERE user_id = ? AND key = 'water_ml'", [$this->user]);
        $this->db->execute('ALTER TABLE health_display DROP COLUMN water_unit');
        $this->db->pdo()->exec((string) file_get_contents(dirname(__DIR__, 2) . '/database/pgsql/0091_water_unit.sql'));
        $saved = (new HealthDisplay($this->db))->get($this->user);
        self::assertSame(['ml', 3000], [$saved['water_unit'], $saved['goal_water_ml']]);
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
