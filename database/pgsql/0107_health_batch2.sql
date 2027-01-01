-- Health readings keep their origin, a prior value when a source revises them,
-- and a hidden flag so a bad point can leave the daily value without being deleted.

ALTER TABLE health_samples
    ADD COLUMN origin_pkg VARCHAR(120),
    ADD COLUMN previous_value DOUBLE PRECISION,
    ADD COLUMN previous_value_min DOUBLE PRECISION,
    ADD COLUMN previous_value_max DOUBLE PRECISION,
    ADD COLUMN revised_at TIMESTAMP(0),
    ADD COLUMN hidden_at TIMESTAMP(0),
    ADD COLUMN hidden_reason VARCHAR(200);

ALTER TABLE health_points
    ADD COLUMN origin_pkg VARCHAR(120),
    ADD COLUMN previous_value DOUBLE PRECISION,
    ADD COLUMN revised_at TIMESTAMP(0),
    ADD COLUMN hidden_at TIMESTAMP(0);

ALTER TABLE health_display
    ADD COLUMN preferred_sources JSONB NOT NULL DEFAULT '{}'::jsonb;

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
END $$;

DO $$
DECLARE
    rec RECORD;
BEGIN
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

ALTER TABLE health_points
    ADD CONSTRAINT health_points_metric_check CHECK (metric IN (
        'sleep', 'hrv', 'resting_hr', 'steps', 'body', 'meal',
        'body_fat', 'lean_mass', 'bone_mass', 'body_water', 'bmr', 'height',
        'oxygen_sat', 'resp_rate', 'bp_sys', 'bp_dia', 'body_temp', 'skin_temp',
        'basal_temp', 'vo2_max', 'active_kcal', 'total_kcal', 'distance', 'floors',
        'hydration', 'glucose', 'nutrition_kcal', 'protein_g', 'carb_g', 'fat_g',
        'fiber_g', 'sugar_g', 'sodium_g', 'elevation', 'speed', 'power', 'cycle_rpm',
        'steps_cadence', 'wheelchair', 'mindful_min', 'exercise_min', 'snore_min', 'apnea_ahi'
    ));

ALTER TABLE health_samples
    ADD CONSTRAINT health_samples_kind_check CHECK (kind IN (
        'steps_day', 'steps_bucket', 'sleep', 'heart_rate', 'resting_hr', 'weight',
        'body_fat', 'lean_body_mass', 'bone_mass', 'body_water', 'bmr', 'height',
        'hrv', 'oxygen_sat', 'resp_rate', 'blood_pressure', 'body_temp', 'skin_temp',
        'basal_temp', 'vo2_max', 'exercise', 'planned_exercise', 'active_kcal',
        'total_kcal', 'distance', 'floors', 'hydration', 'glucose', 'nutrition',
        'elevation', 'speed', 'power', 'cycle_rpm', 'steps_cadence', 'wheelchair',
        'mindfulness', 'meal', 'snore', 'apnea'
    ));

CREATE INDEX idx_health_samples_visible ON health_samples (user_id, kind, started_at DESC)
    WHERE hidden_at IS NULL;
CREATE INDEX idx_health_points_visible ON health_points (user_id, metric, day DESC)
    WHERE hidden_at IS NULL;

COMMENT ON COLUMN health_samples.origin_pkg IS 'Health Connect dataOrigin package, or the app that wrote the reading.';
COMMENT ON COLUMN health_samples.previous_value IS 'The value stored before the last revision. Null until a source changes the reading.';
COMMENT ON COLUMN health_samples.hidden_at IS 'Set when the reading is excluded from daily values. The row stays.';
COMMENT ON COLUMN health_display.preferred_sources IS 'Per-metric origin_pkg the daily value uses when that origin has a reading that day.';
