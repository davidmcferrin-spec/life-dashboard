<?php

declare(strict_types=1);

namespace Dashboard\Tests\Integration;

use Dashboard\DB\Schema;

final class HaConfirmMigrationTest extends PgsqlTestCase
{
    public function testASavedRuleAndAnInFlightRunGetConfirmWhenItWasMissing(): void
    {
        $this->migrate();
        $this->db->execute("INSERT INTO users (username, email, password_hash, is_admin) VALUES ('ada', 'a@x', 'h', 1)");
        $user = (int) $this->db->lastInsertId();

        $old = [
            ['do' => 'home', 'entity_id' => 'lock.front', 'service' => 'lock.unlock', 'just_do' => true],
            ['do' => 'if', 'cases' => [['when' => ['kind' => 'all', 'of' => []], 'steps' => [
                ['do' => 'ha_set_state', 'entity_id' => 'input_boolean.guest', 'state' => 'on', 'just_do' => true],
            ]]], 'else' => [
                ['do' => 'home', 'entity_id' => 'light.kitchen', 'service' => 'light.turn_off', 'just_do' => true],
            ]],
        ];
        $id = (int) $this->db->fetchScalar(
            "INSERT INTO automations (user_id, name, triggers, steps) VALUES (?, 'Unlock', '[]'::jsonb, ?::jsonb) RETURNING id",
            [$user, json_encode($old, JSON_THROW_ON_ERROR)]
        );
        $this->db->execute(
            "INSERT INTO automation_blocks (user_id, name, steps) VALUES (?, 'Unlock', ?::jsonb)",
            [$user, json_encode([['do' => 'home', 'entity_id' => 'lock.front', 'service' => 'lock.unlock', 'just_do' => true]], JSON_THROW_ON_ERROR)]
        );
        $this->db->execute(
            "INSERT INTO automation_runs (automation_id, at, why, ok, status, program) VALUES (?, '2026-12-30 00:00:00', 'Run by hand', true, 'ready', ?::jsonb)",
            [$id, json_encode([['op' => 'act', 'step' => ['do' => 'home', 'entity_id' => 'lock.front', 'service' => 'lock.unlock', 'just_do' => true]]], JSON_THROW_ON_ERROR)]
        );

        $sql = (string) file_get_contents(Schema::pgsqlMigrationsDir() . '/0105_ha_confirm.sql');
        $this->db->pdo()->exec($sql);
        $this->db->pdo()->exec($sql);

        $steps = json_decode((string) $this->db->fetchScalar('SELECT steps FROM automations WHERE id = ?', [$id]), true);
        self::assertTrue($steps[0]['confirm']);
        self::assertTrue($steps[1]['cases'][0]['steps'][0]['confirm']);
        self::assertTrue($steps[1]['else'][0]['confirm']);
        $block = json_decode((string) $this->db->fetchScalar('SELECT steps FROM automation_blocks WHERE user_id = ?', [$user]), true);
        self::assertTrue($block[0]['confirm']);
        $program = json_decode((string) $this->db->fetchScalar('SELECT program FROM automation_runs WHERE automation_id = ? AND program IS NOT NULL', [$id]), true);
        self::assertTrue($program[0]['step']['confirm']);
    }

    public function testAnExplicitFalseAndMalformedRowsStayAsTheyWere(): void
    {
        $this->migrate();
        $this->db->execute("INSERT INTO users (username, email, password_hash, is_admin) VALUES ('ada', 'a@x', 'h', 1)");
        $user = (int) $this->db->lastInsertId();

        $kept = [['do' => 'home', 'entity_id' => 'lock.front', 'service' => 'lock.unlock', 'just_do' => true, 'confirm' => false]];
        $other = [['do' => 'notify', 'title' => 'Hi', 'web' => true, 'phone' => false, 'urgent' => false, 'pod' => false]];
        $malformed = ['not' => 'a list'];
        $junk = [1, 'x', ['do' => 'notify', 'title' => 'Hi']];
        $keptId = (int) $this->db->fetchScalar(
            "INSERT INTO automations (user_id, name, triggers, steps) VALUES (?, 'Keep false', '[]'::jsonb, ?::jsonb) RETURNING id",
            [$user, json_encode($kept, JSON_THROW_ON_ERROR)]
        );
        $otherId = (int) $this->db->fetchScalar(
            "INSERT INTO automations (user_id, name, triggers, steps) VALUES (?, 'Tell me', '[]'::jsonb, ?::jsonb) RETURNING id",
            [$user, json_encode($other, JSON_THROW_ON_ERROR)]
        );
        $badId = (int) $this->db->fetchScalar(
            "INSERT INTO automations (user_id, name, triggers, steps) VALUES (?, 'Broken', '[]'::jsonb, ?::jsonb) RETURNING id",
            [$user, json_encode($malformed, JSON_THROW_ON_ERROR)]
        );
        $junkId = (int) $this->db->fetchScalar(
            "INSERT INTO automations (user_id, name, triggers, steps) VALUES (?, 'Junk', '[]'::jsonb, ?::jsonb) RETURNING id",
            [$user, json_encode($junk, JSON_THROW_ON_ERROR)]
        );
        $this->db->execute(
            "INSERT INTO automation_blocks (user_id, name, steps) VALUES (?, 'Keep false', ?::jsonb)",
            [$user, json_encode($kept, JSON_THROW_ON_ERROR)]
        );
        $this->db->execute(
            "INSERT INTO automation_runs (automation_id, at, why, ok, status, program) VALUES (?, '2026-12-30 00:00:00', 'Run by hand', true, 'ready', ?::jsonb)",
            [$keptId, json_encode([['op' => 'act', 'step' => $kept[0]]], JSON_THROW_ON_ERROR)]
        );

        $before = [
            'kept' => (string) $this->db->fetchScalar('SELECT steps FROM automations WHERE id = ?', [$keptId]),
            'other' => (string) $this->db->fetchScalar('SELECT steps FROM automations WHERE id = ?', [$otherId]),
            'bad' => (string) $this->db->fetchScalar('SELECT steps FROM automations WHERE id = ?', [$badId]),
            'junk' => (string) $this->db->fetchScalar('SELECT steps FROM automations WHERE id = ?', [$junkId]),
            'block' => (string) $this->db->fetchScalar('SELECT steps FROM automation_blocks WHERE user_id = ?', [$user]),
            'program' => (string) $this->db->fetchScalar('SELECT program FROM automation_runs WHERE automation_id = ?', [$keptId]),
        ];

        $sql = (string) file_get_contents(Schema::pgsqlMigrationsDir() . '/0105_ha_confirm.sql');
        $this->db->pdo()->exec($sql);

        self::assertSame($before['kept'], (string) $this->db->fetchScalar('SELECT steps FROM automations WHERE id = ?', [$keptId]));
        self::assertSame($before['other'], (string) $this->db->fetchScalar('SELECT steps FROM automations WHERE id = ?', [$otherId]));
        self::assertSame($before['bad'], (string) $this->db->fetchScalar('SELECT steps FROM automations WHERE id = ?', [$badId]));
        self::assertSame($before['junk'], (string) $this->db->fetchScalar('SELECT steps FROM automations WHERE id = ?', [$junkId]));
        self::assertSame($before['block'], (string) $this->db->fetchScalar('SELECT steps FROM automation_blocks WHERE user_id = ?', [$user]));
        self::assertSame($before['program'], (string) $this->db->fetchScalar('SELECT program FROM automation_runs WHERE automation_id = ?', [$keptId]));
        self::assertFalse(json_decode($before['kept'], true)[0]['confirm']);
    }
}
