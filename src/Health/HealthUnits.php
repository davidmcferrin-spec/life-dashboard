<?php

declare(strict_types=1);

namespace Dashboard\Health;

/**
 * Display units follow the Health units preference.
 * Speed is stored as m/s and is never shown raw.
 */
final class HealthUnits
{
    public const MPH_PER_MS = 2.2369362920544;
    public const KMH_PER_MS = 3.6;
    public const MI_PER_M = 1 / 1609.344;
    public const LB_PER_KG = 2.2046226218;

    /**
     * @return array{system: string, weight: string, distance: string, speed: string, water: string}
     */
    public static function pack(string $system): array
    {
        $metric = $system === 'metric';

        return [
            'system' => $metric ? 'metric' : 'imperial',
            'weight' => $metric ? 'kg' : 'lb',
            'distance' => $metric ? 'km' : 'mi',
            'speed' => $metric ? 'km/h' : 'mph',
            'water' => 'L',
        ];
    }

    public static function speedFromMs(float $metersPerSecond, string $system): float
    {
        $factor = $system === 'metric' ? self::KMH_PER_MS : self::MPH_PER_MS;

        return round($metersPerSecond * $factor, 1);
    }

    public static function distanceFromM(float $meters, string $system): float
    {
        if ($system === 'metric') {
            return round($meters / 1000, 2);
        }

        return round($meters * self::MI_PER_M, 2);
    }

    public static function weightFromLb(float $lb, string $system): float
    {
        if ($system === 'metric') {
            return round($lb / self::LB_PER_KG, 1);
        }

        return round($lb, 1);
    }

    public static function hydrationLiters(float $ml): float
    {
        return round($ml / 1000, 2);
    }

    public static function sleepLabel(float $minutes): string
    {
        $total = (int) round($minutes);
        $hours = intdiv($total, 60);
        $rest = $total % 60;
        if ($hours > 0 && $rest > 0) {
            return $hours . ' h ' . $rest . ' min';
        }
        if ($hours > 0) {
            return $hours . ' h';
        }

        return $rest . ' min';
    }
}
