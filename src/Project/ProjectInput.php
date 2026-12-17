<?php

declare(strict_types=1);

namespace Dashboard\Project;

use Dashboard\Support\ValidationException;

/** Field rules for a project hub and the pointers it stores. */
final class ProjectInput
{
    public const KINDS = ['github', 'vault', 'dropbox', 'link', 'snippet'];

    public static function name(mixed $raw): string
    {
        $name = self::line($raw, 'name', 120, true);
        if ($name === null || $name === '') {
            throw ValidationException::withFields(['name' => 'Name is required.']);
        }

        return $name;
    }

    public static function summary(mixed $raw): ?string
    {
        if ($raw === null) {
            return null;
        }
        $text = trim((string) $raw);
        if ($text === '') {
            return null;
        }
        if (mb_strlen($text) > 4000) {
            throw ValidationException::withFields(['summary' => 'Summary must be 4000 characters or less.']);
        }

        return $text;
    }

    public static function slug(string $name): string
    {
        $slug = strtolower($name);
        $slug = preg_replace('/[^a-z0-9]+/', '-', $slug) ?? '';
        $slug = trim($slug, '-');
        if ($slug === '') {
            $slug = 'project';
        }

        return mb_substr($slug, 0, 72);
    }

    public static function kind(mixed $raw): string
    {
        $kind = strtolower(trim((string) $raw));
        if (!in_array($kind, self::KINDS, true)) {
            throw ValidationException::withFields(['kind' => 'Kind must be github, vault, dropbox, link, or snippet.']);
        }

        return $kind;
    }

    public static function label(mixed $raw, bool $required): ?string
    {
        return self::line($raw, 'label', 200, $required);
    }

    public static function github(mixed $raw): string
    {
        $text = trim((string) $raw);
        if ($text !== '' && preg_match('#^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$#', $text) === 1) {
            $text = 'https://github.com/' . $text;
        }
        $parts = self::https($text, 'target');
        $host = strtolower((string) ($parts['host'] ?? ''));
        if ($host !== 'github.com' && $host !== 'www.github.com') {
            throw ValidationException::withFields(['target' => 'GitHub link must be a github.com repository URL.']);
        }
        $path = (string) ($parts['path'] ?? '');
        if (preg_match('#^/[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+#', $path) !== 1) {
            throw ValidationException::withFields(['target' => 'GitHub link must include an owner and a repository.']);
        }
        self::rejectSecrets($text);

        return $text;
    }

    public static function dropboxPath(mixed $raw): string
    {
        $path = trim((string) $raw);
        if ($path === '' || strlen($path) > 500) {
            throw ValidationException::withFields(['target' => 'Dropbox path must be 500 characters or less.']);
        }
        if (!str_starts_with($path, '/') || str_contains($path, '..') || str_contains($path, '\\') || str_contains($path, "\0")) {
            throw ValidationException::withFields(['target' => 'Dropbox path must start with / and stay inside that tree.']);
        }
        if (preg_match('#^[a-z][a-z0-9+.-]*://#i', $path) === 1) {
            throw ValidationException::withFields(['target' => 'Dropbox path is a folder path, not a URL.']);
        }

        return $path;
    }

    public static function url(mixed $raw): string
    {
        $text = trim((string) $raw);
        self::https($text, 'target');
        self::rejectSecrets($text);
        if (strlen($text) > 500) {
            throw ValidationException::withFields(['target' => 'Link must be 500 characters or less.']);
        }

        return $text;
    }

    public static function snippet(mixed $raw): string
    {
        $text = trim((string) $raw);
        if ($text === '') {
            throw ValidationException::withFields(['target' => 'Snippet text is required.']);
        }
        if (mb_strlen($text) > 4000) {
            throw ValidationException::withFields(['target' => 'Snippet must be 4000 characters or less.']);
        }

        return $text;
    }

    public static function pageRef(mixed $raw): ?int
    {
        if ($raw === null || $raw === '') {
            return null;
        }
        if (is_int($raw) && $raw > 0) {
            return $raw;
        }
        if (is_string($raw) && preg_match('/^\d+$/', $raw) === 1 && (int) $raw > 0) {
            return (int) $raw;
        }
        throw ValidationException::withFields(['ref_id' => 'Vault page id must be a positive number.']);
    }

    public static function confirm(mixed $raw): bool
    {
        return $raw === true || $raw === 1 || $raw === '1' || $raw === 'true';
    }

    /**
     * @return array{scheme: string, host: string, path: string}
     */
    private static function https(string $text, string $field): array
    {
        if ($text === '' || strlen($text) > 500) {
            throw ValidationException::withFields([$field => 'URL is required.']);
        }
        $parts = parse_url($text);
        if (!is_array($parts)) {
            throw ValidationException::withFields([$field => 'URL is not valid.']);
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if ($scheme !== 'https' && $scheme !== 'http') {
            throw ValidationException::withFields([$field => 'URL must start with http:// or https://.']);
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            throw ValidationException::withFields([$field => 'URL must not include a username or password.']);
        }
        $host = (string) ($parts['host'] ?? '');
        if ($host === '') {
            throw ValidationException::withFields([$field => 'URL is not valid.']);
        }

        return [
            'scheme' => $scheme,
            'host'   => $host,
            'path'   => (string) ($parts['path'] ?? ''),
        ];
    }

    private static function rejectSecrets(string $text): void
    {
        $query = (string) (parse_url($text, PHP_URL_QUERY) ?? '');
        if ($query !== '' && preg_match('/(^|&)(access_token|token|password|secret)=/i', $query) === 1) {
            throw ValidationException::withFields(['target' => 'URL must not carry a token or password.']);
        }
    }

    private static function line(mixed $raw, string $field, int $limit, bool $required): ?string
    {
        if ($raw === null || (is_string($raw) && trim($raw) === '')) {
            if ($required) {
                throw ValidationException::withFields([$field => ucfirst($field) . ' is required.']);
            }

            return null;
        }
        if (!is_string($raw) && !is_int($raw)) {
            throw ValidationException::withFields([$field => ucfirst($field) . ' must be text.']);
        }
        $text = trim((string) $raw);
        if (preg_match('/[\x00-\x1F]/', $text) === 1) {
            throw ValidationException::withFields([$field => ucfirst($field) . ' must be one line.']);
        }
        if (mb_strlen($text) > $limit) {
            throw ValidationException::withFields([$field => ucfirst($field) . " must be {$limit} characters or less."]);
        }

        return $text;
    }
}
