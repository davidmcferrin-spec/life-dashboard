-- Duplicate Health Connect workouts stay stored. A superseded row points at the one that was kept.
-- origin_pkg is the Health Connect dataOrigin package when the phone sent it.

ALTER TABLE health_workouts
    ADD COLUMN superseded_by BIGINT REFERENCES health_workouts(id) ON DELETE SET NULL,
    ADD COLUMN superseded_reason VARCHAR(80),
    ADD COLUMN superseded_at TIMESTAMP(0),
    ADD COLUMN superseded_run VARCHAR(36),
    ADD COLUMN origin_pkg VARCHAR(120),
    ADD COLUMN dedupe_keep BOOLEAN NOT NULL DEFAULT FALSE;

-- Off until the person turns it on. A sync then upserts and stores origin_pkg, and supersedes nothing.
ALTER TABLE health_display
    ADD COLUMN workout_dedupe_auto BOOLEAN NOT NULL DEFAULT FALSE;

-- The exercise_min that was stored before a live apply, so restore can put that number back.
CREATE TABLE health_workout_dedupe_prior (
    user_id BIGINT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    run VARCHAR(36) NOT NULL,
    day DATE NOT NULL,
    exercise_min NUMERIC,
    PRIMARY KEY (user_id, run, day)
);

-- A restored day keeps the exercise_min restore put back, until the next explicit apply on that day.
CREATE TABLE health_workout_exercise_keep (
    user_id BIGINT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    day DATE NOT NULL,
    PRIMARY KEY (user_id, day)
);

CREATE INDEX idx_health_workouts_live ON health_workouts (user_id, started_at DESC)
    WHERE superseded_by IS NULL;
CREATE INDEX idx_health_workouts_run ON health_workouts (user_id, superseded_run)
    WHERE superseded_run IS NOT NULL;
