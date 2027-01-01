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

UPDATE location_now AS now
   SET tracking_started_at = COALESCE(
         now.tracking_started_at,
         (SELECT MIN(p.at) FROM location_points AS p WHERE p.user_id = now.user_id AND p.who = now.who),
         now.since
       )
 WHERE now.tracking_started_at IS NULL;

-- since is the tracking start until a later reading changes place. That is not an arrival.
UPDATE location_now AS now
   SET arrived_at = now.since
 WHERE now.arrived_at IS NULL
   AND now.since > COALESCE(
         (SELECT MIN(p.at) FROM location_points AS p WHERE p.user_id = now.user_id AND p.who = now.who),
         now.since
       );

ALTER TABLE pantry_order_lines
    ADD COLUMN IF NOT EXISTS product_id BIGINT REFERENCES pantry_products(id) ON DELETE SET NULL,
    ADD COLUMN IF NOT EXISTS units_per_package NUMERIC(12,3),
    ADD COLUMN IF NOT EXISTS scaled_quantity NUMERIC(12,3);

UPDATE pantry_order_lines AS line
   SET product_id = lots.product_id
  FROM pantry_lots AS lots
 WHERE line.lot_id = lots.id
   AND line.product_id IS NULL;

-- Freeze the pack size that was current when this migration ran, so a later change cannot rewrite the line.
UPDATE pantry_order_lines AS line
   SET units_per_package = COALESCE(line.units_per_package, products.units_per_package),
       scaled_quantity = COALESCE(
         line.scaled_quantity,
         CASE
           WHEN products.units_per_package IS NOT NULL
            AND products.units_per_package >= 2
            AND products.piece_unit IS NOT NULL
            AND btrim(products.piece_unit) <> ''
            AND lower(btrim(line.unit)) <> lower(btrim(products.piece_unit))
            AND (
              btrim(line.unit) = ''
              OR lower(btrim(line.unit)) IN ('pkg', 'pack', 'packs', 'box', 'boxes', 'bag', 'bags', 'each')
            )
           THEN ROUND(line.quantity * products.units_per_package, 3)
           ELSE line.quantity
         END
       )
  FROM pantry_products AS products
 WHERE products.id = line.product_id
   AND (line.units_per_package IS NULL OR line.scaled_quantity IS NULL);
