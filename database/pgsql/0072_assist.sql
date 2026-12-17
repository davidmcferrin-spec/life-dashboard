-- Shortcut and model turns, plus the local-model slot count.
-- A crashed request is dropped after 90 seconds so the slot does not stay taken.

CREATE TABLE ai_turns (
    id               BIGSERIAL PRIMARY KEY,
    user_id          BIGINT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    channel          VARCHAR(16) NOT NULL CHECK (channel IN ('command', 'voice')),
    query            TEXT NOT NULL,
    route            VARCHAR(16) NOT NULL CHECK (route IN ('shortcut', 'model')),
    shortcut         VARCHAR(40),
    provider         VARCHAR(80),
    fallback_reason  TEXT,
    created_at       TIMESTAMP(0) NOT NULL DEFAULT (now() AT TIME ZONE 'UTC')
);

CREATE INDEX idx_ai_turns_user ON ai_turns (user_id, created_at DESC, id DESC);

CREATE TABLE ai_local_gate (
    id          SMALLINT PRIMARY KEY CHECK (id = 1),
    in_use      SMALLINT NOT NULL DEFAULT 0 CHECK (in_use >= 0),
    touched_at  TIMESTAMP(0) NOT NULL DEFAULT (now() AT TIME ZONE 'UTC')
);

INSERT INTO ai_local_gate (id) VALUES (1);
