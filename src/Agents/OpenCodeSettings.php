<?php

declare(strict_types=1);

namespace Dashboard\Agents;

use Dashboard\DB\Database;
use Dashboard\Deploy\DeployService;
use Dashboard\Settings\SecretMask;
use Dashboard\Settings\SystemSettingsRepository;
use Dashboard\Support\ForbiddenException;
use Dashboard\Support\ValidationException;

/**
 * OpenCode binary, model, local port, and web password.
 * The password stays in the encrypted settings row. The web UI listens on the LAN.
 */
final class OpenCodeSettings
{
    public const KEY = 'opencode';

    public const DEFAULT_PORT = 4096;

    public const DEFAULT_CONCURRENCY = 1;

    public const MAX_CONCURRENCY = 4;

    /** Directories a job may pass as --dir or lifedash-preflight --repo. */
    public const REPO_PREFIXES = ['/srv/dev/', '/var/lib/lifedash/repos/'];

    public function __construct(private readonly Database $db) {}

    public static function assertChange(?int $tokenId, bool $mcpUpdatesEnabled): void
    {
        if (!DeployService::mcpRequestAllowed($mcpUpdatesEnabled, $tokenId)) {
            throw new ForbiddenException(DeployService::MCP_DISABLED);
        }
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function save(array $input, int $userId): array
    {
        $stored = self::merge($this->read(), $input);
        (new SystemSettingsRepository($this->db))->setJson(self::KEY, $stored, $userId);

        return self::present($stored);
    }

    /**
     * @return array<string, mixed>
     */
    public function view(): array
    {
        return self::present($this->read());
    }

    /**
     * What a job needs. The password is for the process environment only.
     *
     * @return array{binary: string, model: string, port: int, concurrency: int, password: string, repos: list<array{name: string, path: string}>, backend: string, claude_model: string, grok_model: string, claude_binary: string, grok_binary: string, anthropic_api_key: string, xai_api_key: string}
     */
    public function runtime(): array
    {
        $stored = $this->read();
        $view = self::present($stored);

        return [
            'binary'            => $view['binary'],
            'model'             => $view['model'],
            'port'              => $view['port'],
            'concurrency'       => $view['concurrency'],
            'password'          => (string) ($stored['password'] ?? ''),
            'repos'             => $view['repos'],
            'backend'           => $view['backend'],
            'claude_model'      => $view['claude_model'],
            'grok_model'        => $view['grok_model'],
            'claude_binary'     => $view['claude_binary'],
            'grok_binary'       => $view['grok_binary'],
            'anthropic_api_key' => (string) ($stored['anthropic_api_key'] ?? ''),
            'xai_api_key'       => (string) ($stored['xai_api_key'] ?? ''),
        ];
    }

    /**
     * @param array<string, mixed> $stored
     * @param array<string, mixed> $input
     * @param null|callable(string): string $resolve
     * @return array<string, mixed>
     */
    public static function merge(array $stored, array $input, ?callable $resolve = null): array
    {
        foreach (['hostname', 'bind', 'public_url', 'tunnel', 'cloudflare', 'opentunnel'] as $blocked) {
            if (array_key_exists($blocked, $input)) {
                throw ValidationException::withFields([
                    $blocked => 'OpenCode listens on the LAN at port 4096 with basic auth. OpenTunnel and Cloudflare are not used.',
                ]);
            }
        }
        if (array_key_exists('access', $input)) {
            $access = (string) $input['access'];
            if ($access !== 'lan' && $access !== 'local') {
                throw ValidationException::withFields([
                    'access' => 'OpenCode listens on the LAN at port 4096 with basic auth. OpenTunnel and Cloudflare are not used.',
                ]);
            }
        }
        $binary = array_key_exists('binary', $input) ? trim((string) $input['binary']) : (string) ($stored['binary'] ?? '');
        if ($binary === '') {
            $binary = Command::OPENCODE;
        }
        self::rejectRemote($binary, 'binary');
        if (!Command::opencodePath($binary)) {
            throw ValidationException::withFields([
                'binary' => 'The OpenCode binary stays under /var/lib/lifedash/opencode.',
            ]);
        }
        $model = array_key_exists('model', $input) ? trim((string) $input['model']) : (string) ($stored['model'] ?? '');
        if ($model === '') {
            $model = 'ollama/lifedash-coder';
        }
        self::rejectRemote($model, 'model');
        if (!CliWorker::modelOk('opencode', $model)) {
            throw ValidationException::withFields(['model' => 'Use a provider/model name, such as ollama/lifedash-coder.']);
        }
        $backend = array_key_exists('backend', $input) ? trim((string) $input['backend']) : (string) ($stored['backend'] ?? 'opencode');
        if (!in_array($backend, CliWorker::BACKENDS, true)) {
            throw ValidationException::withFields(['backend' => 'Choose OpenCode, Claude Code, or Grok CLI.']);
        }
        $claudeModel = self::optionalModel('claude', 'claude_model', $stored, $input);
        $grokModel = self::optionalModel('grok', 'grok_model', $stored, $input);
        $claudeBinary = self::optionalBinary('claude', $stored, $input);
        $grokBinary = self::optionalBinary('grok', $stored, $input);
        $anthropic = self::optionalSecret('anthropic_api_key', $stored, $input);
        $xai = self::optionalSecret('xai_api_key', $stored, $input);
        $port = array_key_exists('port', $input) ? $input['port'] : self::DEFAULT_PORT;
        if (is_string($port) && preg_match('/^\d+$/', $port) === 1) {
            $port = (int) $port;
        }
        if (!is_int($port) || $port !== self::DEFAULT_PORT) {
            throw ValidationException::withFields([
                'port' => 'The OpenCode server port is 4096. systemd and UFW use that port.',
            ]);
        }
        $cap = array_key_exists('concurrency', $input) ? $input['concurrency'] : ($stored['concurrency'] ?? self::DEFAULT_CONCURRENCY);
        if (is_string($cap) && preg_match('/^\d+$/', $cap) === 1) {
            $cap = (int) $cap;
        }
        if (!is_int($cap) || $cap < 1 || $cap > self::MAX_CONCURRENCY) {
            throw ValidationException::withFields([
                'concurrency' => 'Keep local jobs between 1 and ' . self::MAX_CONCURRENCY . '.',
            ]);
        }
        $password = array_key_exists('password', $input) ? trim((string) $input['password']) : '';
        $storedPort = array_key_exists('port', $stored) ? (int) $stored['port'] : null;
        if ($password === '') {
            // A new port must not keep the secret that belonged to the old one.
            if ($storedPort !== null && $port !== $storedPort) {
                $password = '';
            } else {
                $password = (string) ($stored['password'] ?? '');
            }
        } else {
            if (strlen($password) < 8 || strlen($password) > 200 || preg_match('/[\r\n\0]/', $password) === 1) {
                throw ValidationException::withFields(['password' => 'Use a password of 8 to 200 characters on one line.']);
            }
            self::rejectRemote($password, 'password');
        }
        $repos = array_key_exists('repos', $input)
            ? self::repos($input['repos'], $resolve)
            : self::publicRepos($stored['repos'] ?? []);

        return [
            'binary'            => $binary,
            'model'             => $model,
            'port'              => $port,
            'concurrency'       => $cap,
            'password'          => $password,
            'repos'             => $repos,
            'access'            => 'lan',
            'bind'              => '0.0.0.0',
            'backend'           => $backend,
            'claude_model'      => $claudeModel,
            'grok_model'        => $grokModel,
            'claude_binary'     => $claudeBinary,
            'grok_binary'       => $grokBinary,
            'anthropic_api_key' => $anthropic,
            'xai_api_key'       => $xai,
        ];
    }

    /**
     * @param array<string, mixed> $stored
     * @param array<string, mixed> $input
     */
    private static function optionalModel(string $backend, string $field, array $stored, array $input): string
    {
        $model = array_key_exists($field, $input) ? trim((string) $input[$field]) : (string) ($stored[$field] ?? '');
        if ($model === '') {
            return '';
        }
        self::rejectRemote($model, $field);
        if (!CliWorker::modelOk($backend, $model)) {
            throw ValidationException::withFields([$field => 'That model name is not allowed.']);
        }

        return $model;
    }

    /**
     * @param array<string, mixed> $stored
     * @param array<string, mixed> $input
     */
    private static function optionalBinary(string $backend, array $stored, array $input): string
    {
        $field = $backend . '_binary';
        $path = array_key_exists($field, $input) ? trim((string) $input[$field]) : (string) ($stored[$field] ?? '');
        if ($path === '') {
            return '';
        }
        self::rejectRemote($path, $field);
        if (!CliWorker::pathOk($path, $backend)) {
            throw ValidationException::withFields([$field => 'That binary path is not allowed.']);
        }

        return $path;
    }

    /**
     * A blank field keeps the saved key. The key is never returned to the browser.
     *
     * @param array<string, mixed> $stored
     * @param array<string, mixed> $input
     */
    private static function optionalSecret(string $field, array $stored, array $input): string
    {
        $secret = array_key_exists($field, $input) ? trim((string) $input[$field]) : '';
        if ($secret === '') {
            return (string) ($stored[$field] ?? '');
        }
        if (strlen($secret) < 8 || strlen($secret) > 200 || preg_match('/\s/', $secret) === 1 || str_starts_with($secret, '-')) {
            throw ValidationException::withFields([$field => 'Use an API key of 8 to 200 characters on one line.']);
        }
        self::rejectRemote($secret, $field);

        return $secret;
    }

    /**
     * @param null|callable(string): string $resolve
     */
    public static function checkedPath(string $path, ?callable $resolve = null): string
    {
        $path = rtrim($path, '/');
        if (!self::lexicalRepo($path)) {
            throw ValidationException::withFields(['repo' => 'That repo path is not on the allowlist.']);
        }
        $resolved = $resolve !== null ? $resolve($path) : self::realRepo($path);
        if (!is_string($resolved)) {
            throw ValidationException::withFields(['repo' => 'That repo directory was not found.']);
        }
        $resolved = rtrim($resolved, '/');
        if (!self::lexicalRepo($resolved)) {
            throw ValidationException::withFields(['repo' => 'That repo path leaves the allowlist.']);
        }

        return $resolved;
    }

    /**
     * @return list<array{name: string, path: string}>
     */
    private static function repos(mixed $input, ?callable $resolve): array
    {
        $rows = [];
        if (is_string($input)) {
            foreach (preg_split("/\r\n|\n|\r/", $input) ?: [] as $line) {
                $line = trim($line);
                if ($line === '') {
                    continue;
                }
                $parts = preg_split('/\s+/', $line, 2) ?: [];
                $rows[] = ['name' => $parts[0] ?? '', 'path' => $parts[1] ?? ''];
            }
        } elseif (is_array($input)) {
            foreach ($input as $row) {
                if (!is_array($row)) {
                    throw ValidationException::withFields(['repos' => 'Each repo needs a name and a directory.']);
                }
                $rows[] = ['name' => (string) ($row['name'] ?? ''), 'path' => (string) ($row['path'] ?? '')];
            }
        } elseif ($input !== null) {
            throw ValidationException::withFields(['repos' => 'Each repo needs a name and a directory.']);
        }
        if (count($rows) > 20) {
            throw ValidationException::withFields(['repos' => 'Keep the allowlist to 20 repos.']);
        }
        $out = [];
        $seen = [];
        foreach ($rows as $row) {
            $name = trim($row['name']);
            if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$/', $name) !== 1) {
                throw ValidationException::withFields(['repos' => 'Use a short repo name.']);
            }
            if (isset($seen[$name])) {
                throw ValidationException::withFields(['repos' => 'Repo names have to be unique.']);
            }
            $seen[$name] = true;
            $out[] = ['name' => $name, 'path' => self::checkedPath($row['path'], $resolve)];
        }

        return $out;
    }

    private static function lexicalRepo(string $path): bool
    {
        if ($path === '' || strlen($path) > 300 || str_contains($path, "\0") || str_contains($path, '..') || str_contains($path, '//')) {
            return false;
        }
        $matched = false;
        foreach (self::REPO_PREFIXES as $prefix) {
            if (str_starts_with($path, $prefix)) {
                $matched = true;
                break;
            }
        }
        if (!$matched) {
            return false;
        }

        return preg_match('#^/[A-Za-z0-9._/-]+$#', $path) === 1;
    }

    private static function realRepo(string $path): string|false
    {
        $real = realpath($path);

        return $real === false ? false : $real;
    }

    /**
     * @param array<string, mixed> $stored
     * @return array<string, mixed>
     */
    public static function present(array $stored): array
    {
        $merged = $stored === [] ? self::merge([], []) : $stored;
        $port = self::DEFAULT_PORT;

        $backend = (string) ($merged['backend'] ?? 'opencode');
        if (!in_array($backend, CliWorker::BACKENDS, true)) {
            $backend = 'opencode';
        }

        return [
            'binary'                 => (string) ($merged['binary'] ?? Command::OPENCODE),
            'model'                  => (string) ($merged['model'] ?? 'ollama/lifedash-coder'),
            'port'                   => $port,
            'concurrency'            => (int) ($merged['concurrency'] ?? self::DEFAULT_CONCURRENCY),
            'access'                 => 'lan',
            'bind'                   => '0.0.0.0',
            'relay'                  => 'none',
            'cloudflare'             => false,
            'password_hint'          => SecretMask::hint((string) ($stored['password'] ?? '')),
            'repos'                  => self::publicRepos($merged['repos'] ?? []),
            'local_url'              => 'http://127.0.0.1:' . $port,
            'detail'                 => 'The web UI listens on 0.0.0.0 port ' . $port . ' with basic auth. Reach it on the LAN at that port. Coding jobs still attach to 127.0.0.1. OpenTunnel and Cloudflare are not used.',
            'backend'                => $backend,
            'claude_model'           => (string) ($merged['claude_model'] ?? ''),
            'grok_model'             => (string) ($merged['grok_model'] ?? ''),
            'claude_binary'          => (string) ($merged['claude_binary'] ?? ''),
            'grok_binary'            => (string) ($merged['grok_binary'] ?? ''),
            'anthropic_api_key_hint' => SecretMask::hint((string) ($stored['anthropic_api_key'] ?? '')),
            'xai_api_key_hint'       => SecretMask::hint((string) ($stored['xai_api_key'] ?? '')),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function read(): array
    {
        return (new SystemSettingsRepository($this->db))->getJson(self::KEY) ?? [];
    }

    /**
     * @return list<array{name: string, path: string}>
     */
    private static function publicRepos(mixed $repos): array
    {
        if (!is_array($repos)) {
            return [];
        }
        $out = [];
        foreach ($repos as $repo) {
            if (!is_array($repo)) {
                continue;
            }
            $name = (string) ($repo['name'] ?? '');
            $path = (string) ($repo['path'] ?? '');
            if ($name === '' || $path === '') {
                continue;
            }
            $out[] = ['name' => $name, 'path' => $path];
        }

        return $out;
    }

    private static function rejectRemote(string $value, string $field): void
    {
        $lower = strtolower($value);
        foreach (['0.0.0.0', 'opentunnel', 'trycloudflare', 'cloudflare', 'ngrok', '[::]'] as $bad) {
            if (str_contains($lower, $bad)) {
                throw ValidationException::withFields([
                    $field => 'OpenCode listens on the LAN at port 4096 with basic auth. OpenTunnel and Cloudflare are not used.',
                ]);
            }
        }
    }
}
