<?php

declare(strict_types=1);

namespace Dashboard\Tests\Unit;

use Dashboard\Api\V1\Scope;
use Dashboard\Fitness\FitnessPlan;
use Dashboard\Fitness\FitnessRules;
use PHPUnit\Framework\TestCase;

final class FitnessRulesTest extends TestCase
{
    public function testSquareIsGreenYellowOrBlank(): void
    {
        self::assertSame('green', FitnessRules::square(['move' => 'yes', 'fuel' => 'yes', 'recover' => 'yes']));
        self::assertSame('yellow', FitnessRules::square(['move' => 'yes', 'fuel' => 'no', 'recover' => 'unknown']));
        self::assertSame('yellow', FitnessRules::square(['move' => 'unknown', 'fuel' => 'unknown', 'recover' => 'unknown', 'floor_day' => 'yes']));
        self::assertSame('blank', FitnessRules::square(['move' => 'no', 'fuel' => 'unknown', 'recover' => 'no']));
    }

    public function testStreakWarnsOnOneBlankAndResetsOnTwo(): void
    {
        $kept = FitnessRules::streak(['green', 'yellow', 'blank', 'green']);
        self::assertSame(3, $kept['streak']);
        self::assertFalse($kept['warning']);

        $warn = FitnessRules::streak(['green', 'green', 'blank']);
        self::assertSame(2, $warn['streak']);
        self::assertTrue($warn['warning']);

        $reset = FitnessRules::streak(['green', 'blank', 'blank', 'yellow']);
        self::assertSame(1, $reset['streak']);
        self::assertFalse($reset['warning']);
        self::assertFalse($reset['reset']);
    }

    public function testPrefillUsesStoredHealthAndDoesNotInvent(): void
    {
        $filled = FitnessRules::prefill(
            ['sleep_hours' => null, 'hrv_ms' => null, 'steps' => 9000, 'weight' => null, 'session_done' => null],
            ['sleep_minutes' => 450, 'hrv_ms' => 42, 'resting_hr' => 58, 'steps' => 8000, 'weight_kg' => 80],
            [['id' => 1, 'title' => 'Walk']],
            'lb'
        );
        self::assertSame(7.5, $filled['fields']['sleep_hours']);
        self::assertSame(42.0, $filled['fields']['hrv_ms']);
        self::assertSame(9000, $filled['fields']['steps']);
        self::assertSame(176.4, $filled['fields']['weight']);
        self::assertSame('yes', $filled['fields']['session_done']);
        self::assertSame('health_daily.sleep_minutes', $filled['provenance']['sleep_hours']);
        self::assertSame('health_workouts', $filled['provenance']['session_done']);

        $empty = FitnessRules::prefill(
            ['sleep_hours' => null, 'hrv_ms' => null, 'rhr_bpm' => null, 'steps' => null, 'weight' => null],
            null,
            [],
            'lb'
        );
        self::assertNull($empty['fields']['sleep_hours']);
        self::assertNull($empty['fields']['hrv_ms']);
        self::assertArrayNotHasKey('sleep_hours', $empty['provenance']);

        $kept = FitnessRules::prefill(
            ['sleep_hours' => 7.5, 'hrv_ms' => 42.0, 'steps' => 8000.0, 'weight' => null, 'session_done' => 'yes'],
            ['sleep_minutes' => 450, 'hrv_ms' => 42, 'resting_hr' => 58, 'steps' => 8000, 'weight_kg' => 80],
            [['id' => 1]],
            'lb',
            ['sleep_hours' => 'health_daily.sleep_minutes', 'hrv_ms' => 'health_daily.hrv_ms', 'steps' => 'health_daily.steps', 'session_done' => 'health_workouts'],
            ['notes']
        );
        self::assertSame('health_daily.sleep_minutes', $kept['provenance']['sleep_hours']);
        self::assertSame('health_workouts', $kept['provenance']['session_done']);

        $changed = FitnessRules::prefill(
            ['sleep_hours' => 6.0, 'hrv_ms' => 42.0],
            ['sleep_minutes' => 450, 'hrv_ms' => 42],
            [],
            'lb',
            ['sleep_hours' => 'health_daily.sleep_minutes', 'hrv_ms' => 'health_daily.hrv_ms'],
            ['sleep_hours']
        );
        self::assertSame('log', $changed['provenance']['sleep_hours']);
        self::assertSame('health_daily.hrv_ms', $changed['provenance']['hrv_ms']);
    }

    public function testRecentTopicLooksAtSentFlagsInTheWindow(): void
    {
        $flags = [
            ['day' => '2026-12-20', 'topic' => 'sleep', 'status' => 'held'],
            ['day' => '2026-12-24', 'topic' => 'sleep', 'status' => 'sent'],
            ['day' => '2026-12-26', 'topic' => 'steps', 'status' => 'sent'],
        ];
        self::assertTrue(FitnessRules::topicSentRecently($flags, 'sleep', '2026-12-26', 3));
        self::assertFalse(FitnessRules::topicSentRecently($flags, 'sleep', '2026-12-28', 3));
        self::assertFalse(FitnessRules::topicSentRecently($flags, 'protein', '2026-12-26', 3));
    }

    public function testGridRowsAreSixSquares(): void
    {
        $days = [];
        for ($i = 1; $i <= 8; $i++) {
            $days[] = ['day' => $i];
        }
        $rows = FitnessRules::gridRows($days);
        self::assertCount(2, $rows);
        self::assertCount(6, $rows[0]);
        self::assertCount(2, $rows[1]);
    }

    public function testPlanHasThirtyDaysAndHonorsClearance(): void
    {
        $days = FitnessPlan::days(['days_per_week' => 3, 'session_min' => 40, 'experience' => 'new', 'safety_screen' => 'clear']);
        self::assertCount(30, $days);
        self::assertSame('benchmark', $days[0]['session_type']);
        self::assertSame('10 minute walk', $days[0]['floor_text']);
        $held = FitnessPlan::days(['safety_screen' => 'needs_clearance']);
        foreach ($held as $day) {
            if (in_array($day['day'], [1, 28, 29, 30], true)) {
                continue;
            }
            self::assertContains($day['session_type'], ['walk', 'mobility']);
        }
    }

    public function testFitnessReadFollowsHealthRead(): void
    {
        $read = Scope::normalize(['read']);
        $write = Scope::normalize(['write']);
        self::assertContains('fitness:read', $read);
        self::assertNotContains('fitness:write', $read);
        self::assertContains('fitness:read', $write);
        self::assertNotContains('fitness:write', $write);
        self::assertTrue(Scope::allows(['*'], 'fitness:read'));
        self::assertFalse(Scope::allows(['*'], 'fitness:write'));
        self::assertTrue(Scope::allows(['fitness:write'], 'fitness:read'));
        self::assertSame('fitness:read', Scope::forPath('/api/v1/fitness/today', false));
        self::assertSame('fitness:write', Scope::forPath('/api/v1/fitness/log', true));
        self::assertSame(['fitness:read'], Scope::normalize(['fitness:read']));
        self::assertSame(['fitness:write'], Scope::normalize(['fitness:write']));
    }
}
