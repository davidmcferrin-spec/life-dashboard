<?php

declare(strict_types=1);

namespace Dashboard\Agents;

use Dashboard\DB\Database;

/** PostgreSQL ledger. Rows are scoped to the signed-in user. */
final class PgAgentLedger implements AgentLedger
{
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

    public function claimNext(int $userId, int $cap): ?array
    {
        return $this->db->transaction(function () use ($userId, $cap): ?array {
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
                 FOR UPDATE",
                [$userId]
            );
            if ($row === null) {
                return null;
            }
            $started = gmdate('Y-m-d H:i:s');
            $this->db->execute(
                "UPDATE opencode_jobs SET status = 'running', started_at = ? WHERE user_id = ? AND id = ?",
                [$started, $userId, (int) $row['id']]
            );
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
}
