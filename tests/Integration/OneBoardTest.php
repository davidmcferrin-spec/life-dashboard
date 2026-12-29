<?php

declare(strict_types=1);

namespace Dashboard\Tests\Integration;

use Dashboard\Health\HealthDisplay;
use Dashboard\Home\HomeBriefing;
use Dashboard\Money\MoneyOptions;
use Dashboard\Settings\PreferenceService;
use Dashboard\Settings\ToolPrefs;
use Dashboard\Support\Clock;
use Dashboard\Support\ConflictException;
use Dashboard\Support\ValidationException;
use Dashboard\Todo\TodoReminder;
use Dashboard\Todo\TodoService;
use Dashboard\Tracking\Services;
use Dashboard\Trips\TravelBoard;

/** Travel, the single envelope store, the morning reminder, and the home board. */
final class OneBoardTest extends PgsqlTestCase
{
    private int $user;

    private Services $svc;

    protected function setUp(): void
    {
        parent::setUp();
        $this->migrate();
        $this->db->execute(
            'INSERT INTO users (username, email, password_hash, is_admin) VALUES (?, ?, ?, ?)',
            ['board', 'board@example.com', 'h', 1]
        );
        $this->user = (int) $this->db->lastInsertId();
        $this->svc = Services::fromDatabase($this->db);
    }

    public function testNextTripCarriesItsPackingAndTheRestStaySeparate(): void
    {
        ToolPrefs::save($this->db, $this->user, 'trips', ['packing' => "Charger\nBadge"]);
        $soon = (new \DateTimeImmutable($this->svc->clock->today()))->modify('+3 days')->format('Y-m-d');
        $later = (new \DateTimeImmutable($soon))->modify('+30 days')->format('Y-m-d');
        $past = (new \DateTimeImmutable($soon))->modify('-30 days')->format('Y-m-d');
        $trips = $this->svc->trips;
        $trips->create($this->user, ['name' => 'Later', 'status' => 'planning', 'start_date' => $later], 't', false);
        $trips->create($this->user, ['name' => 'Next', 'status' => 'booked', 'start_date' => $soon, 'template' => true], 't', false);
        $trips->create($this->user, ['name' => 'Gone', 'status' => 'booked', 'start_date' => $past], 't', false);
        $trips->create($this->user, ['name' => 'Someday', 'status' => 'idea'], 't', false);

        $travel = new TravelBoard($this->db, $this->svc->clock, $trips, $this->svc->pages);
        $board = $travel->read($this->user);
        self::assertSame('Next', $board['next']['name']);
        self::assertSame(3, $board['next']['days_until']);
        self::assertSame(['Charger', 'Badge'], array_column($board['next']['packing'], 'text'));
        self::assertSame(['Later'], array_column($board['later'], 'name'));
        self::assertSame(['Someday'], array_column($board['ideas'], 'name'));
        self::assertSame(['Gone'], array_column($board['past'], 'name'));

        $item = $board['next']['packing'][0];
        $done = $travel->pack($this->user, (int) $board['next']['id'], ['line' => $item['line'], 'text' => 'Charger', 'done' => true], 't', false);
        self::assertTrue($done['packing'][0]['done']);
        $more = $travel->pack($this->user, (int) $board['next']['id'], ['add' => 'Boots'], 't', false);
        self::assertSame(['Charger', 'Badge', 'Boots'], array_column($more['packing'], 'text'));

        $this->expectException(ConflictException::class);
        $travel->pack($this->user, (int) $board['next']['id'], ['line' => $item['line'], 'text' => 'Something else', 'done' => true], 't', false);
    }

    public function testASinkingFundIsAnEnvelope(): void
    {
        $fund = $this->svc->plan->saveSinkingFund($this->user, ['name' => 'Tires', 'target' => 400, 'balance' => 100, 'due_on' => '2027-03-01']);
        self::assertSame(25.0, $fund['percent']);
        $envelope = $this->db->fetchOne('SELECT job_type, funded_amount FROM money_envelopes WHERE id = ?', [$fund['id']]);
        self::assertSame('sinking', $envelope['job_type']);
        $this->svc->bills->updateFunded($this->user, $fund['id'], ['funded_amount' => 200]);
        self::assertSame(200.0, $this->svc->plan->sinkingFunds($this->user)[0]['balance']);

        $this->svc->bills->saveEnvelope($this->user, ['name' => 'Beach', 'job_type' => 'trip', 'target_amount' => 10]);
        self::assertCount(1, $this->svc->plan->sinkingFunds($this->user));
        $this->svc->plan->archiveSinkingFund($this->user, $fund['id']);
        self::assertSame([], $this->svc->plan->sinkingFunds($this->user));

        $this->expectException(ValidationException::class);
        $this->svc->plan->saveSinkingFund($this->user, ['name' => 'Beach', 'target' => 5]);
    }

    public function testTheMigrationCopiesFundsOnceAndKeepsAnExistingEnvelope(): void
    {
        $this->svc->bills->saveEnvelope($this->user, ['name' => 'Taxes', 'job_type' => 'escrow', 'target_amount' => 900]);
        foreach ([['Taxes', 5], ['Roof', 50]] as [$name, $balance]) {
            $this->db->execute('INSERT INTO money_sinking_funds (user_id, name, target_amount, balance) VALUES (?, ?, 100, ?)', [$this->user, $name, $balance]);
        }
        $sql = (string) file_get_contents(dirname(__DIR__, 2) . '/database/pgsql/0086_one_envelope_store.sql');
        $copy = substr($sql, (int) strpos($sql, 'INSERT INTO'), (int) strpos($sql, 'COMMENT ON') - (int) strpos($sql, 'INSERT INTO'));
        $this->db->execute(rtrim(trim($copy), ';'));
        $this->db->execute(rtrim(trim($copy), ';'));
        $rows = $this->db->fetchAll('SELECT name, job_type, target_amount FROM money_envelopes WHERE user_id = ? ORDER BY name', [$this->user]);
        self::assertSame([['Roof', 'sinking', 100.0], ['Taxes', 'escrow', 900.0]], array_map(
            static fn (array $row): array => [$row['name'], $row['job_type'], (float) $row['target_amount']],
            $rows
        ));
    }

    public function testStepsHasOneGoal(): void
    {
        $steps = $this->svc->metrics->create($this->user, ['key' => 'steps', 'name' => 'Steps', 'kind' => 'number', 'config' => ['goal' => 8000]]);
        $display = new HealthDisplay($this->db);
        $display->save($this->user, ['goal_steps' => 9000]);
        self::assertSame(9000, (int) $this->svc->metrics->get($this->user, $steps['id'])['config']['goal']);
        $this->svc->metrics->update($this->user, $steps['id'], ['config' => ['goal' => 7000]]);
        self::assertSame(7000, $display->get($this->user)['goal_steps']);
    }

    public function testTheMorningReminderIsSentOnceAndCanBeTurnedOff(): void
    {
        $zone = 'America/Chicago';
        $at = static fn (string $time): Clock => new Clock($zone, new \DateTimeImmutable($time, new \DateTimeZone($zone)));
        TodoService::fromDatabase($this->db)->agentCreate($this->user, ['title' => 'Pay the fee', 'due_date' => '2027-02-01']);
        self::assertSame(0, (new TodoReminder($this->db, $at('2027-02-01 07:59')))->run());
        self::assertSame(1, (new TodoReminder($this->db, $at('2027-02-01 08:05')))->run());
        self::assertSame(0, (new TodoReminder($this->db, $at('2027-02-01 09:05')))->run());
        self::assertSame('1 todo due today', $this->db->fetchScalar('SELECT title FROM notifications WHERE user_id = ?', [$this->user]));
        self::assertSame(0, (new TodoReminder($this->db, $at('2027-02-02 13:00')))->run());
        (new PreferenceService($this->db))->set($this->user, TodoReminder::PREF, '0');
        self::assertSame(0, (new TodoReminder($this->db, $at('2027-02-02 08:05')))->run());
    }

    public function testAQuickTodoWorksWithoutAPersonalList(): void
    {
        $todos = TodoService::fromDatabase($this->db);
        $todos->agentCreate($this->user, ['title' => 'First']);
        $this->db->execute("UPDATE user_todo_lists SET name = 'Mine', slug = 'mine' WHERE user_id = ? AND name = 'Personal'", [$this->user]);
        self::assertNotSame('', $todos->agentCreate($this->user, ['title' => 'Second'])['category']);
    }

    public function testHomeCountsTodayAndLeavesUndatedTodosOut(): void
    {
        $todos = TodoService::fromDatabase($this->db);
        $todos->agentCreate($this->user, ['title' => 'Due', 'due_date' => $this->svc->clock->today()]);
        $todos->agentCreate($this->user, ['title' => 'Whenever']);
        $brief = HomeBriefing::fromDatabase($this->db)->assemble($this->user, true);
        $text = json_encode($brief, JSON_THROW_ON_ERROR);
        self::assertStringContainsString('"Due"', $text);
        self::assertStringNotContainsString('Whenever', $text);
        foreach (['habits', 'log', 'shopping', 'notes'] as $key) {
            self::assertArrayHasKey($key, $brief);
        }
    }

    public function testWeeklyLimitsListFoodOnceAndOtherCaps(): void
    {
        $this->svc->plan->setCategoryCap($this->user, 'Food', 300.0, null, '2026-01-01');
        $this->svc->plan->setCategoryCap($this->user, 'Hobbies', 40.0, null, '2026-01-01');
        $limits = array_column($this->svc->ledger->summary($this->user)['weekly_limits'], 'limit', 'label');
        self::assertSame(['Groceries', 'Eating out'], array_slice(array_keys($limits), 0, 2));
        self::assertSame(40.0, $limits['Hobbies']);
        self::assertArrayNotHasKey('Food', $limits);

        // Groceries and eating out have one limit, whichever screen or tool sets it.
        $this->svc->plan->setCategoryCap($this->user, 'Groceries', 180.0, null, '2026-01-01');
        self::assertSame(180.0, MoneyOptions::read($this->db, $this->user)['groceries_weekly']);
        MoneyOptions::save($this->db, $this->user, ['eating_out_weekly' => 90]);
        self::assertSame(90.0, $this->svc->plan->weeklyCap($this->user, 'Eating out', '2026-01-01'));
        $this->expectException(ValidationException::class);
        $this->svc->plan->setCategoryCap($this->user, 'Groceries', 1.0, null, '2999-01-01');
    }
}
