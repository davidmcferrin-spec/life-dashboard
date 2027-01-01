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
        $before = (int) $this->db->fetchScalar('SELECT COUNT(*) FROM ai_turns WHERE user_id = ?', [$this->user]);
        $asked = $this->dispatch((string) $token['token'], 'GET', '/api/v1/search/palette?q=host&ask=1');
        self::assertSame(200, $asked->status);
        self::assertIsArray($asked->payload);
        self::assertSame('Asking requires the assist:read scope.', $asked->payload['answer']['text'] ?? null);
        self::assertFalse($asked->payload['answer']['ok'] ?? true);
        self::assertSame($before, (int) $this->db->fetchScalar('SELECT COUNT(*) FROM ai_turns WHERE user_id = ?', [$this->user]));
    }

    public function testBriefingTakeRequiresAssistRead(): void
    {
        $token = $this->svc->tokens->create($this->user, 'home-metrics', ['home:read', 'metrics:read']);
        $before = (int) $this->db->fetchScalar('SELECT COUNT(*) FROM ai_turns WHERE user_id = ?', [$this->user]);
        $brief = $this->dispatch((string) $token['token'], 'GET', '/api/v1/home/briefing?take=1');
        self::assertSame(200, $brief->status);
        self::assertSame('Asking requires the assist:read scope.', $brief->payload['take']['empty'] ?? null);
        self::assertSame('', $brief->payload['take']['text'] ?? null);
        self::assertSame($before, (int) $this->db->fetchScalar('SELECT COUNT(*) FROM ai_turns WHERE user_id = ?', [$this->user]));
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

    public function testFitnessToolSettingsRejectStarWrite(): void
    {
        $star = $this->svc->tokens->create($this->user, 'star-fit', ['*']);
        $read = $this->dispatch((string) $star['token'], 'GET', '/api/v1/settings/tool/fitness');
        self::assertSame(200, $read->status);
        $denied = $this->dispatch((string) $star['token'], 'POST', '/api/v1/settings/tool/fitness');
        self::assertSame(403, $denied->status);

        $life = $this->svc->tokens->create($this->user, 'life-fit', ['life:read', 'life:write']);
        self::assertSame(403, $this->dispatch((string) $life['token'], 'GET', '/api/v1/settings/tool/fitness')->status);

        $fitness = $this->svc->tokens->create($this->user, 'fitness', ['fitness:read', 'fitness:write']);
        $ok = $this->dispatch((string) $fitness['token'], 'GET', '/api/v1/settings/tool/fitness');
        self::assertSame(200, $ok->status);
        self::assertContains('days_per_week', array_column($ok->payload['fields'] ?? [], 'name'));
    }

    public function testHomelabToolSettingsRejectStarAndFilterServices(): void
    {
        $star = $this->svc->tokens->create($this->user, 'star-lab', ['*']);
        self::assertSame(403, $this->dispatch((string) $star['token'], 'GET', '/api/v1/settings/tool/homelab')->status);
        self::assertSame(403, $this->dispatch((string) $star['token'], 'POST', '/api/v1/settings/tool/homelab')->status);

        $life = $this->svc->tokens->create($this->user, 'life-lab', ['life:read', 'life:write']);
        self::assertSame(403, $this->dispatch((string) $life['token'], 'GET', '/api/v1/settings/tool/homelab')->status);

        $unraid = $this->svc->tokens->create($this->user, 'unraid', ['unraid:read', 'unraid:write']);
        $got = $this->dispatch((string) $unraid['token'], 'GET', '/api/v1/settings/tool/homelab');
        self::assertSame(200, $got->status);
        $names = array_column($got->payload['fields'] ?? [], 'name');
        self::assertContains('unraid_base_url', $names);
        self::assertContains('unraid_enabled', $names);
        self::assertNotContains('jellyfin_base_url', $names);
        self::assertNotContains('plex_enabled', $names);
        self::assertArrayHasKey('unraid_base_url', $got->payload['values'] ?? []);
        self::assertArrayNotHasKey('jellyfin_base_url', $got->payload['values'] ?? []);

        $tool = new ToolSettings($this->db);
        try {
            $tool->save($this->user, 'homelab', ['jellyfin_enabled' => false], ['unraid:read', 'unraid:write']);
            self::fail('A token without jellyfin:write must not change Jellyfin.');
        } catch (ForbiddenException $e) {
            self::assertStringContainsString('jellyfin:write', $e->getMessage());
        }
        $saved = $tool->save($this->user, 'homelab', ['unraid_enabled' => false], ['unraid:read', 'unraid:write']);
        self::assertArrayHasKey('unraid_enabled', $saved['values']);
        self::assertArrayNotHasKey('jellyfin_enabled', $saved['values']);
    }

    public function testDrawerToolsRejectLifeScopeWhenTheyHaveTheirOwn(): void
    {
        $life = $this->svc->tokens->create($this->user, 'life-tools', ['life:read', 'life:write']);
        foreach (['spotify', 'wake', 'money', 'todos', 'pantry', 'meals', 'home', 'clock', 'feeds', 'vault'] as $tool) {
            self::assertSame(403, $this->dispatch((string) $life['token'], 'GET', '/api/v1/settings/tool/' . $tool)->status, $tool);
        }

        $spotify = $this->svc->tokens->create($this->user, 'spotify', ['spotify:read']);
        $spot = $this->dispatch((string) $spotify['token'], 'GET', '/api/v1/settings/tool/spotify');
        self::assertSame(200, $spot->status);
        self::assertContains('player_enabled', array_column($spot->payload['fields'] ?? [], 'name'));

        $wake = $this->svc->tokens->create($this->user, 'wake', ['wakehub:read']);
        $hub = $this->dispatch((string) $wake['token'], 'GET', '/api/v1/settings/tool/wake');
        self::assertSame(200, $hub->status);
        self::assertContains('base_url', array_column($hub->payload['fields'] ?? [], 'name'));

        $money = $this->svc->tokens->create($this->user, 'money', ['money:read']);
        $cash = $this->dispatch((string) $money['token'], 'GET', '/api/v1/settings/tool/money');
        self::assertSame(200, $cash->status);
        self::assertContains('stale_hours', array_column($cash->payload['fields'] ?? [], 'name'));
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
        self::assertContains('append_only_pages', array_column($tool->get($this->user, 'vault')['fields'], 'name'));
        self::assertContains('mcp_caller_limit', array_column($tool->get($this->user, 'vault')['fields'], 'name'));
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
