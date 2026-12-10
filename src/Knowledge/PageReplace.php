<?php

declare(strict_types=1);

namespace Dashboard\Knowledge;

use Dashboard\Support\ValidationException;

/**
 * Find and replace inside a page body. The caller locks the row and saves the revision.
 * The title is never part of the search.
 */
final class PageReplace
{
    public const MAX_PATTERN = 200;
    public const MAX_FIND = 2000;
    public const MAX_REPLACE = 20000;
    public const MAX_PAGES = 50;
    public const MAX_MATCHES = 500;
    public const BACKTRACK = 50000;
    public const RECURSION = 10000;
    public const TIME_MS = 200;

    private const PLAN_CONTEXT = 'lifedash-find-replace-v1';

    /**
     * @param array<string, mixed> $input
     * @return array{find: string, replace: string, regex: bool, occurrence: string, expect_count: ?int, heading: ?string}
     */
    public static function spec(array $input): array
    {
        if (!array_key_exists('find', $input) || !is_string($input['find'])) {
            throw ValidationException::withFields(['find' => 'find is required.']);
        }
        $find = str_replace("\r\n", "\n", $input['find']);
        $find = str_replace("\r", "\n", $find);
        if (trim($find) === '') {
            throw ValidationException::withFields(['find' => 'find is required.']);
        }
        if (!array_key_exists('replace', $input) || !is_string($input['replace'])) {
            throw ValidationException::withFields(['replace' => 'replace is required. Use an empty string to delete the match.']);
        }
        $replace = str_replace("\r\n", "\n", $input['replace']);
        $replace = str_replace("\r", "\n", $replace);
        if (mb_strlen($replace) > self::MAX_REPLACE) {
            throw ValidationException::withFields(['replace' => 'replace is too long.']);
        }
        $regex = self::flag($input, 'regex', false);
        $limit = $regex ? self::MAX_PATTERN : self::MAX_FIND;
        if (strlen($find) > $limit) {
            throw ValidationException::withFields(['find' => 'find must be at most ' . $limit . ' characters.']);
        }

        return [
            'find'         => $find,
            'replace'      => $replace,
            'regex'        => $regex,
            'occurrence'   => self::occurrence($input['occurrence'] ?? null),
            'expect_count' => self::expectCount($input),
            'heading'      => self::heading($input),
        ];
    }

    /**
     * @param array<string, mixed> $input
     */
    public static function scopeName(array $input): string
    {
        $scope = strtolower(trim((string) ($input['scope'] ?? '')));
        if (!in_array($scope, ['page', 'folder', 'vault'], true)) {
            throw ValidationException::withFields(['scope' => 'scope must be page, folder, or vault.']);
        }
        return $scope;
    }

    /**
     * Vault-wide replace is a separate grant. Folder and page use pages:write.
     */
    public static function requiredScope(string $scope): string
    {
        return $scope === 'vault' ? 'pages:bulk' : 'pages:write';
    }

    /**
     * @param array<string, mixed> $input
     */
    public static function dryRun(array $input): bool
    {
        return self::flag($input, 'dry_run', true);
    }

    /**
     * @param array<string, mixed> $input
     */
    public static function confirmed(array $input): bool
    {
        return self::flag($input, 'confirm', false);
    }

    /**
     * @param array<string, mixed> $input
     */
    public static function includeSubfolders(array $input): bool
    {
        return self::flag($input, 'include_subfolders', false);
    }

    /**
     * @param array{find: string, replace: string, regex: bool, occurrence: string, expect_count: ?int, heading: ?string} $spec
     * @return array{body: string, count: int, found: int, changes: list<array{index: int, snippet: string, match: string}>}
     */
    public static function apply(string $body, array $spec): array
    {
        $body = str_replace("\r\n", "\n", $body);
        $body = str_replace("\r", "\n", $body);
        $start = 0;
        $end = strlen($body);
        if ($spec['heading'] !== null) {
            $range = PagePatch::sectionRange($body, $spec['heading']);
            $start = $range['start'];
            $end = $range['end'];
        }
        if ($spec['regex']) {
            $hits = self::collectRegex(substr($body, $start, $end - $start), $spec['find']);
            foreach ($hits as &$hit) {
                $hit['at'] += $start;
            }
            unset($hit);
        } else {
            $hits = [];
            foreach (self::locate(substr($body, $start, $end - $start), $spec['find'], $start) as [$at, $length]) {
                $hits[] = [
                    'at'     => $at,
                    'length' => $length,
                    'match'  => substr($body, $at, $length),
                    'groups' => null,
                ];
            }
        }
        $found = count($hits);
        if ($spec['expect_count'] !== null && $spec['expect_count'] !== $found) {
            throw ValidationException::withFields([
                'expect_count' => 'Expected ' . $spec['expect_count'] . ' matches, found ' . $found . '. Nothing was written.',
            ]);
        }
        if ($found === 0) {
            throw ValidationException::withFields(['find' => 'No matches. Nothing was written.']);
        }
        $indexes = self::indexes($found, $spec['occurrence']);
        if ($indexes === []) {
            throw ValidationException::withFields([
                'occurrence' => 'occurrence ' . $spec['occurrence'] . ' is past the last match. Nothing was written.',
            ]);
        }
        $chosen = [];
        foreach ($indexes as $index) {
            $hit = $hits[$index - 1];
            $hit['index'] = $index;
            $hit['inserted'] = is_array($hit['groups'])
                ? self::expand($spec['replace'], $hit['groups'])
                : $spec['replace'];
            $chosen[] = $hit;
        }
        usort($chosen, static fn (array $a, array $b): int => $b['at'] <=> $a['at']);
        $changes = [];
        foreach ($chosen as $hit) {
            $pos = $hit['at'];
            $next = $hit['inserted'];
            $body = substr($body, 0, $pos) . $next . substr($body, $pos + $hit['length']);
            $changes[] = [
                'index'    => $hit['index'],
                'snippet'  => self::snippet($body, $pos, strlen($next)),
                'match'    => $hit['match'],
                'inserted' => $next,
            ];
        }
        $changes = array_reverse($changes);

        return [
            'body'    => $body,
            'count'   => count($chosen),
            'found'   => $found,
            'changes' => $changes,
        ];
    }

    public static function assertBudget(int $pages, int $matches): void
    {
        if ($pages > self::MAX_PAGES) {
            throw ValidationException::withFields([
                'find' => 'That search would change more than ' . self::MAX_PAGES . ' pages. Narrow the scope. Nothing was written.',
            ]);
        }
        if ($matches > self::MAX_MATCHES) {
            throw ValidationException::withFields([
                'find' => 'That search matches more than ' . self::MAX_MATCHES . ' times. Narrow the find text. Nothing was written.',
            ]);
        }
    }

    /**
     * A folder or vault preview is valid only when this token still describes the same request.
     * The signature covers the scope, the find and replace, and each matched page version.
     *
     * @param array<string, mixed> $plan
     */
    public static function sign(array $plan, string $secret): string
    {
        $json = json_encode(self::ordered($plan), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $payload = self::b64($json);
        return $payload . '.' . self::b64(hash_hmac('sha256', $payload, self::key($secret), true));
    }

    /**
     * @return array<string, mixed>
     */
    public static function open(string $token, string $secret): array
    {
        $parts = explode('.', $token, 2);
        if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
            throw ValidationException::withFields(['plan_token' => 'plan_token does not match this find and replace. Run the dry run again. Nothing was written.']);
        }
        $expected = self::b64(hash_hmac('sha256', $parts[0], self::key($secret), true));
        if (!hash_equals($expected, $parts[1])) {
            throw ValidationException::withFields(['plan_token' => 'plan_token does not match this find and replace. Run the dry run again. Nothing was written.']);
        }
        $json = self::unb64($parts[0]);
        if ($json === null) {
            throw ValidationException::withFields(['plan_token' => 'plan_token does not match this find and replace. Run the dry run again. Nothing was written.']);
        }
        try {
            $data = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw ValidationException::withFields(['plan_token' => 'plan_token does not match this find and replace. Run the dry run again. Nothing was written.']);
        }
        if (!is_array($data) || ($data['v'] ?? null) !== 1 || !is_array($data['pages'] ?? null)) {
            throw ValidationException::withFields(['plan_token' => 'plan_token does not match this find and replace. Run the dry run again. Nothing was written.']);
        }
        return $data;
    }

    /**
     * @param array<string, mixed> $plan
     * @param array<string, mixed> $request
     */
    public static function matchesRequest(array $plan, array $request): bool
    {
        foreach (['scope', 'page_id', 'folder_id', 'include_subfolders', 'find', 'replace', 'regex', 'occurrence', 'heading', 'expect_count'] as $key) {
            if (($plan[$key] ?? null) !== ($request[$key] ?? null)) {
                return false;
            }
        }
        return true;
    }

    public static function skipReason(ValidationException $e): ?string
    {
        $fields = $e->fields();
        if (isset($fields['expect_count'])) {
            return null;
        }
        if (isset($fields['find'])) {
            $message = $fields['find'];
            if (str_starts_with($message, 'No matches') || str_starts_with($message, 'That pattern matches empty')) {
                return 'no_match';
            }
            return null;
        }
        if (isset($fields['heading'])) {
            if (str_contains($fields['heading'], 'more than once')) {
                return 'ambiguous_heading';
            }
            return 'no_match';
        }
        if (isset($fields['occurrence'])) {
            return 'no_match';
        }
        return null;
    }

    /**
     * @param array<string, mixed> $input
     */
    private static function flag(array $input, string $key, bool $default): bool
    {
        if (!array_key_exists($key, $input) || $input[$key] === null || $input[$key] === '') {
            return $default;
        }
        $value = $input[$key];
        if (is_bool($value)) {
            return $value;
        }
        if ($value === 1 || $value === '1' || $value === 'true') {
            return true;
        }
        if ($value === 0 || $value === '0' || $value === 'false') {
            return false;
        }
        throw ValidationException::withFields([$key => $key . ' must be true or false.']);
    }

    private static function occurrence(mixed $value): string
    {
        if ($value === null || $value === '') {
            return 'all';
        }
        if (is_int($value) && $value >= 1) {
            return (string) $value;
        }
        if (is_string($value)) {
            $text = strtolower(trim($value));
            if ($text === 'all' || $text === 'first') {
                return $text;
            }
            if (preg_match('/^[1-9][0-9]*$/', $text) === 1) {
                return $text;
            }
        }
        throw ValidationException::withFields(['occurrence' => 'occurrence must be all, first, or a match number starting at 1.']);
    }

    /**
     * @param array<string, mixed> $input
     */
    private static function expectCount(array $input): ?int
    {
        if (!array_key_exists('expect_count', $input) || $input['expect_count'] === null || $input['expect_count'] === '') {
            return null;
        }
        $raw = $input['expect_count'];
        $ok = is_int($raw) || (is_string($raw) && preg_match('/^(0|[1-9][0-9]*)$/', $raw) === 1);
        if (!$ok) {
            throw ValidationException::withFields(['expect_count' => 'expect_count must be an integer.']);
        }
        return (int) $raw;
    }

    /**
     * @param array<string, mixed> $input
     */
    private static function heading(array $input): ?string
    {
        if (!array_key_exists('heading', $input) || $input['heading'] === null) {
            return null;
        }
        $heading = trim((string) $input['heading']);
        return $heading === '' ? null : $heading;
    }

    /**
     * @return list<int>
     */
    private static function indexes(int $found, string $occurrence): array
    {
        if ($occurrence === 'all') {
            return range(1, $found);
        }
        $index = $occurrence === 'first' ? 1 : (int) $occurrence;
        if ($index < 1 || $index > $found) {
            return [];
        }
        return [$index];
    }

    /**
     * @return list<array{0: int, 1: int}>
     */
    private static function locate(string $haystack, string $find, int $base): array
    {
        $hits = [];
        $offset = 0;
        $needle = strlen($find);
        $limit = strlen($haystack);
        while ($offset <= $limit) {
            $pos = strpos($haystack, $find, $offset);
            if ($pos === false) {
                break;
            }
            $hits[] = [$base + $pos, $needle];
            if (count($hits) > self::MAX_MATCHES) {
                self::assertBudget(0, count($hits));
            }
            $offset = $pos + $needle;
        }
        return $hits;
    }

    /**
     * One pass over the whole window, so lookbehind, lookahead, and word boundaries see the surrounding text.
     * Each hit keeps the capture groups from that pass. The replacement is expanded from those groups, not by matching the substring again.
     *
     * @return list<array{at: int, length: int, match: string, groups: array<int|string, mixed>}>
     */
    private static function collectRegex(string $haystack, string $find): array
    {
        $pattern = self::compile($find);
        $hits = [];
        $empty = false;
        $started = hrtime(true);
        $result = self::withLimits(static function () use ($pattern, $haystack, &$hits, &$empty, $started) {
            set_error_handler(static fn (): bool => true);
            try {
                return preg_replace_callback(
                    $pattern,
                    static function (array $groups) use (&$hits, &$empty, $started): string {
                        if ((hrtime(true) - $started) / 1e6 > self::TIME_MS) {
                            throw ValidationException::withFields(['find' => 'That pattern took too long. Narrow it. Nothing was written.']);
                        }
                        $text = (string) $groups[0][0];
                        $at = (int) $groups[0][1];
                        if ($text === '') {
                            $empty = true;
                            return '';
                        }
                        $hits[] = [
                            'at'     => $at,
                            'length' => strlen($text),
                            'match'  => $text,
                            'groups' => $groups,
                        ];
                        if (count($hits) > self::MAX_MATCHES) {
                            self::assertBudget(0, count($hits));
                        }
                        return $text;
                    },
                    $haystack,
                    -1,
                    $count,
                    PREG_OFFSET_CAPTURE
                );
            } finally {
                restore_error_handler();
            }
        });
        if (!is_string($result)) {
            self::regexFailure();
        }
        if ($hits === [] && $empty) {
            throw ValidationException::withFields(['find' => 'That pattern matches empty text. Nothing was written.']);
        }
        return $hits;
    }

    /**
     * Same replacement forms preg_replace accepts: $1, ${1}, and \1.
     *
     * @param array<int|string, mixed> $groups
     */
    private static function expand(string $template, array $groups): string
    {
        $group = static function (int $number) use ($groups): string {
            if (!array_key_exists($number, $groups)) {
                return '';
            }
            $value = $groups[$number];
            if (!is_array($value) || ($value[1] ?? -1) < 0) {
                return '';
            }
            return (string) $value[0];
        };
        $out = '';
        $length = strlen($template);
        for ($i = 0; $i < $length; $i++) {
            $char = $template[$i];
            if ($char === '\\' && $i + 1 < $length) {
                $next = $template[$i + 1];
                if ($next === '\\') {
                    $out .= '\\';
                    $i++;
                    continue;
                }
                if ($next === '$') {
                    $out .= '$';
                    $i++;
                    continue;
                }
                if (ctype_digit($next)) {
                    $number = $next;
                    $i++;
                    if ($i + 1 < $length && ctype_digit($template[$i + 1])) {
                        $number .= $template[++$i];
                    }
                    $out .= $group((int) $number);
                    continue;
                }
                $out .= '\\' . $next;
                $i++;
                continue;
            }
            if ($char === '$' && $i + 1 < $length && $template[$i + 1] === '{') {
                if (preg_match('/\A\{(\d+)\}/', substr($template, $i + 1), $braced) === 1) {
                    $out .= $group((int) $braced[1]);
                    $i += strlen($braced[0]);
                    continue;
                }
            }
            if ($char === '$' && $i + 1 < $length && ctype_digit($template[$i + 1])) {
                $number = $template[++$i];
                if ($i + 1 < $length && ctype_digit($template[$i + 1])) {
                    $number .= $template[++$i];
                }
                $out .= $group((int) $number);
                continue;
            }
            $out .= $char;
        }
        return $out;
    }

    private static function compile(string $find): string
    {
        if (str_contains($find, "\0") || str_contains($find, "\x01")) {
            throw ValidationException::withFields(['find' => 'That pattern is not valid.']);
        }
        if (self::unbounded($find)) {
            throw ValidationException::withFields(['find' => 'That pattern can backtrack without bound. Narrow it. Nothing was written.']);
        }
        $pattern = "\x01" . $find . "\x01u";
        $check = self::withLimits(static function () use ($pattern) {
            set_error_handler(static fn (): bool => true);
            try {
                return preg_match($pattern, '');
            } finally {
                restore_error_handler();
            }
        });
        if ($check === false) {
            $detail = preg_last_error_msg();
            $suffix = $detail !== '' && $detail !== 'No error' ? ' ' . $detail . '.' : '';
            throw ValidationException::withFields(['find' => 'That pattern is not valid.' . $suffix]);
        }
        return $pattern;
    }

    private static function regexFailure(): never
    {
        $code = preg_last_error();
        if ($code === PREG_BACKTRACK_LIMIT_ERROR || $code === PREG_RECURSION_LIMIT_ERROR || $code === PREG_JIT_STACKLIMIT_ERROR) {
            throw ValidationException::withFields(['find' => 'That pattern took too long. Narrow it. Nothing was written.']);
        }
        throw ValidationException::withFields(['find' => 'That pattern is not valid.']);
    }

    /**
     * A group that is itself unbounded and contains another unbounded repeat.
     */
    private static function unbounded(string $pattern): bool
    {
        return preg_match('/\([^()]*[+*][^()]*\)(?:\+|\*|\{[0-9]*,\})/', $pattern) === 1;
    }

    private static function snippet(string $body, int $at, int $length): string
    {
        $pad = 40;
        $from = max(0, $at - $pad);
        $to = min(strlen($body), $at + $length + $pad);
        if ($from > 0) {
            while ($from < $at && (ord($body[$from]) & 0xC0) === 0x80) {
                $from++;
            }
        }
        if ($to < strlen($body)) {
            while ($to > $at && (ord($body[$to]) & 0xC0) === 0x80) {
                $to--;
            }
        }
        $text = substr($body, $from, max(0, $to - $from));
        $text = preg_replace('/\s+/u', ' ', $text) ?? $text;
        $prefix = $from > 0 ? '…' : '';
        $suffix = $to < strlen($body) ? '…' : '';
        return $prefix . trim($text) . $suffix;
    }

    /**
     * @param callable(): mixed $fn
     */
    private static function withLimits(callable $fn): mixed
    {
        $back = ini_set('pcre.backtrack_limit', (string) self::BACKTRACK);
        $rec = ini_set('pcre.recursion_limit', (string) self::RECURSION);
        try {
            return $fn();
        } finally {
            if (is_string($back)) {
                ini_set('pcre.backtrack_limit', $back);
            }
            if (is_string($rec)) {
                ini_set('pcre.recursion_limit', $rec);
            }
        }
    }

    /**
     * @param array<string, mixed> $plan
     * @return array<string, mixed>
     */
    private static function ordered(array $plan): array
    {
        $pages = [];
        foreach ($plan['pages'] as $row) {
            if (!is_array($row)) {
                continue;
            }
            $pages[] = [
                'id'      => (int) $row['id'],
                'version' => (int) $row['version'],
                'count'   => (int) $row['count'],
            ];
        }
        return [
            'v'                   => 1,
            'scope'               => (string) $plan['scope'],
            'page_id'             => $plan['page_id'],
            'folder_id'           => $plan['folder_id'],
            'include_subfolders'  => (bool) $plan['include_subfolders'],
            'find'                => (string) $plan['find'],
            'replace'             => (string) $plan['replace'],
            'regex'               => (bool) $plan['regex'],
            'occurrence'          => (string) $plan['occurrence'],
            'heading'             => $plan['heading'],
            'expect_count'        => $plan['expect_count'],
            'pages'               => $pages,
        ];
    }

    private static function key(string $secret): string
    {
        if (strlen($secret) < 16) {
            throw new \RuntimeException('APP_SECRET must be set (>= 16 chars) to sign a find-and-replace plan.');
        }
        return hash_hmac('sha256', self::PLAN_CONTEXT, $secret, true);
    }

    private static function b64(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    private static function unb64(string $value): ?string
    {
        $pad = (4 - strlen($value) % 4) % 4;
        $raw = base64_decode(strtr($value, '-_', '+/') . str_repeat('=', $pad), true);
        return $raw === false ? null : $raw;
    }
}
