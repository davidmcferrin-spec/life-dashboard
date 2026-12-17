<?php

declare(strict_types=1);

namespace Dashboard\Tests\Integration;

use Dashboard\Api\V1\ApiRunner;
use Dashboard\Auth\Auth;
use Dashboard\Money\TransactionReplacement;
use Dashboard\Support\CapturedResponse;
use Dashboard\Support\Clock;
use Dashboard\Support\ValidationException;
use Dashboard\Tracking\Services;

final class BatchCFinanceTest extends PgsqlTestCase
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
            new Clock('America/Chicago', new \DateTimeImmutable('2026-12-17 18:00:00', new \DateTimeZone('UTC')))
        );
    }

    public function testFoodAndDrinkInTheDec6WeekIsNotZero(): void
    {
        $account = $this->svc->money->createAccount($this->user, [
            'name' => 'Card', 'kind' => 'checking', 'balance' => 500,
        ]);
        $rows = [
            ['2026-12-05', -50.00, 'Market', 'Food And Drink'],
            ['2026-12-06', -120.40, 'Market', 'Food And Drink'],
            ['2026-12-07', 15.00, 'Market', 'Food And Drink'],
            ['2026-12-08', -86.15, 'Diner', 'Food And Drink'],
            ['2026-12-09', -30.00, 'Store', 'Shopping'],
            ['2026-12-10', -48.20, 'Grocer', 'Food'],
            ['2026-12-12', -88.25, 'Cafe', 'Food And Drink'],
            ['2026-12-13', -20.00, 'Cafe', 'Food And Drink'],
        ];
        foreach ($rows as [$date, $amount, $payee, $category]) {
            $this->svc->money->addTransaction($this->user, [
                'account_id' => $account['id'],
                'amount' => $amount,
                'date' => $date,
                'payee' => $payee,
                'category' => $category,
            ]);
        }

        $week = $this->svc->ledger->foodWeekTotals($this->user, '2026-12-10');
        self::assertSame('2026-12-06', $week['week_start']);
        self::assertSame('2026-12-12', $week['week_end']);
        self::assertEqualsWithDelta(0.0, $week['groceries']['spent'], 0.001);
        self::assertEqualsWithDelta(0.0, $week['eating_out']['spent'], 0.001);
        self::assertEqualsWithDelta(343.0, $week['food']['spent'], 0.001);
        self::assertEqualsWithDelta(343.0, $week['total']['spent'], 0.001);
        self::assertEqualsWithDelta(50.0, $week['previous_week']['food'], 0.001);
        self::assertEqualsWithDelta(50.0, $week['previous_week']['total'], 0.001);
    }

    public function testPendingRowsAreKeptAndLeftOutOfTotals(): void
    {
        $account = $this->svc->money->createAccount($this->user, [
            'name' => 'Card', 'kind' => 'checking', 'balance' => 200,
        ]);
        $other = $this->svc->money->createAccount($this->user, [
            'name' => 'Other', 'kind' => 'checking', 'balance' => 50,
        ]);
        $pending = $this->svc->money->addTransaction($this->user, [
            'account_id' => $account['id'], 'amount' => -4.50, 'date' => '2026-12-06',
            'payee' => 'Cafe', 'category' => 'Food And Drink',
        ]);
        $twin = $this->svc->money->addTransaction($this->user, [
            'account_id' => $account['id'], 'amount' => -4.50, 'date' => '2026-12-06',
            'payee' => 'Cafe', 'category' => 'Food And Drink',
        ]);
        $posted = $this->svc->money->addTransaction($this->user, [
            'account_id' => $account['id'], 'amount' => -4.75, 'date' => '2026-12-08',
            'payee' => 'Cafe Store', 'category' => 'Food And Drink',
        ]);
        $rentPending = $this->svc->money->addTransaction($this->user, [
            'account_id' => $other['id'], 'amount' => -40.00, 'date' => '2026-12-06',
            'payee' => 'Rent', 'category' => 'Housing',
        ]);
        $rentPosted = $this->svc->money->addTransaction($this->user, [
            'account_id' => $account['id'], 'amount' => -40.00, 'date' => '2026-12-07',
            'payee' => 'Rent', 'category' => 'Housing',
        ]);
        $this->db->execute(
            'UPDATE money_transactions SET pending = 1 WHERE id IN (?, ?, ?)',
            [(int) $pending['id'], (int) $twin['id'], (int) $rentPending['id']]
        );

        $replacement = new TransactionReplacement($this->db);
        $replacement->attachPosted($this->user, (int) $posted['id'], null, true);
        self::assertNull($this->replacedBy((int) $pending['id']));
        self::assertNull($this->replacedBy((int) $twin['id']));
        $skips = (int) $this->db->fetchScalar(
            "SELECT COUNT(*) FROM audit_events WHERE user_id = ? AND action = 'skip_pending_merge'",
            [$this->user]
        );
        self::assertSame(1, $skips);

        $this->db->execute(
            "UPDATE money_transactions SET pending = 0, category = 'Shopping', posted_on = '2026-11-01' WHERE id = ?",
            [(int) $twin['id']]
        );
        $replacement->attachPosted($this->user, (int) $posted['id'], null, true);
        self::assertSame((int) $posted['id'], $this->replacedBy((int) $pending['id']));
        $listed = $this->svc->money->transactions($this->user, '2026-12-01', '2026-12-31', 50);
        $ids = array_column($listed, 'id');
        self::assertNotContains((int) $pending['id'], $ids);
        self::assertContains((int) $posted['id'], $ids);
        $withReplaced = $this->svc->money->transactions($this->user, '2026-12-01', '2026-12-31', 50, null, null, true);
        self::assertContains((int) $pending['id'], array_column($withReplaced, 'id'));

        $week = $this->svc->ledger->foodWeekTotals($this->user, '2026-12-08');
        self::assertEqualsWithDelta(4.75, $week['total']['spent'], 0.001);

        try {
            $this->svc->ledger->replacePending($this->user, (int) $rentPending['id'], (int) $rentPosted['id'], 'user', 'replace_pending_transaction');
            self::fail('different accounts were merged');
        } catch (ValidationException $e) {
            self::assertStringContainsString('different accounts', $e->getMessage());
        }

        $restored = $this->svc->ledger->restorePending($this->user, (int) $pending['id'], 'user', 'restore_pending_transaction');
        self::assertNull($restored['pending']['replaced_by_id']);
        self::assertSame((int) $posted['id'], $restored['posted_id']);
        $again = $this->svc->ledger->foodWeekTotals($this->user, '2026-12-08');
        self::assertEqualsWithDelta(9.25, $again['total']['spent'], 0.001);
        $audits = (int) $this->db->fetchScalar(
            "SELECT COUNT(*) FROM audit_events WHERE user_id = ? AND action IN ('replace_pending', 'restore_pending')",
            [$this->user]
        );
        self::assertGreaterThanOrEqual(2, $audits);
        self::assertSame(1, (int) $this->db->fetchScalar('SELECT COUNT(*) FROM money_transactions WHERE id = ?', [(int) $pending['id']]));
    }

    public function testAVoidedPendingRowIsKeptAndLeftOut(): void
    {
        $account = $this->svc->money->createAccount($this->user, [
            'name' => 'Card', 'kind' => 'checking', 'balance' => 80,
        ]);
        $pending = $this->svc->money->addTransaction($this->user, [
            'account_id' => $account['id'], 'amount' => -12, 'date' => '2026-12-08',
            'payee' => 'Market', 'category' => 'Food And Drink',
        ]);
        $this->db->execute(
            'UPDATE money_transactions SET pending = 1, plaid_transaction_id = ? WHERE id = ?',
            ['plaid-void', (int) $pending['id']]
        );
        (new TransactionReplacement($this->db))->dropPending($this->user, 'plaid-void');
        self::assertSame(1, (int) $this->db->fetchScalar('SELECT COUNT(*) FROM money_transactions WHERE id = ?', [(int) $pending['id']]));
        self::assertNotNull($this->db->fetchScalar('SELECT dropped_at FROM money_transactions WHERE id = ?', [(int) $pending['id']]));
        self::assertSame([], array_filter(
            $this->svc->money->transactions($this->user),
            static fn (array $row): bool => (int) $row['id'] === (int) $pending['id']
        ));
        $week = $this->svc->ledger->foodWeekTotals($this->user, '2026-12-08');
        self::assertEqualsWithDelta(0.0, $week['total']['spent'], 0.001);
        self::assertSame(1, (int) $this->db->fetchScalar(
            "SELECT COUNT(*) FROM audit_events WHERE user_id = ? AND action = 'drop_pending'",
            [$this->user]
        ));
    }

    public function testBillPaidConfirmationKeepsTheTransaction(): void
    {
        $this->svc = new Services(
            $this->db,
            new Clock('America/Chicago', new \DateTimeImmutable('2026-12-08 18:00:00', new \DateTimeZone('UTC')))
        );
        $account = $this->svc->money->createAccount($this->user, [
            'name' => 'Checking', 'kind' => 'checking', 'balance' => 800,
        ]);
        $bill = $this->svc->bills->saveBill($this->user, [
            'name' => 'Power', 'amount' => 80, 'cadence' => 'monthly', 'due_day' => 6,
        ]);
        $txn = $this->svc->money->addTransaction($this->user, [
            'account_id' => $account['id'], 'amount' => -80, 'date' => '2026-12-06',
            'payee' => 'Power Co', 'category' => 'Utilities',
        ]);
        $marked = $this->svc->bills->markCycle($this->user, (int) $bill['id'], [
            'paid' => true,
            'paid_on' => '2026-12-06',
            'cycle_due_on' => '2026-12-06',
            'transaction_id' => $txn['id'],
        ]);
        self::assertTrue($marked['paid']);
        self::assertSame('paid', $marked['status']);
        self::assertSame('2026-12-06', $marked['paid_on']);
        self::assertSame((int) $txn['id'], $marked['transaction_id']);
        self::assertEqualsWithDelta(-80.0, $this->svc->money->transaction($this->user, (int) $txn['id'])['amount'], 0.001);
        self::assertEqualsWithDelta(800.0, (float) $this->db->fetchScalar('SELECT balance FROM money_accounts WHERE id = ?', [(int) $account['id']]), 0.001);

        $detail = $this->svc->bills->bill($this->user, (int) $bill['id']);
        self::assertSame((int) $txn['id'], $detail['cycles'][0]['transaction_id']);
        self::assertTrue($detail['cycles'][0]['paid']);

        $cleared = $this->svc->bills->markCycle($this->user, (int) $bill['id'], [
            'paid' => false,
            'cycle_due_on' => '2026-12-06',
        ]);
        self::assertFalse($cleared['paid']);
        self::assertNull($cleared['transaction_id']);
        self::assertSame(0, (int) $this->db->fetchScalar(
            'SELECT COUNT(*) FROM money_bill_cycles WHERE bill_id = ?',
            [(int) $bill['id']]
        ));

        $token = $this->svc->tokens->create($this->user, 'finance', ['money:read', 'money:write']);
        $runner = new ApiRunner(new Auth($this->db), $this->svc->tokens, $this->svc->audit);
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $token['token'];
        $_SERVER['HTTP_X_LIFEDASH_TOOL'] = 'mark_bill_paid';
        $_SERVER['REQUEST_URI'] = '/api/v1/money/bills/' . $bill['id'] . '/paid';
        $_SERVER['REQUEST_METHOD'] = 'POST';
        putenv('LIFEDASH_TEST_CAPTURE=1');
        try {
            $runner->run(static fn (): array => ['bill' => ['id' => (int) $bill['id'], 'paid' => true]], 200, true);
            self::fail('expected a captured response');
        } catch (CapturedResponse $e) {
            self::assertSame(200, $e->status);
        }
        $events = $this->svc->audit->search($this->user, [
            'entity' => 'bill',
            'entity_id' => $bill['id'],
            'tool' => 'mark_bill_paid',
        ]);
        self::assertNotSame([], $events);
        unset($_SERVER['HTTP_AUTHORIZATION'], $_SERVER['HTTP_X_LIFEDASH_TOOL'], $_SERVER['REQUEST_URI'], $_SERVER['REQUEST_METHOD']);
    }

    private function replacedBy(int $id): ?int
    {
        $value = $this->db->fetchScalar('SELECT replaced_by_id FROM money_transactions WHERE id = ?', [$id]);
        if ($value === null || $value === '') {
            return null;
        }

        return (int) $value;
    }
}
