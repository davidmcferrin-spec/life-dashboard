<?php

declare(strict_types=1);

namespace Dashboard\Location;

/** Airports with an IATA code, from resources/geo/airports.csv. */
final class Airports
{
    /** @var list<array{iata: string, icao: string, name: string, city: string, country: string, latitude: float, longitude: float, timezone: string}>|null */
    private static ?array $all = null;

    /** @var array<string, int>|null */
    private static ?array $index = null;

    /** @return array{iata: string, icao: string, name: string, city: string, country: string, latitude: float, longitude: float, timezone: string}|null by IATA or ICAO code */
    public static function find(string $code): ?array
    {
        $all = self::all();
        $at = self::$index[strtoupper(trim($code))] ?? null;

        return $at === null ? null : $all[$at];
    }

    /** @return list<array{iata: string, icao: string, name: string, city: string, country: string, latitude: float, longitude: float, timezone: string}> */
    public static function search(string $text, int $limit = 8): array
    {
        $text = mb_strtolower(trim($text));
        if (mb_strlen($text) < 2) {
            return [];
        }
        $exact = self::find($text);
        $starts = [];
        $holds = [];
        foreach (self::all() as $one) {
            if ($one === $exact) {
                continue;
            }
            if (str_starts_with(mb_strtolower($one['city']), $text) || str_starts_with(mb_strtolower($one['name']), $text)) {
                $starts[] = $one;
            } elseif (str_contains(mb_strtolower($one['name']), $text)) {
                $holds[] = $one;
            }
        }

        return array_slice([...($exact === null ? [] : [$exact]), ...$starts, ...$holds], 0, $limit);
    }

    /** The nearest airport's city, or null when none is within reach. It names a spot without asking a map service. */
    public static function near(float $latitude, float $longitude, float $withinKm = 80): ?string
    {
        $best = null;
        $least = $withinKm * 1000;
        foreach (self::all() as $one) {
            // Cheap first: a degree of latitude is 111 km everywhere.
            if ($one['city'] === '' || abs($one['latitude'] - $latitude) * 111000 > $least) {
                continue;
            }
            $away = Geo::meters($latitude, $longitude, $one['latitude'], $one['longitude']);
            if ($away < $least) {
                $least = $away;
                $best = $one['city'];
            }
        }

        return $best;
    }

    /** @return list<array{iata: string, icao: string, name: string, city: string, country: string, latitude: float, longitude: float, timezone: string}> */
    private static function all(): array
    {
        if (self::$all !== null) {
            return self::$all;
        }
        self::$all = [];
        self::$index = [];
        $file = fopen(dirname(__DIR__, 2) . '/resources/geo/airports.csv', 'r');
        if ($file === false) {
            return self::$all;
        }
        while (($row = fgetcsv($file, null, ',', '"', '')) !== false) {
            if (count($row) !== 8) {
                continue;
            }
            $at = count(self::$all);
            self::$all[] = ['iata' => $row[0], 'icao' => $row[1], 'name' => $row[2], 'city' => $row[3], 'country' => $row[4], 'latitude' => (float) $row[5], 'longitude' => (float) $row[6], 'timezone' => $row[7]];
            self::$index[$row[0]] = $at;
            if ($row[1] !== '') {
                self::$index[$row[1]] = $at;
            }
        }
        fclose($file);

        return self::$all;
    }
}
