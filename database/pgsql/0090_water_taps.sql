-- One row per water tap from the phone. The total stays in the water tracker.
-- This only remembers which taps were counted, so a retry on a bad connection adds nothing.
CREATE TABLE IF NOT EXISTS water_taps (
    user_id     BIGINT       NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    client_id   VARCHAR(64)  NOT NULL,
    ml          INTEGER      NOT NULL,
    local_date  DATE         NOT NULL,
    created_at  TIMESTAMP(0) NOT NULL DEFAULT (now() AT TIME ZONE 'UTC'),
    PRIMARY KEY (user_id, client_id)
);
