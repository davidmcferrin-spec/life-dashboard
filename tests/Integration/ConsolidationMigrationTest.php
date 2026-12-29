<?php

declare(strict_types=1);

namespace Dashboard\Tests\Integration;

use Dashboard\DB\Schema;
use Dashboard\Health\HealthCanonical;
use Dashboard\Settings\PreferenceService;
use Dashboard\Settings\SettingsRegistry;
use Dashboard\Support\Clock;
use Dashboard\Tracking\Services;

final class ConsolidationMigrationTest extends PgsqlTestCase
{
    public function testHealthBriefAndSettingsBackfillMatchLegacyRows(): void
    {
        $this->migrateThrough('0082_health_display');
        $this->db->execute(
            'INSERT INTO users (username, email, password_hash) VALUES (?, ?, ?)',
            ['david', 'david@x', 'h']
        );
        $user = (int) $this->db->lastInsertId();

        $this->db->execute(
            'INSERT INTO blood_pressure_readings (user_id, systolic, diastolic, pulse, taken_at, arm, notes)
             VALUES (?, ?, ?, ?, ?, ?, ?)',
            [$user, 122, 78, 64, '2026-12-08 14:00:00', 'left', 'rested']
        );
        $this->db->execute(
            'INSERT INTO meal_logs (user_id, eaten_on, meal_type, description, items, eaten_out, place, cost)
             VALUES (?, ?, ?, ?, ?::jsonb, ?::boolean, ?, ?)',
            [$user, '2026-12-08', 'lunch', 'Soup', '[{"name":"soup","quantity":null}]', 'true', 'Cafe', 11.5]
        );
        $metricId = (int) $this->db->fetchScalar(
            'INSERT INTO metrics (user_id, key, name, kind, unit) VALUES (?, ?, ?, ?, ?) RETURNING id',
            [$user, 'steps', 'Steps', 'number', 'count']
        );
        $this->db->execute(
            'INSERT INTO datapoints (metric_id, user_id, ts, local_date, value, note, source)
             VALUES (?, ?, ?, ?, ?, ?, ?)',
            [$metricId, $user, '2026-12-08 12:00:00', '2026-12-08', 4321, 'walked', 'manual']
        );
        $this->db->execute(
            'INSERT INTO fitness_days (user_id, day, steps, protein_g, weight, provenance)
             VALUES (?, ?, ?, ?, ?, ?::jsonb)',
            [$user, '2026-12-07', 5100, 130, 180, '{"steps":"manual","protein_g":"manual","weight":"manual"}']
        );
        $this->db->execute(
            'INSERT INTO health_points (user_id, metric, day, value, unit, authority, provenance, dedupe_key)
             VALUES (?, \'steps\', \'2026-12-08\', 9000, \'count\', \'health_connect\', \'{}\'::jsonb, ?)',
            [$user, 'hc:steps:2026-12-08']
        );
        $this->db->execute(
            'INSERT INTO health_daily (user_id, day, steps, steps_authority)
             VALUES (?, \'2026-12-08\', 9000, \'health_connect\')',
            [$user]
        );
        $sourceId = (int) $this->db->fetchScalar(
            'INSERT INTO digest_sources (user_id, product, label, url) VALUES (?, ?, ?, ?) RETURNING id',
            [$user, 'grok', 'Grok', 'https://example.com/grok-notes']
        );
        $entryId = (int) $this->db->fetchScalar(
            'INSERT INTO digest_entries (user_id, source_id, entry_key, title, url, summary, content_hash)
             VALUES (?, ?, ?, ?, ?, ?, ?) RETURNING id',
            [$user, $sourceId, 'n1', 'Harbor', 'https://example.com/n1', 'A note.', str_repeat('a', 64)]
        );
        $topicId = (int) $this->db->fetchScalar(
            'INSERT INTO digest_topics (user_id, slug, label) VALUES (?, ?, ?) RETURNING id',
            [$user, 'harbor', 'Harbor']
        );
        $this->db->execute(
            'INSERT INTO digest_entry_topics (user_id, entry_id, topic_id) VALUES (?, ?, ?)',
            [$user, $entryId, $topicId]
        );
        $this->db->execute(
            'INSERT INTO morning_briefs (user_id, body) VALUES (?, ?)',
            [$user, 'Morning body']
        );
        $this->db->execute(
            'INSERT INTO health_briefs (user_id, day, body) VALUES (?, ?, ?)',
            [$user, '2026-12-08', 'Health body']
        );
        $this->db->execute(
            'INSERT INTO user_preferences (user_id, pref_key, pref_value) VALUES (?, ?, ?)',
            [$user, 'theme', 'dark']
        );
        $this->db->execute(
            'INSERT INTO money_user_options (user_id, stale_hours, groceries_weekly, eating_out_weekly)
             VALUES (?, ?, ?, ?)',
            [$user, 12, 90, 40]
        );
        $this->db->execute(
            'INSERT INTO fitness_profiles (user_id, start_date, safety_screen, units) VALUES (?, ?, ?, ?)',
            [$user, '2026-12-01', 'clear', 'lb']
        );

        foreach (['0083_health_sot', '0084_digests_unify', '0085_settings_registry'] as $name) {
            $sql = file_get_contents(Schema::pgsqlMigrationsDir() . '/' . $name . '.sql');
            self::assertNotFalse($sql);
            $this->db->pdo()->exec($sql);
            $this->db->pdo()->exec($sql);
        }

        self::assertSame(
            1,
            (int) $this->db->fetchScalar(
                "SELECT COUNT(*) FROM health_samples WHERE user_id = ? AND kind = 'blood_pressure' AND dedupe_key LIKE 'manual:bp:%'",
                [$user]
            )
        );
        $bp = $this->db->fetchOne(
            "SELECT value, value_min, detail FROM health_samples WHERE user_id = ? AND kind = 'blood_pressure'",
            [$user]
        );
        self::assertSame(122.0, (float) $bp['value']);
        self::assertSame(78.0, (float) $bp['value_min']);
        $detail = is_string($bp['detail']) ? json_decode($bp['detail'], true) : $bp['detail'];
        self::assertSame('left', $detail['arm']);
        self::assertSame('rested', $detail['notes']);

        self::assertSame(
            (int) $this->db->fetchScalar('SELECT COUNT(*) FROM meal_logs WHERE user_id = ?', [$user]),
            (int) $this->db->fetchScalar("SELECT COUNT(*) FROM health_samples WHERE user_id = ? AND kind = 'meal'", [$user])
        );
        $meal = $this->db->fetchOne(
            "SELECT detail FROM health_samples WHERE user_id = ? AND kind = 'meal'",
            [$user]
        );
        $mealDetail = is_string($meal['detail']) ? json_decode($meal['detail'], true) : $meal['detail'];
        self::assertSame('Soup', $mealDetail['description']);
        self::assertSame(11.5, (float) $mealDetail['cost']);

        self::assertSame(
            4321.0,
            (float) $this->db->fetchScalar(
                "SELECT value FROM health_points WHERE user_id = ? AND dedupe_key = 'manual:steps:2026-12-08'",
                [$user]
            )
        );
        self::assertSame(
            5100.0,
            (float) $this->db->fetchScalar(
                "SELECT value FROM health_points WHERE user_id = ? AND metric = 'steps' AND day = '2026-12-07'",
                [$user]
            )
        );
        self::assertSame(
            130.0,
            (float) $this->db->fetchScalar(
                "SELECT value FROM health_points WHERE user_id = ? AND metric = 'protein_g' AND day = '2026-12-07'",
                [$user]
            )
        );
        $shared = $this->db->fetchOne(
            "SELECT steps, steps_authority, extras FROM health_daily WHERE user_id = ? AND day = '2026-12-08'",
            [$user]
        );
        self::assertSame(4321.0, (float) $shared['steps']);
        self::assertSame('manual', $shared['steps_authority']);
        $extras = is_string($shared['extras']) ? json_decode($shared['extras'], true) : $shared['extras'];
        self::assertSame(122.0, (float) $extras['bp_sys']);
        self::assertSame(78.0, (float) $extras['bp_dia']);
        $fitnessOnly = $this->db->fetchOne(
            "SELECT steps, steps_authority, weight_kg, weight_authority, readiness_score, readiness_confidence
             FROM health_daily WHERE user_id = ? AND day = '2026-12-07'",
            [$user]
        );
        self::assertNotNull($fitnessOnly);
        self::assertSame(5100.0, (float) $fitnessOnly['steps']);
        self::assertSame('manual', $fitnessOnly['steps_authority']);
        self::assertSame('manual', $fitnessOnly['weight_authority']);
        self::assertEqualsWithDelta(81.647, (float) $fitnessOnly['weight_kg'], 0.01);
        self::assertSame(64, (int) $fitnessOnly['readiness_score']);
        self::assertEqualsWithDelta(0.33, (float) $fitnessOnly['readiness_confidence'], 0.001);

        self::assertSame(
            (int) $this->db->fetchScalar('SELECT COUNT(*) FROM digest_entries WHERE user_id = ?', [$user]),
            (int) $this->db->fetchScalar("SELECT COUNT(*) FROM digests WHERE user_id = ? AND kind = 'grok'", [$user])
        );
        $grok = $this->db->fetchOne(
            "SELECT title, summary, legacy_id FROM digests WHERE user_id = ? AND kind = 'grok'",
            [$user]
        );
        self::assertSame('Harbor', $grok['title']);
        self::assertSame('A note.', $grok['summary']);
        self::assertSame($entryId, (int) $grok['legacy_id']);
        self::assertSame(
            1,
            (int) $this->db->fetchScalar(
                'SELECT COUNT(*) FROM digest_entry_topics WHERE user_id = ? AND digest_id IS NOT NULL',
                [$user]
            )
        );
        self::assertSame(
            'Morning body',
            (string) $this->db->fetchScalar("SELECT body FROM digests WHERE user_id = ? AND kind = 'morning'", [$user])
        );
        self::assertSame(
            'Health body',
            (string) $this->db->fetchScalar("SELECT body FROM digests WHERE user_id = ? AND kind = 'health'", [$user])
        );

        self::assertSame(
            'dark',
            (string) $this->db->fetchScalar(
                "SELECT value_text FROM settings_registry WHERE user_id = ? AND setting_key = 'theme'",
                [$user]
            )
        );
        $money = json_decode((string) $this->db->fetchScalar(
            "SELECT value_text FROM settings_registry WHERE user_id = ? AND setting_key = 'money.options'",
            [$user]
        ), true);
        self::assertSame(12, (int) $money['stale_hours']);
        self::assertSame(90.0, (float) $money['groceries_weekly']);
        $fit = json_decode((string) $this->db->fetchScalar(
            "SELECT value_text FROM settings_registry WHERE user_id = ? AND setting_key = 'fitness.profile'",
            [$user]
        ), true);
        self::assertSame('lb', $fit['units']);

        $mismatch = (int) $this->db->fetchScalar(
            "SELECT COALESCE(SUM(mismatches), 0) FROM consolidation_integrity WHERE migration IN ('0083_health_sot', '0084_digests_unify', '0085_settings_registry')"
        );
        self::assertSame(0, $mismatch);
    }

    public function testCanonicalWritesKeepManualWinsAndBriefShapes(): void
    {
        $this->migrate();
        $this->db->execute(
            'INSERT INTO users (username, email, password_hash) VALUES (?, ?, ?)',
            ['david', 'david@x', 'h']
        );
        $user = (int) $this->db->lastInsertId();
        $clock = new Clock('America/Chicago');
        $svc = new Services($this->db, $clock);
        $logs = $svc->healthLog;

        $meal = $logs->logMeal($user, [
            'date' => '2026-12-08',
            'meal_type' => 'dinner',
            'description' => 'Rice',
            'eaten_out' => false,
        ]);
        self::assertSame('Rice', $meal['meal']['description']);
        self::assertSame(0, (int) $this->db->fetchScalar('SELECT COUNT(*) FROM meal_logs WHERE user_id = ?', [$user]));
        self::assertSame(
            1,
            (int) $this->db->fetchScalar("SELECT COUNT(*) FROM health_samples WHERE user_id = ? AND kind = 'meal'", [$user])
        );

        $reading = $logs->logBloodPressure($user, [
            'systolic' => 118,
            'diastolic' => 76,
            'taken_at' => '2026-12-08 15:00:00',
        ]);
        self::assertSame(118, $reading['reading']['systolic']);
        self::assertSame(0, (int) $this->db->fetchScalar('SELECT COUNT(*) FROM blood_pressure_readings WHERE user_id = ?', [$user]));

        (new HealthCanonical($this->db, $clock))->put($user, 'steps', '2026-12-08', 9000, 'count', 'health_connect', null, 'hc:steps:2026-12-08');
        (new HealthCanonical($this->db, $clock))->put($user, 'steps', '2026-12-08', 6400, 'count', 'manual');
        self::assertSame(6400.0, (new HealthCanonical($this->db, $clock))->value($user, 'steps', '2026-12-08'));

        $prefs = new PreferenceService($this->db);
        $prefs->set($user, 'theme', 'light');
        self::assertSame('light', $prefs->get($user, 'theme'));
        self::assertSame(0, (int) $this->db->fetchScalar('SELECT COUNT(*) FROM user_preferences WHERE user_id = ?', [$user]));

        $secret = str_repeat('A', 48);
        (new SettingsRegistry($this->db))->setUser($user, 'sheet_key', $secret, 'prefs', 'secret');
        $stored = $this->db->fetchOne(
            "SELECT value_type, value_text, value_encrypted FROM settings_registry WHERE user_id = ? AND setting_key = 'sheet_key'",
            [$user]
        );
        self::assertSame('secret', $stored['value_type']);
        self::assertNull($stored['value_text']);
        self::assertSame($secret, $stored['value_encrypted']);

        $health = $svc->health;
        $health->logBody($user, ['weight_lb' => 180, 'day' => '2026-12-08']);
        $brief = $health->brief($user)['brief'];
        self::assertNotNull($brief);
        self::assertSame('2026-12-08', $brief['day']);
        self::assertSame(0, (int) $this->db->fetchScalar('SELECT COUNT(*) FROM health_briefs WHERE user_id = ?', [$user]));

        $morning = $svc->briefs;
        $composed = $morning->compose($user);
        self::assertNotSame('', $composed['brief']['body']);
        self::assertSame(0, (int) $this->db->fetchScalar('SELECT COUNT(*) FROM morning_briefs WHERE user_id = ?', [$user]));
        self::assertGreaterThan(0, (int) $this->db->fetchScalar("SELECT COUNT(*) FROM digests WHERE user_id = ? AND kind = 'morning'", [$user]));
    }

    public function testNewMealPointDoesNotCollideWithBackfilledMealLogId(): void
    {
        $this->migrateThrough('0082_health_display');
        $this->db->execute(
            'INSERT INTO users (username, email, password_hash) VALUES (?, ?, ?)',
            ['david', 'david@x', 'h']
        );
        $user = (int) $this->db->lastInsertId();
        $this->db->execute(
            'INSERT INTO meal_logs (id, user_id, eaten_on, meal_type, description)
             VALUES (6, ?, ?, ?, ?)',
            [$user, '2026-12-08', 'lunch', 'Soup']
        );
        $sql = file_get_contents(Schema::pgsqlMigrationsDir() . '/0083_health_sot.sql');
        self::assertNotFalse($sql);
        $this->db->pdo()->exec($sql);
        $this->db->execute(
            "SELECT setval(pg_get_serial_sequence('health_samples', 'id'), 5, true)"
        );

        $clock = new Clock('America/Chicago');
        $meal = (new Services($this->db, $clock))->healthLog->logMeal($user, [
            'date' => '2026-12-09',
            'meal_type' => 'dinner',
            'description' => 'Rice',
        ]);
        self::assertSame(6, $meal['meal']['id']);
        self::assertSame(
            1,
            (int) $this->db->fetchScalar(
                "SELECT COUNT(*) FROM health_points WHERE user_id = ? AND dedupe_key = 'manual:meal-log:6'",
                [$user]
            )
        );
        self::assertSame(
            'Rice',
            (string) $this->db->fetchScalar(
                "SELECT note FROM health_points WHERE user_id = ? AND dedupe_key = 'manual:meal-sample:6'",
                [$user]
            )
        );
    }

    public function testDatapointNoteFillsABlankCanonicalNoteOnce(): void
    {
        $this->migrateThrough('0080_health_connect_metrics');
        $this->db->execute(
            'INSERT INTO users (username, email, password_hash) VALUES (?, ?, ?)',
            ['david', 'david@x', 'h']
        );
        $user = (int) $this->db->lastInsertId();
        $metricId = (int) $this->db->fetchScalar(
            'INSERT INTO metrics (user_id, key, name, kind, unit) VALUES (?, ?, ?, ?, ?) RETURNING id',
            [$user, 'steps', 'Steps', 'number', 'count']
        );
        $this->db->execute(
            'INSERT INTO datapoints (metric_id, user_id, ts, local_date, value, note, source)
             VALUES (?, ?, ?, ?, ?, ?, ?)',
            [$metricId, $user, '2026-12-08 12:00:00', '2026-12-08', 4321, 'walked', 'manual']
        );
        foreach (['0081_health_canonical', '0082_health_display'] as $name) {
            $prior = file_get_contents(Schema::pgsqlMigrationsDir() . '/' . $name . '.sql');
            self::assertNotFalse($prior);
            $this->db->pdo()->exec($prior);
        }
        self::assertNull($this->db->fetchScalar(
            "SELECT note FROM health_points WHERE user_id = ? AND dedupe_key = 'manual:steps:2026-12-08'",
            [$user]
        ));

        $sql = file_get_contents(Schema::pgsqlMigrationsDir() . '/0083_health_sot.sql');
        self::assertNotFalse($sql);
        $this->db->pdo()->exec($sql);
        self::assertSame(
            'walked',
            (string) $this->db->fetchScalar(
                "SELECT note FROM health_points WHERE user_id = ? AND dedupe_key = 'manual:steps:2026-12-08'",
                [$user]
            )
        );
        $before = $this->db->fetchOne(
            "SELECT xmin::text AS xmin, note FROM health_points WHERE user_id = ? AND dedupe_key = 'manual:steps:2026-12-08'",
            [$user]
        );
        $this->db->pdo()->exec($sql);
        $after = $this->db->fetchOne(
            "SELECT xmin::text AS xmin, note FROM health_points WHERE user_id = ? AND dedupe_key = 'manual:steps:2026-12-08'",
            [$user]
        );
        self::assertSame('walked', $after['note']);
        self::assertSame($before['xmin'], $after['xmin']);
    }

    public function testSecretKeysStayEncryptedAndLongPlainPrefsStayPlain(): void
    {
        $this->migrateThrough('0082_health_display');
        $this->db->execute(
            'INSERT INTO users (username, email, password_hash) VALUES (?, ?, ?)',
            ['david', 'david@x', 'h']
        );
        $user = (int) $this->db->lastInsertId();
        \Dashboard\Config::overlay('APP_SECRET', 'consolidation-secret-consolidation');
        $empty = \Dashboard\CloudStorage\CredentialCrypto::encryptJson([]);
        self::assertSame(40, strlen($empty));
        $long = str_repeat('theme-token-', 6);
        self::assertGreaterThan(40, strlen($long));
        $this->db->execute(
            'INSERT INTO user_preferences (user_id, pref_key, pref_value) VALUES (?, ?, ?), (?, ?, ?)',
            [$user, 'homelab', $empty, $user, 'theme', $long]
        );
        foreach (['0083_health_sot', '0084_digests_unify', '0085_settings_registry'] as $name) {
            $sql = file_get_contents(Schema::pgsqlMigrationsDir() . '/' . $name . '.sql');
            self::assertNotFalse($sql);
            $this->db->pdo()->exec($sql);
        }
        $secret = $this->db->fetchOne(
            "SELECT value_type, value_text, value_encrypted FROM settings_registry WHERE user_id = ? AND setting_key = 'homelab'",
            [$user]
        );
        self::assertSame('secret', $secret['value_type']);
        self::assertNull($secret['value_text']);
        self::assertSame($empty, $secret['value_encrypted']);
        $plain = $this->db->fetchOne(
            "SELECT value_type, value_text, value_encrypted FROM settings_registry WHERE user_id = ? AND setting_key = 'theme'",
            [$user]
        );
        self::assertSame('string', $plain['value_type']);
        self::assertSame($long, $plain['value_text']);
        self::assertNull($plain['value_encrypted']);

        (new \Dashboard\Homelab\Settings($this->db))->save($user, 'sonarr', [
            'enabled' => false,
            'base_url' => '',
            'api_key' => '',
        ]);
        $saved = $this->db->fetchOne(
            "SELECT value_type, value_encrypted FROM settings_registry WHERE user_id = ? AND setting_key = 'homelab'",
            [$user]
        );
        self::assertSame('secret', $saved['value_type']);
        self::assertNotSame('', (string) $saved['value_encrypted']);
        \Dashboard\Config::overlay('APP_SECRET', null);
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
