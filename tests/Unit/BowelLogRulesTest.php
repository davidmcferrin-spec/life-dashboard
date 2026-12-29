<?php

declare(strict_types=1);

namespace Dashboard\Tests\Unit;

use Dashboard\Health\BowelLog;
use Dashboard\Health\DrinkLog;
use PHPUnit\Framework\TestCase;

final class BowelLogRulesTest extends TestCase
{
    public function testAGapIsThreeWholeDays(): void
    {
        $gaps = static fn (array $days, string $from = '2026-11-01'): array => array_map(
            static fn (array $gap): string => implode(' ', $gap),
            BowelLog::gaps($days, $from, '2026-11-30', '2026-11-30')
        );
        self::assertSame([], $gaps([]));
        self::assertSame([], $gaps(['2026-11-26', '2026-11-29']), 'Two days between.');
        self::assertSame(['2026-11-26 2026-11-28 3'], $gaps(['2026-11-25', '2026-11-29']));
        // Still running. Today is not over.
        self::assertSame([], $gaps(['2026-11-27']));
        self::assertSame(['2026-11-27 2026-11-29 3'], $gaps(['2026-11-26']));
        // Began before the first day shown. It is drawn from there with its whole length.
        self::assertSame(['2026-11-01 2026-11-02 5'], $gaps(['2026-10-28', '2026-11-03', '2026-11-05', '2026-11-08', '2026-11-11', '2026-11-14', '2026-11-17', '2026-11-20', '2026-11-23', '2026-11-26', '2026-11-29']));
    }

    public function testFlagsAreNotes(): void
    {
        self::assertSame([], BowelLog::flags(null, null));
        self::assertSame([], BowelLog::flags(3.0, null));
        self::assertSame(['gap'], array_column(BowelLog::flags(3.1, null), 'key'));
        $blood = BowelLog::flags(0.2, 'Nov 27');
        self::assertSame('blood', $blood[0]['key']);
        self::assertStringContainsString('doctor', $blood[0]['text']);
    }

    public function testThePageNamesTheSameTypesAndTags(): void
    {
        $js = (string) file_get_contents(dirname(__DIR__, 2) . '/public/assets/js/bowel.js');
        foreach (BowelLog::TYPES as $type => $label) {
            self::assertStringContainsString($type . ": '" . $label . "'", $js);
        }
        foreach (BowelLog::TAGS as $tag) {
            self::assertStringContainsString($tag . ": '" . ucfirst($tag) . "'", $js);
        }
    }

    public function testAStreakSurvivesADayThatIsNotOver(): void
    {
        self::assertSame(2, DrinkLog::streak(['2026-11-29', '2026-11-28', '2026-11-26'], '2026-11-30'));
        self::assertSame(1, DrinkLog::streak(['2026-11-30', '2026-11-28'], '2026-11-30'));
        self::assertSame(0, DrinkLog::streak(['2026-11-27'], '2026-11-30'));
        self::assertNull(DrinkLog::usualTime([420, 430]));
        self::assertSame('7:10 AM', DrinkLog::usualTime([600, 420, 430]));
    }
}
