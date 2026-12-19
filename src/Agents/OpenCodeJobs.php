<?php

declare(strict_types=1);

namespace Dashboard\Agents;

use Dashboard\Support\NotFoundException;
use Dashboard\Support\ValidationException;

/**
 * Queues OpenCode work and starts it only after confirm is true.
 * Approve and pump hand the job to a detached worker and return.
 * Review uses the read-only config and does not attach to opencode-serve.
 * Preflight runs lifedash-preflight and reads preflight.run.v1.
 */
final class OpenCodeJobs
{
    public const KINDS = ['code', 'review', 'preflight', 'quick'];

    public const TIMEOUT = 120;

    public const PREFLIGHT_TIMEOUT = 1800;

    public const GRACE = 30;

    public const STALE_ERROR = 'The OpenCode run timed out and was cleared so the next job can start.';

    public const REVIEW_CONFIG = '/etc/lifedash/opencode-review';

    public const REVIEW_PERMISSION = '{"*":"deny","read":{"*":"allow","*.env":"deny","*.env.*":"deny","*.env.example":"allow"},"glob":"allow","grep":"allow","list":"allow"}';

    public const PREFLIGHT_BIN = '/usr/local/bin/lifedash-preflight';

    public const PREFLIGHT_STATE = '/var/lib/lifedash/preflight';

    private const DRAIN_LIMIT = 20;

    /**
     * @param array{binary: string, model: string, port: int, concurrency: int, password: string, repos?: list<array{name: string, path: string}>}|callable(): array{binary: string, model: string, port: int, concurrency: int, password: string, repos?: list<array{name: string, path: string}>} $config
     * @param null|callable(string, list<string>, int, array<string, string>): array{code: int, out: string, err: string, running?: bool, record?: array<string, mixed>, summary?: string, diff?: string} $runner
     * @param null|callable(int, int, array<string, mixed>): array{pid: int, pgid: int, proc_start: int} $spawner
     * @param null|callable(int): void $killer
     * @param null|callable(string): string $resolve
     * @param null|callable(array<string, mixed>): array{record: array<string, mixed>, summary: string, diff: string}|null $preflight
     * @param null|callable(int, int, int): bool $identity
     * @param null|callable(string, array<string, mixed>): bool $ready
     */
    public function __construct(
        private readonly AgentLedger $ledger,
        private readonly mixed $config,
        private readonly mixed $runner = null,
        private readonly ?AgentActivity $activity = null,
        private readonly mixed $spawner = null,
        private readonly mixed $killer = null,
        private readonly mixed $resolve = null,
        private readonly mixed $preflight = null,
        private readonly mixed $identity = null,
        private readonly mixed $ready = null,
    ) {}

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function queue(int $userId, array $input): array
    {
        if (array_key_exists('confirm', $input) || array_key_exists('command', $input) || array_key_exists('args', $input)) {
            throw ValidationException::withFields([
                'confirm' => 'Queue does not run a job. Approve it after you review it.',
            ]);
        }
        $kind = (string) ($input['kind'] ?? '');
        if (!in_array($kind, self::KINDS, true)) {
            throw ValidationException::withFields(['kind' => 'Choose code, review, preflight, or quick.']);
        }
        $prompt = trim((string) ($input['prompt'] ?? ''));
        if ($prompt === '') {
            throw ValidationException::withFields(['prompt' => 'Write what the job should do.']);
        }
        if (mb_strlen($prompt) > 8000 || str_contains($prompt, "\0")) {
            throw ValidationException::withFields(['prompt' => 'That prompt is too long.']);
        }
        $title = trim(str_replace(["\r", "\n"], ' ', (string) ($input['title'] ?? '')));
        if ($title === '') {
            $title = match ($kind) {
                'review'    => 'Read-only review',
                'preflight' => 'Preflight',
                'quick'     => 'Quick job',
                default     => 'Coding job',
            };
        }
        if (mb_strlen($title) > 200) {
            throw ValidationException::withFields(['title' => 'Use a shorter title.']);
        }
        $cfg = $this->runtime();
        $backend = array_key_exists('backend', $input) ? trim((string) $input['backend']) : (string) ($cfg['backend'] ?? 'opencode');
        if (!in_array($backend, CliWorker::BACKENDS, true)) {
            throw ValidationException::withFields(['backend' => 'Choose OpenCode, Claude Code, or Grok CLI.']);
        }
        if ($backend !== 'opencode' && !in_array($kind, ['code', 'quick'], true)) {
            throw ValidationException::withFields(['backend' => 'Review and preflight stay on OpenCode.']);
        }
        $explicit = array_key_exists('model', $input) ? trim((string) $input['model']) : '';
        $model = self::modelFor($kind, $cfg, $explicit, $backend);
        if ($model !== '' && !CliWorker::modelOk($backend, $model)) {
            throw ValidationException::withFields(['model' => 'That model name is not allowed.']);
        }
        $this->assertReady($backend, $cfg);
        $repo = $this->repo($cfg, (string) ($input['repo'] ?? ''));
        $row = $this->ledger->insertJob($userId, [
            'kind'     => $kind,
            'title'    => $title,
            'prompt'   => $prompt,
            'status'   => 'pending_approval',
            'model'    => $model,
            'provider' => CliWorker::providerOf($backend, $model),
            'backend'  => $backend,
            'repo'     => $repo['name'],
            'work_dir' => $repo['path'],
        ]);

        return self::publicJob($row);
    }

    /**
     * @return array<string, mixed>
     */
    public function approve(int $userId, int $id, mixed $confirm): array
    {
        if ($confirm !== true) {
            throw ValidationException::withFields(['confirm' => 'Set confirm to true to run this job.']);
        }
        $job = $this->require($userId, $id);
        $this->assertReady((string) ($job['backend'] ?? 'opencode'), $this->runtime());
        $moved = $this->ledger->transition($userId, $id, ['pending_approval'], [
            'status'      => 'queued',
            'approved_at' => gmdate('Y-m-d H:i:s'),
        ]);
        if (!$moved) {
            throw ValidationException::withFields(['confirm' => 'That job is not waiting for approval.']);
        }
        $this->pump($userId);

        return self::publicJob($this->require($userId, $id));
    }

    /**
     * @return array<string, mixed>
     */
    public function reject(int $userId, int $id): array
    {
        $this->require($userId, $id);
        $moved = $this->ledger->transition($userId, $id, ['pending_approval', 'queued'], [
            'status'      => 'rejected',
            'finished_at' => gmdate('Y-m-d H:i:s'),
        ]);
        if (!$moved) {
            throw ValidationException::withFields(['id' => 'That job has already started.']);
        }

        return self::publicJob($this->require($userId, $id));
    }

    /**
     * @return array<string, mixed>
     */
    public function get(int $userId, int $id): array
    {
        $this->sweep($userId);

        return self::publicJob($this->require($userId, $id));
    }

    /**
     * @return array{jobs: list<array<string, mixed>>, concurrency: array{limit: int, running: int}}
     */
    public function list(int $userId, int $limit): array
    {
        if ($limit < 1 || $limit > 50) {
            throw ValidationException::withFields(['limit' => 'Limit must be from 1 to 50.']);
        }
        $this->sweep($userId);
        $jobs = [];
        foreach ($this->ledger->listJobs($userId, $limit) as $row) {
            $jobs[] = self::publicJob($row);
        }

        return [
            'jobs'        => $jobs,
            'concurrency' => [
                'limit'   => $this->runtime()['concurrency'],
                'running' => $this->ledger->countRunning(),
            ],
        ];
    }

    /**
     * Mark timed-out runs failed. Does not start a job.
     */
    public function sweep(int $userId): void
    {
        unset($userId);
        $this->recover();
    }

    /**
     * Spawn queued jobs after confirm is true. Returns as soon as the workers are started.
     *
     * @return array{started: bool, id: ?int}
     */
    public function drain(int $userId, mixed $confirm): array
    {
        if ($confirm !== true) {
            throw ValidationException::withFields(['confirm' => 'Set confirm to true to run approved jobs.']);
        }

        return $this->pump($userId);
    }

    /**
     * Run one claimed job inside the detached worker, then spawn the next queued job.
     */
    public function perform(int $userId, int $id): void
    {
        $job = $this->require($userId, $id);
        if ((string) $job['status'] !== 'running') {
            return;
        }
        $cfg = $this->runtime();
        try {
            $plan = $this->plan($job, $cfg);
        } catch (ValidationException $e) {
            $this->finish($userId, $job, $cfg, ['code' => 2, 'out' => '', 'err' => $e->getMessage()], 0);
            $this->pump($userId);

            return;
        }
        $started = hrtime(true);
        $workspace = null;
        $workDir = '';
        if (in_array((string) $job['kind'], ['code', 'quick'], true)) {
            $workDir = (string) $plan['dir'];
            $workspace = OpenCodeWorkspace::snapshot($workDir);
        }
        $result = $this->execute($plan);
        if ((string) $job['kind'] === 'preflight') {
            $result = $this->applyPreflight($result, $plan);
        }
        $elapsed = (int) min(86400000, (hrtime(true) - $started) / 1000000);
        if (!empty($result['running'])) {
            return;
        }
        $this->finish($userId, $job, $cfg, $result, $elapsed, $workspace, $workDir);
        $this->pump($userId);
    }

    /**
     * @param array{binary: string, model: string, port: int, concurrency?: int, password?: string, backend?: string} $cfg
     * @return array{binary: string, args: list<string>, env: array<string, string>, timeout: int, repo: string, dir: string, state_dir: string, cwd: string}
     */
    public static function command(string $kind, array $cfg, string $dir, string $prompt): array
    {
        $backend = (string) ($cfg['backend'] ?? 'opencode');
        if ($backend === 'claude' || $backend === 'grok') {
            if (!in_array($kind, ['code', 'quick'], true)) {
                throw ValidationException::withFields(['backend' => 'Review and preflight stay on OpenCode.']);
            }
            $cli = CliWorker::command($backend, $cfg, $dir, $prompt);

            return [
                'binary'    => $cli['binary'],
                'args'      => $cli['args'],
                'env'       => $cli['env'],
                'timeout'   => self::TIMEOUT,
                'repo'      => basename($dir),
                'dir'       => $dir,
                'state_dir' => self::PREFLIGHT_STATE,
                'cwd'       => $cli['cwd'],
            ];
        }
        $model = (string) $cfg['model'];
        $port = (int) $cfg['port'];
        $binary = (string) $cfg['binary'];
        if ($kind === 'preflight') {
            $args = ['--repo', $dir];
            if ($prompt !== '') {
                $args[] = '--changes';
                $args[] = $prompt;
            }

            return [
                'binary'    => self::PREFLIGHT_BIN,
                'args'      => $args,
                'env'       => [
                    'PREFLIGHT_OPENCODE'  => $binary,
                    'PREFLIGHT_MODEL'     => $model,
                    'PREFLIGHT_STATE_DIR' => self::PREFLIGHT_STATE,
                ],
                'timeout'   => self::PREFLIGHT_TIMEOUT,
                'repo'      => basename($dir),
                'dir'       => $dir,
                'state_dir' => self::PREFLIGHT_STATE,
                'cwd'       => '',
            ];
        }
        if ($kind === 'review') {
            return [
                'binary'    => $binary,
                'args'      => [
                    'run',
                    '--dir',
                    $dir,
                    '--model',
                    $model,
                    '--agent',
                    'pr-reviewer',
                    '--format',
                    'json',
                    '--',
                    "Read-only review. Do not edit files.\n\n" . $prompt,
                ],
                'env'       => [
                    'OPENCODE_CONFIG_DIR'            => self::REVIEW_CONFIG,
                    'OPENCODE_PERMISSION'            => self::REVIEW_PERMISSION,
                    'OPENCODE_DISABLE_PROJECT_CONFIG' => '1',
                    'OPENCODE_DISABLE_AUTOUPDATE'    => '1',
                ],
                'timeout'   => self::TIMEOUT,
                'repo'      => basename($dir),
                'dir'       => $dir,
                'state_dir' => self::PREFLIGHT_STATE,
                'cwd'       => '',
            ];
        }
        $env = [];
        $password = (string) ($cfg['password'] ?? '');
        if ($password !== '') {
            $env['OPENCODE_SERVER_PASSWORD'] = $password;
        }

        return [
            'binary'    => $binary,
            'args'      => [
                'run',
                '--attach',
                'http://127.0.0.1:' . $port,
                '--dir',
                $dir,
                '--model',
                $model,
                '--agent',
                'build',
                '--format',
                'json',
                '--',
                $prompt,
            ],
            'env'       => $env,
            'timeout'   => self::TIMEOUT,
            'repo'      => basename($dir),
            'dir'       => $dir,
            'state_dir' => self::PREFLIGHT_STATE,
            'cwd'       => '',
        ];
    }

    /**
     * @return list<string>
     */
    public static function argv(string $kind, string $model, int $port, string $prompt, string $dir = '/srv/dev/demo'): array
    {
        return self::command($kind, [
            'binary'   => Command::OPENCODE,
            'model'    => $model,
            'port'     => $port,
            'password' => '',
        ], $dir, $prompt)['args'];
    }

    /**
     * Clear timed-out runs, then start queued jobs until the machine-wide cap is full.
     * Each start is a detached worker. This call does not wait for OpenCode.
     *
     * @return array{started: bool, id: ?int}
     */
    private function pump(int $userId): array
    {
        $cfg = $this->runtime();
        $this->recover();
        $first = null;
        for ($n = 0; $n < self::DRAIN_LIMIT; $n++) {
            $claimed = $this->ledger->claimNext(
                $userId,
                $cfg['concurrency'],
                $this->staleBefore(),
                self::STALE_ERROR,
                $this->preflightBefore()
            );
            if ($claimed === null) {
                break;
            }
            if ($first === null) {
                $first = (int) $claimed['id'];
            }
            $this->dispatch($userId, $claimed, $cfg);
        }

        return ['started' => $first !== null, 'id' => $first];
    }

    /**
     * @param array<string, mixed> $job
     * @param array{binary: string, model: string, port: int, concurrency: int, password: string, repos?: list<array{name: string, path: string}>} $cfg
     */
    private function dispatch(int $userId, array $job, array $cfg): void
    {
        try {
            $plan = $this->plan($job, $cfg);
            $proc = $this->spawn($userId, (int) $job['id'], $plan);
        } catch (\Throwable $e) {
            $this->finish($userId, $job, $cfg, [
                'code' => 127,
                'out'  => '',
                'err'  => $e->getMessage() !== '' ? $e->getMessage() : 'Could not start the OpenCode worker.',
            ], 0);

            return;
        }
        $this->ledger->saveJob($userId, (int) $job['id'], [
            'pid'        => $proc['pid'],
            'pgid'       => $proc['pgid'],
            'proc_start' => $proc['proc_start'],
        ]);
    }

    /**
     * @param array<string, mixed> $plan
     * @return array{pid: int, pgid: int, proc_start: int}
     */
    private function spawn(int $userId, int $jobId, array $plan): array
    {
        if ($this->spawner !== null) {
            $proc = ($this->spawner)($userId, $jobId, $plan);
        } else {
            $proc = Command::detach($userId, $jobId);
        }
        $pid = (int) ($proc['pid'] ?? 0);
        $pgid = (int) ($proc['pgid'] ?? 0);
        $start = (int) ($proc['proc_start'] ?? 0);
        if ($pid <= 1 || $pgid <= 1 || $start < 1) {
            throw new \RuntimeException('Could not start the OpenCode worker.');
        }

        return ['pid' => $pid, 'pgid' => $pgid, 'proc_start' => $start];
    }

    /**
     * @param array<string, mixed> $job
     * @param array{binary: string, model: string, port: int, concurrency: int, password: string} $cfg
     * @param array{code: int, out: string, err: string} $result
     * @param array{files?: array<string, string>, truncated?: bool, git?: ?string}|null $workspace
     */
    private function finish(int $userId, array $job, array $cfg, array $result, int $elapsed, ?array $workspace = null, string $workDir = ''): void
    {
        $secrets = $this->secrets($cfg);
        $out = self::redact((string) ($result['out'] ?? ''), $secrets);
        $err = self::redact((string) ($result['err'] ?? ''), $secrets);
        $parsed = CliWorker::parse((string) ($job['backend'] ?? 'opencode'), $out);
        $code = (int) $result['code'];
        $ok = $code === 0;
        $tests = $parsed['tests'];
        if ($tests === '' && (string) $job['kind'] === 'preflight') {
            $tests = $parsed['text'];
        }
        $error = '';
        if (!$ok) {
            $label = CliWorker::label((string) ($job['backend'] ?? 'opencode'));
            $error = trim($err) !== '' ? trim($err) : ($code === 124 ? $label . ' did not finish in time.' : $label . ' did not finish.');
        }
        $toolErrors = trim((string) ($parsed['tool_errors'] ?? ''));
        if ($toolErrors !== '') {
            $error = $error === '' ? $toolErrors : $error . "\n" . $toolErrors;
        }
        $error = mb_substr(trim($error), 0, 300);
        $diff = (string) $parsed['diff'];
        if ($diff === '' && $workspace !== null && $workDir !== '' && in_array((string) $job['kind'], ['code', 'quick'], true)) {
            $diff = OpenCodeWorkspace::changes($workDir, $workspace);
        }
        $diff = self::redact($diff, $secrets);
        $output = self::storedOutput($parsed);
        $errText = trim($err);
        if ($errText !== '' && !str_contains($output, $errText)) {
            $output = trim($output . "\n" . $errText);
        }
        $id = (int) $job['id'];
        $moved = $this->ledger->transition($userId, $id, ['running'], [
            'status'              => $ok ? 'completed' : 'failed',
            'model'               => (string) ($job['model'] ?? ''),
            'steps'               => $parsed['steps'],
            'duration_ms'         => $elapsed,
            'prompt_tokens'       => $parsed['prompt_tokens'],
            'completion_tokens'   => $parsed['completion_tokens'],
            'total_tokens'        => $parsed['total_tokens'],
            'cost_usd'            => $parsed['cost_usd'],
            'exit_code'           => $code,
            'diff_text'           => mb_substr($diff, 0, 12000),
            'test_output'         => mb_substr($tests, 0, 12000),
            'output_text'         => mb_substr($output, 0, 12000),
            'error'               => $error,
            'finished_at'         => gmdate('Y-m-d H:i:s'),
        ]);
        if (!$moved) {
            return;
        }
        $activity = $this->activity ?? new AgentActivity($this->ledger);
        $activity->record($userId, [
            'source'             => 'opencode',
            'kind'               => (string) $job['kind'],
            'title'              => (string) $job['title'],
            'provider'           => (string) ($job['provider'] ?? ''),
            'model'              => (string) ($job['model'] ?? ''),
            'status'             => $ok ? 'completed' : 'failed',
            'steps'              => $parsed['steps'],
            'duration_ms'        => $elapsed,
            'prompt_tokens'      => $parsed['prompt_tokens'],
            'completion_tokens'  => $parsed['completion_tokens'],
            'total_tokens'       => $parsed['total_tokens'],
            'cost_usd'           => $parsed['cost_usd'],
            'detail'             => $error,
            'external_id'        => 'job-' . $id,
        ]);
    }

    /**
     * @param array<string, mixed> $plan
     * @return array{code: int, out: string, err: string, running?: bool}
     */
    private function execute(array $plan): array
    {
        $binary = (string) $plan['binary'];
        $args = $plan['args'];
        $env = $plan['env'];
        $timeout = (int) $plan['timeout'];
        if ($this->runner !== null) {
            return ($this->runner)($binary, $args, $timeout, $env);
        }
        $also = $binary === self::PREFLIGHT_BIN ? $binary : $binary;

        return (new Command())->run($binary, $args, $timeout, $also, $env, (string) ($plan['cwd'] ?? ''));
    }

    /**
     * @param array{code: int, out: string, err: string, record?: array<string, mixed>, summary?: string, diff?: string} $result
     * @param array<string, mixed> $plan
     * @return array{code: int, out: string, err: string}
     */
    private function applyPreflight(array $result, array $plan): array
    {
        $code = (int) ($result['code'] ?? 1);
        $err = (string) ($result['err'] ?? '');
        if (isset($result['record']) && is_array($result['record'])) {
            return PreflightRun::asOutput(
                $result['record'],
                (string) ($result['summary'] ?? ''),
                (string) ($result['diff'] ?? ''),
                $code,
                $err
            );
        }
        $loaded = null;
        if ($this->preflight !== null) {
            $loaded = ($this->preflight)($plan);
        } else {
            $loaded = PreflightRun::load((string) $plan['state_dir'], (string) $plan['repo']);
        }
        if (!is_array($loaded) || !is_array($loaded['record'] ?? null)) {
            if ($code === 0) {
                $code = 4;
            }

            return [
                'code' => $code,
                'out'  => '',
                'err'  => trim($err . ' Preflight did not write preflight.run.v1.'),
            ];
        }

        return PreflightRun::asOutput(
            $loaded['record'],
            (string) ($loaded['summary'] ?? ''),
            (string) ($loaded['diff'] ?? ''),
            $code,
            $err
        );
    }

    private function recover(): void
    {
        $codeBefore = $this->staleBefore();
        $preflightBefore = $this->preflightBefore();
        foreach ($this->ledger->listStale($codeBefore, $preflightBefore) as $job) {
            $pgid = (int) ($job['pgid'] ?? 0);
            if ($pgid <= 1 || !$this->sameWorker($job)) {
                continue;
            }
            $this->killGroup($pgid);
        }
        $failed = $this->ledger->failStale(0, $codeBefore, self::STALE_ERROR, $preflightBefore);
        if ($failed === []) {
            return;
        }
        $activity = $this->activity ?? new AgentActivity($this->ledger);
        foreach ($failed as $job) {
            $kind = (string) ($job['kind'] ?? '');
            if (!in_array($kind, self::KINDS, true)) {
                continue;
            }
            $owner = (int) ($job['user_id'] ?? 0);
            if ($owner < 1) {
                continue;
            }
            $activity->record($owner, [
                'source'      => 'opencode',
                'kind'        => $kind,
                'title'       => (string) ($job['title'] ?? ''),
                'provider'    => (string) ($job['provider'] ?? ''),
                'model'       => (string) ($job['model'] ?? ''),
                'status'      => 'failed',
                'steps'       => (int) ($job['steps'] ?? 0),
                'duration_ms' => (int) ($job['duration_ms'] ?? 0),
                'detail'      => self::STALE_ERROR,
                'external_id' => 'job-' . (int) $job['id'],
            ]);
        }
    }

    /**
     * @param array<string, mixed> $job
     */
    private function sameWorker(array $job): bool
    {
        $pid = (int) ($job['pid'] ?? 0);
        $id = (int) ($job['id'] ?? 0);
        $start = (int) ($job['proc_start'] ?? 0);
        if ($this->identity !== null) {
            return (bool) ($this->identity)($pid, $id, $start);
        }

        return Command::workerMatches($pid, $id, $start);
    }

    private function killGroup(int $pgid): void
    {
        if ($this->killer !== null) {
            ($this->killer)($pgid);

            return;
        }
        Command::killGroup($pgid);
    }

    private function staleBefore(): string
    {
        return gmdate('Y-m-d H:i:s', time() - self::TIMEOUT - self::GRACE);
    }

    private function preflightBefore(): string
    {
        return gmdate('Y-m-d H:i:s', time() - self::PREFLIGHT_TIMEOUT - self::GRACE);
    }

    /**
     * @return array{binary: string, model: string, port: int, concurrency: int, password: string, repos: list<array{name: string, path: string}>}
     */
    private function runtime(): array
    {
        $cfg = is_callable($this->config) ? ($this->config)() : $this->config;
        $binary = (string) ($cfg['binary'] ?? Command::OPENCODE);
        if (!Command::opencodePath($binary)) {
            throw ValidationException::withFields(['binary' => 'The OpenCode binary stays under /var/lib/lifedash/opencode.']);
        }
        $repos = [];
        foreach ($cfg['repos'] ?? [] as $repo) {
            if (!is_array($repo)) {
                continue;
            }
            $name = (string) ($repo['name'] ?? '');
            $path = (string) ($repo['path'] ?? '');
            if ($name === '' || $path === '') {
                continue;
            }
            $repos[] = ['name' => $name, 'path' => $path];
        }

        $backend = (string) ($cfg['backend'] ?? 'opencode');
        if (!in_array($backend, CliWorker::BACKENDS, true)) {
            $backend = 'opencode';
        }

        return [
            'binary'            => $binary,
            'model'             => (string) ($cfg['model'] ?? 'ollama/lifedash-coder'),
            'port'              => OpenCodeSettings::DEFAULT_PORT,
            'concurrency'       => max(1, min(OpenCodeSettings::MAX_CONCURRENCY, (int) ($cfg['concurrency'] ?? 1))),
            'password'          => (string) ($cfg['password'] ?? ''),
            'repos'             => $repos,
            'backend'           => $backend,
            'claude_model'      => (string) ($cfg['claude_model'] ?? ''),
            'grok_model'        => (string) ($cfg['grok_model'] ?? ''),
            'claude_binary'     => (string) ($cfg['claude_binary'] ?? ''),
            'grok_binary'       => (string) ($cfg['grok_binary'] ?? ''),
            'anthropic_api_key' => (string) ($cfg['anthropic_api_key'] ?? ''),
            'xai_api_key'       => (string) ($cfg['xai_api_key'] ?? ''),
            'model_code'        => (string) ($cfg['model_code'] ?? ''),
            'model_review'      => (string) ($cfg['model_review'] ?? ''),
            'model_preflight'   => (string) ($cfg['model_preflight'] ?? ''),
            'model_quick'       => (string) ($cfg['model_quick'] ?? ''),
        ];
    }

    /**
     * An explicit model wins. Otherwise the slot for the kind, then the default model.
     *
     * @param array<string, mixed> $cfg
     */
    public static function modelFor(string $kind, array $cfg, string $explicit, string $backend): string
    {
        if ($explicit !== '') {
            return $explicit;
        }
        if ($backend === 'claude') {
            return (string) ($cfg['claude_model'] ?? '');
        }
        if ($backend === 'grok') {
            return (string) ($cfg['grok_model'] ?? '');
        }
        $slot = match ($kind) {
            'code' => (string) ($cfg['model_code'] ?? ''),
            'review' => (string) ($cfg['model_review'] ?? ''),
            'preflight' => (string) ($cfg['model_preflight'] ?? ''),
            'quick' => (string) ($cfg['model_quick'] ?? ''),
            default => '',
        };
        if ($slot !== '') {
            return $slot;
        }
        $model = (string) ($cfg['model'] ?? '');

        return $model !== '' ? $model : 'ollama/lifedash-coder';
    }

    /**
     * @param array{repos: list<array{name: string, path: string}>} $cfg
     * @return array{name: string, path: string}
     */
    private function repo(array $cfg, string $name): array
    {
        $name = trim($name);
        if ($name === '' || preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$/', $name) !== 1) {
            throw ValidationException::withFields(['repo' => 'Choose a repo from the allowlist.']);
        }
        $path = '';
        foreach ($cfg['repos'] as $repo) {
            if ($repo['name'] === $name) {
                $path = $repo['path'];
                break;
            }
        }
        if ($path === '') {
            throw ValidationException::withFields(['repo' => 'Choose a repo from the allowlist.']);
        }
        $checked = OpenCodeSettings::checkedPath($path, $this->resolve);

        return ['name' => $name, 'path' => $checked];
    }

    /**
     * @param array<string, mixed> $job
     * @param array{binary: string, model: string, port: int, concurrency: int, password: string, repos: list<array{name: string, path: string}>} $cfg
     * @return array{binary: string, args: list<string>, env: array<string, string>, timeout: int, repo: string, dir: string, state_dir: string}
     */
    private function plan(array $job, array $cfg): array
    {
        $dir = OpenCodeSettings::checkedPath((string) ($job['work_dir'] ?? ''), $this->resolve);
        $prompt = self::redact((string) $job['prompt'], $this->secrets($cfg));
        $cfg['backend'] = (string) ($job['backend'] ?? $cfg['backend'] ?? 'opencode');
        $cfg['model'] = (string) ($job['model'] ?? $cfg['model'] ?? '');

        return self::command((string) $job['kind'], $cfg, $dir, $prompt);
    }

    /**
     * @return array<string, mixed>
     */
    private function require(int $userId, int $id): array
    {
        $job = $this->ledger->getJob($userId, $id);
        if ($job === null) {
            throw new NotFoundException('That OpenCode job was not found.');
        }

        return $job;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public static function publicJob(array $row): array
    {
        $cost = $row['cost_usd'] ?? null;

        return [
            'id'                 => (int) ($row['id'] ?? 0),
            'kind'               => (string) ($row['kind'] ?? ''),
            'title'              => (string) ($row['title'] ?? ''),
            'prompt'             => (string) ($row['prompt'] ?? ''),
            'repo'               => (string) ($row['repo'] ?? ''),
            'work_dir'           => (string) ($row['work_dir'] ?? ''),
            'status'             => (string) ($row['status'] ?? ''),
            'model'              => (string) ($row['model'] ?? ''),
            'provider'           => (string) ($row['provider'] ?? 'ollama'),
            'backend'            => (string) (($row['backend'] ?? '') !== '' ? $row['backend'] : 'opencode'),
            'steps'              => (int) ($row['steps'] ?? 0),
            'duration_ms'        => (int) ($row['duration_ms'] ?? 0),
            'prompt_tokens'      => AgentActivity::publicRun($row)['prompt_tokens'],
            'completion_tokens'  => AgentActivity::publicRun($row)['completion_tokens'],
            'total_tokens'       => AgentActivity::publicRun($row)['total_tokens'],
            'cost_usd'           => $cost === null || $cost === '' ? null : number_format((float) $cost, 6, '.', ''),
            'exit_code'          => isset($row['exit_code']) && $row['exit_code'] !== '' && $row['exit_code'] !== null ? (int) $row['exit_code'] : null,
            'diff'               => (string) ($row['diff_text'] ?? ''),
            'tests'              => (string) ($row['test_output'] ?? ''),
            'output'             => (string) ($row['output_text'] ?? ''),
            'error'              => (string) ($row['error'] ?? ''),
            'pid'                => isset($row['pid']) && $row['pid'] !== '' && $row['pid'] !== null ? (int) $row['pid'] : null,
            'pgid'               => isset($row['pgid']) && $row['pgid'] !== '' && $row['pgid'] !== null ? (int) $row['pgid'] : null,
            'created_at'         => (string) ($row['created_at'] ?? ''),
            'approved_at'        => isset($row['approved_at']) ? (string) $row['approved_at'] : '',
            'started_at'         => isset($row['started_at']) ? (string) $row['started_at'] : '',
            'finished_at'        => isset($row['finished_at']) ? (string) $row['finished_at'] : '',
        ];
    }

    /**
     * @param array<string, mixed> $parsed
     */
    private static function storedOutput(array $parsed): string
    {
        $text = trim((string) ($parsed['text'] ?? ''));
        $tools = trim((string) ($parsed['tool_output'] ?? ''));
        $errors = trim((string) ($parsed['tool_errors'] ?? ''));
        $parts = [];
        if ($text !== '') {
            $parts[] = $text;
        }
        if ($tools !== '' && !str_contains($text, $tools)) {
            $parts[] = $tools;
        }
        if ($errors !== '' && !str_contains($text, $errors)) {
            $parts[] = $errors;
        }

        return implode("\n\n", $parts);
    }

    /**
     * @param array<string, mixed> $cfg
     * @return list<string>
     */
    private function secrets(array $cfg): array
    {
        $secrets = [];
        foreach (['password', 'anthropic_api_key', 'xai_api_key'] as $key) {
            $value = (string) ($cfg[$key] ?? '');
            if (strlen($value) >= 8) {
                $secrets[] = $value;
            }
        }

        return $secrets;
    }

    /**
     * @param array<string, mixed> $cfg
     */
    private function assertReady(string $backend, array $cfg): void
    {
        $ok = $this->ready !== null
            ? (bool) ($this->ready)($backend, $cfg)
            : CliWorker::installed($backend, $cfg);
        if (!$ok) {
            throw ValidationException::withFields(['backend' => CliWorker::missing($backend)]);
        }
    }

    /**
     * @param list<string>|string $secrets
     */
    private static function redact(string $text, array|string $secrets): string
    {
        if (is_string($secrets)) {
            $secrets = $secrets === '' ? [] : [$secrets];
        }
        foreach ($secrets as $secret) {
            if ($secret !== '') {
                $text = str_replace($secret, '[redacted]', $text);
            }
        }

        return $text;
    }
}
