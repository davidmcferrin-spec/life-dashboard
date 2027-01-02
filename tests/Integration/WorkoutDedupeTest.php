<?php

declare(strict_types=1);

namespace Dashboard\Tests\Integration;

use Dashboard\Api\V1\ApiV1;
use Dashboard\Auth\Auth;
use Dashboard\Health\HealthDays;
use Dashboard\Health\HealthIngest;
use Dashboard\Health\HealthService;
use Dashboard\Health\WorkoutDedupe;
use Dashboard\Health\WorkoutOverlap;
use Dashboard\Router\Router;
use Dashboard\Support\CapturedResponse;
use Dashboard\Support\Clock;
use Dashboard\Tracking\Services;

final class WorkoutDedupeTest extends PgsqlTestCase
{
    private int $admin;
    private int $member;
    private Services $svc;
    private Clock $clock;

    protected function setUp(): void
    {
        parent::setUp();
        $this->migrate();
        $this->clock = new Clock('UTC', new \DateTimeImmutable('2026-03-21 18:00:00', new \DateTimeZone('UTC')));
        $this->db->execute(
            'INSERT INTO users (username, email, password_hash, is_admin) VALUES (?, ?, ?, 1)',
            ['ada', 'ada@x', 'h']
        );
        $this->admin = (int) $this->db->lastInsertId();
        $this->db->execute(
            'INSERT INTO users (username, email, password_hash, is_admin) VALUES (?, ?, ?, 0)',
            ['bob', 'bob@x', 'h']
        );
        $this->member = (int) $this->db->lastInsertId();
        $this->svc = new Services($this->db, $this->clock);
    }

    protected function tearDown(): void
    {
        putenv('LIFEDASH_TEST_CAPTURE');
        unset($_SERVER['HTTP_AUTHORIZATION'], $_SERVER['HTTP_X_LIFEDASH_TOOL'], $_SERVER['REQUEST_URI'], $_SERVER['REQUEST_METHOD'], $_GET);
        parent::tearDown();
    }

    public function testDryRunWritesNothingAndASecondApplyChangesNothing(): void
    {
        $this->insert(1, 'health_connect', 'walking', '2026-03-21 15:00:00', '2026-03-21 15:30:00', 30);
        $this->insert(2, 'health_connect', 'walking', '2026-03-21 15:00:00', '2026-03-21 15:30:00', 30);
        $dedupe = new WorkoutDedupe($this->db, $this->clock, new HealthService($this->db, $this->clock), $this->svc->audit);
        $preview = $dedupe->run($this->admin, ['since' => '2026-03-21', 'until' => '2026-03-21'], false);
        self::assertTrue($preview['dry_run']);
        self::assertSame(2, $preview['totals']['workouts_before']);
        self::assertSame(1, $preview['totals']['workouts_after']);
        self::assertSame(1, $preview['totals']['superseded_count']);
        self::assertNull($this->db->fetchScalar('SELECT superseded_by FROM health_workouts WHERE user_id = ? AND dedupe_key = ?', [$this->admin, 'w2']));

        $first = $dedupe->run($this->admin, ['dry_run' => false, 'confirm' => true, 'since' => '2026-03-21', 'until' => '2026-03-21'], false);
        self::assertFalse($first['dry_run']);
        self::assertNotNull($first['run']);
        $kept = (int) $this->db->fetchScalar('SELECT count(*) FROM health_workouts WHERE user_id = ? AND superseded_by IS NULL', [$this->admin]);
        self::assertSame(1, $kept);
        $again = $dedupe->run($this->admin, ['dry_run' => false, 'confirm' => true, 'since' => '2026-03-21', 'until' => '2026-03-21'], false);
        self::assertSame(0, $again['totals']['superseded_count']);
        self::assertSame(1, (int) $this->db->fetchScalar('SELECT count(*) FROM health_workouts WHERE user_id = ? AND superseded_by IS NULL', [$this->admin]));
        self::assertSame(30.0, (float) $this->db->fetchScalar(
            'SELECT value FROM health_points WHERE user_id = ? AND metric = ? AND day = ?',
            [$this->admin, 'exercise_min', '2026-03-21']
        ));
    }

    public function testPartialOverlapKeepsBothAndExerciseMinIsTheUnion(): void
    {
        $this->insert(1, 'health_connect', 'walking', '2026-03-21 14:00:00', '2026-03-21 14:30:00', 30);
        $this->insert(2, 'health_connect', 'walking', '2026-03-21 14:20:00', '2026-03-21 14:50:00', 30);
        $dedupe = new WorkoutDedupe($this->db, $this->clock, new HealthService($this->db, $this->clock));
        $done = $dedupe->run($this->admin, ['dry_run' => false, 'confirm' => true], false);
        self::assertSame(2, $done['totals']['workouts_after']);
        self::assertSame(0, $done['totals']['superseded_count']);
        self::assertSame(50.0, $done['totals']['minutes_unique']);
        self::assertSame(50.0, (float) $this->db->fetchScalar(
            'SELECT value FROM health_points WHERE user_id = ? AND metric = ? AND day = ?',
            [$this->admin, 'exercise_min', '2026-03-21']
        ));
    }

    public function testRestoreClearsASupersededRow(): void
    {
        $this->insert(1, 'health_connect', 'walking', '2026-03-21 15:00:00', '2026-03-21 15:30:00', 30);
        $this->insert(2, 'health_connect', 'walking', '2026-03-21 15:00:00', '2026-03-21 15:30:00', 30);
        $dedupe = new WorkoutDedupe($this->db, $this->clock, new HealthService($this->db, $this->clock));
        $done = $dedupe->run($this->admin, ['dry_run' => false, 'confirm' => true], false);
        $gone = (int) $this->db->fetchScalar('SELECT id FROM health_workouts WHERE user_id = ? AND superseded_by IS NOT NULL', [$this->admin]);
        $back = $dedupe->restore($this->admin, ['id' => $gone]);
        self::assertSame([$gone], $back['restored']);
        self::assertNull($this->db->fetchScalar('SELECT superseded_by FROM health_workouts WHERE id = ?', [$gone]));
        self::assertSame(2, (int) $this->db->fetchScalar('SELECT count(*) FROM health_workouts WHERE user_id = ? AND superseded_by IS NULL', [$this->admin]));
        $listed = (new HealthService($this->db, $this->clock))->workouts($this->admin, '2026-03-21', '2026-03-21', true);
        self::assertCount(2, $listed['workouts']);
        $again = $dedupe->restore($this->admin, ['run' => $done['run']]);
        self::assertSame([], $again['restored']);
    }

    public function testReadersLeaveSupersededRowsOut(): void
    {
        $this->insert(1, 'health_connect', 'walking', '2026-03-21 15:00:00', '2026-03-21 15:30:00', 30);
        $this->insert(2, 'health_connect', 'walking', '2026-03-21 15:00:00', '2026-03-21 15:30:00', 30);
        (new WorkoutDedupe($this->db, $this->clock, new HealthService($this->db, $this->clock)))
            ->run($this->admin, ['dry_run' => false, 'confirm' => true], false);
        $health = new HealthService($this->db, $this->clock);
        self::assertCount(1, $health->workouts($this->admin, '2026-03-21', '2026-03-21')['workouts']);
        self::assertCount(2, $health->workouts($this->admin, '2026-03-21', '2026-03-21', true)['workouts']);
        $day = (new HealthDays($this->db, $this->clock))->oneDay($this->admin, '2026-03-21');
        self::assertCount(1, $day['workouts']);
    }

    public function testTheSameHealthConnectIdUpdatesInPlace(): void
    {
        $ingest = new HealthIngest($this->db, $this->clock);
        $body = [
            'source' => 'health_connect',
            'records' => [[
                'type' => 'exercise',
                'id' => 'walk-1',
                'start' => '2026-03-21T15:00:00Z',
                'end' => '2026-03-21T15:30:00Z',
                'exercise_type' => 'walking',
                'title' => 'Walk',
                'origin_pkg' => 'com.sec.android.app.shealth',
            ]],
        ];
        $ingest->ingest($this->admin, $body);
        $body['records'][0]['end'] = '2026-03-21T15:40:00Z';
        $ingest->ingest($this->admin, $body);
        self::assertSame(1, (int) $this->db->fetchScalar('SELECT count(*) FROM health_workouts WHERE user_id = ?', [$this->admin]));
        self::assertSame(40.0, (float) $this->db->fetchScalar('SELECT minutes FROM health_workouts WHERE user_id = ?', [$this->admin]));
        self::assertSame('com.sec.android.app.shealth', $this->db->fetchScalar('SELECT origin_pkg FROM health_workouts WHERE user_id = ?', [$this->admin]));
    }

    public function testAWithingsCopyAfterASamsungWalkIsSuperseded(): void
    {
        (new WorkoutDedupe($this->db, $this->clock))->saveSettings($this->admin, ['auto' => true]);
        $ingest = new HealthIngest($this->db, $this->clock);
        $ingest->ingest($this->admin, [
            'source' => 'health_connect',
            'records' => [[
                'type' => 'exercise',
                'id' => 'samsung-walk',
                'start' => '2026-03-21T15:00:12Z',
                'end' => '2026-03-21T15:30:40Z',
                'exercise_type' => 'walking',
                'title' => 'Walk',
                'origin_pkg' => 'com.sec.android.app.shealth',
            ]],
        ]);
        $ingest->ingest($this->admin, [
            'source' => 'health_connect',
            'records' => [[
                'type' => 'exercise',
                'id' => 'withings-walk',
                'start' => '2026-03-21T15:00:00Z',
                'end' => '2026-03-21T15:31:00Z',
                'exercise_type' => 'walking',
                'title' => 'Walk',
                'origin_pkg' => 'com.withings.wiscale2',
            ]],
        ]);
        self::assertSame(2, (int) $this->db->fetchScalar('SELECT count(*) FROM health_workouts WHERE user_id = ?', [$this->admin]));
        self::assertSame(1, (int) $this->db->fetchScalar('SELECT count(*) FROM health_workouts WHERE user_id = ? AND superseded_by IS NULL', [$this->admin]));
        $kept = $this->db->fetchOne('SELECT origin_pkg, superseded_by FROM health_workouts WHERE user_id = ? AND superseded_by IS NULL', [$this->admin]);
        self::assertNotNull($kept['origin_pkg']);
        self::assertNull($kept['superseded_by']);
        self::assertSame(1, (int) $this->db->fetchScalar('SELECT count(*) FROM health_workouts WHERE user_id = ? AND superseded_by IS NOT NULL', [$this->admin]));
        $row = (new WorkoutDedupe($this->db, $this->clock, new HealthService($this->db, $this->clock), $this->svc->audit))->hidden($this->admin)['workouts'][0];
        self::assertEqualsCanonicalizing(['Samsung Health', 'Withings'], [$row['from'], $row['kept_from']]);
    }

    public function testManualExerciseMinIsLeftAlone(): void
    {
        $this->insert(1, 'health_connect', 'walking', '2026-03-21 15:00:00', '2026-03-21 15:30:00', 30);
        $this->insert(2, 'health_connect', 'walking', '2026-03-21 15:00:00', '2026-03-21 15:30:00', 30);
        $this->db->execute(
            'INSERT INTO health_points (user_id, metric, day, value, unit, authority, provenance, dedupe_key)
             VALUES (?, \'exercise_min\', \'2026-03-21\', 12, \'min\', \'manual\', \'{}\'::jsonb, \'manual:ex:2026-03-21\')',
            [$this->admin]
        );
        (new WorkoutDedupe($this->db, $this->clock, new HealthService($this->db, $this->clock)))
            ->run($this->admin, ['dry_run' => false, 'confirm' => true], false);
        self::assertSame(12.0, (float) $this->db->fetchScalar(
            'SELECT value FROM health_points WHERE user_id = ? AND dedupe_key = ?',
            [$this->admin, 'manual:ex:2026-03-21']
        ));
    }

    public function testDedupeNeedsAnAdminAndHealthWrite(): void
    {
        $memberWrite = (string) $this->svc->tokens->create($this->member, 'member', ['health:write'])['token'];
        $adminRead = (string) $this->svc->tokens->create($this->admin, 'reader', ['health:read'])['token'];
        $adminWrite = (string) $this->svc->tokens->create($this->admin, 'writer', ['health:write'])['token'];
        self::assertSame(403, $this->post($memberWrite, '/api/v1/health/workouts/dedupe')->status);
        self::assertSame(403, $this->post($adminRead, '/api/v1/health/workouts/dedupe')->status);
        $ok = $this->post($adminWrite, '/api/v1/health/workouts/dedupe');
        self::assertSame(200, $ok->status);
        self::assertTrue($ok->payload['dry_run']);
    }

    public function testSyncLeavesCopiesLiveUntilAutoDedupeIsOn(): void
    {
        $ingest = new HealthIngest($this->db, $this->clock);
        $walk = static fn (string $id): array => [
            'type' => 'exercise', 'id' => $id, 'start' => '2026-03-21T15:00:00Z', 'end' => '2026-03-21T15:30:00Z',
            'exercise_type' => 'walking', 'title' => 'Walk',
        ];
        $ingest->ingest($this->admin, ['source' => 'health_connect', 'records' => [$walk('one'), $walk('two')]]);
        self::assertSame(2, (int) $this->db->fetchScalar('SELECT count(*) FROM health_workouts WHERE user_id = ? AND superseded_by IS NULL', [$this->admin]));
        self::assertSame(0, (int) $this->db->fetchScalar("SELECT count(*) FROM audit_events WHERE user_id = ? AND action = 'health.workouts.dedupe'", [$this->admin]));

        (new WorkoutDedupe($this->db, $this->clock, new HealthService($this->db, $this->clock), $this->svc->audit))
            ->saveSettings($this->admin, ['auto' => true]);
        $ingest->ingest($this->admin, ['source' => 'health_connect', 'records' => [$walk('one'), $walk('two')]]);
        self::assertSame(1, (int) $this->db->fetchScalar('SELECT count(*) FROM health_workouts WHERE user_id = ? AND superseded_by IS NULL', [$this->admin]));
        self::assertSame(1, (int) $this->db->fetchScalar("SELECT count(*) FROM audit_events WHERE user_id = ? AND action = 'health.workouts.dedupe'", [$this->admin]));
    }

    public function testARestoredRowStaysLiveOnTheNextSync(): void
    {
        $this->insert(1, 'health_connect', 'walking', '2026-03-21 15:00:00', '2026-03-21 15:30:00', 30);
        $this->insert(2, 'health_connect', 'walking', '2026-03-21 15:00:00', '2026-03-21 15:30:00', 30);
        $dedupe = new WorkoutDedupe($this->db, $this->clock, new HealthService($this->db, $this->clock), $this->svc->audit);
        $dedupe->saveSettings($this->admin, ['auto' => true]);
        $dedupe->run($this->admin, ['dry_run' => false, 'confirm' => true], false);
        $gone = (int) $this->db->fetchScalar('SELECT id FROM health_workouts WHERE user_id = ? AND superseded_by IS NOT NULL', [$this->admin]);
        $dedupe->restore($this->admin, ['id' => $gone]);
        $dedupe->afterIngest($this->admin, ['2026-03-21']);
        self::assertNull($this->db->fetchScalar('SELECT superseded_by FROM health_workouts WHERE id = ?', [$gone]));
        self::assertTrue(WorkoutOverlap::pinned(['dedupe_keep' => $this->db->fetchScalar('SELECT dedupe_keep FROM health_workouts WHERE id = ?', [$gone])]));
    }

    public function testRestorePutsBackTheExerciseMinSavedOnApply(): void
    {
        $this->insert(1, 'health_connect', 'walking', '2026-03-21 15:00:00', '2026-03-21 15:30:00', 30);
        $this->insert(2, 'health_connect', 'walking', '2026-03-21 15:00:00', '2026-03-21 15:30:00', 30);
        $this->db->execute(
            'INSERT INTO health_points (user_id, metric, day, value, unit, authority, provenance, dedupe_key)
             VALUES (?, \'exercise_min\', \'2026-03-21\', 60, \'min\', \'health_connect\', \'{}\'::jsonb, \'hc:health_connect:exercise_min:2026-03-21\')',
            [$this->admin]
        );
        $dedupe = new WorkoutDedupe($this->db, $this->clock, new HealthService($this->db, $this->clock), $this->svc->audit);
        $done = $dedupe->run($this->admin, ['dry_run' => false, 'confirm' => true], false);
        self::assertSame(30.0, (float) $this->db->fetchScalar(
            'SELECT value FROM health_points WHERE user_id = ? AND metric = ? AND day = ?',
            [$this->admin, 'exercise_min', '2026-03-21']
        ));
        $audit = $this->db->fetchOne("SELECT detail FROM audit_events WHERE user_id = ? AND action = 'health.workouts.dedupe' ORDER BY id DESC LIMIT 1", [$this->admin]);
        $detail = is_string($audit['detail']) ? json_decode($audit['detail'], true) : $audit['detail'];
        self::assertSame(60.0, (float) $detail['prior_exercise']['2026-03-21']);
        $dedupe->restore($this->admin, ['run' => $done['run']]);
        self::assertSame(60.0, (float) $this->db->fetchScalar(
            'SELECT value FROM health_points WHERE user_id = ? AND metric = ? AND day = ?',
            [$this->admin, 'exercise_min', '2026-03-21']
        ));
    }

    public function testDeletingTheStravaKeeperReplansTheDay(): void
    {
        $this->insert(1, 'strava', 'walking', '2026-03-21 15:00:00', '2026-03-21 15:40:00', 40);
        $this->db->execute('UPDATE health_workouts SET dedupe_key = ? WHERE user_id = ? AND dedupe_key = ?', ['strava:9', $this->admin, 'w1']);
        $this->insert(2, 'health_connect', 'walking', '2026-03-21 15:00:00', '2026-03-21 15:30:00', 30);
        $this->insert(3, 'health_connect', 'walking', '2026-03-21 15:00:00', '2026-03-21 15:30:00', 30);
        $dedupe = new WorkoutDedupe($this->db, $this->clock, new HealthService($this->db, $this->clock), $this->svc->audit);
        $dedupe->saveSettings($this->admin, ['auto' => true]);
        $dedupe->run($this->admin, ['dry_run' => false, 'confirm' => true], false);
        self::assertSame(2, (int) $this->db->fetchScalar('SELECT count(*) FROM health_workouts WHERE user_id = ? AND superseded_by IS NOT NULL', [$this->admin]));
        $this->db->execute('DELETE FROM health_workouts WHERE user_id = ? AND dedupe_key = ?', [$this->admin, 'strava:9']);
        self::assertGreaterThan(0, (int) $this->db->fetchScalar('SELECT count(*) FROM health_workouts WHERE user_id = ? AND superseded_by IS NULL', [$this->admin]));
        $dedupe->afterKeeperGone($this->admin, '2026-03-21');
        self::assertSame(1, (int) $this->db->fetchScalar('SELECT count(*) FROM health_workouts WHERE user_id = ? AND superseded_by IS NULL', [$this->admin]));
    }

    public function testChangedTimesClearLinksAndPlanTheDayAgain(): void
    {
        $dedupe = new WorkoutDedupe($this->db, $this->clock, new HealthService($this->db, $this->clock), $this->svc->audit);
        $dedupe->saveSettings($this->admin, ['auto' => true]);
        $ingest = new HealthIngest($this->db, $this->clock);
        $ingest->ingest($this->admin, ['source' => 'health_connect', 'records' => [
            ['type' => 'exercise', 'id' => 'keep', 'start' => '2026-03-21T15:00:00Z', 'end' => '2026-03-21T15:40:00Z', 'exercise_type' => 'walking', 'title' => 'Walk'],
            ['type' => 'exercise', 'id' => 'copy', 'start' => '2026-03-21T15:05:00Z', 'end' => '2026-03-21T15:25:00Z', 'exercise_type' => 'walking', 'title' => 'Walk'],
        ]]);
        self::assertSame(1, (int) $this->db->fetchScalar('SELECT count(*) FROM health_workouts WHERE user_id = ? AND superseded_by IS NOT NULL', [$this->admin]));
        $ingest->ingest($this->admin, ['source' => 'health_connect', 'records' => [
            ['type' => 'exercise', 'id' => 'keep', 'start' => '2026-03-21T18:00:00Z', 'end' => '2026-03-21T18:20:00Z', 'exercise_type' => 'walking', 'title' => 'Walk'],
            ['type' => 'exercise', 'id' => 'copy', 'start' => '2026-03-21T15:05:00Z', 'end' => '2026-03-21T15:25:00Z', 'exercise_type' => 'walking', 'title' => 'Walk'],
        ]]);
        self::assertSame(2, (int) $this->db->fetchScalar('SELECT count(*) FROM health_workouts WHERE user_id = ? AND superseded_by IS NULL', [$this->admin]));
    }

    public function testRecountAndApplyWriteTheSameUnion(): void
    {
        $ingest = new HealthIngest($this->db, $this->clock);
        $ingest->ingest($this->admin, ['source' => 'health_connect', 'records' => [
            ['type' => 'exercise', 'id' => 'a', 'start' => '2026-03-21T14:00:00Z', 'end' => '2026-03-21T14:30:00Z', 'exercise_type' => 'walking'],
            ['type' => 'exercise', 'id' => 'b', 'start' => '2026-03-21T14:20:00Z', 'end' => '2026-03-21T14:50:00Z', 'exercise_type' => 'walking'],
        ]]);
        self::assertSame(60.0, (float) $this->db->fetchScalar('SELECT value FROM health_points WHERE user_id = ? AND metric = ? AND day = ?', [$this->admin, 'exercise_min', '2026-03-21']));
        (new WorkoutDedupe($this->db, $this->clock, new HealthService($this->db, $this->clock)))
            ->run($this->admin, ['dry_run' => false, 'confirm' => true], false);
        self::assertSame(50.0, (float) $this->db->fetchScalar('SELECT value FROM health_points WHERE user_id = ? AND metric = ? AND day = ?', [$this->admin, 'exercise_min', '2026-03-21']));
    }

    public function testRestoreKeepsExerciseMinAcrossTheNextSync(): void
    {
        $ingest = new HealthIngest($this->db, $this->clock);
        $records = [
            ['type' => 'exercise', 'id' => 'one', 'start' => '2026-03-21T15:00:00Z', 'end' => '2026-03-21T15:30:00Z', 'exercise_type' => 'walking', 'title' => 'Walk'],
            ['type' => 'exercise', 'id' => 'two', 'start' => '2026-03-21T15:00:00Z', 'end' => '2026-03-21T15:30:00Z', 'exercise_type' => 'walking', 'title' => 'Walk'],
        ];
        $ingest->ingest($this->admin, ['source' => 'health_connect', 'records' => $records]);
        $this->db->execute(
            "UPDATE health_points SET value = 60 WHERE user_id = ? AND metric = 'exercise_min' AND day = '2026-03-21'",
            [$this->admin]
        );
        $before = 60.0;
        $dedupe = new WorkoutDedupe($this->db, $this->clock, new HealthService($this->db, $this->clock), $this->svc->audit);
        $done = $dedupe->run($this->admin, ['dry_run' => false, 'confirm' => true], false);
        self::assertSame(30.0, (float) $this->db->fetchScalar('SELECT value FROM health_points WHERE user_id = ? AND metric = ? AND day = ?', [$this->admin, 'exercise_min', '2026-03-21']));
        $dedupe->restore($this->admin, ['run' => $done['run']]);
        self::assertSame($before, (float) $this->db->fetchScalar('SELECT value FROM health_points WHERE user_id = ? AND metric = ? AND day = ?', [$this->admin, 'exercise_min', '2026-03-21']));
        $ingest->ingest($this->admin, ['source' => 'health_connect', 'records' => $records]);
        self::assertSame($before, (float) $this->db->fetchScalar('SELECT value FROM health_points WHERE user_id = ? AND metric = ? AND day = ?', [$this->admin, 'exercise_min', '2026-03-21']));
    }

    public function testDeployRecountWithAutoOffMatchesMainsFormula(): void
    {
        $ingest = new HealthIngest($this->db, $this->clock);
        $ingest->ingest($this->admin, ['source' => 'health_connect', 'records' => [
            ['type' => 'exercise', 'id' => 'a', 'start' => '2026-03-21T14:00:00Z', 'end' => '2026-03-21T14:30:00Z', 'exercise_type' => 'walking'],
            ['type' => 'exercise', 'id' => 'b', 'start' => '2026-03-21T14:20:00Z', 'end' => '2026-03-21T14:50:00Z', 'exercise_type' => 'walking'],
        ]]);
        $rows = $this->db->fetchAll(
            "SELECT value, started_at, ended_at FROM health_samples WHERE user_id = ? AND kind = 'exercise' ORDER BY started_at",
            [$this->admin]
        );
        $mapped = array_map(static fn (array $row): array => ['authority' => 'health_connect', 'minutes' => $row['value']] + $row, $rows);
        $main = array_sum(array_map(static fn (array $row): float => (float) $row['value'], \Dashboard\Health\SameWorkout::once($mapped)));
        $this->db->execute("UPDATE health_points SET value = 99 WHERE user_id = ? AND metric = 'exercise_min'", [$this->admin]);
        self::assertSame(1, $ingest->recountExercise());
        $stored = (float) $this->db->fetchScalar('SELECT value FROM health_points WHERE user_id = ? AND metric = ? AND day = ?', [$this->admin, 'exercise_min', '2026-03-21']);
        self::assertSame(round($main, 3), round($stored, 3));
    }

    public function testATimeChangeWithAutoOffKeepsTheLinks(): void
    {
        $dedupe = new WorkoutDedupe($this->db, $this->clock, new HealthService($this->db, $this->clock), $this->svc->audit);
        $ingest = new HealthIngest($this->db, $this->clock);
        $ingest->ingest($this->admin, ['source' => 'health_connect', 'records' => [
            ['type' => 'exercise', 'id' => 'keep', 'start' => '2026-03-21T15:00:00Z', 'end' => '2026-03-21T15:40:00Z', 'exercise_type' => 'walking', 'title' => 'Walk'],
            ['type' => 'exercise', 'id' => 'copy', 'start' => '2026-03-21T15:05:00Z', 'end' => '2026-03-21T15:25:00Z', 'exercise_type' => 'walking', 'title' => 'Walk'],
        ]]);
        $dedupe->run($this->admin, ['dry_run' => false, 'confirm' => true], false);
        self::assertSame(1, (int) $this->db->fetchScalar('SELECT count(*) FROM health_workouts WHERE user_id = ? AND superseded_by IS NOT NULL', [$this->admin]));
        $ingest->ingest($this->admin, ['source' => 'health_connect', 'records' => [
            ['type' => 'exercise', 'id' => 'keep', 'start' => '2026-03-21T18:00:00Z', 'end' => '2026-03-21T18:20:00Z', 'exercise_type' => 'walking', 'title' => 'Walk'],
            ['type' => 'exercise', 'id' => 'copy', 'start' => '2026-03-21T15:05:00Z', 'end' => '2026-03-21T15:25:00Z', 'exercise_type' => 'walking', 'title' => 'Walk'],
        ]]);
        self::assertSame(1, (int) $this->db->fetchScalar('SELECT count(*) FROM health_workouts WHERE user_id = ? AND superseded_by IS NOT NULL', [$this->admin]));
    }

    public function testAStravaDeleteRollsBackWithTheReplan(): void
    {
        $this->insert(1, 'strava', 'walking', '2026-03-21 15:00:00', '2026-03-21 15:40:00', 40);
        $this->db->execute('UPDATE health_workouts SET dedupe_key = ? WHERE user_id = ? AND dedupe_key = ?', ['strava:9', $this->admin, 'w1']);
        $this->insert(2, 'health_connect', 'walking', '2026-03-21 15:00:00', '2026-03-21 15:30:00', 30);
        $dedupe = new WorkoutDedupe($this->db, $this->clock, new HealthService($this->db, $this->clock), $this->svc->audit);
        $dedupe->saveSettings($this->admin, ['auto' => true]);
        $dedupe->run($this->admin, ['dry_run' => false, 'confirm' => true], false);
        $this->db->execute('ALTER TABLE health_workout_dedupe_prior RENAME TO health_workout_dedupe_prior_held');
        $drop = new \ReflectionMethod(\Dashboard\Health\StravaService::class, 'dropActivity');
        try {
            $drop->invoke(new \Dashboard\Health\StravaService($this->db, $this->clock), $this->admin, 9);
            self::fail('The re-plan should have failed.');
        } catch (\Throwable) {
            self::assertSame(1, (int) $this->db->fetchScalar('SELECT count(*) FROM health_workouts WHERE user_id = ? AND dedupe_key = ?', [$this->admin, 'strava:9']));
        } finally {
            $this->db->execute('ALTER TABLE IF EXISTS health_workout_dedupe_prior_held RENAME TO health_workout_dedupe_prior');
        }
    }

    public function testHiddenListRestoreSelectedAndManualStayVisible(): void
    {
        $this->insert(1, 'manual', 'ride', '2026-03-21 12:00:00', '2026-03-21 13:00:00', 60);
        $this->insert(2, 'health_connect', 'ride', '2026-03-21 12:05:00', '2026-03-21 12:55:00', 50);
        $this->insert(3, 'health_connect', 'walk', '2026-03-21 15:00:00', '2026-03-21 15:30:00', 30);
        $this->insert(4, 'health_connect', 'walk', '2026-03-21 15:00:00', '2026-03-21 15:30:00', 30);
        $dedupe = new WorkoutDedupe($this->db, $this->clock, new HealthService($this->db, $this->clock), $this->svc->audit);
        $preview = $dedupe->run($this->admin, ['dry_run' => true], false);
        self::assertGreaterThanOrEqual(1, $preview['manual_kept']);
        $manualId = (int) $this->db->fetchScalar('SELECT id FROM health_workouts WHERE user_id = ? AND authority = ?', [$this->admin, 'manual']);
        self::assertNull($this->db->fetchScalar('SELECT superseded_by FROM health_workouts WHERE id = ?', [$manualId]));
        $rideHide = 0;
        foreach ($preview['clusters'] as $cluster) {
            foreach ($cluster['kept'] as $kept) {
                if (!empty($kept['manual'])) {
                    self::assertSame('Manual, always kept', $kept['reason']);
                }
            }
            foreach ($cluster['hide'] as $hidden) {
                if (($hidden['authority'] ?? '') === 'health_connect' && ($hidden['title'] ?? '') === 'ride') {
                    $rideHide++;
                }
            }
        }
        self::assertSame(1, $rideHide);
        $done = $dedupe->run($this->admin, ['dry_run' => false, 'confirm' => true], false);
        self::assertNotNull($done['run']);
        $hidden = $dedupe->hidden($this->admin);
        self::assertGreaterThanOrEqual(1, $hidden['hidden']);
        $ids = array_map(static fn (array $row): int => $row['id'], $hidden['workouts']);
        $one = $ids[0];
        $dedupe->restore($this->admin, ['ids' => [$one]]);
        self::assertNull($this->db->fetchScalar('SELECT superseded_by FROM health_workouts WHERE id = ?', [$one]));
        $left = $dedupe->hidden($this->admin);
        if ($left['hidden'] > 0) {
            $dedupe->restore($this->admin, ['run' => (string) $done['run']]);
        }
        self::assertSame(0, $dedupe->hidden($this->admin)['hidden']);
        self::assertNull($this->db->fetchScalar('SELECT superseded_by FROM health_workouts WHERE id = ?', [$manualId]));
        self::assertFalse($dedupe->settings($this->admin)['auto']);
    }

    private function insert(int $n, string $authority, string $sport, string $start, string $end, float $minutes): void
    {
        $this->db->execute(
            'INSERT INTO health_workouts (user_id, title, started_at, ended_at, minutes, authority, sport, provenance, dedupe_key, zone_offset_minutes)
             VALUES (?, ?, ?, ?, ?, ?, ?, \'{}\'::jsonb, ?, 0)',
            [$this->admin, $sport, $start, $end, $minutes, $authority, $sport, 'w' . $n]
        );
    }

    private function post(string $token, string $uri): CapturedResponse
    {
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $token;
        $_SERVER['REQUEST_URI'] = $uri;
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_GET = [];
        putenv('LIFEDASH_TEST_CAPTURE=1');
        try {
            $router = new Router();
            (new ApiV1(new Auth($this->db), $this->svc))->register($router);
            $router->dispatch();
            self::fail('The route did not return JSON for ' . $uri);
        } catch (CapturedResponse $response) {
            return $response;
        }
    }
}
