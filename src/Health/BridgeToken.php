<?php

declare(strict_types=1);

namespace Dashboard\Health;

use Dashboard\Auth\ApiTokenService;
use Dashboard\DB\Database;
use Dashboard\Settings\SystemSettingsRepository;
use Dashboard\Support\Clock;
use Dashboard\Support\NotFoundException;

/**
 * One token for the phone app: health:write, timers so the phone can ring and stop them, and notifications
 * so it can show and dismiss them. The plaintext is returned
 * once. The database keeps the hash on api_tokens.
 */
final class BridgeToken
{
    public const NAME = 'Health bridge';

    public function __construct(
        private readonly Database $db,
        private readonly ?ApiTokenService $tokens = null,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function mint(int $userId): array
    {
        $this->revoke($userId);
        $created = $this->tokens()->create($userId, self::NAME, ['health:write', 'timers:read', 'timers:write', 'notifications:read', 'notifications:write']);
        (new SystemSettingsRepository($this->db))->setJson('health_bridge', [
            'token_id' => (int) $created['id'],
        ], $userId);

        return $created;
    }

    public function revoke(int $userId): void
    {
        $id = $this->tokenId();
        if ($id !== null) {
            try {
                $this->tokens()->revoke($userId, $id);
            } catch (NotFoundException) {
                // The row is already gone. Clear the pointer either way.
            }
        }
        (new SystemSettingsRepository($this->db))->setJson('health_bridge', [], $userId);
    }

    /**
     * @return array<string, mixed>
     */
    public function view(int $userId): array
    {
        $id = $this->tokenId();
        $token = null;
        if ($id !== null) {
            $row = $this->db->fetchOne(
                'SELECT id, prefix, created_at, revoked_at, last_used_at FROM api_tokens WHERE id = ? AND user_id = ?',
                [$id, $userId]
            );
            if ($row !== null && $row['revoked_at'] === null) {
                $token = [
                    'id'           => (int) $row['id'],
                    'prefix'       => (string) $row['prefix'],
                    'created_at'   => (string) $row['created_at'],
                    'last_used_at' => $row['last_used_at'] !== null ? (string) $row['last_used_at'] : null,
                ];
            }
        }

        return [
            'token'  => $token,
            'ingest' => (new HealthIngest($this->db, Clock::fromConfig()))->status($userId),
        ];
    }

    private function tokenId(): ?int
    {
        $raw = (new SystemSettingsRepository($this->db))->getJson('health_bridge');
        if (!is_array($raw) || !isset($raw['token_id']) || !is_numeric($raw['token_id'])) {
            return null;
        }
        $id = (int) $raw['token_id'];

        return $id > 0 ? $id : null;
    }

    private function tokens(): ApiTokenService
    {
        return $this->tokens ?? new ApiTokenService($this->db);
    }
}
