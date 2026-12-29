<?php

declare(strict_types=1);

namespace Dashboard\Audit;

use Dashboard\DB\Database;
use Dashboard\Support\ValidationException;

/**
 * How often each key calls each tool, counted per UTC day.
 * Arguments and results are not kept.
 */
final class ToolUsage
{
    public const MAX_DAYS = 365;
    private const MAX_ROWS = 500;

    public function __construct(private readonly Database $db) {}

    /**
     * The tool a call counts under. A client that sends no tool name, such as the phone
     * app, counts under the first part of the address it called.
     */
    public static function label(?string $tool, string $path): string
    {
        $tool = strtolower(trim((string) $tool));
        if (preg_match('/^[a-z0-9_.-]{1,64}$/', $tool) === 1) {
            return $tool;
        }
        $area = explode('/', trim((string) preg_replace('#^/api/v1#', '', $path), '/'))[0];
        return 'api:' . (preg_match('/^[a-z0-9-]{1,40}$/', $area) === 1 ? $area : 'other');
    }

    public function count(int $userId, string $tool, string $kind, int $principalId, string $name, bool $failed): void
    {
        $miss = $failed ? 1 : 0;
        $this->db->execute(
            "INSERT INTO tool_usage (user_id, used_on, tool, principal_kind, principal_id, principal_name, calls, failed, last_used_at)
             VALUES (?, (now() AT TIME ZONE 'UTC')::date, ?, ?, ?, ?, 1, ?, now() AT TIME ZONE 'UTC')
             ON CONFLICT (user_id, used_on, tool, principal_kind, principal_id) DO UPDATE SET
                calls = tool_usage.calls + 1, failed = tool_usage.failed + EXCLUDED.failed,
                principal_name = EXCLUDED.principal_name, last_used_at = EXCLUDED.last_used_at",
            [$userId, $tool, $kind, $principalId, mb_substr(trim($name) === '' ? 'Agent' : trim($name), 0, 120), $miss]
        );
    }

    /**
     * Totals, one row per key, and one row per tool and key, most used first.
     *
     * @return array<string, mixed>
     */
    public function report(int $userId, int $days = 30, ?string $tool = null): array
    {
        if ($days < 1 || $days > self::MAX_DAYS) {
            throw ValidationException::withFields(['days' => 'Days must be 1–' . self::MAX_DAYS . '.']);
        }
        $where = "u.user_id = ? AND u.used_on > (now() AT TIME ZONE 'UTC')::date - ?::int";
        $params = [$userId, $days];
        if ($tool !== null && trim($tool) !== '') {
            $where .= ' AND u.tool = ?';
            $params[] = strtolower(trim($tool));
        }
        $rows = $this->db->fetchAll(
            "SELECT u.tool, u.principal_kind AS kind, u.principal_id AS id,
                    COALESCE(MAX(t.name), MAX(c.client_name), (ARRAY_AGG(u.principal_name ORDER BY u.used_on DESC))[1]) AS name,
                    BOOL_OR((u.principal_kind = 'token' AND t.id IS NOT NULL AND t.revoked_at IS NULL)
                         OR (u.principal_kind = 'oauth' AND c.id IS NOT NULL AND c.revoked_at IS NULL)) AS active,
                    SUM(u.calls) AS calls, SUM(u.failed) AS failed, MAX(u.last_used_at) AS last_used_at
             FROM tool_usage u
             LEFT JOIN api_tokens t ON u.principal_kind = 'token' AND t.id = u.principal_id AND t.user_id = u.user_id
             LEFT JOIN oauth_clients c ON u.principal_kind = 'oauth' AND c.id = u.principal_id AND c.user_id = u.user_id
             WHERE {$where}
             GROUP BY u.tool, u.principal_kind, u.principal_id
             ORDER BY SUM(u.calls) DESC, u.tool, u.principal_id",
            $params
        );
        $tools = [];
        $keys = [];
        $totals = ['calls' => 0, 'failed' => 0];
        foreach ($rows as $row) {
            $calls = (int) $row['calls'];
            $failed = (int) $row['failed'];
            $last = (string) $row['last_used_at'];
            $key = $row['kind'] . ':' . $row['id'];
            $tools[] = [
                'tool' => (string) $row['tool'], 'token' => (string) $row['name'], 'key' => $key,
                'calls' => $calls, 'failed' => $failed, 'last_used_at' => $last,
            ];
            $keys[$key] ??= [
                'key' => $key, 'name' => (string) $row['name'], 'kind' => (string) $row['kind'],
                'active' => (bool) $row['active'], 'tools' => 0, 'calls' => 0, 'failed' => 0, 'last_used_at' => $last,
            ];
            $keys[$key]['tools']++;
            $keys[$key]['calls'] += $calls;
            $keys[$key]['failed'] += $failed;
            $keys[$key]['last_used_at'] = max($keys[$key]['last_used_at'], $last);
            $totals['calls'] += $calls;
            $totals['failed'] += $failed;
        }
        $keys = array_values($keys);
        usort($keys, static fn (array $a, array $b): int => $b['calls'] <=> $a['calls']);
        return [
            'days'   => $days,
            'totals' => $totals + ['tools' => count(array_unique(array_column($tools, 'tool'))), 'tokens' => count($keys)],
            'tokens' => $keys,
            'tools'  => array_slice($tools, 0, self::MAX_ROWS),
        ];
    }
}
