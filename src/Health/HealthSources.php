<?php

declare(strict_types=1);

namespace Dashboard\Health;

use Dashboard\DB\Database;

/**
 * What a person calls the place a reading came from: Withings, Keto-Mojo, Strava, or Typed in.
 * A reading stores the app's package name (origin_pkg) and how it reached us (source or authority).
 */
final class HealthSources
{
    public const TYPED = 'Typed in';

    /** A piece of a package name or a source, and the app's own name. The first match is used. */
    private const APPS = [
        'withings' => 'Withings', 'ketomojo' => 'Keto-Mojo', 'strava' => 'Strava', 'renpho' => 'Renpho',
        'shealth' => 'Samsung Health', 'samsung' => 'Samsung Health', 'myfitnesspal' => 'MyFitnessPal', 'cronometer' => 'Cronometer',
        'mapmyride' => 'MapMyRide', 'mapmyrun' => 'MapMyRun', 'mapmywalk' => 'MapMyWalk', 'mapmyfitness' => 'MapMyFitness',
        'garmin' => 'Garmin', 'fitbit' => 'Fitbit', 'whoop' => 'Whoop', 'ouraring' => 'Oura', 'oura' => 'Oura', 'polar' => 'Polar',
        'suunto' => 'Suunto', 'omron' => 'Omron', 'dexcom' => 'Dexcom', 'libre' => 'FreeStyle Libre', 'peloton' => 'Peloton',
        'zepp' => 'Zepp', 'eufy' => 'eufy', 'apps.fitness' => 'Google Fit', 'healthdata' => 'Health Connect', 'healthconnect' => 'Health Connect',
        'openwearables' => 'Open Wearables', 'apple' => 'Apple Health',
    ];

    private const TYPED_SOURCES = ['manual', 'log', 'life-dashboard', 'api', 'session', 'mcp'];

    /** Words in a package name that say nothing about whose app it is. */
    private const PLAIN = ['com', 'org', 'net', 'io', 'co', 'app', 'apps', 'android', 'mobile', 'health', 'www', 'de', 'uk', 'us', 'eu'];

    /** Null when nothing says where it came from. */
    public static function name(?string $source, ?string $origin = null): ?string
    {
        $source = strtolower(trim((string) $source));
        $origin = strtolower(trim((string) $origin));
        // A typed number stays typed, even when the person noted the device it was read from.
        if (in_array($source, self::TYPED_SOURCES, true) || $origin === 'manual') {
            return self::TYPED;
        }
        foreach ([$origin, $source] as $text) {
            $plain = str_replace(['_', '-', ' '], '', $text);
            foreach (self::APPS as $piece => $name) {
                if ($plain !== '' && str_contains($plain, $piece)) {
                    return $name;
                }
            }
            if ($text === $origin && $origin !== '') {
                return self::guess($origin);
            }
        }

        return null;
    }

    /**
     * The apps that have sent a reading, for each metric a preferred source can be picked for.
     *
     * @return array<string, list<array{package: string, name: string}>>
     */
    public static function seen(Database $db, int $userId): array
    {
        $rows = $db->fetchAll('SELECT DISTINCT kind, origin_pkg FROM health_samples WHERE user_id = ? AND origin_pkg IS NOT NULL ORDER BY origin_pkg', [$userId]);
        $out = array_fill_keys(HealthDisplay::PREFERRED, []);
        foreach ($rows as $row) {
            $metric = HealthIngest::metricOfKind((string) $row['kind']);
            $metric = $metric === 'bp_sys' ? 'bp' : $metric;
            $package = (string) $row['origin_pkg'];
            if (isset($out[$metric])) {
                $out[$metric][$package] = ['package' => $package, 'name' => self::name(null, $package) ?? $package];
            }
        }

        return array_map('array_values', $out);
    }

    /** com.example.watch is Example. */
    private static function guess(string $package): string
    {
        foreach (explode('.', $package) as $part) {
            if ($part !== '' && !in_array($part, self::PLAIN, true)) {
                return ucfirst($part);
            }
        }

        return $package;
    }
}
