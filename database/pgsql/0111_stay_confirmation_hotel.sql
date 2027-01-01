-- A stay confirmation is unique for that hotel, not across every hotel.
-- Grocery order stores are kept in lowercase so Walmart and walmart are the same order.

DROP INDEX IF EXISTS uq_travel_stays_confirmation;

CREATE UNIQUE INDEX uq_travel_stays_confirmation
    ON travel_stays (user_id, lower(CASE WHEN chain <> '' THEN chain ELSE name END), lower(confirmation))
    WHERE confirmation <> '';

UPDATE pantry_orders SET store = lower(store) WHERE store <> lower(store);
