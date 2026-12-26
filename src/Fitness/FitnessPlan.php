<?php

declare(strict_types=1);

namespace Dashboard\Fitness;

/**
 * Builds a 30-day outline from the saved profile. Jim can replace the cycle later.
 */
final class FitnessPlan
{
    /**
     * @param array<string, mixed> $profile
     * @return list<array{day: int, session_type: string, session_text: string, floor_text: string, focus_text: string}>
     */
    public static function days(array $profile): array
    {
        $clearance = ($profile['safety_screen'] ?? null) === 'needs_clearance';
        $daysPerWeek = (int) ($profile['days_per_week'] ?? 3);
        $daysPerWeek = max(1, min(7, $daysPerWeek === 0 ? 3 : $daysPerWeek));
        $minutes = (int) ($profile['session_min'] ?? 30);
        $minutes = max(10, min(180, $minutes === 0 ? 30 : $minutes));
        $experience = (string) ($profile['experience'] ?? 'new');
        $goals = is_array($profile['goals'] ?? null) ? $profile['goals'] : [];
        $out = [];
        for ($day = 1; $day <= 30; $day++) {
            $out[] = self::one($day, $clearance, $daysPerWeek, $minutes, $experience, $goals);
        }

        return $out;
    }

    /**
     * @param list<mixed> $goals
     * @return array{day: int, session_type: string, session_text: string, floor_text: string, focus_text: string}
     */
    private static function one(int $day, bool $clearance, int $daysPerWeek, int $minutes, string $experience, array $goals): array
    {
        $floor = '10 minute walk';
        $focus = self::focus($day);
        if ($day === 1) {
            return self::row($day, 'benchmark', 'Warm up, then the Day 1 tests: push-ups, sit-to-stand for 60 seconds, plank, and a mile.', $floor, $focus);
        }
        if ($day === 29) {
            return self::row($day, 'benchmark', 'Repeat the Day 1 tests with the same setup.', $floor, $focus);
        }
        if ($day === 30) {
            return self::row($day, 'results', 'Easy walk and a recap of the cycle.', $floor, $focus);
        }
        if ($day === 28) {
            return self::row($day, 'easy', 'Walk and 10 minutes of mobility so the retest starts fresh.', $floor, $focus);
        }
        if ($clearance) {
            $type = $day % 2 === 0 ? 'mobility' : 'walk';
            $text = $type === 'walk'
                ? 'Easy walk, ' . min($minutes, 30) . ' minutes. Floor version still counts.'
                : 'Mobility for hips, upper back, ankles, and shoulders, 10 minutes.';

            return self::row($day, $type, $text, $floor, $focus);
        }

        $slot = (($day - 2) % 7) + 1;
        $strengthDays = min($daysPerWeek, 5);
        $zone2 = self::zone2Count($goals, $daysPerWeek);
        if ($slot <= $strengthDays && $slot <= 5) {
            return self::row($day, 'strength', self::strength($day, $minutes, $experience, $slot), $floor, $focus);
        }
        if ($slot <= $strengthDays + $zone2) {
            $zoneMin = self::zoneMinutes($day, $experience);

            return self::row($day, 'zone2', 'Steady cardio for ' . $zoneMin . ' minutes. Full sentences should still be possible.', $floor, $focus);
        }

        return self::row($day, 'walk', 'Easy walk, 20 minutes, plus 10 minutes of mobility.', $floor, $focus);
    }

    /**
     * @param list<mixed> $goals
     */
    private static function zone2Count(array $goals, int $daysPerWeek): int
    {
        $top = (string) ($goals[0] ?? '');
        if ($top === 'lose_fat' || $top === 'improve_fitness') {
            return min(3, max(1, 7 - min($daysPerWeek, 5)));
        }

        return 2;
    }

    private static function zoneMinutes(int $day, string $experience): int
    {
        $base = $experience === 'intermediate' ? 35 : 25;
        if ($day >= 20) {
            return $base + 10;
        }
        if ($day >= 12) {
            return $base + 5;
        }

        return $base;
    }

    private static function strength(int $day, int $minutes, string $experience, int $slot): string
    {
        $pattern = $slot % 2 === 1 ? 'A' : 'B';
        $rir = $day <= 7 || $experience !== 'intermediate' ? '2 to 3 reps in reserve' : '1 to 2 reps in reserve';
        $reps = $experience === 'intermediate' ? '6 to 12 reps' : '8 to 15 reps';
        $moves = $pattern === 'A'
            ? 'sit-to-stand or squat, hinge, push, pull, carry'
            : 'split squat or step-up, hinge, overhead or incline push, row, core';

        return 'Full body ' . $pattern . ', ' . $minutes . ' minutes: ' . $moves . '. ' . $reps . ', ' . $rir . '.';
    }

    private static function focus(int $day): string
    {
        return match ($day) {
            1 => 'Milestone: Day 1. Record the starting tests.',
            2 => 'Set a bedtime and an alarm 30 minutes before it.',
            3 => 'Pick three protein meals you will actually eat.',
            4 => 'Stop each strength set with a few good reps left.',
            5 => 'Zone 2 is a pace where you can still talk.',
            6 => 'Shop and cook for the next few days.',
            7 => 'Milestone: first week. Recap and keep the targets.',
            8 => 'Add one rep or the smallest load step.',
            9 => 'Set a step floor a little above the recent average.',
            10 => 'Give the tightest area the full mobility block.',
            11 => 'Keep water steady through the day.',
            12 => 'Add 5 minutes to zone 2.',
            13 => 'Keep the same wake time.',
            14 => 'Milestone: halfway. Compare this week with week 1.',
            15 => 'Follow the planned step up.',
            16 => 'Check form on one main set.',
            17 => 'Try one new protein meal.',
            18 => 'Walk 10 minutes after the largest meal.',
            19 => 'If readiness is low, use the lighter session and still count it.',
            20 => 'Add 5 minutes to zone 2.',
            21 => 'Milestone: week 3. Recap and decide whether to hold or ease.',
            22 => 'Repeat the best session from last week at the same load.',
            23 => 'Keep the daily three even if the session is short.',
            24 => 'Note one goal for the next cycle.',
            25 => 'Raise the step floor only if most days already hit it.',
            26 => 'Count how many nights hit the bedtime target.',
            27 => 'Normal session. Prep the easy day.',
            28 => 'Easy day. Walk and mobility only.',
            29 => 'Milestone: retest with the same setup as Day 1.',
            30 => 'Milestone: results. Recap and start the next cycle.',
            default => 'Do today\'s session or the floor version.',
        };
    }

    /**
     * @return array{day: int, session_type: string, session_text: string, floor_text: string, focus_text: string}
     */
    private static function row(int $day, string $type, string $session, string $floor, string $focus): array
    {
        return [
            'day' => $day,
            'session_type' => $type,
            'session_text' => $session,
            'floor_text' => $floor,
            'focus_text' => $focus,
        ];
    }
}
