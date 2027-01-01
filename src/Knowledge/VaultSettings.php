<?php

declare(strict_types=1);

namespace Dashboard\Knowledge;

use Dashboard\DB\Database;
use Dashboard\Settings\ToolPrefs;

/**
 * Vault and MCP limits from the Vault settings drawer.
 * Defaults keep page 91 append-only and the old 60 calls a minute per caller.
 */
final class VaultSettings
{
    public function __construct(private readonly Database $db) {}

    /**
     * @return array{
     *   append_only_pages: string,
     *   mcp_caller_limit: int,
     *   mcp_token_limit: int,
     *   mcp_window: int,
     *   page_read_bytes: int
     * }
     */
    public function read(int $userId): array
    {
        $saved = ToolPrefs::read($this->db, $userId, 'vault');
        return [
            'append_only_pages' => (string) ($saved['append_only_pages'] ?? '91'),
            'mcp_caller_limit'  => (int) ($saved['mcp_caller_limit'] ?? 60),
            'mcp_token_limit'   => (int) ($saved['mcp_token_limit'] ?? 240),
            'mcp_window'        => (int) ($saved['mcp_window'] ?? 60),
            'page_read_bytes'   => (int) ($saved['page_read_bytes'] ?? 12000),
        ];
    }

    /**
     * @return list<int>
     */
    public function appendOnlyIds(int $userId): array
    {
        $raw = $this->read($userId)['append_only_pages'];
        $ids = [];
        foreach (preg_split('/[,\s]+/', $raw) ?: [] as $part) {
            if ($part === '' || !ctype_digit($part)) {
                continue;
            }
            $id = (int) $part;
            if ($id > 0) {
                $ids[$id] = $id;
            }
        }
        return array_values($ids);
    }

    public function isAppendOnly(int $userId, int $pageId): bool
    {
        return in_array($pageId, $this->appendOnlyIds($userId), true);
    }
}
