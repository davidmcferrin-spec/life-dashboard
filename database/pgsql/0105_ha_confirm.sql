-- Home Assistant steps saved before confirm was required keep running.
-- Only a step with no confirm field is stamped. An explicit false stays false.
-- Waiting runs keep their own program, so those copies are stamped too.
-- A step that already has confirm is left alone, so applying this twice changes nothing.

CREATE FUNCTION lifedash_ha_confirm_step(step jsonb) RETURNS jsonb
LANGUAGE plpgsql
IMMUTABLE
AS $$
BEGIN
    IF step IS NULL OR jsonb_typeof(step) <> 'object' THEN
        RETURN step;
    END IF;
    IF (step ->> 'do' = 'home' OR (step ->> 'do') LIKE 'ha\_%' ESCAPE '\')
       AND NOT (step ? 'confirm') THEN
        RETURN jsonb_set(step, '{confirm}', 'true'::jsonb, true);
    END IF;

    RETURN step;
END;
$$;

CREATE FUNCTION lifedash_ha_confirm(steps jsonb) RETURNS jsonb
LANGUAGE plpgsql
IMMUTABLE
AS $$
DECLARE
    result jsonb := '[]'::jsonb;
    item jsonb;
    cases jsonb;
    one jsonb;
BEGIN
    IF steps IS NULL OR jsonb_typeof(steps) <> 'array' THEN
        RETURN steps;
    END IF;
    FOR item IN SELECT value FROM jsonb_array_elements(steps)
    LOOP
        IF jsonb_typeof(item) = 'object' THEN
            IF item ? 'steps' THEN
                item := jsonb_set(item, '{steps}', lifedash_ha_confirm(item -> 'steps'));
            END IF;
            IF item ? 'else' THEN
                item := jsonb_set(item, '{else}', lifedash_ha_confirm(item -> 'else'));
            END IF;
            IF item ? 'cases' AND jsonb_typeof(item -> 'cases') = 'array' THEN
                cases := '[]'::jsonb;
                FOR one IN SELECT value FROM jsonb_array_elements(item -> 'cases')
                LOOP
                    IF jsonb_typeof(one) = 'object' AND one ? 'steps' THEN
                        one := jsonb_set(one, '{steps}', lifedash_ha_confirm(one -> 'steps'));
                    END IF;
                    cases := cases || jsonb_build_array(one);
                END LOOP;
                item := jsonb_set(item, '{cases}', cases);
            END IF;
            IF item ->> 'op' = 'act' AND jsonb_typeof(item -> 'step') = 'object' THEN
                item := jsonb_set(item, '{step}', lifedash_ha_confirm_step(item -> 'step'));
            END IF;
            item := lifedash_ha_confirm_step(item);
        END IF;
        result := result || jsonb_build_array(item);
    END LOOP;

    RETURN result;
END;
$$;

UPDATE automations
SET steps = lifedash_ha_confirm(steps)
WHERE steps IS NOT NULL
  AND steps IS DISTINCT FROM lifedash_ha_confirm(steps);

UPDATE automation_blocks
SET steps = lifedash_ha_confirm(steps)
WHERE steps IS DISTINCT FROM lifedash_ha_confirm(steps);

UPDATE automation_runs
SET program = lifedash_ha_confirm(program)
WHERE program IS NOT NULL
  AND program IS DISTINCT FROM lifedash_ha_confirm(program);

DROP FUNCTION lifedash_ha_confirm(jsonb);
DROP FUNCTION lifedash_ha_confirm_step(jsonb);
