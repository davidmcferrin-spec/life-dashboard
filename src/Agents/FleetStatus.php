<?php

declare(strict_types=1);

namespace Dashboard\Agents;

use Dashboard\Ollama\OllamaClient;
use Dashboard\Support\ValidationException;

/**
 * OpenCode, Ollama, and Hermes on one card. Nothing here starts a job.
 */
final class FleetStatus
{
    /**
     * @param array<string, mixed> $config OpenCodeSettings::present
     * @param null|callable(int): list<array{id: string, title: string}> $sessions
     * @param null|callable(): array{reachable: bool, models: list<string>, detail: string} $ollama
     * @param null|callable(int): array{reachable: bool, detail: string} $server
     * @param null|callable(): ?string $version
     */
    public function __construct(
        private readonly LocalAgents $agents,
        private readonly array $config,
        private readonly AgentLedger $ledger,
        private readonly mixed $sessions = null,
        private readonly mixed $ollama = null,
        private readonly mixed $server = null,
        private readonly mixed $version = null,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function snapshot(int $userId): array
    {
        $binary = (string) ($this->config['binary'] ?? Command::OPENCODE);
        $port = OpenCodeSettings::DEFAULT_PORT;
        $installed = is_file($binary) && is_executable($binary);
        $server = $this->server !== null
            ? ($this->server)($port)
            : self::probe($port);
        $version = $this->version !== null ? ($this->version)() : $this->reportedVersion($binary, $installed);
        $hermes = $this->agents->hermesStatus();
        $sessions = $this->sessionList($userId);
        $running = $this->ledger->countRunning();
        $ollama = $this->ollama !== null ? ($this->ollama)() : $this->ollamaLive();
        $providers = CliWorker::providers($binary, $installed, $ollama['models'] ?? []);
        $workers = CliWorker::status($this->config);

        return [
            'opencode' => [
                'installed'  => $installed,
                'binary'     => $binary,
                'version'    => is_string($version) && $version !== '' ? $version : null,
                'model'      => (string) ($this->config['model'] ?? 'ollama/lifedash-coder'),
                'server'     => [
                    'host'      => '127.0.0.1',
                    'port'      => $port,
                    'reachable' => (bool) ($server['reachable'] ?? false),
                    'url'       => 'http://127.0.0.1:' . $port,
                    'detail'    => (string) ($server['detail'] ?? ''),
                ],
                'access'     => 'lan',
                'relay'      => 'none',
                'cloudflare' => false,
                'detail'     => (string) ($this->config['detail'] ?? OpenCodeSettings::present([])['detail']),
                'repos'      => is_array($this->config['repos'] ?? null) ? $this->config['repos'] : [],
                'providers'  => $providers,
                'backend'    => (string) ($this->config['backend'] ?? 'opencode'),
                'model_code' => (string) ($this->config['model_code'] ?? ''),
                'model_review' => (string) ($this->config['model_review'] ?? ''),
                'model_preflight' => (string) ($this->config['model_preflight'] ?? ''),
                'model_quick' => (string) ($this->config['model_quick'] ?? ''),
                'router_model' => (string) ($this->config['router_model'] ?? ''),
            ],
            'claude' => $workers['claude'],
            'grok' => $workers['grok'],
            'ollama' => [
                'reachable' => (bool) ($ollama['reachable'] ?? false),
                'models'    => array_values(array_filter(
                    $ollama['models'] ?? [],
                    static fn (mixed $name): bool => is_string($name) && $name !== ''
                )),
                'detail'    => (string) ($ollama['detail'] ?? ''),
            ],
            'hermes' => [
                'installed' => (bool) ($hermes['installed'] ?? false),
                'version'   => $hermes['version'] ?? null,
                'model'     => (string) ($hermes['model'] ?? 'lifedash-coder'),
                'gateway'   => $hermes['gateway'] ?? ['host' => '127.0.0.1', 'port' => 8642, 'reachable' => false],
                'sessions'  => $sessions,
            ],
            'concurrency' => [
                'limit'   => (int) ($this->config['concurrency'] ?? OpenCodeSettings::DEFAULT_CONCURRENCY),
                'running' => $running,
            ],
            'access' => [
                'web'        => 'lan',
                // The serve unit listens on every interface. Probes still use 127.0.0.1.
                'bind'       => '0.0.0.0',
                'relay'      => 'none',
                'cloudflare' => false,
                'detail'     => 'OpenCode\'s web UI listens on 0.0.0.0 port ' . $port . ' with basic auth. Reach it on the LAN at that port. OpenTunnel and Cloudflare are not used.',
            ],
        ];
    }

    /**
     * @return list<array{id: string, title: string}>
     */
    private function sessionList(int $userId): array
    {
        try {
            if ($this->sessions !== null) {
                $rows = ($this->sessions)($userId);
            } else {
                $rows = $this->agents->hermesSessions($userId)['sessions'];
            }
        } catch (ValidationException) {
            return [];
        }
        if (!is_array($rows)) {
            return [];
        }
        $out = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $id = (string) ($row['id'] ?? '');
            if ($id === '') {
                continue;
            }
            $out[] = ['id' => $id, 'title' => (string) ($row['title'] ?? '')];
        }

        return $out;
    }

    private function reportedVersion(string $binary, bool $installed): ?string
    {
        if (!$installed) {
            return null;
        }
        $ran = (new Command())->run($binary, ['--version'], 5, $binary);
        if ($ran['code'] !== 0) {
            return null;
        }
        $line = trim(strtok($ran['out'], "\r\n") ?: '');
        if ($line === '' || strlen($line) > 120) {
            return null;
        }

        return $line;
    }

    /**
     * @return array{reachable: bool, models: list<string>, detail: string}
     */
    private function ollamaLive(): array
    {
        $models = (new OllamaClient())->models('http://127.0.0.1:11434');
        if ($models === null) {
            return [
                'reachable' => false,
                'models'    => [],
                'detail'    => 'Ollama did not answer on 127.0.0.1:11434.',
            ];
        }
        $names = [];
        foreach ($models as $row) {
            $names[] = $row['name'];
        }

        return [
            'reachable' => true,
            'models'    => $names,
            'detail'    => count($names) . ' models on 127.0.0.1:11434.',
        ];
    }

    /**
     * @return array{reachable: bool, detail: string}
     */
    private static function probe(int $port): array
    {
        $errno = 0;
        $err = '';
        $sock = @fsockopen('127.0.0.1', $port, $errno, $err, 0.3);
        if (is_resource($sock)) {
            fclose($sock);

            return [
                'reachable' => true,
                'detail'    => 'OpenCode is answering on 127.0.0.1:' . $port . '.',
            ];
        }

        return [
            'reachable' => false,
            'detail'    => 'OpenCode is not answering on 127.0.0.1:' . $port . '.',
        ];
    }
}
