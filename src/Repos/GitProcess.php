<?php

declare(strict_types=1);

namespace Dashboard\Repos;

use Dashboard\Support\ValidationException;

/**
 * Runs /usr/bin/git with an argv array.
 * A token is passed only in the child environment, for the askpass helper.
 */
final class GitProcess
{
    public const MAX_BYTES = 200000;

    /** @var null|\Closure(string, list<string>, ?string): ?array{code: int, out: string, err: string, truncated: bool} */
    private readonly ?\Closure $runner;

    /**
     * @param null|\Closure(string, list<string>, ?string): ?array{code: int, out: string, err: string, truncated: bool} $runner
     */
    public function __construct(
        ?\Closure $runner = null,
        private readonly string $binary = '/usr/bin/git',
        private readonly string $askpass = '',
        private readonly int $maxBytes = self::MAX_BYTES,
    ) {
        $this->runner = $runner;
    }

    /**
     * @param list<string> $args
     * @return array{code: int, out: string, err: string, truncated: bool}
     */
    public function run(string $cwd, array $args, ?string $token, int $timeout, bool $raw = false): array
    {
        if ($cwd === '' || str_contains($cwd, "\0") || str_contains($cwd, "\n")) {
            throw ValidationException::withFields(['path' => 'That directory is not allowed.']);
        }
        foreach ($args as $arg) {
            if (str_contains($arg, "\0")) {
                throw ValidationException::withFields(['git' => 'That git argument is not allowed.']);
            }
        }
        $hooks = $this->privateDir('lifedash-git-hooks');
        $full = array_merge([
            '-c', 'credential.helper=',
            '-c', 'commit.gpgsign=false',
            '-c', 'submodule.recurse=false',
            '-c', 'protocol.file.allow=never',
            '-c', 'protocol.ext.allow=never',
            '-c', 'core.fsmonitor=false',
            '-c', 'core.hooksPath=' . $hooks,
            '-c', 'diff.external=',
            '-c', 'core.pager=cat',
            '-c', 'safe.directory=' . $cwd,
        ], $this->guardDiff($args));
        if ($token !== null && $token !== '' && self::argsContain($full, $token)) {
            throw ValidationException::withFields(['token' => 'Refusing to put the GitHub token on the git command line.']);
        }
        if ($this->runner !== null) {
            $handled = ($this->runner)($cwd, $full, $token);
            if ($handled !== null) {
                return $raw ? $this->unsanitized($handled) : $this->sanitize($handled, $token);
            }
        }
        if (!is_file($this->binary) || !is_executable($this->binary)) {
            throw ValidationException::withFields(['git' => 'git is not available.']);
        }
        $result = $this->exec($cwd, $full, $token, $timeout);

        return $raw ? $this->unsanitized($result) : $this->sanitize($result, $token);
    }

    /**
     * Lists one config file. The process cwd is not the repository, and includes are not followed.
     *
     * @return array{code: int, out: string, err: string, truncated: bool}
     */
    public function listConfigFile(string $file): array
    {
        if ($file === '' || str_contains($file, "\0") || is_link($file) || !is_file($file)) {
            throw ValidationException::withFields(['name' => 'That git config is not a regular file.']);
        }

        return $this->run($this->privateDir('lifedash-git-home'), [
            'config',
            '--file',
            $file,
            '--no-includes',
            '--list',
            '--null',
        ], null, 10, true);
    }

    public static function redact(string $text, string $token = ''): string
    {
        if ($token !== '') {
            $text = str_replace($token, '[redacted]', $text);
        }
        $text = preg_replace('#(https?://)[^/\s:@]+:[^/\s@]+@#i', '$1', $text) ?? $text;
        $text = preg_replace('#(https?://)[^/\s:@]+@#i', '$1', $text) ?? $text;
        $text = preg_replace('#\b(?:ghp|gho|ghu|ghs|ghr)_[A-Za-z0-9]{16,}\b#', '[redacted]', $text) ?? $text;
        $text = preg_replace('#\bgithub_pat_[A-Za-z0-9_]{16,}\b#', '[redacted]', $text) ?? $text;

        return $text;
    }

    public static function sanitizeRemote(string $url): string
    {
        $url = trim(self::redact($url));
        $url = preg_replace('#\s+#', '', $url) ?? $url;

        return $url;
    }

    public static function clip(string $text, int $max = 400): string
    {
        $text = trim($text);
        if (strlen($text) <= $max) {
            return $text;
        }

        return substr($text, 0, $max) . '...';
    }

    /**
     * @param list<string> $args
     */
    private static function argsContain(array $args, string $token): bool
    {
        foreach ($args as $arg) {
            if ($arg === $token || str_contains($arg, $token)) {
                return true;
            }
        }

        return false;
    }

    private function askpassPath(): string
    {
        if ($this->askpass !== '') {
            return $this->askpass;
        }

        return ROOT_DIR . '/scripts/git-askpass';
    }

    /**
     * @param list<string> $args
     * @return list<string>
     */
    private function guardDiff(array $args): array
    {
        $i = 0;
        $count = count($args);
        while ($i < $count) {
            $arg = $args[$i];
            if ($arg === '-c' || $arg === '-C') {
                $i += 2;
                continue;
            }
            if ($arg === '--') {
                break;
            }
            if (str_starts_with($arg, '-')) {
                $i++;
                continue;
            }
            break;
        }
        if (($args[$i] ?? '') !== 'diff') {
            return $args;
        }
        array_splice($args, $i + 1, 0, ['--no-ext-diff', '--no-textconv']);

        return $args;
    }

    private function privateDir(string $name): string
    {
        // A shared temp path can be planted as a symlink by another local user.
        if (preg_match('/^[a-z0-9-]{1,40}$/', $name) !== 1) {
            throw ValidationException::withFields(['git' => 'Could not prepare git.']);
        }
        $dir = $this->privateRoot() . '/' . $name;
        $this->preparePrivate($dir);

        return $dir;
    }

    private function privateRoot(): string
    {
        $storage = ROOT_DIR . '/storage';
        if (is_link($storage)) {
            throw ValidationException::withFields(['git' => 'Could not prepare git.']);
        }
        if (!is_dir($storage) && !@mkdir($storage, 0700) && !is_dir($storage)) {
            throw ValidationException::withFields(['git' => 'Could not prepare git.']);
        }
        $root = $storage . '/git-private';
        $this->preparePrivate($root);

        return $root;
    }

    private function preparePrivate(string $dir): void
    {
        if (is_link($dir)) {
            throw ValidationException::withFields(['git' => 'Could not prepare git.']);
        }
        if (!is_dir($dir) && !@mkdir($dir, 0700) && !is_dir($dir)) {
            throw ValidationException::withFields(['git' => 'Could not prepare git.']);
        }
        clearstatcache(true, $dir);
        if (is_link($dir) || !is_dir($dir)) {
            throw ValidationException::withFields(['git' => 'Could not prepare git.']);
        }
        $stat = stat($dir);
        if (!is_array($stat) || (int) $stat['uid'] !== posix_geteuid()) {
            throw ValidationException::withFields(['git' => 'Could not prepare git.']);
        }
        if (((int) $stat['mode'] & 0777) !== 0700 && !@chmod($dir, 0700)) {
            throw ValidationException::withFields(['git' => 'Could not prepare git.']);
        }
        clearstatcache(true, $dir);
        $stat = stat($dir);
        if (
            !is_array($stat)
            || is_link($dir)
            || (int) $stat['uid'] !== posix_geteuid()
            || ((int) $stat['mode'] & 0777) !== 0700
        ) {
            throw ValidationException::withFields(['git' => 'Could not prepare git.']);
        }
    }

    /**
     * @param list<string> $args
     * @return array{code: int, out: string, err: string, truncated: bool}
     */
    private function exec(string $cwd, array $args, ?string $token, int $timeout): array
    {
        $home = $this->privateDir('lifedash-git-home');
        $env = [
            'PATH' => '/usr/bin:/bin',
            'HOME' => $home,
            'LANG' => 'C',
            'GIT_TERMINAL_PROMPT' => '0',
            'GIT_CONFIG_NOSYSTEM' => '1',
            'GIT_CONFIG_GLOBAL' => '/dev/null',
            'GIT_CONFIG_SYSTEM' => '/dev/null',
            'GCM_INTERACTIVE' => 'Never',
        ];
        if ($token !== null && $token !== '') {
            $ask = $this->askpassPath();
            if (!is_file($ask) || !is_executable($ask)) {
                throw ValidationException::withFields(['git' => 'The git askpass helper is not available.']);
            }
            $env['GIT_ASKPASS'] = $ask;
            $env['LIFEDASH_GIT_TOKEN'] = $token;
        }
        $command = array_merge([$this->binary], $args);
        $proc = proc_open($command, [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ], $pipes, $cwd, $env);
        if (!is_resource($proc)) {
            return ['code' => 127, 'out' => '', 'err' => 'Could not start git.', 'truncated' => false];
        }
        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $out = '';
        $err = '';
        $truncated = false;
        $deadline = microtime(true) + max(1, $timeout);
        while (true) {
            $read = [$pipes[1], $pipes[2]];
            $write = null;
            $except = null;
            $left = $deadline - microtime(true);
            if ($left <= 0) {
                proc_terminate($proc, 9);
                proc_close($proc);

                return ['code' => 124, 'out' => $out, 'err' => 'Timed out.', 'truncated' => $truncated];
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
                    if (strlen($out) + strlen($err) > $this->maxBytes) {
                        $truncated = true;
                        $out = substr($out, 0, $this->maxBytes);
                        $err = substr($err, 0, $this->maxBytes);
                        proc_terminate($proc, 9);
                        proc_close($proc);

                        return ['code' => 0, 'out' => $out, 'err' => $err, 'truncated' => true];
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
                if (strlen($out) + strlen($err) > $this->maxBytes) {
                    $truncated = true;
                    $out = substr($out, 0, $this->maxBytes);
                    $err = substr($err, 0, $this->maxBytes);
                }

                return ['code' => $code, 'out' => $out, 'err' => $err, 'truncated' => $truncated];
            }
        }
        proc_terminate($proc, 9);
        proc_close($proc);

        return ['code' => 127, 'out' => $out, 'err' => $err, 'truncated' => $truncated];
    }

    /**
     * @param array{code: int, out: string, err: string, truncated?: bool} $result
     * @return array{code: int, out: string, err: string, truncated: bool}
     */
    private function unsanitized(array $result): array
    {
        return [
            'code' => (int) $result['code'],
            'out' => (string) $result['out'],
            'err' => (string) $result['err'],
            'truncated' => ($result['truncated'] ?? false) === true,
        ];
    }

    /**
     * @param array{code: int, out: string, err: string, truncated?: bool} $result
     * @return array{code: int, out: string, err: string, truncated: bool}
     */
    private function sanitize(array $result, ?string $token): array
    {
        $secret = $token ?? '';

        return [
            'code' => (int) $result['code'],
            'out' => self::redact((string) $result['out'], $secret),
            'err' => self::redact((string) $result['err'], $secret),
            'truncated' => ($result['truncated'] ?? false) === true,
        ];
    }
}
