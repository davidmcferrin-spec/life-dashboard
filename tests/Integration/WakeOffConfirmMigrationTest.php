<?php

declare(strict_types=1);

namespace Dashboard\Tests\Integration;

use Dashboard\Audit\AuditLog;
use Dashboard\Automation\Actions;
use Dashboard\Automation\AutomationRules;
use Dashboard\Automation\AutomationRunner;
use Dashboard\Automation\Facts;
use Dashboard\Config;
use Dashboard\DB\Schema;
use Dashboard\Support\Clock;
use Dashboard\WakeHub\WakeHubService;
use Dashboard\WakeHub\WakeHubSettings;

final class WakeOffConfirmMigrationTest extends PgsqlTestCase
{
    protected function tearDown(): void
    {
        Config::overlay('APP_SECRET', null);
        parent::tearDown();
    }

    public function testAPreExistingPowerOffRuleStillRunsAfterMigrating(): void
    {
        $this->migrate();
        Config::overlay('APP_SECRET', 'unit-test-app-secret-value');
        $this->db->execute("INSERT INTO users (username, email, password_hash, is_admin) VALUES ('ada', 'a@x', 'h', 1)");
        $user = (int) $this->db->lastInsertId();
        (new WakeHubSettings($this->db))->save($user, ['base_url' => 'http://hub.lan:9000', 'token' => 'wake-token-not-in-the-clear-99']);

        $old = [
            ['do' => 'wake', 'target' => 'roku:6', 'action' => 'off', 'just_do' => true],
            ['do' => 'if', 'cases' => [['when' => ['kind' => 'all', 'of' => []], 'steps' => [
                ['do' => 'wake', 'target' => 'samsung:2', 'action' => 'off', 'just_do' => true],
            ]]]],
        ];
        $id = (int) $this->db->fetchScalar(
            "INSERT INTO automations (user_id, name, triggers, steps) VALUES (?, 'Night off', '[]'::jsonb, ?::jsonb) RETURNING id",
            [$user, json_encode($old, JSON_THROW_ON_ERROR)]
        );
        $this->db->execute(
            "INSERT INTO automation_blocks (user_id, name, steps) VALUES (?, 'Off', ?::jsonb)",
            [$user, json_encode([['do' => 'wake', 'target' => 'android_tv:3', 'action' => 'off', 'just_do' => true]], JSON_THROW_ON_ERROR)]
        );
        $this->db->execute(
            "INSERT INTO automation_runs (automation_id, at, why, ok, status, program) VALUES (?, '2026-12-30 00:00:00', 'Run by hand', true, 'ready', ?::jsonb)",
            [$id, json_encode([['op' => 'act', 'step' => ['do' => 'wake', 'target' => 'roku:6', 'action' => 'off', 'just_do' => true]]], JSON_THROW_ON_ERROR)]
        );

        $calls = [];
        $hub = $this->hub($calls);
        $clock = new Clock('UTC');
        $runner = new AutomationRunner(
            $this->db,
            Facts::fromDatabase($this->db, $clock),
            (new Actions($this->db, $clock, $hub))->run(...)
        );
        $before = $runner->runNow($user, $id, true);
        // "Just do it" is the only consent. A step saved without the old confirm key runs too.
        self::assertSame('done', $before['status']);
        self::assertTrue($before['ok']);
        $power = array_values(array_filter($calls, static fn (array $call): bool => str_ends_with($call[1], '/power')));
        self::assertCount(2, $power);
        self::assertStringContainsString('"confirm":true', (string) $power[0][2]);

        $sql = (string) file_get_contents(Schema::pgsqlMigrationsDir() . '/0104_wake_off_confirm.sql');
        $this->db->pdo()->exec($sql);
        $this->db->pdo()->exec($sql);

        $steps = json_decode((string) $this->db->fetchScalar('SELECT steps FROM automations WHERE id = ?', [$id]), true);
        self::assertTrue($steps[0]['confirm']);
        self::assertTrue($steps[1]['cases'][0]['steps'][0]['confirm']);
        $block = json_decode((string) $this->db->fetchScalar('SELECT steps FROM automation_blocks WHERE user_id = ?', [$user]), true);
        self::assertTrue($block[0]['confirm']);
        $program = json_decode((string) $this->db->fetchScalar('SELECT program FROM automation_runs WHERE automation_id = ? AND program IS NOT NULL', [$id]), true);
        self::assertTrue($program[0]['step']['confirm']);

        $calls = [];
        $hub = $this->hub($calls);
        $runner = new AutomationRunner(
            $this->db,
            Facts::fromDatabase($this->db, $clock),
            (new Actions($this->db, $clock, $hub))->run(...)
        );
        $run = $runner->runNow($user, $id, true);
        self::assertSame('done', $run['status']);
        self::assertTrue($run['ok']);
        $power = array_values(array_filter($calls, static fn (array $call): bool => str_ends_with($call[1], '/power')));
        self::assertCount(2, $power);
        self::assertStringContainsString('"confirm":true', (string) $power[0][2]);
        self::assertStringContainsString('"confirm":true', (string) $power[1][2]);

        // Saving it again from the page drops the key that nothing reads now.
        $rules = new AutomationRules($this->db, Facts::fromDatabase($this->db, $clock));
        $rules->save($user, $id, ['name' => 'Night off', 'steps' => [$steps[0]]], static fn (string $scope): bool => true);
        $saved = $rules->find($user, $id);
        self::assertArrayNotHasKey('confirm', $saved['steps'][0]);
        self::assertTrue($saved['steps'][0]['just_do']);
    }

    public function testPowerOnOtherActionsAndMalformedRowsStayAsTheyWere(): void
    {
        $this->migrate();
        Config::overlay('APP_SECRET', 'unit-test-app-secret-value');
        $this->db->execute("INSERT INTO users (username, email, password_hash, is_admin) VALUES ('ada', 'a@x', 'h', 1)");
        $user = (int) $this->db->lastInsertId();

        $on = [['do' => 'wake', 'target' => 'roku:6', 'action' => 'on', 'just_do' => true]];
        $other = [['do' => 'notify', 'title' => 'Hi', 'web' => true, 'phone' => false, 'urgent' => false, 'pod' => false]];
        $malformed = ['not' => 'a list'];
        $junk = [1, 'x', ['do' => 'wake', 'target' => 'roku:6', 'action' => 'on']];
        $onId = (int) $this->db->fetchScalar(
            "INSERT INTO automations (user_id, name, triggers, steps) VALUES (?, 'Power on', '[]'::jsonb, ?::jsonb) RETURNING id",
            [$user, json_encode($on, JSON_THROW_ON_ERROR)]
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
            "INSERT INTO automation_blocks (user_id, name, steps) VALUES (?, 'On', ?::jsonb)",
            [$user, json_encode($on, JSON_THROW_ON_ERROR)]
        );
        $this->db->execute(
            "INSERT INTO automation_runs (automation_id, at, why, ok, status, program) VALUES (?, '2026-12-30 00:00:00', 'Run by hand', true, 'ready', ?::jsonb)",
            [$onId, json_encode([['op' => 'act', 'step' => $on[0]]], JSON_THROW_ON_ERROR)]
        );

        $before = [
            'on' => (string) $this->db->fetchScalar('SELECT steps FROM automations WHERE id = ?', [$onId]),
            'other' => (string) $this->db->fetchScalar('SELECT steps FROM automations WHERE id = ?', [$otherId]),
            'bad' => (string) $this->db->fetchScalar('SELECT steps FROM automations WHERE id = ?', [$badId]),
            'junk' => (string) $this->db->fetchScalar('SELECT steps FROM automations WHERE id = ?', [$junkId]),
            'block' => (string) $this->db->fetchScalar('SELECT steps FROM automation_blocks WHERE user_id = ?', [$user]),
            'program' => (string) $this->db->fetchScalar('SELECT program FROM automation_runs WHERE automation_id = ?', [$onId]),
        ];

        $sql = (string) file_get_contents(Schema::pgsqlMigrationsDir() . '/0104_wake_off_confirm.sql');
        $this->db->pdo()->exec($sql);

        self::assertSame($before['on'], (string) $this->db->fetchScalar('SELECT steps FROM automations WHERE id = ?', [$onId]));
        self::assertSame($before['other'], (string) $this->db->fetchScalar('SELECT steps FROM automations WHERE id = ?', [$otherId]));
        self::assertSame($before['bad'], (string) $this->db->fetchScalar('SELECT steps FROM automations WHERE id = ?', [$badId]));
        self::assertSame($before['junk'], (string) $this->db->fetchScalar('SELECT steps FROM automations WHERE id = ?', [$junkId]));
        self::assertSame($before['block'], (string) $this->db->fetchScalar('SELECT steps FROM automation_blocks WHERE user_id = ?', [$user]));
        self::assertSame($before['program'], (string) $this->db->fetchScalar('SELECT program FROM automation_runs WHERE automation_id = ?', [$onId]));
        self::assertArrayNotHasKey('confirm', json_decode($before['on'], true)[0]);
    }

    /**
     * @param list<array{0: string, 1: string, 2: ?string}> $calls
     */
    private function hub(array &$calls): WakeHubService
    {
        return new WakeHubService($this->db, new AuditLog($this->db), new WakeHubSettings($this->db), function (string $method, string $url, ?string $body) use (&$calls): array {
            $path = (string) parse_url($url, PHP_URL_PATH);
            $calls[] = [$method, $path, $body];
            if (str_ends_with($path, '/power')) {
                return ['status' => 200, 'body' => '{"ok":true}'];
            }

            return ['status' => 404, 'body' => '{"error":{"code":"not_found","message":"missing"}}'];
        });
    }
}
