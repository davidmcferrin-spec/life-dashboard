<?php

declare(strict_types=1);

namespace Dashboard\Agents;

/**
 * Runs a fixed local-agent binary. The argument list is never passed through a shell.
 */
final class Command
{
    public const HERMES = '/var/lib/lifedash/hermes/.local/bin/hermes';

    public const OPENCODE = '/var/lib/lifedash/opencode/.opencode/bin/opencode';

    public const OPENCLAW = '/var/lib/lifedash/openclaw/bin/openclaw';

    public const OPENCLAW_HOME = '/var/lib/lifedash/openclaw';

    public const HERMES_HOME = '/var/lib/lifedash/hermes';

    // Own directory so the lifedash PHP-FPM pool can rename a temp file here.
    // /etc/lifedash stays root-owned. The review config is a different directory.
    public const OPENCODE_CONFIG = '/etc/lifedash/opencode/opencode.json';

    public const PREFLIGHT = '/usr/local/bin/lifedash-preflight';

    public const REVIEW_CONFIG = '/etc/lifedash/opencode-review';

    /** @var list<string> */
    public const BINARIES = [self::HERMES, self::OPENCODE, self::OPENCLAW];

    /**
     * @param null|callable(string, list<string>, int): array{code: int, out: string, err: string} $runner
     */
    public function __construct(private $runner = null)
    {
    }

    public function injected(): bool
    {
        return $this->runner !== null;
    }

    public static function installed(string $path): bool
    {
        return in_array($path, self::BINARIES, true) && is_file($path) && is_executable($path);
    }

    /** An OpenCode binary kept under the lifedash data directory. */
    public static function opencodePath(string $path): bool
    {
        if (strlen($path) > 180 || str_contains($path, '..') || str_contains($path, "\0")) {
            return false;
        }

        return preg_match('#^/var/lib/lifedash/opencode/(?:[A-Za-z0-9._-]+/)+opencode$#', $path) === 1;
    }

    /**
     * @param list<string> $args
     * @param array<string, string> $extraEnv
     * @return array{code: int, out: string, err: string}
     */
    public function run(string $binary, array $args, int $timeout, ?string $also = null, array $extraEnv = [], string $cwd = ''): array
    {
        if ($also !== null && $also !== self::PREFLIGHT && !self::opencodePath($also) && !CliWorker::knownBinary($also)) {
            return ['code' => 127, 'out' => '', 'err' => 'Unknown binary.'];
        }
        $allowed = self::BINARIES;
        if ($also !== null) {
            $allowed[] = $also;
        }
        if ($binary === self::PREFLIGHT) {
            $allowed[] = self::PREFLIGHT;
        }
        if (!in_array($binary, $allowed, true)) {
            return ['code' => 127, 'out' => '', 'err' => 'Unknown binary.'];
        }
        foreach ($args as $arg) {
            if (!is_string($arg) || str_contains($arg, "\0")) {
                return ['code' => 127, 'out' => '', 'err' => 'Bad argument.'];
            }
        }
        $env = self::environment($binary, $extraEnv);
        if ($this->runner !== null) {
            return ($this->runner)($binary, $args, $timeout);
        }
        if (!is_file($binary) || !is_executable($binary)) {
            return ['code' => 127, 'out' => '', 'err' => 'Not installed.'];
        }

        return $this->exec($binary, $args, max(1, $timeout), $env, self::workDir($cwd));
    }

    /**
     * @param list<string> $args
     * @param array<string, string> $env
     * @return array{code: int, out: string, err: string}
     */
    private function exec(string $binary, array $args, int $timeout, array $env, ?string $cwd = null): array
    {
        $command = array_merge([$binary], $args);
        $proc = proc_open($command, [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ], $pipes, $cwd, $env);
        if (!is_resource($proc)) {
            return ['code' => 127, 'out' => '', 'err' => 'Could not start the command.'];
        }
        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $out = '';
        $err = '';
        $deadline = microtime(true) + $timeout;
        while (true) {
            $read = [$pipes[1], $pipes[2]];
            $write = null;
            $except = null;
            $left = $deadline - microtime(true);
            if ($left <= 0) {
                proc_terminate($proc);
                proc_close($proc);

                return ['code' => 124, 'out' => self::clip(self::redact($out, $env)), 'err' => 'Timed out.'];
            }
            $ready = stream_select($read, $write, $except, 0, (int) min(200000, $left * 1000000));
            if ($ready === false) {
                break;
            }
            if (is_array($read)) {
                foreach ($read as $pipe) {
                    $chunk = stream_get_contents($pipe);
                    if (!is_string($chunk) || $chunk === '') {
                        continue;
                    }
                    if ($pipe === $pipes[1]) {
                        $out .= $chunk;
                    } else {
                        $err .= $chunk;
                    }
                }
            }
            $status = proc_get_status($proc);
            if (is_array($status) && !$status['running']) {
                $out .= (string) stream_get_contents($pipes[1]);
                $err .= (string) stream_get_contents($pipes[2]);
                fclose($pipes[1]);
                fclose($pipes[2]);
                $code = proc_close($proc);

                return ['code' => $code, 'out' => self::clip(self::redact($out, $env)), 'err' => self::clip(self::redact($err, $env))];
            }
        }
        proc_terminate($proc);
        proc_close($proc);

        return ['code' => 127, 'out' => self::clip(self::redact($out, $env)), 'err' => self::clip(self::redact($err, $env))];
    }

    /**
     * Base environment plus the few OpenCode keys a job is allowed to set.
     * Anything else, including PATH, is dropped.
     *
     * @param array<string, string> $extra
     * @return array<string, string>
     */
    public static function environment(string $binary, array $extra = []): array
    {
        $env = self::env($binary);
        foreach ($extra as $key => $value) {
            if (!is_string($key) || !is_string($value) || !self::allowedEnv($key, $value)) {
                continue;
            }
            $env[$key] = $value;
        }
        if (isset($env['OPENCODE_CONFIG_DIR'])) {
            unset($env['OPENCODE_CONFIG']);
        }

        return $env;
    }

    /**
     * CLI php for the detached worker. Under PHP-FPM, PHP_BINARY is php-fpm,
     * and that binary does not run -r. Never return a basename that contains fpm.
     *
     * @param list<string>|null $candidates
     * @param null|callable(string): bool $usable
     */
    public static function cliBinary(?array $candidates = null, ?callable $usable = null): string
    {
        $usable ??= static fn (string $path): bool => is_file($path) && is_executable($path);
        foreach ($candidates ?? self::cliCandidates() as $path) {
            if (!self::isCliPhp($path) || !$usable($path)) {
                continue;
            }

            return $path;
        }

        throw new \RuntimeException('Missing CLI PHP binary.');
    }

    /**
     * @return list<string>
     */
    public static function cliCandidates(?string $sapi = null, ?string $own = null, ?string $bindir = null): array
    {
        $sapi ??= PHP_SAPI;
        $own ??= PHP_BINARY;
        $bindir ??= \PHP_BINDIR;
        $list = [];
        if ($sapi === 'cli' && self::isCliPhp($own)) {
            $list[] = $own;
        }
        if ($bindir !== '') {
            $list[] = rtrim($bindir, '/') . '/php';
        }
        $list[] = '/usr/bin/php';
        $out = [];
        foreach ($list as $path) {
            if (self::isCliPhp($path) && !in_array($path, $out, true)) {
                $out[] = $path;
            }
        }

        return $out;
    }

    public static function isCliPhp(string $path): bool
    {
        if ($path === '' || str_contains($path, "\0") || !str_starts_with($path, '/')) {
            return false;
        }
        $base = strtolower(basename($path));
        if ($base === '' || str_contains($base, 'fpm')) {
            return false;
        }

        return $base === 'php' || preg_match('/^php[0-9.]+$/', $base) === 1;
    }

    /**
     * SIGTERM, then SIGKILL only if the group is still there.
     * The pause is the time the worker has to exit.
     *
     * @param null|callable(int, int): bool $signal
     * @param null|callable(int): bool $alive
     * @param null|callable(): void $pause
     */
    public static function killGroup(int $pgid, ?callable $signal = null, ?callable $alive = null, ?callable $pause = null): void
    {
        if ($pgid <= 1) {
            return;
        }
        $signal ??= self::signalGroup(...);
        $alive ??= self::groupAlive(...);
        $pause ??= static function (): void {
            sleep(3);
        };
        $signal($pgid, 15);
        if (!$alive($pgid)) {
            return;
        }
        $pause();
        if ($alive($pgid)) {
            $signal($pgid, 9);
        }
    }

    /**
     * Field 22 of /proc/pid/stat is starttime. The comm field can contain spaces.
     */
    public static function procStart(string $stat): int
    {
        $end = strrpos($stat, ')');
        if ($end === false) {
            return 0;
        }
        $rest = preg_split('/\s+/', trim(substr($stat, $end + 1)));
        if (!is_array($rest) || !isset($rest[19]) || preg_match('/^[0-9]+$/', (string) $rest[19]) !== 1) {
            return 0;
        }

        return (int) $rest[19];
    }

    /**
     * @return array{cmdline: string, start: int}|null
     */
    public static function readProc(int $pid): ?array
    {
        if ($pid <= 1) {
            return null;
        }
        $stat = @file_get_contents('/proc/' . $pid . '/stat');
        $cmd = @file_get_contents('/proc/' . $pid . '/cmdline');
        if (!is_string($stat) || !is_string($cmd) || $cmd === '') {
            return null;
        }
        $start = self::procStart($stat);
        if ($start < 1) {
            return null;
        }

        return ['cmdline' => $cmd, 'start' => $start];
    }

    /**
     * True only when this pid is still the worker started for this job.
     * A recycled pid keeps the same number and a new start time.
     *
     * @param null|callable(int): array{cmdline: string, start: int}|null $read
     */
    public static function workerMatches(int $pid, int $jobId, int $start, ?callable $read = null): bool
    {
        if ($pid <= 1 || $jobId < 1 || $start < 1) {
            return false;
        }
        $read ??= self::readProc(...);
        $info = $read($pid);
        if (!is_array($info) || (int) ($info['start'] ?? 0) !== $start) {
            return false;
        }
        $parts = explode("\0", (string) ($info['cmdline'] ?? ''));
        $script = false;
        $job = false;
        foreach ($parts as $part) {
            if ($part === '') {
                continue;
            }
            if (basename($part) === 'opencode-worker.php') {
                $script = true;
            }
            if ($part === (string) $jobId) {
                $job = true;
            }
        }

        return $script && $job;
    }

    /**
     * Fork a CLI worker and return as soon as it has a process group.
     * The request must not wait for OpenCode.
     *
     * The callables are test seams. Production leaves them null: no shell,
     * the worker basename stays fixed, and the child is still a new session.
     *
     * @param null|callable(): (string|false) $pidFile
     * @param null|callable(list<string>): mixed $open
     * @param null|callable(int): (array{cmdline: string, start: int}|null) $read
     * @param null|callable(int, int): bool $signal
     * @return array{pid: int, pgid: int, proc_start: int}
     */
    public static function detach(
        int $userId,
        int $jobId,
        ?string $worker = null,
        ?callable $pidFile = null,
        ?callable $open = null,
        ?callable $read = null,
        ?callable $signal = null,
    ): array {
        if ($userId < 1 || $jobId < 1) {
            throw new \RuntimeException('Invalid OpenCode worker request.');
        }
        $php = self::cliBinary();
        $worker ??= ROOT_DIR . '/scripts/opencode-worker.php';
        if (str_contains($worker, "\0") || basename($worker) !== 'opencode-worker.php') {
            throw new \RuntimeException('OpenCode worker script is not allowed.');
        }
        if (!is_file($worker)) {
            throw new \RuntimeException('Missing OpenCode worker script.');
        }
        $pidPath = $pidFile !== null ? $pidFile() : tempnam(sys_get_temp_dir(), 'ldoc');
        if (!is_string($pidPath) || $pidPath === '') {
            throw new \RuntimeException('Could not create the OpenCode worker PID file.');
        }
        // php -r parses the next argument as code. A <?php opener is a syntax error.
        $launcher = <<<'PHP'
$file = $argv[1] ?? '';
$php = $argv[2] ?? '';
$script = $argv[3] ?? '';
$user = $argv[4] ?? '';
$job = $argv[5] ?? '';
if (!function_exists('pcntl_fork')) { fwrite(STDERR, "pcntl missing\n"); exit(127); }
$child = pcntl_fork();
if ($child === -1) { exit(127); }
if ($child > 0) { exit(0); }
if (function_exists('posix_setsid')) { posix_setsid(); }
$pid = getmypid();
$pgid = function_exists('posix_getpgid') ? (int) posix_getpgid(0) : (int) $pid;
file_put_contents($file, $pid . ' ' . $pgid);
pcntl_exec($php, [$script, $user, $job]);
exit(127);
PHP;
        $command = [$php, '-r', $launcher, $pidPath, $php, $worker, (string) $userId, (string) $jobId];
        if ($open !== null) {
            $proc = $open($command);
        } else {
            $proc = proc_open(
                $command,
                [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
                $pipes
            );
        }
        if (!is_resource($proc)) {
            @unlink($pidPath);
            throw new \RuntimeException('Could not launch the OpenCode worker process.');
        }
        proc_close($proc);
        $found = null;
        $deadline = microtime(true) + 0.4;
        while (microtime(true) < $deadline) {
            $raw = @file_get_contents($pidPath);
            if (is_string($raw) && preg_match('/^(\d+)\s+(\d+)/', $raw, $match) === 1) {
                $found = ['pid' => (int) $match[1], 'pgid' => (int) $match[2], 'proc_start' => 0];
                break;
            }
            usleep(20000);
        }
        @unlink($pidPath);
        if ($found === null || $found['pid'] <= 1 || $found['pgid'] <= 1) {
            throw new \RuntimeException('OpenCode worker did not report a PID.');
        }
        $read ??= self::readProc(...);
        $startDeadline = microtime(true) + 1.0;
        while (microtime(true) < $startDeadline) {
            $info = $read($found['pid']);
            if (is_array($info)) {
                $found['proc_start'] = (int) ($info['start'] ?? 0);
                if ($found['proc_start'] >= 1) {
                    break;
                }
            }
            usleep(20000);
        }
        if ($found['proc_start'] < 1) {
            $signal ??= self::signalGroup(...);
            $signal($found['pgid'], 9);
            throw new \RuntimeException('Could not read the OpenCode worker /proc start time.');
        }

        return $found;
    }

    private static function signalGroup(int $pgid, int $signal): bool
    {
        if (function_exists('posix_kill')) {
            return posix_kill(-$pgid, $signal);
        }
        if (!is_executable('/bin/kill')) {
            return false;
        }
        $name = $signal === 9 ? '-KILL' : '-TERM';
        $proc = proc_open(['/bin/kill', $name, '-' . $pgid], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        if (!is_resource($proc)) {
            return false;
        }

        return proc_close($proc) === 0;
    }

    private static function groupAlive(int $pgid): bool
    {
        if ($pgid <= 1) {
            return false;
        }
        if (function_exists('posix_kill')) {
            return posix_kill(-$pgid, 0);
        }
        if (!is_executable('/bin/kill')) {
            return false;
        }
        $proc = proc_open(['/bin/kill', '-0', '-' . $pgid], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        if (!is_resource($proc)) {
            return false;
        }

        return proc_close($proc) === 0;
    }

    private static function allowedEnv(string $key, string $value): bool
    {
        if ($value === '' || strlen($value) > 2000 || preg_match('/[\r\n\0]/', $value) === 1) {
            return false;
        }
        if ($key === 'OPENCODE_SERVER_PASSWORD') {
            return strlen($value) <= 200;
        }
        if ($key === 'OPENCODE_CONFIG_DIR') {
            return $value === self::REVIEW_CONFIG;
        }
        if ($key === 'OPENCODE_DISABLE_PROJECT_CONFIG' || $key === 'OPENCODE_DISABLE_AUTOUPDATE') {
            return $value === '1';
        }
        if ($key === 'OPENCODE_PERMISSION') {
            return $value === OpenCodeJobs::REVIEW_PERMISSION;
        }
        if ($key === 'PREFLIGHT_OPENCODE') {
            return self::opencodePath($value);
        }
        if ($key === 'PREFLIGHT_MODEL') {
            return CliWorker::modelOk('opencode', $value);
        }
        if ($key === 'ANTHROPIC_API_KEY' || $key === 'XAI_API_KEY') {
            return strlen($value) >= 8 && strlen($value) <= 200 && preg_match('/\s/', $value) !== 1 && !str_starts_with($value, '-');
        }
        if ($key === 'PREFLIGHT_STATE_DIR') {
            return $value === OpenCodeJobs::PREFLIGHT_STATE;
        }

        return false;
    }

    /** @return array<string, string> */
    private static function env(string $binary): array
    {
        $path = '/usr/bin:/bin';
        $env = ['PATH' => $path, 'LANG' => 'C.UTF-8', 'TMPDIR' => '/tmp', 'TEMP' => '/tmp'];
        if ($binary === self::HERMES) {
            $env['HOME'] = self::HERMES_HOME;
            $env['HERMES_HOME'] = self::HERMES_HOME;
            $env['PATH'] = self::HERMES_HOME . '/.local/bin:' . $path;
        }
        if ($binary === self::OPENCLAW) {
            $env['HOME'] = self::OPENCLAW_HOME;
            $env['OPENCLAW_HOME'] = self::OPENCLAW_HOME;
            $env['PATH'] = self::OPENCLAW_HOME . '/bin:' . self::OPENCLAW_HOME . '/tools/node/bin:' . $path;
        }
        if ($binary === self::OPENCODE || self::opencodePath($binary)) {
            $env['HOME'] = '/var/lib/lifedash/opencode';
            $env['OPENCODE_CONFIG'] = self::OPENCODE_CONFIG;
        }
        if (CliWorker::knownBinary($binary)) {
            $env['HOME'] = self::workerHome();
            $env['PATH'] = '/usr/local/bin:/usr/bin:/bin:/var/lib/lifedash/.local/bin:/home/lifedash/.local/bin';
        }

        return $env;
    }

    private static function workerHome(): string
    {
        if (function_exists('posix_getpwnam')) {
            $row = posix_getpwnam('lifedash');
            if (is_array($row) && isset($row['dir']) && is_string($row['dir']) && str_starts_with($row['dir'], '/') && !str_contains($row['dir'], '..')) {
                return $row['dir'];
            }
        }
        $current = getenv('HOME');
        if (is_string($current) && str_starts_with($current, '/') && !str_contains($current, '..') && !str_contains($current, "\0")) {
            return $current;
        }

        return '/var/lib/lifedash';
    }

    private static function workDir(string $cwd): ?string
    {
        if ($cwd === '' || strlen($cwd) > 300 || str_contains($cwd, '..') || str_contains($cwd, "\0")) {
            return null;
        }
        foreach (OpenCodeSettings::REPO_PREFIXES as $prefix) {
            if (str_starts_with($cwd, $prefix) && preg_match('#^/[A-Za-z0-9._/-]+$#', $cwd) === 1) {
                return $cwd;
            }
        }

        return null;
    }

    private static function clip(string $text): string
    {
        return mb_substr($text, 0, 8000);
    }

    /**
     * @param array<string, string> $env
     */
    private static function redact(string $text, array $env): string
    {
        foreach (['OPENCODE_SERVER_PASSWORD', 'ANTHROPIC_API_KEY', 'XAI_API_KEY'] as $key) {
            $secret = $env[$key] ?? '';
            if ($secret !== '') {
                $text = str_replace($secret, '[redacted]', $text);
            }
        }

        return $text;
    }
}
