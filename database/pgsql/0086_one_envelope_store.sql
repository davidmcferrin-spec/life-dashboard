-- Sinking funds and envelopes held the same thing twice. Envelopes with
-- job_type 'sinking' are now the only store. Each fund is copied once. When an
-- envelope already has that name, the envelope is kept as it is.
-- money_sinking_funds is left in place, untouched and unread, so the previous
-- release still runs and the copy can be checked. Drop it in a later migration.

INSERT INTO money_envelopes (user_id, name, job_type, target_amount, funded_amount, target_on, notes, archived_at)
SELECT user_id, name, 'sinking', GREATEST(target_amount, 0), GREATEST(balance, 0), due_on, notes, archived_at
FROM money_sinking_funds
ON CONFLICT (user_id, name) DO NOTHING;

COMMENT ON TABLE money_sinking_funds IS 'Unused since 0086. Rows were copied to money_envelopes with job_type sinking.';

-- One step goal. The Health page's goal wins where one was saved.
UPDATE metrics m
SET config = jsonb_set(COALESCE(m.config, '{}'::jsonb), '{goal}', to_jsonb(h.goal_steps))
FROM health_display h
WHERE h.user_id = m.user_id AND m.key = 'steps';
