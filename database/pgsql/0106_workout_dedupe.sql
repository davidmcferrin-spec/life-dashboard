-- Duplicate Health Connect workouts stay stored. A superseded row points at the one that was kept.
-- origin_pkg is the Health Connect dataOrigin package when the phone sent it.

ALTER TABLE health_workouts
    ADD COLUMN superseded_by BIGINT REFERENCES health_workouts(id) ON DELETE SET NULL,
    ADD COLUMN superseded_reason VARCHAR(80),
    ADD COLUMN superseded_at TIMESTAMP(0),
    ADD COLUMN superseded_run VARCHAR(36),
    ADD COLUMN origin_pkg VARCHAR(120);

CREATE INDEX idx_health_workouts_live ON health_workouts (user_id, started_at DESC)
    WHERE superseded_by IS NULL;
CREATE INDEX idx_health_workouts_run ON health_workouts (user_id, superseded_run)
    WHERE superseded_run IS NOT NULL;
