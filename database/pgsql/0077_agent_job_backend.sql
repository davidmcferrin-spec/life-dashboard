-- A job can run OpenCode, Claude Code, or the Grok CLI.
-- model widens so a provider/model id fits the same check the queue uses.

ALTER TABLE opencode_jobs
    ADD COLUMN backend TEXT NOT NULL DEFAULT 'opencode';

ALTER TABLE opencode_jobs
    ADD CONSTRAINT opencode_jobs_backend_check
    CHECK (backend IN ('opencode', 'claude', 'grok'));

ALTER TABLE opencode_jobs
    ALTER COLUMN model TYPE VARCHAR(161);

ALTER TABLE agent_runs
    ALTER COLUMN model TYPE VARCHAR(161);
