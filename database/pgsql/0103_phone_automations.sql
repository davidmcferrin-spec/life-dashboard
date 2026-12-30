-- Which automations the phone app lists, runs, and offers for a widget.
ALTER TABLE automations ADD COLUMN IF NOT EXISTS on_phone BOOLEAN NOT NULL DEFAULT false;
