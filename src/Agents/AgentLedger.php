<?php

declare(strict_types=1);

namespace Dashboard\Agents;

/**
 * Session log and OpenCode jobs. The memory ledger is the test double.
 */
interface AgentLedger
{
    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public function insertRun(int $userId, array $row): array;

    /**
     * @return list<array<string, mixed>>
     */
    public function listRuns(int $userId, int $limit): array;

    /**
     * @return array{runs: int, total_tokens: int, cost_usd: string, models: list<array{model: string, runs: int, total_tokens: int, cost_usd: string}>}
     */
    public function totals(int $userId): array;

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public function insertJob(int $userId, array $row): array;

    /**
     * @return array<string, mixed>|null
     */
    public function getJob(int $userId, int $id): ?array;

    /**
     * @return list<array<string, mixed>>
     */
    public function listJobs(int $userId, int $limit): array;

    /**
     * @param array<string, mixed> $fields
     */
    public function saveJob(int $userId, int $id, array $fields): void;

    /**
     * Mark the oldest queued job running when fewer than $cap are already running.
     *
     * @return array<string, mixed>|null
     */
    public function claimNext(int $userId, int $cap): ?array;

    public function countStatus(int $userId, string $status): int;
}
