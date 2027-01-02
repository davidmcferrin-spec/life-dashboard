<?php

declare(strict_types=1);

namespace Dashboard\Health;

/**
 * Picks which overlapping workouts to keep. Samsung export rows and manual logs stay unless they
 * are the same session as a Health Connect row, in which case the export or the log is kept.
 */
final class WorkoutOverlap
{
    public const TOLERANCE = 60;

    /** @var list<string> */
    public const PROTECTED = ['samsung', 'manual'];

    /**
     * Settings will own this later. Until then a Strava activity outranks Health Connect when
     * two records cover the same walk, because Strava has the distance and the name.
     *
     * @var array<string, int>
     */
    public const SOURCE_RANK = [
        'strava' => 0,
        'health_connect' => 1,
        'garmin' => 2,
        'whoop' => 3,
        'oura' => 4,
        'other' => 8,
    ];

    /**
     * @param list<array<string, mixed>> $rows
     * @return array{keep: list<int>, drop: array<int, array{by: int, reason: string}>, clusters: list<array{kept: list<int>, superseded: list<int>}>}
     */
    public static function plan(array $rows, int $defaultOffset = 0): array
    {
        $byId = [];
        foreach ($rows as $row) {
            $id = (int) ($row['id'] ?? 0);
            if ($id < 1) {
                continue;
            }
            $span = self::span($row);
            if ($span === null) {
                continue;
            }
            $row['_start'] = $span[0];
            $row['_end'] = $span[1];
            $row['_day'] = self::localDay($row, $defaultOffset);
            $row['_type'] = self::typeOf($row);
            $byId[$id] = $row;
        }

        $drop = [];
        $alive = $byId;

        foreach (self::exactGroups($alive) as $group) {
            $kept = self::pickExact($group);
            foreach ($group as $row) {
                $id = (int) $row['id'];
                if (in_array($id, $kept, true)) {
                    continue;
                }
                $drop[$id] = ['by' => $kept[0], 'reason' => 'exact'];
                unset($alive[$id]);
            }
        }

        foreach (self::overlapClusters($alive) as $cluster) {
            $changed = true;
            while ($changed) {
                $changed = false;
                foreach ($cluster as $id) {
                    if (!isset($alive[$id])) {
                        continue;
                    }
                    $cover = self::container($alive[$id], $cluster, $alive);
                    if ($cover === null) {
                        continue;
                    }
                    $drop[$id] = ['by' => $cover, 'reason' => 'contains'];
                    unset($alive[$id]);
                    $changed = true;
                }
            }
        }

        // A manual log or a Samsung export stays, and a Health Connect copy it fully covers is the duplicate.
        foreach ($alive as $id => $row) {
            if (self::pinned($row) || in_array((string) $row['authority'], self::PROTECTED, true)) {
                continue;
            }
            $cover = null;
            foreach ($byId as $otherId => $other) {
                if ($otherId === $id || !isset($alive[$otherId])) {
                    continue;
                }
                if (!self::pinned($other) && !in_array((string) $other['authority'], self::PROTECTED, true)) {
                    continue;
                }
                if ($other['_type'] !== $row['_type'] || $other['_day'] !== $row['_day'] || !self::contains($other, $row)) {
                    continue;
                }
                if ($cover === null || self::better($other, $byId[$cover]) < 0) {
                    $cover = $otherId;
                }
            }
            if ($cover !== null) {
                $drop[$id] = ['by' => $cover, 'reason' => 'contains'];
                unset($alive[$id]);
            }
        }

        $keep = array_map('intval', array_keys($alive));
        sort($keep);

        return [
            'keep' => $keep,
            'drop' => $drop,
            'clusters' => self::clusterReport($byId, $drop),
        ];
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function pinned(array $row): bool
    {
        $keep = $row['dedupe_keep'] ?? false;

        return $keep === true || $keep === 1 || $keep === '1' || $keep === 't' || $keep === 'true';
    }

    /**
     * Minutes covered by the union of the given spans.
     *
     * @param list<array{0: int, 1: int}> $spans
     */
    public static function unionMinutes(array $spans): float
    {
        if ($spans === []) {
            return 0.0;
        }
        usort($spans, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
        $merged = [];
        foreach ($spans as $span) {
            if ($span[1] <= $span[0]) {
                continue;
            }
            if ($merged === [] || $span[0] > $merged[count($merged) - 1][1]) {
                $merged[] = $span;
                continue;
            }
            $merged[count($merged) - 1][1] = max($merged[count($merged) - 1][1], $span[1]);
        }
        $seconds = 0;
        foreach ($merged as $span) {
            $seconds += $span[1] - $span[0];
        }

        return round($seconds / 60, 2);
    }

    /**
     * @param array<string, mixed> $row
     * @return array{0: int, 1: int}|null
     */
    public static function span(array $row): ?array
    {
        $start = strtotime((string) ($row['started_at'] ?? '') . ' UTC');
        if ($start === false) {
            return null;
        }
        if (!empty($row['ended_at'])) {
            $end = strtotime((string) $row['ended_at'] . ' UTC');
        } else {
            $end = $start + (int) round(60 * (float) ($row['minutes'] ?? 0));
        }
        if ($end === false || $end <= $start) {
            return null;
        }

        return [$start, $end];
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function localDay(array $row, int $defaultOffset = 0): string
    {
        $start = strtotime((string) ($row['started_at'] ?? '') . ' UTC');
        if ($start === false) {
            return '';
        }
        $offset = $row['zone_offset_minutes'] ?? null;
        $minutes = is_numeric($offset) ? (int) $offset : $defaultOffset;

        return gmdate('Y-m-d', $start + $minutes * 60);
    }

    /**
     * @param array<int, array<string, mixed>> $alive
     * @return list<list<array<string, mixed>>>
     */
    private static function exactGroups(array $alive): array
    {
        $ids = array_keys($alive);
        $parent = [];
        foreach ($ids as $id) {
            $parent[$id] = $id;
        }
        $find = static function (int $id) use (&$parent, &$find): int {
            if ($parent[$id] !== $id) {
                $parent[$id] = $find($parent[$id]);
            }

            return $parent[$id];
        };
        $n = count($ids);
        for ($i = 0; $i < $n; $i++) {
            for ($j = $i + 1; $j < $n; $j++) {
                if (self::exact($alive[$ids[$i]], $alive[$ids[$j]])) {
                    $parent[$find($ids[$i])] = $find($ids[$j]);
                }
            }
        }
        $groups = [];
        foreach ($ids as $id) {
            $groups[$find($id)][] = $alive[$id];
        }

        return array_values(array_filter($groups, static fn (array $group): bool => count($group) > 1));
    }

    /**
     * @param array<string, mixed> $a
     * @param array<string, mixed> $b
     */
    private static function exact(array $a, array $b): bool
    {
        if ($a['_type'] !== $b['_type'] || $a['_day'] !== $b['_day']) {
            return false;
        }
        if (abs($a['_start'] - $b['_start']) > self::TOLERANCE) {
            return false;
        }

        return abs(($a['_end'] - $a['_start']) - ($b['_end'] - $b['_start'])) <= self::TOLERANCE;
    }

    /**
     * @param list<array<string, mixed>> $group
     * @return list<int>
     */
    private static function pickExact(array $group): array
    {
        $protected = [];
        $open = [];
        foreach ($group as $row) {
            if (self::pinned($row) || in_array((string) $row['authority'], self::PROTECTED, true)) {
                $protected[] = $row;
            } else {
                $open[] = $row;
            }
        }
        if ($protected !== []) {
            return array_map(static fn (array $row): int => (int) $row['id'], $protected);
        }
        usort($open, [self::class, 'better']);

        return [(int) $open[0]['id']];
    }

    /**
     * @param array<int, array<string, mixed>> $alive
     * @return list<list<int>>
     */
    private static function overlapClusters(array $alive): array
    {
        $ids = [];
        foreach ($alive as $id => $row) {
            if (!self::pinned($row) && !in_array((string) $row['authority'], self::PROTECTED, true)) {
                $ids[] = $id;
            }
        }
        $parent = [];
        foreach ($ids as $id) {
            $parent[$id] = $id;
        }
        $find = static function (int $id) use (&$parent, &$find): int {
            if ($parent[$id] !== $id) {
                $parent[$id] = $find($parent[$id]);
            }

            return $parent[$id];
        };
        $n = count($ids);
        for ($i = 0; $i < $n; $i++) {
            for ($j = $i + 1; $j < $n; $j++) {
                $a = $alive[$ids[$i]];
                $b = $alive[$ids[$j]];
                if ($a['_type'] === $b['_type'] && $a['_day'] === $b['_day'] && self::overlaps($a, $b)) {
                    $parent[$find($ids[$i])] = $find($ids[$j]);
                }
            }
        }
        $groups = [];
        foreach ($ids as $id) {
            $groups[$find($id)][] = $id;
        }

        return array_values(array_filter($groups, static fn (array $group): bool => count($group) > 1));
    }

    /**
     * @param array<string, mixed> $a
     * @param array<string, mixed> $b
     */
    private static function overlaps(array $a, array $b): bool
    {
        return $a['_start'] < $b['_end'] && $b['_start'] < $a['_end'];
    }

    /**
     * @param array<string, mixed> $row
     * @param list<int> $cluster
     * @param array<int, array<string, mixed>> $alive
     */
    private static function container(array $row, array $cluster, array $alive): ?int
    {
        $best = null;
        foreach ($cluster as $id) {
            if ($id === (int) $row['id'] || !isset($alive[$id])) {
                continue;
            }
            $other = $alive[$id];
            if (!self::contains($other, $row)) {
                continue;
            }
            if ($best === null || self::better($other, $alive[$best]) < 0) {
                $best = $id;
            }
        }

        return $best;
    }

    /**
     * @param array<string, mixed> $outer
     * @param array<string, mixed> $inner
     */
    private static function contains(array $outer, array $inner): bool
    {
        $outerLen = $outer['_end'] - $outer['_start'];
        $innerLen = $inner['_end'] - $inner['_start'];
        if ($outerLen + self::TOLERANCE < $innerLen) {
            return false;
        }
        if ($outerLen <= $innerLen && abs($outer['_start'] - $inner['_start']) <= self::TOLERANCE) {
            return false;
        }

        return $inner['_start'] >= $outer['_start'] - self::TOLERANCE
            && $inner['_end'] <= $outer['_end'] + self::TOLERANCE
            && $outerLen > $innerLen;
    }

    /**
     * @param array<string, mixed> $a
     * @param array<string, mixed> $b
     */
    public static function better(array $a, array $b): int
    {
        $cover = ($b['_end'] - $b['_start']) <=> ($a['_end'] - $a['_start']);
        if ($cover !== 0) {
            return $cover;
        }
        $precise = (self::rounded($a) ? 1 : 0) <=> (self::rounded($b) ? 1 : 0);
        if ($precise !== 0) {
            return $precise;
        }
        $fields = self::fields($b) <=> self::fields($a);
        if ($fields !== 0) {
            return $fields;
        }
        $rank = (self::SOURCE_RANK[(string) $a['authority']] ?? 8) <=> (self::SOURCE_RANK[(string) $b['authority']] ?? 8);
        if ($rank !== 0) {
            return $rank;
        }

        return ((int) $a['id']) <=> ((int) $b['id']);
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function rounded(array $row): bool
    {
        return ((int) $row['_start'] % 60) === 0 && ((int) $row['_end'] % 60) === 0;
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function fields(array $row): int
    {
        $n = 0;
        foreach (['avg_hr', 'distance_m', 'elevation_m', 'origin_pkg', 'ended_at'] as $key) {
            if (isset($row[$key]) && $row[$key] !== null && $row[$key] !== '') {
                $n++;
            }
        }
        $provenance = $row['provenance'] ?? [];
        if (is_string($provenance)) {
            $provenance = json_decode($provenance, true);
        }
        if (is_array($provenance) && (isset($provenance['calories']) || isset($provenance['kcal']))) {
            $n++;
        }

        return $n;
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function typeOf(array $row): string
    {
        $sport = strtolower(trim((string) ($row['sport'] ?? '')));
        if ($sport !== '') {
            return $sport;
        }

        return strtolower(trim((string) ($row['title'] ?? 'workout')));
    }

    /**
     * @param array<int, array<string, mixed>> $byId
     * @param array<int, array{by: int, reason: string}> $drop
     * @return list<array{kept: list<int>, superseded: list<int>}>
     */
    private static function clusterReport(array $byId, array $drop): array
    {
        $groups = [];
        foreach ($drop as $id => $info) {
            $root = $info['by'];
            while (isset($drop[$root])) {
                $root = $drop[$root]['by'];
            }
            $groups[$root]['kept'][$root] = true;
            $groups[$root]['superseded'][$id] = true;
        }
        $out = [];
        foreach ($groups as $group) {
            $kept = array_map('intval', array_keys($group['kept']));
            $superseded = array_map('intval', array_keys($group['superseded']));
            sort($kept);
            sort($superseded);
            $out[] = ['kept' => $kept, 'superseded' => $superseded];
        }

        return $out;
    }
}
