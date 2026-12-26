-- Fitness rows were missing from lifedash_events, so an open /fitness page
-- and the dashboard widget did not refresh after an MCP write.
-- Tables without an id column use lifedash_notify_user(). Program days
-- and change-log rows look up user_id from the cycle.

CREATE FUNCTION lifedash_notify_fitness_cycle() RETURNS trigger
LANGUAGE plpgsql AS $$
DECLARE
    rec     RECORD;
    uid     BIGINT;
    payload JSONB;
BEGIN
    IF TG_OP = 'DELETE' THEN
        rec := OLD;
    ELSE
        rec := NEW;
    END IF;
    SELECT user_id INTO uid FROM fitness_cycles WHERE id = rec.cycle_id;
    payload := jsonb_build_object(
        'table',   TG_TABLE_NAME,
        'op',      lower(TG_OP),
        'id',      rec.cycle_id,
        'user_id', uid
    );
    PERFORM pg_notify('lifedash_events', payload::text);
    RETURN NULL;
END;
$$;

CREATE TRIGGER trg_fitness_profiles_notify
    AFTER INSERT OR UPDATE OR DELETE ON fitness_profiles
    FOR EACH ROW EXECUTE FUNCTION lifedash_notify_user();

CREATE TRIGGER trg_fitness_cycles_notify
    AFTER INSERT OR UPDATE OR DELETE ON fitness_cycles
    FOR EACH ROW EXECUTE FUNCTION lifedash_notify();

CREATE TRIGGER trg_fitness_program_days_notify
    AFTER INSERT OR UPDATE OR DELETE ON fitness_program_days
    FOR EACH ROW EXECUTE FUNCTION lifedash_notify_fitness_cycle();

CREATE TRIGGER trg_fitness_program_changes_notify
    AFTER INSERT OR UPDATE OR DELETE ON fitness_program_changes
    FOR EACH ROW EXECUTE FUNCTION lifedash_notify_fitness_cycle();

CREATE TRIGGER trg_fitness_days_notify
    AFTER INSERT OR UPDATE OR DELETE ON fitness_days
    FOR EACH ROW EXECUTE FUNCTION lifedash_notify_user();

CREATE TRIGGER trg_fitness_benchmarks_notify
    AFTER INSERT OR UPDATE OR DELETE ON fitness_benchmarks
    FOR EACH ROW EXECUTE FUNCTION lifedash_notify_user();

CREATE TRIGGER trg_fitness_flags_notify
    AFTER INSERT OR UPDATE OR DELETE ON fitness_flags
    FOR EACH ROW EXECUTE FUNCTION lifedash_notify();

CREATE TRIGGER trg_fitness_workouts_seen_notify
    AFTER INSERT OR UPDATE OR DELETE ON fitness_workouts_seen
    FOR EACH ROW EXECUTE FUNCTION lifedash_notify_user();
