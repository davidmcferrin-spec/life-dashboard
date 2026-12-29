<?php

declare(strict_types=1);

namespace Dashboard\Tests\Unit;

use Dashboard\Health\SleepSessions;
use PHPUnit\Framework\TestCase;

final class SleepSessionsTest extends TestCase
{
    /** Hours of sleep from [start hour, end hour, staged]. */
    private static function hours(array ...$sessions): float
    {
        return SleepSessions::day(array_map(static fn (array $s): array => [
            'start' => (int) ($s[0] * 3600), 'end' => (int) ($s[1] * 3600), 'stages' => ($s[2] ?? false) ? ['light_min' => 60.0] : [],
        ], $sessions))['total'] / 60;
    }

    public function testOverlappingSessionsAreOneSleep(): void
    {
        self::assertSame(7.0, self::hours([0, 7]));
        self::assertSame(7.0, self::hours([0, 7], [0, 7], [0, 7]));
        self::assertSame(7.0, self::hours([-1, 9], [0, 7, true]), 'The staged session wins over a longer guess.');
        self::assertSame(8.0, self::hours([0, 8], [2, 3, true]), 'A staged piece does not replace the night.');
    }

    public function testSeparateSleepsAdd(): void
    {
        self::assertSame(8.5, self::hours([0, 7], [13, 14.5]));
        self::assertSame(6.5, self::hours([0, 4], [3.5, 6.5]), 'A small overlap is counted once.');
        self::assertSame(0.0, self::hours());
    }
}
