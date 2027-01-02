-- Legacy Health Connect and Samsung blood pressure rows stored systolic in value_max
-- and never wrote detail.pulse. A source that stored its own pulse keeps it.
-- Originals go in health_bp_pulse_backup so a later edit cannot erase them.

CREATE TABLE IF NOT EXISTS health_bp_pulse_backup (
    sample_id         BIGINT PRIMARY KEY,
    user_id           BIGINT       NOT NULL,
    dedupe_key        VARCHAR(160) NOT NULL,
    old_value_max     DOUBLE PRECISION,
    old_detail_pulse  DOUBLE PRECISION,
    backed_up_at      TIMESTAMP(0) NOT NULL DEFAULT (now() AT TIME ZONE 'UTC')
);

CREATE UNIQUE INDEX IF NOT EXISTS uq_health_bp_pulse_backup_dedupe
    ON health_bp_pulse_backup (user_id, dedupe_key);

-- User corrections live here so a re-import that drops and recreates the sample can put them back.
CREATE TABLE IF NOT EXISTS health_bp_user_edits (
    user_id      BIGINT       NOT NULL,
    dedupe_key   VARCHAR(160) NOT NULL,
    pulse        DOUBLE PRECISION,
    arm          TEXT,
    position     TEXT,
    notes        TEXT,
    corrected    JSONB        NOT NULL,
    previous     JSONB,
    updated_at   TIMESTAMP(0) NOT NULL DEFAULT (now() AT TIME ZONE 'UTC'),
    PRIMARY KEY (user_id, dedupe_key)
);

INSERT INTO health_bp_pulse_backup (sample_id, user_id, dedupe_key, old_value_max, old_detail_pulse)
SELECT id,
       user_id,
       dedupe_key,
       value_max,
       CASE
           WHEN detail ? 'pulse' AND detail->>'pulse' ~ '^[0-9]+(\.[0-9]+)?$'
           THEN (detail->>'pulse')::double precision
           ELSE NULL
       END
FROM health_samples
WHERE kind = 'blood_pressure'
  AND source IN ('health_connect', 'samsung_health')
  AND NOT (COALESCE(detail, '{}'::jsonb) ? 'pulse')
  AND value_max IS NOT NULL
  AND value IS NOT NULL
  AND value_max = value
ON CONFLICT (sample_id) DO NOTHING;

UPDATE health_samples
SET value_max = NULL,
    revised_at = (now() AT TIME ZONE 'UTC'),
    updated_at = (now() AT TIME ZONE 'UTC')
WHERE kind = 'blood_pressure'
  AND source IN ('health_connect', 'samsung_health')
  AND NOT (COALESCE(detail, '{}'::jsonb) ? 'pulse')
  AND value_max IS NOT NULL
  AND value IS NOT NULL
  AND value_max = value;
