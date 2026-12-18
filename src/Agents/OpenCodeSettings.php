<?php

declare(strict_types=1);

namespace Dashboard\Agents;

use Dashboard\DB\Database;
use Dashboard\Deploy\DeployService;
use Dashboard\Repos\DevRepos;
use Dashboard\Repos\GitHubSettings;
use Dashboard\Repos\GitProcess;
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

    /**
     * @param null|callable(): list<array<string, mixed>> $discover
     */
    public function __construct(
        private readonly Database $db,
        private readonly mixed $discover = null,
    ) {}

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
        $found = $this->discover();
        $stored = self::merge($this->read(), $input, null, $found);
        (new SystemSettingsRepository($this->db))->setJson(self::KEY, $stored, $userId);
        $view = self::present($stored, $found, null, true);
        $sync = OpenCodeConfigSync::apply($view);
        $view['config_notice'] = $sync['notice'];
        $view['config_synced'] = $sync['synced'];

        return $view;
    }

    /**
     * @return array<string, mixed>
     */
    public function view(): array
    {
        $view = self::present($this->read(), $this->discover(), null, true);
        $sync = OpenCodeConfigSync::status();
        $view['config_notice'] = $sync['notice'];
        $view['config_synced'] = $sync['synced'];

        return $view;
    }

    public function serverPassword(): string
    {
        return (string) ($this->read()['password'] ?? '');
    }

    /**
     * What a job needs. The password is for the process environment only.
     *
     * @return array{binary: string, model: string, port: int, concurrency: int, password: string, repos: list<array{name: string, path: string}>, backend: string, claude_model: string, grok_model: string, claude_binary: string, grok_binary: string, anthropic_api_key: string, xai_api_key: string}
     */
    public function runtime(): array
    {
        $stored = $this->read();
        $view = self::present($stored, $this->discover(), null, true);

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
            'model_code'        => $view['model_code'],
            'model_review'      => $view['model_review'],
            'model_preflight'   => $view['model_preflight'],
            'model_quick'       => $view['model_quick'],
        ];
    }

    /**
     * @param array<string, mixed> $stored
     * @param array<string, mixed> $input
     * @param null|callable(string): string $resolve
     * @param list<array<string, mixed>> $discovered
     * @return array<string, mixed>
     */
    public static function merge(array $stored, array $input, ?callable $resolve = null, array $discovered = []): array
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
        $modelCode = self::optionalModel('opencode', 'model_code', $stored, $input);
        $modelReview = self::optionalModel('opencode', 'model_review', $stored, $input);
        $modelPreflight = self::optionalModel('opencode', 'model_preflight', $stored, $input);
        $modelQuick = self::optionalModel('opencode', 'model_quick', $stored, $input);
        $smallModel = self::optionalModel('opencode', 'small_model', $stored, $input);
        $agentModels = self::modelMap('agent_models', 'agent_', OpenCodeConfigSync::ROLES, $stored, $input);
        $plugin = self::routerPlugin($stored, $input);
        $decider = self::optionalModel('opencode', 'auto_router_decider', $stored, $input);
        $fallback = self::optionalModel('opencode', 'auto_router_fallback', $stored, $input);
        $tiers = self::modelMap('auto_router_tiers', 'tier_', OpenCodeConfigSync::TIERS, $stored, $input);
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
        if ($discovered !== []) {
            $repos = self::withoutPaths($repos, self::allowlist([], $discovered, $resolve)['discovered_repos']);
        }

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
            'model_code'        => $modelCode,
            'model_review'      => $modelReview,
            'model_preflight'   => $modelPreflight,
            'model_quick'       => $modelQuick,
            'small_model'       => $smallModel,
            'agent_models'      => $agentModels,
            'auto_router_plugin' => $plugin,
            'auto_router_decider' => $decider,
            'auto_router_fallback' => $fallback,
            'auto_router_tiers' => $tiers,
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
            if (!self::nameOk($name)) {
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
     * Claude Code and Grok CLI stay collapsed until one is installed or a key is saved.
     *
     * @param array<string, mixed> $view
     */
    public static function cliWorkersOpen(array $view, bool $claudeInstalled, bool $grokInstalled): bool
    {
        if ($claudeInstalled || $grokInstalled) {
            return true;
        }

        return (string) ($view['anthropic_api_key_hint'] ?? '') !== ''
            || (string) ($view['xai_api_key_hint'] ?? '') !== '';
    }

    /**
     * Git checkouts from /repos plus the saved additional repos.
     * repos is the merged allowlist. Callers that only read name and path keep working.
     *
     * @param list<array<string, mixed>> $manual
     * @param list<array<string, mixed>> $discovered DevRepos::list() rows
     * @param null|callable(string): string $resolve
     * @return array{repos: list<array{name: string, path: string}>, discovered_repos: list<array{name: string, path: string}>, additional_repos: list<array{name: string, path: string}>}
     */
    public static function allowlist(array $manual, array $discovered, ?callable $resolve = null, bool $checkManual = false): array
    {
        $auto = self::acceptDiscovered($discovered, $resolve);
        $extra = [];
        foreach (self::publicRepos($manual) as $repo) {
            if ($checkManual) {
                try {
                    $repo['path'] = self::checkedPath($repo['path'], $resolve);
                } catch (ValidationException) {
                    continue;
                }
            }
            $extra[] = $repo;
        }
        $autoPaths = [];
        foreach ($auto as $repo) {
            $autoPaths[$repo['path']] = true;
        }
        $merged = self::combineRepos($auto, $extra);
        $additional = [];
        foreach ($merged as $repo) {
            if (!isset($autoPaths[$repo['path']])) {
                $additional[] = $repo;
            }
        }

        return [
            'repos'             => $merged,
            'discovered_repos'  => $auto,
            'additional_repos'  => $additional,
        ];
    }

    /**
     * @param array<string, mixed> $stored
     * @param list<array<string, mixed>> $discovered
     * @param null|callable(string): string $resolve
     * @return array<string, mixed>
     */
    public static function present(array $stored, array $discovered = [], ?callable $resolve = null, bool $live = false): array
    {
        $merged = $stored === [] ? self::merge([], []) : $stored;
        $port = self::DEFAULT_PORT;

        $backend = (string) ($merged['backend'] ?? 'opencode');
        if (!in_array($backend, CliWorker::BACKENDS, true)) {
            $backend = 'opencode';
        }

        $manual = self::publicRepos($merged['repos'] ?? []);
        $listed = ($live || $discovered !== [])
            ? self::allowlist($manual, $discovered, $resolve, $live)
            : [
                'repos'            => $manual,
                'discovered_repos' => [],
                'additional_repos' => $manual,
            ];

        $view = [
            'binary'                 => (string) ($merged['binary'] ?? Command::OPENCODE),
            'model'                  => (string) ($merged['model'] ?? 'ollama/lifedash-coder'),
            'port'                   => $port,
            'concurrency'            => (int) ($merged['concurrency'] ?? self::DEFAULT_CONCURRENCY),
            'access'                 => 'lan',
            'bind'                   => '0.0.0.0',
            'relay'                  => 'none',
            'cloudflare'             => false,
            'password_hint'          => SecretMask::hint((string) ($stored['password'] ?? '')),
            'repos'                  => $listed['repos'],
            'discovered_repos'       => $listed['discovered_repos'],
            'additional_repos'       => $listed['additional_repos'],
            'local_url'              => 'http://127.0.0.1:' . $port,
            'detail'                 => 'The web UI listens on 0.0.0.0 port ' . $port . ' with basic auth. Reach it on the LAN at that port. Coding jobs still attach to 127.0.0.1. OpenTunnel and Cloudflare are not used.',
            'backend'                => $backend,
            'claude_model'           => (string) ($merged['claude_model'] ?? ''),
            'grok_model'             => (string) ($merged['grok_model'] ?? ''),
            'claude_binary'          => (string) ($merged['claude_binary'] ?? ''),
            'grok_binary'            => (string) ($merged['grok_binary'] ?? ''),
            'anthropic_api_key_hint' => SecretMask::hint((string) ($stored['anthropic_api_key'] ?? '')),
            'xai_api_key_hint'       => SecretMask::hint((string) ($stored['xai_api_key'] ?? '')),
            'model_code'             => (string) ($merged['model_code'] ?? ''),
            'model_review'           => (string) ($merged['model_review'] ?? ''),
            'model_preflight'        => (string) ($merged['model_preflight'] ?? ''),
            'model_quick'            => (string) ($merged['model_quick'] ?? ''),
            'small_model'            => (string) ($merged['small_model'] ?? ''),
            'agent_models'           => self::filledMap($merged['agent_models'] ?? [], OpenCodeConfigSync::ROLES),
            'auto_router_plugin'     => (string) ($merged['auto_router_plugin'] ?? 'none'),
            'auto_router_decider'    => (string) ($merged['auto_router_decider'] ?? ''),
            'auto_router_fallback'   => (string) ($merged['auto_router_fallback'] ?? ''),
            'auto_router_tiers'      => self::filledMap($merged['auto_router_tiers'] ?? [], OpenCodeConfigSync::TIERS),
            'router_model'           => OpenCodeConfigSync::virtualModel((string) ($merged['auto_router_plugin'] ?? 'none')),
        ];
        $view['routing_preview'] = OpenCodeConfigSync::preview($view);

        return $view;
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

    /**
     * @return list<array<string, mixed>>
     */
    private function discover(): array
    {
        try {
            if ($this->discover !== null) {
                $rows = ($this->discover)();

                return is_array($rows) ? array_values(array_filter($rows, 'is_array')) : [];
            }
            $settings = new GitHubSettings($this->db);
            $listed = (new DevRepos($settings->root(), $settings, new GitProcess()))->list();
        } catch (\Throwable) {
            return [];
        }
        $rows = [];
        foreach ($listed['repos'] ?? [] as $row) {
            if (is_array($row)) {
                $rows[] = $row;
            }
        }

        return $rows;
    }

    private static function nameOk(string $name): bool
    {
        return preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$/', $name) === 1;
    }

    /**
     * @param list<array{name: string, path: string}> $repos
     * @param list<array{name: string, path: string}> $discovered
     * @return list<array{name: string, path: string}>
     */
    private static function withoutPaths(array $repos, array $discovered): array
    {
        $paths = [];
        foreach ($discovered as $repo) {
            $paths[$repo['path']] = true;
        }
        if ($paths === []) {
            return $repos;
        }
        $out = [];
        foreach ($repos as $repo) {
            if (!isset($paths[$repo['path']])) {
                $out[] = $repo;
            }
        }

        return $out;
    }

    /**
     * @param list<array<string, mixed>> $discovered
     * @param null|callable(string): string $resolve
     * @return list<array{name: string, path: string}>
     */
    private static function acceptDiscovered(array $discovered, ?callable $resolve): array
    {
        $out = [];
        $seenName = [];
        $seenPath = [];
        foreach ($discovered as $row) {
            if (!is_array($row)) {
                continue;
            }
            $name = trim((string) ($row['name'] ?? ''));
            $path = (string) ($row['path'] ?? '');
            if (!self::nameOk($name) || $path === '') {
                continue;
            }
            try {
                $checked = self::checkedPath($path, $resolve);
            } catch (ValidationException) {
                continue;
            }
            if (isset($seenName[$name]) || isset($seenPath[$checked])) {
                continue;
            }
            $seenName[$name] = true;
            $seenPath[$checked] = true;
            $out[] = ['name' => $name, 'path' => $checked];
        }
        usort($out, static fn (array $a, array $b): int => strcmp($a['name'], $b['name']));

        return $out;
    }

    /**
     * @param list<array{name: string, path: string}> $auto
     * @param list<array{name: string, path: string}> $manual
     * @return list<array{name: string, path: string}>
     */
    private static function combineRepos(array $auto, array $manual): array
    {
        $out = [];
        $usedName = [];
        $usedPath = [];
        foreach ($auto as $repo) {
            $out[] = $repo;
            $usedName[$repo['name']] = $repo['path'];
            $usedPath[$repo['path']] = $repo['name'];
        }
        foreach ($manual as $repo) {
            $path = $repo['path'];
            if (isset($usedPath[$path])) {
                continue;
            }
            $name = $repo['name'];
            if (isset($usedName[$name])) {
                $name = self::uniqueName($name, $usedName);
                if ($name === null) {
                    continue;
                }
            }
            $row = ['name' => $name, 'path' => $path];
            $out[] = $row;
            $usedName[$name] = $path;
            $usedPath[$path] = $name;
        }
        usort($out, static fn (array $a, array $b): int => strcmp($a['name'], $b['name']));

        return $out;
    }

    /**
     * @param array<string, string> $used
     */
    private static function uniqueName(string $name, array $used): ?string
    {
        for ($n = 2; $n < 100; $n++) {
            $candidate = $name . '-' . $n;
            if (strlen($candidate) > 64 || !self::nameOk($candidate)) {
                return null;
            }
            if (!isset($used[$candidate])) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $stored
     * @param array<string, mixed> $input
     */
    private static function routerPlugin(array $stored, array $input): string
    {
        $plugin = array_key_exists('auto_router_plugin', $input)
            ? trim((string) $input['auto_router_plugin'])
            : (string) ($stored['auto_router_plugin'] ?? 'none');
        if ($plugin === '') {
            $plugin = 'none';
        }
        if (!in_array($plugin, ['none', 'opencode-auto-model', 'opencode-auto-router'], true)) {
            throw ValidationException::withFields([
                'auto_router_plugin' => 'Choose none, opencode-auto-model, or opencode-auto-router.',
            ]);
        }

        return $plugin;
    }

    /**
     * @param list<string> $keys
     * @param array<string, mixed> $stored
     * @param array<string, mixed> $input
     * @return array<string, string>
     */
    private static function modelMap(string $group, string $prefix, array $keys, array $stored, array $input): array
    {
        $nested = $input[$group] ?? null;
        if ($nested !== null && !is_array($nested)) {
            throw ValidationException::withFields([$group => 'That value must be a map of model ids.']);
        }
        if (is_array($nested)) {
            foreach (array_keys($nested) as $key) {
                if (!in_array((string) $key, $keys, true)) {
                    throw ValidationException::withFields([$group => 'That model slot is not recognized.']);
                }
            }
        }
        $current = is_array($stored[$group] ?? null) ? $stored[$group] : [];
        $out = [];
        foreach ($keys as $key) {
            $flat = $prefix . $key;
            if (array_key_exists($flat, $input)) {
                $model = trim((string) $input[$flat]);
            } elseif (is_array($nested) && array_key_exists($key, $nested)) {
                $model = trim((string) $nested[$key]);
            } else {
                $model = trim((string) ($current[$key] ?? ''));
            }
            if ($model === '') {
                continue;
            }
            self::rejectRemote($model, $flat);
            if (!CliWorker::modelOk('opencode', $model)) {
                throw ValidationException::withFields([$flat => 'That model name is not allowed.']);
            }
            $out[$key] = $model;
        }

        return $out;
    }

    /**
     * @param list<string> $keys
     * @return array<string, string>
     */
    private static function filledMap(mixed $stored, array $keys): array
    {
        $current = is_array($stored) ? $stored : [];
        $out = [];
        foreach ($keys as $key) {
            $out[$key] = trim((string) ($current[$key] ?? ''));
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
