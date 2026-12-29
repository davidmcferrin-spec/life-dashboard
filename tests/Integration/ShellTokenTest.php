<?php

declare(strict_types=1);

namespace Dashboard\Tests\Integration;

use Dashboard\Api\V1\ApiRunner;
use Dashboard\Api\V1\ApiV1;
use Dashboard\Assist\FactAccess;
use Dashboard\Auth\Auth;
use Dashboard\Home\HomeBriefing;
use Dashboard\Router\Router;
use Dashboard\Settings\ToolSettings;
use Dashboard\Shell\Palette;
use Dashboard\Support\CapturedResponse;
use Dashboard\Support\ForbiddenException;
use Dashboard\Tracking\Services;

final class ShellTokenTest extends PgsqlTestCase
{
    private int $user;
    private Services $svc;

    protected function setUp(): void
    {
        parent::setUp();
        $this->migrate();
        $this->db->execute(
            'INSERT INTO users (username, email, password_hash, is_admin) VALUES (?, ?, ?, ?)',
            ['shell', 'shell@example.com', 'h', 1]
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

    public function testHomeReadTokenDoesNotSeeHostOrHomelab(): void
    {
        $token = $this->svc->tokens->create($this->user, 'home', ['home:read']);
        $brief = $this->dispatch((string) $token['token'], 'GET', '/api/v1/home/briefing');
        self::assertSame(200, $brief->status);
        $names = array_column($brief->payload['servers'] ?? [], 'name');
        self::assertNotContains('Dashboard', $names);
        self::assertNotContains('Local AI', $names);
        self::assertNotContains('Unraid', $names);
        self::assertNotContains('Media server', $names);
        self::assertNotContains('Plex', $names);
        self::assertNull($brief->payload['rings']['todos'] ?? null);
        self::assertNull($brief->payload['money'] ?? null);

        $admin = HomeBriefing::fromDatabase($this->db)->assemble($this->user, true, FactAccess::session(true));
        self::assertIsArray($admin['servers']);
    }

    public function testPaletteAskUsesTokenScopes(): void
    {
        $src = (string) file_get_contents(SRC_DIR . '/Shell/Palette.php');
        self::assertStringContainsString('ask($userId, $q, \'command\', $access)', $src);
        self::assertStringNotContainsString('FactAccess::session($admin)', $src);
        $token = $this->svc->tokens->create($this->user, 'search', ['search:read']);
        $asked = $this->dispatch((string) $token['token'], 'GET', '/api/v1/search/palette?q=host&ask=1');
        self::assertSame(200, $asked->status);
        self::assertIsArray($asked->payload);
    }

    public function testPaletteActRequiresDomainWriteScopes(): void
    {
        $search = $this->svc->tokens->create($this->user, 'search-write', ['search:write']);
        $runner = new ApiRunner(new Auth($this->db), $this->svc->tokens, $this->svc->audit);
        foreach (['add_todo', 'move_overdue_friday', 'save_note'] as $id) {
            $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $search['token'];
            $_SERVER['HTTP_X_LIFEDASH_TOOL'] = 'palette_act';
            $_SERVER['REQUEST_URI'] = '/api/v1/search/palette';
            $_SERVER['REQUEST_METHOD'] = 'POST';
            putenv('LIFEDASH_TEST_CAPTURE=1');
            try {
                $runner->run(function (int $userId) use ($runner, $id): array {
                    return Palette::fromDatabase($this->db)->act($userId, ['id' => $id, 'title' => 'Nope'], $runner->grantedScopes());
                }, 200, true);
                self::fail($id . ' should be forbidden');
            } catch (CapturedResponse $response) {
                self::assertSame(403, $response->status, $id);
            } catch (ForbiddenException) {
                self::fail($id . ' threw before the runner mapped 403');
            }
        }

        $writer = $this->svc->tokens->create($this->user, 'todo-write', ['search:write', 'todos:write']);
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $writer['token'];
        $_SERVER['REQUEST_URI'] = '/api/v1/search/palette';
        $_SERVER['REQUEST_METHOD'] = 'POST';
        try {
            $runner->run(function (int $userId) use ($runner): array {
                return Palette::fromDatabase($this->db)->act($userId, ['id' => 'add_todo', 'title' => 'Allowed todo'], $runner->grantedScopes());
            }, 200, true);
            self::fail('expected a captured response');
        } catch (CapturedResponse $ok) {
            self::assertSame(200, $ok->status);
            self::assertTrue($ok->payload['ok']);
        }
    }

    public function testHealthToolSettingsRejectStarAndLifeWrite(): void
    {
        $star = $this->svc->tokens->create($this->user, 'star', ['*']);
        $denied = $this->dispatch((string) $star['token'], 'POST', '/api/v1/settings/tool/health');
        self::assertSame(403, $denied->status);

        $life = $this->svc->tokens->create($this->user, 'life', ['life:read', 'life:write']);
        $blocked = $this->dispatch((string) $life['token'], 'GET', '/api/v1/settings/tool/health');
        self::assertSame(403, $blocked->status);

        $health = $this->svc->tokens->create($this->user, 'health', ['health:read', 'health:write']);
        $ok = $this->dispatch((string) $health['token'], 'GET', '/api/v1/settings/tool/health');
        self::assertSame(200, $ok->status);
        self::assertContains('goal_steps', array_column($ok->payload['fields'] ?? [], 'name'));
    }

    public function testMoneyAndClockDrawersRoundTripHubStores(): void
    {
        $tool = new ToolSettings($this->db);
        $money = $tool->get($this->user, 'money');
        self::assertContains('groceries_weekly', array_column($money['fields'], 'name'));
        $saved = $tool->save($this->user, 'money', [
            'stale_hours' => 12,
            'groceries_weekly' => 80,
            'eating_out_weekly' => 40,
        ]);
        self::assertSame(12, $saved['values']['stale_hours']);
        $clock = $tool->save($this->user, 'clock', [
            'timezone' => 'America/Chicago',
            'format' => '24h',
            'show_seconds' => false,
            'font' => 'inconsolata',
        ]);
        self::assertSame('24h', $clock['values']['format']);
        self::assertSame('inconsolata', $clock['values']['font']);
        self::assertSame([], $tool->get($this->user, 'vault')['fields']);
    }

    private function dispatch(string $token, string $method, string $uri): CapturedResponse
    {
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $token;
        $_SERVER['HTTP_X_LIFEDASH_TOOL'] = 'shell_test';
        $_SERVER['REQUEST_URI'] = $uri;
        $_SERVER['REQUEST_METHOD'] = $method;
        $_GET = [];
        $query = parse_url($uri, PHP_URL_QUERY);
        if (is_string($query) && $query !== '') {
            parse_str($query, $_GET);
        }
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
