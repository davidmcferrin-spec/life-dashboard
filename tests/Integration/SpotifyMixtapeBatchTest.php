<?php

declare(strict_types=1);

namespace Dashboard\Tests\Integration;

use Dashboard\Alerts\AlertReadings;
use Dashboard\Search\SearchIndex;
use Dashboard\Spotify\SpotifyLibrary;
use Dashboard\Support\NotFoundException;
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
        $again = $this->library->mixtape()->saveDraft($this->user, [
            'id' => $saved['id'],
            'name' => 'Road',
            'theme' => 'Road',
            'uris' => ['spotify:track:abc', 'spotify:track:def'],
            'plan' => ['order' => [['uri' => 'spotify:track:abc'], ['uri' => 'spotify:track:def']], 'order_signal' => 'neutral'],
        ]);
        $listed = $this->library->mixtape()->drafts($this->user);
        self::assertSame($saved['id'], $again['id']);
        self::assertCount(1, $listed['drafts']);
        self::assertSame($saved['id'], $listed['drafts'][0]['id']);
        self::assertSame(['spotify:track:abc', 'spotify:track:def'], $listed['drafts'][0]['uris']);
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

    public function testTrackCountBackfillOnlyFillsAZeroCount(): void
    {
        $kept = (int) $this->db->fetchScalar(
            "INSERT INTO spotify_playlists (user_id, spotify_id, name, track_count, is_owned, origin)
             VALUES (?, 'keptpl', 'Kept', 30, 1, 'synced') RETURNING id",
            [$this->user]
        );
        $empty = (int) $this->db->fetchScalar(
            "INSERT INTO spotify_playlists (user_id, spotify_id, name, track_count, is_owned, origin)
             VALUES (?, 'emptypl', 'Empty', 0, 1, 'synced') RETURNING id",
            [$this->user]
        );
        foreach ([$kept => 10, $empty => 5] as $playlist => $rows) {
            for ($i = 1; $i <= $rows; $i++) {
                $track = (int) $this->db->fetchScalar(
                    'INSERT INTO spotify_tracks (user_id, spotify_id, name, artists) VALUES (?, ?, ?, ?::jsonb) RETURNING id',
                    [$this->user, $playlist . 't' . $i, 'Song ' . $i, '[]']
                );
                $this->db->execute(
                    'INSERT INTO spotify_playlist_tracks (user_id, playlist_id, track_id, position) VALUES (?, ?, ?, ?)',
                    [$this->user, $playlist, $track, $i - 1]
                );
            }
        }
        $sql = (string) file_get_contents(dirname(__DIR__, 2) . '/database/pgsql/0113_spotify_mixtape_batch.sql');
        self::assertSame(1, preg_match('/UPDATE spotify_playlists p.*?;/s', $sql, $match));
        $this->db->execute($match[0]);
        self::assertSame(30, (int) $this->db->fetchScalar('SELECT track_count FROM spotify_playlists WHERE id = ?', [$kept]));
        self::assertSame(5, (int) $this->db->fetchScalar('SELECT track_count FROM spotify_playlists WHERE id = ?', [$empty]));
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

    public function testATwentyTwoCharacterSpotifyIdWinsOverALocalId(): void
    {
        $spotifyId = '1234567890123456789012';
        $local = (int) $this->db->fetchScalar(
            "INSERT INTO spotify_playlists (user_id, spotify_id, name, is_owned, origin)
             VALUES (?, 'otherpl', 'Local', 1, 'synced') RETURNING id",
            [$this->user]
        );
        $matched = (int) $this->db->fetchScalar(
            "INSERT INTO spotify_playlists (user_id, spotify_id, name, is_owned, origin)
             VALUES (?, ?, 'Digits', 1, 'synced') RETURNING id",
            [$this->user, $spotifyId]
        );
        self::assertSame($matched, $this->library->resolvePlaylistId($this->user, $spotifyId));
        self::assertSame($local, $this->library->resolvePlaylistId($this->user, (string) $local));
        self::assertSame($local, $this->library->resolvePlaylistId($this->user, 'otherpl'));
    }

    public function testAnotherUsersSpotifyIdDoesNotResolve(): void
    {
        $this->db->execute("INSERT INTO users (username, email, password_hash) VALUES ('other', 'o@x', 'h')");
        $other = (int) $this->db->lastInsertId();
        $this->db->execute(
            "INSERT INTO spotify_playlists (user_id, spotify_id, name, is_owned, origin)
             VALUES (?, 'theirs22charsbase62id', 'Theirs', 1, 'synced')",
            [$other]
        );
        $this->expectException(NotFoundException::class);
        $this->library->resolvePlaylistId($this->user, 'theirs22charsbase62id');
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

    public function testFollowedPlaylistPrivacyAndClearFailedAreRefused(): void
    {
        $followed = (int) $this->db->fetchScalar(
            "INSERT INTO spotify_playlists (user_id, spotify_id, name, is_public, is_owned, origin, owner_name)
             VALUES (?, 'followpl', 'Subscribed', 1, 0, 'synced', 'Someone Else') RETURNING id",
            [$this->user]
        );
        $this->db->execute(
            "INSERT INTO spotify_playlist_changes (user_id, playlist_id, op, payload, created_by, status, error)
             VALUES (?, ?, 'rename', '{\"public\":false}'::jsonb, 'mcp', 'failed', 'still public')",
            [$this->user, $followed]
        );
        try {
            $this->library->setPrivacy($this->user, $followed, false, 'mcp');
            self::fail('Privacy on a followed playlist must be refused.');
        } catch (ValidationException $e) {
            self::assertStringContainsString('Only playlists you own', $e->getMessage());
        }
        try {
            $this->library->clearFailed($this->user, $followed);
            self::fail('Clearing failed edits on a followed playlist must be refused.');
        } catch (ValidationException $e) {
            self::assertStringContainsString('Only playlists you own', $e->getMessage());
        }
        self::assertSame('failed', $this->library->changes($this->user, $followed)[0]['status']);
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
