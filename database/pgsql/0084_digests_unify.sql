-- One digests table holds agent briefs, Grok changelog entries, morning briefs,
-- and health briefs. digest_entries, morning_briefs, and health_briefs stay
-- in place and are deprecated.

ALTER TABLE digests
    ADD COLUMN IF NOT EXISTS kind VARCHAR(16) NOT NULL DEFAULT 'agent',
    ADD COLUMN IF NOT EXISTS body TEXT,
    ADD COLUMN IF NOT EXISTS payload JSONB NOT NULL DEFAULT '{}'::jsonb,
    ADD COLUMN IF NOT EXISTS source_id BIGINT REFERENCES digest_sources(id) ON DELETE CASCADE,
    ADD COLUMN IF NOT EXISTS entry_key VARCHAR(200),
    ADD COLUMN IF NOT EXISTS url TEXT,
    ADD COLUMN IF NOT EXISTS summary TEXT NOT NULL DEFAULT '',
    ADD COLUMN IF NOT EXISTS brief TEXT NOT NULL DEFAULT '',
    ADD COLUMN IF NOT EXISTS brief_kind VARCHAR(8) NOT NULL DEFAULT '',
    ADD COLUMN IF NOT EXISTS content_hash CHAR(64),
    ADD COLUMN IF NOT EXISTS published_on DATE,
    ADD COLUMN IF NOT EXISTS first_seen_at TIMESTAMP(0),
    ADD COLUMN IF NOT EXISTS edited_at TIMESTAMP(0),
    ADD COLUMN IF NOT EXISTS version_text VARCHAR(40),
    ADD COLUMN IF NOT EXISTS version_sort VARCHAR(32),
    ADD COLUMN IF NOT EXISTS legacy_id BIGINT;

DO $$
BEGIN
    IF NOT EXISTS (
        SELECT 1 FROM pg_constraint WHERE conname = 'digests_kind_check'
    ) THEN
        ALTER TABLE digests
            ADD CONSTRAINT digests_kind_check CHECK (kind IN ('agent', 'grok', 'morning', 'health'));
    END IF;
    IF NOT EXISTS (
        SELECT 1 FROM pg_constraint WHERE conname = 'digests_brief_kind_check'
    ) THEN
        ALTER TABLE digests
            ADD CONSTRAINT digests_brief_kind_check CHECK (brief_kind IN ('', 'ollama', 'excerpt'));
    END IF;
END $$;

-- Agent briefs keep the original uniqueness. Other kinds share titles and days.
DROP INDEX IF EXISTS uq_digests_brief;
CREATE UNIQUE INDEX IF NOT EXISTS uq_digests_brief
    ON digests (user_id, lower(source), digest_date, lower(title)) WHERE kind = 'agent';

CREATE UNIQUE INDEX IF NOT EXISTS uq_digests_grok_entry
    ON digests (source_id, entry_key) WHERE kind = 'grok' AND source_id IS NOT NULL AND entry_key IS NOT NULL;
CREATE UNIQUE INDEX IF NOT EXISTS uq_digests_health_day
    ON digests (user_id, digest_date) WHERE kind = 'health';
CREATE UNIQUE INDEX IF NOT EXISTS uq_digests_legacy
    ON digests (kind, legacy_id) WHERE legacy_id IS NOT NULL;
CREATE INDEX IF NOT EXISTS idx_digests_kind_user ON digests (user_id, kind, digest_date DESC, id DESC);

UPDATE digests SET kind = 'agent' WHERE kind IS NULL OR kind = '';

INSERT INTO digests (
    user_id, source, title, digest_date, items, page_id, created_at, updated_at,
    kind, body, payload, source_id, entry_key, url, summary, brief, brief_kind,
    content_hash, published_on, first_seen_at, edited_at, version_text, version_sort, legacy_id
)
SELECT e.user_id,
       COALESCE(s.product, 'grok'),
       LEFT(e.title, 200),
       COALESCE(e.published_on, CAST(e.first_seen_at AS date), CAST((now() AT TIME ZONE 'UTC') AS date)),
       '[]'::jsonb,
       NULL,
       e.first_seen_at,
       COALESCE(e.edited_at, e.first_seen_at),
       'grok',
       COALESCE(NULLIF(e.brief, ''), e.summary, e.title),
       jsonb_build_object('legacy_id', e.id),
       e.source_id,
       e.entry_key,
       e.url,
       e.summary,
       e.brief,
       e.brief_kind,
       e.content_hash,
       e.published_on,
       e.first_seen_at,
       e.edited_at,
       e.version_text,
       e.version_sort,
       e.id
FROM digest_entries e
LEFT JOIN digest_sources s ON s.id = e.source_id
ON CONFLICT (kind, legacy_id) WHERE legacy_id IS NOT NULL DO NOTHING;

INSERT INTO digests (
    user_id, source, title, digest_date, items, created_at, updated_at,
    kind, body, payload, first_seen_at, legacy_id
)
SELECT user_id,
       'morning',
       'Morning brief',
       CAST(composed_at AS date),
       '[]'::jsonb,
       created_at,
       composed_at,
       'morning',
       body,
       jsonb_build_object('composed_at', composed_at, 'legacy_id', id),
       composed_at,
       id
FROM morning_briefs b
WHERE NOT EXISTS (
    SELECT 1 FROM digests d WHERE d.kind = 'morning' AND d.legacy_id = b.id
)
ON CONFLICT (kind, legacy_id) WHERE legacy_id IS NOT NULL DO NOTHING;

INSERT INTO digests (
    user_id, source, title, digest_date, items, created_at, updated_at,
    kind, body, payload, first_seen_at, legacy_id
)
SELECT user_id,
       'health',
       'Health brief',
       day,
       '[]'::jsonb,
       created_at,
       created_at,
       'health',
       body,
       jsonb_build_object('legacy_id', id),
       created_at,
       id
FROM health_briefs h
WHERE NOT EXISTS (
    SELECT 1 FROM digests d
    WHERE d.kind = 'health' AND (d.legacy_id = h.id OR (d.user_id = h.user_id AND d.digest_date = h.day))
)
ON CONFLICT (kind, legacy_id) WHERE legacy_id IS NOT NULL DO NOTHING;

ALTER TABLE digest_entry_topics
    ADD COLUMN IF NOT EXISTS digest_id BIGINT REFERENCES digests(id) ON DELETE CASCADE;

ALTER TABLE digest_entry_topics
    ALTER COLUMN entry_id DROP NOT NULL;

UPDATE digest_entry_topics et
SET digest_id = d.id
FROM digests d
WHERE d.kind = 'grok' AND d.legacy_id = et.entry_id AND et.digest_id IS NULL;

CREATE UNIQUE INDEX IF NOT EXISTS uq_digest_entry_topics_digest
    ON digest_entry_topics (digest_id, topic_id) WHERE digest_id IS NOT NULL;

DO $$
DECLARE
    grok_old INTEGER;
    grok_new INTEGER;
    morning_old INTEGER;
    morning_new INTEGER;
    health_old INTEGER;
    health_new INTEGER;
    topic_missing INTEGER;
BEGIN
    SELECT COUNT(*) INTO grok_old FROM digest_entries;
    SELECT COUNT(*) INTO grok_new FROM digests WHERE kind = 'grok';
    SELECT COUNT(*) INTO morning_old FROM morning_briefs;
    SELECT COUNT(*) INTO morning_new FROM digests WHERE kind = 'morning';
    SELECT COUNT(*) INTO health_old FROM health_briefs;
    SELECT COUNT(*) INTO health_new FROM digests WHERE kind = 'health';
    SELECT COUNT(*) INTO topic_missing FROM digest_entry_topics WHERE digest_id IS NULL;

    INSERT INTO consolidation_integrity (migration, check_name, mismatches, detail)
    VALUES
        ('0084_digests_unify', 'digest_entries', GREATEST(grok_old - grok_new, 0),
         'old=' || grok_old || ' grok=' || grok_new),
        ('0084_digests_unify', 'morning_briefs', GREATEST(morning_old - morning_new, 0),
         'old=' || morning_old || ' morning=' || morning_new),
        ('0084_digests_unify', 'health_briefs', GREATEST(health_old - health_new, 0),
         'old=' || health_old || ' health=' || health_new),
        ('0084_digests_unify', 'digest_entry_topics', topic_missing, 'topic rows without digest_id');

    IF grok_old <> grok_new OR morning_old <> morning_new OR health_old <> health_new OR topic_missing > 0 THEN
        RAISE NOTICE '0084_digests_unify integrity mismatches: grok %/% morning %/% health %/% topics %',
            grok_old, grok_new, morning_old, morning_new, health_old, health_new, topic_missing;
    END IF;
END $$;

DROP TRIGGER IF EXISTS trg_digests_notify ON digests;
CREATE TRIGGER trg_digests_notify
    AFTER INSERT OR UPDATE OR DELETE ON digests
    FOR EACH ROW EXECUTE FUNCTION lifedash_notify();

COMMENT ON TABLE digest_entries IS 'Deprecated. Canonical store is digests with kind grok.';
COMMENT ON TABLE morning_briefs IS 'Deprecated. Canonical store is digests with kind morning.';
COMMENT ON TABLE health_briefs IS 'Deprecated. Canonical store is digests with kind health.';
COMMENT ON TABLE digests IS 'Typed briefing store. kind is agent, grok, morning, or health.';
