<?php

declare(strict_types=1);

namespace Dashboard\Health;

/**
 * One workout can come from Strava and from the phone, a few minutes apart. Both stay stored, and a page shows
 * the one from Strava, which has the distance and the name.
 */
final class SameWorkout
{
    /**
     * @param list<array<string, mixed>> $rows each with authority, started_at, ended_at, and minutes
     * @return list<array<string, mixed>>
     */
    public static function once(array $rows): array
    {
        $strava = [];
        foreach ($rows as $row) {
            $span = self::span($row);
            if ($row['authority'] === 'strava' && $span !== null) {
                $strava[] = $span;
            }
        }

        return array_values(array_filter($rows, static function (array $row) use ($strava): bool {
            if (!in_array($row['authority'], ['health_connect', 'samsung'], true)) {
                return true;
            }
            $span = self::span($row);
            foreach ($span === null ? [] : $strava as $other) {
                $shared = min($span[1], $other[1]) - max($span[0], $other[0]);
                if (2 * $shared >= min($span[1] - $span[0], $other[1] - $other[0])) {
                    return false;
                }
            }

            return true;
        }));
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
