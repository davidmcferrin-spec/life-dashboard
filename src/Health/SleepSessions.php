<?php

declare(strict_types=1);

namespace Dashboard\Health;

/**
 * One day's sleep from the sessions Health Connect holds. A watch, the phone, and another app can each
 * write the same night, so sessions that overlap are one sleep and are not added together.
 */
final class SleepSessions
{
    private const STAGES = ['deep_min', 'light_min', 'rem_min', 'awake_min'];

    /**
     * @param list<array{start: int, end: int, stages: array<string, float>}> $sessions start and end are unix seconds
     * @return array{total: float, stages: array{deep_min: float, light_min: float, rem_min: float, awake_min: float}}
     */
    public static function day(array $sessions): array
    {
        $rows = [];
        foreach ($sessions as $session) {
            if ($session['end'] > $session['start']) {
                // A session with stages comes from a watch. It wins over a longer guess, but a staged nap does not win over the night.
                $staged = array_sum($session['stages']) > 0;
                $rows[] = $session + ['rank' => ($session['end'] - $session['start']) * ($staged ? 2 : 1)];
            }
        }
        usort($rows, static fn (array $a, array $b): int => [$b['rank'], $a['start'], $a['end']] <=> [$a['rank'], $b['start'], $b['end']]);

        $kept = [];
        $total = 0.0;
        $stages = array_fill_keys(self::STAGES, 0.0);
        foreach ($rows as $row) {
            $length = $row['end'] - $row['start'];
            $shared = 0;
            $same = false;
            foreach ($kept as $other) {
                $both = max(0, min($row['end'], $other['end']) - max($row['start'], $other['start']));
                $same = $same || $both * 2 >= min($length, $other['end'] - $other['start']);
                $shared += $both;
            }
            if ($same || $shared >= $length) {
                continue;
            }
            $kept[] = $row;
            $total += ($length - $shared) / 60;
            foreach (self::STAGES as $key) {
                $stages[$key] += (float) ($row['stages'][$key] ?? 0);
            }
        }

        return ['total' => $total, 'stages' => $stages];
    }

    /**
     * @param array<string, mixed> $row a health_samples row of kind sleep
     * @return array{start: int, end: int, stages: array<string, float>}
     */
    public static function fromSample(array $row): array
    {
        $detail = is_string($row['detail']) ? json_decode($row['detail'], true) : $row['detail'];
        $stages = [];
        foreach (self::STAGES as $key) {
            $stages[$key] = is_array($detail) && is_numeric($detail[$key] ?? null) ? (float) $detail[$key] : 0.0;
        }
        $start = (int) strtotime((string) $row['started_at'] . ' UTC');

        return [
            'start' => $start,
            'end' => $row['ended_at'] !== null ? (int) strtotime((string) $row['ended_at'] . ' UTC') : $start + (int) round((float) $row['value'] * 60),
            'stages' => $stages,
        ];
    }
}
