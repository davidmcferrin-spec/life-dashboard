-- Remaining health facts move into health_samples and health_points.
-- blood_pressure_readings, meal_logs, health-shaped datapoints, and the
-- health columns on fitness_days stay in place and are deprecated.
-- Challenge fields on fitness_days are coaching state, not a second health copy.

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

ALTER TABLE health_samples
    ADD CONSTRAINT health_samples_kind_check CHECK (kind IN (
        'steps_day', 'steps_bucket', 'sleep', 'heart_rate', 'resting_hr', 'weight',
        'body_fat', 'lean_body_mass', 'bone_mass', 'body_water', 'bmr', 'height',
        'hrv', 'oxygen_sat', 'resp_rate', 'blood_pressure', 'body_temp', 'skin_temp',
        'basal_temp', 'vo2_max', 'exercise', 'planned_exercise', 'active_kcal',
        'total_kcal', 'distance', 'floors', 'hydration', 'glucose', 'nutrition',
        'elevation', 'speed', 'power', 'cycle_rpm', 'steps_cadence', 'wheelchair',
        'mindfulness', 'meal'
    ));

INSERT INTO health_samples (
    user_id, kind, source, started_at, value, value_min, value_max, detail, dedupe_key
)
SELECT user_id,
       'blood_pressure',
       'manual',
       taken_at,
       systolic,
       diastolic,
       pulse,
       jsonb_build_object(
           'systolic', systolic,
           'diastolic', diastolic,
           'pulse', pulse,
           'arm', arm,
           'position', position,
           'notes', notes,
           'legacy_id', id,
           'created_at', created_at
       ),
       'manual:bp:' || id::text
FROM blood_pressure_readings
ON CONFLICT (user_id, dedupe_key) DO NOTHING;

INSERT INTO health_samples (
    user_id, kind, source, started_at, detail, dedupe_key
)
SELECT user_id,
       'meal',
       'manual',
       (eaten_on::timestamp + TIME '12:00:00'),
       jsonb_build_object(
           'eaten_on', eaten_on,
           'meal_type', meal_type,
           'description', description,
           'items', items,
           'eaten_out', eaten_out,
           'place', place,
           'cost', cost,
           'legacy_id', id,
           'created_at', created_at
       ),
       'manual:meal-log:' || id::text
FROM meal_logs
ON CONFLICT (user_id, dedupe_key) DO NOTHING;

INSERT INTO health_points (user_id, metric, day, value, unit, authority, provenance, note, dedupe_key)
SELECT user_id,
       'meal',
       eaten_on,
       NULL,
       'note',
       'manual',
       jsonb_build_object('provider', 'manual', 'source', 'meal_logs', 'legacy_id', id, 'meal_type', meal_type),
       description,
       'manual:meal-log:' || id::text
FROM meal_logs
ON CONFLICT (user_id, dedupe_key) DO NOTHING;

INSERT INTO health_points (user_id, metric, day, value, unit, authority, provenance, note, dedupe_key)
SELECT d.user_id,
       CASE m.key
           WHEN 'water_ml' THEN 'hydration'
           WHEN 'hydration' THEN 'hydration'
           WHEN 'steps' THEN 'steps'
           WHEN 'sleep_hours' THEN 'sleep'
           WHEN 'sleep' THEN 'sleep'
           WHEN 'exercise_min' THEN 'exercise_min'
           WHEN 'weight' THEN 'body'
           WHEN 'body' THEN 'body'
           WHEN 'hrv' THEN 'hrv'
           WHEN 'hrv_ms' THEN 'hrv'
           WHEN 'resting_hr' THEN 'resting_hr'
           WHEN 'protein_g' THEN 'protein_g'
       END,
       d.local_date,
       CASE
           WHEN m.key IN ('sleep_hours') THEN d.value * 60
           WHEN m.key = 'sleep' AND COALESCE(m.unit, '') IN ('h', 'hr', 'hours') THEN d.value * 60
           WHEN m.key = 'exercise_min' AND m.kind = 'duration' THEN d.value / 60.0
           WHEN m.key IN ('weight', 'body') AND LOWER(COALESCE(m.unit, 'lb')) = 'kg' THEN d.value * 2.2046226218
           ELSE d.value
       END,
       CASE m.key
           WHEN 'water_ml' THEN 'ml'
           WHEN 'hydration' THEN 'ml'
           WHEN 'steps' THEN 'count'
           WHEN 'sleep_hours' THEN 'min'
           WHEN 'sleep' THEN 'min'
           WHEN 'exercise_min' THEN 'min'
           WHEN 'weight' THEN 'lb'
           WHEN 'body' THEN 'lb'
           WHEN 'hrv' THEN 'ms'
           WHEN 'hrv_ms' THEN 'ms'
           WHEN 'resting_hr' THEN 'bpm'
           WHEN 'protein_g' THEN 'g'
       END,
       'manual',
       jsonb_build_object('provider', 'manual', 'source', 'datapoints', 'metric_key', m.key, 'legacy_id', d.id),
       d.note,
       'manual:' || CASE m.key
           WHEN 'water_ml' THEN 'hydration'
           WHEN 'hydration' THEN 'hydration'
           WHEN 'steps' THEN 'steps'
           WHEN 'sleep_hours' THEN 'sleep'
           WHEN 'sleep' THEN 'sleep'
           WHEN 'exercise_min' THEN 'exercise_min'
           WHEN 'weight' THEN 'body'
           WHEN 'body' THEN 'body'
           WHEN 'hrv' THEN 'hrv'
           WHEN 'hrv_ms' THEN 'hrv'
           WHEN 'resting_hr' THEN 'resting_hr'
           WHEN 'protein_g' THEN 'protein_g'
       END || ':' || d.local_date::text
FROM datapoints d
JOIN metrics m ON m.id = d.metric_id
JOIN (
    SELECT metric_id, local_date, MAX(id) AS id
    FROM datapoints
    GROUP BY metric_id, local_date
) last ON last.id = d.id
WHERE m.key IN ('water_ml', 'hydration', 'steps', 'sleep_hours', 'sleep', 'exercise_min', 'weight', 'body', 'hrv', 'hrv_ms', 'resting_hr', 'protein_g')
ON CONFLICT (user_id, dedupe_key) DO UPDATE
SET note = COALESCE(NULLIF(health_points.note, ''), EXCLUDED.note)
WHERE EXCLUDED.note IS NOT NULL AND btrim(EXCLUDED.note) <> ''
  AND (health_points.note IS NULL OR btrim(health_points.note) = '');

INSERT INTO health_points (user_id, metric, day, value, unit, authority, provenance, dedupe_key)
SELECT user_id, 'steps', day, steps, 'count', 'manual',
       '{"provider":"manual","source":"fitness_days"}'::jsonb,
       'manual:steps:' || day::text
FROM fitness_days
WHERE steps IS NOT NULL
  AND COALESCE(provenance->>'steps', '') NOT LIKE 'health_daily%'
ON CONFLICT (user_id, dedupe_key) DO NOTHING;

INSERT INTO health_points (user_id, metric, day, value, unit, authority, provenance, dedupe_key)
SELECT user_id, 'sleep', day, sleep_hours * 60, 'min', 'manual',
       '{"provider":"manual","source":"fitness_days"}'::jsonb,
       'manual:sleep:' || day::text
FROM fitness_days
WHERE sleep_hours IS NOT NULL
  AND COALESCE(provenance->>'sleep_hours', '') NOT LIKE 'health_daily%'
ON CONFLICT (user_id, dedupe_key) DO NOTHING;

INSERT INTO health_points (user_id, metric, day, value, unit, authority, provenance, dedupe_key)
SELECT user_id, 'hrv', day, hrv_ms, 'ms', 'manual',
       '{"provider":"manual","source":"fitness_days"}'::jsonb,
       'manual:hrv:' || day::text
FROM fitness_days
WHERE hrv_ms IS NOT NULL
  AND COALESCE(provenance->>'hrv_ms', '') NOT LIKE 'health_daily%'
ON CONFLICT (user_id, dedupe_key) DO NOTHING;

INSERT INTO health_points (user_id, metric, day, value, unit, authority, provenance, dedupe_key)
SELECT user_id, 'resting_hr', day, rhr_bpm, 'bpm', 'manual',
       '{"provider":"manual","source":"fitness_days"}'::jsonb,
       'manual:resting_hr:' || day::text
FROM fitness_days
WHERE rhr_bpm IS NOT NULL
  AND COALESCE(provenance->>'rhr_bpm', '') NOT LIKE 'health_daily%'
ON CONFLICT (user_id, dedupe_key) DO NOTHING;

INSERT INTO health_points (user_id, metric, day, value, unit, authority, provenance, dedupe_key)
SELECT f.user_id, 'body', f.day,
       CASE WHEN COALESCE(p.units, 'lb') = 'kg' THEN f.weight * 2.2046226218 ELSE f.weight END,
       'lb', 'manual',
       '{"provider":"manual","source":"fitness_days"}'::jsonb,
       'manual:body:' || f.day::text
FROM fitness_days f
LEFT JOIN fitness_profiles p ON p.user_id = f.user_id
WHERE f.weight IS NOT NULL
  AND COALESCE(f.provenance->>'weight', '') NOT LIKE 'health_daily%'
ON CONFLICT (user_id, dedupe_key) DO NOTHING;

INSERT INTO health_points (user_id, metric, day, value, unit, authority, provenance, dedupe_key)
SELECT user_id, 'protein_g', day, protein_g, 'g', 'manual',
       '{"provider":"manual","source":"fitness_days"}'::jsonb,
       'manual:protein_g:' || day::text
FROM fitness_days
WHERE protein_g IS NOT NULL
  AND COALESCE(provenance->>'protein_g', '') NOT LIKE 'health_daily%'
ON CONFLICT (user_id, dedupe_key) DO NOTHING;

INSERT INTO health_points (user_id, metric, day, value, unit, authority, provenance, dedupe_key)
SELECT user_id, 'bp_sys', local_day, systolic, 'mmHg', 'manual',
       '{"provider":"manual","source":"blood_pressure_readings"}'::jsonb,
       'manual:bp_sys:' || local_day::text
FROM (
    SELECT DISTINCT ON (user_id, ((taken_at AT TIME ZONE 'UTC') AT TIME ZONE 'America/Chicago')::date)
           user_id,
           ((taken_at AT TIME ZONE 'UTC') AT TIME ZONE 'America/Chicago')::date AS local_day,
           systolic
    FROM blood_pressure_readings
    ORDER BY user_id,
             ((taken_at AT TIME ZONE 'UTC') AT TIME ZONE 'America/Chicago')::date,
             taken_at DESC,
             id DESC
) latest
ON CONFLICT (user_id, dedupe_key) DO NOTHING;

INSERT INTO health_points (user_id, metric, day, value, unit, authority, provenance, dedupe_key)
SELECT user_id, 'bp_dia', local_day, diastolic, 'mmHg', 'manual',
       '{"provider":"manual","source":"blood_pressure_readings"}'::jsonb,
       'manual:bp_dia:' || local_day::text
FROM (
    SELECT DISTINCT ON (user_id, ((taken_at AT TIME ZONE 'UTC') AT TIME ZONE 'America/Chicago')::date)
           user_id,
           ((taken_at AT TIME ZONE 'UTC') AT TIME ZONE 'America/Chicago')::date AS local_day,
           diastolic
    FROM blood_pressure_readings
    ORDER BY user_id,
             ((taken_at AT TIME ZONE 'UTC') AT TIME ZONE 'America/Chicago')::date,
             taken_at DESC,
             id DESC
) latest
ON CONFLICT (user_id, dedupe_key) DO NOTHING;

WITH ranked AS (
    SELECT p.user_id,
           p.metric,
           p.day,
           p.value,
           p.unit,
           p.authority,
           p.id,
           CASE
               WHEN p.metric IN (
                   'meal', 'body', 'hydration', 'protein_g', 'bp_sys', 'bp_dia',
                   'steps', 'sleep', 'hrv', 'resting_hr'
               ) AND p.authority = 'manual' THEN 0
               ELSE 1
           END AS manual_rank,
           CASE p.authority
               WHEN 'samsung' THEN 0
               WHEN 'health_connect' THEN 1
               WHEN 'garmin' THEN 2
               WHEN 'whoop' THEN 3
               WHEN 'oura' THEN 4
               WHEN 'polar' THEN 5
               WHEN 'suunto' THEN 6
               WHEN 'apple' THEN 7
               WHEN 'other' THEN 8
               WHEN 'manual' THEN 9
               ELSE 8
           END AS auth_rank
    FROM health_points p
    WHERE p.value IS NOT NULL
),
winners AS (
    SELECT DISTINCT ON (user_id, metric, day)
           user_id, metric, day, value, unit, authority
    FROM ranked
    ORDER BY user_id, metric, day, manual_rank, auth_rank, id
)
INSERT INTO health_daily (
    user_id, day, steps, steps_authority, sleep_minutes, sleep_authority,
    hrv_ms, hrv_authority, resting_hr, resting_authority, weight_kg, weight_authority
)
SELECT user_id,
       day,
       MAX(value) FILTER (WHERE metric = 'steps'),
       MAX(authority) FILTER (WHERE metric = 'steps'),
       MAX(value) FILTER (WHERE metric = 'sleep'),
       MAX(authority) FILTER (WHERE metric = 'sleep'),
       MAX(value) FILTER (WHERE metric = 'hrv'),
       MAX(authority) FILTER (WHERE metric = 'hrv'),
       MAX(value) FILTER (WHERE metric = 'resting_hr'),
       MAX(authority) FILTER (WHERE metric = 'resting_hr'),
       MAX(
           CASE
               WHEN metric = 'body' AND LOWER(COALESCE(unit, 'lb')) = 'kg' THEN value
               WHEN metric = 'body' THEN ROUND((value / 2.2046226218)::numeric, 3)
           END
       ),
       MAX(authority) FILTER (WHERE metric = 'body')
FROM winners
WHERE metric IN ('steps', 'sleep', 'hrv', 'resting_hr', 'body')
GROUP BY user_id, day
ON CONFLICT (user_id, day) DO UPDATE SET
    steps = COALESCE(EXCLUDED.steps, health_daily.steps),
    steps_authority = COALESCE(EXCLUDED.steps_authority, health_daily.steps_authority),
    sleep_minutes = COALESCE(EXCLUDED.sleep_minutes, health_daily.sleep_minutes),
    sleep_authority = COALESCE(EXCLUDED.sleep_authority, health_daily.sleep_authority),
    hrv_ms = COALESCE(EXCLUDED.hrv_ms, health_daily.hrv_ms),
    hrv_authority = COALESCE(EXCLUDED.hrv_authority, health_daily.hrv_authority),
    resting_hr = COALESCE(EXCLUDED.resting_hr, health_daily.resting_hr),
    resting_authority = COALESCE(EXCLUDED.resting_authority, health_daily.resting_authority),
    weight_kg = COALESCE(EXCLUDED.weight_kg, health_daily.weight_kg),
    weight_authority = COALESCE(EXCLUDED.weight_authority, health_daily.weight_authority);

WITH ranked AS (
    SELECT p.user_id,
           p.metric,
           p.day,
           p.value,
           p.authority,
           p.id,
           CASE
               WHEN p.metric IN (
                   'meal', 'body', 'hydration', 'protein_g', 'bp_sys', 'bp_dia',
                   'steps', 'sleep', 'hrv', 'resting_hr'
               ) AND p.authority = 'manual' THEN 0
               ELSE 1
           END AS manual_rank,
           CASE p.authority
               WHEN 'samsung' THEN 0
               WHEN 'health_connect' THEN 1
               WHEN 'garmin' THEN 2
               WHEN 'whoop' THEN 3
               WHEN 'oura' THEN 4
               WHEN 'polar' THEN 5
               WHEN 'suunto' THEN 6
               WHEN 'apple' THEN 7
               WHEN 'other' THEN 8
               WHEN 'manual' THEN 9
               ELSE 8
           END AS auth_rank
    FROM health_points p
    WHERE p.value IS NOT NULL
      AND p.metric IN (
            'body_fat', 'lean_mass', 'bone_mass', 'body_water', 'bmr', 'height',
            'oxygen_sat', 'resp_rate', 'bp_sys', 'bp_dia', 'body_temp', 'skin_temp',
            'basal_temp', 'vo2_max', 'active_kcal', 'total_kcal', 'distance', 'floors',
            'hydration', 'glucose', 'nutrition_kcal', 'protein_g', 'carb_g', 'fat_g',
            'fiber_g', 'sugar_g', 'sodium_g', 'elevation', 'speed', 'power', 'cycle_rpm',
            'steps_cadence', 'wheelchair', 'mindful_min', 'exercise_min'
          )
),
winners AS (
    SELECT DISTINCT ON (user_id, metric, day)
           user_id, metric, day, value
    FROM ranked
    ORDER BY user_id, metric, day, manual_rank, auth_rank, id
)
INSERT INTO health_daily (user_id, day, extras)
SELECT user_id, day, jsonb_object_agg(metric, value)
FROM winners
GROUP BY user_id, day
ON CONFLICT (user_id, day) DO UPDATE SET
    extras = COALESCE(health_daily.extras, '{}'::jsonb) || EXCLUDED.extras;

WITH scored AS (
    SELECT d.user_id,
           d.day,
           CASE
               WHEN d.sleep_minutes IS NULL THEN NULL
               WHEN d.sleep_minutes >= 420 AND d.sleep_minutes <= 540 THEN 100
               WHEN d.sleep_minutes < 420 THEN GREATEST(0, ROUND(100 - (420 - d.sleep_minutes) * 0.5))
               ELSE GREATEST(40, ROUND(100 - (d.sleep_minutes - 540) * 0.25))
           END AS sleep_score,
           CASE
               WHEN d.steps IS NULL THEN NULL
               WHEN d.steps >= 8000 THEN 100
               WHEN d.steps <= 0 THEN 0
               ELSE ROUND(100 * d.steps / 8000)
           END AS steps_score,
           CASE
               WHEN d.hrv_ms IS NULL OR baseline.hrv_baseline IS NULL OR baseline.hrv_baseline <= 0 THEN NULL
               ELSE GREATEST(0, LEAST(100, ROUND(80 + ((d.hrv_ms / baseline.hrv_baseline) - 1) * 200)))
           END AS hrv_score
    FROM health_daily d
    LEFT JOIN LATERAL (
        SELECT CASE
                   WHEN COUNT(*) < 3 THEN NULL
                   ELSE percentile_cont(0.5) WITHIN GROUP (ORDER BY prior.hrv_ms)
               END AS hrv_baseline
        FROM (
            SELECT h.hrv_ms
            FROM health_daily h
            WHERE h.user_id = d.user_id
              AND h.day < d.day
              AND h.hrv_ms IS NOT NULL
            ORDER BY h.day DESC
            LIMIT 14
        ) prior
    ) baseline ON TRUE
)
UPDATE health_daily d
SET readiness_score = CASE
        WHEN s.sleep_score IS NULL AND s.hrv_score IS NULL AND s.steps_score IS NULL THEN NULL
        ELSE ROUND(
            (
                COALESCE(s.sleep_score, 0) + COALESCE(s.hrv_score, 0) + COALESCE(s.steps_score, 0)
            )::numeric
            / (
                (s.sleep_score IS NOT NULL)::int
                + (s.hrv_score IS NOT NULL)::int
                + (s.steps_score IS NOT NULL)::int
            )
        )
    END,
    readiness_confidence = ROUND(
        (
            (s.sleep_score IS NOT NULL)::int
            + (s.hrv_score IS NOT NULL)::int
            + (s.steps_score IS NOT NULL)::int
        )::numeric / 3,
        2
    )
FROM scored s
WHERE d.user_id = s.user_id AND d.day = s.day;

CREATE TABLE IF NOT EXISTS consolidation_integrity (
    id          BIGINT GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
    migration   VARCHAR(64)  NOT NULL,
    check_name  VARCHAR(80)  NOT NULL,
    mismatches  INTEGER      NOT NULL,
    detail      TEXT         NOT NULL DEFAULT '',
    checked_at  TIMESTAMP(0) NOT NULL DEFAULT (now() AT TIME ZONE 'UTC')
);

DO $$
DECLARE
    bp_old INTEGER;
    bp_new INTEGER;
    meal_old INTEGER;
    meal_new INTEGER;
    meal_points INTEGER;
    dp_missing INTEGER;
    fit_missing INTEGER;
BEGIN
    SELECT COUNT(*) INTO bp_old FROM blood_pressure_readings;
    SELECT COUNT(*) INTO bp_new FROM health_samples WHERE kind = 'blood_pressure' AND dedupe_key LIKE 'manual:bp:%';
    SELECT COUNT(*) INTO meal_old FROM meal_logs;
    SELECT COUNT(*) INTO meal_new FROM health_samples WHERE kind = 'meal' AND dedupe_key LIKE 'manual:meal-log:%';
    SELECT COUNT(*) INTO meal_points FROM health_points WHERE metric = 'meal' AND dedupe_key LIKE 'manual:meal-log:%';

    SELECT COUNT(*) INTO dp_missing
    FROM datapoints d
    JOIN metrics m ON m.id = d.metric_id
    JOIN (
        SELECT metric_id, local_date, MAX(id) AS id
        FROM datapoints
        GROUP BY metric_id, local_date
    ) last ON last.id = d.id
    WHERE m.key IN ('water_ml', 'hydration', 'steps', 'sleep_hours', 'sleep', 'exercise_min', 'weight', 'body', 'hrv', 'hrv_ms', 'resting_hr', 'protein_g')
      AND NOT EXISTS (
          SELECT 1 FROM health_points p
          WHERE p.user_id = d.user_id
            AND p.day = d.local_date
            AND p.metric = CASE m.key
                WHEN 'water_ml' THEN 'hydration'
                WHEN 'hydration' THEN 'hydration'
                WHEN 'steps' THEN 'steps'
                WHEN 'sleep_hours' THEN 'sleep'
                WHEN 'sleep' THEN 'sleep'
                WHEN 'exercise_min' THEN 'exercise_min'
                WHEN 'weight' THEN 'body'
                WHEN 'body' THEN 'body'
                WHEN 'hrv' THEN 'hrv'
                WHEN 'hrv_ms' THEN 'hrv'
                WHEN 'resting_hr' THEN 'resting_hr'
                WHEN 'protein_g' THEN 'protein_g'
            END
      );

    SELECT COUNT(*) INTO fit_missing
    FROM fitness_days f
    WHERE (
            (f.steps IS NOT NULL AND COALESCE(f.provenance->>'steps', '') NOT LIKE 'health_daily%'
             AND NOT EXISTS (SELECT 1 FROM health_points p WHERE p.user_id = f.user_id AND p.day = f.day AND p.metric = 'steps'))
         OR (f.sleep_hours IS NOT NULL AND COALESCE(f.provenance->>'sleep_hours', '') NOT LIKE 'health_daily%'
             AND NOT EXISTS (SELECT 1 FROM health_points p WHERE p.user_id = f.user_id AND p.day = f.day AND p.metric = 'sleep'))
         OR (f.hrv_ms IS NOT NULL AND COALESCE(f.provenance->>'hrv_ms', '') NOT LIKE 'health_daily%'
             AND NOT EXISTS (SELECT 1 FROM health_points p WHERE p.user_id = f.user_id AND p.day = f.day AND p.metric = 'hrv'))
         OR (f.rhr_bpm IS NOT NULL AND COALESCE(f.provenance->>'rhr_bpm', '') NOT LIKE 'health_daily%'
             AND NOT EXISTS (SELECT 1 FROM health_points p WHERE p.user_id = f.user_id AND p.day = f.day AND p.metric = 'resting_hr'))
         OR (f.weight IS NOT NULL AND COALESCE(f.provenance->>'weight', '') NOT LIKE 'health_daily%'
             AND NOT EXISTS (SELECT 1 FROM health_points p WHERE p.user_id = f.user_id AND p.day = f.day AND p.metric = 'body'))
         OR (f.protein_g IS NOT NULL AND COALESCE(f.provenance->>'protein_g', '') NOT LIKE 'health_daily%'
             AND NOT EXISTS (SELECT 1 FROM health_points p WHERE p.user_id = f.user_id AND p.day = f.day AND p.metric = 'protein_g'))
    );

    INSERT INTO consolidation_integrity (migration, check_name, mismatches, detail)
    VALUES
        ('0083_health_sot', 'blood_pressure_readings', GREATEST(bp_old - bp_new, 0),
         'old=' || bp_old || ' samples=' || bp_new),
        ('0083_health_sot', 'meal_logs', GREATEST(meal_old - meal_new, 0) + GREATEST(meal_old - meal_points, 0),
         'old=' || meal_old || ' samples=' || meal_new || ' points=' || meal_points),
        ('0083_health_sot', 'health_datapoints', dp_missing, 'days missing from health_points'),
        ('0083_health_sot', 'fitness_days_health', fit_missing, 'manual fitness health fields missing from health_points');

    IF bp_old <> bp_new OR meal_old <> meal_new OR meal_old <> meal_points OR dp_missing > 0 OR fit_missing > 0 THEN
        RAISE NOTICE '0083_health_sot integrity mismatches: bp %/% meals %/% points % datapoints % fitness %',
            bp_old, bp_new, meal_old, meal_new, meal_points, dp_missing, fit_missing;
    END IF;
END $$;

COMMENT ON TABLE blood_pressure_readings IS 'Deprecated. Canonical store is health_samples kind blood_pressure and health_points bp_sys/bp_dia.';
COMMENT ON TABLE meal_logs IS 'Deprecated. Canonical store is health_samples kind meal and health_points metric meal.';
COMMENT ON TABLE fitness_days IS 'Challenge log stays. Health columns steps, sleep_hours, hrv_ms, rhr_bpm, weight, protein_g are deprecated; canonical store is health_points.';
