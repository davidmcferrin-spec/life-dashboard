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

    public const OPENCODE_CONFIG = '/etc/lifedash/opencode.json';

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
    public function run(string $binary, array $args, int $timeout, ?string $also = null, array $extraEnv = []): array
    {
        if ($also !== null && !self::opencodePath($also)) {
            return ['code' => 127, 'out' => '', 'err' => 'Unknown binary.'];
        }
        $allowed = self::BINARIES;
        if ($also !== null) {
            $allowed[] = $also;
        }
        if (!in_array($binary, $allowed, true)) {
            return ['code' => 127, 'out' => '', 'err' => 'Unknown binary.'];
        }
        foreach ($args as $arg) {
            if (!is_string($arg) || str_contains($arg, "\0")) {
                return ['code' => 127, 'out' => '', 'err' => 'Bad argument.'];
            }
        }
        $env = self::env($binary);
        foreach ($extraEnv as $key => $value) {
            if ($key === 'OPENCODE_SERVER_PASSWORD'
                && is_string($value)
                && $value !== ''
                && strlen($value) <= 200
                && preg_match('/[\r\n\0]/', $value) !== 1) {
                $env[$key] = $value;
            }
        }
        if ($this->runner !== null) {
            return ($this->runner)($binary, $args, $timeout);
        }
        if (!is_file($binary) || !is_executable($binary)) {
            return ['code' => 127, 'out' => '', 'err' => 'Not installed.'];
        }

        return $this->exec($binary, $args, max(1, $timeout), $env);
    }

    /**
     * @param list<string> $args
     * @param array<string, string> $env
     * @return array{code: int, out: string, err: string}
     */
    private function exec(string $binary, array $args, int $timeout, array $env): array
    {
        $command = array_merge([$binary], $args);
        $secret = $env['OPENCODE_SERVER_PASSWORD'] ?? '';
        $proc = proc_open($command, [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ], $pipes, null, $env);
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

                return ['code' => 124, 'out' => self::clip(self::redact($out, $secret)), 'err' => 'Timed out.'];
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

                return ['code' => $code, 'out' => self::clip(self::redact($out, $secret)), 'err' => self::clip(self::redact($err, $secret))];
            }
        }
        proc_terminate($proc);
        proc_close($proc);

        return ['code' => 127, 'out' => self::clip(self::redact($out, $secret)), 'err' => self::clip(self::redact($err, $secret))];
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

        return $env;
    }

    private static function clip(string $text): string
    {
        return mb_substr($text, 0, 8000);
    }

    private static function redact(string $text, string $secret): string
    {
        if ($secret === '') {
            return $text;
        }

        return str_replace($secret, '[redacted]', $text);
    }
}
