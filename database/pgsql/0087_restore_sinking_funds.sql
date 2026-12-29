-- 0086 kept an envelope as it was when a sinking fund had the same name, so
-- that fund dropped out of the sinking fund list. Here each of those envelopes
-- becomes the sinking fund. Its own amounts win. The fund's old amounts fill a
-- blank, and go in the notes when the two disagree. An archived envelope whose
-- fund was still active comes back with the fund's amounts.

UPDATE money_envelopes e
SET job_type = 'sinking',
    target_amount = CASE WHEN e.archived_at IS NOT NULL OR e.target_amount = 0 THEN GREATEST(f.target_amount, 0) ELSE e.target_amount END,
    funded_amount = CASE
        WHEN e.archived_at IS NOT NULL THEN GREATEST(f.balance, 0)
        WHEN e.funded_amount = 0 AND e.account_id IS NULL THEN GREATEST(f.balance, 0)
        ELSE e.funded_amount
    END,
    target_on = CASE WHEN e.archived_at IS NOT NULL THEN COALESCE(f.due_on, e.target_on) ELSE COALESCE(e.target_on, f.due_on) END,
    notes = NULLIF(LEFT(concat_ws(E'\n',
        NULLIF(e.notes, ''),
        CASE WHEN COALESCE(f.notes, '') <> '' AND f.notes IS DISTINCT FROM e.notes THEN f.notes END,
        CASE WHEN (e.target_amount <> 0 AND e.target_amount <> f.target_amount)
               OR ((e.funded_amount <> 0 OR e.account_id IS NOT NULL) AND e.funded_amount <> f.balance)
             THEN 'Two records were joined: the envelope had ' || e.funded_amount || ' of ' || e.target_amount
                  || ', the sinking fund had ' || f.balance || ' of ' || f.target_amount || '.' END
    ), 2000), ''),
    archived_at = NULL,
    updated_at = (now() AT TIME ZONE 'UTC')
FROM money_sinking_funds f
WHERE f.user_id = e.user_id
  AND f.name = e.name
  AND f.archived_at IS NULL
  AND e.job_type <> 'sinking';
