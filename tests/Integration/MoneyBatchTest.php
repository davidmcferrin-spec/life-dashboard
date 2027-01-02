<?php

declare(strict_types=1);

namespace Dashboard\Tests\Integration;

use Dashboard\Automation\Actions;
use Dashboard\Automation\Known;
use Dashboard\Settings\ToolSettings;
use Dashboard\Support\Clock;
use Dashboard\Support\ForbiddenException;
use Dashboard\Support\ValidationException;
use Dashboard\Tracking\Services;

final class MoneyBatchTest extends PgsqlTestCase
{
    private int $user;

    private Services $svc;

    protected function setUp(): void
    {
        parent::setUp();
        $this->migrate();
        $this->db->execute(
            'INSERT INTO users (username, email, password_hash) VALUES (?, ?, ?)',
            ['ada', 'ada@x', 'h']
        );
        $this->user = (int) $this->db->lastInsertId();
        $this->svc = new Services(
            $this->db,
            new Clock('America/Chicago', new \DateTimeImmutable('2026-11-22 18:00:00', new \DateTimeZone('UTC')))
        );
    }

    public function testSummarySurfacesStaleBalances(): void
    {
        $account = $this->svc->money->createAccount($this->user, [
            'name' => 'Citi', 'kind' => 'checking', 'balance' => 800,
        ]);
        $this->db->execute(
            'UPDATE money_accounts SET last_synced_at = ? WHERE id = ?',
            ['2026-11-20 18:00:00', $account['id']]
        );
        $summary = $this->svc->ledger->summary($this->user);
        self::assertTrue($summary['stale']);
        self::assertTrue($summary['freshness']['stale']);
        self::assertSame('2026-11-20 18:00:00', $summary['last_balance_at']);
        self::assertSame('Citi', $summary['stale_accounts'][0]['name']);
        self::assertSame('Citi', $summary['freshness']['stale_accounts'][0]['name']);
    }

    public function testSafeToSpendSubtractsBillsAndTheCitiFloor(): void
    {
        $citi = $this->svc->money->createAccount($this->user, [
            'name' => 'Citi Checking', 'kind' => 'checking', 'balance' => 1000,
        ]);
        $this->svc->bills->savePayday($this->user, [
            'cadence' => 'biweekly',
            'next_on' => '2026-11-27',
            'paycheck_amount' => 2000,
        ]);
        $this->svc->bills->saveBill($this->user, [
            'name' => 'Internet', 'amount' => 80, 'cadence' => 'monthly', 'due_day' => 25,
        ]);
        $pressure = $this->svc->bills->pressure($this->user);
        $safe = $pressure['safe_to_spend'];
        self::assertEqualsWithDelta(1000.0, $safe['balance'], 0.001);
        self::assertEqualsWithDelta(160.0, $safe['bills_before_payday'], 0.001);
        self::assertEqualsWithDelta(250.0, $safe['floor'], 0.001);
        self::assertSame((int) $citi['id'], $safe['floor_account_id']);
        self::assertEqualsWithDelta(590.0, $safe['result'], 0.001);
        $summary = $this->svc->ledger->summary($this->user);
        self::assertEqualsWithDelta(590.0, $summary['safe_to_spend']['result'], 0.001);

        $this->svc->ledger->saveOptions($this->user, [
            'floor_amount' => 100,
            'floor_account_id' => $citi['id'],
        ]);
        $again = $this->svc->bills->pressure($this->user)['safe_to_spend'];
        self::assertEqualsWithDelta(100.0, $again['floor'], 0.001);
        self::assertEqualsWithDelta(740.0, $again['result'], 0.001);
    }

    public function testBulkMarkPaidDefaultsToDryRunAndAuditsWhenApplied(): void
    {
        $bill = $this->svc->bills->saveBill($this->user, [
            'name' => 'Power', 'amount' => 40, 'cadence' => 'monthly', 'due_day' => 3,
        ]);
        $preview = $this->svc->bills->markPaidBulk($this->user, [
            'items' => [['bill_id' => $bill['id'], 'cycle_due_on' => '2026-11-03']],
        ], 'user', 'mark_bills_paid');
        self::assertTrue($preview['dry_run']);
        self::assertTrue($preview['results'][0]['ok']);
        self::assertFalse($preview['results'][0]['applied']);
        self::assertSame(0, (int) $this->db->fetchScalar(
            'SELECT COUNT(*) FROM money_bill_cycles WHERE bill_id = ?',
            [$bill['id']]
        ));

        $applied = $this->svc->bills->markPaidBulk($this->user, [
            'items' => [['bill_id' => $bill['id'], 'cycle_due_on' => '2026-11-03']],
            'dry_run' => false,
        ], 'user', 'mark_bills_paid');
        self::assertFalse($applied['dry_run']);
        self::assertTrue($applied['results'][0]['applied']);
        self::assertSame('paid', (string) $this->db->fetchScalar(
            'SELECT status FROM money_bill_cycles WHERE bill_id = ?',
            [$bill['id']]
        ));
        self::assertGreaterThan(0, (int) $this->db->fetchScalar(
            "SELECT COUNT(*) FROM audit_events WHERE user_id = ? AND detail->>'entity' = 'bill' AND (detail->>'bulk') = 'true'",
            [$this->user]
        ));
        self::assertSame(0, (int) $this->db->fetchScalar(
            'SELECT COUNT(*) FROM money_transactions WHERE user_id = ?',
            [$this->user]
        ));
    }

    public function testChangingDueDayDoesNotInventAPastCycle(): void
    {
        $bill = $this->svc->bills->saveBill($this->user, [
            'name' => 'Internet', 'amount' => 80, 'cadence' => 'monthly', 'due_day' => 15,
        ]);
        self::assertSame('past_due', $bill['status']);
        self::assertSame('2026-11-15', $bill['cycle_due_on']);

        $after = $this->svc->bills->updateBill($this->user, (int) $bill['id'], ['due_day' => 1]);
        self::assertSame(1, $after['due_day']);
        self::assertSame(0, $after['past_due_count']);
        self::assertNotSame('past_due', $after['status']);
        self::assertNotSame('2026-11-01', $after['cycle_due_on']);
        self::assertSame('2026-12-01', $after['next_due_on']);
        self::assertSame(0, (int) $this->db->fetchScalar(
            'SELECT COUNT(*) FROM money_bill_cycles WHERE bill_id = ?',
            [$bill['id']]
        ));
    }

    public function testFoodWeekSplitUsesTheCategoryIdWhenTheTextDoesNot(): void
    {
        $account = $this->svc->money->createAccount($this->user, [
            'name' => 'Citi', 'kind' => 'checking', 'balance' => 400,
        ]);
        $grocery = $this->svc->money->addTransaction($this->user, [
            'account_id' => $account['id'],
            'amount' => -40,
            'date' => '2026-11-24',
            'payee' => 'Market',
            'category' => 'Groceries',
        ]);
        $this->svc->money->addTransaction($this->user, [
            'account_id' => $account['id'],
            'amount' => -20,
            'date' => '2026-11-24',
            'payee' => 'Diner',
            'category' => 'Eating out',
        ]);
        $this->db->execute(
            'UPDATE money_transactions SET category = ? WHERE id = ?',
            ['Uncategorized', $grocery['id']]
        );
        $week = $this->svc->ledger->foodWeekTotals($this->user, '2026-11-25');
        self::assertEqualsWithDelta(40.0, $week['groceries']['spent'], 0.001);
        self::assertEqualsWithDelta(20.0, $week['eating_out']['spent'], 0.001);
        $summary = $this->svc->ledger->summary($this->user);
        self::assertEqualsWithDelta(40.0, $summary['food_week']['groceries']['spent'], 0.001);
        self::assertEqualsWithDelta(20.0, $summary['food_week']['eating_out']['spent'], 0.001);
    }

    public function testBulkBalancesAreIdempotentAndClearStale(): void
    {
        $account = $this->svc->money->createAccount($this->user, [
            'name' => 'Citi', 'kind' => 'checking', 'balance' => 100,
        ]);
        $this->db->execute(
            'UPDATE money_accounts SET last_synced_at = ? WHERE id = ?',
            ['2026-11-20 18:00:00', $account['id']]
        );
        self::assertTrue($this->svc->money->account($this->user, (int) $account['id'])['stale']);

        $preview = $this->svc->money->setBalances($this->user, [
            'items' => [[
                'account_id' => $account['id'],
                'balance' => 250,
                'as_of' => '2026-11-22 18:00:00',
            ]],
        ], 'user', 'set_account_balances');
        self::assertTrue($preview['dry_run']);
        self::assertEqualsWithDelta(100.0, (float) $this->svc->money->account($this->user, (int) $account['id'])['balance'], 0.001);

        $applied = $this->svc->money->setBalances($this->user, [
            'items' => [[
                'name' => 'Citi',
                'balance' => 250,
                'as_of' => '2026-11-22 18:00:00',
            ]],
            'dry_run' => false,
        ], 'user', 'set_account_balances');
        self::assertTrue($applied['results'][0]['applied']);
        self::assertFalse($applied['results'][0]['stale']);
        $fresh = $this->svc->money->account($this->user, (int) $account['id']);
        self::assertEqualsWithDelta(250.0, (float) $fresh['balance'], 0.001);
        self::assertFalse($fresh['stale']);
        self::assertFalse($this->svc->ledger->summary($this->user)['stale']);

        $again = $this->svc->money->setBalances($this->user, [
            'items' => [[
                'account_id' => $account['id'],
                'balance' => 250,
                'as_of' => '2026-11-22 18:00:00',
            ]],
            'dry_run' => false,
        ], 'user', 'set_account_balances');
        self::assertTrue($again['results'][0]['unchanged']);
        self::assertFalse($again['results'][0]['applied']);
        self::assertGreaterThan(0, (int) $this->db->fetchScalar(
            "SELECT COUNT(*) FROM audit_events WHERE user_id = ? AND detail->>'entity' = 'account' AND (detail->>'bulk') = 'true'",
            [$this->user]
        ));
    }

    public function testBulkMoneyAutomationStepsStayDryRunUntilTurnedOff(): void
    {
        $bill = $this->svc->bills->saveBill($this->user, [
            'name' => 'Power', 'amount' => 40, 'cadence' => 'monthly', 'due_day' => 3,
        ]);
        $known = new Known($this->db, $this->user, null, static fn (string $scope): bool => true);
        $saved = Actions::clean([
            'do' => 'mark_bills_paid',
            'items' => json_encode([['bill_id' => $bill['id'], 'cycle_due_on' => '2026-11-03']]),
        ], $known);
        self::assertTrue($saved['dry_run']);

        $actions = new Actions($this->db, $this->svc->clock);
        $preview = $actions->run($this->user, [
            'do' => 'mark_bills_paid',
            'items' => json_encode([['bill_id' => $bill['id'], 'cycle_due_on' => '2026-11-03']]),
        ], 'test');
        self::assertTrue($preview['dry_run']);
        self::assertSame(0, (int) $this->db->fetchScalar(
            'SELECT COUNT(*) FROM money_bill_cycles WHERE bill_id = ?',
            [$bill['id']]
        ));

        $settings = (new ToolSettings($this->db))->get($this->user, 'money', ['money:read', 'money:write']);
        self::assertSame('', $settings['values']['floor_account_id']);
        self::assertSame('', $settings['values']['floor_amount']);

        $reading = $known->reading(['key' => 'money|balances|stale'], 'triggers');
        self::assertSame('money|balances|stale', $reading['key']);
        $safe = $known->reading(['key' => 'money|safe_to_spend|amount'], 'triggers');
        self::assertSame('money|safe_to_spend|amount', $safe['key']);
        $late = $known->reading(['key' => 'money|bills|past_due_count'], 'triggers');
        self::assertSame('money|bills|past_due_count', $late['key']);
    }

    public function testSetBalancesSkipsAPlaidAccount(): void
    {
        $account = $this->svc->money->createAccount($this->user, [
            'name' => 'Linked checking', 'kind' => 'checking', 'balance' => 400,
        ]);
        $this->db->execute(
            "UPDATE money_accounts SET sync_provider = 'plaid', last_synced_at = ? WHERE id = ?",
            ['2026-11-22 12:00:00', $account['id']]
        );
        $result = $this->svc->money->setBalances($this->user, [
            'items' => [[
                'account_id' => $account['id'],
                'balance' => 10,
                'as_of' => '2026-11-22 18:00:00',
            ]],
            'dry_run' => false,
        ], 'user', 'set_account_balances');
        self::assertFalse($result['results'][0]['ok']);
        self::assertNotSame('', (string) ($result['results'][0]['error'] ?? ''));
        $fresh = $this->svc->money->account($this->user, (int) $account['id']);
        self::assertEqualsWithDelta(400.0, (float) $fresh['balance'], 0.001);
        self::assertSame('2026-11-22 12:00:00', $fresh['last_synced_at']);
        self::assertSame('plaid', $fresh['sync_provider']);
    }

    public function testBalanceAsOfWithAnOffsetIsStoredInUtc(): void
    {
        $account = $this->svc->money->createAccount($this->user, [
            'name' => 'Cash', 'kind' => 'cash', 'balance' => 50,
        ]);
        $this->db->execute(
            'UPDATE money_accounts SET last_synced_at = ? WHERE id = ?',
            ['2026-11-21 18:00:00', $account['id']]
        );
        $applied = $this->svc->money->setBalances($this->user, [
            'items' => [[
                'account_id' => $account['id'],
                'balance' => 75,
                'as_of' => '2026-11-22T11:00:00-06:00',
            ]],
            'dry_run' => false,
        ], 'user', 'set_account_balances');
        self::assertTrue($applied['results'][0]['ok']);
        self::assertTrue($applied['results'][0]['applied']);
        self::assertSame('2026-11-22 17:00:00', $applied['results'][0]['as_of']);
        self::assertSame('2026-11-22 17:00:00', $this->svc->money->account($this->user, (int) $account['id'])['last_synced_at']);
    }

    public function testCitiFloorIgnoresCitizensAndSeveralCitiAccounts(): void
    {
        $this->svc->money->createAccount($this->user, [
            'name' => 'Citizens Checking', 'kind' => 'checking', 'institution' => 'Citizens Bank', 'balance' => 900,
        ]);
        $none = $this->svc->bills->pressure($this->user)['safe_to_spend'];
        self::assertNull($none['floor']);
        self::assertNull($none['floor_account_id']);

        $this->svc->money->createAccount($this->user, [
            'name' => 'Citi Checking', 'kind' => 'checking', 'institution' => 'Citibank', 'balance' => 800,
        ]);
        $one = $this->svc->bills->pressure($this->user)['safe_to_spend'];
        self::assertEqualsWithDelta(250.0, $one['floor'], 0.001);
        self::assertNotNull($one['floor_account_id']);

        $this->svc->money->createAccount($this->user, [
            'name' => 'Citi bills', 'kind' => 'checking', 'institution' => 'Citi', 'balance' => 200,
        ]);
        $many = $this->svc->bills->pressure($this->user)['safe_to_spend'];
        self::assertNull($many['floor']);
        self::assertNull($many['floor_account_id']);
    }

    public function testBulkMoneyWritesStayOnTheCallersOwnRows(): void
    {
        $this->db->execute(
            'INSERT INTO users (username, email, password_hash) VALUES (?, ?, ?)',
            ['bea', 'bea@x', 'h']
        );
        $other = (int) $this->db->lastInsertId();
        $theirs = $this->svc->money->createAccount($other, [
            'name' => 'Bea checking', 'kind' => 'checking', 'balance' => 300,
        ]);
        $theirBill = $this->svc->bills->saveBill($other, [
            'name' => 'Bea power', 'amount' => 40, 'cadence' => 'monthly', 'due_day' => 3,
        ]);

        $paid = $this->svc->bills->markPaidBulk($this->user, [
            'items' => [['bill_id' => $theirBill['id'], 'cycle_due_on' => '2026-11-03']],
            'dry_run' => false,
        ], 'user', 'mark_bills_paid');
        self::assertFalse($paid['results'][0]['ok']);
        self::assertSame(0, (int) $this->db->fetchScalar(
            'SELECT COUNT(*) FROM money_bill_cycles WHERE bill_id = ?',
            [$theirBill['id']]
        ));

        $balances = $this->svc->money->setBalances($this->user, [
            'items' => [[
                'account_id' => $theirs['id'],
                'balance' => 1,
                'as_of' => '2026-11-22 18:00:00',
            ]],
            'dry_run' => false,
        ], 'user', 'set_account_balances');
        self::assertFalse($balances['results'][0]['ok']);
        self::assertEqualsWithDelta(300.0, (float) $this->svc->money->account($other, (int) $theirs['id'])['balance'], 0.001);

        try {
            $this->svc->ledger->saveOptions($this->user, ['floor_account_id' => $theirs['id']]);
            self::fail('A floor account from another user must be refused.');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('floor_account_id', $e->fields());
        }
    }

    public function testOlderAsOfIsSkippedAndAPaidCycleCanBeMarkedAgain(): void
    {
        $account = $this->svc->money->createAccount($this->user, [
            'name' => 'Wallet', 'kind' => 'cash', 'balance' => 20,
        ]);
        $this->svc->money->setBalances($this->user, [
            'items' => [[
                'account_id' => $account['id'],
                'balance' => 40,
                'as_of' => '2026-11-22 18:00:00',
            ]],
            'dry_run' => false,
        ], 'user', 'set_account_balances');
        $older = $this->svc->money->setBalances($this->user, [
            'items' => [[
                'account_id' => $account['id'],
                'balance' => 5,
                'as_of' => '2026-11-21 18:00:00',
            ]],
            'dry_run' => false,
        ], 'user', 'set_account_balances');
        self::assertTrue($older['results'][0]['skipped_older']);
        self::assertFalse($older['results'][0]['applied']);
        self::assertEqualsWithDelta(40.0, (float) $this->svc->money->account($this->user, (int) $account['id'])['balance'], 0.001);

        $bill = $this->svc->bills->saveBill($this->user, [
            'name' => 'Water', 'amount' => 30, 'cadence' => 'monthly', 'due_day' => 3,
        ]);
        $this->svc->bills->markPaidBulk($this->user, [
            'items' => [['bill_id' => $bill['id'], 'cycle_due_on' => '2026-11-03']],
            'dry_run' => false,
        ], 'user', 'mark_bills_paid');
        $again = $this->svc->bills->markPaidBulk($this->user, [
            'items' => [['bill_id' => $bill['id'], 'cycle_due_on' => '2026-11-03']],
            'dry_run' => false,
        ], 'user', 'mark_bills_paid');
        self::assertTrue($again['results'][0]['unchanged']);
        self::assertFalse($again['results'][0]['applied']);
        self::assertSame(1, (int) $this->db->fetchScalar(
            'SELECT COUNT(*) FROM money_bill_cycles WHERE bill_id = ?',
            [$bill['id']]
        ));
    }

    public function testSafeToSpendCanBeNegativeAndAPaidCycleSurvivesADueDayChange(): void
    {
        $this->svc->money->createAccount($this->user, [
            'name' => 'Wallet', 'kind' => 'cash', 'balance' => 20,
        ]);
        $this->svc->bills->saveBill($this->user, [
            'name' => 'Rent', 'amount' => 80, 'cadence' => 'monthly', 'due_day' => 25,
        ]);
        $safe = $this->svc->bills->pressure($this->user)['safe_to_spend'];
        self::assertLessThan(0, $safe['result']);

        $bill = $this->svc->bills->saveBill($this->user, [
            'name' => 'Internet', 'amount' => 80, 'cadence' => 'monthly', 'due_day' => 15,
        ]);
        $this->svc->bills->markCycle($this->user, (int) $bill['id'], [
            'cycle_due_on' => '2026-11-15',
            'status' => 'paid',
        ]);
        $this->svc->bills->updateBill($this->user, (int) $bill['id'], ['due_day' => 1]);
        self::assertSame('paid', (string) $this->db->fetchScalar(
            'SELECT status FROM money_bill_cycles WHERE bill_id = ? AND cycle_due_on = ?',
            [$bill['id'], '2026-11-15']
        ));
        $history = $this->svc->bills->bill($this->user, (int) $bill['id']);
        self::assertSame('2026-11-15', $history['cycles'][0]['cycle_due_on']);
        self::assertSame('paid', $history['cycles'][0]['status']);
    }

    public function testMoneyAutomationStepsNeedMoneyWrite(): void
    {
        $known = new Known($this->db, $this->user, null, static fn (string $scope): bool => $scope !== 'money:write');
        try {
            Actions::clean([
                'do' => 'mark_bills_paid',
                'items' => '[{"bill_id":1}]',
            ], $known);
            self::fail('mark_bills_paid must need money:write.');
        } catch (ForbiddenException $e) {
            self::assertStringContainsString('money:write', $e->getMessage());
        }
        try {
            Actions::clean([
                'do' => 'set_account_balances',
                'items' => '[{"account_id":1,"balance":1,"as_of":"2026-11-22 18:00:00"}]',
            ], $known);
            self::fail('set_account_balances must need money:write.');
        } catch (ForbiddenException $e) {
            self::assertStringContainsString('money:write', $e->getMessage());
        }
    }
}
