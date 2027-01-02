<?php

declare(strict_types=1);

namespace Dashboard\Tests\Unit;

use Dashboard\Health\MealEstimator;
use Dashboard\Health\MealLog;
use Dashboard\Health\PeeLog;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

final class PeeLogRulesTest extends TestCase
{
    /** @return array<string, mixed> */
    private static function entry(?int $color = null, array $tags = [], string $at = '2026-11-27T10:00:00-06:00'): array
    {
        return ['date' => substr($at, 0, 10), 'logged_at' => $at, 'color' => $color, 'tags' => $tags];
    }

    public function testFlagsAreNotesAndPointToADoctorWhenTheyShould(): void
    {
        $keys = static fn (array $week): array => array_column(PeeLog::flags($week), 'key');
        self::assertSame([], $keys([]));
        self::assertSame([], $keys([self::entry(4), self::entry(4)]), 'Two dark ones are not a pattern.');
        self::assertSame(['dark'], $keys([self::entry(4), self::entry(), self::entry(5), self::entry(4)]));
        self::assertSame([], $keys([self::entry(2), self::entry(5), self::entry(5), self::entry(4)]), 'The newest is pale.');
        self::assertSame(['blood'], $keys([self::entry(2), self::entry(6)]));
        self::assertSame(['blood', 'pain'], $keys([self::entry(null, ['blood', 'pain'])]));
        self::assertStringContainsString('Nov 27. Call your doctor', PeeLog::flags([self::entry(6)])[0]['text']);
    }

    public function testANightIsTheSleepOfThatNightOrElseTheClock(): void
    {
        $at = static fn (string $time): DateTimeImmutable => new DateTimeImmutable($time . ' America/Chicago');
        self::assertNull(PeeLog::nightOf($at('2026-11-26 22:30'), []));
        self::assertSame('2026-11-27', PeeLog::nightOf($at('2026-11-26 23:30'), []));
        self::assertSame('2026-11-27', PeeLog::nightOf($at('2026-11-27 03:00'), []));
        self::assertNull(PeeLog::nightOf($at('2026-11-27 06:30'), []));
        $slept = ['2026-11-27' => [$at('2026-11-27 00:40')->getTimestamp(), $at('2026-11-27 08:10')->getTimestamp()]];
        self::assertNull(PeeLog::nightOf($at('2026-11-26 23:30'), $slept), 'Still up.');
        self::assertSame('2026-11-27', PeeLog::nightOf($at('2026-11-27 07:00'), $slept));
    }

    public function testTheLongestWaitLeavesOutWhatWasNotLogged(): void
    {
        $at = static fn (string $time): array => self::entry(null, [], $time . ':00-06:00');
        self::assertSame(['2026-11-27' => 7.5, '2026-11-24' => 2.0], PeeLog::gaps([
            $at('2026-11-27T10:00'), $at('2026-11-27T06:30'), $at('2026-11-26T23:00'), $at('2026-11-24T10:00'), $at('2026-11-24T08:00'),
        ]));
    }

    public function testThePageNamesTheSameColorsAndTags(): void
    {
        $js = (string) file_get_contents(dirname(__DIR__, 2) . '/public/assets/js/pee.js');
        foreach (PeeLog::COLORS as $color => $label) {
            self::assertStringContainsString($color . ": '" . $label . "'", $js);
        }
        foreach ([...PeeLog::TAGS, ...PeeLog::AMOUNTS] as $word) {
            self::assertStringContainsString($word . ": '" . ucfirst($word) . "'", $js);
        }
    }

    public function testTheMealIsGuessedFromTheClock(): void
    {
        self::assertSame(['breakfast', 'lunch', 'snack', 'dinner', 'snack'], array_map(MealLog::guessType(...), [7 * 60, 12 * 60, 16 * 60, 19 * 60, 23 * 60]));
    }

    public function testOnlyNumbersThatCanBeRightAreTakenFromTheModel(): void
    {
        self::assertSame(
            ['kcal' => 520.0, 'protein_g' => 38.0, 'fat_g' => 21.0],
            MealEstimator::read("Sure!\n```json\n{\"kcal\": 520, \"protein_g\": \"38\", \"fat_g\": 21.2, \"carb_g\": null}\n```")
        );
        self::assertNull(MealEstimator::read('About 500 calories.'));
        self::assertNull(MealEstimator::read('{"kcal": 52000, "protein_g": 30}'));
        self::assertNull(MealEstimator::read('{"kcal": 0, "protein_g": 0}'));
    }
}
