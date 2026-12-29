<?php

declare(strict_types=1);

namespace Dashboard\Settings;

use Dashboard\DB\Database;

/**
 * Encrypted key/value settings stored in the settings registry.
 */
final class SystemSettingsRepository
{
    public function __construct(private readonly Database $db) {}

    /**
     * @return array<string, mixed>|null
     */
    public function getJson(string $key): ?array
    {
        return (new SettingsRegistry($this->db))->getServerJson($key);
    }

    /**
     * @param array<string, mixed> $value
     */
    public function setJson(string $key, array $value, ?int $updatedByUserId): void
    {
        (new SettingsRegistry($this->db))->setServerJson($key, $value, $updatedByUserId, true);
    }

    public function delete(string $key): void
    {
        (new SettingsRegistry($this->db))->deleteServer($key);
    }
}
