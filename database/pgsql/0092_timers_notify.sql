-- Open pages hear about a timer when it changes, over the same channel as the rest.
DROP TRIGGER IF EXISTS trg_timers_notify ON timers;
CREATE TRIGGER trg_timers_notify
    AFTER INSERT OR UPDATE OR DELETE ON timers
    FOR EACH ROW EXECUTE FUNCTION lifedash_notify();

-- The dashboard notification a finished timer left, so dismissing the timer can close it.
ALTER TABLE timers ADD COLUMN IF NOT EXISTS notification_id BIGINT REFERENCES notifications(id) ON DELETE SET NULL;
