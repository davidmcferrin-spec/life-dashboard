<?php

declare(strict_types=1);

namespace Dashboard\Tests\Unit;

use Dashboard\Config;
use Dashboard\Home\HomeSettings;
use PHPUnit\Framework\TestCase;

final class HomeSettingsTest extends TestCase
{
    protected function tearDown(): void
    {
        Config::overlay('APP_SECRET', null);
    }

    public function testClearingTheAddressDoesNotStoreANewlySubmittedToken(): void
    {
        Config::overlay('APP_SECRET', 'unit-test-app-secret-value');
        $db = new HomeSettingsMemory();
        $settings = new HomeSettings($db);
        $settings->save([
            'base_url' => 'http://ha.lan:8123',
            'api_secret' => 'home-token-not-in-the-clear-99',
        ], 1);
        self::assertSame('home-token-not-in-the-clear-99', $settings->connection()['token'] ?? null);

        $settings->save([
            'base_url' => '',
            'api_secret' => 'replacement-token-not-in-the-clear-77',
        ], 1);
        self::assertSame('', $settings->view()['base_url']);
        self::assertFalse($settings->view()['configured']);
        self::assertNull($settings->connection());
        self::assertSame('', $settings->view()['secret_hint']);
    }
}

final class HomeSettingsMemory extends \Dashboard\DB\Database
{
    public function __construct()
    {
    }

    /** @var array<string, string> */
    public array $rows = [];

    public function fetchOne(string $sql, array $params = []): ?array
    {
        $key = (string) ($params[0] ?? '');
        if (!isset($this->rows[$key])) {
            return null;
        }

        return ['value_type' => 'secret', 'value_text' => null, 'value_encrypted' => $this->rows[$key]];
    }

    public function execute(string $sql, array $params = []): int
    {
        if (str_starts_with(ltrim($sql), 'INSERT')) {
            $this->rows[(string) $params[0]] = (string) ($params[4] ?? $params[1]);

            return 1;
        }

        return 0;
    }
}
