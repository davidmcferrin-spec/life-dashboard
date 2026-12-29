<?php

declare(strict_types=1);

namespace Dashboard\Tests\Integration;

use Dashboard\Assist\DashboardFacts;
use Dashboard\Assist\FactAccess;
use Dashboard\Settings\ToolPrefs;
use Dashboard\Tracking\Services;

/** The sentences the assistant answers with, from sample data. */
final class DashboardFactsTest extends PgsqlTestCase
{
    private const ALL = ['net_worth', 'cash', 'debts', 'bills', 'food', 'envelopes', 'trip', 'packing', 'health', 'habits', 'shopping', 'todos'];

    private int $user;

    private Services $svc;

    protected function setUp(): void
    {
        parent::setUp();
        $this->migrate();
        $this->db->execute(
            'INSERT INTO users (username, email, password_hash, is_admin) VALUES (?, ?, ?, ?)',
            ['facts', 'facts@example.com', 'h', 1]
        );
        $this->user = (int) $this->db->lastInsertId();
        $this->svc = Services::fromDatabase($this->db);
    }

    public function testAnEmptyDashboardSaysSoForEveryTopic(): void
    {
        $lines = $this->lines(self::ALL);
        self::assertStringContainsString('Net worth is not known', $lines);
        self::assertStringContainsString('No trip is planned', $lines);
        self::assertStringNotContainsString('could not be read', $lines);
    }

    public function testAnswersComeFromTheStoredRows(): void
    {
        ToolPrefs::save($this->db, $this->user, 'trips', ['packing' => 'Charger']);
        $today = new \DateTimeImmutable($this->svc->clock->today());
        $this->svc->money->createAccount($this->user, ['name' => 'Checking', 'kind' => 'checking', 'balance' => 1200]);
        $this->svc->money->createAccount($this->user, ['name' => 'Card', 'kind' => 'credit', 'balance' => 200]);
        $this->svc->plan->saveDebt($this->user, ['name' => 'Car', 'balance' => 5000, 'apr_percent' => 6.5]);
        $this->svc->plan->saveSinkingFund($this->user, ['name' => 'Tires', 'target' => 400, 'balance' => 100]);
        $this->svc->bills->saveBill($this->user, ['name' => 'Water', 'amount' => 45, 'cadence' => 'monthly', 'due_day' => 15]);
        $this->svc->trips->create($this->user, ['name' => 'Denver', 'status' => 'booked', 'start_date' => $today->modify('+3 days')->format('Y-m-d'), 'template' => true], 't', false);
        $this->svc->todos->agentCreate($this->user, ['title' => 'Renew badge', 'due_date' => $today->format('Y-m-d')]);
        $lines = $this->lines(self::ALL);
        foreach (['Net worth is $1,000.00', 'leaves out $5,000.00', 'Cash is $1,200.00', 'Car $5,000.00 at 6.5%', 'Tires (sinking fund) $100.00 of $400.00', 'Water $45.00', 'The next trip is Denver', 'in 3 days', 'left to pack for Denver', 'Renew badge'] as $part) {
            self::assertStringContainsString($part, $lines);
        }
        self::assertStringNotContainsString('could not be read', $lines);
    }

    public function testAKeyOnlyGetsWhatItsScopesAllow(): void
    {
        $this->svc->money->createAccount($this->user, ['name' => 'Checking', 'kind' => 'checking', 'balance' => 1200]);
        $lines = implode(' ', (new DashboardFacts($this->db))->lines($this->user, self::ALL, FactAccess::token(['assist:read', 'trips:read'])));
        self::assertStringContainsString('Money requires the money scope.', $lines);
        self::assertStringContainsString('No trip is planned', $lines);
        self::assertStringNotContainsString('1,200', $lines);
    }

    /**
     * @param list<string> $topics
     */
    private function lines(array $topics): string
    {
        return implode("\n", (new DashboardFacts($this->db))->lines($this->user, $topics, FactAccess::session(false)));
    }
}
