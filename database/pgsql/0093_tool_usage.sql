-- One row per day, tool, and key. It counts every call, including refused ones,
-- which audit_events does not record.
CREATE TABLE IF NOT EXISTS tool_usage (
    user_id        BIGINT       NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    used_on        DATE         NOT NULL,
    tool           VARCHAR(64)  NOT NULL,
    principal_kind VARCHAR(8)   NOT NULL CHECK (principal_kind IN ('token', 'oauth')),
    principal_id   BIGINT       NOT NULL,
    principal_name VARCHAR(120) NOT NULL,
    calls          INTEGER      NOT NULL DEFAULT 0,
    failed         INTEGER      NOT NULL DEFAULT 0,
    last_used_at   TIMESTAMP(0) NOT NULL,
    PRIMARY KEY (user_id, used_on, tool, principal_kind, principal_id)
);

-- History from the audit log, for keys that still have the name they had then.
-- An OAuth row there holds an access token id, so its client is found by name.
INSERT INTO tool_usage (user_id, used_on, tool, principal_kind, principal_id, principal_name, calls, last_used_at)
SELECT e.user_id, e.created_at::date, e.tool, 'token', t.id, t.name, COUNT(*), MAX(e.created_at)
FROM audit_events e
JOIN api_tokens t ON t.user_id = e.user_id AND t.id::text = e.detail->>'token_id' AND t.name = e.detail->>'token_name'
WHERE e.actor = 'ai' AND e.tool ~ '^[a-z0-9_.-]{1,64}$'
GROUP BY e.user_id, e.created_at::date, e.tool, t.id, t.name
ON CONFLICT DO NOTHING;

INSERT INTO tool_usage (user_id, used_on, tool, principal_kind, principal_id, principal_name, calls, last_used_at)
SELECT e.user_id, e.created_at::date, e.tool, 'oauth', c.id, c.client_name, COUNT(*), MAX(e.created_at)
FROM audit_events e
JOIN (
    SELECT user_id, LEFT(client_name, 64) AS short_name, MAX(client_name) AS client_name, MAX(id) AS id
    FROM oauth_clients WHERE user_id IS NOT NULL GROUP BY user_id, LEFT(client_name, 64)
) c ON c.user_id = e.user_id AND c.short_name = e.detail->>'token_name'
WHERE e.actor = 'ai' AND e.tool ~ '^[a-z0-9_.-]{1,64}$'
  AND NOT EXISTS (
      SELECT 1 FROM api_tokens t
      WHERE t.user_id = e.user_id AND t.id::text = e.detail->>'token_id' AND t.name = e.detail->>'token_name'
  )
GROUP BY e.user_id, e.created_at::date, e.tool, c.id, c.client_name
ON CONFLICT DO NOTHING;
