-- Imported blood pressure stored systolic in value_max, which the list treated as pulse.
-- A pulse that equals systolic on a non-manual row is that copy, so it is cleared.
-- Manual logs keep their pulse, including the rare case where it matches systolic.

UPDATE health_samples
SET previous_value_max = COALESCE(previous_value_max, value_max),
    value_max = CASE
        WHEN value_max IS NOT NULL AND value IS NOT NULL AND value_max = value THEN NULL
        ELSE value_max
    END,
    detail = CASE
        WHEN detail ? 'pulse'
             AND detail->>'pulse' IS NOT NULL
             AND detail->>'pulse' ~ '^[0-9]+(\.[0-9]+)?$'
             AND value IS NOT NULL
             AND (detail->>'pulse')::numeric = value
        THEN jsonb_set(COALESCE(detail, '{}'::jsonb), '{pulse}', 'null'::jsonb, true)
        ELSE detail
    END,
    revised_at = (now() AT TIME ZONE 'UTC'),
    updated_at = (now() AT TIME ZONE 'UTC')
WHERE kind = 'blood_pressure'
  AND source <> 'manual'
  AND (
        (value_max IS NOT NULL AND value IS NOT NULL AND value_max = value)
        OR (
            detail ? 'pulse'
            AND detail->>'pulse' IS NOT NULL
            AND detail->>'pulse' ~ '^[0-9]+(\.[0-9]+)?$'
            AND value IS NOT NULL
            AND (detail->>'pulse')::numeric = value
        )
  );
