<?php

declare(strict_types=1);

namespace Dashboard\Mcp;

use Dashboard\Config;
use Dashboard\DB\Database;
use Dashboard\Settings\SettingsRegistry;

/**
 * Reads and writes the dashboard override for plain HTTP MCP access.
 * The MCP process reads the same server_flags row. This class is not an API route.
 */
final class PlainHttpSettings
{
    public function __construct(private readonly Database $db) {}

    /**
     * @return array{allowed: bool, source: string, config: bool}
     */
    public function state(): array
    {
        $config = Config::bool('MCP_ALLOW_PLAIN_HTTP', true);
        $effective = PlainHttp::effective($this->stored(), $config);
        return [
            'allowed' => $effective['allowed'],
            'source'  => $effective['source'],
            'config'  => $config,
        ];
    }

    public function save(bool $allowed, int $userId): void
    {
        (new SettingsRegistry($this->db))->setFlag('mcp_plain_http', $allowed, $userId);
    }

    private function stored(): ?int
    {
        try {
            $value = (new SettingsRegistry($this->db))->flag('mcp_plain_http');
        } catch (\Throwable) {
            return null;
        }
        if ($value === null || $value === false || $value === '') {
            return null;
        }
        return (int) $value;
    }
}
