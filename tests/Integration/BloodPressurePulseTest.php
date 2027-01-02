<?php

declare(strict_types=1);

namespace Dashboard\Tests\Integration;

use Dashboard\Health\HealthIngest;
use Dashboard\Health\HealthLogService;
use Dashboard\Health\HealthReadings;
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

    public function testRepairClearsACopiedSystolicPulseOnNonManualRows(): void
    {
        $this->db->execute(
            'INSERT INTO health_samples (user_id, kind, source, started_at, zone_offset_minutes, value, value_min, value_max, detail, dedupe_key)
             VALUES (?, \'blood_pressure\', \'health_connect\', ?, -360, 148, 95, 148, ?::jsonb, ?)',
            [$this->user, '2026-12-18 14:00:00', json_encode(['systolic' => 148, 'diastolic' => 95, 'pulse' => 148], JSON_THROW_ON_ERROR), 'health_connect:blood_pressure:copied']
        );
        $this->db->execute(
            'INSERT INTO health_samples (user_id, kind, source, started_at, zone_offset_minutes, value, value_min, value_max, detail, dedupe_key)
             VALUES (?, \'blood_pressure\', \'manual\', ?, -360, 148, 95, 148, ?::jsonb, ?)',
            [$this->user, '2026-12-18 15:00:00', json_encode(['systolic' => 148, 'diastolic' => 95, 'pulse' => 148], JSON_THROW_ON_ERROR), 'manual:bp:keep']
        );
        $sql = (string) file_get_contents(ROOT_DIR . '/database/pgsql/0117_bp_pulse.sql');
        $this->db->pdo()->exec($sql);

        $copied = $this->db->fetchOne(
            'SELECT value_max, detail FROM health_samples WHERE user_id = ? AND dedupe_key = ?',
            [$this->user, 'health_connect:blood_pressure:copied']
        );
        $kept = $this->db->fetchOne(
            'SELECT value_max, detail FROM health_samples WHERE user_id = ? AND dedupe_key = ?',
            [$this->user, 'manual:bp:keep']
        );
        self::assertNotNull($copied);
        self::assertNull($copied['value_max']);
        $detail = is_string($copied['detail']) ? json_decode($copied['detail'], true) : $copied['detail'];
        self::assertNull($detail['pulse']);
        self::assertSame(148.0, (float) $kept['value_max']);
        $listed = $this->svc->healthLog->listBloodPressure($this->user, '2026-12-18', '2026-12-18');
        $pulses = array_column($listed['readings'], 'pulse', 'source');
        self::assertNull($pulses['health_connect']);
        self::assertSame(148, $pulses['manual']);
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
    }
}
