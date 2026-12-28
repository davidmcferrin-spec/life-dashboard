<?php

declare(strict_types=1);

namespace Dashboard\Tests\Integration;

use Dashboard\DB\Schema;

final class HealthCanonicalMigrationTest extends PgsqlTestCase
{
    public function testCanonicalBackfillKeepsDeviceRowsAndLocalBloodPressureDays(): void
    {
        $this->migrateThrough('0080_health_connect_metrics');
        $this->db->execute(
            'INSERT INTO users (username, email, password_hash) VALUES (?, ?, ?)',
            ['david', 'david@x', 'h']
        );
        $user = (int) $this->db->lastInsertId();

        $this->db->execute(
            'INSERT INTO health_points (user_id, metric, day, value, unit, authority, provenance, dedupe_key)
             VALUES (?, ?, ?, ?, ?, ?, ?::jsonb, ?)',
            [$user, 'steps', '2026-12-08', 9000, 'count', 'health_connect', '{}', 'hc:steps:2026-12-08']
        );
        $this->db->execute(
            'INSERT INTO health_points (user_id, metric, day, value, unit, authority, provenance, dedupe_key)
             VALUES (?, ?, ?, ?, ?, ?, ?::jsonb, ?)',
            [$user, 'body', '2026-12-08', 180, 'lb', 'health_connect', '{}', 'hc:body:2026-12-08']
        );
        $this->db->execute(
            'INSERT INTO health_points (user_id, metric, day, value, unit, authority, provenance, dedupe_key)
             VALUES (?, ?, ?, ?, ?, ?, ?::jsonb, ?)',
            [$user, 'glucose', '2026-12-08', 92, 'mg/dL', 'health_connect', '{}', 'hc:glucose:2026-12-08']
        );
        $this->db->execute(
            'INSERT INTO health_points (user_id, metric, day, value, unit, authority, provenance, dedupe_key)
             VALUES (?, ?, ?, ?, ?, ?, ?::jsonb, ?)',
            [$user, 'glucose', '2026-12-08', 140, 'mg/dL', 'manual', '{}', 'manual:glucose:2026-12-08']
        );
        $this->db->execute(
            'INSERT INTO health_points (user_id, metric, day, value, unit, authority, provenance, dedupe_key)
             VALUES (?, ?, ?, ?, ?, ?, ?::jsonb, ?)',
            [$user, 'hydration', '2026-12-07', 500, 'ml', 'health_connect', '{}', 'hc:hydration:2026-12-07']
        );
        $this->db->execute(
            'INSERT INTO health_daily (user_id, day, steps, steps_authority, weight_kg, weight_authority)
             VALUES (?, ?, ?, ?, ?, ?)',
            [$user, '2026-12-08', 9000, 'health_connect', 81.647, 'health_connect']
        );
        $this->db->execute(
            'INSERT INTO fitness_profiles (user_id, start_date, safety_screen, units) VALUES (?, ?, ?, ?)',
            [$user, '2026-12-08', 'clear', 'lb']
        );
        $this->db->execute(
            'INSERT INTO fitness_days (user_id, day, steps, weight, protein_g, provenance)
             VALUES (?, ?, ?, ?, ?, ?::jsonb)',
            [$user, '2026-12-08', 9000, 180, 140, json_encode([
                'steps' => 'health_daily.steps',
                'weight' => 'health_daily.weight_kg as lb',
                'protein_g' => 'manual',
            ], JSON_THROW_ON_ERROR)]
        );
        $this->db->execute(
            'INSERT INTO blood_pressure_readings (user_id, systolic, diastolic, taken_at)
             VALUES (?, ?, ?, ?)',
            [$user, 118, 76, '2026-12-09 04:30:00']
        );

        $sql = file_get_contents(Schema::pgsqlMigrationsDir() . '/0081_health_canonical.sql');
        self::assertNotFalse($sql);
        $this->db->pdo()->exec($sql);

        $manualSteps = (int) $this->db->fetchScalar(
            'SELECT COUNT(*) FROM health_points WHERE user_id = ? AND metric = ? AND authority = ? AND day = ?',
            [$user, 'steps', 'manual', '2026-12-08']
        );
        self::assertSame(0, $manualSteps);
        $manualBody = (int) $this->db->fetchScalar(
            'SELECT COUNT(*) FROM health_points WHERE user_id = ? AND metric = ? AND authority = ? AND day = ?',
            [$user, 'body', 'manual', '2026-12-08']
        );
        self::assertSame(0, $manualBody);

        $daily = $this->db->fetchOne(
            'SELECT steps, steps_authority, weight_kg, weight_authority, extras FROM health_daily WHERE user_id = ? AND day = ?',
            [$user, '2026-12-08']
        );
        self::assertSame(9000.0, (float) $daily['steps']);
        self::assertSame('health_connect', $daily['steps_authority']);
        self::assertEqualsWithDelta(81.647, (float) $daily['weight_kg'], 0.01);
        self::assertSame('health_connect', $daily['weight_authority']);
        $extras = is_string($daily['extras']) ? json_decode($daily['extras'], true) : $daily['extras'];
        self::assertSame(92.0, (float) $extras['glucose']);
        self::assertSame(140.0, (float) $extras['protein_g']);
        self::assertSame(118.0, (float) $extras['bp_sys']);
        self::assertSame(76.0, (float) $extras['bp_dia']);

        $waterDay = $this->db->fetchOne(
            'SELECT extras FROM health_daily WHERE user_id = ? AND day = ?',
            [$user, '2026-12-07']
        );
        self::assertNotNull($waterDay);
        $waterExtras = is_string($waterDay['extras']) ? json_decode($waterDay['extras'], true) : $waterDay['extras'];
        self::assertSame(500.0, (float) $waterExtras['hydration']);

        $bpDay = (string) $this->db->fetchScalar(
            'SELECT day FROM health_points WHERE user_id = ? AND metric = ? AND dedupe_key LIKE ?',
            [$user, 'bp_sys', 'manual:bp_sys:%']
        );
        self::assertSame('2026-12-08', $bpDay);
        $utcDay = $this->db->fetchOne(
            'SELECT day FROM health_daily WHERE user_id = ? AND day = ?',
            [$user, '2026-12-09']
        );
        self::assertNull($utcDay);

        $ready = $this->db->fetchOne(
            'SELECT readiness_score, readiness_confidence FROM health_daily WHERE user_id = ? AND day = ?',
            [$user, '2026-12-08']
        );
        self::assertSame(100, (int) $ready['readiness_score']);
        self::assertEqualsWithDelta(0.33, (float) $ready['readiness_confidence'], 0.001);

        $pointCount = (int) $this->db->fetchScalar('SELECT COUNT(*) FROM health_points WHERE user_id = ?', [$user]);
        $dailyCount = (int) $this->db->fetchScalar('SELECT COUNT(*) FROM health_daily WHERE user_id = ?', [$user]);
        $this->db->pdo()->exec($sql);
        self::assertSame($pointCount, (int) $this->db->fetchScalar('SELECT COUNT(*) FROM health_points WHERE user_id = ?', [$user]));
        self::assertSame($dailyCount, (int) $this->db->fetchScalar('SELECT COUNT(*) FROM health_daily WHERE user_id = ?', [$user]));
        $again = $this->db->fetchOne(
            'SELECT steps, extras, readiness_score FROM health_daily WHERE user_id = ? AND day = ?',
            [$user, '2026-12-08']
        );
        self::assertSame(9000.0, (float) $again['steps']);
        self::assertSame(100, (int) $again['readiness_score']);
        $againExtras = is_string($again['extras']) ? json_decode($again['extras'], true) : $again['extras'];
        self::assertSame(92.0, (float) $againExtras['glucose']);
        self::assertSame(118.0, (float) $againExtras['bp_sys']);
    }

    private function migrateThrough(string $last): void
    {
        $this->db->execute("
            CREATE TABLE IF NOT EXISTS migrations (
                id     BIGINT GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
                name   VARCHAR(255) NOT NULL UNIQUE,
                ran_at TIMESTAMP(0) NOT NULL DEFAULT (now() AT TIME ZONE 'UTC')
            )
        ");
        foreach (Schema::pgsqlMigrationFiles() as $name => $file) {
            $sql = file_get_contents($file);
            self::assertNotFalse($sql);
            $this->db->pdo()->exec($sql);
            $this->db->execute('INSERT INTO migrations (name) VALUES (?)', [$name]);
            if ($name === $last) {
                return;
            }
        }
        self::fail('Migration ' . $last . ' was not found.');
    }
}
