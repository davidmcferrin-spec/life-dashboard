<?php

declare(strict_types=1);

namespace Dashboard\Settings;

use Dashboard\CloudStorage\CredentialCrypto;
use Dashboard\DB\Database;

/**
 * Typed settings store. Secrets stay encrypted. Tool and scope name the owner.
 */
final class SettingsRegistry
{
    public function __construct(private readonly Database $db) {}

    public function getUser(int $userId, string $key, ?string $default = null): ?string
    {
        $row = $this->db->fetchOne(
            'SELECT value_type, value_text, value_encrypted FROM settings_registry
             WHERE scope = \'user\' AND user_id = ? AND setting_key = ?',
            [$userId, $key]
        );
        if ($row === null) {
            return $default;
        }

        return $this->plain($row) ?? $default;
    }

    /**
     * @return array<string, string>
     */
    public function allUser(int $userId): array
    {
        $rows = $this->db->fetchAll(
            'SELECT setting_key, value_type, value_text, value_encrypted
             FROM settings_registry WHERE scope = \'user\' AND user_id = ?',
            [$userId]
        );
        $out = [];
        foreach ($rows as $row) {
            $value = $this->plain($row);
            if ($value !== null) {
                $out[(string) $row['setting_key']] = $value;
            }
        }

        return $out;
    }

    public function setUser(int $userId, string $key, string $value, string $tool = 'prefs', string $type = 'string'): void
    {
        $secret = $type === 'secret' || $this->looksEncrypted($value);
        $this->db->execute(
            'INSERT INTO settings_registry (setting_key, value_type, scope, tool, user_id, value_text, value_encrypted)
             VALUES (?, ?, \'user\', ?, ?, ?, ?)
             ON CONFLICT (user_id, setting_key) WHERE scope = \'user\' DO UPDATE
             SET value_type = EXCLUDED.value_type, tool = EXCLUDED.tool,
                 value_text = EXCLUDED.value_text, value_encrypted = EXCLUDED.value_encrypted,
                 updated_at = (now() AT TIME ZONE \'UTC\')',
            [
                $key,
                $secret ? 'secret' : $type,
                $tool,
                $userId,
                $secret ? null : $value,
                $secret ? $value : null,
            ]
        );
    }

    public function deleteUser(int $userId, string $key): void
    {
        $this->db->execute(
            'DELETE FROM settings_registry WHERE scope = \'user\' AND user_id = ? AND setting_key = ?',
            [$userId, $key]
        );
    }

    /**
     * @param list<string> $keys
     */
    public function deleteUserKeys(int $userId, array $keys): void
    {
        if ($keys === []) {
            return;
        }
        $this->db->execute(
            'DELETE FROM settings_registry WHERE scope = \'user\' AND user_id = ? AND setting_key IN ('
            . implode(', ', array_fill(0, count($keys), '?')) . ')',
            array_merge([$userId], $keys)
        );
    }

    /**
     * @return list<array{user_id: int, value: string}>
     */
    public function usersWithKey(string $key): array
    {
        $rows = $this->db->fetchAll(
            'SELECT user_id, value_type, value_text, value_encrypted
             FROM settings_registry WHERE scope = \'user\' AND setting_key = ?
             ORDER BY user_id ASC',
            [$key]
        );
        $out = [];
        foreach ($rows as $row) {
            $value = $this->plain($row);
            if ($value === null) {
                continue;
            }
            $out[] = ['user_id' => (int) $row['user_id'], 'value' => $value];
        }

        return $out;
    }

    public function getServer(string $key, ?string $default = null): ?string
    {
        $row = $this->db->fetchOne(
            'SELECT value_type, value_text, value_encrypted FROM settings_registry
             WHERE scope = \'server\' AND setting_key = ?',
            [$key]
        );
        if ($row === null) {
            return $default;
        }

        return $this->plain($row) ?? $default;
    }

    public function setServer(string $key, string $value, string $tool, string $type = 'string', ?int $updatedBy = null): void
    {
        $secret = $type === 'secret';
        $this->db->execute(
            'INSERT INTO settings_registry (setting_key, value_type, scope, tool, value_text, value_encrypted, updated_by_user_id)
             VALUES (?, ?, \'server\', ?, ?, ?, ?)
             ON CONFLICT (setting_key) WHERE scope = \'server\' DO UPDATE
             SET value_type = EXCLUDED.value_type, tool = EXCLUDED.tool,
                 value_text = EXCLUDED.value_text, value_encrypted = EXCLUDED.value_encrypted,
                 updated_at = (now() AT TIME ZONE \'UTC\'), updated_by_user_id = EXCLUDED.updated_by_user_id',
            [$key, $type, $tool, $secret ? null : $value, $secret ? $value : null, $updatedBy]
        );
    }

    public function deleteServer(string $key): void
    {
        $this->db->execute(
            'DELETE FROM settings_registry WHERE scope = \'server\' AND setting_key = ?',
            [$key]
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getServerJson(string $key): ?array
    {
        $row = $this->db->fetchOne(
            'SELECT value_type, value_text, value_encrypted FROM settings_registry
             WHERE scope = \'server\' AND setting_key = ?',
            [$key]
        );
        if ($row === null) {
            return null;
        }
        if (($row['value_type'] ?? '') === 'secret') {
            $blob = (string) ($row['value_encrypted'] ?? '');
            if ($blob === '') {
                return null;
            }

            return CredentialCrypto::decryptJson($blob);
        }
        $text = (string) ($row['value_text'] ?? '');
        if ($text === '') {
            return null;
        }
        $decoded = json_decode($text, true);

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * @param array<string, mixed> $value
     */
    public function setServerJson(string $key, array $value, ?int $updatedBy, bool $encrypt = true): void
    {
        if ($encrypt) {
            $this->setServer($key, CredentialCrypto::encryptJson($value), 'system', 'secret', $updatedBy);

            return;
        }
        $this->setServer($key, json_encode($value, JSON_THROW_ON_ERROR), 'system', 'json', $updatedBy);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getUserJson(int $userId, string $key): ?array
    {
        $raw = $this->getUser($userId, $key);
        if ($raw === null || $raw === '') {
            return null;
        }
        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * @param array<string, mixed> $value
     */
    public function setUserJson(int $userId, string $key, array $value, string $tool): void
    {
        $this->setUser($userId, $key, json_encode($value, JSON_THROW_ON_ERROR), $tool, 'json');
    }

    public function flag(string $key): ?int
    {
        $value = $this->getServer($key);
        if ($value === null || $value === '') {
            return null;
        }

        return $value === '1' || $value === 'true' ? 1 : 0;
    }

    public function setFlag(string $key, bool $enabled, ?int $updatedBy): void
    {
        $this->setServer($key, $enabled ? '1' : '0', 'flags', 'bool', $updatedBy);
    }

    /**
     * @param array<string, mixed> $row
     */
    private function plain(array $row): ?string
    {
        if (($row['value_type'] ?? '') === 'secret') {
            $blob = $row['value_encrypted'] ?? null;

            return $blob === null || $blob === '' ? null : (string) $blob;
        }
        if (!array_key_exists('value_text', $row) || $row['value_text'] === null) {
            return null;
        }

        return (string) $row['value_text'];
    }

    private function looksEncrypted(string $value): bool
    {
        return strlen($value) > 40 && preg_match('/^[A-Za-z0-9+\/=]+$/', $value) === 1;
    }
}
