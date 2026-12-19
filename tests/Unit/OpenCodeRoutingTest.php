<?php

declare(strict_types=1);

namespace Dashboard\Tests\Unit;

use Dashboard\Agents\CliWorker;
use Dashboard\Agents\OpenCodeConfigSync;
use Dashboard\Agents\OpenCodeJobs;
use Dashboard\Agents\OpenCodeSettings;
use Dashboard\Support\ValidationException;
use PHPUnit\Framework\TestCase;

final class OpenCodeRoutingTest extends TestCase
{
    public function testModelIdsAllowAVariantAndRejectShellCharacters(): void
    {
        self::assertTrue(CliWorker::modelOk('opencode', 'ollama/lifedash-coder#high'));
        self::assertTrue(CliWorker::modelOk('opencode', 'router/auto'));
        self::assertTrue(CliWorker::modelOk('opencode', 'auto-router/default'));
        self::assertFalse(CliWorker::modelOk('opencode', 'ollama/bad;rm'));
        self::assertFalse(CliWorker::modelOk('opencode', "ollama/bad\nrm"));
        self::assertFalse(CliWorker::modelOk('opencode', 'ollama/bad$(id)'));

        $saved = OpenCodeSettings::merge([], [
            'model' => 'router/auto',
            'model_code' => 'ollama/lifedash-coder#high',
            'agent_plan' => 'auto-router/default',
            'auto_router_plugin' => 'opencode-auto-model',
            'tier_simple' => 'ollama/lifedash-coder',
        ]);
        self::assertSame('router/auto', $saved['model']);
        self::assertSame('ollama/lifedash-coder#high', $saved['model_code']);
        self::assertSame(['plan' => 'auto-router/default'], $saved['agent_models']);
        self::assertSame(['simple' => 'ollama/lifedash-coder'], $saved['auto_router_tiers']);

        $view = OpenCodeSettings::present($saved);
        self::assertSame('', $view['agent_models']['build']);
        self::assertSame('router/auto', $view['router_model']);
        self::assertSame('opencode-auto-model', $view['routing_preview']['plugins'][0]['package']);
        self::assertSame('simple', $view['routing_preview']['plugins'][0]['options']['models']['ollama/lifedash-coder']);

        try {
            OpenCodeSettings::merge([], ['auto_router_plugin' => 'shell']);
            self::fail('A plugin outside the list must be refused.');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('auto_router_plugin', $e->fields());
        }
        try {
            OpenCodeSettings::merge([], ['model_review' => 'ollama/bad|id']);
            self::fail('A model with a shell character must be refused.');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('model_review', $e->fields());
        }
    }

    public function testABlankJobModelUsesTheKindSlotThenTheDefault(): void
    {
        $cfg = [
            'model' => 'ollama/lifedash-coder',
            'model_code' => 'ollama/coder',
            'model_review' => '',
            'model_quick' => 'ollama/small',
            'claude_model' => 'claude-sonnet',
        ];
        self::assertSame('ollama/coder', OpenCodeJobs::modelFor('code', $cfg, '', 'opencode'));
        self::assertSame('ollama/lifedash-coder', OpenCodeJobs::modelFor('review', $cfg, '', 'opencode'));
        self::assertSame('ollama/small', OpenCodeJobs::modelFor('quick', $cfg, '', 'opencode'));
        self::assertSame('router/auto', OpenCodeJobs::modelFor('quick', $cfg, 'router/auto', 'opencode'));
        self::assertSame('claude-sonnet', OpenCodeJobs::modelFor('quick', $cfg, '', 'claude'));
        self::assertSame(
            OpenCodeJobs::argv('code', 'ollama/small', 4096, 'look'),
            OpenCodeJobs::argv('quick', 'ollama/small', 4096, 'look')
        );
    }

    public function testConfigSyncKeepsUnmanagedKeysAndSwapsRouterPlugins(): void
    {
        $dir = sys_get_temp_dir() . '/opencode-sync-' . bin2hex(random_bytes(4));
        mkdir($dir);
        $path = $dir . '/opencode.json';
        $original = [
            'provider' => ['ollama' => ['name' => 'Ollama', 'options' => ['apiKey' => 'keep-me']]],
            'plugin' => ['opencode-auto-model', 'some-user-plugin'],
            'agent' => [
                'plan' => ['model' => 'old/model', 'description' => 'keep'],
                'pr-reviewer' => ['model' => 'ollama/lifedash-coder'],
            ],
            'model' => 'old/model',
        ];
        file_put_contents($path, json_encode($original));
        $view = OpenCodeSettings::present(OpenCodeSettings::merge([], [
            'model' => 'ollama/lifedash-coder',
            'small_model' => 'ollama/small',
            'agent_plan' => 'ollama/planner',
            'auto_router_plugin' => 'opencode-auto-router',
            'auto_router_fallback' => '',
            'tier_complex' => 'ollama/lifedash-coder#high',
        ]));
        $written = OpenCodeConfigSync::apply($view, $path);
        self::assertTrue($written['synced']);
        self::assertSame('', $written['notice']);
        $loaded = json_decode((string) file_get_contents($path), true);
        self::assertIsArray($loaded);
        self::assertSame('keep-me', $loaded['provider']['ollama']['options']['apiKey']);
        self::assertSame('ollama/lifedash-coder', $loaded['model']);
        self::assertSame('ollama/small', $loaded['small_model']);
        self::assertSame('ollama/planner', $loaded['agent']['plan']['model']);
        self::assertSame('keep', $loaded['agent']['plan']['description']);
        self::assertSame('ollama/lifedash-coder', $loaded['agent']['pr-reviewer']['model']);
        self::assertSame(['some-user-plugin'], $loaded['plugin']);
        self::assertSame('opencode-auto-router', $loaded['plugins'][0]['package']);
        self::assertSame('ollama/lifedash-coder', $loaded['plugins'][0]['options']['fallback']);
        self::assertSame('ollama/lifedash-coder#high', $loaded['plugins'][0]['options']['tiers']['complex']);
        self::assertSame(0640, fileperms($path) & 0777);

        $cleared = OpenCodeSettings::present(OpenCodeSettings::merge([
            'model' => 'ollama/lifedash-coder',
            'small_model' => 'ollama/small',
            'agent_models' => ['plan' => 'ollama/planner'],
            'auto_router_plugin' => 'opencode-auto-router',
        ], [
            'small_model' => '',
            'agent_plan' => '',
            'auto_router_plugin' => 'none',
        ]));
        OpenCodeConfigSync::apply($cleared, $path);
        $after = json_decode((string) file_get_contents($path), true);
        self::assertArrayNotHasKey('small_model', $after);
        self::assertArrayNotHasKey('model', $after['agent']['plan']);
        self::assertSame('keep', $after['agent']['plan']['description']);
        self::assertSame(['some-user-plugin'], $after['plugin']);
        self::assertArrayNotHasKey('plugins', $after);
        self::assertSame('keep-me', $after['provider']['ollama']['options']['apiKey']);

        $broken = $dir . '/broken.json';
        file_put_contents($broken, '{');
        $skipped = OpenCodeConfigSync::apply($view, $broken);
        self::assertFalse($skipped['synced']);
        self::assertStringContainsString('not a JSON object', $skipped['notice']);
        self::assertSame('{', (string) file_get_contents($broken));

        $missing = $dir . '/missing/opencode.json';
        $blocked = OpenCodeConfigSync::apply($view, $missing);
        self::assertFalse($blocked['synced']);
        self::assertStringContainsString('could not be updated', $blocked['notice']);
        self::assertFileDoesNotExist($missing);

        $this->removeTree($dir);
    }

    public function testConfigSyncRefusesLinksArraysAndARouterFallback(): void
    {
        $dir = sys_get_temp_dir() . '/opencode-sync-' . bin2hex(random_bytes(4));
        mkdir($dir);
        $view = OpenCodeSettings::present(OpenCodeSettings::merge([], [
            'model' => 'ollama/lifedash-coder',
            'auto_router_plugin' => 'opencode-auto-model',
        ]));

        $target = $dir . '/target.json';
        file_put_contents($target, "{\"model\":\"keep\"}\n");
        $link = $dir . '/opencode.json';
        symlink($target, $link);
        $throughLink = OpenCodeConfigSync::apply($view, $link);
        self::assertFalse($throughLink['synced']);
        self::assertStringContainsString('could not be updated', $throughLink['notice']);
        self::assertSame("{\"model\":\"keep\"}\n", (string) file_get_contents($target));

        $real = $dir . '/real';
        mkdir($real);
        $parent = $dir . '/linked-parent';
        symlink($real, $parent);
        $inside = $parent . '/opencode.json';
        file_put_contents($inside, "{\"model\":\"keep\"}\n");
        $throughParent = OpenCodeConfigSync::apply($view, $inside);
        self::assertFalse($throughParent['synced']);
        self::assertSame("{\"model\":\"keep\"}\n", (string) file_get_contents($inside));

        $realGrand = $dir . '/real-grand';
        mkdir($realGrand);
        $grand = $dir . '/grand-link';
        symlink($realGrand, $grand);
        mkdir($grand . '/nested');
        $deep = $grand . '/nested/opencode.json';
        file_put_contents($deep, "{\"model\":\"keep\"}\n");
        $throughGrand = OpenCodeConfigSync::apply($view, $deep);
        self::assertFalse($throughGrand['synced']);
        self::assertSame("{\"model\":\"keep\"}\n", (string) file_get_contents($deep));
        self::assertSame('/etc/lifedash/opencode/opencode.json', OpenCodeConfigSync::DEFAULT_PATH);

        $plain = $dir . '/plain.json';
        foreach (['[]', '[1, 2]'] as $body) {
            file_put_contents($plain, $body);
            $refused = OpenCodeConfigSync::apply($view, $plain);
            self::assertFalse($refused['synced']);
            self::assertStringContainsString('not a JSON object', $refused['notice']);
            self::assertSame($body, (string) file_get_contents($plain));
        }

        file_put_contents($plain, "{\"model\":\"old\"}\n");
        $written = OpenCodeConfigSync::apply($view, $plain);
        self::assertTrue($written['synced']);
        self::assertSame(0640, fileperms($plain) & 0777);

        $loop = OpenCodeSettings::present(OpenCodeSettings::merge([], [
            'model' => 'router/auto',
            'auto_router_plugin' => 'opencode-auto-model',
            'tier_simple' => 'ollama/lifedash-coder',
        ]));
        $options = $loop['routing_preview']['plugins'][0]['options'];
        self::assertArrayNotHasKey('fallback', $options);
        self::assertSame('simple', $options['models']['ollama/lifedash-coder']);

        $explicit = OpenCodeSettings::present(OpenCodeSettings::merge([], [
            'model' => 'router/auto',
            'auto_router_plugin' => 'opencode-auto-model',
            'auto_router_fallback' => 'ollama/lifedash-coder',
        ]));
        self::assertSame('ollama/lifedash-coder', $explicit['routing_preview']['plugins'][0]['options']['fallback']);

        $this->removeTree($dir);
    }

    private function removeTree(string $dir): void
    {
        foreach (scandir($dir) ?: [] as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $path = $dir . '/' . $name;
            if (is_link($path) || !is_dir($path)) {
                unlink($path);
            } else {
                $this->removeTree($path);
            }
        }
        rmdir($dir);
    }
}
