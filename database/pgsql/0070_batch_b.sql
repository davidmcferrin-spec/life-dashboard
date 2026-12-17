-- Pantry best-by dates, todo project and tags, and playlist id aliases.
-- An old local playlist id keeps resolving after a row is replaced.
-- The known pairs are recorded only when the new row is already here.
-- Later id changes are recorded the same way when a sync retires a row.

ALTER TABLE pantry_lots
    ADD COLUMN best_by DATE;

CREATE INDEX idx_pantry_lots_best_by
    ON pantry_lots (user_id, status, best_by)
    WHERE best_by IS NOT NULL;

ALTER TABLE user_todo_items
    ADD COLUMN project VARCHAR(120),
    ADD COLUMN tags TEXT[] NOT NULL DEFAULT '{}';

CREATE INDEX idx_user_todo_items_project
    ON user_todo_items (list_id, project)
    WHERE project IS NOT NULL;

CREATE INDEX idx_user_todo_items_tags
    ON user_todo_items USING GIN (tags);

CREATE TABLE spotify_playlist_aliases (
    user_id     BIGINT       NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    old_id      BIGINT       NOT NULL,
    playlist_id BIGINT       NOT NULL REFERENCES spotify_playlists(id) ON DELETE CASCADE,
    created_at  TIMESTAMP(0) NOT NULL DEFAULT (now() AT TIME ZONE 'UTC'),
    PRIMARY KEY (user_id, old_id)
);

CREATE INDEX idx_spotify_playlist_aliases_current
    ON spotify_playlist_aliases (playlist_id);

-- A retired local id waits here until the same Spotify playlist is stored again.
CREATE TABLE spotify_playlist_id_gaps (
    user_id    BIGINT       NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    old_id     BIGINT       NOT NULL,
    spotify_id VARCHAR(64)  NOT NULL,
    created_at TIMESTAMP(0) NOT NULL DEFAULT (now() AT TIME ZONE 'UTC'),
    PRIMARY KEY (user_id, old_id)
);

CREATE INDEX idx_spotify_playlist_id_gaps_remote
    ON spotify_playlist_id_gaps (user_id, spotify_id);

INSERT INTO spotify_playlist_aliases (user_id, old_id, playlist_id)
SELECT p.user_id, v.old_id, p.id
FROM (VALUES
    (1325::bigint, 1378::bigint),
    (1326, 1377),
    (1169, 1380),
    (1170, 1379),
    (52, 1382),
    (53, 1381)
) AS v(old_id, new_id)
JOIN spotify_playlists p ON p.id = v.new_id
ON CONFLICT (user_id, old_id) DO NOTHING;
