<?php

declare(strict_types=1);

namespace Dashboard\Agents;

/** In-memory ledger for tests. PostgreSQL uses PgAgentLedger. */
final class MemoryAgentLedger implements AgentLedger
{
    /** @var list<array<string, mixed>> */
    private array $runs = [];

    /** @var list<array<string, mixed>> */
    private array $jobs = [];

    private int $next = 1;

    public function insertRun(int $userId, array $row): array
    {
        $external = $row['external_id'] ?? null;
        if (is_string($external) && $external !== '') {
            foreach ($this->runs as $existing) {
                if ((int) $existing['user_id'] === $userId
                    && $existing['source'] === $row['source']
                    && $existing['external_id'] === $external) {
                    return $existing;
                }
            }
        }
        $stored = $row;
        $stored['id'] = $this->next++;
        $stored['user_id'] = $userId;
        $stored['created_at'] = $row['created_at'] ?? gmdate('Y-m-d H:i:s');
        $this->runs[] = $stored;

        return $stored;
    }

    public function listRuns(int $userId, int $limit): array
    {
        $rows = array_values(array_filter(
            $this->runs,
            static fn (array $row): bool => (int) $row['user_id'] === $userId
        ));
        usort($rows, static fn (array $a, array $b): int => ((int) $b['id']) <=> ((int) $a['id']));

        return array_slice($rows, 0, max(1, $limit));
    }

    public function totals(int $userId): array
    {
        $runs = 0;
        $tokens = 0;
        $micros = 0;
        $byModel = [];
        foreach ($this->runs as $row) {
            if ((int) $row['user_id'] !== $userId) {
                continue;
            }
            $runs++;
            $rowTokens = (int) ($row['total_tokens'] ?? 0);
            $tokens += $rowTokens;
            $rowMicros = self::micros($row['cost_usd'] ?? null);
            $micros += $rowMicros;
            $model = (string) ($row['model'] ?? '');
            if ($model === '') {
                continue;
            }
            if (!isset($byModel[$model])) {
                $byModel[$model] = ['model' => $model, 'runs' => 0, 'total_tokens' => 0, 'micros' => 0];
            }
            $byModel[$model]['runs']++;
            $byModel[$model]['total_tokens'] += $rowTokens;
            $byModel[$model]['micros'] += $rowMicros;
        }
        $models = array_values($byModel);
        usort($models, static fn (array $a, array $b): int => $b['micros'] <=> $a['micros']);
        $out = [];
        foreach (array_slice($models, 0, 12) as $row) {
            $out[] = [
                'model'         => $row['model'],
                'runs'          => $row['runs'],
                'total_tokens'  => $row['total_tokens'],
                'cost_usd'      => self::money($row['micros']),
            ];
        }

        return [
            'span'         => 'all_time',
            'runs'         => $runs,
            'total_tokens' => $tokens,
            'cost_usd'     => self::money($micros),
            'models'       => $out,
        ];
    }

    public function insertJob(int $userId, array $row): array
    {
        $stored = $row;
        $stored['id'] = $this->next++;
        $stored['user_id'] = $userId;
        $stored['created_at'] = $row['created_at'] ?? gmdate('Y-m-d H:i:s');
        $this->jobs[] = $stored;

        return $stored;
    }

    public function getJob(int $userId, int $id): ?array
    {
        foreach ($this->jobs as $row) {
            if ((int) $row['id'] === $id && (int) $row['user_id'] === $userId) {
                return $row;
            }
        }

        return null;
    }

    public function listJobs(int $userId, int $limit): array
    {
        $rows = array_values(array_filter(
            $this->jobs,
            static fn (array $row): bool => (int) $row['user_id'] === $userId
        ));
        usort($rows, static fn (array $a, array $b): int => ((int) $b['id']) <=> ((int) $a['id']));

        return array_slice($rows, 0, max(1, $limit));
    }

    public function saveJob(int $userId, int $id, array $fields): void
    {
        foreach ($this->jobs as $index => $row) {
            if ((int) $row['id'] === $id && (int) $row['user_id'] === $userId) {
                $this->jobs[$index] = array_merge($row, $fields);

                return;
            }
        }
    }

    public function transition(int $userId, int $id, array $from, array $fields): bool
    {
        foreach ($this->jobs as $index => $row) {
            if ((int) $row['id'] !== $id || (int) $row['user_id'] !== $userId) {
                continue;
            }
            if (!in_array($row['status'], $from, true)) {
                return false;
            }
            $this->jobs[$index] = array_merge($row, $fields);

            return true;
        }

        return false;
    }

    public function listStale(string $staleBefore, ?string $preflightBefore = null): array
    {
        $rows = [];
        foreach ($this->jobs as $row) {
            if ($this->stale($row, $staleBefore, $preflightBefore ?? $staleBefore)) {
                $rows[] = $row;
            }
        }

        return $rows;
    }

    public function failStale(int $userId, string $staleBefore, string $error, ?string $preflightBefore = null): array
    {
        unset($userId);
        $failed = [];
        $now = gmdate('Y-m-d H:i:s');
        $preflightBefore ??= $staleBefore;
        foreach ($this->jobs as $index => $row) {
            if (!$this->stale($row, $staleBefore, $preflightBefore)) {
                continue;
            }
            $row['status'] = 'failed';
            $row['exit_code'] = 124;
            $row['error'] = mb_substr($error, 0, 300);
            $row['finished_at'] = $now;
            $this->jobs[$index] = $row;
            $failed[] = $row;
        }

        return $failed;
    }

    public function claimNext(int $userId, int $cap, string $staleBefore, string $error, ?string $preflightBefore = null): ?array
    {
        $this->failStale($userId, $staleBefore, $error, $preflightBefore);
        $running = $this->countRunning();
        if ($running >= $cap) {
            return null;
        }
        $pick = null;
        foreach ($this->jobs as $row) {
            if ((int) $row['user_id'] !== $userId || $row['status'] !== 'queued') {
                continue;
            }
            if ($pick === null || (int) $row['id'] < (int) $pick['id']) {
                $pick = $row;
            }
        }
        if ($pick === null) {
            return null;
        }
        $started = gmdate('Y-m-d H:i:s');
        $pick['status'] = 'running';
        $pick['started_at'] = $started;
        $this->saveJob($userId, (int) $pick['id'], [
            'status'     => 'running',
            'started_at' => $started,
        ]);

        return $pick;
    }

    public function countStatus(int $userId, string $status): int
    {
        $count = 0;
        foreach ($this->jobs as $row) {
            if ((int) $row['user_id'] === $userId && $row['status'] === $status) {
                $count++;
            }
        }

        return $count;
    }

    public function countRunning(): int
    {
        $count = 0;
        foreach ($this->jobs as $row) {
            if ($row['status'] === 'running') {
                $count++;
            }
        }

        return $count;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function stale(array $row, string $codeBefore, string $preflightBefore): bool
    {
        if (($row['status'] ?? '') !== 'running') {
            return false;
        }
        $started = (string) ($row['started_at'] ?? '');
        $cutoff = ($row['kind'] ?? '') === 'preflight' ? $preflightBefore : $codeBefore;

        return $started === '' || $started < $cutoff;
    }

    private static function micros(mixed $cost): int
    {
        if ($cost === null || $cost === '') {
            return 0;
        }

        return (int) round(((float) $cost) * 1000000);
    }

    private static function money(int $micros): string
    {
        return number_format($micros / 1000000, 6, '.', '');
    }
}
