<?php

declare(strict_types=1);

namespace Dashboard\Tests\Unit;

use PHPUnit\Framework\TestCase;

final class SettingsRailTest extends TestCase
{
    public function testCloudClipboardViewsOmitTheSettingsColumn(): void
    {
        $boards = $this->render('settings/clipboards.php', '/settings/clipboards');
        $this->assertWorkspaceWithoutSettingsRail($boards, '/settings/clipboards');
        self::assertStringContainsString('id="clip-tab-boards"', $boards);
        self::assertStringContainsString('id="clip-board-list"', $boards);
        self::assertStringContainsString('id="clipboards-tab-panel"', $boards);
        self::assertStringNotContainsString('id="clipboards-tab-panel" class="hidden"', $boards);
        self::assertMatchesRegularExpression(
            '/href="\/settings\/clipboards"[^>]*aria-current="page"/',
            $boards
        );

        $files = $this->render('settings/clipboards.php', '/settings/clipboards?tab=files');
        $this->assertWorkspaceWithoutSettingsRail($files, '/settings/clipboards?tab=files');
        self::assertStringContainsString('id="clip-tab-files"', $files);
        self::assertStringContainsString('id="files-tab-panel"', $files);
        self::assertStringNotContainsString('id="files-tab-panel" class="hidden"', $files);
        self::assertStringContainsString('id="files-list"', $files);

        $cloudpad = $this->render('settings/clipboards.php', '/settings/clipboards?tab=cloudpad');
        $this->assertWorkspaceWithoutSettingsRail($cloudpad, '/settings/clipboards?tab=cloudpad');
        self::assertStringContainsString('id="clip-tab-cloudpad"', $cloudpad);
        self::assertStringContainsString('id="cloudpad-tab-panel"', $cloudpad);
        self::assertStringNotContainsString('id="cloudpad-tab-panel" class="hidden"', $cloudpad);
        self::assertStringContainsString('id="cloudpad-canvas-list"', $cloudpad);
        self::assertMatchesRegularExpression(
            '/href="\/settings\/clipboards\?tab=cloudpad"[^>]*aria-current="page"/',
            $cloudpad
        );
    }

    public function testOtherSettingsPagesKeepTheSettingsColumn(): void
    {
        $weather = $this->render('settings/weather.php', '/settings/weather');
        self::assertStringContainsString('id="app-sidebar"', $weather);
        self::assertStringContainsString('class="app-nav-text">Dashboard</span>', $weather);
        self::assertStringContainsString('class="settings-main settings-shell"', $weather);
        self::assertStringContainsString('class="settings-layout"', $weather);
        self::assertStringContainsString('settings-panel is-narrow', $weather);
        self::assertStringNotContainsString('settings-stage', $weather);
        self::assertStringContainsString('id="settings-rail"', $weather);
        self::assertStringContainsString('class="settings-step-name">Weather</span>', $weather);
        self::assertStringContainsString('class="settings-step-name">Cloud clipboards</span>', $weather);
        self::assertStringContainsString('aria-label="Settings"', $weather);

        $bookmarks = $this->render('settings/bookmarks.php', '/settings/bookmarks');
        self::assertStringContainsString('id="settings-rail"', $bookmarks);
        self::assertStringContainsString('class="settings-layout"', $bookmarks);
        self::assertStringContainsString('settings-panel is-narrow', $bookmarks);
        self::assertStringNotContainsString('settings-stage', $bookmarks);
        self::assertStringContainsString('class="settings-step-name">Bookmarks</span>', $bookmarks);
    }

    public function testAiConnectionsAndAuditAreInTheSettingsRail(): void
    {
        $agents = $this->render('settings/agents.php', '/settings/agents');
        self::assertStringContainsString('class="page-title">AI connections</h1>', $agents);
        self::assertStringContainsString('name="access"', $agents);
        self::assertStringContainsString('>Read and write</option>', $agents);
        self::assertStringContainsString(
            'health:read is included in Read and write and Read only. fitness:read is included the same way. health:write, fitness:write, strava:read, and strava:write are granted explicitly.',
            $agents
        );
        self::assertStringNotContainsString(
            'Not included in Read and write or Read only. Write includes read for that same area.',
            $agents
        );
        self::assertStringContainsString('Revoke cuts off that client', $agents);
        $agentJs = file_get_contents(ROOT_DIR . '/public/assets/js/settings-agents.js');
        self::assertIsString($agentJs);
        self::assertStringContainsString('data-revoke', $agentJs);
        self::assertStringContainsString("api.post('/tokens/' + btn.dataset.revoke + '/revoke'", $agentJs);
        self::assertStringContainsString('id="oauth-clients"', $agents);
        self::assertStringContainsString('href="/settings/audit"', $agents);
        self::assertStringNotContainsString('sector_grants', $agents);
        self::assertMatchesRegularExpression(
            '/href="\/settings\/agents"[^>]*aria-current="page"/',
            $agents
        );
        self::assertSame(2, substr_count($agents, 'class="settings-step-name">AI connections</span>'));
        self::assertStringContainsString('class="settings-step-name">Audit</span>', $agents);
        self::assertSame(1, substr_count($agents, 'name="privileged_scope" value="agents:read"'));
        self::assertSame(1, substr_count($agents, 'name="privileged_scope" value="agents:write"'));
        self::assertSame(1, substr_count($agents, 'name="privileged_scope" value="fs:read"'));
        self::assertSame(1, substr_count($agents, 'name="privileged_scope" value="fs:write"'));
        self::assertStringContainsString('>Local agents, MCP filesystem, and repos</legend>', $agents);
        self::assertStringContainsString('Not included in Read and write or Read only. <span class="mono">agents:write</span> includes <span class="mono">agents:read</span> and covers OpenCode, Hermes, and OpenClaw.', $agents);
        self::assertStringContainsString('<span class="mono">fs:write</span> includes <span class="mono">fs:read</span> and covers the allowlisted MCP filesystem.', $agents);
        self::assertStringContainsString('data-privileged="[&quot;agents&quot;,&quot;fs&quot;,&quot;repos&quot;]"', $agents);
        self::assertStringContainsString('id="filesystem"', $agents);
        self::assertStringNotContainsString('action="/settings/agents/filesystem"', $agents);

        $admin = $this->render('settings/agents.php', '/settings/agents', 1);
        self::assertSame(3, substr_count($admin, 'name="privileged_scope" value="agents:read"'));
        self::assertSame(3, substr_count($admin, 'name="privileged_scope" value="agents:write"'));
        self::assertSame(3, substr_count($admin, 'name="privileged_scope" value="fs:read"'));
        self::assertSame(3, substr_count($admin, 'name="privileged_scope" value="fs:write"'));
        self::assertSame(3, substr_count($admin, '>Local agents, MCP filesystem, and repos</legend>'));
        self::assertStringContainsString('action="/settings/agents/filesystem"', $admin);
        self::assertStringContainsString('writable by lifedash', $admin);
        self::assertStringContainsString('id="agent-edit"', $admin);
        self::assertStringContainsString('id="oauth-edit"', $admin);

        $audit = $this->render('settings/audit.php', '/settings/audit');
        self::assertStringContainsString('class="page-title">Audit</h1>', $audit);
        self::assertStringContainsString('read-only', $audit);
        self::assertStringContainsString('href="/settings/agents">AI connections</a>', $audit);
        self::assertStringNotContainsString('allow once', strtolower($audit));
        self::assertMatchesRegularExpression(
            '/href="\/settings\/audit"[^>]*aria-current="page"/',
            $audit
        );
    }

    public function testNoRailLayoutFillsTheColumnWidth(): void
    {
        $css = file_get_contents(ROOT_DIR . '/public/assets/css/shell.css');
        self::assertIsString($css);
        self::assertMatchesRegularExpression(
            '/\.settings-layout\s*\{[^}]*grid-template-columns:\s*240px minmax\(0, 1fr\);/s',
            $css
        );
        self::assertMatchesRegularExpression(
            '/\.settings-stage\s*\{[^}]*width:\s*100%;/s',
            $css
        );
        self::assertMatchesRegularExpression(
            '/\.settings-stage > \.settings-panel,\s*\.settings-stage > \.settings-panel\.is-narrow\s*\{[^}]*max-width:\s*none;[^}]*width:\s*100%;/s',
            $css
        );
        self::assertMatchesRegularExpression(
            '/\.settings-panel\.is-narrow\s*\{[^}]*max-width:\s*40rem;/s',
            $css
        );
        self::assertMatchesRegularExpression(
            '/\.settings-main\s*\{[^}]*max-width:\s*1180px;/s',
            $css
        );
        self::assertStringNotContainsString('.settings-layout.no-rail', $css);
    }

    private function assertWorkspaceWithoutSettingsRail(string $html, string $uri): void
    {
        self::assertStringContainsString('id="app-sidebar"', $html, $uri);
        self::assertStringContainsString('class="app-nav-text">Dashboard</span>', $html, $uri);
        self::assertStringContainsString('class="app-nav-text">Clipboard</span>', $html, $uri);
        self::assertStringContainsString('class="app-nav-text">CloudPad</span>', $html, $uri);
        self::assertStringContainsString('class="app-settings-label">Settings</span>', $html, $uri);
        self::assertStringContainsString('class="w-full px-4 py-6 settings-shell"', $html, $uri);
        self::assertStringContainsString('class="settings-stage"', $html, $uri);
        self::assertStringContainsString('class="flex-1 min-w-0 settings-panel"', $html, $uri);
        self::assertStringContainsString('class="page-title">Cloud clipboards</h1>', $html, $uri);
        self::assertStringNotContainsString('settings-layout', $html, $uri);
        self::assertStringNotContainsString('max-w-screen-2xl', $html, $uri);
        self::assertStringNotContainsString('mx-auto', $html, $uri);
        self::assertStringNotContainsString('is-narrow', $html, $uri);
        self::assertStringNotContainsString('id="settings-rail"', $html, $uri);
        self::assertStringNotContainsString('id="settings-rail-toggle"', $html, $uri);
        self::assertStringNotContainsString('settings-step-name', $html, $uri);
        self::assertStringNotContainsString('aria-label="Settings"', $html, $uri);
    }

    private function render(string $view, string $uri, int $admin = 0): string
    {
        $runner = sys_get_temp_dir() . '/settings-rail-' . bin2hex(random_bytes(4)) . '.php';
        $root = ROOT_DIR;
        $viewPath = VIEWS_DIR . '/' . $view;
        $uriExport = var_export($uri, true);
        $code = <<<PHP
<?php
declare(strict_types=1);
require '{$root}/tests/bootstrap.php';
if (!function_exists('csrfToken')) {
    function csrfToken(): string
    {
        return 'test-csrf';
    }
}
\$_SERVER['REQUEST_URI'] = {$uriExport};
\$query = parse_url(\$_SERVER['REQUEST_URI'], PHP_URL_QUERY);
\$_GET = [];
if (is_string(\$query) && \$query !== '') {
    parse_str(\$query, \$_GET);
}
\$user = ['username' => 'dm', 'is_admin' => {$admin}];
\$themePref = 'dark';
\$starfieldPref = false;
\$clockFormat = '12h';
require '{$viewPath}';
PHP;
        file_put_contents($runner, $code);

        $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($runner) . ' 2>&1';
        $output = [];
        $status = 0;
        exec($command, $output, $status);
        @unlink($runner);

        $html = implode("\n", $output);
        self::assertSame(0, $status, $html);

        return $html;
    }
}
