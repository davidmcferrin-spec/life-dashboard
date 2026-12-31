<?php

declare(strict_types=1);

namespace Dashboard\Health;

/**
 * One workout can come from Strava and from the phone, a few minutes apart, and the phone can hold it more than once
 * when several apps write to Health Connect. All of them stay stored, and a page shows one: the one from Strava, which
 * has the distance and the name, or else the longest.
 */
final class SameWorkout
{
    /**
     * @param list<array<string, mixed>> $rows each with authority, started_at, ended_at, and minutes
     * @return list<array<string, mixed>>
     */
    public static function once(array $rows): array
    {
        $kept = [];
        $phone = [];
        foreach ($rows as $i => $row) {
            $span = self::span($row);
            if ($span === null) {
                continue;
            }
            if ($row['authority'] === 'strava') {
                self::keep($kept, $span);
            } elseif (in_array($row['authority'], ['health_connect', 'samsung'], true)) {
                $phone[$i] = $span;
            }
        }
        // PHP's sort is stable, so of two copies the first one stays.
        uasort($phone, static fn (array $a, array $b): int => ($b[1] - $b[0]) <=> ($a[1] - $a[0]));
        foreach ($phone as $i => $span) {
            if (self::held($kept, $span)) {
                unset($rows[$i]);
            } else {
                self::keep($kept, $span);
            }
        }

        return array_values($rows);
    }

    /**
     * @param array<int, list<array{int, int}>> $kept by each day a workout touches, so years of them stay quick to compare
     * @param array{int, int} $span
     */
    private static function keep(array &$kept, array $span): void
    {
        for ($day = intdiv($span[0], 86400); $day <= intdiv($span[1], 86400); $day++) {
            $kept[$day][] = $span;
        }
    }

    /**
     * Whether half of the shorter one is inside a workout that is already kept.
     *
     * @param array<int, list<array{int, int}>> $kept
     * @param array{int, int} $span
     */
    private static function held(array $kept, array $span): bool
    {
        for ($day = intdiv($span[0], 86400); $day <= intdiv($span[1], 86400); $day++) {
            foreach ($kept[$day] ?? [] as $other) {
                $shared = min($span[1], $other[1]) - max($span[0], $other[0]);
                if (2 * $shared >= min($span[1] - $span[0], $other[1] - $other[0])) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $row
     * @return array{int, int}|null
     */
    private static function span(array $row): ?array
    {
        $start = (int) strtotime($row['started_at'] . ' UTC');
        $end = !empty($row['ended_at']) ? (int) strtotime($row['ended_at'] . ' UTC') : $start + (int) round(60 * (float) ($row['minutes'] ?? 0));

        return $end > $start ? [$start, $end] : null;
    }
}
