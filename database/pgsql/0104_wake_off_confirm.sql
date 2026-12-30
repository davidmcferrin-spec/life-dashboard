-- Wake power-off steps saved before this change always sent confirm true at run time.
-- Those steps have no confirm field, and a TV off now needs one. Set confirm so they keep running.
-- A step that already has confirm true is left alone, so applying this twice changes nothing.

CREATE FUNCTION lifedash_wake_off_step(step jsonb) RETURNS jsonb
LANGUAGE plpgsql
IMMUTABLE
AS $$
BEGIN
    IF step IS NULL OR jsonb_typeof(step) <> 'object' THEN
        RETURN step;
    END IF;
    IF step ->> 'do' = 'wake' AND step ->> 'action' = 'off'
       AND (step -> 'confirm') IS DISTINCT FROM 'true'::jsonb THEN
        RETURN jsonb_set(step, '{confirm}', 'true'::jsonb, true);
    END IF;

    RETURN step;
END;
$$;

CREATE FUNCTION lifedash_wake_off_confirm(steps jsonb) RETURNS jsonb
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
                item := jsonb_set(item, '{steps}', lifedash_wake_off_confirm(item -> 'steps'));
            END IF;
            IF item ? 'else' THEN
                item := jsonb_set(item, '{else}', lifedash_wake_off_confirm(item -> 'else'));
            END IF;
            IF item ? 'cases' AND jsonb_typeof(item -> 'cases') = 'array' THEN
                cases := '[]'::jsonb;
                FOR one IN SELECT value FROM jsonb_array_elements(item -> 'cases')
                LOOP
                    IF jsonb_typeof(one) = 'object' AND one ? 'steps' THEN
                        one := jsonb_set(one, '{steps}', lifedash_wake_off_confirm(one -> 'steps'));
                    END IF;
                    cases := cases || jsonb_build_array(one);
                END LOOP;
                item := jsonb_set(item, '{cases}', cases);
            END IF;
            IF item ->> 'op' = 'act' AND jsonb_typeof(item -> 'step') = 'object' THEN
                item := jsonb_set(item, '{step}', lifedash_wake_off_step(item -> 'step'));
            END IF;
            item := lifedash_wake_off_step(item);
        END IF;
        result := result || jsonb_build_array(item);
    END LOOP;

    RETURN result;
END;
$$;

UPDATE automations
SET steps = lifedash_wake_off_confirm(steps)
WHERE steps IS NOT NULL
  AND steps IS DISTINCT FROM lifedash_wake_off_confirm(steps);

UPDATE automation_blocks
SET steps = lifedash_wake_off_confirm(steps)
WHERE steps IS DISTINCT FROM lifedash_wake_off_confirm(steps);

UPDATE automation_runs
SET program = lifedash_wake_off_confirm(program)
WHERE program IS NOT NULL
  AND program IS DISTINCT FROM lifedash_wake_off_confirm(program);

DROP FUNCTION lifedash_wake_off_confirm(jsonb);
DROP FUNCTION lifedash_wake_off_step(jsonb);
