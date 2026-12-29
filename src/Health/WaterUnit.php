<?php

declare(strict_types=1);

namespace Dashboard\Health;

use Dashboard\DB\Database;

/**
 * Water is stored in ml. This is the one unit it shows in, picked on Settings → Health.
 * The browser reads it from the page shell and the phone reads it from /api/v1/health/water.
 */
final class WaterUnit
{
    public const OZ = 'oz';
    public const ML = 'ml';
    public const L = 'l';

    public const DEFAULT = self::OZ;

    public const NAMES = [self::OZ => 'Ounces (oz)', self::ML => 'Milliliters (ml)', self::L => 'Liters (L)'];

    /** US fluid ounces. The browser and the phone use the same number. */
    private const ML_PER = [self::OZ => 29.5735, self::ML => 1.0, self::L => 1000.0];

    public static function forUser(Database $db, int $userId): string
    {
        return (new HealthDisplay($db))->get($userId)['water_unit'];
    }

    /** For the page shell, which still renders when the setting cannot be read. */
    public static function forShell(int $userId): string
    {
        if ($userId <= 0) {
            return self::DEFAULT;
        }
        try {
            return self::forUser(Database::getInstance(), $userId);
        } catch (\RuntimeException) {
            return self::DEFAULT;
        }
    }

    public static function valid(string $unit): bool
    {
        return isset(self::ML_PER[$unit]);
    }

    public static function label(string $unit): string
    {
        return $unit === self::L ? 'L' : $unit;
    }

    public static function value(float $ml, string $unit): float
    {
        return round($ml / self::ML_PER[$unit], $unit === self::L ? 2 : 0);
    }

    public static function toMl(float $amount, string $unit): int
    {
        return (int) round($amount * self::ML_PER[$unit]);
    }

    /** The number alone, such as 85 or 2.5. */
    public static function number(float $ml, string $unit): string
    {
        $text = number_format(self::value($ml, $unit), $unit === self::L ? 2 : 0);

        return str_contains($text, '.') ? rtrim(rtrim($text, '0'), '.') : $text;
    }

    public static function text(float $ml, string $unit): string
    {
        return self::number($ml, $unit) . ' ' . self::label($unit);
    }

    /** @return array{int, int} the two quick amounts, in ml */
    public static function quick(string $unit): array
    {
        return $unit === self::OZ ? [self::toMl(8, $unit), self::toMl(16, $unit)] : [250, 500];
    }
}
