-- Wake Hub's own temperature alerts, passed on as notifications. The limits stay in Wake Hub.

CREATE TABLE IF NOT EXISTS wake_watch (
    user_id      BIGINT PRIMARY KEY REFERENCES users(id) ON DELETE CASCADE,
    hub          VARCHAR(64) NOT NULL DEFAULT '',
    -- The probes at the last read, so the page can list them while Wake Hub is away.
    probes       JSONB NOT NULL DEFAULT '[]',
    -- What reaches the phone, by probe and kind. A missing key uses the default.
    choices      JSONB NOT NULL DEFAULT '{}',
    -- Wake Hub's own stamp of the newest alert seen. NULL before the first read.
    last_started VARCHAR(40),
    blind_since  TIMESTAMP(0),
    blind_told   BOOLEAN NOT NULL DEFAULT false,
    blind_note   BIGINT REFERENCES notifications(id) ON DELETE SET NULL,
    paused_told  BOOLEAN NOT NULL DEFAULT false,
    paused_note  BIGINT REFERENCES notifications(id) ON DELETE SET NULL
);

-- The alerts that are open in Wake Hub now. A row goes when its alert is over.
CREATE TABLE IF NOT EXISTS wake_alerts (
    user_id         BIGINT NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    hub_id          BIGINT NOT NULL,
    started_at      VARCHAR(40) NOT NULL,
    plug_id         BIGINT NOT NULL,
    sensor_key      VARCHAR(40) NOT NULL,
    kind            VARCHAR(10) NOT NULL,
    notification_id BIGINT REFERENCES notifications(id) ON DELETE SET NULL,
    PRIMARY KEY (user_id, hub_id, started_at)
);
