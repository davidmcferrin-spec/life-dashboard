-- The model reply is not a diff or a test log. OpenCode 1.19 nests it under part.

ALTER TABLE opencode_jobs
    ADD COLUMN output_text TEXT NOT NULL DEFAULT '';
