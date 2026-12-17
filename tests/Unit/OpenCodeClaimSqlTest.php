<?php

declare(strict_types=1);

namespace Dashboard\Tests\Unit;

use Dashboard\Agents\PgAgentLedger;
use Dashboard\DB\Database;
use PHPUnit\Framework\TestCase;

final class OpenCodeClaimSqlTest extends TestCase
{
    public function testClaimLocksBeforeCountingAndSkipsLockedRows(): void
    {
        $db = new ClaimSqlDatabase();
        $db->queued = ['id' => 7, 'status' => 'queued', 'user_id' => 4];
        $claimed = (new PgAgentLedger($db))->claimNext(4, 1, '2020-01-01 00:00:00', 'timed out');

        self::assertSame(7, (int) ($claimed['id'] ?? 0));
        self::assertSame(['lock', 'stale', 'count', 'skip', 'claim'], self::tags($db->sql));
        self::assertSame([72002, 0], $db->sql[0][1]);
        self::assertStringNotContainsString('user_id', $db->sql[2][0]);
        self::assertStringContainsString('FOR UPDATE SKIP LOCKED', $db->sql[3][0]);
        self::assertStringContainsString("status = 'queued'", $db->sql[4][0]);

        $full = new ClaimSqlDatabase();
        $full->running = 1;
        $full->queued = ['id' => 8, 'status' => 'queued', 'user_id' => 4];
        self::assertNull((new PgAgentLedger($full))->claimNext(4, 1, '2020-01-01 00:00:00', 'timed out'));
        self::assertSame(['lock', 'stale', 'count'], self::tags($full->sql));
        self::assertSame(8, (int) $full->queued['id']);
    }

    public function testTransitionUpdatesOnlyTheExpectedStatus(): void
    {
        $db = new ClaimSqlDatabase();
        $ledger = new PgAgentLedger($db);
        self::assertTrue($ledger->transition(4, 9, ['pending_approval'], [
            'status'      => 'queued',
            'approved_at' => '2026-12-17 00:00:00',
        ]));
        $sql = $db->sql[0][0];
        $params = $db->sql[0][1];
        self::assertStringContainsString('WHERE user_id = ? AND id = ? AND status IN (?)', $sql);
        self::assertSame('pending_approval', $params[array_key_last($params)]);

        $db->writes = 0;
        self::assertFalse($ledger->transition(4, 9, ['pending_approval', 'queued'], [
            'status'      => 'rejected',
            'finished_at' => '2026-12-17 00:00:00',
        ]));
        self::assertStringContainsString('status IN (?, ?)', $db->sql[1][0]);
        self::assertContains('pending_approval', $db->sql[1][1]);
        self::assertContains('queued', $db->sql[1][1]);

        $this->expectException(\InvalidArgumentException::class);
        $ledger->transition(4, 9, ['not-a-status'], ['status' => 'queued']);
    }

    /**
     * @param list<array{0: string, 1: array<int|string, mixed>}> $sql
     * @return list<string>
     */
    private static function tags(array $sql): array
    {
        $tags = [];
        foreach ($sql as [$statement]) {
            if (str_contains($statement, 'pg_advisory_xact_lock')) {
                $tags[] = 'lock';
            } elseif (str_contains($statement, 'SKIP LOCKED')) {
                $tags[] = 'skip';
            } elseif (str_contains($statement, 'COUNT')) {
                $tags[] = 'count';
            } elseif (str_contains($statement, "status = 'queued'")) {
                $tags[] = 'claim';
            } elseif (str_contains($statement, 'started_at IS NULL')) {
                $tags[] = 'stale';
            }
        }

        return $tags;
    }
}

final class ClaimSqlDatabase extends Database
{
    /** @var list<array{0: string, 1: array<int|string, mixed>}> */
    public array $sql = [];

    public int $running = 0;

    public int $writes = 1;

    /** @var array<string, mixed>|null */
    public ?array $queued = null;

    public function __construct()
    {
    }

    public function transaction(callable $callback): mixed
    {
        return $callback($this);
    }

    public function fetchScalar(string $sql, array $params = []): mixed
    {
        $this->sql[] = [$sql, $params];
        if (str_contains($sql, 'pg_advisory_xact_lock')) {
            return null;
        }
        if (str_contains($sql, 'COUNT')) {
            return $this->running;
        }

        return null;
    }

    public function fetchAll(string $sql, array $params = []): array
    {
        $this->sql[] = [$sql, $params];

        return [];
    }

    public function fetchOne(string $sql, array $params = []): ?array
    {
        $this->sql[] = [$sql, $params];
        if (str_contains($sql, 'SKIP LOCKED')) {
            $row = $this->queued;
            $this->queued = null;

            return $row;
        }

        return null;
    }

    public function execute(string $sql, array $params = []): int
    {
        $this->sql[] = [$sql, $params];

        return $this->writes;
    }
}
