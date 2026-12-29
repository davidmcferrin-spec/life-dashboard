<?php

declare(strict_types=1);

namespace Dashboard\Tests\Integration;

use Dashboard\Api\V1\ApiV1;
use Dashboard\Audit\ToolUsage;
use Dashboard\Auth\Auth;
use Dashboard\Router\Router;
use Dashboard\Support\CapturedResponse;
use Dashboard\Support\ValidationException;
use Dashboard\Tracking\Services;

final class ToolUsageTest extends PgsqlTestCase
{
    private int $user;
    private Services $svc;

    protected function setUp(): void
    {
        parent::setUp();
        $this->migrate();
        $this->db->execute(
            'INSERT INTO users (username, email, password_hash, is_admin) VALUES (?, ?, ?, ?)',
            ['usage', 'usage@example.com', 'h', 1]
        );
        $this->user = (int) $this->db->lastInsertId();
        $this->svc = Services::fromDatabase($this->db);
    }

    protected function tearDown(): void
    {
        putenv('LIFEDASH_TEST_CAPTURE');
        unset($_SERVER['HTTP_AUTHORIZATION'], $_SERVER['HTTP_X_LIFEDASH_TOOL'], $_SERVER['REQUEST_URI'], $_SERVER['REQUEST_METHOD'], $_GET);
        parent::tearDown();
    }

    public function testAuditReadsNeedTheAuditScope(): void
    {
        $narrow = (string) $this->svc->tokens->create($this->user, 'narrow', ['todos:read'])['token'];
        $audit = (string) $this->svc->tokens->create($this->user, 'auditor', ['audit:read'])['token'];
        foreach (['/api/v1/audit', '/api/v1/audit/presence', '/api/v1/audit/usage'] as $path) {
            $refused = $this->call($narrow, $path, 'peek');
            self::assertSame(403, $refused->status, $path);
            self::assertStringContainsString('audit:read', (string) $refused->payload['error']);
            self::assertSame(200, $this->call($audit, $path, 'peek')->status, $path);
        }
    }

    public function testCallsAreCountedByToolAndKey(): void
    {
        $tasks = (string) $this->svc->tokens->create($this->user, 'tasks', ['todos:read'])['token'];
        $phone = (string) $this->svc->tokens->create($this->user, 'phone', ['timers:read'])['token'];
        $audit = (string) $this->svc->tokens->create($this->user, 'auditor', ['audit:read'])['token'];
        $this->call($tasks, '/api/v1/todos/items', 'list_todos');
        $this->call($tasks, '/api/v1/todos/items', 'list_todos');
        self::assertSame(403, $this->call($tasks, '/api/v1/timers', 'list_timers')->status);
        $this->call($phone, '/api/v1/timers', null);
        $this->call($tasks, '/api/v1/agent-prompt', 'auth');

        $report = $this->call($audit, '/api/v1/audit/usage?days=7', 'tool_usage')->payload;
        self::assertSame(['calls' => 4, 'failed' => 1, 'tools' => 3, 'tokens' => 2], $report['totals']);
        self::assertSame(['tasks', 'phone'], array_column($report['tokens'], 'name'));
        self::assertSame(['list_todos', 'tasks', 2, 0], $this->row($report['tools'], 'list_todos'));
        self::assertSame(['list_timers', 'tasks', 1, 1], $this->row($report['tools'], 'list_timers'));
        self::assertSame(['api:timers', 'phone', 1, 0], $this->row($report['tools'], 'api:timers'));

        $one = $this->svc->usage->report($this->user, 7, 'list_todos');
        self::assertSame(2, $one['totals']['calls']);
    }

    public function testARevokedKeyKeepsItsHistoryAndAnotherUserSeesNothing(): void
    {
        $id = (int) $this->svc->tokens->create($this->user, 'old', ['todos:read'])['id'];
        $this->svc->usage->count($this->user, 'list_todos', 'token', $id, 'old', false);
        $this->db->execute('UPDATE api_tokens SET revoked_at = now() WHERE id = ?', [$id]);
        $this->db->execute(
            "INSERT INTO tool_usage (user_id, used_on, tool, principal_kind, principal_id, principal_name, calls, last_used_at)
             VALUES (?, (now() AT TIME ZONE 'UTC')::date - 40, 'list_todos', 'token', ?, 'old', 9, (now() AT TIME ZONE 'UTC') - INTERVAL '40 days')",
            [$this->user, $id]
        );
        $month = $this->svc->usage->report($this->user);
        self::assertSame(1, $month['totals']['calls']);
        self::assertFalse($month['tokens'][0]['active']);
        self::assertSame(10, $this->svc->usage->report($this->user, 90)['totals']['calls']);
        self::assertSame(0, $this->svc->usage->report($this->user + 1)['totals']['calls']);

        $this->expectException(ValidationException::class);
        $this->svc->usage->report($this->user, 0);
    }

    public function testTheMigrationCountsWhatTheAuditLogAlreadyHolds(): void
    {
        $id = (int) $this->svc->tokens->create($this->user, 'desk', ['todos:read'])['id'];
        $this->db->execute(
            "INSERT INTO oauth_clients (user_id, client_id, client_name, redirect_uris) VALUES (?, 'c1', 'Chat', '[]')",
            [$this->user]
        );
        $client = (int) $this->db->lastInsertId();
        $rows = [[$id, 'desk'], [$id, 'desk'], [900001, 'Chat'], [900002, 'Chat'], [900003, 'Gone']];
        foreach ($rows as [$token, $name]) {
            $this->svc->audit->record($this->user, 'ai', 'list_todos', 'GET', '/api/v1/todos/items', ['token_id' => $token, 'token_name' => $name]);
        }
        $sql = (string) file_get_contents(dirname(__DIR__, 2) . '/database/pgsql/0093_tool_usage.sql');
        $copies = explode('INSERT INTO', substr($sql, (int) strpos($sql, 'INSERT INTO')));
        foreach ([1, 1, 2, 2] as $part) {
            $this->db->execute('INSERT INTO' . $copies[$part]);
        }
        $report = $this->svc->usage->report($this->user);
        self::assertSame(4, $report['totals']['calls']);
        $keys = array_column($report['tokens'], 'calls', 'key');
        ksort($keys);
        self::assertSame(['oauth:' . $client => 2, 'token:' . $id => 2], $keys);
    }

    public function testACallWithNoToolNameCountsUnderTheAreaItCalled(): void
    {
        self::assertSame('list_todos', ToolUsage::label('List_Todos', '/api/v1/todos/items'));
        self::assertSame('api:timers', ToolUsage::label(null, '/api/v1/timers/12/stop'));
        self::assertSame('api:todos', ToolUsage::label('<script>', '/api/v1/todos/items'));
        self::assertSame('api:other', ToolUsage::label(null, '/api/v1/%00'));
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<mixed>
     */
    private function row(array $rows, string $tool): array
    {
        foreach ($rows as $row) {
            if ($row['tool'] === $tool) {
                return [$row['tool'], $row['token'], $row['calls'], $row['failed']];
            }
        }
        self::fail('No row for ' . $tool);
    }

    private function call(string $token, string $uri, ?string $tool): CapturedResponse
    {
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $token;
        unset($_SERVER['HTTP_X_LIFEDASH_TOOL']);
        if ($tool !== null) {
            $_SERVER['HTTP_X_LIFEDASH_TOOL'] = $tool;
        }
        $_SERVER['REQUEST_URI'] = $uri;
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_GET = [];
        parse_str((string) parse_url($uri, PHP_URL_QUERY), $_GET);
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
