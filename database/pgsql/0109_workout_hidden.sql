-- A hidden workout stays on the row so restore can put the same id and fields back.

ALTER TABLE health_workouts
    ADD COLUMN hidden_at TIMESTAMP(0),
    ADD COLUMN hidden_reason VARCHAR(200);

CREATE INDEX idx_health_workouts_visible ON health_workouts (user_id, started_at DESC)
    WHERE hidden_at IS NULL;

COMMENT ON COLUMN health_workouts.hidden_at IS 'Set when the matching exercise reading is hidden. The row stays.';
