-- The unit water shows in, on the dashboard, the phone app, and its widget. Water is always stored in ml.
ALTER TABLE health_display
    ADD COLUMN water_unit VARCHAR(4) NOT NULL DEFAULT 'oz',
    ADD CONSTRAINT health_display_water_unit_chk CHECK (water_unit IN ('oz', 'ml', 'l'));

UPDATE health_display SET water_unit = 'ml' WHERE units = 'metric';

-- The water goal was kept on Health and on the tracker. Home and the phone read the tracker, so that one wins.
UPDATE health_display h
   SET goal_water_ml = round((m.config->>'goal')::numeric)::int
  FROM metrics m
 WHERE m.user_id = h.user_id
   AND m.key = 'water_ml'
   AND jsonb_typeof(m.config->'goal') = 'number'
   AND (m.config->>'goal')::numeric BETWEEN 250 AND 10000;
