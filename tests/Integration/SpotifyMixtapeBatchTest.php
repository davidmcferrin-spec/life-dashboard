<?php

declare(strict_types=1);

namespace Dashboard\Tests\Integration;

use Dashboard\Alerts\AlertReadings;
use Dashboard\Search\SearchIndex;
use Dashboard\Spotify\SpotifyLibrary;
use Dashboard\Support\ValidationException;
use Dashboard\WakeHub\WakeHubService;

final class SpotifyMixtapeBatchTest extends PgsqlTestCase
{
    private SpotifyLibrary $library;

    private int $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->migrate();
        $this->db->execute("INSERT INTO users (username, email, password_hash) VALUES ('david', 'd@x', 'h')");
        $this->user = (int) $this->db->lastInsertId();
        $this->library = new SpotifyLibrary($this->db);
    }

    public function testBuilderDraftPersistsAndLocksCanBeRead(): void
    {
        $saved = $this->library->mixtape()->saveDraft($this->user, [
            'name' => 'Road',
            'theme' => 'Road',
            'uris' => ['spotify:track:abc'],
            'plan' => ['order' => [['uri' => 'spotify:track:abc']], 'order_signal' => 'neutral'],
        ]);
        $listed = $this->library->mixtape()->drafts($this->user);
        self::assertSame($saved['id'], $listed['drafts'][0]['id']);
        self::assertSame(['spotify:track:abc'], $listed['drafts'][0]['uris']);
        self::assertSame(['locks' => []], $this->library->mixtape()->locks($this->user));
    }

    public function testFailedPrivacyChangeCanBeClearedWithoutDroppingAPendingEdit(): void
    {
        $id = (int) $this->db->fetchScalar(
            "INSERT INTO spotify_playlists (user_id, spotify_id, name, is_public, is_owned, origin)
             VALUES (?, 'minepl', 'Mine', 0, 1, 'created') RETURNING id",
            [$this->user]
        );
        $this->db->execute(
            "INSERT INTO spotify_playlist_changes (user_id, playlist_id, op, payload, created_by, status, error)
             VALUES (?, ?, 'rename', '{\"public\":false}'::jsonb, 'mcp', 'failed', 'still public')",
            [$this->user, $id]
        );
        $this->db->execute(
            "INSERT INTO spotify_playlist_changes (user_id, playlist_id, op, payload, created_by, status)
             VALUES (?, ?, 'add', '{\"uris\":[\"spotify:track:abc\"]}'::jsonb, 'mcp', 'pending')",
            [$this->user, $id]
        );
        self::assertSame(1, $this->library->clearFailed($this->user, $id));
        $open = $this->library->changes($this->user, $id);
        self::assertCount(1, $open);
        self::assertSame('pending', $open[0]['status']);
    }

    public function testTrackCountUsesStoredTracksWhenTheColumnIsZero(): void
    {
        $playlist = (int) $this->db->fetchScalar(
            "INSERT INTO spotify_playlists (user_id, spotify_id, name, track_count, is_owned, origin)
             VALUES (?, 'countpl', 'Counted', 0, 1, 'synced') RETURNING id",
            [$this->user]
        );
        for ($i = 1; $i <= 30; $i++) {
            $track = (int) $this->db->fetchScalar(
                'INSERT INTO spotify_tracks (user_id, spotify_id, name, artists) VALUES (?, ?, ?, ?::jsonb) RETURNING id',
                [$this->user, 'trk' . $i, 'Song ' . $i, '[]']
            );
            $this->db->execute(
                'INSERT INTO spotify_playlist_tracks (user_id, playlist_id, track_id, position) VALUES (?, ?, ?, ?)',
                [$this->user, $playlist, $track, $i - 1]
            );
        }
        $listed = $this->library->playlists($this->user);
        self::assertSame(30, $listed[0]['track_count']);
        self::assertSame(30, $this->library->playlist($this->user, $playlist)['playlist']['track_count']);
    }

    public function testOldLocalIdAndSpotifyIdResolveToTheSamePlaylist(): void
    {
        $id = (int) $this->db->fetchScalar(
            "INSERT INTO spotify_playlists (user_id, spotify_id, name, is_owned, origin)
             VALUES (?, 'vintageid', 'Vintage', 1, 'synced') RETURNING id",
            [$this->user]
        );
        $this->db->execute(
            'INSERT INTO spotify_playlist_aliases (user_id, old_id, playlist_id) VALUES (?, 1378, ?)',
            [$this->user, $id]
        );
        self::assertSame($id, $this->library->resolvePlaylistId($this->user, 1378));
        self::assertSame($id, $this->library->resolvePlaylistId($this->user, 'vintageid'));
        self::assertSame($id, $this->library->playlist($this->user, 1378)['playlist']['id']);
    }

    public function testCreateCanSkipTheAutomaticPromptAndOtherwiseReturnsItsId(): void
    {
        $skipped = $this->library->createPlaylist($this->user, [
            'name' => 'Skip',
            'prompt' => 'Do not save this.',
            'skip_prompt' => true,
        ], 'mcp');
        self::assertNull($skipped['prompt_id']);
        self::assertSame([], $this->library->prompts($this->user));

        $saved = $this->library->createPlaylist($this->user, [
            'name' => 'Keep',
            'prompt' => 'Save this.',
        ], 'mcp');
        self::assertNotNull($saved['prompt_id']);
        self::assertSame($saved['prompt_id'], $saved['playlist']['source_prompt_id']);
    }

    public function testStoredTrackLookupAcceptsLocalAndSpotifyIds(): void
    {
        $local = (int) $this->db->fetchScalar(
            "INSERT INTO spotify_tracks (user_id, spotify_id, name, artists) VALUES (?, 'spottrack', 'Song', '[]'::jsonb) RETURNING id",
            [$this->user]
        );
        self::assertSame('spottrack', $this->library->storedTrack($this->user, (string) $local)['spotify_id']);
        self::assertSame($local, $this->library->storedTrack($this->user, 'spottrack')['id']);
        self::assertSame($local, $this->library->storedTrack($this->user, 'spotify:track:spottrack')['id']);
    }

    public function testFollowedPlaylistStaysReadOnly(): void
    {
        $followed = (int) $this->db->fetchScalar(
            "INSERT INTO spotify_playlists (user_id, spotify_id, name, is_owned, origin, owner_name)
             VALUES (?, 'theirs', 'Subscribed', 0, 'synced', 'Someone Else') RETURNING id",
            [$this->user]
        );
        $this->expectException(ValidationException::class);
        $this->library->updatePlaylist($this->user, $followed, ['name' => 'Nope'], 'mcp');
    }

    public function testSearchIndexIncludesPlaylistsAndPrompts(): void
    {
        $this->db->execute(
            "INSERT INTO spotify_playlists (user_id, name, description, is_owned, origin) VALUES (?, 'Night Drive', 'late', 1, 'created')",
            [$this->user]
        );
        $this->db->execute(
            "INSERT INTO spotify_prompts (user_id, name, prompt) VALUES (?, 'Night Drive', 'quiet roads')",
            [$this->user]
        );
        $index = new SearchIndex($this->db);
        $method = new \ReflectionMethod(SearchIndex::class, 'collect');
        $chunks = $method->invoke($index, $this->user);
        $datasets = array_column($chunks, 'dataset');
        self::assertContains('playlists', $datasets);
        self::assertContains('prompts', $datasets);
    }

    public function testSpotifyReadingsIncludePlaylistPrivacyAndTrackCount(): void
    {
        $id = (int) $this->db->fetchScalar(
            "INSERT INTO spotify_playlists (user_id, name, is_public, track_count, is_owned, origin)
             VALUES (?, 'Mine', 0, 4, 1, 'created') RETURNING id",
            [$this->user]
        );
        $readings = new AlertReadings($this->db, WakeHubService::fromDatabase($this->db), $this->user, false);
        self::assertSame('No', $readings->now('spotify|' . $id . '|public')['text']);
        self::assertSame(4.0, $readings->now('spotify|' . $id . '|track_count')['value']);
    }
}
