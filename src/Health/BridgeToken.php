<?php

declare(strict_types=1);

namespace Dashboard\Health;

use Dashboard\Audit\AuditLog;
use Dashboard\Auth\ApiTokenService;
use Dashboard\DB\Database;
use Dashboard\Settings\SystemSettingsRepository;
use Dashboard\Support\Clock;
use Dashboard\Support\NotFoundException;

/**
 * One token for the phone app: health:write, timers so the phone can ring and stop them, and notifications
 * so it can show and dismiss them. phone:write is its lists, what is shared from it, and its location. The plaintext is returned once. The database keeps the hash
 * on api_tokens. A deploy adds a scope that is new here to the token already on the phone.
 */
final class BridgeToken
{
    public const NAME = 'Health bridge';

    public const SCOPES = ['health:write', 'timers:read', 'timers:write', 'notifications:read', 'notifications:write', 'phone:write'];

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
        $created = $this->tokens()->create($userId, self::NAME, self::SCOPES);
        (new SystemSettingsRepository($this->db))->setJson('health_bridge', [
            'token_id' => (int) $created['id'],
            'offered' => self::SCOPES,
        ], $userId);

        return $created;
    }

    /**
     * Give the phone's token the scopes added since it was made, so it does not have to be made again.
     * Each scope is offered once. One that was taken off the token by hand stays off.
     *
     * @return list<string> the scopes added
     */
    public function keepCurrent(): array
    {
        $id = $this->tokenId();
        $row = $id === null ? null : $this->db->fetchOne('SELECT user_id, name, scopes FROM api_tokens WHERE id = ? AND revoked_at IS NULL', [$id]);
        if ($row === null) {
            return [];
        }
        $settings = new SystemSettingsRepository($this->db);
        $saved = $settings->getJson('health_bridge') ?? [];
        $offered = is_array($saved['offered'] ?? null) ? $saved['offered'] : [];
        $new = array_values(array_diff(self::SCOPES, $offered));
        if ($new === []) {
            return [];
        }
        $has = preg_split('/\s+/', trim((string) $row['scopes']), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $added = array_values(array_diff($new, $has));
        $userId = (int) $row['user_id'];
        $this->db->transaction(function () use ($settings, $has, $added, $id, $userId, $row): void {
            if ($added !== []) {
                $this->db->execute('UPDATE api_tokens SET scopes = ? WHERE id = ? AND revoked_at IS NULL', [implode(' ', array_merge($has, $added)), $id]);
                (new AuditLog($this->db))->record($userId, 'system', null, 'update', 'api_token/' . $id, ['name' => (string) $row['name'], 'added' => $added]);
            }
            $settings->setJson('health_bridge', ['token_id' => $id, 'offered' => self::SCOPES], $userId);
        });

        return $added;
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
