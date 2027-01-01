-- Wake Hub retries live in the encrypted Wake Hub settings.
-- A second person can be tracked. Arrival at the current place is kept apart from when tracking started.
-- Grocery order lines keep the pack size and the scaled quantity that was applied.

ALTER TABLE location_points DROP CONSTRAINT IF EXISTS location_points_who_check;
ALTER TABLE location_points ADD CONSTRAINT location_points_who_check CHECK (who IN ('me', 'car', 'them'));

ALTER TABLE location_now DROP CONSTRAINT IF EXISTS location_now_who_check;
ALTER TABLE location_now ADD CONSTRAINT location_now_who_check CHECK (who IN ('me', 'car', 'them'));

ALTER TABLE location_now
    ADD COLUMN IF NOT EXISTS tracking_started_at TIMESTAMP(0),
    ADD COLUMN IF NOT EXISTS arrived_at TIMESTAMP(0);

UPDATE location_now
   SET tracking_started_at = COALESCE(tracking_started_at, since),
       arrived_at = COALESCE(arrived_at, since)
 WHERE tracking_started_at IS NULL OR arrived_at IS NULL;

ALTER TABLE pantry_order_lines
    ADD COLUMN IF NOT EXISTS product_id BIGINT REFERENCES pantry_products(id) ON DELETE SET NULL,
    ADD COLUMN IF NOT EXISTS units_per_package NUMERIC(12,3),
    ADD COLUMN IF NOT EXISTS scaled_quantity NUMERIC(12,3);

UPDATE pantry_order_lines AS line
   SET product_id = lots.product_id
  FROM pantry_lots AS lots
 WHERE line.lot_id = lots.id
   AND line.product_id IS NULL;
