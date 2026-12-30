<?php

declare(strict_types=1);

namespace Dashboard\Location;

/** Distances, and whether a reading is in a place. No database. */
final class Geo
{
    public static function meters(float $lat1, float $lon1, float $lat2, float $lon2): float
    {
        $a = sin(deg2rad($lat2 - $lat1) / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin(deg2rad($lon2 - $lon1) / 2) ** 2;

        return 2 * 6371000 * asin(min(1.0, sqrt($a)));
    }

    /**
     * Whether a reading is in a place, or null when it is too rough to tell.
     * Leaving takes a reading that is clearly outside, so one that wanders does not leave and come back.
     *
     * @param array{latitude: float, longitude: float, radius_m: int} $place
     */
    public static function inside(array $place, float $latitude, float $longitude, int $accuracy, bool $was): ?bool
    {
        $away = self::meters($latitude, $longitude, $place['latitude'], $place['longitude']);
        if ($away <= $place['radius_m'] && $accuracy <= max(500, $place['radius_m'])) {
            return true;
        }
        // A quarter further out, and never more than a mile, or a city would not be left until the next one.
        $edge = $place['radius_m'] + ($was ? min($place['radius_m'] * 0.25, 1609) : 0);

        return $away - $accuracy <= $edge && ($was || $accuracy > 500) ? null : false;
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
