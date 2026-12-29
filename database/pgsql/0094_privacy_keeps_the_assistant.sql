-- The assistant's summary now loses only the sentences about a hidden kind, so hiding all of it
-- is no longer part of the starting choice. A saved copy of the old starting choice follows.
UPDATE settings_registry
SET value_text = array_to_string(array_remove(string_to_array(value_text, ','), 'assistant'), ',')
WHERE setting_key = 'privacy_items' AND scope = 'user' AND 'assistant' = ANY (string_to_array(value_text, ','));
