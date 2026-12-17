<?php

declare(strict_types=1);

namespace Dashboard\Agents;

use Dashboard\Support\NotFoundException;
use Dashboard\Support\ValidationException;

/**
 * Queues OpenCode work and runs it only after confirm is true.
 * Read-only review and preflight use the plan agent. Coding uses build.
 */
final class OpenCodeJobs
{
    public const KINDS = ['code', 'review', 'preflight'];

    public const TIMEOUT = 120;

    public const GRACE = 30;

    public const STALE_ERROR = 'The OpenCode run timed out and was cleared so the next job can start.';

    private const DRAIN_LIMIT = 20;

    /**
     * @param array{binary: string, model: string, port: int, concurrency: int, password: string}|callable(): array{binary: string, model: string, port: int, concurrency: int, password: string} $config
     * @param null|callable(string, list<string>, int, array<string, string>): array{code: int, out: string, err: string, running?: bool} $runner
     */
    public function __construct(
        private readonly AgentLedger $ledger,
        private readonly mixed $config,
        private readonly mixed $runner = null,
        private readonly ?AgentActivity $activity = null,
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
            throw ValidationException::withFields(['kind' => 'Choose code, review, or preflight.']);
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
                default     => 'Coding job',
            };
        }
        if (mb_strlen($title) > 200) {
            throw ValidationException::withFields(['title' => 'Use a shorter title.']);
        }
        $cfg = $this->runtime();
        $row = $this->ledger->insertJob($userId, [
            'kind'     => $kind,
            'title'    => $title,
            'prompt'   => $prompt,
            'status'   => 'pending_approval',
            'model'    => $cfg['model'],
            'provider' => 'ollama',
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
        $this->require($userId, $id);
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
                'running' => $this->ledger->countStatus($userId, 'running'),
            ],
        ];
    }

    /**
     * Mark timed-out runs failed. Does not start a job.
     */
    public function sweep(int $userId): void
    {
        $this->recover($userId);
    }

    /**
     * Start queued jobs after confirm is true. A job that finishes here frees its slot for the next one.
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
     * Clear timed-out runs, then start queued jobs until the cap is full.
     * A job that finishes inside this call frees its slot for the next queued job.
     *
     * @return array{started: bool, id: ?int}
     */
    private function pump(int $userId): array
    {
        $cfg = $this->runtime();
        $this->recover($userId);
        $first = null;
        for ($n = 0; $n < self::DRAIN_LIMIT; $n++) {
            $claimed = $this->ledger->claimNext($userId, $cfg['concurrency'], $this->staleBefore(), self::STALE_ERROR);
            if ($claimed === null) {
                break;
            }
            if ($first === null) {
                $first = (int) $claimed['id'];
            }
            $this->runClaimed($userId, $claimed, $cfg);
        }

        return ['started' => $first !== null, 'id' => $first];
    }

    /**
     * @param array<string, mixed> $job
     * @param array{binary: string, model: string, port: int, concurrency: int, password: string} $cfg
     */
    private function runClaimed(int $userId, array $job, array $cfg): void
    {
        $binary = $cfg['binary'];
        if ($this->runner === null && !Command::installed($binary) && !is_file($binary)) {
            $this->finish($userId, $job, $cfg, [
                'code' => 127,
                'out'  => '',
                'err'  => 'OpenCode is not installed on this machine yet.',
            ], 0);

            return;
        }
        $password = $cfg['password'];
        $prompt = (string) $job['prompt'];
        if ($password !== '' && str_contains($prompt, $password)) {
            $prompt = str_replace($password, '[redacted]', $prompt);
        }
        $args = self::argv((string) $job['kind'], $cfg['model'], $cfg['port'], $prompt);
        $env = [];
        if ($password !== '') {
            $env['OPENCODE_SERVER_PASSWORD'] = $password;
        }
        $started = hrtime(true);
        $result = $this->execute($binary, $args, $env);
        $elapsed = (int) min(86400000, (hrtime(true) - $started) / 1000000);
        if (!empty($result['running'])) {
            return;
        }
        $this->finish($userId, $job, $cfg, $result, $elapsed);
    }

    /**
     * @param array<string, mixed> $job
     * @param array{binary: string, model: string, port: int, concurrency: int, password: string} $cfg
     * @param array{code: int, out: string, err: string, running?: bool} $result
     */
    private function finish(int $userId, array $job, array $cfg, array $result, int $elapsed): void
    {
        $secret = $cfg['password'];
        $out = self::redact((string) ($result['out'] ?? ''), $secret);
        $err = self::redact((string) ($result['err'] ?? ''), $secret);
        $parsed = OpenCodeOutput::parse($out);
        $code = (int) $result['code'];
        $ok = $code === 0;
        $tests = $parsed['tests'];
        if ($tests === '' && (string) $job['kind'] === 'preflight') {
            $tests = $parsed['text'];
        }
        $error = '';
        if (!$ok) {
            $error = trim($err) !== '' ? trim($err) : ($code === 124 ? 'OpenCode did not finish in time.' : 'OpenCode did not finish.');
            $error = mb_substr($error, 0, 300);
        }
        $id = (int) $job['id'];
        $moved = $this->ledger->transition($userId, $id, ['running'], [
            'status'              => $ok ? 'completed' : 'failed',
            'model'               => $cfg['model'],
            'steps'               => $parsed['steps'],
            'duration_ms'         => $elapsed,
            'prompt_tokens'       => $parsed['prompt_tokens'],
            'completion_tokens'   => $parsed['completion_tokens'],
            'total_tokens'        => $parsed['total_tokens'],
            'cost_usd'            => $parsed['cost_usd'],
            'exit_code'           => $code,
            'diff_text'           => $parsed['diff'],
            'test_output'         => mb_substr($tests, 0, 12000),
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
            'provider'           => 'ollama',
            'model'              => $cfg['model'],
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
     * @param list<string> $args
     * @param array<string, string> $env
     * @return array{code: int, out: string, err: string, running?: bool}
     */
    private function execute(string $binary, array $args, array $env): array
    {
        if ($this->runner !== null) {
            return ($this->runner)($binary, $args, self::TIMEOUT, $env);
        }

        return (new Command())->run($binary, $args, self::TIMEOUT, $binary, $env);
    }

    /**
     * @return list<string>
     */
    public static function argv(string $kind, string $model, int $port, string $prompt): array
    {
        $agent = $kind === 'code' ? 'build' : 'plan';
        $text = match ($kind) {
            'review'    => "Read-only review. Do not edit files.\n\n" . $prompt,
            'preflight' => "Read-only preflight. Run the project lint and tests. Do not edit files. Report the results.\n\n" . $prompt,
            default     => $prompt,
        };

        return [
            'run',
            '--attach',
            'http://127.0.0.1:' . $port,
            '--model',
            $model,
            '--agent',
            $agent,
            '--format',
            'json',
            '--',
            $text,
        ];
    }

    private function recover(int $userId): void
    {
        $failed = $this->ledger->failStale($userId, $this->staleBefore(), self::STALE_ERROR);
        if ($failed === []) {
            return;
        }
        $activity = $this->activity ?? new AgentActivity($this->ledger);
        foreach ($failed as $job) {
            $kind = (string) ($job['kind'] ?? '');
            if (!in_array($kind, self::KINDS, true)) {
                continue;
            }
            $activity->record($userId, [
                'source'      => 'opencode',
                'kind'        => $kind,
                'title'       => (string) ($job['title'] ?? ''),
                'provider'    => 'ollama',
                'model'       => (string) ($job['model'] ?? ''),
                'status'      => 'failed',
                'steps'       => (int) ($job['steps'] ?? 0),
                'duration_ms' => (int) ($job['duration_ms'] ?? 0),
                'detail'      => self::STALE_ERROR,
                'external_id' => 'job-' . (int) $job['id'],
            ]);
        }
    }

    private function staleBefore(): string
    {
        return gmdate('Y-m-d H:i:s', time() - self::TIMEOUT - self::GRACE);
    }

    /**
     * @return array{binary: string, model: string, port: int, concurrency: int, password: string}
     */
    private function runtime(): array
    {
        $cfg = is_callable($this->config) ? ($this->config)() : $this->config;
        $binary = (string) ($cfg['binary'] ?? Command::OPENCODE);
        if (!Command::opencodePath($binary)) {
            throw ValidationException::withFields(['binary' => 'The OpenCode binary stays under /var/lib/lifedash/opencode.']);
        }

        return [
            'binary'      => $binary,
            'model'       => (string) ($cfg['model'] ?? 'ollama/lifedash-coder'),
            'port'        => (int) ($cfg['port'] ?? OpenCodeSettings::DEFAULT_PORT),
            'concurrency' => max(1, min(OpenCodeSettings::MAX_CONCURRENCY, (int) ($cfg['concurrency'] ?? 1))),
            'password'    => (string) ($cfg['password'] ?? ''),
        ];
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
            'status'             => (string) ($row['status'] ?? ''),
            'model'              => (string) ($row['model'] ?? ''),
            'provider'           => (string) ($row['provider'] ?? 'ollama'),
            'steps'              => (int) ($row['steps'] ?? 0),
            'duration_ms'        => (int) ($row['duration_ms'] ?? 0),
            'prompt_tokens'      => AgentActivity::publicRun($row)['prompt_tokens'],
            'completion_tokens'  => AgentActivity::publicRun($row)['completion_tokens'],
            'total_tokens'       => AgentActivity::publicRun($row)['total_tokens'],
            'cost_usd'           => $cost === null || $cost === '' ? null : number_format((float) $cost, 6, '.', ''),
            'exit_code'          => isset($row['exit_code']) && $row['exit_code'] !== '' && $row['exit_code'] !== null ? (int) $row['exit_code'] : null,
            'diff'               => (string) ($row['diff_text'] ?? ''),
            'tests'              => (string) ($row['test_output'] ?? ''),
            'error'              => (string) ($row['error'] ?? ''),
            'created_at'         => (string) ($row['created_at'] ?? ''),
            'approved_at'        => isset($row['approved_at']) ? (string) $row['approved_at'] : '',
            'started_at'         => isset($row['started_at']) ? (string) $row['started_at'] : '',
            'finished_at'        => isset($row['finished_at']) ? (string) $row['finished_at'] : '',
        ];
    }

    private static function redact(string $text, string $secret): string
    {
        if ($secret === '') {
            return $text;
        }

        return str_replace($secret, '[redacted]', $text);
    }
}
