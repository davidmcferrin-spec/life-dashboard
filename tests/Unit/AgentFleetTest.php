<?php

declare(strict_types=1);

namespace Dashboard\Tests\Unit;

use Dashboard\Agents\AgentActivity;
use Dashboard\Api\V1\Scope;
use Dashboard\Agents\Command;
use Dashboard\Agents\FleetStatus;
use Dashboard\Agents\LocalAgents;
use Dashboard\Agents\MemoryAgentLedger;
use Dashboard\Agents\OpenCodeJobs;
use Dashboard\Agents\OpenCodeOutput;
use Dashboard\Agents\OpenCodeSettings;
use Dashboard\Hermes\ChatMemory;
use Dashboard\Hermes\Gateway;
use Dashboard\Support\NotFoundException;
use Dashboard\Support\ValidationException;
use PHPUnit\Framework\TestCase;

final class AgentFleetTest extends TestCase
{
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
    }

    public function testQueueDoesNotRunAndApprovalIsRequired(): void
    {
        $calls = 0;
        $jobs = $this->jobs(function () use (&$calls): array {
            $calls++;

            return ['code' => 0, 'out' => '{"steps":1,"usage":{"total_tokens":4,"cost_usd":"0.010000"},"diff":"diff --git a/a b/a"}', 'err' => ''];
        });
        $queued = $jobs->queue(7, ['kind' => 'code', 'prompt' => 'Add a test', 'title' => 'Tests']);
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

    public function testApproveRunsReviewOnLoopbackAndRecordsCost(): void
    {
        $seen = [];
        $secret = 'local-secret-value';
        $ledger = new MemoryAgentLedger();
        $jobs = new OpenCodeJobs($ledger, [
            'binary'      => Command::OPENCODE,
            'model'       => 'ollama/lifedash-coder',
            'port'        => 4096,
            'concurrency' => 1,
            'password'    => $secret,
        ], function (string $binary, array $args, int $timeout, array $env) use (&$seen, $secret): array {
            $seen = [$binary, $args, $timeout, $env];

            return [
                'code' => 0,
                'out'  => '{"steps":2,"tests":"OK (3 tests)","usage":{"prompt_tokens":3,"completion_tokens":1},"cost":0.02,"text":"' . $secret . '"}',
                'err'  => $secret,
            ];
        });
        $queued = $jobs->queue(3, [
            'kind'   => 'review',
            'prompt' => 'Check the patch',
            'title'  => 'First pass',
        ]);
        $done = $jobs->approve(3, $queued['id'], true);
        self::assertSame(Command::OPENCODE, $seen[0]);
        self::assertSame('http://127.0.0.1:4096', $seen[1][2]);
        self::assertSame('ollama/lifedash-coder', $seen[1][4]);
        self::assertSame('plan', $seen[1][6]);
        self::assertSame(120, $seen[2]);
        self::assertSame($secret, $seen[3]['OPENCODE_SERVER_PASSWORD']);
        self::assertNotContains($secret, $seen[1]);
        self::assertSame('--', $seen[1][9]);
        self::assertStringNotContainsString($secret, $seen[1][10]);
        self::assertSame('completed', $done['status']);
        self::assertSame('OK (3 tests)', $done['tests']);
        self::assertSame(4, $done['total_tokens']);
        self::assertSame('0.020000', $done['cost_usd']);
        self::assertStringNotContainsString($secret, json_encode($done, JSON_THROW_ON_ERROR));
        $runs = (new AgentActivity($ledger))->list(3, 10);
        self::assertSame('opencode', $runs['runs'][0]['source']);
        self::assertSame('review', $runs['runs'][0]['kind']);
        self::assertSame(4, $runs['totals']['total_tokens']);
        self::assertStringNotContainsString($secret, json_encode($runs, JSON_THROW_ON_ERROR));
    }

    public function testPreflightUsesThePlanAgentAndCodeUsesBuild(): void
    {
        self::assertSame('plan', OpenCodeJobs::argv('preflight', 'ollama/lifedash-coder', 4096, 'lint')[6]);
        self::assertSame('build', OpenCodeJobs::argv('code', 'ollama/lifedash-coder', 4096, 'edit')[6]);
        $preflight = OpenCodeJobs::argv('preflight', 'ollama/lifedash-coder', 4096, '--help');
        self::assertSame('--', $preflight[9]);
        self::assertStringContainsString('Do not edit files', $preflight[10]);
        self::assertStringEndsWith("\n\n--help", $preflight[10]);
        $code = OpenCodeJobs::argv('code', 'ollama/lifedash-coder', 4096, '--dangerously');
        self::assertSame('json', $code[8]);
        self::assertSame('--', $code[9]);
        self::assertSame('--dangerously', $code[10]);
    }

    public function testFinishingAJobStartsTheNextQueuedJob(): void
    {
        $calls = 0;
        $secondId = 0;
        $jobs = null;
        $jobs = new OpenCodeJobs(new MemoryAgentLedger(), $this->opencodeConfig(), function () use (&$calls, &$jobs, &$secondId): array {
            $calls++;
            if ($calls === 1) {
                $second = $jobs->queue(1, ['kind' => 'code', 'prompt' => 'Two']);
                $secondId = (int) $second['id'];
                $queued = $jobs->approve(1, $secondId, true);
                if ($queued['status'] !== 'queued') {
                    throw new \RuntimeException('The second job started while the first was still running.');
                }

                return ['code' => 0, 'out' => '', 'err' => ''];
            }

            return ['code' => 0, 'out' => '', 'err' => ''];
        });
        $first = $jobs->queue(1, ['kind' => 'code', 'prompt' => 'One']);
        $done = $jobs->approve(1, $first['id'], true);
        self::assertSame('completed', $done['status']);
        self::assertSame(2, $calls);
        self::assertSame('completed', $jobs->get(1, $secondId)['status']);
    }

    public function testReadsDoNotStartQueuedJobsAndDrainDoes(): void
    {
        $calls = 0;
        $ledger = new MemoryAgentLedger();
        $jobs = new OpenCodeJobs($ledger, $this->opencodeConfig(), function () use (&$calls): array {
            $calls++;

            return ['code' => 0, 'out' => '', 'err' => '', 'running' => $calls === 1];
        });
        $first = $jobs->queue(1, ['kind' => 'code', 'prompt' => 'One']);
        $second = $jobs->queue(1, ['kind' => 'code', 'prompt' => 'Two']);
        $jobs->approve(1, $first['id'], true);
        $jobs->approve(1, $second['id'], true);
        self::assertSame(1, $calls);
        self::assertSame('queued', $jobs->get(1, $second['id'])['status']);
        self::assertSame('queued', self::jobStatus($jobs->list(1, 10)['jobs'], $second['id']));
        self::assertSame(1, $calls);
        self::assertTrue($ledger->transition(1, $first['id'], ['running'], [
            'status'      => 'completed',
            'finished_at' => gmdate('Y-m-d H:i:s'),
        ]));
        $jobs->sweep(1);
        $jobs->list(1, 10);
        $jobs->get(1, $second['id']);
        self::assertSame(1, $calls);
        self::assertSame('queued', $jobs->get(1, $second['id'])['status']);
        try {
            $jobs->drain(1, false);
            self::fail('Drain without confirm should be refused.');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('confirm', $e->fields());
        }
        self::assertSame(1, $calls);
        $jobs->drain(1, true);
        self::assertSame(2, $calls);
        self::assertSame('completed', $jobs->get(1, $first['id'])['status']);
        self::assertSame('completed', $jobs->get(1, $second['id'])['status']);
    }

    public function testStaleRunningJobIsClearedBeforeTheCapIsCounted(): void
    {
        $calls = 0;
        $ledger = new MemoryAgentLedger();
        $jobs = new OpenCodeJobs($ledger, $this->opencodeConfig(), function () use (&$calls): array {
            $calls++;

            return ['code' => 0, 'out' => '', 'err' => ''];
        });
        $cutoff = time() - OpenCodeJobs::TIMEOUT - OpenCodeJobs::GRACE;
        $stale = $ledger->insertJob(1, [
            'kind' => 'code', 'title' => 'Stuck', 'prompt' => 'old', 'status' => 'running',
            'model' => 'ollama/lifedash-coder', 'provider' => 'ollama',
            'started_at' => gmdate('Y-m-d H:i:s', $cutoff - 5),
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
        ]);
        $listed = $jobs->list(1, 10);
        self::assertSame(0, $calls);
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
        $jobs = new OpenCodeJobs($ledger, $this->opencodeConfig(), function () use (&$calls): array {
            $calls++;

            return ['code' => 0, 'out' => '', 'err' => '', 'running' => true];
        });
        $rejected = $jobs->queue(1, ['kind' => 'code', 'prompt' => 'No']);
        self::assertSame('rejected', $jobs->reject(1, $rejected['id'])['status']);
        try {
            $jobs->approve(1, $rejected['id'], true);
            self::fail('Approve should lose when reject already won.');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('confirm', $e->fields());
        }
        self::assertSame('rejected', $jobs->get(1, $rejected['id'])['status']);
        self::assertSame(0, $calls);

        $running = $jobs->queue(1, ['kind' => 'code', 'prompt' => 'Yes']);
        $jobs->approve(1, $running['id'], true);
        try {
            $jobs->reject(1, $running['id']);
            self::fail('Reject should lose when the job is already running.');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('id', $e->fields());
        }
        self::assertSame('running', $ledger->getJob(1, $running['id'])['status']);

        $pending = $jobs->queue(1, ['kind' => 'preflight', 'prompt' => 'Race']);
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
        self::assertSame(1, $calls);
    }

    public function testConcurrencyCapLeavesTheNextJobQueued(): void
    {
        $calls = 0;
        $jobs = $this->jobs(function () use (&$calls): array {
            $calls++;

            return ['code' => 0, 'out' => '', 'err' => '', 'running' => true];
        }, 1);
        $first = $jobs->queue(1, ['kind' => 'code', 'prompt' => 'One']);
        $second = $jobs->queue(1, ['kind' => 'code', 'prompt' => 'Two']);
        $jobs->approve(1, $first['id'], true);
        $jobs->approve(1, $second['id'], true);
        self::assertSame(1, $calls);
        self::assertSame('running', $jobs->get(1, $first['id'])['status']);
        self::assertSame('queued', $jobs->get(1, $second['id'])['status']);
        $listed = $jobs->list(1, 10);
        self::assertSame(1, $listed['concurrency']['limit']);
        self::assertSame(1, $listed['concurrency']['running']);
    }

    public function testRejectDoesNotRun(): void
    {
        $calls = 0;
        $jobs = $this->jobs(function () use (&$calls): array {
            $calls++;

            return ['code' => 0, 'out' => '', 'err' => ''];
        });
        $queued = $jobs->queue(2, ['kind' => 'preflight', 'prompt' => 'phpunit']);
        $rejected = $jobs->reject(2, $queued['id']);
        self::assertSame('rejected', $rejected['status']);
        self::assertSame(0, $calls);
        $this->expectException(NotFoundException::class);
        $jobs->get(9, $queued['id']);
    }

    public function testSettingsStayLocalAndMaskThePassword(): void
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
        self::assertSame('local', $view['access']);
        self::assertSame('127.0.0.1', $view['bind']);
        self::assertFalse($view['cloudflare']);
        self::assertSame('none', $view['relay']);
        self::assertSame('orse', $view['password_hint']);
        self::assertStringNotContainsString('correct-horse', json_encode($view, JSON_THROW_ON_ERROR));
        self::assertStringContainsString('OpenTunnel', $view['detail']);
        $kept = OpenCodeSettings::merge($stored, ['password' => '   ']);
        self::assertSame('correct-horse', $kept['password']);
    }

    public function testSettingsRejectRemoteBindAndAHighCap(): void
    {
        foreach ([
            ['hostname' => '0.0.0.0'],
            ['tunnel' => 'https://example.trycloudflare.com'],
            ['access' => 'public'],
            ['binary' => '/tmp/opencode'],
            ['model' => 'openai/gpt'],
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
        self::assertFalse($status['opencode']['cloudflare']);
        self::assertSame('none', $status['opencode']['relay']);
        self::assertSame(['lifedash-coder'], $status['ollama']['models']);
        self::assertSame('Dashboard', $status['hermes']['sessions'][0]['title']);
        self::assertSame(1, $status['concurrency']['limit']);
        self::assertSame(1, $status['concurrency']['running']);
        self::assertStringContainsString('ssh -L', $status['access']['detail']);
        self::assertStringNotContainsString($secret, json_encode($status, JSON_THROW_ON_ERROR));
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

    public function testPinnedBinaryRejectsAPathOutsideTheDataDir(): void
    {
        $command = new Command(static function (): array {
            return ['code' => 0, 'out' => 'nope', 'err' => ''];
        });
        $ran = $command->run('/tmp/opencode', ['--version'], 1, '/tmp/opencode');
        self::assertSame(127, $ran['code']);
        self::assertTrue(Command::opencodePath(Command::OPENCODE));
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
     * @param callable(string, list<string>, int, array<string, string>): array{code: int, out: string, err: string, running?: bool} $runner
     */
    private function jobs(callable $runner, int $cap = 1): OpenCodeJobs
    {
        return new OpenCodeJobs(new MemoryAgentLedger(), $this->opencodeConfig($cap), $runner);
    }

    /**
     * @return array{binary: string, model: string, port: int, concurrency: int, password: string}
     */
    private function opencodeConfig(int $cap = 1): array
    {
        return [
            'binary'      => Command::OPENCODE,
            'model'       => 'ollama/lifedash-coder',
            'port'        => 4096,
            'concurrency' => $cap,
            'password'    => '',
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
