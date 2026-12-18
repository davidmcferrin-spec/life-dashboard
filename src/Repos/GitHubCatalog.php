<?php

declare(strict_types=1);

namespace Dashboard\Repos;

use Dashboard\Support\ValidationException;

/**
 * Lists GitHub repositories the saved token can see, limited to the owner allowlist.
 * The token is sent only as an Authorization header and is never returned.
 */
final class GitHubCatalog
{
    public const MAX_PAGES = 10;

    public const PER_PAGE = 100;

    public const SETTINGS_PATH = '/settings/agents#github-repos';

    private const USER_AGENT = 'lifedash';

    /** @var null|\Closure(string, string): mixed */
    private readonly ?\Closure $http;

    /**
     * @param null|\Closure(string, string): mixed $http
     */
    public function __construct(
        private readonly GitHubSettings $settings,
        private readonly string $base,
        ?\Closure $http = null,
    ) {
        $this->http = $http;
    }

    /**
     * @return array<string, mixed>
     */
    public function list(string $query): array
    {
        $query = trim($query);
        if (strlen($query) > 200 || str_contains($query, "\0")) {
            throw ValidationException::withFields(['q' => 'Search must be 200 characters or fewer.']);
        }
        $root = $this->settings->root();
        $owners = $this->settings->owners();
        $token = $this->settings->token();
        if ($token === null || $token === '') {
            return [
                'configured' => false,
                'settings_path' => self::SETTINGS_PATH,
                'owners' => $owners,
                'root' => $root,
                'error' => 'Save a GitHub token under Settings, AI connections.',
                'q' => $query,
                'repos' => [],
            ];
        }

        $allowed = [];
        foreach ($owners as $owner) {
            $allowed[strtolower($owner)] = true;
        }
        $clones = $this->localClones();
        $rows = [];
        $page = 1;
        $url = $this->firstUrl();
        while ($url !== null && $page <= self::MAX_PAGES) {
            $result = $this->request($url, $token);
            if ($result['error'] !== null || $result['status'] !== 200) {
                throw ValidationException::withFields([
                    'github' => $this->failure($result['status'], $result['headers'], $result['error'], $token),
                ]);
            }
            $decoded = json_decode($result['body'], true);
            if (!is_array($decoded) || array_is_list($decoded) === false) {
                throw ValidationException::withFields(['github' => 'GitHub could not list repositories.']);
            }
            foreach ($decoded as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $item = $this->row($row, $allowed, $clones);
                if ($item !== null) {
                    $rows[] = $item;
                }
            }
            $next = $this->nextUrl($result['headers'], $page);
            if ($next === null) {
                break;
            }
            $page++;
            $url = $next;
        }

        if ($query !== '') {
            $needle = strtolower($query);
            $rows = array_values(array_filter($rows, static function (array $row) use ($needle): bool {
                $hay = strtolower($row['full_name'] . ' ' . (string) ($row['description'] ?? ''));

                return str_contains($hay, $needle);
            }));
        }
        if (count($rows) > 500) {
            $rows = array_slice($rows, 0, 500);
        }

        return [
            'configured' => true,
            'settings_path' => self::SETTINGS_PATH,
            'owners' => $owners,
            'root' => $root,
            'error' => null,
            'q' => $query,
            'repos' => $rows,
        ];
    }

    /**
     * @param array<string, true> $allowed
     * @param array{remote: array<string, string>, name: array<string, string>} $clones
     * @return array<string, mixed>|null
     */
    private function row(array $row, array $allowed, array $clones): ?array
    {
        $owner = '';
        if (isset($row['owner']) && is_array($row['owner']) && is_string($row['owner']['login'] ?? null)) {
            $owner = $row['owner']['login'];
        }
        $name = is_string($row['name'] ?? null) ? $row['name'] : '';
        if (preg_match('/^[A-Za-z0-9](?:[A-Za-z0-9-]{0,37}[A-Za-z0-9])?$/', $owner) !== 1) {
            return null;
        }
        if (preg_match('/^[A-Za-z0-9._-]{1,100}$/', $name) !== 1) {
            return null;
        }
        if (!isset($allowed[strtolower($owner)])) {
            return null;
        }
        $private = ($row['private'] ?? false) === true;
        $visibility = is_string($row['visibility'] ?? null) ? strtolower($row['visibility']) : ($private ? 'private' : 'public');
        if (!in_array($visibility, ['public', 'private', 'internal'], true)) {
            $visibility = $private ? 'private' : 'public';
        }
        $branch = is_string($row['default_branch'] ?? null) ? $row['default_branch'] : '';
        if (preg_match('#^[A-Za-z0-9._/-]{1,200}$#', $branch) !== 1 || str_contains($branch, '..') || str_starts_with($branch, '-')) {
            $branch = '';
        }
        $updated = is_string($row['updated_at'] ?? null) ? $row['updated_at'] : '';
        if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:Z|[+-]\d{2}:\d{2})$/', $updated) !== 1) {
            $updated = '';
        }
        $slug = strtolower($owner) . '/' . strtolower($name);
        $directory = $clones['remote'][$slug] ?? null;
        if ($directory === null) {
            $fallback = $clones['name'][strtolower($name)] ?? '';
            $directory = $fallback !== '' ? $fallback : null;
        }
        $html = 'https://github.com/' . $owner . '/' . $name;

        return [
            'owner' => $owner,
            'name' => $name,
            'full_name' => $owner . '/' . $name,
            'description' => $this->description($row['description'] ?? null),
            'private' => $visibility !== 'public',
            'visibility' => $visibility,
            'default_branch' => $branch !== '' ? $branch : null,
            'updated_at' => $updated !== '' ? $updated : null,
            'html_url' => $html,
            'cloned' => $directory !== null,
            'directory' => $directory,
        ];
    }

    private function description(mixed $value): ?string
    {
        if (!is_string($value) || $value === '') {
            return null;
        }
        $text = preg_replace('/[\x00-\x1F\x7F]/', ' ', $value) ?? '';
        $text = trim($text);
        if ($text === '') {
            return null;
        }
        if (strlen($text) > 400) {
            $text = substr($text, 0, 400);
        }

        return $text;
    }

    /**
     * @return array{remote: array<string, string>, name: array<string, string>}
     */
    private function localClones(): array
    {
        $remote = [];
        $byName = [];
        $base = $this->readableBase();
        if ($base === null) {
            return ['remote' => $remote, 'name' => $byName];
        }
        $names = scandir($base);
        if (!is_array($names)) {
            return ['remote' => $remote, 'name' => $byName];
        }
        foreach ($names as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            try {
                DevRepos::dirName($name);
            } catch (ValidationException) {
                continue;
            }
            $path = $base . '/' . $name;
            if (is_link($path) || !is_dir($path)) {
                continue;
            }
            $real = realpath($path);
            if (!is_string($real) || $real !== $path) {
                continue;
            }
            $git = $path . '/.git';
            if (is_link($git) || !is_dir($git)) {
                continue;
            }
            $slug = $this->originSlug($path . '/.git/config');
            if ($slug === null) {
                $key = strtolower($name);
                $byName[$key] = isset($byName[$key]) ? '' : $name;
                continue;
            }
            $repoPart = substr($slug, (int) strpos($slug, '/') + 1);
            if (!isset($remote[$slug]) || strtolower($name) === $repoPart) {
                $remote[$slug] = $name;
            }
        }

        return ['remote' => $remote, 'name' => $byName];
    }

    private function originSlug(string $config): ?string
    {
        if (is_link($config) || !is_file($config)) {
            return null;
        }
        $size = filesize($config);
        if (!is_int($size) || $size < 0 || $size > 65536) {
            return null;
        }
        $text = file_get_contents($config);
        if (!is_string($text)) {
            return null;
        }
        if (preg_match('/\[remote\s+"origin"\](.*?)(?:\n\[|\z)/si', $text, $section) !== 1) {
            return null;
        }
        if (preg_match('/^\s*url\s*=\s*(\S+)\s*$/mi', $section[1], $url) !== 1) {
            return null;
        }
        $clean = preg_replace('#^https://[^/\s]+@#i', 'https://', $url[1]) ?? '';
        if (preg_match('#^https://github\.com/([A-Za-z0-9](?:[A-Za-z0-9-]{0,37}[A-Za-z0-9])?)/([A-Za-z0-9._-]{1,100}?)(?:\.git)?$#', $clean, $match) !== 1) {
            return null;
        }

        return strtolower($match[1]) . '/' . strtolower($match[2]);
    }

    private function readableBase(): ?string
    {
        $base = rtrim($this->base, '/');
        if ($base === '' || $base[0] !== '/' || str_contains($base, "\0") || is_link($base) || !is_dir($base)) {
            return null;
        }
        $real = realpath($base);
        if (!is_string($real) || rtrim($real, '/') !== $base) {
            return null;
        }

        return $base;
    }

    private function firstUrl(): string
    {
        return 'https://api.github.com/user/repos?' . http_build_query([
            'per_page' => self::PER_PAGE,
            'sort' => 'updated',
            'affiliation' => 'owner,collaborator,organization_member',
        ]);
    }

    private function nextUrl(string $headers, int $page): ?string
    {
        if (preg_match('/^link:\s*(.+)$/im', $headers, $link) !== 1) {
            return null;
        }
        $next = null;
        foreach (explode(',', $link[1]) as $part) {
            if (preg_match('/<([^>]+)>\s*;\s*rel="next"/i', trim($part), $match) === 1) {
                $next = $match[1];
            }
        }
        if ($next === null) {
            return null;
        }
        $parts = parse_url($next);
        if (!is_array($parts)) {
            return null;
        }
        if (($parts['scheme'] ?? '') !== 'https' || strtolower((string) ($parts['host'] ?? '')) !== 'api.github.com') {
            return null;
        }
        if (($parts['path'] ?? '') !== '/user/repos' || isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])) {
            return null;
        }
        $query = [];
        parse_str((string) ($parts['query'] ?? ''), $query);
        $nextPage = isset($query['page']) ? (string) $query['page'] : '';
        if (preg_match('/^[1-9][0-9]*$/', $nextPage) !== 1) {
            return null;
        }
        $number = (int) $nextPage;
        if ($number !== $page + 1 || $number > self::MAX_PAGES) {
            return null;
        }

        return 'https://api.github.com/user/repos?' . http_build_query([
            'per_page' => self::PER_PAGE,
            'sort' => 'updated',
            'affiliation' => 'owner,collaborator,organization_member',
            'page' => $number,
        ]);
    }

    /**
     * @return array{status: int, headers: string, body: string, error: ?string}
     */
    private function request(string $url, string $token): array
    {
        $this->assertGithubUrl($url, $token);
        if ($this->http !== null) {
            try {
                $result = ($this->http)($url, $token);
            } catch (\Throwable) {
                return ['status' => 0, 'headers' => '', 'body' => '', 'error' => 'request failed'];
            }
            if (!is_array($result)) {
                return ['status' => 0, 'headers' => '', 'body' => '', 'error' => 'request failed'];
            }

            return [
                'status' => (int) ($result['status'] ?? 0),
                'headers' => is_string($result['headers'] ?? null) ? $result['headers'] : '',
                'body' => is_string($result['body'] ?? null) ? $result['body'] : '',
                'error' => is_string($result['error'] ?? null) && $result['error'] !== '' ? $result['error'] : null,
            ];
        }
        if (!function_exists('curl_init')) {
            return ['status' => 0, 'headers' => '', 'body' => '', 'error' => 'curl is not available'];
        }
        $ch = curl_init($url);
        if ($ch === false) {
            return ['status' => 0, 'headers' => '', 'body' => '', 'error' => 'curl could not start'];
        }
        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_USERAGENT => self::USER_AGENT,
            CURLOPT_HTTPHEADER => [
                'Accept: application/vnd.github+json',
                'Authorization: Bearer ' . $token,
                'X-GitHub-Api-Version: 2022-11-28',
            ],
        ];
        if (defined('CURLOPT_PROTOCOLS_STR')) {
            $opts[CURLOPT_PROTOCOLS_STR] = 'https';
        }
        curl_setopt_array($ch, $opts);
        $raw = curl_exec($ch);
        if ($raw === false) {
            curl_close($ch);

            return ['status' => 0, 'headers' => '', 'body' => '', 'error' => 'request failed'];
        }
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $headerSize = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        curl_close($ch);
        $raw = (string) $raw;
        $headers = substr($raw, 0, $headerSize);
        $body = substr($raw, $headerSize);
        if (strlen($body) > 1500000) {
            return ['status' => $status, 'headers' => $headers, 'body' => '', 'error' => 'response too large'];
        }

        return ['status' => $status, 'headers' => $headers, 'body' => $body, 'error' => null];
    }

    private function assertGithubUrl(string $url, string $token): void
    {
        if ($token !== '' && str_contains($url, $token)) {
            throw ValidationException::withFields(['token' => 'Refusing to put the GitHub token on the request URL.']);
        }
        $parts = parse_url($url);
        if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || strtolower((string) ($parts['host'] ?? '')) !== 'api.github.com') {
            throw ValidationException::withFields(['github' => 'GitHub could not list repositories.']);
        }
        if (($parts['path'] ?? '') !== '/user/repos' || isset($parts['user']) || isset($parts['pass'])) {
            throw ValidationException::withFields(['github' => 'GitHub could not list repositories.']);
        }
    }

    private function failure(int $status, string $headers, ?string $error, string $token): string
    {
        if ($error !== null) {
            $message = 'GitHub could not be reached.';
        } elseif ($status === 403 && preg_match('/^x-ratelimit-remaining:\s*0\s*$/im', $headers) === 1) {
            $message = 'GitHub rate limit was reached. Try again later.';
        } elseif ($status === 401 || $status === 403) {
            $message = 'GitHub refused the saved token. Check Settings, AI connections.';
        } else {
            $message = 'GitHub could not list repositories.';
        }
        if ($token !== '' && str_contains($message, $token)) {
            $message = str_replace($token, '[redacted]', $message);
        }

        return $message;
    }
}
