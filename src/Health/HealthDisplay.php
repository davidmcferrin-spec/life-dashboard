<?php

declare(strict_types=1);

namespace Dashboard\Health;

use Dashboard\DB\Database;
use Dashboard\Support\ValidationException;

/**
 * Health page units, cited ranges, goals, and whether stale readings stay visible.
 */
final class HealthDisplay
{
    public function __construct(private readonly Database $db) {}

    /**
     * @return array{
     *   units: string,
     *   ranges_source: string,
     *   goal_steps: int,
     *   goal_sleep_hours: float,
     *   goal_water_ml: int,
     *   show_stale: bool
     * }
     */
    public function get(int $userId): array
    {
        $row = $this->db->fetchOne(
            'SELECT units, ranges_source, goal_steps, goal_sleep_hours, goal_water_ml, show_stale
             FROM health_display WHERE user_id = ?',
            [$userId]
        );
        if ($row === null) {
            return self::defaults();
        }

        return [
            'units' => (string) $row['units'] === 'metric' ? 'metric' : 'imperial',
            'ranges_source' => (string) $row['ranges_source'] === 'trend' ? 'trend' : 'cited',
            'goal_steps' => (int) $row['goal_steps'],
            'goal_sleep_hours' => (float) $row['goal_sleep_hours'],
            'goal_water_ml' => (int) $row['goal_water_ml'],
            'show_stale' => self::truthy($row['show_stale'] ?? true),
        ];
    }

    /**
     * @param array<string, mixed> $input
     * @return array{
     *   units: string,
     *   ranges_source: string,
     *   goal_steps: int,
     *   goal_sleep_hours: float,
     *   goal_water_ml: int,
     *   show_stale: bool
     * }
     */
    public function save(int $userId, array $input): array
    {
        $current = $this->get($userId);
        $units = array_key_exists('units', $input) ? (string) $input['units'] : $current['units'];
        $ranges = array_key_exists('ranges_source', $input) ? (string) $input['ranges_source'] : $current['ranges_source'];
        $steps = array_key_exists('goal_steps', $input) ? (int) $input['goal_steps'] : $current['goal_steps'];
        $sleep = array_key_exists('goal_sleep_hours', $input) ? (float) $input['goal_sleep_hours'] : $current['goal_sleep_hours'];
        $water = array_key_exists('goal_water_ml', $input)
            ? (int) $input['goal_water_ml']
            : (array_key_exists('goal_water_l', $input) ? (int) round(((float) $input['goal_water_l']) * 1000) : $current['goal_water_ml']);
        $stale = array_key_exists('show_stale', $input) ? self::truthy($input['show_stale']) : $current['show_stale'];

        if (!in_array($units, ['imperial', 'metric'], true)) {
            throw ValidationException::withFields(['units' => 'Units must be imperial or metric.']);
        }
        if (!in_array($ranges, ['cited', 'trend'], true)) {
            throw ValidationException::withFields(['ranges_source' => 'Ranges source must be cited or trend.']);
        }
        if ($steps < 1000 || $steps > 50000) {
            throw ValidationException::withFields(['goal_steps' => 'Step goal must be from 1,000 to 50,000.']);
        }
        if ($sleep < 4 || $sleep > 12) {
            throw ValidationException::withFields(['goal_sleep_hours' => 'Sleep goal must be from 4 to 12 hours.']);
        }
        if ($water < 250 || $water > 10000) {
            throw ValidationException::withFields(['goal_water_ml' => 'Water goal must be from 0.25 L to 10 L.']);
        }

        $this->db->execute(
            'INSERT INTO health_display (
                user_id, units, ranges_source, goal_steps, goal_sleep_hours, goal_water_ml, show_stale, updated_at
             ) VALUES (?, ?, ?, ?, ?, ?, ?, NOW())
             ON CONFLICT (user_id) DO UPDATE SET
                units = EXCLUDED.units,
                ranges_source = EXCLUDED.ranges_source,
                goal_steps = EXCLUDED.goal_steps,
                goal_sleep_hours = EXCLUDED.goal_sleep_hours,
                goal_water_ml = EXCLUDED.goal_water_ml,
                show_stale = EXCLUDED.show_stale,
                updated_at = NOW()',
            [$userId, $units, $ranges, $steps, $sleep, $water, $stale ? 't' : 'f']
        );

        // The Steps tracker shows the same goal.
        $this->db->execute(
            "UPDATE metrics SET config = jsonb_set(COALESCE(config, '{}'::jsonb), '{goal}', to_jsonb(?::int)) WHERE user_id = ? AND key = 'steps'",
            [$steps, $userId]
        );

        return $this->get($userId);
    }

    /**
     * @return array{
     *   units: string,
     *   ranges_source: string,
     *   goal_steps: int,
     *   goal_sleep_hours: float,
     *   goal_water_ml: int,
     *   show_stale: bool
     * }
     */
    public static function defaults(): array
    {
        return [
            'units' => 'imperial',
            'ranges_source' => 'cited',
            'goal_steps' => 10000,
            'goal_sleep_hours' => 7.0,
            'goal_water_ml' => 2500,
            'show_stale' => true,
        ];
    }

    private static function truthy(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return (int) $value === 1;
        }
        $text = strtolower(trim((string) $value));

        return in_array($text, ['1', 't', 'true', 'yes', 'on'], true);
    }
}
