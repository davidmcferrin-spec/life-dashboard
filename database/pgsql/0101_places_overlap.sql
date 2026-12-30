-- A place can be as big as 100 miles around, so one can hold another. inside is every place someone is in,
-- the smallest first, and place_id stays the smallest. A null inside is a row from before this.

ALTER TABLE places DROP CONSTRAINT IF EXISTS places_radius_m_check;
ALTER TABLE places ADD CONSTRAINT places_radius_m_check CHECK (radius_m BETWEEN 50 AND 160934);
ALTER TABLE location_now ADD COLUMN IF NOT EXISTS inside JSONB;
