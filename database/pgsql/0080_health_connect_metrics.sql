-- Health Connect ingest now stores every readable 1.1.0 record except cycle
-- types. Kind and metric checks grow, and daily extras hold the new rollups
-- so later types do not need another column each.

DO $$
DECLARE
    rec RECORD;
BEGIN
    FOR rec IN
        SELECT conname
        FROM pg_constraint
        WHERE conrelid = 'health_samples'::regclass
          AND contype = 'c'
          AND pg_get_constraintdef(oid) LIKE '%kind%'
    LOOP
        EXECUTE 'ALTER TABLE health_samples DROP CONSTRAINT ' || quote_ident(rec.conname);
    END LOOP;
    FOR rec IN
        SELECT conname
        FROM pg_constraint
        WHERE conrelid = 'health_points'::regclass
          AND contype = 'c'
          AND pg_get_constraintdef(oid) LIKE '%metric%'
    LOOP
        EXECUTE 'ALTER TABLE health_points DROP CONSTRAINT ' || quote_ident(rec.conname);
    END LOOP;
END $$;

ALTER TABLE health_samples
    ALTER COLUMN kind TYPE VARCHAR(32);

ALTER TABLE health_samples
    ADD CONSTRAINT health_samples_kind_check CHECK (kind IN (
        'steps_day', 'steps_bucket', 'sleep', 'heart_rate', 'resting_hr', 'weight',
        'body_fat', 'lean_body_mass', 'bone_mass', 'body_water', 'bmr', 'height',
        'hrv', 'oxygen_sat', 'resp_rate', 'blood_pressure', 'body_temp', 'skin_temp',
        'basal_temp', 'vo2_max', 'exercise', 'planned_exercise', 'active_kcal',
        'total_kcal', 'distance', 'floors', 'hydration', 'glucose', 'nutrition',
        'elevation', 'speed', 'power', 'cycle_rpm', 'steps_cadence', 'wheelchair',
        'mindfulness'
    ));

ALTER TABLE health_points
    ALTER COLUMN metric TYPE VARCHAR(32);

ALTER TABLE health_points
    ADD CONSTRAINT health_points_metric_check CHECK (metric IN (
        'sleep', 'hrv', 'resting_hr', 'steps', 'body', 'meal',
        'body_fat', 'lean_mass', 'bone_mass', 'body_water', 'bmr', 'height',
        'oxygen_sat', 'resp_rate', 'bp_sys', 'bp_dia', 'body_temp', 'skin_temp',
        'basal_temp', 'vo2_max', 'active_kcal', 'total_kcal', 'distance', 'floors',
        'hydration', 'glucose', 'nutrition_kcal', 'protein_g', 'carb_g', 'fat_g',
        'fiber_g', 'sugar_g', 'sodium_g', 'elevation', 'speed', 'power', 'cycle_rpm',
        'steps_cadence', 'wheelchair', 'mindful_min', 'exercise_min'
    ));

ALTER TABLE health_daily
    ADD COLUMN extras JSONB NOT NULL DEFAULT '{}'::jsonb;
