<?php

declare(strict_types=1);

namespace Dashboard\Home;

use Dashboard\DB\Database;
use Dashboard\Health\HealthSettings;
use Dashboard\Settings\SecretMask;
use Dashboard\Settings\SystemSettingsRepository;

/**
 * Home Assistant URL, token, timeout, call allowlist, and optional dashboard entities.
 * The token is encrypted with the other settings and is not returned to the browser.
 */
final class HomeSettings
{
    public const KEY = 'home_assistant';

    public const TIMEOUT_DEFAULT = 15;

    public function __construct(private readonly Database $db) {}

    /**
     * @param array<string, mixed> $input
     */
    public function save(array $input, int $userId): void
    {
        $stored = $this->read();
        $url = HealthSettings::url((string) ($input['base_url'] ?? ''));
        if ($url === '') {
            unset($stored['base_url']);
        } else {
            $stored['base_url'] = $url;
        }
        $secret = trim((string) ($input['api_secret'] ?? $input['token'] ?? ''));
        if ($secret !== '') {
            HealthSettings::assertSecret($secret);
            $stored['token'] = $secret;
        }
        if (array_key_exists('timeout', $input) && (string) $input['timeout'] !== '') {
            $timeout = filter_var($input['timeout'], FILTER_VALIDATE_INT);
            if ($timeout === false || $timeout < 1 || $timeout > 60) {
                throw new \InvalidArgumentException('Timeout must be 1 to 60 seconds.');
            }
            $stored['timeout'] = (string) $timeout;
        }
        if (array_key_exists('allowlist', $input)) {
            $stored['allowlist'] = implode("\n", $this->pairs((string) $input['allowlist']));
        }
        if (array_key_exists('entities', $input)) {
            $stored['entities'] = implode("\n", $this->ids((string) $input['entities']));
        }
        (new SystemSettingsRepository($this->db))->setJson(self::KEY, $stored, $userId);
    }

    /**
     * @return array{base_url: string, secret_hint: string, configured: bool, timeout: int, allowlist: string, entities: string}
     */
    public function view(): array
    {
        $stored = $this->read();

        return [
            'base_url'    => $stored['base_url'] ?? '',
            'secret_hint' => SecretMask::hint($stored['token'] ?? ''),
            'configured'  => ($stored['base_url'] ?? '') !== '' && ($stored['token'] ?? '') !== '',
            'timeout'     => $this->timeoutOf($stored),
            'allowlist'   => $stored['allowlist'] ?? '',
            'entities'    => $stored['entities'] ?? '',
        ];
    }

    /**
     * @return array{base: string, token: string, timeout: int, allow: list<string>, entities: list<string>}|null
     */
    public function connection(): ?array
    {
        $stored = $this->read();
        if (($stored['base_url'] ?? '') === '' || ($stored['token'] ?? '') === '') {
            return null;
        }

        return [
            'base'     => rtrim((string) $stored['base_url'], '/'),
            'token'    => (string) $stored['token'],
            'timeout'  => $this->timeoutOf($stored),
            'allow'    => $this->pairs($stored['allowlist'] ?? ''),
            'entities' => $this->ids($stored['entities'] ?? ''),
        ];
    }

    /** @return list<string> */
    public function allowlist(): array
    {
        return $this->pairs($this->read()['allowlist'] ?? '');
    }

    /** @return list<string> */
    public function shown(): array
    {
        return $this->ids($this->read()['entities'] ?? '');
    }

    /**
     * @return array<string, string>
     */
    private function read(): array
    {
        $raw = (new SystemSettingsRepository($this->db))->getJson(self::KEY);
        if (!is_array($raw)) {
            return [];
        }
        $out = [];
        foreach (['base_url', 'token', 'timeout', 'allowlist', 'entities'] as $key) {
            if (isset($raw[$key]) && is_string($raw[$key]) && $raw[$key] !== '') {
                $out[$key] = $raw[$key];
            } elseif (isset($raw[$key]) && is_int($raw[$key])) {
                $out[$key] = (string) $raw[$key];
            }
        }

        return $out;
    }

    /** @param array<string, string> $stored */
    private function timeoutOf(array $stored): int
    {
        $timeout = isset($stored['timeout']) ? (int) $stored['timeout'] : self::TIMEOUT_DEFAULT;

        return $timeout >= 1 && $timeout <= 60 ? $timeout : self::TIMEOUT_DEFAULT;
    }

    /** @return list<string> */
    private function pairs(string $text): array
    {
        $out = [];
        foreach (preg_split('/[\s,]+/', $text) ?: [] as $one) {
            $one = strtolower(trim($one));
            if ($one !== '' && preg_match('/^[a-z0-9_]+\.[a-z0-9_]+$/', $one) === 1) {
                $out[$one] = $one;
            }
        }

        return array_values($out);
    }

    /** @return list<string> */
    private function ids(string $text): array
    {
        $out = [];
        foreach (preg_split('/[\s,]+/', $text) ?: [] as $one) {
            $one = strtolower(trim($one));
            if ($one !== '' && preg_match('/^[a-z0-9_]+\.[a-z0-9_]+$/', $one) === 1) {
                $out[$one] = $one;
            }
        }

        return array_values($out);
    }
}
