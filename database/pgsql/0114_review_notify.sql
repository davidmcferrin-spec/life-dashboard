-- Open review pages hear about trips, stays, flights, workouts, and grocery orders.
DROP TRIGGER IF EXISTS trg_trips_notify ON trips;
CREATE TRIGGER trg_trips_notify
    AFTER INSERT OR UPDATE OR DELETE ON trips
    FOR EACH ROW EXECUTE FUNCTION lifedash_notify();

DROP TRIGGER IF EXISTS trg_travel_stays_notify ON travel_stays;
CREATE TRIGGER trg_travel_stays_notify
    AFTER INSERT OR UPDATE OR DELETE ON travel_stays
    FOR EACH ROW EXECUTE FUNCTION lifedash_notify();

DROP TRIGGER IF EXISTS trg_user_flight_watches_notify ON user_flight_watches;
CREATE TRIGGER trg_user_flight_watches_notify
    AFTER INSERT OR UPDATE OR DELETE ON user_flight_watches
    FOR EACH ROW EXECUTE FUNCTION lifedash_notify();

DROP TRIGGER IF EXISTS trg_health_workouts_notify ON health_workouts;
CREATE TRIGGER trg_health_workouts_notify
    AFTER INSERT OR UPDATE OR DELETE ON health_workouts
    FOR EACH ROW EXECUTE FUNCTION lifedash_notify();

DROP TRIGGER IF EXISTS trg_health_points_notify ON health_points;
CREATE TRIGGER trg_health_points_notify
    AFTER INSERT OR UPDATE OR DELETE ON health_points
    FOR EACH ROW EXECUTE FUNCTION lifedash_notify();

DROP TRIGGER IF EXISTS trg_pantry_orders_notify ON pantry_orders;
CREATE TRIGGER trg_pantry_orders_notify
    AFTER INSERT OR UPDATE OR DELETE ON pantry_orders
    FOR EACH ROW EXECUTE FUNCTION lifedash_notify();

DROP TRIGGER IF EXISTS trg_pantry_order_lines_notify ON pantry_order_lines;
CREATE TRIGGER trg_pantry_order_lines_notify
    AFTER INSERT OR UPDATE OR DELETE ON pantry_order_lines
    FOR EACH ROW EXECUTE FUNCTION lifedash_notify();
