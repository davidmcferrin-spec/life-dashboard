<?php

declare(strict_types=1);

namespace Dashboard\Health;

use Dashboard\DB\Database;
use Dashboard\Settings\SettingsRegistry;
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
     *   ag1_ml: int,
     *   coffee_ml: int,
     *   water_unit: string,
     *   show_stale: bool
     * }
     */
    public function get(int $userId): array
    {
        $row = $this->db->fetchOne(
            'SELECT units, ranges_source, goal_steps, goal_sleep_hours, goal_water_ml, water_unit, show_stale, ag1_ml, coffee_ml, preferred_sources
             FROM health_display WHERE user_id = ?',
            [$userId]
        );
        if ($row === null) {
            return $this->starting($userId);
        }

        return [
            'units' => (string) $row['units'] === 'metric' ? 'metric' : 'imperial',
            'ranges_source' => (string) $row['ranges_source'] === 'trend' ? 'trend' : 'cited',
            'goal_steps' => (int) $row['goal_steps'],
            'goal_sleep_hours' => (float) $row['goal_sleep_hours'],
            'goal_water_ml' => (int) $row['goal_water_ml'],
            'ag1_ml' => (int) $row['ag1_ml'],
            'coffee_ml' => (int) $row['coffee_ml'],
            'water_unit' => (string) $row['water_unit'],
            'show_stale' => self::truthy($row['show_stale'] ?? true),
            'preferred_sources' => self::preferred($row['preferred_sources'] ?? []),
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
     *   ag1_ml: int,
     *   coffee_ml: int,
     *   water_unit: string,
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
        $waterUnit = array_key_exists('water_unit', $input) ? strtolower(trim((string) $input['water_unit'])) : $current['water_unit'];
        $water = self::amount($input, $current, 'goal_water');
        $ag1 = self::amount($input, $current, 'ag1');
        $coffee = self::amount($input, $current, 'coffee');
        $stale = array_key_exists('show_stale', $input) ? self::truthy($input['show_stale']) : $current['show_stale'];
        $preferred = array_key_exists('preferred_sources', $input) ? self::preferred($input['preferred_sources']) : $current['preferred_sources'];
        foreach (self::PREFERRED as $metric) {
            $key = 'preferred_' . $metric;
            if (array_key_exists($key, $input)) {
                $pkg = trim((string) $input[$key]);
                if ($pkg === '') {
                    unset($preferred[$metric]);
                } else {
                    $preferred[$metric] = mb_substr($pkg, 0, 120);
                }
            }
        }

        if (!in_array($units, ['imperial', 'metric'], true)) {
            throw ValidationException::withFields(['units' => 'Units must be imperial or metric.']);
        }
        if (!WaterUnit::valid($waterUnit)) {
            throw ValidationException::withFields(['water_unit' => 'Water unit must be oz, ml, or l.']);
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
            throw ValidationException::withFields(['goal_water_ml' => 'Water goal must be from ' . WaterUnit::text(250, $waterUnit) . ' to ' . WaterUnit::text(10000, $waterUnit) . '.']);
        }

        foreach (['ag1_ml' => $ag1, 'coffee_ml' => $coffee] as $field => $serving) {
            if ($serving < 30 || $serving > 1500) {
                throw ValidationException::withFields([$field => 'A serving must be from ' . WaterUnit::text(30, $waterUnit) . ' to ' . WaterUnit::text(1500, $waterUnit) . '.']);
            }
        }

        $this->db->execute(
            'INSERT INTO health_display (
                user_id, units, ranges_source, goal_steps, goal_sleep_hours, goal_water_ml, water_unit, show_stale, ag1_ml, coffee_ml, preferred_sources, updated_at
             ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?::jsonb, NOW())
             ON CONFLICT (user_id) DO UPDATE SET
                units = EXCLUDED.units,
                ranges_source = EXCLUDED.ranges_source,
                goal_steps = EXCLUDED.goal_steps,
                goal_sleep_hours = EXCLUDED.goal_sleep_hours,
                goal_water_ml = EXCLUDED.goal_water_ml,
                water_unit = EXCLUDED.water_unit,
                show_stale = EXCLUDED.show_stale,
                ag1_ml = EXCLUDED.ag1_ml,
                coffee_ml = EXCLUDED.coffee_ml,
                preferred_sources = EXCLUDED.preferred_sources,
                updated_at = NOW()',
            [$userId, $units, $ranges, $steps, $sleep, $water, $waterUnit, $stale ? 't' : 'f', $ag1, $coffee, json_encode($preferred === [] ? new \stdClass() : $preferred, JSON_THROW_ON_ERROR)]
        );

        // The Steps and Water trackers show the same goals.
        $this->db->execute(
            "UPDATE metrics SET config = jsonb_set(COALESCE(config, '{}'::jsonb), '{goal}', to_jsonb(?::int)) WHERE user_id = ? AND key = 'steps'",
            [$steps, $userId]
        );
        if ($water !== $current['goal_water_ml']) {
            $this->db->execute(
                "UPDATE metrics SET config = jsonb_set(COALESCE(config, '{}'::jsonb), '{goal}', to_jsonb(?::int)) WHERE user_id = ? AND key = 'water_ml'",
                [$water, $userId]
            );
        }

        return $this->get($userId);
    }

    /**
     * @return array{
     *   units: string,
     *   ranges_source: string,
     *   goal_steps: int,
     *   goal_sleep_hours: float,
     *   goal_water_ml: int,
     *   ag1_ml: int,
     *   coffee_ml: int,
     *   water_unit: string,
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
            'ag1_ml' => 237,
            'coffee_ml' => 237,
            'water_unit' => WaterUnit::DEFAULT,
            'show_stale' => true,
            'preferred_sources' => [],
        ];
    }

    /** @var list<string> */
    public const PREFERRED = ['body', 'body_fat', 'lean_mass', 'body_water', 'glucose', 'oxygen_sat', 'bp', 'sleep', 'steps', 'hrv', 'resting_hr'];

    /**
     * @return array<string, string>
     */
    public static function preferred(mixed $raw): array
    {
        $decoded = is_string($raw) ? json_decode($raw, true) : $raw;
        if (!is_array($decoded)) {
            return [];
        }
        $out = [];
        foreach ($decoded as $metric => $pkg) {
            if (!is_string($metric) || !in_array($metric, self::PREFERRED, true) || !is_string($pkg)) {
                continue;
            }
            $pkg = trim($pkg);
            if ($pkg !== '' && mb_strlen($pkg) <= 120) {
                $out[$metric] = $pkg;
            }
        }

        return $out;
    }

    /**
     * Before anything is saved: the fitness profile's units, and the goal the water tracker already has.
     *
     * @return array<string, mixed>
     */
    private function starting(int $userId): array
    {
        $values = self::defaults();
        $fit = (new SettingsRegistry($this->db))->getUserJson($userId, 'fitness.profile');
        if (is_array($fit) && ($fit['units'] ?? '') === 'kg') {
            $values['units'] = 'metric';
            $values['water_unit'] = WaterUnit::ML;
        }
        $row = $this->db->fetchOne("SELECT config->>'goal' AS goal FROM metrics WHERE user_id = ? AND key = 'water_ml'", [$userId]);
        $goal = $row['goal'] ?? null;
        if (is_numeric($goal) && $goal >= 250 && $goal <= 10000) {
            $values['goal_water_ml'] = (int) round((float) $goal);
        }

        return $values;
    }

    /**
     * goal_water, ag1, and coffee are in <name>_unit, the unit the form showed them in. A form that sends
     * back the rounded number it was given leaves the stored amount as it was. <name>_ml is exact.
     *
     * @param array<string, mixed> $input
     * @param array<string, mixed> $current
     */
    private static function amount(array $input, array $current, string $name): int
    {
        $stored = (int) $current[$name . '_ml'];
        if (array_key_exists($name . '_ml', $input)) {
            return (int) $input[$name . '_ml'];
        }
        if (array_key_exists($name, $input)) {
            $unit = strtolower(trim((string) ($input[$name . '_unit'] ?? $current['water_unit'])));
            if (!WaterUnit::valid($unit)) {
                throw ValidationException::withFields([$name . '_unit' => 'Water unit must be oz, ml, or l.']);
            }
            $amount = (float) $input[$name];

            return abs($amount - WaterUnit::value((float) $stored, $unit)) < 0.001 ? $stored : WaterUnit::toMl($amount, $unit);
        }
        if ($name === 'goal_water' && array_key_exists('goal_water_l', $input)) {
            return (int) round(((float) $input['goal_water_l']) * 1000);
        }

        return $stored;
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
