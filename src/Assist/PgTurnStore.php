<?php

declare(strict_types=1);

namespace Dashboard\Assist;

use Dashboard\DB\Database;

final class PgTurnStore implements TurnStore
{
    public function __construct(private readonly Database $db) {}

    public function write(
        int $userId,
        string $channel,
        string $query,
        string $route,
        ?string $shortcut,
        ?string $provider,
        ?string $fallbackReason,
    ): void {
        $this->db->execute(
            'INSERT INTO ai_turns (user_id, channel, query, route, shortcut, provider, fallback_reason)
             VALUES (?, ?, ?, ?, ?, ?, ?)',
            [
                $userId,
                $channel,
                mb_substr($query, 0, 500),
                $route,
                $shortcut !== null ? mb_substr($shortcut, 0, 40) : null,
                $provider !== null ? mb_substr($provider, 0, 80) : null,
                $fallbackReason !== null ? mb_substr($fallbackReason, 0, 300) : null,
            ]
        );
    }

    public function recent(int $userId, int $limit): array
    {
        $limit = max(1, min(20, $limit));
        $rows = $this->db->fetchAll(
            "SELECT id, channel, route, shortcut, provider, fallback_reason, created_at
             FROM ai_turns
             WHERE user_id = ?
             ORDER BY created_at DESC, id DESC
             LIMIT {$limit}",
            [$userId]
        );
        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'id'              => (int) $row['id'],
                'channel'         => (string) $row['channel'],
                'route'           => (string) $row['route'],
                'shortcut'        => $row['shortcut'] !== null ? (string) $row['shortcut'] : null,
                'provider'        => $row['provider'] !== null ? (string) $row['provider'] : null,
                'fallback_reason' => $row['fallback_reason'] !== null ? (string) $row['fallback_reason'] : null,
                'created_at'      => (string) $row['created_at'],
            ];
        }

        return $out;
    }
}
