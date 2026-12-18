<?php

declare(strict_types=1);

namespace Dashboard\Tests\Unit;

use Dashboard\Agents\OpenCodeModels;
use Dashboard\Agents\OpenCodeSettings;
use Dashboard\Api\V1\Scope;
use PHPUnit\Framework\TestCase;

final class OpenCodeReposModelsTest extends TestCase
{
    public function testDiscoveredCheckoutsMergeWithAdditionalRepos(): void
    {
        $resolve = static fn (string $path): string => $path;
        $manual = [
            ['name' => 'sandbox', 'path' => '/srv/dev/sandbox'],
            ['name' => 'demo', 'path' => '/srv/dev/sandbox/demo'],
            ['name' => 'notes', 'path' => '/var/lib/lifedash/repos/notes'],
        ];
        $alive = [
            '/srv/dev/sandbox',
            '/srv/dev/sandbox/demo',
            '/srv/dev/sandbox/fresh',
            '/srv/dev/sandbox/renamed',
            '/var/lib/lifedash/repos/notes',
        ];
        $resolveLive = function (string $path) use (&$alive): string {
            return in_array($path, $alive, true) ? $path : '/tmp/outside';
        };
        $cloned = OpenCodeSettings::allowlist($manual, [
            ['name' => 'demo', 'path' => '/srv/dev/sandbox/demo', 'error' => 'git failed'],
            ['name' => 'fresh', 'path' => '/srv/dev/sandbox/fresh'],
            ['name' => 'link', 'path' => '/srv/dev/sandbox/link'],
            ['name' => 'bad', 'path' => '/srv/dev/../etc'],
            ['name' => 'etc', 'path' => '/etc/passwd'],
        ], static function (string $path) use ($resolveLive): string {
            return $path === '/srv/dev/sandbox/link' ? '/tmp/outside' : $resolveLive($path);
        }, true);
        self::assertSame(['demo', 'fresh', 'notes', 'sandbox'], array_column($cloned['repos'], 'name'));
        self::assertSame(['demo', 'fresh'], array_column($cloned['discovered_repos'], 'name'));
        self::assertSame(
            [
                ['name' => 'notes', 'path' => '/var/lib/lifedash/repos/notes'],
                ['name' => 'sandbox', 'path' => '/srv/dev/sandbox'],
            ],
            $cloned['additional_repos']
        );
        foreach ($cloned['repos'] as $repo) {
            self::assertSame(['name', 'path'], array_keys($repo));
        }

        $alive = ['/srv/dev/sandbox', '/srv/dev/sandbox/renamed', '/var/lib/lifedash/repos/notes'];
        $moved = OpenCodeSettings::allowlist($manual, [
            ['name' => 'demo', 'path' => '/srv/dev/sandbox/renamed'],
        ], $resolveLive, true);
        self::assertSame('/srv/dev/sandbox/renamed', $moved['discovered_repos'][0]['path']);
        self::assertNotContains('/srv/dev/sandbox/demo', array_column($moved['repos'], 'path'));

        $alive = ['/srv/dev/sandbox', '/var/lib/lifedash/repos/notes'];
        $deleted = OpenCodeSettings::allowlist($manual, [], $resolveLive, true);
        self::assertSame([], $deleted['discovered_repos']);
        self::assertSame(['notes', 'sandbox'], array_column($deleted['repos'], 'name'));

        $stored = OpenCodeSettings::merge([], [
            'repos' => "demo /srv/dev/sandbox/demo\nnotes /var/lib/lifedash/repos/notes\n",
        ], $resolve, [
            ['name' => 'demo', 'path' => '/srv/dev/sandbox/demo'],
        ]);
        self::assertSame([['name' => 'notes', 'path' => '/var/lib/lifedash/repos/notes']], $stored['repos']);

        $clash = OpenCodeSettings::allowlist([
            ['name' => 'demo', 'path' => '/var/lib/lifedash/repos/demo'],
        ], [
            ['name' => 'demo', 'path' => '/srv/dev/sandbox/demo'],
        ], $resolve, true);
        self::assertSame(
            [
                ['name' => 'demo', 'path' => '/srv/dev/sandbox/demo'],
                ['name' => 'demo-2', 'path' => '/var/lib/lifedash/repos/demo'],
            ],
            $clash['repos']
        );
        self::assertSame([['name' => 'demo-2', 'path' => '/var/lib/lifedash/repos/demo']], $clash['additional_repos']);
    }

    public function testPresentKeepsTheMergedRepoShape(): void
    {
        $resolve = static fn (string $path): string => $path;
        $stored = OpenCodeSettings::merge([], [
            'repos' => [['name' => 'demo', 'path' => '/srv/dev/demo']],
        ], $resolve);
        $view = OpenCodeSettings::present($stored);
        self::assertSame([['name' => 'demo', 'path' => '/srv/dev/demo']], $view['repos']);
        self::assertSame($view['repos'], $view['additional_repos']);
        self::assertSame([], $view['discovered_repos']);

        $live = OpenCodeSettings::present($stored, [
            ['name' => 'demo', 'path' => '/srv/dev/demo'],
            ['name' => 'other', 'path' => '/srv/dev/other'],
        ], $resolve, true);
        self::assertSame(['demo', 'other'], array_column($live['repos'], 'name'));
        self::assertSame([], $live['additional_repos']);
    }

    public function testModelListGroupsProvidersAndFailsClosed(): void
    {
        $parsed = OpenCodeModels::parse([
            'all' => [
                ['id' => 'ollama', 'models' => ['lifedash-coder' => ['id' => 'lifedash-coder']]],
                ['id' => 'anthropic', 'models' => ['claude-sonnet-4-5' => ['id' => 'claude-sonnet-4-5']]],
                ['id' => 'xai', 'models' => [['id' => 'grok-4']]],
                ['id' => 'opencode', 'models' => ['big-pickle' => ['id' => 'big-pickle']]],
            ],
            'connected' => ['ollama'],
        ]);
        self::assertSame(
            [
                ['provider' => 'ollama', 'models' => ['ollama/lifedash-coder']],
                ['provider' => 'anthropic', 'models' => ['anthropic/claude-sonnet-4-5']],
                ['provider' => 'xai', 'models' => ['xai/grok-4']],
                ['provider' => 'opencode', 'models' => ['opencode/big-pickle']],
            ],
            $parsed
        );

        $seen = [];
        $down = (new OpenCodeModels(function (string $url, array $headers) use (&$seen): array {
            $seen = [$url, $headers];

            return ['status' => 0, 'json' => null, 'error' => 'down'];
        }))->list('correct-horse');
        self::assertFalse($down['reachable']);
        self::assertSame([], $down['providers']);
        self::assertSame(OpenCodeModels::URL, $seen[0]);
        self::assertSame('Basic ' . base64_encode('opencode:correct-horse'), $seen[1]['Authorization']);
        self::assertStringNotContainsString('correct-horse', json_encode($down, JSON_THROW_ON_ERROR));
        self::assertStringContainsString('not answering', $down['detail']);

        $refused = (new OpenCodeModels(static function (string $url, array $headers): array {
            unset($url);
            self::assertArrayNotHasKey('Authorization', $headers);

            return ['status' => 401, 'json' => null, 'error' => 'no'];
        }))->list('');
        self::assertFalse($refused['reachable']);
        self::assertStringContainsString('refused', $refused['detail']);

        $live = (new OpenCodeModels(static function (): array {
            return [
                'status' => 200,
                'json' => ['all' => [['id' => 'ollama', 'models' => ['lifedash-coder' => ['id' => 'lifedash-coder']]]]],
                'error' => '',
            ];
        }))->list('correct-horse');
        self::assertTrue($live['reachable']);
        self::assertSame(['ollama/lifedash-coder'], $live['providers'][0]['models']);
        self::assertNotContains('custom/missing', $live['providers'][0]['models']);

        self::assertSame('agents:read', Scope::forPath('/api/v1/opencode/models', false));
        self::assertSame('agents:read', Scope::forPath('/api/v1/agents/opencode/models', false));
        self::assertFalse(Scope::allows(['*'], 'agents:read'));
        self::assertFalse(Scope::allows(['read'], 'agents:read'));
        self::assertTrue(Scope::allows(['agents:read'], 'agents:read'));
        self::assertTrue(Scope::allows(['agents:write'], 'agents:read'));
    }

    public function testCliWorkersStayClosedUntilACliOrKeyIsPresent(): void
    {
        $closed = OpenCodeSettings::present([]);
        self::assertFalse(OpenCodeSettings::cliWorkersOpen($closed, false, false));
        self::assertTrue(OpenCodeSettings::cliWorkersOpen($closed, true, false));
        self::assertTrue(OpenCodeSettings::cliWorkersOpen($closed, false, true));
        $open = OpenCodeSettings::present(OpenCodeSettings::merge([], [
            'anthropic_api_key' => 'sk-ant-test-key',
        ]));
        self::assertNotSame('', $open['anthropic_api_key_hint']);
        self::assertTrue(OpenCodeSettings::cliWorkersOpen($open, false, false));

        $plain = $this->render(null);
        self::assertStringContainsString('id="opencode-cli-workers"', $plain);
        self::assertStringNotContainsString('id="opencode-cli-workers" open', $plain);
        self::assertStringContainsString('Optional CLI workers (Claude Code / Grok CLI)', $plain);
        self::assertStringContainsString('standalone claude and grok CLIs', $plain);
        self::assertStringContainsString('Additional repos', $plain);
        self::assertStringContainsString('lucide-refresh-cw', $plain);
        self::assertStringContainsString('data-opencode-models-refresh', $plain);
        self::assertStringContainsString('name="model_code"', $plain);
        self::assertStringContainsString('name="model_quick"', $plain);
        self::assertStringContainsString('name="auto_router_plugin"', $plain);
        self::assertStringContainsString('id="opencode-routing-preview"', $plain);
        self::assertStringContainsString('Auto-Model Routing', $plain);
        $form = $this->form($plain);
        foreach (['name="model"', 'name="repos"', 'name="claude_model"', 'name="grok_model"', 'name="claude_binary"', 'name="grok_binary"', 'name="anthropic_api_key"', 'name="xai_api_key"'] as $field) {
            self::assertStringContainsString($field, $form);
        }
        self::assertStringContainsString('id="opencode-cli-workers"', $form);
        self::assertLessThan(strpos($form, 'name="claude_model"'), strpos($form, 'id="opencode-cli-workers"'));

        $resolve = static fn (string $path): string => $path;
        $view = OpenCodeSettings::present(OpenCodeSettings::merge([], [
            'repos' => "sandbox /srv/dev/sandbox\n",
            'xai_api_key' => 'xai-test-secret',
        ], $resolve), [
            ['name' => 'demo', 'path' => '/srv/dev/sandbox/demo'],
        ], $resolve, true);
        $html = $this->render($view);
        self::assertStringContainsString('id="opencode-cli-workers" open', $html);
        $form = $this->form($html);
        self::assertStringContainsString('sandbox /srv/dev/sandbox', $form);
        self::assertStringContainsString('demo', $form);
        self::assertStringContainsString('/srv/dev/sandbox/demo', $form);
        $textarea = substr($form, (int) strpos($form, 'name="repos"'));
        $textarea = substr($textarea, 0, (int) strpos($textarea, '</textarea>'));
        self::assertStringContainsString('sandbox /srv/dev/sandbox', $textarea);
        self::assertStringNotContainsString('/srv/dev/sandbox/demo', $textarea);
    }

    private function form(string $html): string
    {
        $start = strpos($html, 'action="/settings/agents/opencode"');
        self::assertNotFalse($start);
        $end = strpos($html, '</form>', $start);
        self::assertNotFalse($end);

        return substr($html, $start, $end - $start);
    }

    /**
     * @param array<string, mixed>|null $opencode
     */
    private function render(?array $opencode): string
    {
        $runner = sys_get_temp_dir() . '/opencode-settings-' . bin2hex(random_bytes(4)) . '.php';
        $root = ROOT_DIR;
        $viewPath = VIEWS_DIR . '/settings/agents.php';
        $preload = $opencode === null ? '' : '$opencode = ' . var_export($opencode, true) . ';';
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
\$_SERVER['REQUEST_URI'] = '/settings/agents';
\$_GET = [];
\$user = ['username' => 'dm', 'is_admin' => 1];
\$themePref = 'dark';
\$starfieldPref = false;
\$clockFormat = '12h';
{$preload}
require '{$viewPath}';
PHP;
        file_put_contents($runner, $code);
        $output = [];
        $status = 0;
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($runner) . ' 2>&1', $output, $status);
        @unlink($runner);
        $html = implode("\n", $output);
        self::assertSame(0, $status, $html);

        return $html;
    }
}
