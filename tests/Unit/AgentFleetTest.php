<?php

declare(strict_types=1);

namespace Dashboard\Tests\Unit;

use Dashboard\Agents\AgentActivity;
use Dashboard\Agents\AgentLedger;
use Dashboard\Api\V1\Scope;
use Dashboard\Agents\CliWorker;
use Dashboard\Agents\Command;
use Dashboard\Agents\FleetStatus;
use Dashboard\Agents\LocalAgents;
use Dashboard\Agents\MemoryAgentLedger;
use Dashboard\Agents\OpenCodeConfigSync;
use Dashboard\Agents\OpenCodeJobs;
use Dashboard\Agents\OpenCodeOutput;
use Dashboard\Agents\OpenCodeSettings;
use Dashboard\Agents\OpenCodeWorkspace;
use Dashboard\Hermes\ChatMemory;
use Dashboard\Hermes\Gateway;
use Dashboard\Support\NotFoundException;
use Dashboard\Support\ValidationException;
use PHPUnit\Framework\TestCase;

final class AgentFleetTest extends TestCase
{
    /** @var list<array{user: int, id: int, plan: array<string, mixed>}> */
    private array $spawned = [];

    /** @var list<int> */
    private array $killed = [];

    public function testActivityTotalsAndIdempotentRuns(): void
    {
        $ledger = new MemoryAgentLedger();
        $activity = new AgentActivity($ledger);
        $first = $activity->record(4, [
            'source'      => 'mcp',
            'kind'        => 'chat',
            'status'      => 'completed',
            'title'       => "Week\nplan",
            'provider'    => 'ollama',
            'model'       => 'ollama/lifedash-coder',
            'steps'       => 3,
            'duration_ms' => 1500,
            'prompt_tokens' => 10,
            'completion_tokens' => 5,
            'cost_usd'    => '0.250000',
            'external_id' => 'run_1',
        ]);
        self::assertSame(15, $first['total_tokens']);
        self::assertSame('Week plan', $first['title']);
        $again = $activity->record(4, [
            'source'      => 'mcp',
            'kind'        => 'chat',
            'status'      => 'completed',
            'external_id' => 'run_1',
            'cost_usd'    => '9',
        ]);
        self::assertSame($first['id'], $again['id']);
        self::assertSame('0.250000', $again['cost_usd']);
        $activity->record(4, [
            'source'       => 'ollama',
            'kind'         => 'generate',
            'status'       => 'completed',
            'model'        => 'ollama/other',
            'total_tokens' => 100,
            'cost_usd'     => 0.5,
        ]);
        $listed = $activity->list(4, 20);
        self::assertCount(2, $listed['runs']);
        self::assertSame(115, $listed['totals']['total_tokens']);
        self::assertSame('0.750000', $listed['totals']['cost_usd']);
        self::assertSame('ollama/other', $listed['totals']['models'][0]['model']);
    }

    public function testActivityRejectsANegativeCost(): void
    {
        $activity = new AgentActivity(new MemoryAgentLedger());
        $this->expectException(ValidationException::class);
        $activity->record(1, [
            'source'   => 'hermes',
            'kind'     => 'chat',
            'status'   => 'completed',
            'cost_usd' => -0.1,
        ]);
    }

    public function testOutputParserReadsJsonUsageAndADiff(): void
    {
        $parsed = OpenCodeOutput::parse(implode("\n", [
            '{"type":"step_finish","tokens":{"input":8,"output":2},"cost":0.125}',
            '{"diff":"diff --git a/x b/x\n--- a/x\n+++ b/x\n@@\n-a\n+b"}',
            '{"type":"step_finish","text":"OK (1 test)"}',
        ]));
        self::assertSame(2, $parsed['steps']);
        self::assertSame(8, $parsed['prompt_tokens']);
        self::assertSame(2, $parsed['completion_tokens']);
        self::assertSame(10, $parsed['total_tokens']);
        self::assertSame('0.125000', $parsed['cost_usd']);
        self::assertStringContainsString('diff --git', $parsed['diff']);
        self::assertStringContainsString('OK (1 test)', $parsed['text']);
        self::assertSame('', $parsed['tool_errors']);
    }

    public function testOutputParserReadsNestedParts(): void
    {
        $parsed = OpenCodeOutput::parse(implode("\n", [
            '{"type":"step_start"}',
            '{"type":"text","part":{"id":"p1","type":"text","text":"Hel"}}',
            '{"type":"text","part":{"id":"p1","type":"text","text":"Wrote hello.c"}}',
            '{"type":"tool_use","part":{"id":"t1","type":"tool","tool":"write","state":{"status":"error","error":"EROFS: read-only file system"}}}',
            '{"type":"tool_use","part":{"id":"t2","type":"tool","tool":"bash","state":{"status":"completed","output":"gcc: hello.c: No such file"}}}',
            '{"type":"step_finish","part":{"tokens":{"input":11,"output":4,"reasoning":0},"cost":0.01}}',
        ]));
        self::assertSame(2, $parsed['steps']);
        self::assertSame('Wrote hello.c', $parsed['text']);
        self::assertStringContainsString('write: EROFS: read-only file system', $parsed['tool_errors']);
        self::assertStringContainsString('bash: gcc: hello.c: No such file', $parsed['tool_output']);
        self::assertSame(11, $parsed['prompt_tokens']);
        self::assertSame(4, $parsed['completion_tokens']);
        self::assertSame(15, $parsed['total_tokens']);
        self::assertSame('0.010000', $parsed['cost_usd']);
    }

    public function testCodeJobStoresTheReplyToolErrorAndWorkspaceFiles(): void
    {
        $dir = sys_get_temp_dir() . '/ld-oc-' . bin2hex(random_bytes(4));
        $outside = sys_get_temp_dir() . '/ld-oc-out-' . bin2hex(random_bytes(4));
        mkdir($dir);
        mkdir($outside);
        try {
            file_put_contents($dir . '/keep.txt', 'a');
            file_put_contents($dir . '/gone.txt', 'g');
            file_put_contents($outside . '/secret.txt', 'hidden');
            $before = OpenCodeWorkspace::snapshot($dir);
            file_put_contents($dir . '/keep.txt', 'b');
            file_put_contents($dir . '/hello.c', "int main(void){return 0;}\n");
            unlink($dir . '/gone.txt');
            mkdir($dir . '/sub');
            file_put_contents($dir . '/sub/new.txt', "n\n");
            symlink($outside . '/secret.txt', $dir . '/escape');
            $diff = OpenCodeWorkspace::changes($dir, $before);
            self::assertStringContainsString('created hello.c', $diff);
            self::assertStringContainsString('modified keep.txt', $diff);
            self::assertStringContainsString('deleted gone.txt', $diff);
            self::assertStringContainsString('created sub/new.txt', $diff);
            self::assertStringContainsString('created escape', $diff);
            self::assertStringNotContainsString('secret.txt', $diff);
            self::assertStringNotContainsString('diff --git', $diff);
            $keys = array_keys(OpenCodeWorkspace::snapshot($dir)['files']);
            self::assertNotContains('secret.txt', $keys);
            self::assertNotContains('escape/secret.txt', $keys);
        } finally {
            $this->removeTree($dir);
            $this->removeTree($outside);
        }

        $stdout = implode("\n", [
            '{"type":"text","part":{"id":"p1","type":"text","text":"Wrote hello.c"}}',
            '{"type":"tool_use","part":{"id":"t1","type":"tool","tool":"write","state":{"status":"error","error":"EROFS: read-only file system"}}}',
            '{"type":"step_finish","part":{"tokens":{"input":3,"output":1}}}',
        ]);
        $jobs = $this->jobs(static fn (): array => ['code' => 0, 'out' => $stdout, 'err' => '']);
        $queued = $jobs->queue(7, ['kind' => 'code', 'prompt' => 'Write hello.c', 'title' => 'GCC Hello World test', 'repo' => 'demo']);
        $jobs->approve(7, $queued['id'], true);
        $jobs->perform(7, $queued['id']);
        $done = $jobs->get(7, $queued['id']);
        self::assertSame('completed', $done['status']);
        self::assertSame(0, $done['exit_code']);
        self::assertStringContainsString('Wrote hello.c', $done['output']);
        self::assertStringContainsString('EROFS: read-only file system', $done['error']);
        self::assertStringContainsString('EROFS: read-only file system', $done['output']);
        self::assertSame(4, $done['total_tokens']);
    }

    public function testGitWorkspaceRecordsStatusAndDiff(): void
    {
        $git = is_executable('/usr/bin/git') ? '/usr/bin/git' : (is_executable('/bin/git') ? '/bin/git' : '');
        if ($git === '') {
            self::markTestSkipped('git is not installed');
        }
        $dir = sys_get_temp_dir() . '/ld-oc-git-' . bin2hex(random_bytes(4));
        mkdir($dir);
        try {
            $this->git($git, $dir, ['init', '-q', '-b', 'main']);
            $this->git($git, $dir, ['config', 'user.email', 'test@example.com']);
            $this->git($git, $dir, ['config', 'user.name', 'Test']);
            file_put_contents($dir . '/keep.txt', "a\n");
            $this->git($git, $dir, ['add', 'keep.txt']);
            $this->git($git, $dir, ['commit', '-q', '-m', 'start']);
            $before = OpenCodeWorkspace::snapshot($dir);
            file_put_contents($dir . '/keep.txt', "b\n");
            file_put_contents($dir . '/hello.c', "int main(void){return 0;}\n");
            $diff = OpenCodeWorkspace::changes($dir, $before);
            self::assertStringContainsString('keep.txt', $diff);
            self::assertStringContainsString('hello.c', $diff);
            self::assertStringContainsString('diff --git', $diff);
        } finally {
            $this->removeTree($dir);
        }
    }

    public function testServeUnitWritesTheRepoAllowlist(): void
    {
        $root = dirname(__DIR__, 2);
        $unit = (string) file_get_contents($root . '/deploy/systemd/opencode-serve.service');
        self::assertStringContainsString("ProtectSystem=strict\n", $unit);
        self::assertStringContainsString(
            "Environment=OPENCODE_CONFIG=/etc/lifedash/opencode/opencode.json\n",
            $unit
        );
        self::assertStringNotContainsString(
            "Environment=OPENCODE_CONFIG=/etc/lifedash/opencode.json\n",
            $unit
        );
        self::assertStringNotContainsString('ReadWritePaths=/etc/lifedash', $unit);
        self::assertSame('/etc/lifedash/opencode/opencode.json', Command::OPENCODE_CONFIG);
        self::assertSame(Command::OPENCODE_CONFIG, OpenCodeConfigSync::DEFAULT_PATH);
        self::assertSame('/etc/lifedash/opencode-review', Command::REVIEW_CONFIG);
        self::assertStringContainsString("ProtectHome=yes\n", $unit);
        self::assertStringContainsString(
            'ReadWritePaths=/var/lib/lifedash/opencode -/srv/dev -/var/lib/lifedash/repos',
            $unit
        );
        self::assertStringContainsString("WorkingDirectory=-/srv/dev/sandbox\n", $unit);
        self::assertStringContainsString("Environment=HOME=/var/lib/lifedash/opencode\n", $unit);
        self::assertStringNotContainsString("WorkingDirectory=/var/lib/lifedash/opencode\n", $unit);
        $deploy = (string) file_get_contents($root . '/deploy/bin/lifedash-deploy');
        self::assertStringContainsString('lifedash_install_runtime_units', $deploy);
        self::assertStringContainsString('lifedash-local-agents-ensure', $deploy);
        self::assertLessThan(
            strpos($deploy, 'lifedash-local-agents-ensure'),
            strpos($deploy, 'deploy/bin/lifedash-perms')
        );
        $provision = (string) file_get_contents($root . '/deploy/provision.sh');
        self::assertStringContainsString('lifedash-local-agents-ensure', $provision);
        self::assertLessThan(
            strpos($provision, 'lifedash-local-agents-ensure'),
            strpos($provision, 'deploy/bin/lifedash-perms')
        );
        $agents = (string) file_get_contents($root . '/deploy/lib/local-agents.sh');
        self::assertStringContainsString('systemctl daemon-reload', $agents);
        self::assertStringContainsString('systemctl try-restart opencode-serve.service', $agents);
        $sql = (string) file_get_contents($root . '/database/pgsql/0076_opencode_job_output.sql');
        self::assertStringContainsString('ADD COLUMN output_text', $sql);
        self::assertStringNotContainsString('DROP ', $sql);
        $backend = (string) file_get_contents($root . '/database/pgsql/0077_agent_job_backend.sql');
        self::assertStringContainsString('ADD COLUMN backend', $backend);
        self::assertStringNotContainsString('DROP ', $backend);
    }

    public function testCliPromptCannotBecomeAFlag(): void
    {
        $cfg = $this->opencodeConfig();
        $cfg['claude_binary'] = '/usr/local/bin/claude';
        $cfg['grok_binary'] = '/usr/local/bin/grok';
        $prompt = '--dangerously-skip-permissions';
        $claude = CliWorker::command('claude', array_merge($cfg, ['model' => 'claude-sonnet-4-5']), '/srv/dev/demo', $prompt);
        $dash = array_search('--', $claude['args'], true);
        self::assertIsInt($dash);
        self::assertGreaterThan(0, $dash);
        self::assertSame($prompt, $claude['args'][$dash + 1]);
        self::assertNotContains($prompt, array_slice($claude['args'], 0, $dash));
        $grok = CliWorker::command('grok', array_merge($cfg, ['model' => 'grok-4']), '/srv/dev/demo', $prompt);
        self::assertSame(['--model', 'grok-4', '--single=' . $prompt], $grok['args']);
        self::assertNotContains($prompt, $grok['args']);
    }

    public function testProviderModelsCliCommandsAndRedaction(): void
    {
        foreach (['anthropic/claude-sonnet-4-5', 'github-copilot/gpt-4.1', 'xai/grok-4', 'opencode/big-pickle', 'openai/gpt'] as $model) {
            $saved = OpenCodeSettings::merge([], ['model' => $model]);
            self::assertSame($model, $saved['model']);
            self::assertSame(substr($model, 0, (int) strpos($model, '/')), CliWorker::providerOf('opencode', $model));
        }
        $key = 'sk-ant-test-secret';
        $xai = 'xai-test-secret-key';
        $cfg = $this->opencodeConfig();
        $cfg['claude_binary'] = '/usr/local/bin/claude';
        $cfg['grok_binary'] = '/usr/local/bin/grok';
        $cfg['anthropic_api_key'] = $key;
        $cfg['xai_api_key'] = $xai;
        $cfg['claude_model'] = 'claude-sonnet-4-5';
        $claude = OpenCodeJobs::command('code', array_merge($cfg, [
            'backend' => 'claude',
            'model' => 'claude-sonnet-4-5',
        ]), '/srv/dev/demo', 'edit the readme');
        self::assertSame('/usr/local/bin/claude', $claude['binary']);
        self::assertSame('-p', $claude['args'][0]);
        self::assertSame('--', $claude['args'][count($claude['args']) - 2]);
        self::assertSame('edit the readme', $claude['args'][count($claude['args']) - 1]);
        self::assertContains('stream-json', $claude['args']);
        self::assertContains('--verbose', $claude['args']);
        self::assertContains('claude-sonnet-4-5', $claude['args']);
        self::assertNotContains($key, $claude['args']);
        self::assertSame($key, $claude['env']['ANTHROPIC_API_KEY']);
        self::assertArrayNotHasKey('XAI_API_KEY', $claude['env']);
        self::assertSame('/srv/dev/demo', $claude['cwd']);
        $grok = OpenCodeJobs::command('code', array_merge($cfg, [
            'backend' => 'grok',
            'model' => 'grok-4',
        ]), '/srv/dev/demo', 'edit the readme');
        self::assertSame(['--model', 'grok-4', '--single=edit the readme'], $grok['args']);
        self::assertSame($xai, $grok['env']['XAI_API_KEY']);
        self::assertNotContains($xai, $grok['args']);
        $env = Command::environment('/usr/local/bin/claude', ['ANTHROPIC_API_KEY' => $key, 'PATH' => '/tmp']);
        self::assertSame($key, $env['ANTHROPIC_API_KEY']);
        self::assertStringStartsWith('/usr/local/bin:', $env['PATH']);
        $dropped = Command::environment('/usr/local/bin/grok', ['XAI_API_KEY' => "bad\nkey"]);
        self::assertArrayNotHasKey('XAI_API_KEY', $dropped);
        self::assertFalse(CliWorker::pathOk('/tmp/claude', 'claude'));
        self::assertFalse(CliWorker::pathOk('/var/lib/lifedash/repos/demo/claude', 'claude'));
        self::assertFalse(CliWorker::pathOk('/var/lib/lifedash/repos/demo/grok', 'grok'));
        self::assertTrue(CliWorker::pathOk('/var/lib/lifedash/.local/bin/claude', 'claude'));
        self::assertFalse(CliWorker::installed('claude', ['claude_binary' => '/tmp/claude'], static fn (): bool => true));
        self::assertTrue(CliWorker::installed('grok', [], static fn (string $path): bool => $path === '/usr/bin/grok'));

        $jobs = $this->make(new MemoryAgentLedger(), static fn (): array => [
            'code' => 0,
            'out' => implode("\n", [
                '{"type":"assistant","message":{"content":[{"type":"text","text":"Edited ' . $key . '"}]}}',
                '{"type":"result","result":"Edited ' . $key . '","num_turns":2,"total_cost_usd":0.01,"usage":{"input_tokens":3,"output_tokens":4}}',
            ]),
            'err' => $key,
        ], 1, $cfg);
        $queued = $jobs->queue(1, ['kind' => 'code', 'prompt' => 'edit', 'repo' => 'demo', 'backend' => 'claude']);
        self::assertSame('claude', $queued['backend']);
        self::assertSame('claude-sonnet-4-5', $queued['model']);
        self::assertSame('anthropic', $queued['provider']);
        $jobs->approve(1, $queued['id'], true);
        $plan = $this->spawned[0]['plan'];
        self::assertNotContains($key, $plan['args']);
        self::assertSame($key, $plan['env']['ANTHROPIC_API_KEY']);
        $jobs->perform(1, $queued['id']);
        $done = $jobs->get(1, $queued['id']);
        self::assertSame('completed', $done['status']);
        self::assertStringContainsString('[redacted]', $done['output']);
        self::assertStringNotContainsString($key, $done['output']);
        self::assertStringNotContainsString($key, $done['error']);
        self::assertSame(2, $done['steps']);
        self::assertSame(7, $done['total_tokens']);
        self::assertSame('0.010000', $done['cost_usd']);
        $plain = CliWorker::parse('grok', "hello from grok\n");
        self::assertSame('hello from grok', $plain['text']);
        $json = CliWorker::parse('grok', '{"response":"done","usage":{"input_tokens":1,"output_tokens":1}}');
        self::assertSame('done', $json['text']);
        self::assertSame(2, $json['total_tokens']);

        $missing = $this->make(
            new MemoryAgentLedger(),
            static fn (): array => ['code' => 0, 'out' => '', 'err' => ''],
            1,
            $cfg,
            null,
            null,
            static fn (string $backend): bool => $backend === 'opencode'
        );
        try {
            $missing->queue(1, ['kind' => 'code', 'prompt' => 'no', 'repo' => 'demo', 'backend' => 'grok', 'model' => 'grok-4']);
            self::fail('A missing Grok CLI should be refused.');
        } catch (ValidationException $e) {
            self::assertStringContainsString('not installed', $e->getMessage());
        }
        try {
            $jobs->queue(1, ['kind' => 'review', 'prompt' => 'look', 'repo' => 'demo', 'backend' => 'claude']);
            self::fail('Review on Claude Code should be refused.');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('backend', $e->fields());
        }
        $view = OpenCodeSettings::present(OpenCodeSettings::merge([], [
            'anthropic_api_key' => $key,
            'xai_api_key' => $xai,
        ]));
        $encoded = json_encode($view, JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString($key, $encoded);
        self::assertStringNotContainsString($xai, $encoded);
        self::assertNotSame('', $view['anthropic_api_key_hint']);
        $providers = CliWorker::providers(Command::OPENCODE, true, [], static fn (): array => [
            'code' => 0,
            'out' => "anthropic/claude-sonnet-4-5\nollama/lifedash-coder\n",
        ]);
        self::assertSame('anthropic', $providers[0]['provider']);
        $fallback = CliWorker::providers(Command::OPENCODE, true, ['lifedash-coder'], static fn (): array => ['code' => 1, 'out' => '']);
        self::assertSame(['ollama/lifedash-coder'], $fallback[0]['models']);
    }

    public function testQueueDoesNotRunAndApprovalIsRequired(): void
    {
        $calls = 0;
        $jobs = $this->jobs(function () use (&$calls): array {
            $calls++;

            return ['code' => 0, 'out' => '{"steps":1,"usage":{"total_tokens":4,"cost_usd":"0.010000"},"diff":"diff --git a/a b/a"}', 'err' => ''];
        });
        $queued = $jobs->queue(7, ['kind' => 'code', 'prompt' => 'Add a test', 'title' => 'Tests', 'repo' => 'demo']);
        self::assertSame('pending_approval', $queued['status']);
        self::assertSame(0, $calls);
        try {
            $jobs->approve(7, $queued['id'], false);
            self::fail('Approval without confirm should be refused.');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('confirm', $e->fields());
        }
        self::assertSame(0, $calls);
        self::assertSame('pending_approval', $jobs->get(7, $queued['id'])['status']);
    }

    public function testApproveDispatchesReviewWithoutAttachingAndRecordsCost(): void
    {
        $seen = [];
        $secret = 'local-secret-value';
        $ledger = new MemoryAgentLedger();
        $cfg = $this->opencodeConfig();
        $cfg['password'] = $secret;
        $jobs = $this->make($ledger, function (string $binary, array $args, int $timeout, array $env) use (&$seen, $secret): array {
            $seen = [$binary, $args, $timeout, $env];

            return [
                'code' => 0,
                'out'  => '{"steps":2,"tests":"OK (3 tests)","usage":{"prompt_tokens":3,"completion_tokens":1},"cost":0.02,"text":"' . $secret . '"}',
                'err'  => $secret,
            ];
        }, 1, $cfg);
        $queued = $jobs->queue(3, [
            'kind'   => 'review',
            'prompt' => 'Check the patch',
            'title'  => 'First pass',
            'repo'   => 'demo',
        ]);
        $started = $jobs->approve(3, $queued['id'], true);
        self::assertSame('running', $started['status']);
        self::assertSame([], $seen);
        self::assertSame(5100 + (int) $queued['id'], $started['pgid']);
        $plan = $this->spawned[0]['plan'];
        self::assertSame(Command::OPENCODE, $plan['binary']);
        self::assertNotContains('--attach', $plan['args']);
        self::assertSame('--dir', $plan['args'][1]);
        self::assertSame('/srv/dev/demo', $plan['args'][2]);
        self::assertSame('pr-reviewer', $plan['args'][6]);
        self::assertSame('--', $plan['args'][9]);
        self::assertStringContainsString('Do not edit files', $plan['args'][10]);
        self::assertSame(OpenCodeJobs::REVIEW_CONFIG, $plan['env']['OPENCODE_CONFIG_DIR']);
        self::assertSame('1', $plan['env']['OPENCODE_DISABLE_PROJECT_CONFIG']);
        self::assertSame(OpenCodeJobs::REVIEW_PERMISSION, $plan['env']['OPENCODE_PERMISSION']);
        self::assertArrayNotHasKey('OPENCODE_SERVER_PASSWORD', $plan['env']);
        $jobs->perform(3, $queued['id']);
        $done = $jobs->get(3, $queued['id']);
        self::assertSame(Command::OPENCODE, $seen[0]);
        self::assertSame(120, $seen[2]);
        self::assertArrayNotHasKey('OPENCODE_SERVER_PASSWORD', $seen[3]);
        self::assertSame('completed', $done['status']);
        self::assertSame('OK (3 tests)', $done['tests']);
        self::assertSame(4, $done['total_tokens']);
        self::assertSame('0.020000', $done['cost_usd']);
        self::assertStringNotContainsString($secret, json_encode($done, JSON_THROW_ON_ERROR));
        $runs = (new AgentActivity($ledger))->list(3, 10);
        self::assertSame('opencode', $runs['runs'][0]['source']);
        self::assertSame('review', $runs['runs'][0]['kind']);
        self::assertSame(4, $runs['totals']['total_tokens']);
        self::assertSame('all_time', $runs['totals']['span']);
        self::assertStringNotContainsString($secret, json_encode($runs, JSON_THROW_ON_ERROR));
    }

    public function testPreflightInvokesTheGateAndCodeAttachesWithDir(): void
    {
        $preflight = OpenCodeJobs::command('preflight', $this->opencodeConfig(), '/srv/dev/demo', 'lint');
        self::assertSame(OpenCodeJobs::PREFLIGHT_BIN, $preflight['binary']);
        self::assertSame(['--repo', '/srv/dev/demo', '--changes', 'lint'], $preflight['args']);
        self::assertArrayNotHasKey('OPENCODE_SERVER_PASSWORD', $preflight['env']);
        self::assertSame(Command::OPENCODE, $preflight['env']['PREFLIGHT_OPENCODE']);
        $review = OpenCodeJobs::argv('review', 'ollama/lifedash-coder', 4096, 'look');
        self::assertSame('pr-reviewer', $review[6]);
        self::assertNotContains('--attach', $review);
        $code = OpenCodeJobs::argv('code', 'ollama/lifedash-coder', 4096, '--dangerously');
        self::assertSame('--attach', $code[1]);
        self::assertSame('http://127.0.0.1:4096', $code[2]);
        self::assertSame('--dir', $code[3]);
        self::assertSame('build', $code[8]);
        self::assertSame('--', $code[11]);
        self::assertSame('--dangerously', $code[12]);
    }

    public function testFinishingAJobStartsTheNextQueuedJob(): void
    {
        $calls = 0;
        $ledger = new MemoryAgentLedger();
        $jobs = $this->make($ledger, function () use (&$calls): array {
            $calls++;

            return ['code' => 0, 'out' => '', 'err' => ''];
        });
        $first = $jobs->queue(1, ['kind' => 'code', 'prompt' => 'One', 'repo' => 'demo']);
        $second = $jobs->queue(1, ['kind' => 'code', 'prompt' => 'Two', 'repo' => 'demo']);
        $running = $jobs->approve(1, $first['id'], true);
        self::assertSame('running', $running['status']);
        self::assertSame(0, $calls);
        $held = $jobs->approve(1, $second['id'], true);
        self::assertSame('queued', $held['status']);
        self::assertCount(1, $this->spawned);
        $jobs->perform(1, $first['id']);
        self::assertSame(1, $calls);
        self::assertSame('completed', $jobs->get(1, $first['id'])['status']);
        self::assertCount(2, $this->spawned);
        self::assertSame('running', $jobs->get(1, $second['id'])['status']);
        $jobs->perform(1, $second['id']);
        self::assertSame(2, $calls);
        self::assertSame('completed', $jobs->get(1, $second['id'])['status']);
    }

    public function testReadsDoNotStartQueuedJobsAndDrainDoes(): void
    {
        $calls = 0;
        $ledger = new MemoryAgentLedger();
        $jobs = $this->make($ledger, function () use (&$calls): array {
            $calls++;

            return ['code' => 0, 'out' => '', 'err' => ''];
        });
        $first = $jobs->queue(1, ['kind' => 'code', 'prompt' => 'One', 'repo' => 'demo']);
        $second = $jobs->queue(1, ['kind' => 'code', 'prompt' => 'Two', 'repo' => 'demo']);
        $jobs->approve(1, $first['id'], true);
        $jobs->approve(1, $second['id'], true);
        self::assertSame(0, $calls);
        self::assertCount(1, $this->spawned);
        self::assertSame('queued', $jobs->get(1, $second['id'])['status']);
        self::assertSame('queued', self::jobStatus($jobs->list(1, 10)['jobs'], $second['id']));
        self::assertCount(1, $this->spawned);
        self::assertTrue($ledger->transition(1, $first['id'], ['running'], [
            'status'      => 'completed',
            'finished_at' => gmdate('Y-m-d H:i:s'),
        ]));
        $jobs->sweep(1);
        $jobs->list(1, 10);
        $jobs->get(1, $second['id']);
        self::assertSame(0, $calls);
        self::assertCount(1, $this->spawned);
        self::assertSame('queued', $jobs->get(1, $second['id'])['status']);
        try {
            $jobs->drain(1, false);
            self::fail('Drain without confirm should be refused.');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('confirm', $e->fields());
        }
        self::assertCount(1, $this->spawned);
        $jobs->drain(1, true);
        self::assertSame(0, $calls);
        self::assertCount(2, $this->spawned);
        self::assertSame('running', $jobs->get(1, $second['id'])['status']);
        $jobs->perform(1, $second['id']);
        self::assertSame(1, $calls);
        self::assertSame('completed', $jobs->get(1, $second['id'])['status']);
    }

    public function testStaleRunningJobIsClearedBeforeTheCapIsCounted(): void
    {
        $calls = 0;
        $ledger = new MemoryAgentLedger();
        $jobs = $this->make($ledger, function () use (&$calls): array {
            $calls++;

            return ['code' => 0, 'out' => '', 'err' => ''];
        }, 1, null, function (int $pgid): void {
            $this->killed[] = $pgid;
        });
        $cutoff = time() - OpenCodeJobs::TIMEOUT - OpenCodeJobs::GRACE;
        $stale = $ledger->insertJob(1, [
            'kind' => 'code', 'title' => 'Stuck', 'prompt' => 'old', 'status' => 'running',
            'model' => 'ollama/lifedash-coder', 'provider' => 'ollama',
            'started_at' => gmdate('Y-m-d H:i:s', $cutoff - 5),
            'pgid' => 4242,
        ]);
        $unstarted = $ledger->insertJob(1, [
            'kind' => 'code', 'title' => 'No clock', 'prompt' => 'old', 'status' => 'running',
            'model' => 'ollama/lifedash-coder', 'provider' => 'ollama',
        ]);
        $fresh = $ledger->insertJob(1, [
            'kind' => 'code', 'title' => 'Live', 'prompt' => 'now', 'status' => 'running',
            'model' => 'ollama/lifedash-coder', 'provider' => 'ollama',
            'started_at' => gmdate('Y-m-d H:i:s', $cutoff + 10),
        ]);
        $waiting = $ledger->insertJob(1, [
            'kind' => 'review', 'title' => 'Next', 'prompt' => 'look', 'status' => 'queued',
            'model' => 'ollama/lifedash-coder', 'provider' => 'ollama',
            'repo' => 'demo', 'work_dir' => '/srv/dev/demo',
        ]);
        $listed = $jobs->list(1, 10);
        self::assertSame(0, $calls);
        self::assertSame([], $this->killed);
        self::assertSame('failed', $jobs->get(1, $stale['id'])['status']);
        self::assertSame(124, $jobs->get(1, $stale['id'])['exit_code']);
        self::assertSame(OpenCodeJobs::STALE_ERROR, $jobs->get(1, $stale['id'])['error']);
        self::assertSame('failed', $jobs->get(1, $unstarted['id'])['status']);
        self::assertSame('running', $jobs->get(1, $fresh['id'])['status']);
        self::assertSame('queued', $jobs->get(1, $waiting['id'])['status']);
        self::assertSame(1, $listed['concurrency']['running']);
        self::assertFalse($ledger->transition(1, $stale['id'], ['running'], ['status' => 'completed']));
        self::assertSame('failed', $ledger->getJob(1, $stale['id'])['status']);
        $runs = (new AgentActivity($ledger))->list(1, 10);
        self::assertCount(2, $runs['runs']);
        self::assertSame('failed', $runs['runs'][0]['status']);

        $ledger->transition(1, $fresh['id'], ['running'], [
            'status'      => 'completed',
            'finished_at' => gmdate('Y-m-d H:i:s'),
        ]);
        $jobs->list(1, 10);
        $jobs->get(1, $waiting['id']);
        self::assertSame(0, $calls);
        self::assertSame('queued', $jobs->get(1, $waiting['id'])['status']);
        $jobs->drain(1, true);
        self::assertSame(0, $calls);
        self::assertSame('running', $jobs->get(1, $waiting['id'])['status']);
        $jobs->perform(1, $waiting['id']);
        self::assertSame(1, $calls);
        self::assertSame('completed', $jobs->get(1, $waiting['id'])['status']);
        $runs = (new AgentActivity($ledger))->list(1, 10);
        self::assertCount(3, $runs['runs']);
        $jobs->list(1, 10);
        self::assertCount(3, (new AgentActivity($ledger))->list(1, 10)['runs']);
    }

    public function testApproveAndRejectRequireThePreviousStatus(): void
    {
        $calls = 0;
        $ledger = new MemoryAgentLedger();
        $jobs = $this->make($ledger, function () use (&$calls): array {
            $calls++;

            return ['code' => 0, 'out' => '', 'err' => ''];
        });
        $rejected = $jobs->queue(1, ['kind' => 'code', 'prompt' => 'No', 'repo' => 'demo']);
        self::assertSame('rejected', $jobs->reject(1, $rejected['id'])['status']);
        try {
            $jobs->approve(1, $rejected['id'], true);
            self::fail('Approve should lose when reject already won.');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('confirm', $e->fields());
        }
        self::assertSame('rejected', $jobs->get(1, $rejected['id'])['status']);
        self::assertSame(0, $calls);

        $running = $jobs->queue(1, ['kind' => 'code', 'prompt' => 'Yes', 'repo' => 'demo']);
        $jobs->approve(1, $running['id'], true);
        try {
            $jobs->reject(1, $running['id']);
            self::fail('Reject should lose when the job is already running.');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('id', $e->fields());
        }
        self::assertSame('running', $ledger->getJob(1, $running['id'])['status']);

        $pending = $jobs->queue(1, ['kind' => 'preflight', 'prompt' => 'Race', 'repo' => 'demo']);
        self::assertTrue($ledger->transition(1, $pending['id'], ['pending_approval'], [
            'status'      => 'queued',
            'approved_at' => gmdate('Y-m-d H:i:s'),
        ]));
        self::assertFalse($ledger->transition(1, $pending['id'], ['pending_approval'], [
            'status'      => 'rejected',
            'finished_at' => gmdate('Y-m-d H:i:s'),
        ]));
        self::assertSame('queued', $ledger->getJob(1, $pending['id'])['status']);
        try {
            $jobs->approve(1, $pending['id'], true);
            self::fail('A second approve should not run the job.');
        } catch (ValidationException) {
            self::assertSame('queued', $ledger->getJob(1, $pending['id'])['status']);
        }
        self::assertSame(0, $calls);
        self::assertCount(1, $this->spawned);
    }

    public function testConcurrencyCapLeavesTheNextJobQueued(): void
    {
        $calls = 0;
        $jobs = $this->jobs(function () use (&$calls): array {
            $calls++;

            return ['code' => 0, 'out' => '', 'err' => '', 'running' => true];
        }, 1);
        $first = $jobs->queue(1, ['kind' => 'code', 'prompt' => 'One', 'repo' => 'demo']);
        $second = $jobs->queue(1, ['kind' => 'code', 'prompt' => 'Two', 'repo' => 'demo']);
        $jobs->approve(1, $first['id'], true);
        $jobs->approve(1, $second['id'], true);
        self::assertSame(0, $calls);
        self::assertCount(1, $this->spawned);
        self::assertSame('running', $jobs->get(1, $first['id'])['status']);
        self::assertSame('queued', $jobs->get(1, $second['id'])['status']);
        $listed = $jobs->list(1, 10);
        self::assertSame(1, $listed['concurrency']['limit']);
        self::assertSame(1, $listed['concurrency']['running']);
    }

    public function testAHigherCapStartsThatManyWorkersBeforeReturning(): void
    {
        $calls = 0;
        $jobs = $this->jobs(function () use (&$calls): array {
            $calls++;

            return ['code' => 0, 'out' => '', 'err' => ''];
        }, 2);
        $ids = [];
        foreach (['One', 'Two', 'Three'] as $prompt) {
            $ids[] = (int) $jobs->queue(1, ['kind' => 'code', 'prompt' => $prompt, 'repo' => 'demo'])['id'];
        }
        foreach ($ids as $id) {
            $jobs->approve(1, $id, true);
        }
        self::assertSame(0, $calls);
        self::assertCount(2, $this->spawned);
        self::assertSame('running', $jobs->get(1, $ids[0])['status']);
        self::assertSame('running', $jobs->get(1, $ids[1])['status']);
        self::assertSame('queued', $jobs->get(1, $ids[2])['status']);
    }

    public function testRejectDoesNotRun(): void
    {
        $calls = 0;
        $jobs = $this->jobs(function () use (&$calls): array {
            $calls++;

            return ['code' => 0, 'out' => '', 'err' => ''];
        });
        $queued = $jobs->queue(2, ['kind' => 'preflight', 'prompt' => 'phpunit', 'repo' => 'demo']);
        $rejected = $jobs->reject(2, $queued['id']);
        self::assertSame('rejected', $rejected['status']);
        self::assertSame(0, $calls);
        $this->expectException(NotFoundException::class);
        $jobs->get(9, $queued['id']);
    }

    public function testSettingsListenOnTheLanAndMaskThePassword(): void
    {
        $stored = OpenCodeSettings::merge([], [
            'binary'      => Command::OPENCODE,
            'model'       => 'ollama/lifedash-coder',
            'port'        => '4096',
            'concurrency' => '1',
            'password'    => 'correct-horse',
            'access'      => 'local',
        ]);
        $view = OpenCodeSettings::present($stored);
        self::assertSame(Command::OPENCODE, $view['binary']);
        self::assertSame('ollama/lifedash-coder', $view['model']);
        self::assertSame(1, $view['concurrency']);
        self::assertSame('lan', $stored['access']);
        self::assertSame('0.0.0.0', $stored['bind']);
        self::assertSame('lan', $view['access']);
        self::assertSame('0.0.0.0', $view['bind']);
        self::assertFalse($view['cloudflare']);
        self::assertSame('none', $view['relay']);
        self::assertSame('orse', $view['password_hint']);
        self::assertStringNotContainsString('correct-horse', json_encode($view, JSON_THROW_ON_ERROR));
        self::assertStringContainsString('OpenTunnel', $view['detail']);
        self::assertStringContainsString('port 4096', $view['detail']);
        self::assertStringContainsString('basic auth', $view['detail']);
        self::assertSame('http://127.0.0.1:4096', $view['local_url']);
        $kept = OpenCodeSettings::merge($stored, ['password' => '   ']);
        self::assertSame('correct-horse', $kept['password']);
        try {
            OpenCodeSettings::merge($stored, ['port' => 4100]);
            self::fail('A port other than 4096 should be refused.');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('port', $e->fields());
            self::assertStringContainsString('4096', $e->fields()['port']);
        }
        $samePort = OpenCodeSettings::merge($stored, ['port' => '4096']);
        self::assertSame('correct-horse', $samePort['password']);
        self::assertSame(4096, $samePort['port']);
        $stale = $stored;
        $stale['port'] = 4100;
        self::assertSame(4096, OpenCodeSettings::present($stale)['port']);
    }

    public function testCapIsMachineWideAndPreflightReadsTheRunRecord(): void
    {
        $calls = 0;
        $ledger = new MemoryAgentLedger();
        $jobs = $this->make($ledger, function () use (&$calls): array {
            $calls++;

            return [
                'code'    => 0,
                'out'     => '',
                'err'     => '',
                'summary' => 'checks green',
                'diff'    => 'diff --git a/a b/a',
                'record'  => [
                    'schema' => 'preflight.run.v1',
                    'review' => [
                        'tool_calls' => 2,
                        'tokens'     => ['input' => 5, 'output' => 1],
                        'cost_usd'   => 0,
                    ],
                ],
            ];
        });
        $ledger->insertJob(9, [
            'kind' => 'code', 'title' => 'Other', 'prompt' => 'x', 'status' => 'running',
            'model' => 'ollama/lifedash-coder', 'provider' => 'ollama',
            'started_at' => gmdate('Y-m-d H:i:s'),
        ]);
        $mine = $jobs->queue(1, ['kind' => 'code', 'prompt' => 'Mine', 'repo' => 'demo']);
        self::assertSame('queued', $jobs->approve(1, $mine['id'], true)['status']);
        self::assertSame([], $this->spawned);
        self::assertSame(1, $jobs->list(1, 10)['concurrency']['running']);
        $jobs->reject(1, $mine['id']);
        $ledger->transition(9, (int) $ledger->listJobs(9, 1)[0]['id'], ['running'], [
            'status' => 'completed', 'finished_at' => gmdate('Y-m-d H:i:s'),
        ]);
        $preflight = $jobs->queue(1, ['kind' => 'preflight', 'prompt' => 'lint', 'repo' => 'demo']);
        $jobs->approve(1, $preflight['id'], true);
        self::assertSame(OpenCodeJobs::PREFLIGHT_BIN, $this->spawned[0]['plan']['binary']);
        self::assertSame(0, $calls);
        $jobs->perform(1, $preflight['id']);
        $done = $jobs->get(1, $preflight['id']);
        self::assertSame('completed', $done['status']);
        self::assertSame('checks green', $done['tests']);
        self::assertStringContainsString('diff --git', $done['diff']);
        self::assertSame(6, $done['total_tokens']);
    }

    public function testRepoAllowlistRejectsTraversalAndASymlinkOutside(): void
    {
        $resolve = static fn (string $path): string => $path;
        $stored = OpenCodeSettings::merge([], [
            'repos' => "demo /srv/dev/demo\n",
        ], $resolve);
        self::assertSame([['name' => 'demo', 'path' => '/srv/dev/demo']], $stored['repos']);
        try {
            OpenCodeSettings::merge([], ['repos' => [['name' => 'bad', 'path' => '/srv/dev/../etc']]], $resolve);
            self::fail('A path with .. should be refused.');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('repo', $e->fields());
        }
        try {
            OpenCodeSettings::merge([], [
                'repos' => [['name' => 'link', 'path' => '/srv/dev/link']],
            ], static fn (): string => '/tmp/outside');
            self::fail('A symlink that leaves the allowlist should be refused.');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('repo', $e->fields());
        }
    }

    public function testSettingsRejectRemoteBindAndAHighCap(): void
    {
        foreach ([
            ['hostname' => '0.0.0.0'],
            ['tunnel' => 'https://example.trycloudflare.com'],
            ['access' => 'public'],
            ['binary' => '/tmp/opencode'],
            ['model' => 'OPENAI/gpt'],
            ['model' => 'ollama/../secret'],
            ['backend' => 'shell'],
            ['concurrency' => 0],
            ['concurrency' => 8],
            ['port' => 80],
        ] as $input) {
            try {
                OpenCodeSettings::merge([], $input);
                self::fail('Expected a validation error for ' . json_encode($input));
            } catch (ValidationException) {
                self::assertTrue(true);
            }
        }
    }

    public function testFleetCardOmitsThePasswordAndJoinsTheThree(): void
    {
        $ledger = new MemoryAgentLedger();
        $ledger->insertJob(5, [
            'kind' => 'code', 'title' => 'Busy', 'prompt' => 'x', 'status' => 'running',
            'model' => 'ollama/lifedash-coder', 'provider' => 'ollama',
        ]);
        $agents = new LocalAgents(
            new Gateway('', static fn (): array => ['status' => 0, 'json' => null]),
            new FleetChatMemory()
        );
        $secret = 'correct-horse';
        $status = (new FleetStatus(
            $agents,
            OpenCodeSettings::present(OpenCodeSettings::merge([], [
                'password' => $secret,
                'model'    => 'ollama/lifedash-coder',
            ])),
            $ledger,
            static fn (int $userId): array => $userId === 5 ? [['id' => 'api_1', 'title' => 'Dashboard']] : [],
            static fn (): array => ['reachable' => true, 'models' => ['lifedash-coder'], 'detail' => '1 models on 127.0.0.1:11434.'],
            static fn (int $port): array => ['reachable' => false, 'detail' => 'OpenCode is not answering on 127.0.0.1:' . $port . '.'],
            static fn (): string => '1.19.5'
        ))->snapshot(5);
        self::assertSame('1.19.5', $status['opencode']['version']);
        self::assertSame('ollama/lifedash-coder', $status['opencode']['model']);
        self::assertSame('http://127.0.0.1:4096', $status['opencode']['server']['url']);
        self::assertSame('lan', $status['opencode']['access']);
        self::assertFalse($status['opencode']['cloudflare']);
        self::assertSame('none', $status['opencode']['relay']);
        self::assertSame(['lifedash-coder'], $status['ollama']['models']);
        self::assertSame('Dashboard', $status['hermes']['sessions'][0]['title']);
        self::assertSame(1, $status['concurrency']['limit']);
        self::assertSame(1, $status['concurrency']['running']);
        self::assertSame('lan', $status['access']['web']);
        self::assertSame('0.0.0.0', $status['access']['bind']);
        self::assertSame(4096, $status['opencode']['server']['port']);
        self::assertStringContainsString('port 4096', $status['access']['detail']);
        self::assertStringContainsString('basic auth', $status['access']['detail']);
        self::assertStringContainsString('LAN', $status['access']['detail']);
        self::assertStringNotContainsString('ssh -L', $status['access']['detail']);
        self::assertStringNotContainsString($secret, json_encode($status, JSON_THROW_ON_ERROR));
        self::assertFalse($status['claude']['installed']);
        self::assertFalse($status['grok']['installed']);
        self::assertSame('ollama', $status['opencode']['providers'][0]['provider']);
        self::assertContains('ollama/lifedash-coder', $status['opencode']['providers'][0]['models']);
    }

    public function testHermesPollRecordsUsageOnce(): void
    {
        $ledger = new MemoryAgentLedger();
        $memory = new FleetChatMemory();
        $memory->write(4, LocalAgents::RUNS, json_encode(['run_cost']));
        $agents = new LocalAgents(
            new Gateway(str_repeat('ab', 16), static function (string $method, string $url, ?string $body, int $timeout): array {
                unset($method, $body, $timeout);
                if (str_ends_with($url, '/health')) {
                    return ['status' => 200, 'json' => ['status' => 'ok']];
                }

                return ['status' => 200, 'json' => [
                    'status' => 'completed',
                    'output' => 'Done',
                    'steps'  => 4,
                    'usage'  => ['prompt_tokens' => 11, 'completion_tokens' => 7, 'cost_usd' => '0.300000'],
                ]];
            }),
            $memory,
            new Command(),
            new AgentActivity($ledger)
        );
        $agents->hermesPoll(4, 'run_cost');
        $agents->hermesPoll(4, 'run_cost');
        $listed = (new AgentActivity($ledger))->list(4, 10);
        self::assertCount(1, $listed['runs']);
        self::assertSame(18, $listed['runs'][0]['total_tokens']);
        self::assertSame(4, $listed['runs'][0]['steps']);
        self::assertSame('0.300000', $listed['totals']['cost_usd']);
    }

    public function testCliBinarySkipsPhpFpm(): void
    {
        $fpm = Command::cliCandidates('fpm-fcgi', '/usr/sbin/php-fpm8.3', '/usr/sbin');
        self::assertSame(['/usr/sbin/php', '/usr/bin/php'], $fpm);
        foreach ($fpm as $path) {
            self::assertStringNotContainsString('fpm', basename($path));
        }
        self::assertSame(
            ['/usr/bin/php8.3', '/usr/bin/php'],
            Command::cliCandidates('cli', '/usr/bin/php8.3', '/usr/bin')
        );
        self::assertFalse(Command::isCliPhp('/usr/sbin/php-fpm8.3'));
        self::assertFalse(Command::isCliPhp('/usr/sbin/php8.3-fpm'));
        $picked = Command::cliBinary(
            ['/usr/sbin/php-fpm8.3', '/usr/sbin/php-fpm', '/opt/php/sbin/php', '/usr/bin/php'],
            static fn (string $path): bool => str_contains($path, 'fpm') || $path === '/usr/bin/php'
        );
        self::assertSame('/usr/bin/php', $picked);
        $live = Command::cliBinary();
        self::assertStringNotContainsString('fpm', strtolower(basename($live)));
        self::assertTrue(is_executable($live));
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Missing CLI PHP binary.');
        Command::cliBinary(['/usr/sbin/php-fpm8.3'], static fn (): bool => true);
    }

    public function testDetachRunsAWorkerScript(): void
    {
        $dir = sys_get_temp_dir() . '/ld-worker-' . bin2hex(random_bytes(4));
        if (!mkdir($dir) && !is_dir($dir)) {
            self::fail('Could not create the worker directory.');
        }
        $marker = $dir . '/ran';
        $script = $dir . '/opencode-worker.php';
        file_put_contents($script, "<?php\nfile_put_contents(" . var_export($marker, true) . ", 'ran');\nsleep(8);\n");
        $proc = null;
        try {
            $proc = Command::detach(3, 9, $script);
            $deadline = microtime(true) + 2;
            $body = '';
            while (microtime(true) < $deadline) {
                $raw = @file_get_contents($marker);
                if (is_string($raw) && $raw !== '') {
                    $body = $raw;
                    break;
                }
                usleep(20000);
            }
            self::assertSame('ran', $body);
            self::assertGreaterThan(1, $proc['pid']);
            self::assertGreaterThan(1, $proc['pgid']);
            self::assertGreaterThan(0, $proc['proc_start']);
            self::assertTrue(Command::workerMatches($proc['pid'], 9, $proc['proc_start']));
            self::assertFalse(Command::workerMatches($proc['pid'], 8, $proc['proc_start']));
            self::assertFalse(Command::workerMatches($proc['pid'], 9, $proc['proc_start'] + 1));
        } finally {
            if (is_array($proc) && function_exists('posix_kill')) {
                posix_kill(-((int) $proc['pgid']), 9);
                posix_kill((int) $proc['pid'], 9);
            }
            @unlink($marker);
            @unlink($script);
            @rmdir($dir);
        }
    }

    public function testPoolDoesNotSetOpenBasedir(): void
    {
        $pool = (string) file_get_contents(dirname(__DIR__, 2) . '/deploy/php/lifedash-pool.conf');
        self::assertDoesNotMatchRegularExpression('/^php_admin_value\[open_basedir\]/m', $pool);
        self::assertStringContainsString('admin filesystem allowlist', $pool);
    }

    public function testProcOpenDevNullHonorsOpenBasedir(): void
    {
        $basedir = implode(':', array_unique(array_filter([
            dirname(PHP_BINARY),
            sys_get_temp_dir(),
            '/tmp',
            '/proc',
            '/dev/null',
        ])));
        $entries = explode(':', $basedir);
        $blocked = implode(':', array_values(array_filter(
            $entries,
            static fn (string $entry): bool => $entry !== '/dev/null'
        )));
        $probe = <<<'PHP'
$spec = [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']];
$proc = proc_open([PHP_BINARY, '-r', 'sleep(5);'], $spec, $pipes);
if (!is_resource($proc)) {
    echo "blocked\n";
    exit(0);
}
$status = proc_get_status($proc);
$pid = (int) ($status['pid'] ?? 0);
$stat = file_get_contents('/proc/' . $pid . '/stat');
$cmd = file_get_contents('/proc/' . $pid . '/cmdline');
$zero = fopen('/dev/zero', 'r');
proc_terminate($proc, 9);
proc_close($proc);
$alive = $pid > 1 && is_string($stat) && $stat !== '' && is_string($cmd) && $cmd !== '';
echo $alive ? "open\n" : "noproc\n";
echo is_resource($zero) ? "zero-open\n" : "zero-closed\n";
if (is_resource($zero)) {
    fclose($zero);
}
PHP;
        $without = $this->phpUnderOpenBasedir($blocked, $probe);
        self::assertSame("blocked\n", $without['out']);
        self::assertStringContainsString('open_basedir restriction in effect', $without['err']);
        self::assertStringContainsString('/dev/null', $without['err']);

        $with = $this->phpUnderOpenBasedir($basedir, $probe);
        self::assertSame("open\nzero-closed\n", $with['out'], $with['err']);
    }

    public function testDetachFailureMessages(): void
    {
        $this->assertDetachMessage(static fn (): array => Command::detach(0, 1), 'Invalid OpenCode worker request.');
        $this->assertDetachMessage(static fn (): array => Command::detach(1, 0), 'Invalid OpenCode worker request.');
        $missing = sys_get_temp_dir() . '/ld-missing-worker/opencode-worker.php';
        $this->assertDetachMessage(
            static fn (): array => Command::detach(1, 1, $missing),
            'Missing OpenCode worker script.'
        );
        $this->assertDetachMessage(
            static fn (): array => Command::detach(1, 1, sys_get_temp_dir() . '/other.php'),
            'OpenCode worker script is not allowed.'
        );
        $this->assertDetachMessage(
            static fn (): array => Command::detach(1, 1, sys_get_temp_dir() . "/opencode-worker.php\0extra"),
            'OpenCode worker script is not allowed.'
        );

        $dir = sys_get_temp_dir() . '/ld-detach-fail-' . bin2hex(random_bytes(4));
        if (!mkdir($dir) && !is_dir($dir)) {
            self::fail('Could not create the worker directory.');
        }
        $script = $dir . '/opencode-worker.php';
        file_put_contents($script, "<?php\n");
        $temps = [];
        try {
            $this->assertDetachMessage(
                static fn (): array => Command::detach(1, 1, $script, static fn (): false => false),
                'Could not create the OpenCode worker PID file.'
            );
            $seen = [];
            $this->assertDetachMessage(
                function () use ($script, &$seen): array {
                    return Command::detach(1, 1, $script, null, function (array $command) use (&$seen): false {
                        $seen = $command;

                        return false;
                    });
                },
                'Could not launch the OpenCode worker process.'
            );
            self::assertSame('-r', $seen[1] ?? null);
            self::assertSame($script, $seen[5] ?? null);
            self::assertSame('1', $seen[6] ?? null);
            self::assertSame('1', $seen[7] ?? null);

            $empty = tempnam(sys_get_temp_dir(), 'ldoc');
            self::assertIsString($empty);
            $temps[] = $empty;
            $this->assertDetachMessage(
                static fn (): array => Command::detach(
                    1,
                    1,
                    $script,
                    static fn (): string => $empty,
                    static function (): mixed {
                        $pipes = [];

                        return proc_open(
                            ['/bin/true'],
                            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
                            $pipes
                        );
                    }
                ),
                'OpenCode worker did not report a PID.'
            );
            self::assertFileDoesNotExist($empty);

            $stale = tempnam(sys_get_temp_dir(), 'ldoc');
            self::assertIsString($stale);
            $temps[] = $stale;
            file_put_contents($stale, "4321 4321\n");
            $signaled = [];
            $this->assertDetachMessage(
                function () use ($script, $stale, &$signaled): array {
                    return Command::detach(
                        1,
                        1,
                        $script,
                        static fn (): string => $stale,
                        static function (): mixed {
                            $pipes = [];

                            return proc_open(
                                ['/bin/true'],
                                [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
                                $pipes
                            );
                        },
                        static fn (): null => null,
                        function (int $pgid, int $signal) use (&$signaled): bool {
                            $signaled[] = [$pgid, $signal];

                            return true;
                        }
                    );
                },
                'Could not read the OpenCode worker /proc start time.'
            );
            self::assertSame([[4321, 9]], $signaled);
            self::assertFileDoesNotExist($stale);
        } finally {
            @unlink($script);
            foreach ($temps as $temp) {
                @unlink($temp);
            }
            @rmdir($dir);
        }
    }

    /**
     * @return array{out: string, err: string}
     */
    private function phpUnderOpenBasedir(string $basedir, string $code): array
    {
        $proc = proc_open(
            [PHP_BINARY, '-d', 'open_basedir=' . $basedir, '-d', 'display_errors=stderr', '-d', 'log_errors=0', '-r', $code],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        self::assertIsResource($proc);
        fclose($pipes[0]);
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($proc), (string) $err);

        return ['out' => (string) $out, 'err' => (string) $err];
    }

    private function assertDetachMessage(callable $run, string $message): void
    {
        try {
            $run();
            self::fail($message);
        } catch (\RuntimeException $e) {
            self::assertSame($message, $e->getMessage());
        }
    }

    public function testStaleSweepSkipsAMismatchedProcessAndKillsAMatch(): void
    {
        $ledger = new MemoryAgentLedger();
        $signals = [];
        $jobs = $this->make($ledger, static fn (): array => ['code' => 0, 'out' => '', 'err' => ''], 1, null, function (int $pgid) use (&$signals): void {
            $signals[] = $pgid;
        }, static fn (int $pid, int $jobId, int $start): bool => $pid === 80 && $jobId > 0 && $start === 55555);
        $cutoff = time() - OpenCodeJobs::TIMEOUT - OpenCodeJobs::GRACE;
        $mismatch = $ledger->insertJob(1, [
            'kind' => 'code', 'title' => 'Other', 'prompt' => 'old', 'status' => 'running',
            'model' => 'ollama/lifedash-coder', 'provider' => 'ollama',
            'started_at' => gmdate('Y-m-d H:i:s', $cutoff - 5),
            'pid' => 81, 'pgid' => 9001, 'proc_start' => 1,
        ]);
        $match = $ledger->insertJob(1, [
            'kind' => 'code', 'title' => 'Mine', 'prompt' => 'old', 'status' => 'running',
            'model' => 'ollama/lifedash-coder', 'provider' => 'ollama',
            'started_at' => gmdate('Y-m-d H:i:s', $cutoff - 5),
            'pid' => 80, 'pgid' => 9002, 'proc_start' => 55555,
        ]);
        $jobs->sweep(1);
        self::assertSame([9002], $signals);
        self::assertSame('failed', $jobs->get(1, $mismatch['id'])['status']);
        self::assertSame(124, $jobs->get(1, $mismatch['id'])['exit_code']);
        self::assertSame('failed', $jobs->get(1, $match['id'])['status']);
        self::assertSame(124, $jobs->get(1, $match['id'])['exit_code']);
    }

    public function testWorkerIdentityAndKillWait(): void
    {
        $rest = array_fill(0, 19, '1');
        $rest[0] = 'S';
        $rest[19] = '55555';
        self::assertSame(55555, Command::procStart('42 (php (worker)) ' . implode(' ', $rest)));
        self::assertSame(0, Command::procStart('nope'));
        $cmd = 'php' . "\0" . '/tmp/opencode-worker.php' . "\0" . '3' . "\0" . '9';
        $read = static fn (int $pid): ?array => $pid === 50 ? ['cmdline' => $cmd, 'start' => 100] : null;
        self::assertTrue(Command::workerMatches(50, 9, 100, $read));
        self::assertFalse(Command::workerMatches(50, 9, 101, $read));
        self::assertFalse(Command::workerMatches(50, 8, 100, $read));
        self::assertFalse(Command::workerMatches(51, 9, 100, $read));
        self::assertFalse(Command::workerMatches(50, 9, 100, static fn (): ?array => [
            'cmdline' => 'php' . "\0" . '/tmp/other.php' . "\0" . '3' . "\0" . '9',
            'start'   => 100,
        ]));

        $signals = [];
        $paused = 0;
        Command::killGroup(40, function (int $pgid, int $signal) use (&$signals): bool {
            $signals[] = [$pgid, $signal];

            return true;
        }, static fn (): bool => false, function () use (&$paused): void {
            $paused++;
        });
        self::assertSame([[40, 15]], $signals);
        self::assertSame(0, $paused);

        $signals = [];
        Command::killGroup(41, function (int $pgid, int $signal) use (&$signals): bool {
            $signals[] = [$pgid, $signal];

            return true;
        }, static fn (): bool => true, function () use (&$paused): void {
            $paused++;
        });
        self::assertSame([[41, 15], [41, 9]], $signals);
        self::assertSame(1, $paused);
        Command::killGroup(2147483646, null, static fn (): bool => false, static function (): void {
            self::fail('A dead process group should not wait for SIGKILL.');
        });
    }

    public function testPinnedBinaryRejectsAPathOutsideTheDataDir(): void
    {
        $command = new Command(static function (): array {
            return ['code' => 0, 'out' => 'nope', 'err' => ''];
        });
        $ran = $command->run('/tmp/opencode', ['--version'], 1, '/tmp/opencode');
        self::assertSame(127, $ran['code']);
        self::assertTrue(Command::opencodePath(Command::OPENCODE));
        $env = Command::environment(Command::OPENCODE, [
            'OPENCODE_CONFIG_DIR'             => Command::REVIEW_CONFIG,
            'OPENCODE_PERMISSION'             => OpenCodeJobs::REVIEW_PERMISSION,
            'OPENCODE_DISABLE_PROJECT_CONFIG' => '1',
            'PATH'                            => '/tmp',
            'OPENCODE_SERVER_PASSWORD'        => "bad\nsecret",
        ]);
        self::assertSame(Command::REVIEW_CONFIG, $env['OPENCODE_CONFIG_DIR']);
        self::assertArrayNotHasKey('OPENCODE_CONFIG', $env);
        self::assertSame('/usr/bin:/bin', $env['PATH']);
        self::assertArrayNotHasKey('OPENCODE_SERVER_PASSWORD', $env);
    }

    public function testReadRoutesDoNotPump(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Api/V1/ExtendedApi.php');
        $jobs = (string) file_get_contents(dirname(__DIR__, 2) . '/public/assets/js/agents-fleet.js');
        self::assertStringContainsString('$jobs()->sweep($u)', $src);
        self::assertStringNotContainsString('$jobs()->pump(', $src);
        self::assertStringContainsString("post('/api/v1/agents/opencode/jobs/pump'", $src);
        self::assertStringContainsString('->drain($u, $this->runner->body()[\'confirm\'] ?? false)', $src);
        self::assertStringContainsString("window.LD.api.get('/agents/status')", $jobs);
        self::assertStringContainsString("window.LD.api.get('/agents/opencode/jobs')", $jobs);
        self::assertStringContainsString("window.LD.api.post('/agents/opencode/jobs/pump', { confirm: true })", $jobs);
        $start = (int) strpos($jobs, 'function load()');
        $end = (int) strpos($jobs, 'function renderStatus');
        $load = substr($jobs, $start, $end - $start);
        self::assertStringNotContainsString('jobs/pump', $load);
        self::assertSame('agents:read', Scope::forPath('/api/v1/agents/status', false));
        self::assertSame('agents:read', Scope::forPath('/api/v1/agents/opencode/jobs', false));
        self::assertSame('agents:read', Scope::forPath('/api/v1/agents/opencode/jobs/4', false));
        self::assertSame('agents:write', Scope::forPath('/api/v1/agents/opencode/jobs/pump', true));
        self::assertSame('agents:read', Scope::forPath('/api/v1/opencode/models', false));
        self::assertSame('agents:read', Scope::forPath('/api/v1/agents/opencode/models', false));
        self::assertSame('agents:read', Scope::forPath('/api/v1/agents/opencode/settings', false));
        self::assertSame('agents:write', Scope::forPath('/api/v1/agents/opencode/settings', true));
        self::assertStringContainsString("post('/api/v1/agents/opencode/settings'", $src);
        self::assertStringContainsString('assertAgentsWrite()', $src);
        self::assertFalse(Scope::allows(['*'], 'agents:read'));
        self::assertFalse(Scope::allows(['*'], 'agents:write'));
        self::assertFalse(Scope::allows(Scope::normalize(['read']), 'agents:read'));
        self::assertFalse(Scope::allows(Scope::normalize(['write']), 'agents:write'));
        self::assertTrue(Scope::allows(['agents:write'], 'agents:read'));
        self::assertTrue(Scope::allows(['agents:read'], 'agents:read'));
        self::assertFalse(Scope::allows(['agents:read'], 'agents:write'));
    }

    /**
     * @param list<array<string, mixed>> $jobs
     */
    private static function jobStatus(array $jobs, int $id): string
    {
        foreach ($jobs as $job) {
            if ((int) $job['id'] === $id) {
                return (string) $job['status'];
            }
        }

        return '';
    }

    /**
     * @param callable(string, list<string>, int, array<string, string>): array{code: int, out: string, err: string} $runner
     * @param array<string, mixed>|null $config
     */
    private function jobs(callable $runner, int $cap = 1): OpenCodeJobs
    {
        return $this->make(new MemoryAgentLedger(), $runner, $cap);
    }

    /**
     * @param callable(string, list<string>, int, array<string, string>): array{code: int, out: string, err: string} $runner
     * @param array<string, mixed>|null $config
     * @param null|callable(int): void $killer
     * @param null|callable(int, int, int): bool $identity
     */
    private function make(AgentLedger $ledger, callable $runner, int $cap = 1, ?array $config = null, ?callable $killer = null, ?callable $identity = null, ?callable $ready = null): OpenCodeJobs
    {
        $this->spawned = [];
        $this->killed = [];

        return new OpenCodeJobs(
            $ledger,
            $config ?? $this->opencodeConfig($cap),
            $runner,
            null,
            function (int $userId, int $id, array $plan): array {
                $this->spawned[] = ['user' => $userId, 'id' => $id, 'plan' => $plan];

                return ['pid' => 4100 + $id, 'pgid' => 5100 + $id, 'proc_start' => 9000 + $id];
            },
            $killer,
            static fn (string $path): string => $path,
            null,
            $identity,
            $ready ?? static fn (string $backend, array $cfg): bool => true,
        );
    }

    /**
     * @param list<string> $args
     */
    private function git(string $binary, string $dir, array $args): void
    {
        $pipes = [];
        $proc = proc_open(array_merge([$binary, '-C', $dir], $args), [
            0 => ['file', '/dev/null', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ], $pipes);
        self::assertIsResource($proc);
        $err = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);
        self::assertSame(0, $code, (string) $err);
    }

    private function removeTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            if (!$item instanceof \SplFileInfo) {
                continue;
            }
            if ($item->isLink() || !$item->isDir()) {
                unlink($item->getPathname());
            } else {
                rmdir($item->getPathname());
            }
        }
        rmdir($dir);
    }

    /**
     * @return array{binary: string, model: string, port: int, concurrency: int, password: string, repos: list<array{name: string, path: string}>}
     */
    private function opencodeConfig(int $cap = 1): array
    {
        return [
            'binary'      => Command::OPENCODE,
            'model'       => 'ollama/lifedash-coder',
            'port'        => 4096,
            'concurrency' => $cap,
            'password'    => '',
            'repos'       => [['name' => 'demo', 'path' => '/srv/dev/demo']],
        ];
    }
}

final class FleetChatMemory implements ChatMemory
{
    /** @var array<string, string> */
    private array $values = [];

    public function read(int $userId, string $key): string
    {
        return $this->values[$userId . ':' . $key] ?? '';
    }

    public function write(int $userId, string $key, string $value): void
    {
        $this->values[$userId . ':' . $key] = $value;
    }
}
