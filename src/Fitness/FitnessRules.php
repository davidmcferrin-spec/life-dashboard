<?php

declare(strict_types=1);

namespace Dashboard\Fitness;

/**
 * Square, streak, prefill, and trend math. Missing numbers stay missing.
 */
final class FitnessRules
{
    public const MILESTONES = [1, 7, 14, 21, 29, 30];

    public const YESNO = ['yes', 'no', 'unknown'];

    /**
     * @param array<string, mixed> $row
     */
    public static function square(array $row): string
    {
        $move = self::done($row['move'] ?? null) || (($row['floor_day'] ?? null) === 'yes') || (($row['session_done'] ?? null) === 'yes');
        $fuel = self::done($row['fuel'] ?? null);
        $recover = self::done($row['recover'] ?? null);
        if ($move && $fuel && $recover) {
            return 'green';
        }
        if ($move || $fuel || $recover) {
            return 'yellow';
        }

        return 'blank';
    }

    /**
     * Consecutive green or yellow days. One blank is a warning. Two blanks reset.
     *
     * @param list<string> $squares chronological, one per calendar day
     * @return array{streak: int, warning: bool, reset: bool}
     */
    public static function streak(array $squares): array
    {
        $streak = 0;
        $blankRun = 0;
        $warning = false;
        $reset = false;
        foreach ($squares as $square) {
            if ($square === 'green' || $square === 'yellow') {
                $streak++;
                $blankRun = 0;
                $warning = false;
                $reset = false;
                continue;
            }
            $blankRun++;
            if ($blankRun >= 2) {
                $streak = 0;
                $warning = false;
                $reset = true;
            } else {
                $warning = true;
                $reset = false;
            }
        }

        return ['streak' => $streak, 'warning' => $warning, 'reset' => $reset];
    }

    public static function challengeDay(?string $startDate, string $day): ?int
    {
        if ($startDate === null || $startDate === '') {
            return null;
        }
        $start = new \DateTimeImmutable($startDate);
        $when = new \DateTimeImmutable($day);
        $diff = (int) $start->diff($when)->format('%r%a');
        if ($diff < 0) {
            return null;
        }

        return $diff + 1;
    }

    public static function milestone(?int $challengeDay): bool
    {
        return $challengeDay !== null && in_array($challengeDay, self::MILESTONES, true);
    }

    /**
     * Fill empty log fields from stored health. Never invent a missing number.
     * A later upsert keeps the stored source unless the caller sent a new value.
     *
     * @param array<string, mixed> $incoming
     * @param array<string, mixed>|null $healthDaily
     * @param list<array<string, mixed>> $workouts
     * @param array<string, string> $storedProvenance
     * @param list<string> $supplied
     * @return array{fields: array<string, mixed>, provenance: array<string, string>}
     */
    public static function prefill(
        array $incoming,
        ?array $healthDaily,
        array $workouts,
        string $units,
        array $storedProvenance = [],
        array $supplied = [],
    ): array {
        $fields = $incoming;
        $provenance = [];
        $health = $healthDaily ?? [];

        self::take($fields, $provenance, $storedProvenance, $supplied, 'sleep_hours', self::sleepHours($health['sleep_minutes'] ?? null), 'health_daily.sleep_minutes');
        self::take($fields, $provenance, $storedProvenance, $supplied, 'hrv_ms', self::num($health['hrv_ms'] ?? null), 'health_daily.hrv_ms');
        self::take($fields, $provenance, $storedProvenance, $supplied, 'rhr_bpm', self::num($health['resting_hr'] ?? null), 'health_daily.resting_hr');
        self::take($fields, $provenance, $storedProvenance, $supplied, 'steps', self::num($health['steps'] ?? null), 'health_daily.steps');
        self::take($fields, $provenance, $storedProvenance, $supplied, 'weight', self::weight($health['weight_kg'] ?? null, $units), $units === 'kg' ? 'health_daily.weight_kg' : 'health_daily.weight_kg as lb');

        $sessionSupplied = in_array('session_done', $supplied, true);
        if ($sessionSupplied && !self::empty($fields['session_done'] ?? null)) {
            $provenance['session_done'] = 'log';
        } elseif (!self::empty($fields['session_done'] ?? null)) {
            $provenance['session_done'] = $storedProvenance['session_done'] ?? 'log';
        } elseif ($workouts !== []) {
            $fields['session_done'] = 'yes';
            $provenance['session_done'] = 'health_workouts';
        }
        if ($workouts !== []) {
            $provenance['workouts'] = 'health_workouts';
        }

        return ['fields' => $fields, 'provenance' => $provenance];
    }

    /**
     * @param list<array{day: string, topic: string, status: string}> $flags
     */
    public static function topicSentRecently(array $flags, string $topic, string $today, int $days = 3): bool
    {
        $days = max(1, $days);
        $from = (new \DateTimeImmutable($today))->modify('-' . ($days - 1) . ' days')->format('Y-m-d');
        foreach ($flags as $flag) {
            if (($flag['topic'] ?? '') !== $topic) {
                continue;
            }
            if (($flag['status'] ?? '') !== 'sent') {
                continue;
            }
            $day = (string) ($flag['day'] ?? '');
            if ($day >= $from && $day <= $today) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<array{day: string, value: float|int|null}> $series
     * @return array{avg_7: ?float, avg_28: ?float, direction: ?string, avg_7_only: bool}
     */
    public static function trend(array $series, string $today, bool $weightOnly = false): array
    {
        $avg7 = self::average($series, $today, 7);
        $avg28 = $weightOnly ? null : self::average($series, $today, 28);
        $prev7 = self::average($series, (new \DateTimeImmutable($today))->modify('-7 days')->format('Y-m-d'), 7);
        $direction = null;
        if ($avg7 !== null && $prev7 !== null) {
            $delta = $avg7 - $prev7;
            $scale = max(abs($prev7), 1.0);
            if (abs($delta) / $scale < 0.03) {
                $direction = 'flat';
            } else {
                $direction = $delta > 0 ? 'up' : 'down';
            }
        }

        return [
            'avg_7' => $avg7,
            'avg_28' => $avg28,
            'direction' => $direction,
            'avg_7_only' => $weightOnly,
        ];
    }

    /**
     * @param list<array<string, mixed>> $days
     * @return list<list<array<string, mixed>>>
     */
    public static function gridRows(array $days): array
    {
        return array_chunk($days, 6);
    }

    private static function done(mixed $value): bool
    {
        return $value === 'yes';
    }

    private static function empty(mixed $value): bool
    {
        return $value === null || $value === '';
    }

    /**
     * @param array<string, mixed> $fields
     * @param array<string, string> $provenance
     * @param array<string, string> $storedProvenance
     * @param list<string> $supplied
     */
    private static function take(
        array &$fields,
        array &$provenance,
        array $storedProvenance,
        array $supplied,
        string $key,
        mixed $value,
        string $source,
    ): void {
        $callerSet = in_array($key, $supplied, true);
        if (!self::empty($fields[$key] ?? null)) {
            if ($callerSet) {
                $provenance[$key] = 'log';
            } else {
                $provenance[$key] = $storedProvenance[$key] ?? 'log';
            }

            return;
        }
        if ($value === null) {
            return;
        }
        $fields[$key] = $value;
        $provenance[$key] = $source;
    }

    private static function sleepHours(mixed $minutes): ?float
    {
        if ($minutes === null || $minutes === '' || !is_numeric($minutes)) {
            return null;
        }

        return round(((float) $minutes) / 60, 2);
    }

    private static function num(mixed $value): ?float
    {
        if ($value === null || $value === '' || !is_numeric($value)) {
            return null;
        }

        return (float) $value;
    }

    private static function weight(mixed $kg, string $units): ?float
    {
        $n = self::num($kg);
        if ($n === null) {
            return null;
        }
        if ($units === 'kg') {
            return round($n, 2);
        }

        return round($n * 2.2046226218, 1);
    }

    /**
     * @param list<array{day: string, value: float|int|null}> $series
     */
    private static function average(array $series, string $end, int $days): ?float
    {
        $from = (new \DateTimeImmutable($end))->modify('-' . ($days - 1) . ' days')->format('Y-m-d');
        $sum = 0.0;
        $n = 0;
        foreach ($series as $point) {
            $day = (string) ($point['day'] ?? '');
            if ($day < $from || $day > $end) {
                continue;
            }
            if (!isset($point['value']) || $point['value'] === null || $point['value'] === '') {
                continue;
            }
            $sum += (float) $point['value'];
            $n++;
        }
        if ($n === 0) {
            return null;
        }

        return round($sum / $n, 2);
    }
}
