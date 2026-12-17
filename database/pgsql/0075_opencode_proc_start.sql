-- Start ticks from /proc/<pid>/stat field 22, taken when the worker is spawned.
-- The stale sweep signals the process group only when this still matches that pid.

ALTER TABLE opencode_jobs
    ADD COLUMN proc_start BIGINT CHECK (proc_start IS NULL OR proc_start > 0);
