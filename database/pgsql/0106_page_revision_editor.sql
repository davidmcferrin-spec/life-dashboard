-- Who wrote each version of a vault page. Versions saved before this have no name.
ALTER TABLE page_revisions ADD COLUMN edited_by VARCHAR(80) NULL;
