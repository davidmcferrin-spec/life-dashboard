<?php

declare(strict_types=1);

namespace Dashboard\Tests\Integration;

use Dashboard\Api\V1\ApiRunner;
use Dashboard\Auth\Auth;
use Dashboard\Config;
use Dashboard\Health\BridgeToken;
use Dashboard\Health\HealthSummary;
use Dashboard\Spotify\SpotifyLibrary;
use Dashboard\Support\CapturedResponse;
use Dashboard\Support\Clock;
use Dashboard\Support\ValidationException;
use Dashboard\Tracking\Services;
use DateTimeImmutable;
use DateTimeZone;

final class BatchBDataTest extends PgsqlTestCase
{
    private Services $svc;

    private int $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->migrate();
        $this->db->execute(
            'INSERT INTO users (username, email, password_hash) VALUES (?, ?, ?)',
            ['david', 'david@x', 'h']
        );
        $this->user = (int) $this->db->lastInsertId();
        $this->svc = new Services(
            $this->db,
            new Clock('America/Chicago', new DateTimeImmutable('2026-09-25 15:00:00', new DateTimeZone('UTC')))
        );
    }

    public function testPastShelfLifeIncludesExpiredAndBestByWithALookahead(): void
    {
        $product = $this->svc->pantry->upsertProduct($this->user, ['name' => 'Yogurt', 'category' => 'Dairy']);
        $added = $this->svc->pantry->addItems($this->user, [
            ['product_id' => $product['id'], 'quantity' => 1, 'location' => 'fridge', 'use_by' => '2026-09-01'],
            ['product_id' => $product['id'], 'quantity' => 1, 'location' => 'fridge', 'use_by' => '2026-10-01', 'best_by' => '2026-09-01'],
            ['product_id' => $product['id'], 'quantity' => 1, 'location' => 'fridge', 'use_by' => '2026-09-26'],
            ['product_id' => $product['id'], 'quantity' => 1, 'location' => 'fridge', 'use_by' => '2026-12-01'],
        ], 'david');
        $past = $this->svc->pantry->pastShelfLife($this->user, 0);
        $ids = array_column($past['lots'], 'id');
        self::assertContains($added['lots'][0]['id'], $ids);
        self::assertContains($added['lots'][1]['id'], $ids);
        self::assertNotContains($added['lots'][2]['id'], $ids);
        self::assertNotContains($added['lots'][3]['id'], $ids);
        $byId = [];
        foreach ($past['lots'] as $lot) {
            $byId[$lot['id']] = $lot;
        }
        self::assertTrue($byId[$added['lots'][0]['id']]['expired']);
        self::assertTrue($byId[$added['lots'][1]['id']]['past_best_by']);

        $ahead = $this->svc->pantry->pastShelfLife($this->user, 1);
        self::assertContains($added['lots'][2]['id'], array_column($ahead['lots'], 'id'));
        self::assertNotContains($added['lots'][3]['id'], array_column($ahead['lots'], 'id'));
    }

    public function testDisposeReturnsPerLotResultsAndAuditsTheWrite(): void
    {
        $product = $this->svc->pantry->upsertProduct($this->user, ['name' => 'Bread', 'category' => 'Bakery']);
        $added = $this->svc->pantry->addItems($this->user, [
            ['product_id' => $product['id'], 'quantity' => 1, 'location' => 'pantry', 'use_by' => '2026-09-01'],
            ['product_id' => $product['id'], 'quantity' => 2, 'location' => 'pantry', 'use_by' => '2026-09-20'],
        ], 'david');
        $tossed = $added['lots'][0]['id'];
        $eaten = $added['lots'][1]['id'];
        $token = $this->svc->tokens->create($this->user, 'Claire', ['pantry:write']);
        $runner = new ApiRunner(new Auth($this->db), $this->svc->tokens, $this->svc->audit);
        $response = $this->call($runner, $token['token'], fn (int $u): array => $this->svc->pantry->dispose(
            $u,
            [$tossed, 999999],
            'tossed',
            'mold',
            'claire'
        ));
        self::assertSame(200, $response->status);
        $byId = [];
        foreach ($response->payload['results'] as $row) {
            $byId[$row['lot_id']] = $row;
        }
        self::assertTrue($byId[$tossed]['ok']);
        self::assertSame('tossed', $byId[$tossed]['status']);
        self::assertFalse($byId[999999]['ok']);
        self::assertCount(1, $this->svc->pantry->listLots($this->user, ['status' => 'on_hand'])['lots']);

        $eatenOnly = $this->svc->pantry->dispose($this->user, [$eaten], 'eaten', 'dinner', 'claire');
        self::assertTrue($eatenOnly['results'][0]['ok']);
        self::assertSame('used', $eatenOnly['results'][0]['status']);
        $again = $this->svc->pantry->dispose($this->user, [$eaten], 'eaten', 'dinner', 'claire');
        self::assertTrue($again['results'][0]['unchanged']);
        $notes = $this->db->fetchAll(
            'SELECT action, note FROM pantry_events WHERE user_id = ? AND action IN (\'toss\', \'consume\') ORDER BY id',
            [$this->user]
        );
        self::assertSame('mold', $notes[0]['note']);
        self::assertSame('dinner', $notes[1]['note']);
        self::assertCount(2, $notes);

        $audit = $this->db->fetchOne(
            "SELECT detail::text AS detail FROM audit_events WHERE user_id = ? AND action = 'POST' ORDER BY id DESC LIMIT 1",
            [$this->user]
        );
        $detail = json_decode((string) $audit['detail'], true);
        self::assertSame('tossed', $detail['disposition']);
        self::assertSame([$tossed], $detail['lot_ids']);
        self::assertSame(1, $detail['failed']);
        self::assertArrayNotHasKey('reason', $detail);
    }

    public function testSetHabitTwiceDoesNotDoubleTheCountAndLogMetricReturnsThePriorPoint(): void
    {
        $habit = $this->svc->habits->create($this->user, ['name' => 'Stretch', 'key' => 'stretch']);
        $first = $this->svc->habits->set($this->user, (int) $habit['id'], true, null, 'api');
        $second = $this->svc->habits->set($this->user, (int) $habit['id'], true, null, 'api');
        self::assertTrue($first['done']);
        self::assertFalse($first['unchanged']);
        self::assertTrue($second['unchanged']);
        self::assertSame(1.0, $second['progress']);
        $rows = $this->svc->points->list($this->user, (int) $habit['id'], '2026-09-25', '2026-09-25', 10);
        self::assertCount(1, $rows);
        $cleared = $this->svc->habits->set($this->user, (int) $habit['id'], false, null, 'api');
        $clearedAgain = $this->svc->habits->set($this->user, (int) $habit['id'], false, null, 'api');
        self::assertFalse($cleared['done']);
        self::assertTrue($clearedAgain['unchanged']);

        $metric = $this->svc->metrics->create($this->user, ['name' => 'Steps', 'kind' => 'number', 'key' => 'steps_today']);
        $logged = $this->svc->points->record($this->user, (int) $metric['id'], [
            'value' => 1000,
            'date' => '2026-09-25',
            'dedupe_key' => 'bridge:steps:2026-09-25',
            'source' => 'api',
        ]);
        self::assertFalse($logged['replaced']);
        self::assertNull($logged['previous']);
        $replaced = $this->svc->points->record($this->user, (int) $metric['id'], [
            'value' => 2400,
            'date' => '2026-09-25',
            'dedupe_key' => 'bridge:steps:2026-09-25',
            'source' => 'api',
        ]);
        self::assertTrue($replaced['replaced']);
        self::assertSame($logged['id'], $replaced['id']);
        self::assertSame(1000.0, $replaced['previous']['value']);
        self::assertSame(2400.0, $replaced['value']);
        self::assertCount(1, $this->svc->points->list($this->user, (int) $metric['id']));
    }

    public function testTodayContextBundlesHabitsMetricsAndAgenda(): void
    {
        $this->svc->habits->create($this->user, ['name' => 'Stretch', 'key' => 'stretch']);
        $metric = $this->svc->metrics->create($this->user, ['name' => 'Water', 'kind' => 'number', 'key' => 'water_ml']);
        $this->svc->points->record($this->user, (int) $metric['id'], [
            'value' => 500,
            'date' => '2026-09-25',
            'source' => 'api',
        ]);
        $this->svc->todos->agentCreate($this->user, [
            'title' => 'File the report',
            'category' => 'Work',
            'due_date' => '2026-09-20',
        ]);
        $bundle = $this->svc->habits->todayContext($this->user);
        self::assertSame('2026-09-25', $bundle['today']);
        self::assertSame('Stretch', $bundle['habits'][0]['name']);
        self::assertSame('water_ml', $bundle['metrics'][0]['key']);
        self::assertSame(500.0, $bundle['metrics'][0]['points'][0]['value']);
        self::assertSame('todo', $bundle['agenda'][0]['kind']);
        self::assertTrue($bundle['agenda'][0]['overdue']);
    }

    public function testTodayContextIncludesTodaysFlightsAndPackagesOnly(): void
    {
        $this->db->execute(
            'INSERT INTO user_flight_watches (user_id, ident, departure_at, origin_display, dest_display)
             VALUES (?, ?, ?, ?, ?)',
            [$this->user, 'UA100', '2026-09-25 18:00:00', 'ORD', 'DEN']
        );
        $this->db->execute(
            'INSERT INTO user_flight_watches (user_id, ident, departure_at) VALUES (?, ?, ?)',
            [$this->user, 'UA200', '2026-09-26 09:00:00']
        );
        $this->db->execute(
            'INSERT INTO user_package_watches (user_id, tracking_number, label, estimated_delivery_at)
             VALUES (?, ?, ?, ?)',
            [$this->user, '1ZTODAY', 'Headphones', '2026-09-25 14:00:00']
        );
        $this->db->execute(
            'INSERT INTO user_package_watches (user_id, tracking_number, label, estimated_delivery_at)
             VALUES (?, ?, ?, ?)',
            [$this->user, '1ZTOMORROW', 'Later box', '2026-09-26 11:00:00']
        );

        $titles = array_column($this->svc->habits->todayContext($this->user)['agenda'], 'title');
        self::assertContains('UA100 ORD–DEN', $titles);
        self::assertContains('Headphones', $titles);
        self::assertNotContains('UA200', $titles);
        self::assertNotContains('Later box', $titles);
    }

    public function testTodoFiltersCombineProjectTagCategoryAndOverdue(): void
    {
        $this->svc->todos->agentCreate($this->user, [
            'title' => 'Write the brief',
            'category' => 'Work',
            'project' => 'Cortex',
            'tags' => ['batch', 'data'],
            'due_date' => '2026-09-20',
        ]);
        $this->svc->todos->agentCreate($this->user, [
            'title' => 'Later',
            'category' => 'Work',
            'project' => 'Cortex',
            'tags' => ['batch'],
            'due_date' => '2026-10-01',
        ]);
        $this->svc->todos->agentCreate($this->user, [
            'title' => 'Home errand',
            'category' => 'Home',
            'project' => 'Cortex',
            'tags' => ['batch'],
            'due_date' => '2026-09-20',
        ]);
        $rows = $this->svc->todos->agentList($this->user, [
            'category' => 'Work',
            'project' => 'Cortex',
            'tag' => 'batch',
            'overdue' => true,
            'today' => '2026-09-25',
            'status' => 'open',
        ]);
        self::assertSame(['Write the brief'], array_column($rows, 'title'));
        self::assertSame('Cortex', $rows[0]['project']);
        self::assertSame(['batch', 'data'], $rows[0]['tags']);
    }

    public function testHealthSummaryExplainsAnEmptyBridgeAndTheChecklistShowsTheSteps(): void
    {
        $health = new HealthSummary($this->db, $this->svc->clock);
        $summary = $health->summary($this->user, 30);
        self::assertStringContainsString('No bridge token', (string) $summary['empty_reason']);
        self::assertStringContainsString('No bridge token', (string) $summary['empty']['steps']);
        self::assertFalse($summary['checklist']['ready']);
        self::assertFalse($summary['checklist']['steps'][0]['done']);

        Config::overlay('APP_SECRET', 'batch-b-test-secret');
        try {
            (new BridgeToken($this->db, $this->svc->tokens))->mint($this->user);
            $this->db->execute(
                'INSERT INTO health_ingest (user_id, last_error) VALUES (?, ?)',
                [$this->user, 'Health Connect permission denied']
            );
            $setup = $health->setup($this->user);
            self::assertTrue($setup['steps'][0]['done']);
            self::assertFalse($setup['ready']);
            self::assertStringContainsString('permission', (string) $setup['empty_reason']);
            $withToken = $health->summary($this->user, 30);
            self::assertStringContainsString('permission', (string) $withToken['empty_reason']);
        } finally {
            Config::overlay('APP_SECRET', null);
        }
    }

    public function testPlaylistAliasesSpotifyIdsRatingsAndOwnedEdits(): void
    {
        $library = new SpotifyLibrary($this->db);
        $id = (int) $this->db->fetchScalar(
            "INSERT INTO spotify_playlists (user_id, spotify_id, name, is_owned, origin)
             VALUES (?, 'abc123playlist', 'Night Drive', 1, 'synced') RETURNING id",
            [$this->user]
        );
        $this->db->execute(
            'INSERT INTO spotify_playlist_aliases (user_id, old_id, playlist_id) VALUES (?, ?, ?)',
            [$this->user, 900001, $id]
        );
        self::assertSame($id, $library->playlist($this->user, 900001)['playlist']['id']);
        self::assertSame($id, $library->playlistBySpotifyId($this->user, 'abc123playlist')['playlist']['id']);

        $trackId = (int) $this->db->fetchScalar(
            'INSERT INTO spotify_tracks (user_id, spotify_id, name, artists) VALUES (?, ?, ?, ?::jsonb) RETURNING id',
            [$this->user, 'track1', 'North', '["Ada"]']
        );
        $this->db->execute(
            'INSERT INTO spotify_playlist_tracks (user_id, playlist_id, track_id, position) VALUES (?, ?, ?, 0)',
            [$this->user, $id, $trackId]
        );
        $library->rateTrack($this->user, 900001, 'spotify:track:track1', 'down', 'david');
        $library->addTracks($this->user, $id, ['spotify:track:track2'], null, 'david');
        $ratings = $library->ratings($this->user, $id, 'down', 10);
        self::assertTrue($ratings[0]['has_replacement']);
        self::assertSame([], $library->ratings($this->user, $id, null, 10, '2099-01-01'));
        self::assertCount(1, $library->ratings($this->user, $id, null, 10, '2026-09-01'));
        self::assertSame('2026-09-01 00:00:00', SpotifyLibrary::sinceStamp('2026-09-01'));
        $this->db->execute(
            "INSERT INTO spotify_track_ratings (user_id, track_uri, rating, source, created_at)
             VALUES (?, 'spotify:track:offset', 'up', 'user', '2026-09-25 20:00:00')",
            [$this->user]
        );
        $later = array_column($library->ratings($this->user, null, null, 10, '2026-09-25T16:00:00-05:00'), 'track_uri');
        $same = array_column($library->ratings($this->user, null, null, 10, '2026-09-25T15:00:00-05:00'), 'track_uri');
        $zulu = array_column($library->ratings($this->user, null, null, 10, '2026-09-25T20:00:00Z'), 'track_uri');
        self::assertNotContains('spotify:track:offset', $later);
        self::assertContains('spotify:track:offset', $same);
        self::assertContains('spotify:track:offset', $zulu);

        $followed = (int) $this->db->fetchScalar(
            "INSERT INTO spotify_playlists (user_id, spotify_id, name, is_owned, origin, owner_name)
             VALUES (?, 'followed1', 'Shared', 0, 'synced', 'Someone Else') RETURNING id",
            [$this->user]
        );
        try {
            $library->updatePlaylist($this->user, $followed, ['name' => 'Renamed'], 'david');
            self::fail('A followed playlist was edited.');
        } catch (ValidationException $e) {
            self::assertStringContainsString('Only playlists you own', $e->getMessage());
        }
        try {
            $library->assertEditable($this->user, $followed);
            self::fail('A followed playlist was pushed.');
        } catch (ValidationException $e) {
            self::assertStringContainsString('read-only', $e->getMessage());
        }
    }

    /**
     * @param callable(int): array<string, mixed> $fn
     */
    private function call(ApiRunner $runner, string $token, callable $fn): CapturedResponse
    {
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $token;
        $_SERVER['HTTP_X_LIFEDASH_TOOL'] = 'dispose_lots';
        $_SERVER['REQUEST_URI'] = '/api/v1/pantry/lots/disposition';
        $_SERVER['REQUEST_METHOD'] = 'POST';
        putenv('LIFEDASH_TEST_CAPTURE=1');
        try {
            $runner->run($fn, 200, true);
        } catch (CapturedResponse $response) {
            return $response;
        }
        self::fail('expected a captured response');
    }
}
