-- A season set on the playlist itself. NULL follows the season tags on its tracks,
-- and 'none' keeps the playlist out of every season. It stays on this dashboard.

ALTER TABLE spotify_playlists
    ADD COLUMN season TEXT;
