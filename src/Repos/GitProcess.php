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
    public function run(string $cwd, array $args, ?string $token, int $timeout): array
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
            '-c', 'core.hooksPath=' . $hooks,
            '-c', 'safe.directory=' . $cwd,
        ], $args);
        if ($token !== null && $token !== '' && self::argsContain($full, $token)) {
            throw ValidationException::withFields(['token' => 'Refusing to put the GitHub token on the git command line.']);
        }
        if ($this->runner !== null) {
            $handled = ($this->runner)($cwd, $full, $token);
            if ($handled !== null) {
                return $this->sanitize($handled, $token);
            }
        }
        if (!is_file($this->binary) || !is_executable($this->binary)) {
            throw ValidationException::withFields(['git' => 'git is not available.']);
        }

        return $this->sanitize($this->exec($cwd, $full, $token, $timeout), $token);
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

    private function privateDir(string $name): string
    {
        $dir = sys_get_temp_dir() . '/' . $name;
        if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw ValidationException::withFields(['git' => 'Could not prepare git.']);
        }

        return $dir;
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
