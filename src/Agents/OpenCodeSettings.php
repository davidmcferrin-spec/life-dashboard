<?php

declare(strict_types=1);

namespace Dashboard\Agents;

use Dashboard\DB\Database;
use Dashboard\Settings\SecretMask;
use Dashboard\Settings\SystemSettingsRepository;
use Dashboard\Support\ValidationException;

/**
 * OpenCode binary, model, local port, and web password.
 * The password stays in the encrypted settings row. The web UI is loopback only.
 */
final class OpenCodeSettings
{
    public const KEY = 'opencode';

    public const DEFAULT_PORT = 4096;

    public const DEFAULT_CONCURRENCY = 1;

    public const MAX_CONCURRENCY = 4;

    public function __construct(private readonly Database $db) {}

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
     * @return array{binary: string, model: string, port: int, concurrency: int, password: string}
     */
    public function runtime(): array
    {
        $stored = $this->read();
        $view = self::present($stored);

        return [
            'binary'      => $view['binary'],
            'model'       => $view['model'],
            'port'        => $view['port'],
            'concurrency' => $view['concurrency'],
            'password'    => (string) ($stored['password'] ?? ''),
        ];
    }

    /**
     * @param array<string, mixed> $stored
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public static function merge(array $stored, array $input): array
    {
        foreach (['hostname', 'bind', 'public_url', 'tunnel', 'cloudflare', 'opentunnel'] as $blocked) {
            if (array_key_exists($blocked, $input)) {
                throw ValidationException::withFields([
                    $blocked => 'OpenCode stays on 127.0.0.1. OpenTunnel and Cloudflare are not used.',
                ]);
            }
        }
        if (array_key_exists('access', $input) && (string) $input['access'] !== 'local') {
            throw ValidationException::withFields([
                'access' => 'OpenCode stays on 127.0.0.1. OpenTunnel and Cloudflare are not used.',
            ]);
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
        if (preg_match('/^ollama\/[A-Za-z0-9][A-Za-z0-9._:-]{0,64}$/', $model) !== 1) {
            throw ValidationException::withFields(['model' => 'Use an ollama/ model name.']);
        }
        $port = array_key_exists('port', $input) ? $input['port'] : ($stored['port'] ?? self::DEFAULT_PORT);
        if (is_string($port) && preg_match('/^\d+$/', $port) === 1) {
            $port = (int) $port;
        }
        if (!is_int($port) || $port < 1024 || $port > 65535) {
            throw ValidationException::withFields(['port' => 'Use a port from 1024 to 65535.']);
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
        $password = array_key_exists('password', $input) ? (string) $input['password'] : '';
        if (trim($password) === '') {
            $password = (string) ($stored['password'] ?? '');
        } else {
            $password = trim($password);
            if (strlen($password) < 8 || strlen($password) > 200 || preg_match('/[\r\n\0]/', $password) === 1) {
                throw ValidationException::withFields(['password' => 'Use a password of 8 to 200 characters on one line.']);
            }
            self::rejectRemote($password, 'password');
        }

        return [
            'binary'      => $binary,
            'model'       => $model,
            'port'        => $port,
            'concurrency' => $cap,
            'password'    => $password,
            'access'      => 'local',
            'bind'        => '127.0.0.1',
        ];
    }

    /**
     * @param array<string, mixed> $stored
     * @return array<string, mixed>
     */
    public static function present(array $stored): array
    {
        $merged = $stored === [] ? self::merge([], []) : $stored;
        $port = (int) ($merged['port'] ?? self::DEFAULT_PORT);

        return [
            'binary'        => (string) ($merged['binary'] ?? Command::OPENCODE),
            'model'         => (string) ($merged['model'] ?? 'ollama/lifedash-coder'),
            'port'          => $port,
            'concurrency'   => (int) ($merged['concurrency'] ?? self::DEFAULT_CONCURRENCY),
            'access'        => 'local',
            'bind'          => '127.0.0.1',
            'relay'         => 'none',
            'cloudflare'    => false,
            'password_hint' => SecretMask::hint((string) ($stored['password'] ?? '')),
            'local_url'     => 'http://127.0.0.1:' . $port,
            'detail'        => 'The web UI listens on 127.0.0.1 only. Reach it on the LAN or through UniFi Teleport with ssh -L. OpenTunnel and Cloudflare are not used.',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function read(): array
    {
        return (new SystemSettingsRepository($this->db))->getJson(self::KEY) ?? [];
    }

    private static function rejectRemote(string $value, string $field): void
    {
        $lower = strtolower($value);
        foreach (['0.0.0.0', 'opentunnel', 'trycloudflare', 'cloudflare', 'ngrok', '[::]'] as $bad) {
            if (str_contains($lower, $bad)) {
                throw ValidationException::withFields([
                    $field => 'OpenCode stays on 127.0.0.1. OpenTunnel and Cloudflare are not used.',
                ]);
            }
        }
    }
}
