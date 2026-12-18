<?php

declare(strict_types=1);

namespace Dashboard\Mcp;

use Dashboard\DB\Database;
use Dashboard\Settings\SystemSettingsRepository;
use Dashboard\Support\ValidationException;

/**
 * Allowlisted directories for the MCP filesystem.
 * The list is encrypted JSON under system_settings, like the OpenCode repos.
 */
final class FilesystemSettings
{
    public const KEY = 'mcp_filesystem';

    public const MAX_ROOTS = 20;

    /** A root has to live under one of these. The app tree and runtime dirs are not included. */
    public const PREFIXES = ['/srv/dev/', '/var/lib/lifedash/repos/'];

    public function __construct(private readonly Database $db) {}

    /**
     * @param array<string, mixed> $input
     * @param list<string>|null $prefixes
     * @param null|callable(string): array{link: bool, dir: bool, real: string|false} $probe
     * @return array<string, mixed>
     */
    public function save(array $input, int $userId, ?array $prefixes = null, ?callable $probe = null): array
    {
        if (!array_key_exists('roots', $input)) {
            throw ValidationException::withFields(['roots' => 'Include the directory list.']);
        }
        $stored = ['roots' => self::normalizeRoots($input['roots'], $prefixes, $probe)];
        (new SystemSettingsRepository($this->db))->setJson(self::KEY, $stored, $userId);

        return self::present($stored);
    }

    /**
     * @return array{roots: list<array<string, mixed>>}
     */
    public function view(): array
    {
        return self::present($this->read());
    }

    /**
     * Adds one directory without re-checking roots that are already stored.
     *
     * @param list<string>|null $prefixes
     */
    public function includeRoot(string $name, string $path, bool $write, int $userId, ?array $prefixes = null): void
    {
        if (preg_match('/^[A-Za-z0-9._-]{1,64}$/', $name) !== 1) {
            throw ValidationException::withFields(['name' => 'Use a directory name of letters, numbers, dots, underscores, or hyphens.']);
        }
        $existing = $this->roots();
        if (count($existing) >= self::MAX_ROOTS) {
            throw ValidationException::withFields(['roots' => 'Keep the allowlist to ' . self::MAX_ROOTS . ' directories.']);
        }
        $checked = self::checkedPath($path, $prefixes ?? self::PREFIXES, self::probe(...));
        foreach ($existing as $root) {
            if ($root['name'] === $name && $root['path'] === $checked) {
                return;
            }
            if ($root['name'] === $name || $root['path'] === $checked) {
                throw ValidationException::withFields(['name' => 'That directory is already on the filesystem allowlist under a different name.']);
            }
        }
        $existing[] = [
            'name' => $name,
            'path' => $checked,
            'write' => $write,
        ];
        (new SystemSettingsRepository($this->db))->setJson(self::KEY, ['roots' => $existing], $userId);
    }

    /**
     * @return list<array{name: string, path: string, write: bool}>
     */
    public function roots(): array
    {
        $out = [];
        foreach (self::publicRoots($this->read()['roots'] ?? []) as $root) {
            $out[] = [
                'name'  => $root['name'],
                'path'  => $root['path'],
                'write' => $root['write'],
            ];
        }

        return $out;
    }

    /**
     * @param list<string>|null $prefixes
     * @param null|callable(string): array{link: bool, dir: bool, real: string|false} $probe
     * @return list<array{name: string, path: string, write: bool}>
     */
    public static function normalizeRoots(mixed $input, ?array $prefixes = null, ?callable $probe = null): array
    {
        $prefixes ??= self::PREFIXES;
        $probe ??= self::probe(...);
        $rows = self::rows($input);
        if (count($rows) > self::MAX_ROOTS) {
            throw ValidationException::withFields(['roots' => 'Keep the allowlist to ' . self::MAX_ROOTS . ' directories.']);
        }
        $out = [];
        $names = [];
        $paths = [];
        foreach ($rows as $row) {
            $name = trim((string) ($row['name'] ?? ''));
            if (preg_match('/^[A-Za-z0-9._-]{1,64}$/', $name) !== 1) {
                throw ValidationException::withFields(['roots' => 'Use a directory name of letters, numbers, dots, underscores, or hyphens.']);
            }
            if (isset($names[$name])) {
                throw ValidationException::withFields(['roots' => 'Directory names have to be unique.']);
            }
            $names[$name] = true;
            $resolved = self::checkedPath((string) ($row['path'] ?? ''), $prefixes, $probe);
            if (isset($paths[$resolved])) {
                throw ValidationException::withFields(['roots' => 'Each directory can only be listed once.']);
            }
            $paths[$resolved] = true;
            $write = $row['write'] ?? false;
            $out[] = [
                'name'  => $name,
                'path'  => $resolved,
                'write' => $write === true || $write === 1 || $write === '1',
            ];
        }

        return $out;
    }

    /**
     * @param list<string> $prefixes
     * @param callable(string): array{link: bool, dir: bool, real: string|false} $probe
     */
    public static function checkedPath(string $path, array $prefixes, callable $probe): string
    {
        // trim() strips NUL, so the byte has to be refused before that.
        if (str_contains($path, "\0")) {
            throw ValidationException::withFields(['path' => 'That directory is not under /srv/dev or /var/lib/lifedash/repos.']);
        }
        $path = rtrim(trim($path), '/');
        if (!self::lexical($path, $prefixes) || self::gitSegment($path)) {
            throw ValidationException::withFields(['path' => 'That directory is not under /srv/dev or /var/lib/lifedash/repos.']);
        }
        $seen = $probe($path);
        if (($seen['link'] ?? false) === true) {
            throw ValidationException::withFields(['path' => 'That directory is a symlink.']);
        }
        if (($seen['dir'] ?? false) !== true) {
            throw ValidationException::withFields(['path' => 'That directory was not found.']);
        }
        $real = $seen['real'] ?? false;
        if (!is_string($real)) {
            throw ValidationException::withFields(['path' => 'That directory was not found.']);
        }
        $real = rtrim($real, '/');
        // realpath can land on a sibling such as /srv/devX, or inside .git, when the check is only a string prefix.
        if (!self::lexical($real, $prefixes) || self::gitSegment($real)) {
            throw ValidationException::withFields(['path' => 'That directory leaves the allowlist.']);
        }

        return $real;
    }

    /**
     * @param array<string, mixed> $stored
     * @return array{roots: list<array<string, mixed>>}
     */
    public static function present(array $stored): array
    {
        $roots = [];
        foreach (self::publicRoots($stored['roots'] ?? []) as $root) {
            $roots[] = $root + self::liveStatus($root['path']);
        }

        return ['roots' => $roots];
    }

    /**
     * @param list<string>|null $prefixes
     * @return array{exists: bool, readable: bool, writable: bool, open_basedir: bool}
     */
    public static function liveStatus(string $path, ?array $prefixes = null): array
    {
        $prefixes ??= self::PREFIXES;
        $path = rtrim($path, '/');
        $missing = ['exists' => false, 'readable' => false, 'writable' => false, 'open_basedir' => false];
        if ($path === '' || is_link($path) || !is_dir($path)) {
            return $missing;
        }
        $real = realpath($path);
        if (!is_string($real)) {
            return $missing;
        }
        $real = rtrim($real, '/');
        if ($real !== $path || !self::lexical($real, $prefixes)) {
            return $missing;
        }

        return [
            'exists'       => true,
            'readable'     => is_readable($real),
            'writable'     => is_writable($real),
            'open_basedir' => self::inOpenBasedir($real),
        ];
    }

    public static function inOpenBasedir(string $path): bool
    {
        $basedir = ini_get('open_basedir');
        if (!is_string($basedir) || $basedir === '') {
            return true;
        }
        $path = rtrim($path, '/');
        foreach (explode(PATH_SEPARATOR, $basedir) as $entry) {
            $entry = rtrim($entry, '/');
            if ($entry === '') {
                continue;
            }
            if ($path === $entry || str_starts_with($path, $entry . '/')) {
                return true;
            }
        }

        return false;
    }

    public static function gitSegment(string $path): bool
    {
        foreach (explode('/', str_replace('\\', '/', $path)) as $part) {
            if (strtolower($part) === '.git') {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<string> $prefixes
     */
    public static function lexical(string $path, array $prefixes): bool
    {
        if ($path === '' || strlen($path) > 300 || str_contains($path, "\0") || str_contains($path, '..') || str_contains($path, '//')) {
            return false;
        }
        if (preg_match('#^/[A-Za-z0-9._/-]+$#', $path) !== 1) {
            return false;
        }
        foreach ($prefixes as $prefix) {
            $prefix = rtrim($prefix, '/') . '/';
            if (str_starts_with($path, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, mixed>
     */
    private function read(): array
    {
        return (new SystemSettingsRepository($this->db))->getJson(self::KEY) ?? [];
    }

    /**
     * @return list<array{name: string, path: string, write: bool}>
     */
    private static function rows(mixed $input): array
    {
        if (!is_array($input)) {
            throw ValidationException::withFields(['roots' => 'Each directory needs a name and a path.']);
        }
        $rows = [];
        foreach ($input as $row) {
            if (!is_array($row)) {
                throw ValidationException::withFields(['roots' => 'Each directory needs a name and a path.']);
            }
            $name = trim((string) ($row['name'] ?? ''));
            $path = trim((string) ($row['path'] ?? ''));
            if ($name === '' && $path === '') {
                continue;
            }
            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * @return list<array{name: string, path: string, write: bool}>
     */
    private static function publicRoots(mixed $roots): array
    {
        if (!is_array($roots)) {
            return [];
        }
        $out = [];
        foreach ($roots as $root) {
            if (!is_array($root)) {
                continue;
            }
            $name = (string) ($root['name'] ?? '');
            $path = (string) ($root['path'] ?? '');
            if ($name === '' || $path === '') {
                continue;
            }
            $write = $root['write'] ?? false;
            $out[] = [
                'name'  => $name,
                'path'  => $path,
                'write' => $write === true || $write === 1 || $write === '1',
            ];
        }

        return $out;
    }

    /**
     * @return array{link: bool, dir: bool, real: string|false}
     */
    private static function probe(string $path): array
    {
        $link = is_link($path);

        return [
            'link' => $link,
            'dir'  => !$link && is_dir($path),
            'real' => $link ? false : (realpath($path) ?: false),
        ];
    }
}
