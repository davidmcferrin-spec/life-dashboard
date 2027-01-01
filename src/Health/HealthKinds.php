<?php

declare(strict_types=1);

namespace Dashboard\Health;

/**
 * Sample kinds, daily metrics, and replace windows for Health Connect ingest.
 */
final class HealthKinds
{
    public const KINDS = [
        'steps_day', 'steps_bucket', 'sleep', 'heart_rate', 'resting_hr', 'weight',
        'body_fat', 'lean_body_mass', 'bone_mass', 'body_water', 'bmr', 'height',
        'hrv', 'oxygen_sat', 'resp_rate', 'blood_pressure', 'body_temp', 'skin_temp',
        'basal_temp', 'vo2_max', 'exercise', 'planned_exercise', 'active_kcal',
        'total_kcal', 'distance', 'floors', 'hydration', 'glucose', 'nutrition',
        'elevation', 'speed', 'power', 'cycle_rpm', 'steps_cadence', 'wheelchair',
        'mindfulness', 'snore', 'apnea',
    ];

    public const METRICS = [
        'sleep', 'hrv', 'resting_hr', 'steps', 'body', 'meal',
        'body_fat', 'lean_mass', 'bone_mass', 'body_water', 'bmr', 'height',
        'oxygen_sat', 'resp_rate', 'bp_sys', 'bp_dia', 'body_temp', 'skin_temp',
        'basal_temp', 'vo2_max', 'active_kcal', 'total_kcal', 'distance', 'floors',
        'hydration', 'glucose', 'nutrition_kcal', 'protein_g', 'carb_g', 'fat_g',
        'fiber_g', 'sugar_g', 'sodium_g', 'elevation', 'speed', 'power', 'cycle_rpm',
        'steps_cadence', 'wheelchair', 'mindful_min', 'exercise_min', 'snore_min', 'apnea_ahi',
    ];

    /**
     * Extra ingest types. roll is latest, sum, or session.
     *
     * @var array<string, array{kind: string, roll: string, unit: string, min: float, max: float, fields: list<string>}>
     */
    public const EXTRA = [
        'body_fat' => ['kind' => 'body_fat', 'roll' => 'latest', 'unit' => '%', 'min' => 1, 'max' => 75, 'fields' => ['percent', 'percentage', 'value']],
        'lean_body_mass' => ['kind' => 'lean_body_mass', 'roll' => 'latest', 'unit' => 'kg', 'min' => 10, 'max' => 250, 'fields' => ['kg', 'value']],
        'bone_mass' => ['kind' => 'bone_mass', 'roll' => 'latest', 'unit' => 'kg', 'min' => 0.5, 'max' => 20, 'fields' => ['kg', 'value']],
        'body_water' => ['kind' => 'body_water', 'roll' => 'latest', 'unit' => 'kg', 'min' => 5, 'max' => 150, 'fields' => ['kg', 'value']],
        'bmr' => ['kind' => 'bmr', 'roll' => 'latest', 'unit' => 'kcal', 'min' => 500, 'max' => 5000, 'fields' => ['kcal', 'value']],
        'basal_metabolic_rate' => ['kind' => 'bmr', 'roll' => 'latest', 'unit' => 'kcal', 'min' => 500, 'max' => 5000, 'fields' => ['kcal', 'value']],
        'height' => ['kind' => 'height', 'roll' => 'latest', 'unit' => 'cm', 'min' => 30, 'max' => 272, 'fields' => ['cm', 'value']],
        'hrv' => ['kind' => 'hrv', 'roll' => 'latest', 'unit' => 'ms', 'min' => 1, 'max' => 250, 'fields' => ['ms', 'rmssd', 'value']],
        'heart_rate_variability' => ['kind' => 'hrv', 'roll' => 'latest', 'unit' => 'ms', 'min' => 1, 'max' => 250, 'fields' => ['ms', 'rmssd', 'value']],
        'oxygen_saturation' => ['kind' => 'oxygen_sat', 'roll' => 'latest', 'unit' => '%', 'min' => 50, 'max' => 100, 'fields' => ['percent', 'percentage', 'value']],
        'oxygen_sat' => ['kind' => 'oxygen_sat', 'roll' => 'latest', 'unit' => '%', 'min' => 50, 'max' => 100, 'fields' => ['percent', 'percentage', 'value']],
        'respiratory_rate' => ['kind' => 'resp_rate', 'roll' => 'latest', 'unit' => 'brpm', 'min' => 4, 'max' => 60, 'fields' => ['rate', 'value']],
        'resp_rate' => ['kind' => 'resp_rate', 'roll' => 'latest', 'unit' => 'brpm', 'min' => 4, 'max' => 60, 'fields' => ['rate', 'value']],
        'body_temperature' => ['kind' => 'body_temp', 'roll' => 'latest', 'unit' => 'C', 'min' => 30, 'max' => 45, 'fields' => ['celsius', 'value']],
        'body_temp' => ['kind' => 'body_temp', 'roll' => 'latest', 'unit' => 'C', 'min' => 30, 'max' => 45, 'fields' => ['celsius', 'value']],
        'basal_body_temperature' => ['kind' => 'basal_temp', 'roll' => 'latest', 'unit' => 'C', 'min' => 30, 'max' => 45, 'fields' => ['celsius', 'value']],
        'basal_temp' => ['kind' => 'basal_temp', 'roll' => 'latest', 'unit' => 'C', 'min' => 30, 'max' => 45, 'fields' => ['celsius', 'value']],
        'vo2_max' => ['kind' => 'vo2_max', 'roll' => 'latest', 'unit' => 'ml/kg/min', 'min' => 10, 'max' => 90, 'fields' => ['vo2', 'value']],
        'blood_glucose' => ['kind' => 'glucose', 'roll' => 'latest', 'unit' => 'mg/dL', 'min' => 20, 'max' => 600, 'fields' => ['mg_dl', 'value']],
        'glucose' => ['kind' => 'glucose', 'roll' => 'latest', 'unit' => 'mg/dL', 'min' => 20, 'max' => 600, 'fields' => ['mg_dl', 'value']],
        'active_calories' => ['kind' => 'active_kcal', 'roll' => 'sum', 'unit' => 'kcal', 'min' => 0, 'max' => 20000, 'fields' => ['kcal', 'value']],
        'active_kcal' => ['kind' => 'active_kcal', 'roll' => 'sum', 'unit' => 'kcal', 'min' => 0, 'max' => 20000, 'fields' => ['kcal', 'value']],
        'total_calories' => ['kind' => 'total_kcal', 'roll' => 'sum', 'unit' => 'kcal', 'min' => 0, 'max' => 20000, 'fields' => ['kcal', 'value']],
        'total_kcal' => ['kind' => 'total_kcal', 'roll' => 'sum', 'unit' => 'kcal', 'min' => 0, 'max' => 20000, 'fields' => ['kcal', 'value']],
        'distance' => ['kind' => 'distance', 'roll' => 'sum', 'unit' => 'm', 'min' => 0, 'max' => 500000, 'fields' => ['meters', 'value']],
        'floors_climbed' => ['kind' => 'floors', 'roll' => 'sum', 'unit' => 'floors', 'min' => 0, 'max' => 1000, 'fields' => ['floors', 'value']],
        'floors' => ['kind' => 'floors', 'roll' => 'sum', 'unit' => 'floors', 'min' => 0, 'max' => 1000, 'fields' => ['floors', 'value']],
        'hydration' => ['kind' => 'hydration', 'roll' => 'sum', 'unit' => 'ml', 'min' => 0, 'max' => 20000, 'fields' => ['ml', 'value']],
        'elevation' => ['kind' => 'elevation', 'roll' => 'sum', 'unit' => 'm', 'min' => -5000, 'max' => 20000, 'fields' => ['meters', 'value']],
        'elevation_gained' => ['kind' => 'elevation', 'roll' => 'sum', 'unit' => 'm', 'min' => -5000, 'max' => 20000, 'fields' => ['meters', 'value']],
        'wheelchair_pushes' => ['kind' => 'wheelchair', 'roll' => 'sum', 'unit' => 'count', 'min' => 0, 'max' => 200000, 'fields' => ['count', 'value']],
        'wheelchair' => ['kind' => 'wheelchair', 'roll' => 'sum', 'unit' => 'count', 'min' => 0, 'max' => 200000, 'fields' => ['count', 'value']],
        'speed' => ['kind' => 'speed', 'roll' => 'avg', 'unit' => 'm/s', 'min' => 0, 'max' => 50, 'fields' => ['mean', 'value']],
        'power' => ['kind' => 'power', 'roll' => 'avg', 'unit' => 'W', 'min' => 0, 'max' => 2500, 'fields' => ['mean', 'value']],
        'cycling_cadence' => ['kind' => 'cycle_rpm', 'roll' => 'avg', 'unit' => 'rpm', 'min' => 0, 'max' => 250, 'fields' => ['mean', 'value']],
        'cycle_rpm' => ['kind' => 'cycle_rpm', 'roll' => 'avg', 'unit' => 'rpm', 'min' => 0, 'max' => 250, 'fields' => ['mean', 'value']],
        'steps_cadence' => ['kind' => 'steps_cadence', 'roll' => 'avg', 'unit' => 'spm', 'min' => 0, 'max' => 300, 'fields' => ['mean', 'value']],
        'snore' => ['kind' => 'snore', 'roll' => 'sum', 'unit' => 'min', 'min' => 0, 'max' => 1440, 'fields' => ['snore_min', 'minutes', 'value']],
        'snoring' => ['kind' => 'snore', 'roll' => 'sum', 'unit' => 'min', 'min' => 0, 'max' => 1440, 'fields' => ['snore_min', 'minutes', 'value']],
        'apnea' => ['kind' => 'apnea', 'roll' => 'latest', 'unit' => 'events/h', 'min' => 0, 'max' => 200, 'fields' => ['events_per_hour', 'ahi', 'value']],
        'sleep_apnea' => ['kind' => 'apnea', 'roll' => 'latest', 'unit' => 'events/h', 'min' => 0, 'max' => 200, 'fields' => ['events_per_hour', 'ahi', 'value']],
    ];

    /** @return list<string> */
    public static function extraMetrics(): array
    {
        return array_values(array_diff(self::METRICS, ['sleep', 'hrv', 'resting_hr', 'steps', 'body', 'meal']));
    }

    public static function kindForType(string $type): ?string
    {
        return match ($type) {
            'steps' => 'steps_bucket',
            'sleep' => 'sleep',
            'heart_rate' => 'heart_rate',
            'resting_heart_rate', 'resting_hr' => 'resting_hr',
            'weight' => 'weight',
            'blood_pressure' => 'blood_pressure',
            'skin_temperature', 'skin_temp' => 'skin_temp',
            'exercise' => 'exercise',
            'planned_exercise' => 'planned_exercise',
            'nutrition' => 'nutrition',
            'mindfulness' => 'mindfulness',
            'snore', 'snoring' => 'snore',
            'apnea', 'sleep_apnea' => 'apnea',
            default => self::EXTRA[$type]['kind'] ?? null,
        };
    }

    public static function metricForKind(string $kind): ?string
    {
        return match ($kind) {
            'body_fat' => 'body_fat',
            'lean_body_mass' => 'lean_mass',
            'bone_mass' => 'bone_mass',
            'body_water' => 'body_water',
            'bmr' => 'bmr',
            'height' => 'height',
            'hrv' => 'hrv',
            'oxygen_sat' => 'oxygen_sat',
            'resp_rate' => 'resp_rate',
            'body_temp' => 'body_temp',
            'skin_temp' => 'skin_temp',
            'basal_temp' => 'basal_temp',
            'vo2_max' => 'vo2_max',
            'glucose' => 'glucose',
            'active_kcal' => 'active_kcal',
            'total_kcal' => 'total_kcal',
            'distance' => 'distance',
            'floors' => 'floors',
            'hydration' => 'hydration',
            'elevation' => 'elevation',
            'wheelchair' => 'wheelchair',
            'speed' => 'speed',
            'power' => 'power',
            'cycle_rpm' => 'cycle_rpm',
            'steps_cadence' => 'steps_cadence',
            'mindfulness' => 'mindful_min',
            'exercise' => 'exercise_min',
            'snore' => 'snore_min',
            'apnea' => 'apnea_ahi',
            default => null,
        };
    }

    public static function rollForKind(string $kind): ?string
    {
        return match ($kind) {
            'body_fat', 'lean_body_mass', 'bone_mass', 'body_water', 'bmr', 'height',
            'hrv', 'oxygen_sat', 'resp_rate', 'body_temp', 'skin_temp', 'basal_temp',
            'vo2_max', 'glucose', 'apnea' => 'latest',
            'active_kcal', 'total_kcal', 'distance', 'floors', 'hydration', 'elevation',
            'wheelchair', 'nutrition', 'mindfulness', 'exercise', 'snore' => 'sum',
            'speed', 'power', 'cycle_rpm', 'steps_cadence' => 'avg',
            default => null,
        };
    }

    public static function unitForMetric(string $metric): string
    {
        return match ($metric) {
            'body_fat', 'oxygen_sat' => '%',
            'lean_mass', 'bone_mass', 'body_water' => 'kg',
            'bmr', 'active_kcal', 'total_kcal', 'nutrition_kcal' => 'kcal',
            'height' => 'cm',
            'hrv' => 'ms',
            'resp_rate' => 'brpm',
            'bp_sys', 'bp_dia' => 'mmHg',
            'body_temp', 'skin_temp', 'basal_temp' => 'C',
            'vo2_max' => 'ml/kg/min',
            'glucose' => 'mg/dL',
            'distance', 'elevation' => 'm',
            'floors' => 'floors',
            'hydration' => 'ml',
            'protein_g', 'carb_g', 'fat_g', 'fiber_g', 'sugar_g', 'sodium_g' => 'g',
            'speed' => 'm/s',
            'power' => 'W',
            'cycle_rpm' => 'rpm',
            'steps_cadence' => 'spm',
            'wheelchair' => 'count',
            'mindful_min', 'exercise_min', 'sleep', 'snore_min' => 'min',
            'apnea_ahi' => 'events/h',
            'steps' => 'count',
            'body' => 'lb',
            'resting_hr' => 'bpm',
            default => '',
        };
    }
}
