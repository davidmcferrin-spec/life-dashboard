<?php

declare(strict_types=1);

namespace Dashboard\Location;

/** Distances, and which place a reading belongs to. No database. */
final class Geo
{
    public static function meters(float $lat1, float $lon1, float $lat2, float $lon2): float
    {
        $a = sin(deg2rad($lat2 - $lat1) / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin(deg2rad($lon2 - $lon1) / 2) ** 2;

        return 2 * 6371000 * asin(min(1.0, sqrt($a)));
    }

    /**
     * The place a reading is in, null when it is in none, and false when it is too rough to tell.
     * Leaving takes a reading that is clearly outside, so one that wanders does not leave and come back.
     *
     * @param list<array{id: int, latitude: float, longitude: float, radius_m: int}> $places
     */
    public static function place(array $places, float $latitude, float $longitude, int $accuracy, ?int $current): int|null|false
    {
        $best = null;
        $least = INF;
        $near = false;
        foreach ($places as $one) {
            $away = self::meters($latitude, $longitude, $one['latitude'], $one['longitude']);
            if ($away <= $one['radius_m'] && $away < $least && $accuracy <= max(500, $one['radius_m'])) {
                $best = $one['id'];
                $least = $away;
            } elseif ($away - $accuracy <= $one['radius_m'] * ($one['id'] === $current ? 1.25 : 1)) {
                $near = $near || $one['id'] === $current || $accuracy > 500;
            }
        }

        return $best ?? ($near ? false : null);
    }

    /**
     * Read "34.73, -86.58", or a map link that has the point in it.
     *
     * @return array{0: float, 1: float}|null
     */
    public static function parse(string $text): ?array
    {
        $text = rawurldecode(trim($text));
        $number = '(-?\d{1,3}(?:\.\d+)?)';
        // The pin in a Google link is !3d…!4d…, and @ is only where the map was looking.
        foreach (['/!3d' . $number . '!4d' . $number . '/', '/^\s*' . $number . '\s*[, ]\s*' . $number . '\s*$/', '/(?:[?&](?:q|query|ll|mlat|center)=|@|geo:)' . $number . '(?:,|&mlon=)\s*' . $number . '/'] as $pattern) {
            if (preg_match($pattern, $text, $m) === 1 && abs((float) $m[1]) <= 90 && abs((float) $m[2]) <= 180) {
                return [(float) $m[1], (float) $m[2]];
            }
        }

        return null;
    }
}
