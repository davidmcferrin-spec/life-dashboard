<?php

declare(strict_types=1);

namespace Dashboard\Tests\Unit;

use PHPUnit\Framework\TestCase;

final class SettingsRailTest extends TestCase
{
    public function testCloudClipboardViewsOmitTheSettingsColumn(): void
    {
        $boards = $this->render('settings/clipboards.php', '/clipboards');
        $this->assertWorkspaceWithoutSettingsRail($boards, '/clipboards');
        self::assertStringContainsString('id="clip-tab-boards"', $boards);
        self::assertStringContainsString('id="clip-board-list"', $boards);
        self::assertStringContainsString('href="/clipboards"', $boards);

        $files = $this->render('settings/clipboards.php', '/clipboards?tab=files');
        $this->assertWorkspaceWithoutSettingsRail($files, '/clipboards?tab=files');
        self::assertStringContainsString('id="clip-tab-files"', $files);
        self::assertStringContainsString('id="files-tab-panel"', $files);

        $cloudpad = $this->render('settings/clipboards.php', '/cloudpad');
        $_GET['tab'] = 'cloudpad';
        $cloudpad = $this->render('settings/clipboards.php', '/cloudpad');
        $this->assertWorkspaceWithoutSettingsRail($cloudpad, '/cloudpad', 'CloudPad');
        self::assertStringContainsString('id="clip-tab-cloudpad"', $cloudpad);
        self::assertStringContainsString('href="/cloudpad"', $cloudpad);
    }

    public function testOtherSettingsPagesKeepAHubBackLink(): void
    {
        $weather = $this->render('settings/weather.php', '/settings/weather');
        self::assertStringContainsString('id="app-sidebar"', $weather);
        self::assertStringContainsString('glass-shell', $weather);
        self::assertStringContainsString('href="/settings"', $weather);
        self::assertStringContainsString('class="settings-main settings-shell"', $weather);
        self::assertStringNotContainsString('id="settings-rail"', $weather);

        $bookmarks = $this->render('settings/bookmarks.php', '/settings/bookmarks');
        self::assertStringContainsString('href="/settings"', $bookmarks);
        self::assertStringNotContainsString('id="settings-rail"', $bookmarks);
    }

    public function testAiConnectionsAndAuditStayReachable(): void
    {
        $agents = $this->render('settings/agents.php', '/settings/agents');
        self::assertStringContainsString('class="page-title">AI connections</h1>', $agents);
        self::assertStringContainsString('name="access"', $agents);
        self::assertStringContainsString('>Read and write</option>', $agents);
        self::assertStringContainsString(
            'health:read is included in Read and write and Read only. fitness:read is included the same way. health:write, fitness:write, strava:read, and strava:write are granted explicitly.',
            $agents
        );
        self::assertStringContainsString('Revoke cuts off that client', $agents);
        $agentJs = (string) file_get_contents(ROOT_DIR . '/public/assets/js/settings-agents.js');
        self::assertStringContainsString('data-revoke', $agentJs);
        self::assertStringContainsString("api.post('/tokens/' + btn.dataset.revoke + '/revoke'", $agentJs);
        self::assertStringContainsString('id="oauth-clients"', $agents);
        self::assertStringContainsString('href="/settings/audit"', $agents);
        self::assertSame(1, substr_count($agents, 'name="privileged_scope" value="agents:read"'));
        self::assertSame(1, substr_count($agents, 'name="privileged_scope" value="fs:read"'));
        self::assertStringContainsString('id="filesystem"', $agents);

        $admin = $this->render('settings/agents.php', '/settings/agents', 1);
        self::assertSame(3, substr_count($admin, 'name="privileged_scope" value="agents:read"'));
        self::assertStringContainsString('action="/settings/agents/filesystem"', $admin);

        $audit = $this->render('settings/audit.php', '/settings/audit');
        self::assertStringContainsString('class="page-title">Audit</h1>', $audit);
        self::assertStringContainsString('read-only', $audit);
        self::assertStringContainsString('href="/settings/agents">AI connections</a>', $audit);
    }

    public function testNoRailLayoutFillsTheColumnWidth(): void
    {
        $css = (string) file_get_contents(ROOT_DIR . '/public/assets/css/shell.css');
        self::assertMatchesRegularExpression(
            '/\.settings-stage\s*\{[^}]*width:\s*100%;/s',
            $css
        );
        $hub = (string) file_get_contents(VIEWS_DIR . '/settings.php');
        self::assertStringContainsString('You and this app', (string) file_get_contents(SRC_DIR . '/Settings/SettingsHub.php'));
        self::assertStringContainsString('Find a setting', $hub);
    }

    private function assertWorkspaceWithoutSettingsRail(string $html, string $uri, string $heading = 'Cloud clipboards'): void
    {
        self::assertStringContainsString('id="app-sidebar"', $html, $uri);
        self::assertStringContainsString('Clipboard', $html, $uri);
        self::assertStringContainsString('CloudPad', $html, $uri);
        self::assertStringContainsString('Settings', $html, $uri);
        self::assertStringContainsString('class="page-title">' . $heading . '</h1>', $html, $uri);
        self::assertStringNotContainsString('id="settings-rail"', $html, $uri);
        self::assertStringNotContainsString('id="settings-rail-toggle"', $html, $uri);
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
if (str_starts_with({$uriExport}, '/cloudpad')) {
    \$_GET['tab'] = 'cloudpad';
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
