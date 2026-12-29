<?php

declare(strict_types=1);

namespace Dashboard\Tests\Unit;

use Dashboard\Api\V1\Scope;
use Dashboard\Mcp\AgentPrompt;
use PHPUnit\Framework\TestCase;

final class McpGapScopeTest extends TestCase
{
    public function testGapPathsKeepTheRestScope(): void
    {
        self::assertSame('widgets:read', Scope::forPath('/api/weather', false));
        self::assertSame('widgets:read', Scope::forPath('/api/pings', false));
        self::assertSame('widgets:write', Scope::forPath('/api/pings/3/update', true));
        self::assertSame('widgets:read', Scope::forPath('/api/v1/clock', false));
        self::assertSame('widgets:write', Scope::forPath('/api/v1/clock', true));
        self::assertSame('widgets:write', Scope::forPath('/api/clock/alarm-sound/delete', true));
        self::assertFalse(Scope::allows(['metrics:write'], 'widgets:write'));
        $access = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Api/AgentAccess.php');
        self::assertMatchesRegularExpression("/private const OPEN = \\[[^\\]]+\\];/", $access);
        preg_match("/private const OPEN = \\[([^\\]]+)\\];/", $access, $open);
        self::assertStringNotContainsString("'clock'", $open[1]);
        self::assertSame('widgets:read', Scope::forPath('/api/time', false));
        self::assertSame('clipboards:read', Scope::forPath('/api/cloudpad', false));
        self::assertSame('clipboards:write', Scope::forPath('/api/cloudpad/2/save', true));
        self::assertSame('flights:read', Scope::forPath('/api/flights', false));
        self::assertSame('packages:write', Scope::forPath('/api/packages/create', true));
        self::assertSame('bookmarks:write', Scope::forPath('/api/bookmarks/create', true));
        self::assertSame('invest:write', Scope::forPath('/api/v1/invest/positions', true));
    }

    public function testPromptListsCanonicalToolsBeforeAliases(): void
    {
        $prompt = AgentPrompt::text();
        self::assertStringContainsString('Deprecated aliases still work', $prompt);
        self::assertStringContainsString('log_metric', $prompt);
        self::assertStringContainsString('list_spotify_devices', $prompt);
        self::assertStringContainsString('list_bookmarks', $prompt);
        self::assertStringContainsString('list_cloudpad', $prompt);
        self::assertStringContainsString('get_weather', $prompt);
        self::assertStringContainsString('get_clock', $prompt);
        self::assertLessThan(
            strpos($prompt, 'increment_datapoint are log_metric'),
            strpos($prompt, 'Use a named canonical tool'),
        );
    }
}
