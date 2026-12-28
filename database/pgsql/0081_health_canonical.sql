-- Copy health-shaped values that still live in datapoints, fitness logs, or
-- manual blood-pressure rows into health_points. Old columns stay in place.

INSERT INTO health_points (user_id, metric, day, value, unit, authority, provenance, dedupe_key)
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
       jsonb_build_object('provider', 'manual', 'source', 'datapoints', 'metric_key', m.key),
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
ON CONFLICT (user_id, dedupe_key) DO NOTHING;

INSERT INTO health_points (user_id, metric, day, value, unit, authority, provenance, dedupe_key)
SELECT user_id, 'steps', day, steps, 'count', 'manual',
       '{"provider":"manual","source":"fitness_days"}'::jsonb,
       'manual:steps:' || day::text
FROM fitness_days WHERE steps IS NOT NULL
ON CONFLICT (user_id, dedupe_key) DO NOTHING;

INSERT INTO health_points (user_id, metric, day, value, unit, authority, provenance, dedupe_key)
SELECT user_id, 'sleep', day, sleep_hours * 60, 'min', 'manual',
       '{"provider":"manual","source":"fitness_days"}'::jsonb,
       'manual:sleep:' || day::text
FROM fitness_days WHERE sleep_hours IS NOT NULL
ON CONFLICT (user_id, dedupe_key) DO NOTHING;

INSERT INTO health_points (user_id, metric, day, value, unit, authority, provenance, dedupe_key)
SELECT user_id, 'hrv', day, hrv_ms, 'ms', 'manual',
       '{"provider":"manual","source":"fitness_days"}'::jsonb,
       'manual:hrv:' || day::text
FROM fitness_days WHERE hrv_ms IS NOT NULL
ON CONFLICT (user_id, dedupe_key) DO NOTHING;

INSERT INTO health_points (user_id, metric, day, value, unit, authority, provenance, dedupe_key)
SELECT user_id, 'resting_hr', day, rhr_bpm, 'bpm', 'manual',
       '{"provider":"manual","source":"fitness_days"}'::jsonb,
       'manual:resting_hr:' || day::text
FROM fitness_days WHERE rhr_bpm IS NOT NULL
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
ON CONFLICT (user_id, dedupe_key) DO NOTHING;

INSERT INTO health_points (user_id, metric, day, value, unit, authority, provenance, dedupe_key)
SELECT user_id, 'protein_g', day, protein_g, 'g', 'manual',
       '{"provider":"manual","source":"fitness_days"}'::jsonb,
       'manual:protein_g:' || day::text
FROM fitness_days WHERE protein_g IS NOT NULL
ON CONFLICT (user_id, dedupe_key) DO NOTHING;

INSERT INTO health_points (user_id, metric, day, value, unit, authority, provenance, dedupe_key)
SELECT user_id, 'bp_sys', taken_at::date, systolic, 'mmHg', 'manual',
       '{"provider":"manual","source":"blood_pressure_readings"}'::jsonb,
       'manual:bp_sys:' || taken_at::date::text
FROM (
    SELECT DISTINCT ON (user_id, taken_at::date) user_id, taken_at, systolic
    FROM blood_pressure_readings
    ORDER BY user_id, taken_at::date, taken_at DESC, id DESC
) latest
ON CONFLICT (user_id, dedupe_key) DO NOTHING;

INSERT INTO health_points (user_id, metric, day, value, unit, authority, provenance, dedupe_key)
SELECT user_id, 'bp_dia', taken_at::date, diastolic, 'mmHg', 'manual',
       '{"provider":"manual","source":"blood_pressure_readings"}'::jsonb,
       'manual:bp_dia:' || taken_at::date::text
FROM (
    SELECT DISTINCT ON (user_id, taken_at::date) user_id, taken_at, diastolic
    FROM blood_pressure_readings
    ORDER BY user_id, taken_at::date, taken_at DESC, id DESC
) latest
ON CONFLICT (user_id, dedupe_key) DO NOTHING;

INSERT INTO health_daily (user_id, day, steps, steps_authority)
SELECT p.user_id, p.day, p.value, p.authority
FROM health_points p
JOIN (
    SELECT user_id, day, MAX(id) AS id
    FROM health_points
    WHERE metric = 'steps' AND value IS NOT NULL
    GROUP BY user_id, day
) last ON last.id = p.id
ON CONFLICT (user_id, day) DO UPDATE SET
    steps = COALESCE(health_daily.steps, EXCLUDED.steps),
    steps_authority = COALESCE(health_daily.steps_authority, EXCLUDED.steps_authority);

INSERT INTO health_daily (user_id, day, sleep_minutes, sleep_authority)
SELECT p.user_id, p.day, p.value, p.authority
FROM health_points p
JOIN (
    SELECT user_id, day, MAX(id) AS id
    FROM health_points
    WHERE metric = 'sleep' AND value IS NOT NULL
    GROUP BY user_id, day
) last ON last.id = p.id
ON CONFLICT (user_id, day) DO UPDATE SET
    sleep_minutes = COALESCE(health_daily.sleep_minutes, EXCLUDED.sleep_minutes),
    sleep_authority = COALESCE(health_daily.sleep_authority, EXCLUDED.sleep_authority);

INSERT INTO health_daily (user_id, day, hrv_ms, hrv_authority)
SELECT p.user_id, p.day, p.value, p.authority
FROM health_points p
JOIN (
    SELECT user_id, day, MAX(id) AS id
    FROM health_points
    WHERE metric = 'hrv' AND value IS NOT NULL
    GROUP BY user_id, day
) last ON last.id = p.id
ON CONFLICT (user_id, day) DO UPDATE SET
    hrv_ms = COALESCE(health_daily.hrv_ms, EXCLUDED.hrv_ms),
    hrv_authority = COALESCE(health_daily.hrv_authority, EXCLUDED.hrv_authority);

INSERT INTO health_daily (user_id, day, resting_hr, resting_authority)
SELECT p.user_id, p.day, p.value, p.authority
FROM health_points p
JOIN (
    SELECT user_id, day, MAX(id) AS id
    FROM health_points
    WHERE metric = 'resting_hr' AND value IS NOT NULL
    GROUP BY user_id, day
) last ON last.id = p.id
ON CONFLICT (user_id, day) DO UPDATE SET
    resting_hr = COALESCE(health_daily.resting_hr, EXCLUDED.resting_hr),
    resting_authority = COALESCE(health_daily.resting_authority, EXCLUDED.resting_authority);

INSERT INTO health_daily (user_id, day, weight_kg, weight_authority)
SELECT p.user_id, p.day, ROUND((p.value / 2.2046226218)::numeric, 3), p.authority
FROM health_points p
JOIN (
    SELECT user_id, day, MAX(id) AS id
    FROM health_points
    WHERE metric = 'body' AND value IS NOT NULL
    GROUP BY user_id, day
) last ON last.id = p.id
ON CONFLICT (user_id, day) DO UPDATE SET
    weight_kg = COALESCE(health_daily.weight_kg, EXCLUDED.weight_kg),
    weight_authority = COALESCE(health_daily.weight_authority, EXCLUDED.weight_authority);

UPDATE health_daily d
SET extras = COALESCE(d.extras, '{}'::jsonb) || sub.extra
FROM (
    SELECT user_id, day, jsonb_object_agg(metric, value) AS extra
    FROM (
        SELECT DISTINCT ON (user_id, metric, day) user_id, metric, day, value
        FROM health_points
        WHERE value IS NOT NULL
          AND metric IN (
            'body_fat', 'lean_mass', 'bone_mass', 'body_water', 'bmr', 'height',
            'oxygen_sat', 'resp_rate', 'bp_sys', 'bp_dia', 'body_temp', 'skin_temp',
            'basal_temp', 'vo2_max', 'active_kcal', 'total_kcal', 'distance', 'floors',
            'hydration', 'glucose', 'nutrition_kcal', 'protein_g', 'carb_g', 'fat_g',
            'fiber_g', 'sugar_g', 'sodium_g', 'elevation', 'speed', 'power', 'cycle_rpm',
            'steps_cadence', 'wheelchair', 'mindful_min', 'exercise_min'
          )
        ORDER BY user_id, metric, day, id DESC
    ) picked
    GROUP BY user_id, day
) sub
WHERE d.user_id = sub.user_id AND d.day = sub.day;
