<?php

declare(strict_types=1);

namespace Dashboard\Repos;

use Dashboard\DB\Database;
use Dashboard\Settings\SecretMask;
use Dashboard\Settings\SystemSettingsRepository;
use Dashboard\Support\ValidationException;

/**
 * GitHub token and owner allowlist. The token stays in the encrypted settings row.
 */
final class GitHubSettings
{
    public const KEY = 'github_repos';

    public const DEFAULT_ROOT = '/srv/dev/sandbox';

    /** @var list<string> */
    public const DEFAULT_OWNERS = ['davidmcferrin-spec'];

    public function __construct(private readonly Database $db) {}

    public function token(): ?string
    {
        $token = $this->read()['token'] ?? null;
        if (!is_string($token) || $token === '') {
            return null;
        }

        return $token;
    }

    /**
     * @return list<string>
     */
    public function owners(): array
    {
        $owners = self::cleanOwners($this->read()['owners'] ?? null);

        return $owners === [] ? self::DEFAULT_OWNERS : $owners;
    }

    public function root(): string
    {
        $stored = $this->read()['root'] ?? null;
        if (!is_string($stored) || trim($stored) === '') {
            return self::DEFAULT_ROOT;
        }
        try {
            return self::parseRoot($stored);
        } catch (ValidationException) {
            return self::DEFAULT_ROOT;
        }
    }

    public static function parseRoot(string $root): string
    {
        $root = rtrim(trim($root), '/');
        $dot = false;
        foreach (explode('/', $root) as $segment) {
            if ($segment === '.' || $segment === '..') {
                $dot = true;
                break;
            }
        }
        if ($dot || preg_match('#^/srv/dev(?:/[A-Za-z0-9._-]{1,64})+$#', $root) !== 1 || str_contains($root, '..')) {
            throw ValidationException::withFields(['root' => 'The repo directory has to be under /srv/dev.']);
        }

        return $root;
    }

    /**
     * @return array{token_set: bool, token_hint: string, owners: list<string>, root: string}
     */
    public function view(): array
    {
        $token = $this->token();

        return [
            'token_set' => $token !== null,
            'token_hint' => SecretMask::hint($token),
            'owners' => $this->owners(),
            'root' => $this->root(),
        ];
    }

    /**
     * @param array<string, mixed> $input
     * @return array{token_set: bool, token_hint: string, owners: list<string>, root: string}
     */
    public function save(array $input, int $userId): array
    {
        $stored = $this->read();
        $clear = ($input['clear_token'] ?? false) === true || ($input['clear_token'] ?? null) === '1' || ($input['clear_token'] ?? null) === 1;
        $token = trim((string) ($input['token'] ?? ''));
        if ($token !== '') {
            self::assertToken($token);
            $stored['token'] = $token;
        } elseif ($clear) {
            unset($stored['token']);
        }
        if (array_key_exists('owners', $input)) {
            $stored['owners'] = self::parseOwners($input['owners']);
        }
        if (array_key_exists('root', $input)) {
            $root = trim((string) $input['root']);
            if ($root === '') {
                unset($stored['root']);
            } else {
                $stored['root'] = self::parseRoot($root);
            }
        }
        (new SystemSettingsRepository($this->db))->setJson(self::KEY, $stored, $userId);

        return $this->view();
    }

    public static function assertToken(string $token): void
    {
        if (strlen($token) < 8 || strlen($token) > 300 || preg_match('/[\s\x00-\x1F]/', $token) === 1 || str_contains($token, '://') || str_contains($token, '@')) {
            throw ValidationException::withFields(['token' => 'That GitHub token cannot be saved.']);
        }
    }

    /**
     * @return list<string>
     */
    public static function parseOwners(mixed $raw): array
    {
        $items = [];
        if (is_string($raw)) {
            $items = preg_split('/[\s,]+/', trim($raw)) ?: [];
        } elseif (is_array($raw)) {
            foreach ($raw as $item) {
                if (!is_string($item)) {
                    throw ValidationException::withFields(['owners' => 'Owners must be a list of GitHub usernames.']);
                }
                $items[] = $item;
            }
        } else {
            throw ValidationException::withFields(['owners' => 'Owners must be a list of GitHub usernames.']);
        }
        $owners = self::cleanOwners($items);
        if ($owners === []) {
            throw ValidationException::withFields(['owners' => 'Keep at least one GitHub owner.']);
        }
        if (count($owners) > 20) {
            throw ValidationException::withFields(['owners' => 'Keep the owner allowlist to 20 names.']);
        }

        return $owners;
    }

    /**
     * @return list<string>
     */
    private static function cleanOwners(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }
        $out = [];
        $seen = [];
        foreach ($raw as $item) {
            if (!is_string($item)) {
                continue;
            }
            $owner = trim($item);
            if ($owner === '') {
                continue;
            }
            if (preg_match('/^[A-Za-z0-9](?:[A-Za-z0-9-]{0,37}[A-Za-z0-9])?$/', $owner) !== 1) {
                throw ValidationException::withFields(['owners' => 'That GitHub owner is not allowed.']);
            }
            $key = strtolower($owner);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $out[] = $owner;
        }

        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    private function read(): array
    {
        return (new SystemSettingsRepository($this->db))->getJson(self::KEY) ?? [];
    }
}
