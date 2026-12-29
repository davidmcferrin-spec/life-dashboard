<?php

declare(strict_types=1);

namespace Dashboard\Tests\Integration;

use Dashboard\Health\DrinkLog;
use Dashboard\Health\HealthDisplay;
use Dashboard\Health\WaterLog;
use Dashboard\Support\Clock;
use Dashboard\Support\ValidationException;
use Dashboard\Tracking\Services;
use DateTimeImmutable;
use DateTimeZone;

final class DrinkLogTest extends PgsqlTestCase
{
    private int $user;

    private Services $svc;

    private DrinkLog $log;

    protected function setUp(): void
    {
        parent::setUp();
        $this->migrate();
        $this->db->execute("INSERT INTO users (username, email, password_hash) VALUES ('ada', 'a@x', 'h')");
        $this->user = (int) $this->db->lastInsertId();
        // 10 AM on November 27 in Chicago.
        $this->svc = new Services($this->db, new Clock('America/Chicago', new DateTimeImmutable('2026-11-27 16:00:00', new DateTimeZone('UTC'))));
        $this->log = new DrinkLog($this->svc);
    }

    private function total(string $date = '2026-11-27'): int
    {
        $metric = $this->svc->metrics->findByKey($this->user, WaterLog::KEY);

        return (int) ($this->svc->points->valuesByDate($this->user, (int) $metric['id'], $date, $date)[$date] ?? 0);
    }

    public function testAg1IsOnceADayAndCountsAsWater(): void
    {
        $first = $this->log->add($this->user, ['kind' => 'ag1', 'client_id' => 'phone-tap-1']);
        self::assertSame([237, false, '10:00 AM'], [$first['total_ml'], $first['repeated'], $first['drinks']['ag1']['time']]);
        foreach (['phone-tap-1', 'phone-tap-2'] as $client) {
            $again = $this->log->add($this->user, ['kind' => 'ag1', 'client_id' => $client]);
            self::assertSame([237, true, $first['drink']['id']], [$again['total_ml'], $again['repeated'], $again['drink']['id']]);
        }
    }

    public function testOnlyTheFirstTwoCoffeesOfADayAreWater(): void
    {
        (new WaterLog($this->svc))->add($this->user, ['ml' => 500]);
        $ids = [];
        foreach (['09:00', '08:00', '09:30'] as $time) {
            $ids[$time] = $this->log->add($this->user, ['kind' => 'coffee', 'logged_at' => '2026-11-27T' . $time, 'ml' => 200])['drink']['id'];
        }
        self::assertSame(900, $this->total());
        $rows = array_column($this->log->today($this->user)['drinks']['entries'], 'water_ml', 'id');
        self::assertSame([200, 200, 0], [$rows[$ids['08:00']], $rows[$ids['09:00']], $rows[$ids['09:30']]]);

        // The third moves up when the first goes.
        self::assertSame(900, $this->log->delete($this->user, $ids['08:00'])['total_ml']);
        self::assertSame(700, $this->log->delete($this->user, $ids['09:00'])['total_ml']);
        self::assertSame(500, $this->log->delete($this->user, $ids['09:30'])['total_ml']);
        self::assertSame(500, $this->total(), 'Water that was poured is untouched.');
    }

    public function testMovingADrinkMovesItsWater(): void
    {
        $id = $this->log->add($this->user, ['kind' => 'coffee', 'ml' => 300])['drink']['id'];
        $this->log->add($this->user, ['kind' => 'ag1', 'logged_at' => '2026-11-26T07:00']);
        $this->log->update($this->user, $id, ['logged_at' => '2026-11-26T08:00', 'ml' => 350]);
        self::assertSame([0, 587], [$this->total(), $this->total('2026-11-26')]);
        $today = $this->log->add($this->user, ['kind' => 'ag1'])['drink']['id'];
        try {
            $this->log->update($this->user, $today, ['logged_at' => '2026-11-26T09:00']);
            self::fail('Two AG1 on one day.');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('logged_at', $e->fields());
        }
        $undo = $this->log->undo($this->user, ['client_id' => 'never-sent-1']);
        self::assertFalse($undo['removed']);
        self::assertSame(237, $this->total());
    }

    public function testTheServingIsASettingAndOldDaysAreClosed(): void
    {
        $display = new HealthDisplay($this->db);
        self::assertSame(355, $display->save($this->user, ['ag1' => 12, 'ag1_unit' => 'oz'])['ag1_ml']);
        // The form sends back the rounded number. Nothing changes.
        self::assertSame(237, $display->save($this->user, ['coffee' => 8, 'coffee_unit' => 'oz'])['coffee_ml']);
        self::assertSame(355, $this->log->add($this->user, ['kind' => 'ag1'])['total_ml']);
        foreach ([['kind' => 'tea'], ['kind' => 'coffee', 'logged_at' => '2026-11-10T08:00'], ['kind' => 'coffee', 'ml' => 0]] as $input) {
            try {
                $this->log->add($this->user, $input);
                self::fail('Accepted ' . json_encode($input));
            } catch (ValidationException $e) {
                self::assertNotSame([], $e->fields());
            }
        }
        $this->expectException(ValidationException::class);
        $display->save($this->user, ['coffee_ml' => 5000]);
    }

    public function testHistoryShowsHowSteadilyAg1IsTaken(): void
    {
        foreach (['2026-11-26T07:00', '2026-11-25T07:20', '2026-11-24T07:10', '2026-11-22T09:00'] as $at) {
            $this->log->add($this->user, ['kind' => 'ag1', 'logged_at' => $at]);
        }
        $ag1 = $this->log->history($this->user, 30)['ag1'];
        self::assertSame(['days_taken' => 4, 'streak' => 3, 'usual_time' => '7:15 AM'], $ag1);
    }
}
