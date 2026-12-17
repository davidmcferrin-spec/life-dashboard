<?php

declare(strict_types=1);

namespace Dashboard\Agents;

use Dashboard\DB\Database;

/** PostgreSQL ledger. Rows are scoped to the signed-in user. */
final class PgAgentLedger implements AgentLedger
{
    /** Serializes claimNext for one user. Released when the claim transaction ends. */
    private const CLAIM_LOCK = 72002;

    private const JOB_STATUSES = [
        'pending_approval', 'queued', 'running', 'completed', 'failed', 'rejected', 'cancelled',
    ];

    public function __construct(private readonly Database $db) {}

    public function insertRun(int $userId, array $row): array
    {
        $external = $row['external_id'] ?? null;
        if (is_string($external) && $external !== '') {
            $existing = $this->db->fetchOne(
                'SELECT * FROM agent_runs WHERE user_id = ? AND source = ? AND external_id = ?',
                [$userId, $row['source'], $external]
            );
            if ($existing !== null) {
                return $existing;
            }
        }
        $inserted = $this->db->fetchOne(
            'INSERT INTO agent_runs (
                user_id, source, kind, title, provider, model, status, steps, duration_ms,
                prompt_tokens, completion_tokens, total_tokens, cost_usd, detail, external_id
             ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
             RETURNING *',
            [
                $userId,
                $row['source'],
                $row['kind'],
                $row['title'],
                $row['provider'],
                $row['model'],
                $row['status'],
                $row['steps'],
                $row['duration_ms'],
                $row['prompt_tokens'],
                $row['completion_tokens'],
                $row['total_tokens'],
                $row['cost_usd'],
                $row['detail'],
                $external !== '' ? $external : null,
            ]
        );

        return $inserted ?? $row;
    }

    public function listRuns(int $userId, int $limit): array
    {
        return $this->db->fetchAll(
            'SELECT * FROM agent_runs WHERE user_id = ? ORDER BY id DESC LIMIT ?',
            [$userId, max(1, min(50, $limit))]
        );
    }

    public function totals(int $userId): array
    {
        $sum = $this->db->fetchOne(
            'SELECT COUNT(*) AS runs,
                    COALESCE(SUM(total_tokens), 0) AS total_tokens,
                    COALESCE(SUM(cost_usd), 0) AS cost_usd
             FROM agent_runs WHERE user_id = ?',
            [$userId]
        ) ?? ['runs' => 0, 'total_tokens' => 0, 'cost_usd' => '0'];
        $models = $this->db->fetchAll(
            'SELECT model,
                    COUNT(*) AS runs,
                    COALESCE(SUM(total_tokens), 0) AS total_tokens,
                    COALESCE(SUM(cost_usd), 0) AS cost_usd
             FROM agent_runs
             WHERE user_id = ? AND model <> \'\'
             GROUP BY model
             ORDER BY SUM(cost_usd) DESC NULLS LAST, model
             LIMIT 12',
            [$userId]
        );
        $out = [];
        foreach ($models as $row) {
            $out[] = [
                'model'        => (string) $row['model'],
                'runs'         => (int) $row['runs'],
                'total_tokens' => (int) $row['total_tokens'],
                'cost_usd'     => number_format((float) $row['cost_usd'], 6, '.', ''),
            ];
        }

        return [
            'runs'         => (int) $sum['runs'],
            'total_tokens' => (int) $sum['total_tokens'],
            'cost_usd'     => number_format((float) $sum['cost_usd'], 6, '.', ''),
            'models'       => $out,
        ];
    }

    public function insertJob(int $userId, array $row): array
    {
        $inserted = $this->db->fetchOne(
            'INSERT INTO opencode_jobs (user_id, kind, title, prompt, status, model, provider)
             VALUES (?, ?, ?, ?, ?, ?, ?)
             RETURNING *',
            [
                $userId,
                $row['kind'],
                $row['title'],
                $row['prompt'],
                $row['status'],
                $row['model'],
                $row['provider'],
            ]
        );

        return $inserted ?? $row;
    }

    public function getJob(int $userId, int $id): ?array
    {
        return $this->db->fetchOne(
            'SELECT * FROM opencode_jobs WHERE user_id = ? AND id = ?',
            [$userId, $id]
        );
    }

    public function listJobs(int $userId, int $limit): array
    {
        return $this->db->fetchAll(
            'SELECT * FROM opencode_jobs WHERE user_id = ? ORDER BY id DESC LIMIT ?',
            [$userId, max(1, min(50, $limit))]
        );
    }

    public function saveJob(int $userId, int $id, array $fields): void
    {
        [$sets, $params] = $this->assignments($fields);
        if ($sets === []) {
            return;
        }
        $params[] = $userId;
        $params[] = $id;
        $this->db->execute(
            'UPDATE opencode_jobs SET ' . implode(', ', $sets) . ' WHERE user_id = ? AND id = ?',
            $params
        );
    }

    public function transition(int $userId, int $id, array $from, array $fields): bool
    {
        $from = array_values(array_unique($from));
        foreach ($from as $status) {
            if (!in_array($status, self::JOB_STATUSES, true)) {
                throw new \InvalidArgumentException('Unknown job status.');
            }
        }
        if ($from === []) {
            return false;
        }
        [$sets, $params] = $this->assignments($fields);
        if ($sets === []) {
            return false;
        }
        $params[] = $userId;
        $params[] = $id;
        foreach ($from as $status) {
            $params[] = $status;
        }
        $marks = implode(', ', array_fill(0, count($from), '?'));

        return $this->db->execute(
            'UPDATE opencode_jobs SET ' . implode(', ', $sets)
            . ' WHERE user_id = ? AND id = ? AND status IN (' . $marks . ')',
            $params
        ) === 1;
    }

    public function failStale(int $userId, string $staleBefore, string $error): array
    {
        return $this->db->transaction(function () use ($userId, $staleBefore, $error): array {
            $this->lock($userId);

            return $this->markStale($userId, $staleBefore, $error);
        });
    }

    public function claimNext(int $userId, int $cap, string $staleBefore, string $error): ?array
    {
        return $this->db->transaction(function () use ($userId, $cap, $staleBefore, $error): ?array {
            $this->lock($userId);
            $this->markStale($userId, $staleBefore, $error);
            $running = (int) $this->db->fetchScalar(
                "SELECT COUNT(*) FROM opencode_jobs WHERE user_id = ? AND status = 'running'",
                [$userId]
            );
            if ($running >= $cap) {
                return null;
            }
            $row = $this->db->fetchOne(
                "SELECT * FROM opencode_jobs
                 WHERE user_id = ? AND status = 'queued'
                 ORDER BY id
                 LIMIT 1
                 FOR UPDATE SKIP LOCKED",
                [$userId]
            );
            if ($row === null) {
                return null;
            }
            $started = gmdate('Y-m-d H:i:s');
            $updated = $this->db->execute(
                "UPDATE opencode_jobs
                 SET status = 'running', started_at = ?
                 WHERE user_id = ? AND id = ? AND status = 'queued'",
                [$started, $userId, (int) $row['id']]
            );
            if ($updated !== 1) {
                return null;
            }
            $row['status'] = 'running';
            $row['started_at'] = $started;

            return $row;
        });
    }

    public function countStatus(int $userId, string $status): int
    {
        return (int) $this->db->fetchScalar(
            'SELECT COUNT(*) FROM opencode_jobs WHERE user_id = ? AND status = ?',
            [$userId, $status]
        );
    }

    private function lock(int $userId): void
    {
        $this->db->fetchScalar('SELECT pg_advisory_xact_lock(?, ?)', [self::CLAIM_LOCK, $userId]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function markStale(int $userId, string $staleBefore, string $error): array
    {
        return $this->db->fetchAll(
            "UPDATE opencode_jobs
             SET status = 'failed', exit_code = 124, error = ?, finished_at = ?
             WHERE user_id = ? AND status = 'running'
               AND (started_at IS NULL OR started_at < ?)
             RETURNING *",
            [mb_substr($error, 0, 300), gmdate('Y-m-d H:i:s'), $userId, $staleBefore]
        );
    }

    /**
     * @param array<string, mixed> $fields
     * @return array{0: list<string>, 1: list<mixed>}
     */
    private function assignments(array $fields): array
    {
        $allowed = [
            'status', 'approved_at', 'started_at', 'finished_at', 'model', 'steps', 'duration_ms',
            'prompt_tokens', 'completion_tokens', 'total_tokens', 'cost_usd', 'exit_code',
            'diff_text', 'test_output', 'error',
        ];
        $sets = [];
        $params = [];
        foreach ($allowed as $key) {
            if (!array_key_exists($key, $fields)) {
                continue;
            }
            $sets[] = $key . ' = ?';
            $params[] = $fields[$key];
        }

        return [$sets, $params];
    }
}
