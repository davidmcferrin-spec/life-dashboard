-- Each alert is picked for the web, the phone, and the voice pod on its own.
-- What was on the web stays there, and nothing goes to the pod until it is picked.

ALTER TABLE notifications
    ADD COLUMN IF NOT EXISTS web BOOLEAN NOT NULL DEFAULT true,
    ADD COLUMN IF NOT EXISTS pod BOOLEAN NOT NULL DEFAULT false;

ALTER TABLE alert_rules
    ADD COLUMN IF NOT EXISTS web BOOLEAN NOT NULL DEFAULT true,
    ADD COLUMN IF NOT EXISTS pod BOOLEAN NOT NULL DEFAULT false;

-- {"plug:3|temperature:100|high": {"web": false, "pod": true}}. A missing one uses the default.
ALTER TABLE wake_watch
    ADD COLUMN IF NOT EXISTS channels JSONB NOT NULL DEFAULT '{}';
