-- Per-user Health page display: units, cited ranges, goals, and stale readings.
-- Goals default to the Health v2 reference values until a person saves their own.

CREATE TABLE IF NOT EXISTS health_display (
    user_id INTEGER PRIMARY KEY REFERENCES users(id) ON DELETE CASCADE,
    units VARCHAR(16) NOT NULL DEFAULT 'imperial',
    ranges_source VARCHAR(16) NOT NULL DEFAULT 'cited',
    goal_steps INTEGER NOT NULL DEFAULT 10000,
    goal_sleep_hours NUMERIC(4, 2) NOT NULL DEFAULT 7,
    goal_water_ml INTEGER NOT NULL DEFAULT 2500,
    show_stale BOOLEAN NOT NULL DEFAULT TRUE,
    updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    CONSTRAINT health_display_units_chk CHECK (units IN ('imperial', 'metric')),
    CONSTRAINT health_display_ranges_chk CHECK (ranges_source IN ('cited', 'trend')),
    CONSTRAINT health_display_steps_chk CHECK (goal_steps BETWEEN 1000 AND 50000),
    CONSTRAINT health_display_sleep_chk CHECK (goal_sleep_hours BETWEEN 4 AND 12),
    CONSTRAINT health_display_water_chk CHECK (goal_water_ml BETWEEN 250 AND 10000)
);
