<?php

declare(strict_types=1);

namespace Dashboard\Location;

/** Cities by name, from resources/geo/cities.csv, the biggest first. No map service is asked. */
final class Cities
{
    private const STATES = [
        'alabama' => 'AL', 'alaska' => 'AK', 'arizona' => 'AZ', 'arkansas' => 'AR', 'california' => 'CA', 'colorado' => 'CO', 'connecticut' => 'CT', 'delaware' => 'DE',
        'florida' => 'FL', 'georgia' => 'GA', 'hawaii' => 'HI', 'idaho' => 'ID', 'illinois' => 'IL', 'indiana' => 'IN', 'iowa' => 'IA', 'kansas' => 'KS', 'kentucky' => 'KY',
        'louisiana' => 'LA', 'maine' => 'ME', 'maryland' => 'MD', 'massachusetts' => 'MA', 'michigan' => 'MI', 'minnesota' => 'MN', 'mississippi' => 'MS', 'missouri' => 'MO',
        'montana' => 'MT', 'nebraska' => 'NE', 'nevada' => 'NV', 'new hampshire' => 'NH', 'new jersey' => 'NJ', 'new mexico' => 'NM', 'new york' => 'NY', 'north carolina' => 'NC',
        'north dakota' => 'ND', 'ohio' => 'OH', 'oklahoma' => 'OK', 'oregon' => 'OR', 'pennsylvania' => 'PA', 'rhode island' => 'RI', 'south carolina' => 'SC', 'south dakota' => 'SD',
        'tennessee' => 'TN', 'texas' => 'TX', 'utah' => 'UT', 'vermont' => 'VT', 'virginia' => 'VA', 'washington' => 'WA', 'west virginia' => 'WV', 'wisconsin' => 'WI', 'wyoming' => 'WY',
    ];

    /** @var list<array{label: string, name: string, state: string, country: string, latitude: float, longitude: float, radius_m: int}>|null */
    private static ?array $all = null;

    /**
     * Cities whose name starts with the text, for a list to pick from. "Huntsville, AL" keeps one state or country.
     *
     * @return list<array{label: string, name: string, state: string, country: string, latitude: float, longitude: float, radius_m: int}>
     */
    public static function search(string $text, int $limit = 8): array
    {
        return self::find($text, false, $limit);
    }

    /**
     * Cities with exactly this name. More than one means the person has to say which.
     *
     * @return list<array{label: string, name: string, state: string, country: string, latitude: float, longitude: float, radius_m: int}>
     */
    public static function matches(string $text): array
    {
        $found = self::find($text, true, 6);

        // With the state or country given, the biggest of that name is the one that was meant.
        return str_contains($text, ',') ? array_slice($found, 0, 1) : $found;
    }

    /** @return list<array{label: string, name: string, state: string, country: string, latitude: float, longitude: float, radius_m: int}> */
    private static function find(string $text, bool $exact, int $limit): array
    {
        $parts = array_map(trim(...), explode(',', $text));
        $name = self::plain($parts[0]);
        if (mb_strlen($name) < 2 || count($parts) > 3) {
            return [];
        }
        $areas = array_map(static fn (string $one): string => mb_strtolower(str_replace('.', '', $one)), array_values(array_filter(array_slice($parts, 1), static fn (string $one): bool => $one !== '')));
        $out = [];
        foreach (self::all() as $one) {
            $own = self::plain($one['name']);
            if (($exact ? $own === $name || $own === $name . ' city' : str_starts_with($own, $name)) && self::within($one, $areas, $exact)) {
                $out[] = $one;
                if (count($out) === $limit) {
                    break;
                }
            }
        }

        return $out;
    }

    /**
     * @param array{state: string, country: string} $city
     * @param list<string> $areas
     */
    private static function within(array $city, array $areas, bool $exact): bool
    {
        $state = mb_strtolower($city['state']);
        $country = mb_strtolower($city['country']);
        foreach ($areas as $area) {
            $full = match ($area) {
                'usa', 'united states' => 'us', 'uk' => 'united kingdom', default => $area,
            };
            // A name still being typed matches by its start.
            $hit = $state !== '' && $state === strtolower(self::STATES[$area] ?? $area) || $country === $full
                || !$exact && ($state !== '' && str_starts_with($state, $area) || str_starts_with($country, $full) || self::stateStarts($area, $state));
            if (!$hit) {
                return false;
            }
        }

        return true;
    }

    private static function stateStarts(string $text, string $state): bool
    {
        foreach (self::STATES as $name => $code) {
            if (strtolower($code) === $state && str_starts_with($name, $text)) {
                return true;
            }
        }

        return false;
    }

    private static function plain(string $name): string
    {
        $name = mb_strtolower(trim($name));

        return preg_replace('/^st\.? /', 'saint ', $name) ?? $name;
    }

    /** A circle about the size of a city that big. There is no outline of a city in the list. */
    private static function radius(int $people): int
    {
        return match (true) {
            $people >= 1000000 => 32187,
            $people >= 400000 => 24140,
            $people >= 75000 => 16093,
            $people >= 10000 => 8047,
            default => 3219,
        };
    }

    /** @return list<array{label: string, name: string, state: string, country: string, latitude: float, longitude: float, radius_m: int}> */
    private static function all(): array
    {
        if (self::$all !== null) {
            return self::$all;
        }
        self::$all = [];
        $file = fopen(dirname(__DIR__, 2) . '/resources/geo/cities.csv', 'r');
        if ($file === false) {
            return self::$all;
        }
        while (($row = fgetcsv($file, null, ',', '"', '')) !== false) {
            if (count($row) !== 6) {
                continue;
            }
            // A comma inside a name (Washington, D.C.) would read as a state.
            $name = explode(',', $row[0])[0];
            self::$all[] = [
                'label' => $name . ', ' . ($row[1] === '' ? '' : $row[1] . ', ') . $row[2], 'name' => $name, 'state' => $row[1], 'country' => $row[2],
                'latitude' => (float) $row[3], 'longitude' => (float) $row[4], 'radius_m' => self::radius((int) $row[5]),
            ];
        }
        fclose($file);

        return self::$all;
    }
}
