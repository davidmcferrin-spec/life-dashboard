-- A due-day change starts a new schedule. Past unpaid cycles before that day
-- are not invented from the new due day. The column stays empty until a
-- schedule field changes.

ALTER TABLE money_bills
    ADD COLUMN schedule_as_of DATE;
