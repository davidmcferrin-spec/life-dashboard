<?php

declare(strict_types=1);

namespace Dashboard\Tests\Integration;

use Dashboard\Api\V1\ApiRunner;
use Dashboard\Auth\Auth;
use Dashboard\Automation\Actions;
use Dashboard\Health\HealthIngest;
use Dashboard\Health\HealthLogService;
use Dashboard\Health\HealthReadings;
use Dashboard\Support\CapturedResponse;
use Dashboard\Support\Clock;
use Dashboard\Support\NotFoundException;
use Dashboard\Support\ValidationException;
use Dashboard\Tracking\Services;
use DateTimeImmutable;
use DateTimeZone;

final class BloodPressurePulseTest extends PgsqlTestCase
{
    private Services $svc;

    private int $user;

    private int $other;

    protected function setUp(): void
    {
        parent::setUp();
        $this->migrate();
        $this->db->execute(
            'INSERT INTO users (username, email, password_hash) VALUES (?, ?, ?)',
            ['david', 'david@x', 'h']
        );
        $this->user = (int) $this->db->lastInsertId();
        $this->db->execute(
            'INSERT INTO users (username, email, password_hash) VALUES (?, ?, ?)',
            ['ann', 'ann@x', 'h']
        );
        $this->other = (int) $this->db->lastInsertId();
        $this->svc = new Services(
            $this->db,
            new Clock('America/Chicago', new DateTimeImmutable('2026-12-18 18:00:00', new DateTimeZone('UTC')))
        );
    }

    public function testImportedReadingWithoutPulseReturnsNullAndAverageIgnoresIt(): void
    {
        $ingest = new HealthIngest($this->db, $this->svc->clock, $this->svc->health);
        $ingest->ingest($this->user, [
            'source' => 'health_connect',
            'records' => [
                ['type' => 'blood_pressure', 'id' => 'bp-none', 'start' => '2026-12-18T08:00:00-06:00', 'systolic' => 148, 'diastolic' => 95],
                ['type' => 'blood_pressure', 'id' => 'bp-pulse', 'start' => '2026-12-18T09:00:00-06:00', 'systolic' => 156, 'diastolic' => 108, 'pulse' => 74],
            ],
        ]);
        $listed = $this->svc->healthLog->listBloodPressure($this->user, '2026-12-18', '2026-12-18');
        $bySys = [];
        foreach ($listed['readings'] as $row) {
            $bySys[$row['systolic']] = $row;
        }
        self::assertNull($bySys[148]['pulse']);
        self::assertSame(74, $bySys[156]['pulse']);
        self::assertSame(152.0, $listed['average']['systolic']);
        self::assertSame(74.0, $listed['average']['pulse']);

        $samples = (new HealthReadings($this->db, $this->svc->clock, $ingest))
            ->listSamples($this->user, 'blood_pressure', '2026-12-18', '2026-12-18', null, null, null, false);
        $sampleBySys = [];
        foreach ($samples['readings'] as $row) {
            $sampleBySys[(int) $row['value']] = $row;
        }
        self::assertNull($sampleBySys[148]['pulse']);
        self::assertNull($sampleBySys[148]['value_max']);
        self::assertSame(74, $sampleBySys[156]['pulse']);
    }

    public function testRepairClearsOnlyLegacyImportRowsAndBacksThemUp(): void
    {
        $this->db->execute(
            'INSERT INTO health_samples (user_id, kind, source, started_at, zone_offset_minutes, value, value_min, value_max, detail, dedupe_key)
             VALUES (?, \'blood_pressure\', \'health_connect\', ?, -360, 148, 95, 148, ?::jsonb, ?)',
            [$this->user, '2026-12-18 14:00:00', json_encode(['systolic' => 148, 'diastolic' => 95], JSON_THROW_ON_ERROR), 'health_connect:blood_pressure:copied']
        );
        $this->db->execute(
            'INSERT INTO health_samples (user_id, kind, source, started_at, zone_offset_minutes, value, value_min, value_max, detail, dedupe_key)
             VALUES (?, \'blood_pressure\', \'samsung_health\', ?, -360, 132, 84, 132, ?::jsonb, ?)',
            [$this->user, '2026-12-18 14:30:00', json_encode(['systolic' => 132, 'diastolic' => 84], JSON_THROW_ON_ERROR), 'samsung_health:blood_pressure:copied']
        );
        $this->db->execute(
            'INSERT INTO health_samples (user_id, kind, source, started_at, zone_offset_minutes, value, value_min, value_max, detail, dedupe_key)
             VALUES (?, \'blood_pressure\', \'manual\', ?, -360, 148, 95, 148, ?::jsonb, ?)',
            [$this->user, '2026-12-18 15:00:00', json_encode(['systolic' => 148, 'diastolic' => 95, 'pulse' => 148], JSON_THROW_ON_ERROR), 'manual:bp:keep']
        );
        $withings = $this->svc->healthLog->logBloodPressure($this->user, [
            'systolic' => 122,
            'diastolic' => 78,
            'pulse' => 63,
            'taken_at' => '2026-12-18 08:00:00',
            'source' => 'withings',
            'external_id' => 'w-47787',
        ]);
        $same = $this->svc->healthLog->logBloodPressure($this->user, [
            'systolic' => 148,
            'diastolic' => 90,
            'pulse' => 148,
            'taken_at' => '2026-12-18 08:10:00',
            'source' => 'withings',
            'external_id' => 'w-same',
        ]);
        $sql = (string) file_get_contents(ROOT_DIR . '/database/pgsql/0117_bp_pulse.sql');
        $this->db->pdo()->exec($sql);

        $copied = $this->db->fetchOne(
            'SELECT id, value_max, detail FROM health_samples WHERE user_id = ? AND dedupe_key = ?',
            [$this->user, 'health_connect:blood_pressure:copied']
        );
        $samsung = $this->db->fetchOne(
            'SELECT id, value_max FROM health_samples WHERE user_id = ? AND dedupe_key = ?',
            [$this->user, 'samsung_health:blood_pressure:copied']
        );
        $kept = $this->db->fetchOne(
            'SELECT value_max, detail FROM health_samples WHERE user_id = ? AND dedupe_key = ?',
            [$this->user, 'manual:bp:keep']
        );
        self::assertNotNull($copied);
        self::assertNull($copied['value_max']);
        $detail = is_string($copied['detail']) ? json_decode($copied['detail'], true) : $copied['detail'];
        self::assertArrayNotHasKey('pulse', $detail);
        self::assertNull($samsung['value_max']);
        self::assertSame(148.0, (float) $kept['value_max']);
        self::assertSame(63.0, (float) $this->db->fetchScalar('SELECT value_max FROM health_samples WHERE id = ?', [(int) $withings['reading']['id']]));
        self::assertSame(148.0, (float) $this->db->fetchScalar('SELECT value_max FROM health_samples WHERE id = ?', [(int) $same['reading']['id']]));

        $backup = $this->db->fetchOne(
            'SELECT old_value_max, old_detail_pulse, backed_up_at FROM health_bp_pulse_backup WHERE sample_id = ?',
            [(int) $copied['id']]
        );
        self::assertNotNull($backup);
        self::assertSame(148.0, (float) $backup['old_value_max']);
        self::assertNull($backup['old_detail_pulse']);
        self::assertNotNull($backup['backed_up_at']);
        self::assertSame(0, (int) $this->db->fetchScalar(
            'SELECT COUNT(*) FROM health_bp_pulse_backup WHERE sample_id IN (?, ?)',
            [(int) $withings['reading']['id'], (int) $same['reading']['id']]
        ));

        $listed = $this->svc->healthLog->listBloodPressure($this->user, '2026-12-18', '2026-12-18');
        $bySource = [];
        foreach ($listed['readings'] as $row) {
            $bySource[$row['source'] . ':' . $row['systolic']] = $row['pulse'];
        }
        self::assertNull($bySource['health_connect:148']);
        self::assertNull($bySource['samsung_health:132']);
        self::assertSame(148, $bySource['manual:148']);
        self::assertSame(63, $bySource['withings:122']);
        self::assertSame(148, $bySource['withings:148']);
    }

    public function testUpdateBloodPressureDryRunApplyClearAndIsolation(): void
    {
        $logged = $this->svc->healthLog->logBloodPressure($this->user, [
            'systolic' => 156,
            'diastolic' => 108,
            'taken_at' => '2026-12-18 08:00:00',
        ]);
        $id = (int) $logged['reading']['id'];
        self::assertNull($logged['reading']['pulse']);

        $preview = $this->svc->healthLog->updateBloodPressure($this->user, $id, ['pulse' => 74]);
        self::assertTrue($preview['dry_run']);
        self::assertSame(74, $preview['proposed']['pulse']);
        self::assertNull($this->svc->healthLog->listBloodPressure($this->user, '2026-12-18', '2026-12-18')['readings'][0]['pulse']);

        $applied = $this->svc->healthLog->updateBloodPressure($this->user, $id, [
            'pulse' => 74,
            'arm' => 'left',
            'position' => 'sitting',
            'notes' => 'cuff',
            'dry_run' => false,
        ]);
        self::assertFalse($applied['dry_run']);
        self::assertSame(74, $applied['reading']['pulse']);
        self::assertSame('left', $applied['reading']['arm']);
        self::assertNull($applied['previous']['pulse']);
        self::assertSame(74, $this->svc->healthLog->listBloodPressure($this->user, '2026-12-18', '2026-12-18')['readings'][0]['pulse']);

        $cleared = $this->svc->healthLog->updateBloodPressure($this->user, $id, ['pulse' => null, 'dry_run' => false]);
        self::assertNull($cleared['reading']['pulse']);
        self::assertSame(74.0, $cleared['reading']['previous_pulse']);

        try {
            $this->svc->healthLog->updateBloodPressure($this->other, $id, ['pulse' => 80, 'dry_run' => false]);
            self::fail('Expected the other user to miss the reading.');
        } catch (NotFoundException) {
        }
        self::assertNull($this->svc->healthLog->listBloodPressure($this->user, '2026-12-18', '2026-12-18')['readings'][0]['pulse']);

        foreach ([19, 251] as $bad) {
            try {
                $this->svc->healthLog->updateBloodPressure($this->user, $id, ['pulse' => $bad, 'dry_run' => false]);
                self::fail('Expected pulse ' . $bad . ' to be refused.');
            } catch (ValidationException $e) {
                self::assertArrayHasKey('pulse', $e->fields());
            }
        }
        $ok = $this->svc->healthLog->updateBloodPressure($this->user, $id, ['pulse' => 20, 'dry_run' => false]);
        self::assertSame(20, $ok['reading']['pulse']);
        $ok = $this->svc->healthLog->updateBloodPressure($this->user, $id, ['pulse' => 250, 'dry_run' => false]);
        self::assertSame(250, $ok['reading']['pulse']);
        $stored = $this->db->fetchOne('SELECT detail FROM health_samples WHERE id = ?', [$id]);
        $detail = is_string($stored['detail']) ? json_decode($stored['detail'], true) : $stored['detail'];
        self::assertSame(20, $detail['previous']['pulse']);
        self::assertSame('left', $detail['previous']['arm']);
    }

    public function testSamsungImportKeepsASourcePulseAndLeavesAMissingOneEmpty(): void
    {
        $ingest = new HealthIngest($this->db, $this->svc->clock, $this->svc->health);
        $ingest->ingest($this->user, [
            'source' => 'samsung_health',
            'records' => [
                ['type' => 'blood_pressure', 'id' => 's-none', 'start' => '2026-12-18T08:00:00-06:00', 'systolic' => 140, 'diastolic' => 90],
                ['type' => 'blood_pressure', 'id' => 's-pulse', 'start' => '2026-12-18T09:00:00-06:00', 'systolic' => 138, 'diastolic' => 88, 'pulse' => 71],
            ],
        ]);
        $listed = $this->svc->healthLog->listBloodPressure($this->user, '2026-12-18', '2026-12-18');
        $bySys = [];
        foreach ($listed['readings'] as $row) {
            $bySys[$row['systolic']] = $row;
        }
        self::assertNull($bySys[140]['pulse']);
        self::assertSame(71, $bySys[138]['pulse']);
    }

    public function testResyncKeepsUserCorrectionsAndTheMigrationBackup(): void
    {
        $this->db->execute(
            'INSERT INTO health_samples (user_id, kind, source, started_at, zone_offset_minutes, value, value_min, value_max, detail, dedupe_key)
             VALUES (?, \'blood_pressure\', \'health_connect\', ?, -360, 148, 95, 148, ?::jsonb, ?)',
            [$this->user, '2026-12-18 14:00:00', json_encode(['systolic' => 148, 'diastolic' => 95], JSON_THROW_ON_ERROR), 'health_connect:blood_pressure:bp-edit']
        );
        $this->db->pdo()->exec((string) file_get_contents(ROOT_DIR . '/database/pgsql/0117_bp_pulse.sql'));
        $id = (int) $this->db->fetchScalar(
            'SELECT id FROM health_samples WHERE user_id = ? AND dedupe_key = ?',
            [$this->user, 'health_connect:blood_pressure:bp-edit']
        );
        $this->svc->healthLog->updateBloodPressure($this->user, $id, [
            'pulse' => 74,
            'arm' => 'left',
            'position' => 'sitting',
            'notes' => 'cuff',
            'dry_run' => false,
        ]);
        $backup = $this->db->fetchOne(
            'SELECT old_value_max, old_detail_pulse FROM health_bp_pulse_backup WHERE sample_id = ?',
            [$id]
        );
        self::assertSame(148.0, (float) $backup['old_value_max']);

        $ingest = new HealthIngest($this->db, $this->svc->clock, $this->svc->health);
        $ingest->ingest($this->user, [
            'source' => 'health_connect',
            'records' => [
                ['type' => 'blood_pressure', 'id' => 'bp-edit', 'start' => '2026-12-18T08:00:00-06:00', 'systolic' => 148, 'diastolic' => 95],
            ],
        ]);
        $again = $this->svc->healthLog->listBloodPressure($this->user, '2026-12-18', '2026-12-18')['readings'][0];
        self::assertSame($id, $again['id']);
        self::assertSame(74, $again['pulse']);
        self::assertSame('left', $again['arm']);
        self::assertSame('sitting', $again['position']);
        self::assertSame('cuff', $again['notes']);
        $kept = $this->db->fetchOne(
            'SELECT old_value_max, old_detail_pulse FROM health_bp_pulse_backup WHERE sample_id = ?',
            [$id]
        );
        self::assertSame(148.0, (float) $kept['old_value_max']);
        self::assertNull($kept['old_detail_pulse']);
        self::assertSame(1, (int) $this->db->fetchScalar('SELECT COUNT(*) FROM health_bp_pulse_backup WHERE sample_id = ?', [$id]));
    }

    public function testBloodPressureRevisionFollowsPulseAndOtherKindsIgnoreValueMax(): void
    {
        $ingest = new HealthIngest($this->db, $this->svc->clock, $this->svc->health);
        $ingest->ingest($this->user, [
            'source' => 'health_connect',
            'records' => [
                ['type' => 'blood_pressure', 'id' => 'bp-rev', 'start' => '2026-12-18T08:00:00-06:00', 'systolic' => 140, 'diastolic' => 90, 'pulse' => 70],
                ['type' => 'oxygen_saturation', 'id' => 'spo2-rev', 'start' => '2026-12-18T08:00:00-06:00', 'percent' => 97],
            ],
        ]);
        $this->db->execute(
            'UPDATE health_samples SET value_max = 11, revised_at = NULL WHERE user_id = ? AND kind = ?',
            [$this->user, 'oxygen_sat']
        );
        $ingest->ingest($this->user, [
            'source' => 'health_connect',
            'records' => [
                ['type' => 'blood_pressure', 'id' => 'bp-rev', 'start' => '2026-12-18T08:00:00-06:00', 'systolic' => 140, 'diastolic' => 90, 'pulse' => 72],
                ['type' => 'oxygen_saturation', 'id' => 'spo2-rev', 'start' => '2026-12-18T08:00:00-06:00', 'percent' => 97],
            ],
        ]);
        $bp = $this->db->fetchOne(
            'SELECT revised_at, value_max FROM health_samples WHERE user_id = ? AND kind = ?',
            [$this->user, 'blood_pressure']
        );
        $oxy = $this->db->fetchOne(
            'SELECT revised_at, value_max FROM health_samples WHERE user_id = ? AND kind = ?',
            [$this->user, 'oxygen_sat']
        );
        self::assertNotNull($bp['revised_at']);
        self::assertSame(72.0, (float) $bp['value_max']);
        self::assertNull($oxy['revised_at']);
    }

    public function testUpdateIsAuditedOnRestMcpAndAutomation(): void
    {
        $logged = $this->svc->healthLog->logBloodPressure($this->user, [
            'systolic' => 130,
            'diastolic' => 80,
            'taken_at' => '2026-12-18 08:00:00',
        ]);
        $id = (int) $logged['reading']['id'];

        $token = $this->svc->tokens->create($this->user, 'watch', ['health:write']);
        $rest = $this->call((string) $token['token'], '/api/v1/health/blood-pressure/' . $id . '/update', 'health_blood_pressure', $id, ['pulse' => 66, 'dry_run' => false]);
        self::assertSame(200, $rest->status);
        self::assertSame(66, $rest->payload['reading']['pulse']);

        $mcp = $this->call((string) $token['token'], '/api/v1/health/blood-pressure/' . $id . '/update', 'update_blood_pressure', $id, ['pulse' => 67, 'dry_run' => false]);
        self::assertSame(200, $mcp->status);

        $preview = (new Actions($this->db, $this->svc->clock))->run($this->user, [
            'do' => 'blood_pressure_update',
            'id' => $id,
            'pulse' => 68,
        ], 'test');
        self::assertTrue($preview['dry_run']);
        self::assertSame(0, (int) $this->db->fetchScalar(
            "SELECT COUNT(*) FROM audit_events WHERE user_id = ? AND resource = ? AND actor = 'system'",
            [$this->user, '/api/v1/health/blood-pressure/' . $id . '/update']
        ));

        (new Actions($this->db, $this->svc->clock))->run($this->user, [
            'do' => 'blood_pressure_update',
            'id' => $id,
            'pulse' => 68,
            'dry_run' => false,
        ], 'test');

        $rows = $this->db->fetchAll(
            'SELECT actor, tool, resource, detail FROM audit_events WHERE user_id = ? AND resource LIKE ? ORDER BY id',
            [$this->user, '%/health/blood-pressure/' . $id . '/update']
        );
        $tools = array_column($rows, 'tool');
        self::assertContains('health_blood_pressure', $tools);
        self::assertContains('update_blood_pressure', $tools);
        self::assertContains('automation', $tools);
        foreach ($rows as $row) {
            $detail = is_string($row['detail']) ? json_decode($row['detail'], true) : $row['detail'];
            self::assertSame('blood_pressure', $detail['entity'] ?? null);
            self::assertSame($id, (int) ($detail['entity_id'] ?? 0));
        }
    }

    /**
     * @param array<string, mixed> $body
     */
    private function call(string $token, string $path, string $tool, int $id, array $body): CapturedResponse
    {
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $token;
        $_SERVER['HTTP_X_LIFEDASH_TOOL'] = $tool;
        $_SERVER['REQUEST_URI'] = $path;
        $_SERVER['REQUEST_METHOD'] = 'POST';
        putenv('LIFEDASH_TEST_CAPTURE=1');
        $runner = new ApiRunner(new Auth($this->db), $this->svc->tokens, $this->svc->audit);
        try {
            $runner->run(function (int $userId) use ($id, $body, $tool): array {
                $actor = $tool === 'update_blood_pressure' ? 'ai' : 'ai';

                return $this->svc->healthLog->updateBloodPressure($userId, $id, $body, $actor, $tool);
            }, 200, true, 'health:write');
        } catch (CapturedResponse $response) {
            return $response;
        } finally {
            unset($_SERVER['HTTP_AUTHORIZATION'], $_SERVER['HTTP_X_LIFEDASH_TOOL'], $_SERVER['REQUEST_URI'], $_SERVER['REQUEST_METHOD']);
            putenv('LIFEDASH_TEST_CAPTURE');
        }
        self::fail('expected a captured response');
    }
}
