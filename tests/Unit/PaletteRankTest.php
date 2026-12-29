<?php

declare(strict_types=1);

namespace Dashboard\Tests\Unit;

use Dashboard\Homelab\Reach;
use Dashboard\Shell\PaletteRank;
use Dashboard\Todo\TodoReminder;
use PHPUnit\Framework\TestCase;

final class PaletteRankTest extends TestCase
{
    public function testAnExactNameBeatsAPartialOne(): void
    {
        self::assertGreaterThan(PaletteRank::score('Money settings', '', 'money'), PaletteRank::score('Money', '', 'money'));
        self::assertSame(0, PaletteRank::score('Money', '', 'zebra'));
    }

    public function testReachTargetTakesTheHostAndPortOnly(): void
    {
        self::assertNotNull(Reach::target('http://nas.local:8989/sonarr'));
        self::assertStringContainsString('8989', (string) Reach::target('http://nas.local:8989/sonarr'));
        self::assertStringContainsString('443', (string) Reach::target('https://nas.local/x'));
        self::assertNull(Reach::target('not a url'));
    }

    public function testReminderTitle(): void
    {
        self::assertSame('1 todo due today', TodoReminder::title(1, 0));
        self::assertSame('2 todos due today, 3 overdue', TodoReminder::title(2, 3));
        self::assertSame('1 todo overdue', TodoReminder::title(0, 1));
        self::assertSame('', TodoReminder::title(0, 0));
    }
}
