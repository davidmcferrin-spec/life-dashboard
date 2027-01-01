<?php

declare(strict_types=1);

namespace Dashboard\Spotify;

use Dashboard\DB\Database;
use Dashboard\Support\Clock;
use Dashboard\Support\NotFoundException;
use Dashboard\Support\ValidationException;

/** Local Spotify library, staged edits, prompts, and taste. Push happens in Python. */
final class SpotifyLibrary
{
    /** Stored on a playlist that belongs to no season, whatever its tracks say. */
    public const NO_SEASON = 'none';

    public function __construct(
        private readonly Database $db,
        private readonly ?Clock $clock = null,
    ) {}

    public function clock(): Clock
    {
        return $this->clock ?? Clock::fromConfig();
    }

    public function mixtape(): MixtapeLibrary
    {
        return new MixtapeLibrary($this->db);
    }

    public static function actorLabel(string $kind, ?string $tool): string
    {
        if ($kind !== 'ai') {
            return 'david';
        }
        return ($tool !== null && $tool !== '') ? 'ai' : 'mcp';
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function playlists(int $userId): array
    {
        $rows = $this->db->fetchAll(
            'SELECT p.id, p.spotify_id, p.name, p.description, p.is_public, p.collaborative, p.owner_id, p.owner_name,
                    p.snapshot_id, p.track_count, p.image_url, p.last_synced_at, p.local_dirty, p.managed_by_ai,
                    p.source_prompt_id, p.origin, p.is_owned, p.sync_error, p.source, p.dedupe_key,
                    (SELECT COUNT(*) FROM spotify_playlist_changes c
                      WHERE c.playlist_id = p.id AND c.status IN (\'pending\', \'failed\')) AS open_changes,
                    (SELECT COUNT(*) FROM spotify_playlist_tracks pt
                      WHERE pt.playlist_id = p.id AND pt.user_id = p.user_id) AS stored_tracks
             FROM spotify_playlists p
             WHERE p.user_id = ?
             ORDER BY p.name, p.id',
            [$userId]
        );
        return array_map($this->formatPlaylist(...), $rows);
    }

    /**
     * Season, mood, and energy gathered from tracks stored on each playlist.
     *
     * @return array{facets: array<string, array<string, mixed>>}
     */
    public function playlistFacets(int $userId): array
    {
        $rows = $this->db->fetchAll(
            'SELECT p.id, p.created_at, p.season AS own_season, m.energy, m.mood_tags, m.season_tags
             FROM spotify_playlists p
             LEFT JOIN spotify_playlist_tracks pt ON pt.playlist_id = p.id AND pt.user_id = p.user_id
             LEFT JOIN spotify_tracks t ON t.id = pt.track_id
             LEFT JOIN spotify_track_meta m ON m.user_id = p.user_id AND m.spotify_track_id = t.spotify_id
             WHERE p.user_id = ?
             ORDER BY p.id',
            [$userId]
        );
        $bags = [];
        foreach ($rows as $row) {
            $id = (string) $row['id'];
            if (!isset($bags[$id])) {
                $bags[$id] = [
                    'season_counts' => [],
                    'moods' => [],
                    'energies' => [],
                    'own' => $row['own_season'] === null ? null : (string) $row['own_season'],
                    'created_at' => (string) $row['created_at'],
                ];
            }
            if ($row['energy'] !== null && $row['energy'] !== '') {
                $bags[$id]['energies'][] = (int) $row['energy'];
            }
            foreach (self::jsonTags($row['season_tags'] ?? null) as $tag) {
                $bags[$id]['season_counts'][$tag] = ($bags[$id]['season_counts'][$tag] ?? 0) + 1;
            }
            foreach (self::jsonTags($row['mood_tags'] ?? null) as $tag) {
                $bags[$id]['moods'][$tag] = true;
            }
        }
        $facets = [];
        foreach ($bags as $id => $bag) {
            arsort($bag['season_counts']);
            $energies = $bag['energies'];
            $fromTracks = array_map('strval', array_keys($bag['season_counts']));
            $own = $bag['own'];
            $seasons = $own === null ? $fromTracks : ($own === self::NO_SEASON ? [] : [$own]);
            $facets[$id] = [
                'season' => $seasons[0] ?? null,
                'seasons' => $seasons,
                'own_season' => $own,
                'track_season' => $fromTracks[0] ?? null,
                'moods' => array_keys($bag['moods']),
                'energy_min' => $energies === [] ? null : min($energies),
                'energy_max' => $energies === [] ? null : max($energies),
                'created_at' => $bag['created_at'],
            ];
        }
        return ['facets' => $facets];
    }

    /**
     * Give a playlist its own season. Blank goes back to following its tracks, and
     * none keeps it out of every season. Spotify has no such field, so nothing is
     * staged, a followed playlist can have one too, and the tracks keep their tags.
     *
     * @return array{playlist_id: int, season: string|null, own_season: string|null}
     */
    public function setPlaylistSeason(int $userId, int $id, mixed $season): array
    {
        if (!is_string($season)) {
            throw ValidationException::withFields(['season' => 'Name one season, none, or leave it blank.']);
        }
        $id = $this->currentPlaylistId($userId, $id);
        $name = strtolower(trim($season));
        if ($name !== '' && $name !== self::NO_SEASON) {
            if (!in_array($name, array_column($this->mixtape()->seasons($userId)['seasons'], 'season'), true)) {
                throw ValidationException::withFields(['season' => 'Save that season window before assigning it.']);
            }
        }
        $this->db->execute(
            "UPDATE spotify_playlists SET season = ?, updated_at = (now() AT TIME ZONE 'UTC') WHERE id = ? AND user_id = ?",
            [$name === '' ? null : $name, $id, $userId]
        );
        $facet = $this->playlistFacets($userId)['facets'][(string) $id];

        return ['playlist_id' => $id, 'season' => $facet['season'], 'own_season' => $facet['own_season']];
    }

    /**
     * Local tracks Spotify has not been asked about in the last day.
     *
     * @return array{stale: int, ids: list<string>}
     */
    public function catalogStale(int $userId): array
    {
        $stale = (int) $this->db->fetchScalar(
            "SELECT COUNT(*) FROM spotify_tracks
             WHERE user_id = ? AND updated_at <= (now() AT TIME ZONE 'UTC') - interval '1 day'",
            [$userId]
        );
        $rows = $this->db->fetchAll(
            "SELECT spotify_id FROM spotify_tracks
             WHERE user_id = ? AND updated_at <= (now() AT TIME ZONE 'UTC') - interval '1 day'
             ORDER BY updated_at, id
             LIMIT 50",
            [$userId]
        );
        return [
            'stale' => $stale,
            'ids' => array_map(static fn (array $row): string => (string) $row['spotify_id'], $rows),
        ];
    }

    /**
     * Write catalog fields Spotify still returns. Does not invent energy, BPM, or mood.
     *
     * @param list<array<string, mixed>> $tracks
     * @return array{updated: int, missing: int, checked: int}
     */
    public function applyCatalog(int $userId, array $tracks): array
    {
        $updated = 0;
        $missing = 0;
        foreach ($tracks as $track) {
            if (!is_array($track)) {
                continue;
            }
            $id = (string) ($track['id'] ?? '');
            if (preg_match('/^[A-Za-z0-9]+$/', $id) !== 1) {
                continue;
            }
            $artists = $track['artists'] ?? [];
            if (!is_array($artists)) {
                $artists = [];
            }
            $changed = $this->db->execute(
                'UPDATE spotify_tracks
                 SET name = ?, artists = ?::jsonb, album = ?, duration_ms = ?, explicit = ?,
                     popularity = ?, image_url = ?, updated_at = (now() AT TIME ZONE \'UTC\')
                 WHERE user_id = ? AND spotify_id = ?',
                [
                    trim((string) ($track['name'] ?? '')) !== '' ? trim((string) $track['name']) : $id,
                    json_encode(array_values(array_map('strval', $artists)), JSON_THROW_ON_ERROR),
                    isset($track['album']) && $track['album'] !== null ? (string) $track['album'] : null,
                    max(0, (int) ($track['duration_ms'] ?? 0)),
                    !empty($track['explicit']) ? 1 : 0,
                    isset($track['popularity']) && is_numeric($track['popularity'])
                        ? max(0, min(100, (int) $track['popularity']))
                        : null,
                    isset($track['image_url']) && is_string($track['image_url']) && str_starts_with($track['image_url'], 'https://')
                        ? $track['image_url']
                        : null,
                    $userId,
                    $id,
                ]
            );
            if ($changed > 0) {
                $updated++;
            } else {
                $missing++;
            }
        }
        return ['updated' => $updated, 'missing' => $missing, 'checked' => $updated + $missing];
    }

    /**
     * @return array<string, mixed>
     */
    public function playlistBySpotifyId(int $userId, string $spotifyId): array
    {
        if (preg_match('/^[A-Za-z0-9]{1,64}$/', $spotifyId) !== 1) {
            throw ValidationException::withFields(['spotify_id' => 'Expected a Spotify playlist id.']);
        }
        $row = $this->db->fetchOne(
            'SELECT id FROM spotify_playlists WHERE user_id = ? AND spotify_id = ?',
            [$userId, $spotifyId]
        );
        if ($row === null) {
            throw new NotFoundException('Playlist not found.');
        }

        return $this->playlist($userId, (int) $row['id']);
    }

    public function resolvePlaylistId(int $userId, mixed $id): int
    {
        $raw = trim((string) $id);
        if ($raw === '') {
            throw ValidationException::withFields(['id' => 'Expected a playlist id.']);
        }
        // A Spotify playlist id is 22 base62 characters, and some of those are all digits.
        $spotifyShaped = preg_match('/^[A-Za-z0-9]{22}$/', $raw) === 1;
        if ($spotifyShaped) {
            $found = $this->spotifyPlaylistId($userId, $raw);
            if ($found !== null) {
                return $found;
            }
        }
        if (ctype_digit($raw) && (int) $raw > 0) {
            try {
                return $this->currentPlaylistId($userId, (int) $raw);
            } catch (NotFoundException $e) {
                if (!$spotifyShaped) {
                    throw $e;
                }
            }
        }
        if (preg_match('/^[A-Za-z0-9]{1,64}$/', $raw) === 1) {
            $found = $this->spotifyPlaylistId($userId, $raw);
            if ($found !== null) {
                return $found;
            }
        }
        throw new NotFoundException('Playlist not found.');
    }

    private function spotifyPlaylistId(int $userId, string $spotifyId): ?int
    {
        $found = $this->db->fetchScalar(
            'SELECT id FROM spotify_playlists WHERE user_id = ? AND spotify_id = ?',
            [$userId, $spotifyId]
        );
        return $found !== null ? (int) $found : null;
    }

    public function playlist(int $userId, int $id): array
    {
        $id = $this->currentPlaylistId($userId, $id);
        $row = $this->playlistRow($userId, $id);
        $tracks = $this->tracks($userId, $id);
        $changes = $this->changes($userId, $id);
        $marks = $this->ratingMarks($userId, $id);
        $preview = $this->mixtape()->annotate($userId, self::preview($tracks, $changes));
        return [
            'playlist' => $this->formatPlaylist($row),
            'tracks' => $this->withRatings($tracks, $marks),
            'changes' => $changes,
            'preview' => $this->withRatings($preview, $marks),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function tracks(int $userId, int $playlistId): array
    {
        $playlistId = $this->currentPlaylistId($userId, $playlistId);
        $rows = $this->db->fetchAll(
            'SELECT t.spotify_id, t.name, t.artists, t.album, t.duration_ms, t.explicit, t.image_url, pt.position, pt.added_at, pt.added_by
             FROM spotify_playlist_tracks pt
             JOIN spotify_tracks t ON t.id = pt.track_id
             WHERE pt.user_id = ? AND pt.playlist_id = ?
             ORDER BY pt.position, pt.id',
            [$userId, $playlistId]
        );
        return array_map(fn (array $row): array => $this->track($row, (int) $row['position']), $rows);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function changes(int $userId, int $playlistId, bool $openOnly = true): array
    {
        $playlistId = $this->currentPlaylistId($userId, $playlistId);
        $sql = 'SELECT id, op, payload, created_by, status, error, created_at
                FROM spotify_playlist_changes
                WHERE user_id = ? AND playlist_id = ?';
        if ($openOnly) {
            $sql .= " AND status IN ('pending', 'failed')";
        }
        $sql .= ' ORDER BY id';
        $rows = $this->db->fetchAll($sql, [$userId, $playlistId]);
        return array_map(function (array $row): array {
            $payload = json_decode((string) $row['payload'], true);
            return [
                'id' => (int) $row['id'],
                'op' => (string) $row['op'],
                'payload' => is_array($payload) ? $payload : [],
                'created_by' => (string) $row['created_by'],
                'status' => (string) $row['status'],
                'error' => $row['error'] !== null ? (string) $row['error'] : null,
                'created_at' => (string) $row['created_at'],
            ];
        }, $rows);
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    public function createPlaylist(int $userId, array $body, string $by): array
    {
        $dedupe = array_key_exists('dedupe_key', $body) ? self::dedupeKey($body['dedupe_key']) : null;
        if ($dedupe !== null) {
            $existing = $this->db->fetchOne(
                'SELECT id FROM spotify_playlists WHERE user_id = ? AND dedupe_key = ?',
                [$userId, $dedupe]
            );
            if ($existing !== null) {
                return $this->updatePlaylist($userId, (int) $existing['id'], $body, $by);
            }
        }
        $name = self::name($body['name'] ?? null);
        $description = self::description($body['description'] ?? '');
        // Spotify's create call defaults to public. Omitted public stays private.
        $public = self::requestedPublic($body) ? 1 : 0;
        $source = array_key_exists('source', $body) ? self::sourceLabel($body['source']) : null;
        $promptId = self::optionalId($body['source_prompt_id'] ?? null);
        $promptText = trim((string) ($body['prompt'] ?? ''));
        if ($promptText !== '') {
            $promptText = self::promptText($promptText);
        }
        $savePrompt = !array_key_exists('save_prompt', $body) || self::flag($body['save_prompt']) === 1;
        if (array_key_exists('skip_prompt', $body) && self::flag($body['skip_prompt']) === 1) {
            $savePrompt = false;
        }
        $schedule = array_key_exists('refresh_schedule', $body) ? self::schedule($body['refresh_schedule']) : null;
        if ($promptId !== null) {
            $this->prompt($userId, $promptId);
        }
        $ai = ($promptId !== null || $promptText !== '' || self::flag($body['ai'] ?? false) === 1) ? 1 : 0;
        $origin = $ai === 1 ? 'ai_created' : 'created';
        $id = (int) $this->db->transaction(function (Database $db) use ($userId, $name, $description, $public, $source, $dedupe, $promptId, $promptText, $schedule, $ai, $origin, $by, $savePrompt): int {
            if ($savePrompt && $promptText !== '' && $promptId === null) {
                $promptId = (int) $db->fetchScalar(
                    'INSERT INTO spotify_prompts (user_id, name, prompt, refresh_schedule, active)
                     VALUES (?, ?, ?, ?, 1) RETURNING id',
                    [$userId, mb_substr($name, 0, 120), $promptText, $schedule]
                );
            }
            $playlistId = (int) $db->fetchScalar(
                'INSERT INTO spotify_playlists
                    (user_id, name, description, is_public, local_dirty, managed_by_ai, source_prompt_id, origin, is_owned, source, dedupe_key)
                 VALUES (?, ?, ?, ?, 1, ?, ?, ?, 1, ?, ?) RETURNING id',
                [$userId, $name, $description, $public, $ai, $promptId, $origin, $source, $dedupe]
            );
            if ($promptId !== null) {
                $db->execute(
                    'UPDATE spotify_prompts SET target_playlist_id = ? WHERE user_id = ? AND id = ? AND target_playlist_id IS NULL',
                    [$playlistId, $userId, $promptId]
                );
            }
            $this->stage($db, $userId, $playlistId, 'create', [
                'name' => $name,
                'description' => $description,
                'public' => $public === 1,
            ], $by);
            return $playlistId;
        });
        $detail = $this->playlist($userId, $id);
        $detail['prompt_id'] = $detail['playlist']['source_prompt_id'];
        return $detail;
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    public function updatePlaylist(int $userId, int $id, array $body, string $by): array
    {
        $id = $this->currentPlaylistId($userId, $id);
        $row = $this->requireEditable($userId, $id);
        $payloadName = array_key_exists('name', $body) ? self::name($body['name']) : null;
        $payloadDesc = array_key_exists('description', $body) ? self::description($body['description']) : null;
        $payloadPublic = array_key_exists('public', $body) ? self::requestedPublic($body) : null;
        $source = array_key_exists('source', $body) ? self::sourceLabel($body['source']) : null;
        $dedupe = array_key_exists('dedupe_key', $body) ? self::dedupeKey($body['dedupe_key']) : null;
        $touchMeta = array_key_exists('source', $body) || array_key_exists('dedupe_key', $body);
        if ($payloadName === null && $payloadDesc === null && $payloadPublic === null && !$touchMeta) {
            throw ValidationException::withFields(['name' => 'Send a name, description, public flag, source, or dedupe_key.']);
        }
        if ($dedupe !== null) {
            $clash = $this->db->fetchOne(
                'SELECT id FROM spotify_playlists WHERE user_id = ? AND dedupe_key = ? AND id <> ?',
                [$userId, $dedupe, $id]
            );
            if ($clash !== null) {
                throw ValidationException::withFields(['dedupe_key' => 'Another playlist already uses that dedupe_key.']);
            }
        }
        $this->db->transaction(function (Database $db) use ($userId, $id, $row, $payloadName, $payloadDesc, $payloadPublic, $source, $dedupe, $body, $by): void {
            $draft = $row['spotify_id'] === null || $row['spotify_id'] === '';
            $revised = $draft && $this->reviseCreatePayload($db, $id, $payloadName, $payloadDesc, $payloadPublic);
            if (!$revised && ($payloadName !== null || $payloadPublic !== null)) {
                $payload = [];
                if ($payloadName !== null) {
                    $payload['name'] = $payloadName;
                }
                if ($payloadPublic !== null) {
                    $payload['public'] = $payloadPublic;
                }
                $this->stage($db, $userId, $id, 'rename', $payload, $by);
            }
            if (!$revised && $payloadDesc !== null) {
                $this->stage($db, $userId, $id, 'describe', ['description' => $payloadDesc], $by);
            }
            $dirty = ($payloadName !== null || $payloadDesc !== null || $payloadPublic !== null) ? 1 : 0;
            $db->execute(
                'UPDATE spotify_playlists SET
                    name = CASE WHEN ?::int = 1 THEN ?::text ELSE name END,
                    description = CASE WHEN ?::int = 1 THEN ?::text ELSE description END,
                    is_public = CASE WHEN ?::int = 1 THEN ?::int ELSE is_public END,
                    collaborative = CASE WHEN ?::int = 1 THEN 0 ELSE collaborative END,
                    source = CASE WHEN ?::int = 1 THEN ?::text ELSE source END,
                    dedupe_key = CASE WHEN ?::int = 1 THEN ?::text ELSE dedupe_key END,
                    local_dirty = CASE WHEN ?::int = 1 THEN 1 ELSE local_dirty END,
                    updated_at = (now() AT TIME ZONE \'UTC\')
                 WHERE id = ? AND user_id = ?',
                [
                    $payloadName !== null ? 1 : 0,
                    $payloadName ?? '',
                    $payloadDesc !== null ? 1 : 0,
                    $payloadDesc ?? '',
                    $payloadPublic !== null ? 1 : 0,
                    $payloadPublic ? 1 : 0,
                    ($payloadPublic !== null && !$payloadPublic) ? 1 : 0,
                    array_key_exists('source', $body) ? 1 : 0,
                    $source,
                    array_key_exists('dedupe_key', $body) ? 1 : 0,
                    $dedupe,
                    $dirty,
                    $id,
                    $userId,
                ]
            );
        });
        return $this->playlist($userId, $id);
    }

    /**
     * Stage a privacy change on one owned playlist. The caller pushes and checks Spotify.
     *
     * @return array<string, mixed>
     */
    public function setPrivacy(int $userId, int $id, bool $public, string $by): array
    {
        return $this->updatePlaylist($userId, $id, ['public' => $public], $by);
    }

    /**
     * @param list<string>|mixed $uris
     * @return array<string, mixed>
     */
    public function addTracks(int $userId, int $id, mixed $uris, mixed $position, string $by, array $meta = []): array
    {
        $id = $this->currentPlaylistId($userId, $id);
        $this->requireEditable($userId, $id);
        $list = self::uris($uris);
        $this->mixtape()->assertAllowed($userId, $id, $list, $this->clock());
        $payload = ['uris' => $list];
        if ($position !== null && $position !== '') {
            $payload['position'] = self::nonNegative($position, 'position');
        }
        if ($meta !== []) {
            $payload['tracks'] = $meta;
        }
        $this->stageAndDirty($userId, $id, 'add', $payload, $by);
        return $this->playlist($userId, $id);
    }

    /**
     * @return array<string, mixed>
     */
    public function removeTracks(int $userId, int $id, mixed $uris, string $by): array
    {
        $id = $this->currentPlaylistId($userId, $id);
        $this->requireEditable($userId, $id);
        $this->stageAndDirty($userId, $id, 'remove', ['uris' => self::uris($uris)], $by);
        return $this->playlist($userId, $id);
    }

    /**
     * Record a playlist-page rating. source is user.
     * With no playlist, as for a song from the player, only the rating and the list are kept.
     * Thumbs down is "not for my playlists": it joins the local do-not-use list.
     * Removal is staged, then the caller pushes, only when this account can edit the playlist.
     *
     * @param array{name?: mixed, artists?: mixed} $label
     * @return array<string, mixed>
     */
    public function rateTrack(int $userId, ?int $playlistId, mixed $uri, string $rating, string $by, array $label = []): array
    {
        $playlistId = $playlistId === null ? null : $this->currentPlaylistId($userId, $playlistId);
        $row = $playlistId === null ? null : $this->playlistRow($userId, $playlistId);
        if ($rating !== 'up' && $rating !== 'down') {
            throw ValidationException::withFields(['rating' => 'rating must be up or down.']);
        }
        if (!is_string($uri)) {
            throw ValidationException::withFields(['uri' => 'Track must be a spotify:track URI.']);
        }
        try {
            $trackUri = self::uris([$uri])[0];
        } catch (ValidationException) {
            throw ValidationException::withFields(['uri' => 'Track must be a spotify:track URI.']);
        }
        if (!in_array($by, ['david', 'mcp', 'ai'], true)) {
            $by = 'david';
        }
        $known = $this->trackLabel($userId, $trackUri, $label);
        return $this->db->transaction(function (Database $db) use ($userId, $playlistId, $trackUri, $rating, $by, $row, $known): array {
            $saved = $db->fetchOne(
                'INSERT INTO spotify_track_ratings (user_id, playlist_id, track_uri, rating, source)
                 VALUES (?, ?, ?, ?, \'user\')
                 RETURNING id, created_at',
                [$userId, $playlistId, $trackUri, $rating]
            );
            if ($saved === null) {
                throw new \RuntimeException('Rating was not stored.');
            }
            $removed = false;
            $shouldPush = false;
            $skipped = null;
            if ($rating === 'down') {
                $db->execute(
                    'INSERT INTO spotify_disliked_tracks (user_id, track_uri, name, artists, playlist_id, source)
                     VALUES (?, ?, ?, ?::jsonb, ?, \'user\')
                     ON CONFLICT (user_id, track_uri) DO UPDATE SET
                        name = COALESCE(NULLIF(EXCLUDED.name, \'\'), spotify_disliked_tracks.name),
                        artists = CASE WHEN EXCLUDED.artists = \'[]\'::jsonb THEN spotify_disliked_tracks.artists ELSE EXCLUDED.artists END,
                        playlist_id = EXCLUDED.playlist_id,
                        created_at = (now() AT TIME ZONE \'UTC\')',
                    [
                        $userId,
                        $trackUri,
                        $known['name'] !== '' ? $known['name'] : null,
                        json_encode($known['artists'], JSON_THROW_ON_ERROR),
                        $playlistId,
                    ]
                );
                // Followed and subscribed playlists are left alone. The dislike still sticks.
                if ($row === null) {
                    // It was not playing from a playlist kept here, so there is nothing to take it out of.
                    $skipped = null;
                } elseif (self::canEdit($row) && $this->previewHas($userId, $playlistId, $trackUri)) {
                    $this->stage($db, $userId, $playlistId, 'remove', ['uris' => [$trackUri]], $by);
                    $db->execute(
                        'UPDATE spotify_playlists SET local_dirty = 1, updated_at = (now() AT TIME ZONE \'UTC\') WHERE id = ? AND user_id = ?',
                        [$playlistId, $userId]
                    );
                    $removed = true;
                    $shouldPush = true;
                } elseif (!self::canEdit($row)) {
                    $skipped = self::readOnlyMessage($row);
                }
            } else {
                // A later thumbs up is the newer instruction. The rating log still has the down.
                $db->execute(
                    'DELETE FROM spotify_disliked_tracks WHERE user_id = ? AND track_uri = ?',
                    [$userId, $trackUri]
                );
            }
            return [
                'id' => (int) $saved['id'],
                'track_uri' => $trackUri,
                'playlist_id' => $playlistId,
                'rating' => $rating,
                'source' => 'user',
                'created_at' => (string) $saved['created_at'],
                'removed' => $removed,
                'should_push' => $shouldPush,
                'remove_skipped' => $skipped,
                'disliked' => $rating === 'down',
            ];
        });
    }

    /**
     * Liked Songs is opt-in. An explicit save_liked on the request wins over the setting.
     */
    public static function shouldSaveLiked(string $rating, ?bool $requested, bool $setting): bool
    {
        if ($rating !== 'up') {
            return false;
        }
        if ($requested !== null) {
            return $requested;
        }
        return $setting;
    }

    /**
     * The player's song with its newest thumb, and the playlist here that it plays from.
     *
     * @param array<string, mixed>|null $now
     * @return array<string, mixed>|null
     */
    public function withRating(int $userId, ?array $now): ?array
    {
        if ($now === null) {
            return null;
        }
        $uri = (string) ($now['uri'] ?? '');
        $rating = $uri === '' ? null : $this->db->fetchScalar(
            'SELECT rating FROM spotify_track_ratings WHERE user_id = ? AND track_uri = ? ORDER BY id DESC LIMIT 1',
            [$userId, $uri]
        );

        return ['rating' => is_string($rating) ? $rating : null, 'playlist_id' => $this->playlistOf($userId, $now['playlist_spotify_id'] ?? null)] + $now;
    }

    private function playlistOf(int $userId, mixed $spotifyId): ?int
    {
        $id = !is_string($spotifyId) || $spotifyId === '' ? null
            : $this->db->fetchScalar('SELECT id FROM spotify_playlists WHERE user_id = ? AND spotify_id = ? ORDER BY id LIMIT 1', [$userId, $spotifyId]);

        return is_numeric($id) ? (int) $id : null;
    }

    /**
     * @param array<string, mixed> $result
     */
    public static function ratingSummary(array $result): string
    {
        if (($result['rating'] ?? '') === 'up') {
            if (!empty($result['saved_liked'])) {
                return 'Thumbs up saved, and the track is in Liked Songs.';
            }
            if (!empty($result['like_error'])) {
                return 'Thumbs up saved. Liked Songs did not update: ' . $result['like_error'];
            }
            return 'Thumbs up saved.';
        }
        if (empty($result['removed'])) {
            $why = trim((string) ($result['remove_skipped'] ?? ''));
            if ($why !== '') {
                return 'Marked as not for your playlists. ' . $why;
            }
            return 'Marked as not for your playlists.';
        }
        $push = $result['push'] ?? null;
        if (is_array($push) && !empty($push['queued'])) {
            return 'Marked as not for your playlists. Removal is staged and the push is queued.';
        }
        if (is_array($push) && !empty($push['error'])) {
            return 'Marked as not for your playlists. Removal is staged.';
        }
        if (is_array($push)) {
            return 'Marked as not for your playlists and removed from this playlist.';
        }
        return 'Marked as not for your playlists. Removal is staged.';
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function ratings(int $userId, ?int $playlistId, ?string $rating, int $limit, ?string $since = null): array
    {
        if ($rating !== null && $rating !== 'up' && $rating !== 'down') {
            throw ValidationException::withFields(['rating' => 'rating must be up or down.']);
        }
        if ($playlistId !== null && $playlistId < 1) {
            throw ValidationException::withFields(['playlist_id' => 'Expected a playlist id.']);
        }
        $since = self::sinceStamp($since);
        $limit = max(1, min(500, $limit));
        $rows = $this->db->fetchAll(
            'SELECT r.id, r.track_uri, r.playlist_id, r.rating, r.source, r.created_at,
                    COALESCE(t.name, d.name) AS name,
                    COALESCE(t.artists, d.artists) AS artists,
                    CASE WHEN r.rating = \'down\' AND EXISTS (
                        SELECT 1 FROM spotify_playlist_changes c
                        WHERE c.user_id = r.user_id
                          AND c.playlist_id = r.playlist_id
                          AND c.op IN (\'add\', \'replace\')
                          AND c.status <> \'discarded\'
                          AND c.created_at >= r.created_at
                    ) THEN 1 ELSE 0 END AS has_replacement
             FROM spotify_track_ratings r
             LEFT JOIN spotify_tracks t
               ON t.user_id = r.user_id AND t.spotify_id = split_part(r.track_uri, \':\', 3)
             LEFT JOIN spotify_disliked_tracks d
               ON d.user_id = r.user_id AND d.track_uri = r.track_uri
             WHERE r.user_id = ?
               AND (?::bigint IS NULL OR r.playlist_id = ?::bigint)
               AND (?::text IS NULL OR r.rating = ?::text)
               AND (?::timestamp IS NULL OR r.created_at >= ?::timestamp)
             ORDER BY r.id DESC
             LIMIT ?',
            [$userId, $playlistId, $playlistId, $rating, $rating, $since, $since, $limit]
        );
        return array_map($this->ratingRow(...), $rows);
    }

    public static function sinceStamp(?string $since): ?string
    {
        if ($since === null || trim($since) === '') {
            return null;
        }
        $text = trim($since);
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $text) === 1) {
            return $text . ' 00:00:00';
        }
        // created_at is a UTC wall time. Z is already that clock. An offset is not.
        if (preg_match('/(?:Z|[+-]\d{2}:\d{2})$/', $text) === 1) {
            $iso = str_replace(' ', 'T', $text);
            if (str_ends_with($iso, 'Z')) {
                $iso = substr($iso, 0, -1) . '+00:00';
            }
            if (preg_match('/T\d{2}:\d{2}[+-]/', $iso) === 1) {
                $iso = preg_replace('/T(\d{2}:\d{2})([+-])/', 'T$1:00$2', $iso, 1) ?? $iso;
            }
            $instant = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:sP', $iso);
            if ($instant === false) {
                throw ValidationException::withFields(['since' => 'since must be a timestamp.']);
            }

            return $instant->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        }
        $text = str_replace('T', ' ', $text);
        if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', $text) === 1) {
            $text .= ':00';
        }
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $text);
        if ($parsed === false || $parsed->format('Y-m-d H:i:s') !== $text) {
            throw ValidationException::withFields(['since' => 'since must be a timestamp.']);
        }

        return $text;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function dislikedTracks(int $userId, ?int $limit = null): array
    {
        $cap = $limit === null ? 2000 : max(1, min(2000, $limit));
        $rows = $this->db->fetchAll(
            'SELECT id, track_uri, name, artists, playlist_id, source, created_at
             FROM spotify_disliked_tracks
             WHERE user_id = ?
             ORDER BY id DESC
             LIMIT ?',
            [$userId, $cap]
        );
        return array_map(function (array $row): array {
            return [
                'id' => (int) $row['id'],
                'track_uri' => (string) $row['track_uri'],
                'name' => $row['name'] !== null && $row['name'] !== '' ? (string) $row['name'] : null,
                'artists' => TasteProfile::artistNames($row['artists'] ?? []),
                'playlist_id' => $row['playlist_id'] !== null ? (int) $row['playlist_id'] : null,
                'source' => (string) $row['source'],
                'created_at' => (string) $row['created_at'],
            ];
        }, $rows);
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    public function reorderTracks(int $userId, int $id, array $body, string $by): array
    {
        $id = $this->currentPlaylistId($userId, $id);
        $this->requireEditable($userId, $id);
        $detail = $this->playlist($userId, $id);
        $base = array_map(static fn (array $track): string => (string) $track['uri'], $detail['preview']);
        $start = self::nonNegative($body['range_start'] ?? null, 'range_start');
        $before = self::nonNegative($body['insert_before'] ?? null, 'insert_before');
        $length = self::nonNegative($body['length'] ?? 1, 'length');
        if ($length < 1) {
            throw ValidationException::withFields(['length' => 'length must be at least 1.']);
        }
        if ($start + $length > count($base) || $before > count($base)) {
            throw ValidationException::withFields(['range_start' => 'That reorder is outside the playlist.']);
        }
        $this->stageAndDirty($userId, $id, 'reorder', [
            'range_start' => $start,
            'insert_before' => $before,
            'length' => $length,
            'base_uris' => $base,
        ], $by);
        return $this->playlist($userId, $id);
    }

    /**
     * @return array<string, mixed>
     */
    public function replaceTracks(int $userId, int $id, mixed $uris, string $by): array
    {
        $id = $this->currentPlaylistId($userId, $id);
        $this->requireEditable($userId, $id);
        $list = self::uris($uris, true);
        $this->mixtape()->assertAllowed($userId, $id, $list, $this->clock());
        $this->stageAndDirty($userId, $id, 'replace', ['uris' => $list], $by);
        return $this->playlist($userId, $id);
    }

    /**
     * A draft is removed now. An owned playlist on Spotify is staged until push.
     *
     * @return array<string, mixed>
     */
    public function deletePlaylist(int $userId, int $id, string $by): array
    {
        $id = $this->currentPlaylistId($userId, $id);
        $row = $this->playlistRow($userId, $id);
        $remote = $row['spotify_id'] !== null && (string) $row['spotify_id'] !== '';
        if ($remote && (int) $row['is_owned'] !== 1) {
            throw ValidationException::withFields(['playlist' => self::readOnlyMessage($row)]);
        }
        if (!$remote) {
            $this->db->execute(
                'UPDATE spotify_prompts SET target_playlist_id = NULL WHERE user_id = ? AND target_playlist_id = ?',
                [$userId, $id]
            );
            $this->db->execute('DELETE FROM spotify_playlists WHERE id = ? AND user_id = ?', [$id, $userId]);
            return ['deleted' => true, 'staged' => false, 'id' => $id];
        }
        $this->stageAndDirty($userId, $id, 'delete', [], $by);
        return [
            'deleted' => false,
            'staged' => true,
            'id' => $id,
            'playlist' => $this->playlist($userId, $id)['playlist'],
        ];
    }

    /**
     * @param list<array<string, mixed>> $tracks
     */
    public function rememberSaved(int $userId, array $tracks): void
    {
        foreach ($tracks as $track) {
            if (!is_array($track)) {
                continue;
            }
            $spotifyId = (string) ($track['id'] ?? '');
            if (preg_match('/^[A-Za-z0-9]+$/', $spotifyId) !== 1) {
                continue;
            }
            $name = trim((string) ($track['name'] ?? ''));
            if ($name === '') {
                $name = $spotifyId;
            }
            $trackId = (int) $this->db->fetchScalar(
                'INSERT INTO spotify_tracks
                    (user_id, spotify_id, name, artists, album, duration_ms, explicit, image_url)
                 VALUES (?, ?, ?, ?::jsonb, ?, ?, ?, ?)
                 ON CONFLICT (user_id, spotify_id) DO UPDATE SET
                    name = EXCLUDED.name,
                    artists = EXCLUDED.artists,
                    album = EXCLUDED.album,
                    duration_ms = EXCLUDED.duration_ms,
                    explicit = EXCLUDED.explicit,
                    image_url = EXCLUDED.image_url,
                    updated_at = (now() AT TIME ZONE \'UTC\')
                 RETURNING id',
                [
                    $userId,
                    $spotifyId,
                    $name,
                    json_encode(array_values(array_map('strval', is_array($track['artists'] ?? null) ? $track['artists'] : [])), JSON_THROW_ON_ERROR),
                    isset($track['album']) ? (string) $track['album'] : null,
                    (int) ($track['duration_ms'] ?? 0),
                    !empty($track['explicit']) ? 1 : 0,
                    isset($track['image_url']) ? (string) $track['image_url'] : null,
                ]
            );
            $this->db->execute(
                'INSERT INTO spotify_saved_tracks (user_id, track_id, added_at)
                 VALUES (?, ?, (now() AT TIME ZONE \'UTC\'))
                 ON CONFLICT (user_id, track_id) DO UPDATE SET added_at = EXCLUDED.added_at',
                [$userId, $trackId]
            );
        }
    }

    /**
     * @param list<string> $spotifyIds
     */
    public function forgetSaved(int $userId, array $spotifyIds): void
    {
        foreach ($spotifyIds as $spotifyId) {
            $this->db->execute(
                'DELETE FROM spotify_saved_tracks
                 WHERE user_id = ? AND track_id = (
                    SELECT id FROM spotify_tracks WHERE user_id = ? AND spotify_id = ?
                 )',
                [$userId, $userId, $spotifyId]
            );
        }
    }

    public function discard(int $userId, ?int $playlistId): int
    {
        if ($playlistId !== null) {
            $playlistId = $this->currentPlaylistId($userId, $playlistId);
        }
        $sql = "UPDATE spotify_playlist_changes SET status = 'discarded', updated_at = (now() AT TIME ZONE 'UTC')
                WHERE user_id = ? AND status IN ('pending', 'failed')";
        $params = [$userId];
        if ($playlistId !== null) {
            $sql .= ' AND playlist_id = ?';
            $params[] = $playlistId;
        }
        $count = $this->db->execute($sql, $params);
        $dirty = 'UPDATE spotify_playlists SET local_dirty = 0, updated_at = (now() AT TIME ZONE \'UTC\')
                  WHERE user_id = ? AND NOT EXISTS (
                    SELECT 1 FROM spotify_playlist_changes c
                    WHERE c.playlist_id = spotify_playlists.id AND c.status IN (\'pending\', \'failed\')
                  )';
        $dirtyParams = [$userId];
        if ($playlistId !== null) {
            $dirty .= ' AND id = ?';
            $dirtyParams[] = $playlistId;
        }
        $this->db->execute($dirty, $dirtyParams);
        return $count;
    }

    /**
     * Drop failed staged edits. Pending edits stay. A followed playlist is read-only.
     */
    public function clearFailed(int $userId, ?int $playlistId): int
    {
        if ($playlistId !== null) {
            $playlistId = $this->currentPlaylistId($userId, $playlistId);
            $this->requireEditable($userId, $playlistId);
        }
        $sql = "UPDATE spotify_playlist_changes SET status = 'discarded', updated_at = (now() AT TIME ZONE 'UTC')
                WHERE user_id = ? AND status = 'failed'";
        $params = [$userId];
        if ($playlistId !== null) {
            $sql .= ' AND playlist_id = ?';
            $params[] = $playlistId;
        } else {
            $sql .= ' AND playlist_id IN (
                SELECT id FROM spotify_playlists
                 WHERE user_id = ? AND (spotify_id IS NULL OR spotify_id = \'\' OR is_owned = 1)
            )';
            $params[] = $userId;
        }
        $count = $this->db->execute($sql, $params);
        $dirty = 'UPDATE spotify_playlists SET local_dirty = 0, updated_at = (now() AT TIME ZONE \'UTC\')
                  WHERE user_id = ? AND NOT EXISTS (
                    SELECT 1 FROM spotify_playlist_changes c
                    WHERE c.playlist_id = spotify_playlists.id AND c.status IN (\'pending\', \'failed\')
                  )';
        $dirtyParams = [$userId];
        if ($playlistId !== null) {
            $dirty .= ' AND id = ?';
            $dirtyParams[] = $playlistId;
        } else {
            $dirty .= ' AND (spotify_id IS NULL OR spotify_id = \'\' OR is_owned = 1)';
        }
        $this->db->execute($dirty, $dirtyParams);
        return $count;
    }

    /**
     * A stored track by local id, Spotify id, or spotify:track URI.
     *
     * @return array<string, mixed>
     */
    public function storedTrack(int $userId, string $id): array
    {
        $raw = trim($id);
        if (str_starts_with($raw, 'spotify:track:')) {
            $raw = substr($raw, strlen('spotify:track:'));
        }
        if ($raw === '' || preg_match('/^[A-Za-z0-9]+$/', $raw) !== 1) {
            throw ValidationException::withFields(['id' => 'Unknown Spotify track id.']);
        }
        $row = null;
        // A Spotify track id is 22 base62 characters, and some of those are all digits.
        $spotifyShaped = preg_match('/^[A-Za-z0-9]{22}$/', $raw) === 1;
        if ($spotifyShaped) {
            $row = $this->db->fetchOne(
                'SELECT id, spotify_id, name, artists, album, duration_ms, explicit, image_url
                 FROM spotify_tracks WHERE user_id = ? AND spotify_id = ?',
                [$userId, $raw]
            );
        }
        if ($row === null && ctype_digit($raw)) {
            $row = $this->db->fetchOne(
                'SELECT id, spotify_id, name, artists, album, duration_ms, explicit, image_url
                 FROM spotify_tracks WHERE user_id = ? AND id = ?',
                [$userId, (int) $raw]
            );
        }
        if ($row === null) {
            $row = $this->db->fetchOne(
                'SELECT id, spotify_id, name, artists, album, duration_ms, explicit, image_url
                 FROM spotify_tracks WHERE user_id = ? AND spotify_id = ?',
                [$userId, $raw]
            );
        }
        if ($row === null) {
            throw new NotFoundException('Track not found.');
        }
        $artists = json_decode((string) ($row['artists'] ?? '[]'), true);

        return [
            'id' => (int) $row['id'],
            'spotify_id' => (string) $row['spotify_id'],
            'uri' => 'spotify:track:' . $row['spotify_id'],
            'name' => (string) $row['name'],
            'artists' => is_array($artists) ? $artists : [],
            'album' => $row['album'] !== null ? (string) $row['album'] : null,
            'duration_ms' => (int) $row['duration_ms'],
            'explicit' => (int) $row['explicit'] === 1,
            'image_url' => $row['image_url'] !== null ? (string) $row['image_url'] : null,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function history(int $userId, ?string $from, ?string $to, int $limit, Clock $clock): array
    {
        $limit = max(1, min(200, $limit));
        $params = [$userId];
        $sql = 'SELECT h.played_at, h.context_uri, t.spotify_id, t.name, t.artists, t.album, t.duration_ms, t.explicit, t.image_url
                FROM spotify_play_history h
                JOIN spotify_tracks t ON t.id = h.track_id
                WHERE h.user_id = ?';
        if ($from !== null) {
            $sql .= ' AND h.played_at >= ?::timestamp';
            $params[] = $clock->utcString(new \DateTimeImmutable(Clock::normalizeDate($from) . ' 00:00:00', $clock->timezone()));
        }
        if ($to !== null) {
            $sql .= ' AND h.played_at < ?::timestamp';
            $end = new \DateTimeImmutable(Clock::normalizeDate($to) . ' 00:00:00', $clock->timezone());
            $params[] = $clock->utcString($end->modify('+1 day'));
        }
        $sql .= ' ORDER BY h.played_at DESC LIMIT ?::integer';
        $params[] = $limit;
        $rows = $this->db->fetchAll($sql, $params);
        return array_map(function (array $row): array {
            return [
                'played_at' => (string) $row['played_at'],
                'context_uri' => $row['context_uri'] !== null ? (string) $row['context_uri'] : null,
                'track' => $this->track($row, null),
            ];
        }, $rows);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function saved(int $userId, int $limit): array
    {
        $limit = max(1, min(200, $limit));
        $rows = $this->db->fetchAll(
            'SELECT s.added_at, t.spotify_id, t.name, t.artists, t.album, t.duration_ms, t.explicit, t.image_url
             FROM spotify_saved_tracks s
             JOIN spotify_tracks t ON t.id = s.track_id
             WHERE s.user_id = ?
             ORDER BY s.added_at DESC
             LIMIT ?::integer',
            [$userId, $limit]
        );
        return array_map(function (array $row): array {
            return [
                'added_at' => (string) $row['added_at'],
                'track' => $this->track($row, null),
            ];
        }, $rows);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function top(int $userId, ?string $kind, ?string $timeRange): array
    {
        $params = [$userId];
        $sql = 'SELECT kind, time_range, rank, spotify_id, name, payload, refreshed_at
                FROM spotify_top_items WHERE user_id = ?';
        if ($kind !== null) {
            if (!in_array($kind, ['artist', 'track'], true)) {
                throw ValidationException::withFields(['kind' => 'kind must be artist or track.']);
            }
            $sql .= ' AND kind = ?';
            $params[] = $kind;
        }
        if ($timeRange !== null) {
            if (!in_array($timeRange, ['short_term', 'medium_term', 'long_term'], true)) {
                throw ValidationException::withFields(['time_range' => 'time_range must be short_term, medium_term, or long_term.']);
            }
            $sql .= ' AND time_range = ?';
            $params[] = $timeRange;
        }
        $sql .= ' ORDER BY kind, time_range, rank';
        $rows = $this->db->fetchAll($sql, $params);
        return array_map(function (array $row): array {
            $payload = json_decode((string) $row['payload'], true);
            return [
                'kind' => (string) $row['kind'],
                'time_range' => (string) $row['time_range'],
                'rank' => (int) $row['rank'],
                'spotify_id' => (string) $row['spotify_id'],
                'name' => (string) $row['name'],
                'payload' => is_array($payload) ? $payload : [],
                'refreshed_at' => (string) $row['refreshed_at'],
            ];
        }, $rows);
    }

    /**
     * @return array<string, mixed>
     */
    public function taste(int $userId): array
    {
        $profile = $this->storedTaste($userId);
        $doNotUse = $this->dislikedTracks($userId);
        $profile['do_not_use'] = $doNotUse;
        $tracks = $profile['dislikes']['tracks'];
        foreach ($this->dislikedUris($userId) as $uri) {
            if (!in_array($uri, $tracks, true)) {
                $tracks[] = $uri;
            }
        }
        $profile['dislikes']['tracks'] = $tracks;
        return ['profile' => $profile];
    }

    /**
     * @return array<string, mixed>
     */
    private function storedTaste(int $userId): array
    {
        $raw = $this->db->fetchScalar('SELECT body FROM spotify_taste_profile WHERE user_id = ?', [$userId]);
        $body = is_string($raw) ? json_decode($raw, true) : [];
        return TasteProfile::normalize(is_array($body) ? $body : []);
    }

    /**
     * @param mixed $profile
     * @return array<string, mixed>
     */
    public function saveTaste(int $userId, mixed $profile, mixed $dislikes = null, bool $replaceDislikes = true): array
    {
        if (is_array($profile)) {
            unset($profile['do_not_use']);
            if (isset($profile['dislikes']) && is_array($profile['dislikes'])) {
                $profile['dislikes'] = $this->stripDoNotUse($userId, $profile['dislikes']);
            }
        }
        if (is_array($dislikes)) {
            $dislikes = $this->stripDoNotUse($userId, $dislikes);
        }
        if ($profile === null && $dislikes === null) {
            throw ValidationException::withFields(['profile' => 'profile must be an object or text.']);
        }
        // Stored JSON stays the freeform blocklist. Thumbs-down rows are merged on read.
        $existing = $this->storedTaste($userId);
        if ($profile === null) {
            $profile = $existing;
        }
        if (is_string($profile)) {
            $profile = ['text' => $profile];
        }
        if (!is_array($profile)) {
            throw ValidationException::withFields(['profile' => 'profile must be an object or text.']);
        }
        if ($dislikes !== null) {
            $profile['dislikes'] = TasteProfile::merge(
                is_array($existing['dislikes'] ?? null) ? $existing['dislikes'] : [],
                is_array($dislikes) ? $dislikes : [],
                $replaceDislikes
            );
        } elseif (!array_key_exists('dislikes', $profile)) {
            $profile['dislikes'] = $existing['dislikes'] ?? TasteProfile::dislikes([]);
        }
        $profile = TasteProfile::normalize($profile);
        $json = json_encode($profile, JSON_THROW_ON_ERROR);
        if (strlen($json) > 20000) {
            throw ValidationException::withFields(['profile' => 'Taste profile is too long.']);
        }
        $this->db->execute(
            'INSERT INTO spotify_taste_profile (user_id, body) VALUES (?, ?::jsonb)
             ON CONFLICT (user_id) DO UPDATE SET body = EXCLUDED.body, updated_at = (now() AT TIME ZONE \'UTC\')',
            [$userId, $json]
        );
        return $this->taste($userId);
    }

    /**
     * @param array<string, mixed> $dislikes
     * @return array<string, mixed>
     */
    public function saveDislikes(int $userId, array $dislikes, bool $replace): array
    {
        return $this->saveTaste($userId, null, $dislikes, $replace);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function prompts(int $userId): array
    {
        $rows = $this->db->fetchAll(
            'SELECT id, name, prompt, target_playlist_id, refresh_schedule, last_run_at, notes, active,
                    theme, arc, season_tags, allow_seasons
             FROM spotify_prompts WHERE user_id = ? ORDER BY name, id',
            [$userId]
        );
        return array_map($this->promptRow(...), $rows);
    }

    /**
     * @return array<string, mixed>
     */
    public function prompt(int $userId, int $id): array
    {
        $row = $this->db->fetchOne(
            'SELECT id, name, prompt, target_playlist_id, refresh_schedule, last_run_at, notes, active,
                    theme, arc, season_tags, allow_seasons
             FROM spotify_prompts WHERE user_id = ? AND id = ?',
            [$userId, $id]
        );
        if ($row === null) {
            throw new NotFoundException('Prompt not found.');
        }
        return $this->promptRow($row);
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    public function savePrompt(int $userId, ?int $id, array $body): array
    {
        $existing = $id === null ? null : $this->prompt($userId, $id);
        $name = array_key_exists('name', $body) ? self::promptName($body['name']) : (string) ($existing['name'] ?? '');
        $text = array_key_exists('prompt', $body) ? self::promptText($body['prompt']) : (string) ($existing['prompt'] ?? '');
        if ($name === '' || $text === '') {
            throw ValidationException::withFields(['prompt' => 'A prompt needs a name and text.']);
        }
        $target = array_key_exists('target_playlist_id', $body)
            ? self::optionalId($body['target_playlist_id'])
            : ($existing['target_playlist_id'] ?? null);
        if ($target !== null) {
            self::assertPromptTarget($this->playlistRow($userId, (int) $target));
        }
        $schedule = array_key_exists('refresh_schedule', $body)
            ? self::schedule($body['refresh_schedule'])
            : ($existing['refresh_schedule'] ?? null);
        $notes = array_key_exists('notes', $body) ? self::notes($body['notes']) : ($existing['notes'] ?? null);
        $active = array_key_exists('active', $body) ? self::flag($body['active']) : (int) ($existing['active'] ?? 1);
        $theme = array_key_exists('theme', $body) ? self::theme($body['theme']) : ($existing['theme'] ?? null);
        $arc = array_key_exists('arc', $body) ? self::arcJson($body['arc']) : json_encode($existing['arc'] ?? Mixtape::ARC);
        $seasonTags = array_key_exists('season_tags', $body)
            ? json_encode(Mixtape::tags($body['season_tags'], 'season_tags'))
            : json_encode($existing['season_tags'] ?? []);
        $allow = array_key_exists('allow_seasons', $body)
            ? json_encode(Mixtape::tags($body['allow_seasons'], 'allow_seasons'))
            : json_encode($existing['allow_seasons'] ?? []);
        if ($id === null) {
            $id = (int) $this->db->fetchScalar(
                'INSERT INTO spotify_prompts
                    (user_id, name, prompt, target_playlist_id, refresh_schedule, notes, active, theme, arc, season_tags, allow_seasons)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?::jsonb, ?::jsonb, ?::jsonb) RETURNING id',
                [$userId, $name, $text, $target, $schedule, $notes, $active, $theme, $arc, $seasonTags, $allow]
            );
        } else {
            $this->db->execute(
                'UPDATE spotify_prompts
                 SET name = ?, prompt = ?, target_playlist_id = ?, refresh_schedule = ?, notes = ?, active = ?,
                     theme = ?, arc = ?::jsonb, season_tags = ?::jsonb, allow_seasons = ?::jsonb,
                     updated_at = (now() AT TIME ZONE \'UTC\')
                 WHERE user_id = ? AND id = ?',
                [$name, $text, $target, $schedule, $notes, $active, $theme, $arc, $seasonTags, $allow, $userId, $id]
            );
        }
        return $this->prompt($userId, $id);
    }

    /**
     * @return array<string, mixed>
     */
    public function removePrompt(int $userId, int $id): array
    {
        $this->prompt($userId, $id);
        $this->db->execute('UPDATE spotify_playlists SET source_prompt_id = NULL WHERE user_id = ? AND source_prompt_id = ?', [$userId, $id]);
        $this->db->execute('DELETE FROM spotify_prompts WHERE user_id = ? AND id = ?', [$userId, $id]);
        return ['deleted' => true, 'id' => $id];
    }

    /**
     * @return array<string, mixed>
     */
    public function markPromptRun(int $userId, int $id): array
    {
        $this->prompt($userId, $id);
        $this->db->execute(
            'UPDATE spotify_prompts SET last_run_at = (now() AT TIME ZONE \'UTC\'), updated_at = (now() AT TIME ZONE \'UTC\')
             WHERE user_id = ? AND id = ?',
            [$userId, $id]
        );
        return $this->prompt($userId, $id);
    }

    /**
     * @return array<string, mixed>
     */
    public function card(int $userId, Clock $clock, ?array $now): array
    {
        $status = $this->db->fetchOne(
            'SELECT status, display_name FROM spotify_account WHERE user_id = ?',
            [$userId]
        );
        $connected = $status !== null && (string) $status['status'] === 'connected';
        $today = new \DateTimeImmutable($clock->today() . ' 00:00:00', $clock->timezone());
        $week = $today->modify('-6 days');
        $tomorrow = $today->modify('+1 day');
        return [
            'metric_ids' => [],
            'connected' => $connected,
            'display_name' => $status['display_name'] ?? null,
            'now' => $now,
            'minutes_today' => $this->minutes($userId, $clock->utcString($today), $clock->utcString($tomorrow)),
            'minutes_week' => $this->minutes($userId, $clock->utcString($week), $clock->utcString($tomorrow)),
            'top_artists' => $this->topArtists($userId, $clock->utcString($week), $clock->utcString($tomorrow)),
        ];
    }

    /**
     * @param list<array<string, mixed>> $tracks
     * @param list<array<string, mixed>> $changes
     * @return list<array<string, mixed>>
     */
    public static function preview(array $tracks, array $changes): array
    {
        $items = $tracks;
        foreach ($changes as $change) {
            if (($change['status'] ?? '') === 'discarded' || ($change['status'] ?? '') === 'pushed') {
                continue;
            }
            $payload = is_array($change['payload'] ?? null) ? $change['payload'] : [];
            $op = (string) ($change['op'] ?? '');
            if ($op === 'add') {
                $known = [];
                foreach ($payload['tracks'] ?? [] as $meta) {
                    if (is_array($meta) && isset($meta['uri'])) {
                        $known[(string) $meta['uri']] = $meta;
                    }
                }
                $insert = [];
                foreach ($payload['uris'] ?? [] as $uri) {
                    $meta = $known[(string) $uri] ?? ['uri' => $uri, 'name' => $uri];
                    $insert[] = self::previewTrack($meta);
                }
                $at = isset($payload['position']) ? (int) $payload['position'] : count($items);
                $at = max(0, min($at, count($items)));
                array_splice($items, $at, 0, $insert);
            } elseif ($op === 'remove') {
                $drop = array_fill_keys(array_map('strval', $payload['uris'] ?? []), true);
                $items = array_values(array_filter($items, static fn (array $track): bool => !isset($drop[(string) ($track['uri'] ?? '')])));
            } elseif ($op === 'replace') {
                $items = [];
                foreach ($payload['uris'] ?? [] as $uri) {
                    $items[] = self::previewTrack(['uri' => $uri, 'name' => $uri]);
                }
            } elseif ($op === 'reorder') {
                $start = (int) ($payload['range_start'] ?? 0);
                $length = (int) ($payload['length'] ?? 1);
                $before = (int) ($payload['insert_before'] ?? 0);
                if ($start < 0 || $length < 1 || $start + $length > count($items)) {
                    continue;
                }
                $moved = array_splice($items, $start, $length);
                if ($before > $start) {
                    $before -= $length;
                }
                $before = max(0, min($before, count($items)));
                array_splice($items, $before, 0, $moved);
            }
        }
        foreach ($items as $i => $track) {
            $items[$i]['position'] = $i;
        }
        return $items;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function formatPlaylist(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'spotify_id' => $row['spotify_id'] !== null ? (string) $row['spotify_id'] : null,
            'name' => (string) $row['name'],
            'description' => (string) ($row['description'] ?? ''),
            'public' => (int) ($row['is_public'] ?? 0) === 1,
            'collaborative' => (int) ($row['collaborative'] ?? 0) === 1,
            'owner_id' => $row['owner_id'] !== null ? (string) $row['owner_id'] : null,
            'owner_name' => $row['owner_name'] !== null ? (string) $row['owner_name'] : null,
            'snapshot_id' => $row['snapshot_id'] !== null ? (string) $row['snapshot_id'] : null,
            'track_count' => max((int) ($row['track_count'] ?? 0), (int) ($row['stored_tracks'] ?? 0)),
            'image_url' => $row['image_url'] !== null ? (string) $row['image_url'] : null,
            'last_synced_at' => $row['last_synced_at'] !== null ? (string) $row['last_synced_at'] : null,
            'local_dirty' => (int) ($row['local_dirty'] ?? 0) === 1,
            'managed_by_ai' => (int) ($row['managed_by_ai'] ?? 0) === 1,
            'source_prompt_id' => $row['source_prompt_id'] !== null ? (int) $row['source_prompt_id'] : null,
            'origin' => (string) ($row['origin'] ?? 'synced'),
            'source' => isset($row['source']) && $row['source'] !== null && $row['source'] !== '' ? (string) $row['source'] : null,
            'dedupe_key' => isset($row['dedupe_key']) && $row['dedupe_key'] !== null && $row['dedupe_key'] !== ''
                ? (string) $row['dedupe_key']
                : null,
            'is_owned' => self::canEdit($row),
            'sync_error' => isset($row['sync_error']) && $row['sync_error'] !== null && $row['sync_error'] !== ''
                ? (string) $row['sync_error']
                : null,
            'open_changes' => (int) ($row['open_changes'] ?? 0),
        ];
    }

    public function assertEditable(int $userId, int $id): void
    {
        $this->requireEditable($userId, $this->currentPlaylistId($userId, $id));
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function canEdit(array $row): bool
    {
        $remote = $row['spotify_id'] ?? null;
        if ($remote === null || $remote === '') {
            return true;
        }
        return (int) ($row['is_owned'] ?? 0) === 1;
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function readOnlyMessage(array $row): string
    {
        $owner = trim((string) ($row['owner_name'] ?? ''));
        if ($owner !== '') {
            return 'This playlist is read-only (owned by ' . $owner . '). Only playlists you own can be edited or pushed.';
        }
        return 'This playlist is read-only. Only playlists you own can be edited or pushed.';
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function assertPromptTarget(array $row): void
    {
        if ((string) ($row['origin'] ?? '') !== 'ai_created' || !self::canEdit($row)) {
            throw ValidationException::withFields([
                'target_playlist_id' => 'Prompts attach only to AI playlists created here.',
            ]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function requireEditable(int $userId, int $id): array
    {
        $row = $this->playlistRow($userId, $id);
        if (!self::canEdit($row)) {
            throw ValidationException::withFields(['playlist' => self::readOnlyMessage($row)]);
        }
        return $row;
    }

    /**
     * @return array<string, mixed>
     */
    private function playlistRow(int $userId, int $id): array
    {
        $id = $this->currentPlaylistId($userId, $id);
        $row = $this->db->fetchOne(
            'SELECT p.id, p.spotify_id, p.name, p.description, p.is_public, p.collaborative, p.owner_id, p.owner_name,
                    p.snapshot_id, p.track_count, p.image_url, p.last_synced_at, p.local_dirty, p.managed_by_ai, p.source_prompt_id,
                    p.origin, p.is_owned, p.sync_error, p.source, p.dedupe_key,
                    (SELECT COUNT(*) FROM spotify_playlist_changes c
                      WHERE c.playlist_id = p.id AND c.status IN (\'pending\', \'failed\')) AS open_changes,
                    (SELECT COUNT(*) FROM spotify_playlist_tracks pt
                      WHERE pt.playlist_id = p.id AND pt.user_id = p.user_id) AS stored_tracks
             FROM spotify_playlists p WHERE p.user_id = ? AND p.id = ?',
            [$userId, $id]
        );
        if ($row === null) {
            throw new NotFoundException('Playlist not found.');
        }
        return $row;
    }

    /**
     * A live row wins. Otherwise follow old local ids recorded when a sync replaced the row.
     */
    private function currentPlaylistId(int $userId, int $id): int
    {
        $seen = [];
        $current = $id;
        for ($hop = 0; $hop < 8; $hop++) {
            if (isset($seen[$current])) {
                throw new NotFoundException('Playlist not found.');
            }
            $seen[$current] = true;
            $live = $this->db->fetchOne(
                'SELECT id FROM spotify_playlists WHERE user_id = ? AND id = ?',
                [$userId, $current]
            );
            if ($live !== null) {
                return (int) $live['id'];
            }
            $alias = $this->db->fetchOne(
                'SELECT playlist_id FROM spotify_playlist_aliases WHERE user_id = ? AND old_id = ?',
                [$userId, $current]
            );
            if ($alias === null) {
                throw new NotFoundException('Playlist not found.');
            }
            $current = (int) $alias['playlist_id'];
        }
        throw new NotFoundException('Playlist not found.');
    }

    /**
     * @return array<string, string>
     */
    private function ratingMarks(int $userId, int $playlistId): array
    {
        $rows = $this->db->fetchAll(
            'SELECT DISTINCT ON (track_uri) track_uri, rating
             FROM spotify_track_ratings
             WHERE user_id = ? AND playlist_id = ?
             ORDER BY track_uri, id DESC',
            [$userId, $playlistId]
        );
        $out = [];
        foreach ($rows as $row) {
            $out[(string) $row['track_uri']] = (string) $row['rating'];
        }
        return $out;
    }

    /**
     * @param list<array<string, mixed>> $tracks
     * @param array<string, string> $marks
     * @return list<array<string, mixed>>
     */
    private function withRatings(array $tracks, array $marks): array
    {
        foreach ($tracks as $i => $track) {
            $uri = (string) ($track['uri'] ?? '');
            $tracks[$i]['rating'] = $marks[$uri] ?? null;
        }
        return $tracks;
    }

    private function previewHas(int $userId, int $playlistId, string $uri): bool
    {
        $preview = self::preview($this->tracks($userId, $playlistId), $this->changes($userId, $playlistId));
        foreach ($preview as $track) {
            if ((string) ($track['uri'] ?? '') === $uri) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param array{name?: mixed, artists?: mixed} $label
     * @return array{name: string, artists: list<string>}
     */
    private function trackLabel(int $userId, string $uri, array $label): array
    {
        $id = substr($uri, 14);
        $row = $this->db->fetchOne(
            'SELECT name, artists FROM spotify_tracks WHERE user_id = ? AND spotify_id = ?',
            [$userId, $id]
        );
        if ($row !== null) {
            return [
                'name' => (string) $row['name'],
                'artists' => $this->cleanArtists($row['artists'] ?? []),
            ];
        }
        $name = trim((string) ($label['name'] ?? ''));
        if (strlen($name) > 200) {
            $name = mb_substr($name, 0, 200);
        }
        return [
            'name' => $name,
            'artists' => $this->cleanArtists($label['artists'] ?? []),
        ];
    }

    /**
     * @return list<string>
     */
    private function cleanArtists(mixed $artists): array
    {
        $out = [];
        foreach (TasteProfile::artistNames($artists) as $name) {
            $name = trim($name);
            if ($name === '' || strlen($name) > 120) {
                continue;
            }
            $out[] = $name;
            if (count($out) >= 8) {
                break;
            }
        }
        return $out;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function ratingRow(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'track_uri' => (string) $row['track_uri'],
            'playlist_id' => $row['playlist_id'] !== null ? (int) $row['playlist_id'] : null,
            'rating' => (string) $row['rating'],
            'source' => (string) $row['source'],
            'created_at' => (string) $row['created_at'],
            'name' => $row['name'] !== null && $row['name'] !== '' ? (string) $row['name'] : null,
            'artists' => TasteProfile::artistNames($row['artists'] ?? []),
            'has_replacement' => (string) $row['rating'] === 'down' && (int) ($row['has_replacement'] ?? 0) === 1,
        ];
    }

    /**
     * @return list<string>
     */
    private function dislikedUris(int $userId): array
    {
        $rows = $this->db->fetchAll(
            'SELECT track_uri FROM spotify_disliked_tracks WHERE user_id = ? ORDER BY id',
            [$userId]
        );
        return array_map(static fn (array $row): string => (string) $row['track_uri'], $rows);
    }

    /**
     * @param array<string, mixed> $dislikes
     * @return array<string, mixed>
     */
    private function stripDoNotUse(int $userId, array $dislikes): array
    {
        if (!isset($dislikes['tracks']) || !is_array($dislikes['tracks'])) {
            return $dislikes;
        }
        $skip = array_fill_keys($this->dislikedUris($userId), true);
        if ($skip === []) {
            return $dislikes;
        }
        $kept = [];
        foreach ($dislikes['tracks'] as $uri) {
            $text = trim((string) $uri);
            if (preg_match('/^[A-Za-z0-9]+$/', $text) === 1) {
                $text = 'spotify:track:' . $text;
            }
            if (!isset($skip[$text])) {
                $kept[] = $uri;
            }
        }
        $dislikes['tracks'] = $kept;
        return $dislikes;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function track(array $row, ?int $position): array
    {
        $artists = json_decode((string) ($row['artists'] ?? '[]'), true);
        $names = [];
        if (is_array($artists)) {
            foreach ($artists as $artist) {
                if (is_array($artist) && isset($artist['name'])) {
                    $names[] = (string) $artist['name'];
                } elseif (is_string($artist)) {
                    $names[] = $artist;
                }
            }
        }
        $spotifyId = (string) ($row['spotify_id'] ?? '');
        return [
            'id' => $spotifyId,
            'uri' => 'spotify:track:' . $spotifyId,
            'name' => (string) ($row['name'] ?? ''),
            'artists' => $names,
            'album' => $row['album'] !== null ? (string) $row['album'] : null,
            'duration_ms' => (int) ($row['duration_ms'] ?? 0),
            'explicit' => (int) ($row['explicit'] ?? 0) === 1,
            'image_url' => isset($row['image_url']) && $row['image_url'] !== null ? (string) $row['image_url'] : null,
            'position' => $position,
        ];
    }

    /**
     * @param array<string, mixed> $meta
     * @return array<string, mixed>
     */
    private static function previewTrack(array $meta): array
    {
        $uri = (string) ($meta['uri'] ?? '');
        $artists = $meta['artists'] ?? [];
        if (!is_array($artists)) {
            $artists = [];
        }
        return [
            'id' => str_starts_with($uri, 'spotify:track:') ? substr($uri, 14) : '',
            'uri' => $uri,
            'name' => (string) ($meta['name'] ?? $uri),
            'artists' => array_values(array_map('strval', $artists)),
            'album' => isset($meta['album']) ? (string) $meta['album'] : null,
            'duration_ms' => (int) ($meta['duration_ms'] ?? 0),
            'explicit' => !empty($meta['explicit']),
            'image_url' => isset($meta['image_url']) ? (string) $meta['image_url'] : null,
            'position' => null,
            'pending' => true,
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function promptRow(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'name' => (string) $row['name'],
            'prompt' => (string) $row['prompt'],
            'target_playlist_id' => $row['target_playlist_id'] !== null ? (int) $row['target_playlist_id'] : null,
            'refresh_schedule' => $row['refresh_schedule'] !== null ? (string) $row['refresh_schedule'] : null,
            'last_run_at' => $row['last_run_at'] !== null ? (string) $row['last_run_at'] : null,
            'notes' => $row['notes'] !== null ? (string) $row['notes'] : null,
            'active' => (int) $row['active'] === 1,
            'theme' => isset($row['theme']) && $row['theme'] !== null ? (string) $row['theme'] : null,
            'arc' => self::arcValue($row['arc'] ?? null),
            'season_tags' => self::tagValue($row['season_tags'] ?? null),
            'allow_seasons' => self::tagValue($row['allow_seasons'] ?? null),
        ];
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function stageAndDirty(int $userId, int $playlistId, string $op, array $payload, string $by): void
    {
        $this->db->transaction(function (Database $db) use ($userId, $playlistId, $op, $payload, $by): void {
            $this->stage($db, $userId, $playlistId, $op, $payload, $by);
            $db->execute(
                'UPDATE spotify_playlists SET local_dirty = 1, updated_at = (now() AT TIME ZONE \'UTC\') WHERE id = ? AND user_id = ?',
                [$playlistId, $userId]
            );
        });
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function reviseCreatePayload(Database $db, int $playlistId, ?string $name, ?string $description, ?bool $public): bool
    {
        $row = $db->fetchOne(
            "SELECT id, payload FROM spotify_playlist_changes
             WHERE playlist_id = ? AND op = 'create' AND status IN ('pending', 'failed')
             ORDER BY id LIMIT 1",
            [$playlistId]
        );
        if ($row === null) {
            return false;
        }
        $payload = json_decode((string) $row['payload'], true);
        if (!is_array($payload)) {
            $payload = [];
        }
        if ($name !== null) {
            $payload['name'] = $name;
        }
        if ($description !== null) {
            $payload['description'] = $description;
        }
        if ($public !== null) {
            $payload['public'] = $public;
        }
        $db->execute(
            'UPDATE spotify_playlist_changes
             SET payload = ?::jsonb, updated_at = (now() AT TIME ZONE \'UTC\')
             WHERE id = ?',
            [json_encode($payload, JSON_THROW_ON_ERROR), (int) $row['id']]
        );
        return true;
    }

    private function stage(Database $db, int $userId, int $playlistId, string $op, array $payload, string $by): void
    {
        $db->execute(
            'INSERT INTO spotify_playlist_changes (user_id, playlist_id, op, payload, created_by)
             VALUES (?, ?, ?, ?::jsonb, ?)',
            [$userId, $playlistId, $op, json_encode($payload, JSON_THROW_ON_ERROR), $by]
        );
    }

    private function minutes(int $userId, string $from, string $to): int
    {
        $ms = (int) $this->db->fetchScalar(
            'SELECT COALESCE(SUM(t.duration_ms), 0)
             FROM spotify_play_history h
             JOIN spotify_tracks t ON t.id = h.track_id
             WHERE h.user_id = ? AND h.played_at >= ?::timestamp AND h.played_at < ?::timestamp',
            [$userId, $from, $to]
        );
        return (int) floor($ms / 60000);
    }

    /**
     * @return list<array{name: string, plays: int}>
     */
    private function topArtists(int $userId, string $from, string $to): array
    {
        $rows = $this->db->fetchAll(
            'SELECT t.artists
             FROM spotify_play_history h
             JOIN spotify_tracks t ON t.id = h.track_id
             WHERE h.user_id = ? AND h.played_at >= ?::timestamp AND h.played_at < ?::timestamp',
            [$userId, $from, $to]
        );
        $counts = [];
        foreach ($rows as $row) {
            $artists = json_decode((string) $row['artists'], true);
            if (!is_array($artists)) {
                continue;
            }
            $seen = [];
            foreach ($artists as $artist) {
                $name = is_array($artist) ? (string) ($artist['name'] ?? '') : (string) $artist;
                if ($name === '' || isset($seen[$name])) {
                    continue;
                }
                $seen[$name] = true;
                $counts[$name] = ($counts[$name] ?? 0) + 1;
            }
        }
        arsort($counts);
        $out = [];
        foreach (array_slice($counts, 0, 5, true) as $name => $plays) {
            $out[] = ['name' => (string) $name, 'plays' => $plays];
        }
        return $out;
    }

    private static function name(mixed $value): string
    {
        $name = trim((string) $value);
        if ($name === '' || strlen($name) > 100) {
            throw ValidationException::withFields(['name' => 'Playlist name must be 1 to 100 characters.']);
        }
        return $name;
    }

    private static function description(mixed $value): string
    {
        $text = trim((string) $value);
        if (strlen($text) > 300) {
            throw ValidationException::withFields(['description' => 'Description must be 300 characters or fewer.']);
        }
        return $text;
    }

    public static function requestedPublic(array $body): bool
    {
        if (!array_key_exists('public', $body) || $body['public'] === null || $body['public'] === '') {
            return false;
        }
        return self::flag($body['public']) === 1;
    }

    private static function sourceLabel(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $text = trim((string) $value);
        if ($text === '') {
            return null;
        }
        if (strlen($text) > 64) {
            throw ValidationException::withFields(['source' => 'Source must be 64 characters or fewer.']);
        }
        return $text;
    }

    private static function dedupeKey(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $text = trim((string) $value);
        if ($text === '') {
            return null;
        }
        if (strlen($text) > 160) {
            throw ValidationException::withFields(['dedupe_key' => 'dedupe_key must be 160 characters or fewer.']);
        }
        return $text;
    }

    private static function flag(mixed $value): int
    {
        if ($value === true || $value === 1 || $value === '1' || $value === 'true') {
            return 1;
        }
        return 0;
    }

    private static function optionalId(mixed $value): ?int
    {
        if ($value === null || $value === '' || $value === 0 || $value === '0') {
            return null;
        }
        if (!is_numeric($value) || (int) $value < 1) {
            throw ValidationException::withFields(['id' => 'Expected an id.']);
        }
        return (int) $value;
    }

    /**
     * @return list<string>
     */
    public static function uris(mixed $value, bool $allowEmpty = false): array
    {
        if (!is_array($value)) {
            throw ValidationException::withFields(['uris' => 'uris must be a list of spotify:track URIs.']);
        }
        $out = [];
        foreach ($value as $uri) {
            $uri = trim((string) $uri);
            if (preg_match('/^spotify:track:[A-Za-z0-9]+$/', $uri) !== 1) {
                throw ValidationException::withFields(['uris' => 'Each track must be a spotify:track URI.']);
            }
            $out[] = $uri;
        }
        if (!$allowEmpty && $out === []) {
            throw ValidationException::withFields(['uris' => 'Add at least one track.']);
        }
        if (count($out) > 500) {
            throw ValidationException::withFields(['uris' => 'At most 500 tracks in one change.']);
        }
        return $out;
    }

    private static function nonNegative(mixed $value, string $field): int
    {
        if (!is_numeric($value) || (int) $value < 0 || (string) (int) $value !== (string) (int) $value) {
            if (is_int($value) && $value >= 0) {
                return $value;
            }
            if (is_numeric($value) && (int) $value >= 0) {
                return (int) $value;
            }
            throw ValidationException::withFields([$field => $field . ' must be zero or greater.']);
        }
        return (int) $value;
    }

    private static function promptName(mixed $value): string
    {
        $name = trim((string) $value);
        if ($name === '' || strlen($name) > 120) {
            throw ValidationException::withFields(['name' => 'Prompt name must be 1 to 120 characters.']);
        }
        return $name;
    }

    private static function promptText(mixed $value): string
    {
        $text = trim((string) $value);
        if ($text === '' || strlen($text) > 8000) {
            throw ValidationException::withFields(['prompt' => 'Prompt text must be 1 to 8000 characters.']);
        }
        return $text;
    }

    private static function schedule(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        $text = trim((string) $value);
        if (strlen($text) > 32) {
            throw ValidationException::withFields(['refresh_schedule' => 'Schedule must be 32 characters or fewer.']);
        }
        return $text;
    }

    private static function notes(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $text = trim((string) $value);
        if (strlen($text) > 2000) {
            throw ValidationException::withFields(['notes' => 'Notes must be 2000 characters or fewer.']);
        }
        return $text === '' ? null : $text;
    }

    private static function theme(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $text = trim((string) $value);
        if (mb_strlen($text) > 500) {
            throw ValidationException::withFields(['theme' => 'Theme must be 500 characters or fewer.']);
        }
        return $text === '' ? null : $text;
    }

    private static function arcJson(mixed $value): string
    {
        if ($value === null || $value === '') {
            return json_encode(Mixtape::ARC, JSON_THROW_ON_ERROR);
        }
        if (is_string($value)) {
            $decoded = json_decode($value, true);
            $value = is_array($decoded) ? $decoded : [];
        }
        if (!is_array($value)) {
            throw ValidationException::withFields(['arc' => 'Arc must list an energy for each section.']);
        }
        return json_encode(Mixtape::arc($value), JSON_THROW_ON_ERROR);
    }

    /**
     * @return array<string, int>
     */
    private static function arcValue(mixed $value): array
    {
        if (is_array($value)) {
            return Mixtape::arc($value);
        }
        $decoded = json_decode((string) $value, true);
        return Mixtape::arc(is_array($decoded) ? $decoded : []);
    }

    /**
     * @return list<string>
     */
    private static function jsonTags(mixed $value): array
    {
        if (is_array($value)) {
            $decoded = $value;
        } else {
            $decoded = json_decode((string) $value, true);
        }
        if (!is_array($decoded)) {
            return [];
        }
        $tags = [];
        foreach ($decoded as $tag) {
            $text = trim((string) $tag);
            if ($text !== '') {
                $tags[] = $text;
            }
        }
        return $tags;
    }

    private static function tagValue(mixed $value): array
    {
        if (is_array($value)) {
            return array_values(array_map('strval', $value));
        }
        $decoded = json_decode((string) $value, true);
        return is_array($decoded) ? array_values(array_map('strval', $decoded)) : [];
    }
}
