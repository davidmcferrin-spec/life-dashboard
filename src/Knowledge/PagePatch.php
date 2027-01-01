<?php

declare(strict_types=1);

namespace Dashboard\Knowledge;

use Dashboard\Support\ValidationException;

/**
 * Append, prepend, or edit one markdown section without touching the rest of the page.
 * Headings inside fenced code are not sections.
 */
final class PagePatch
{
    public const MODES = ['append', 'prepend', 'replace_section', 'insert_section', 'prepend_section'];

    public static function apply(string $body, string $mode, string $text, ?string $heading = null, string $position = 'end', bool $allowEscapedNewlines = false): string
    {
        $mode = strtolower(trim($mode));
        if (!in_array($mode, self::MODES, true)) {
            throw ValidationException::withFields(['mode' => 'mode must be append, prepend, replace_section, insert_section, or prepend_section.']);
        }
        if (!$allowEscapedNewlines) {
            self::rejectEscapedNewlines($text, 'text');
        }
        $text = str_replace("\r\n", "\n", $text);
        $text = str_replace("\r", "\n", $text);
        if (trim($text) === '') {
            throw ValidationException::withFields(['text' => 'text is required.']);
        }
        if ($mode === 'append') {
            return self::join($body, $text);
        }
        if ($mode === 'prepend') {
            return self::join($text, $body);
        }
        $section = self::findSection($body, $heading);
        $position = self::normalizePosition($position);
        if ($mode === 'replace_section') {
            return self::replace($body, $section, $text);
        }
        if ($mode === 'prepend_section') {
            return self::insert($body, $section, $text, 'start');
        }
        return self::insert($body, $section, $text, $position);
    }

    /**
     * A backslash followed by n outside a code span is rejected.
     * JSON that double-escapes a newline would otherwise store those two characters.
     * A code span may contain them on purpose. Set allow_escaped_newlines to keep them in prose.
     */
    public static function rejectEscapedNewlines(string $text, string $field): void
    {
        if (!self::proseHasLiteralNewlineEscape($text)) {
            return;
        }
        throw ValidationException::withFields([
            $field => 'This text contains a literal \\n (a backslash and the letter n), which would be stored as those two characters. Send a real newline. A \\n inside a code span is kept. Pass allow_escaped_newlines true only when those two characters are intentional.',
        ]);
    }

    /**
     * Insert text under a heading, or at the end of the page.
     * A YYYY-MM-DD heading that does not exist yet is created newest-first after the intro.
     * Existing headings are not reordered. Any other new heading is added at the end, at level 2.
     *
     * @return array{body: string, skipped: bool, snippet: string, created_heading: bool, created: list<string>, skipped_lines: int}
     */
    public static function appendUnder(
        string $body,
        string $text,
        ?string $heading,
        ?string $subheading,
        string $position,
        bool $createHeading,
        bool $dedupe,
        bool $allowEscapedNewlines = false,
        bool $newestFirst = false,
    ): array {
        if (!$allowEscapedNewlines) {
            self::rejectEscapedNewlines($text, 'text');
        }
        $text = str_replace(["\r\n", "\r"], ["\n", "\n"], $text);
        if (trim($text) === '') {
            throw ValidationException::withFields(['text' => 'text is required.']);
        }
        $position = self::normalizePosition($position);
        if ($newestFirst) {
            $position = 'start';
        }
        $heading = $heading !== null ? trim($heading) : '';
        $subheading = $subheading !== null ? trim($subheading) : '';
        if ($heading === '' && $subheading !== '') {
            $heading = $subheading;
            $subheading = '';
        }
        $created = [];
        if ($heading === '') {
            [$inserted, $skipped, $skippedLines] = self::deduped($body, 0, strlen($body), $text, $dedupe);
            if ($skipped) {
                return self::appendResult($body, true, trim($text), false, [], $skippedLines);
            }
            $next = $position === 'start' ? self::join($inserted, $body) : self::join($body, $inserted);
            return self::appendResult($next, false, trim($inserted), false, [], $skippedLines);
        }

        $label = self::cleanHeading($heading);
        $section = self::matchOne($body, $label, false, null, null, null, 'under_heading');
        if ($section === null) {
            $dateHeading = self::dateKey($label) !== null;
            if (!$createHeading && !$dateHeading) {
                self::matchOne($body, $label, true, null, null, null, 'under_heading');
            }
            $body = self::createHeading($body, $label);
            $created[] = $label;
            $section = self::matchOne($body, $label, true, null, null, null, 'under_heading');
        }
        if ($subheading !== '') {
            $sub = self::cleanHeading($subheading);
            $nested = self::matchOne($body, $sub, false, $section['heading_end'], $section['end'], $section['level'], 'under_subheading');
            if ($nested === null) {
                if (!$createHeading) {
                    throw ValidationException::withFields([
                        'under_subheading' => 'Heading "' . $sub . '" was not found under "' . $label . '".',
                    ]);
                }
                $body = self::splice($body, $section['end'], self::headingLine(min(6, $section['level'] + 1), $sub));
                $created[] = $sub;
                $section = self::matchOne($body, $label, true, null, null, null, 'under_heading');
                $nested = self::matchOne($body, $sub, true, $section['heading_end'], $section['end'], $section['level'], 'under_subheading');
            }
            $section = $nested;
        }
        [$inserted, $skipped, $skippedLines] = self::deduped($body, $section['heading_end'], $section['end'], $text, $dedupe);
        if ($skipped) {
            return self::appendResult($body, true, trim($text), $created !== [], $created, $skippedLines);
        }
        $next = self::insert($body, $section, $inserted, $position);
        return self::appendResult($next, false, trim($inserted), $created !== [], $created, $skippedLines);
    }

    /**
     * The first "Updated" stamp in the intro becomes today's date.
     * Lines after the first heading are left alone, and the rest of the page is not rewritten.
     */
    public static function touchUpdated(string $body, string $today): string
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $today) !== 1) {
            return $body;
        }
        $lines = explode("\n", $body);
        $limit = min(count($lines), 40);
        $date = '(?:\d{4}-\d{2}-\d{2}|(?:Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Sept|Oct|Nov|Dec)[a-z]*\.?\s+\d{1,2}(?:st|nd|rd|th)?(?:,?\s+\d{4})?|\d{1,2}\s+(?:Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Sept|Oct|Nov|Dec)[a-z]*\.?(?:\s+\d{4})?)';
        for ($i = 0; $i < $limit; $i++) {
            $line = $lines[$i];
            if (preg_match('/^#{1,6}[ \t]+\S/u', $line) === 1) {
                break;
            }
            if (preg_match('/^(\s*(?:[-*]\s+)?)((?:[*_]{1,2})?\s*(?:last\s+)?updated\b.{0,40}?)(' . $date . ')(.*)$/i', $line, $match) !== 1) {
                continue;
            }
            $lines[$i] = $match[1] . $match[2] . $today . $match[4];
            return implode("\n", $lines);
        }
        return $body;
    }

    public static function sectionText(string $body, string $heading): string
    {
        $section = self::findSection($body, $heading);
        return substr($body, $section['start'], $section['end'] - $section['start']);
    }

    public static function tailLines(string $body, int $count): string
    {
        if ($count < 1 || $count > 500) {
            throw ValidationException::withFields(['tail' => 'tail must be a line count from 1 to 500.']);
        }
        $ended = str_ends_with($body, "\n");
        $lines = explode("\n", $ended ? substr($body, 0, -1) : $body);
        if (count($lines) <= $count) {
            return $body;
        }
        $slice = implode("\n", array_slice($lines, -$count));
        return $ended ? $slice . "\n" : $slice;
    }

    public static function changelogLine(string $date, string $bot, string $folder, string $text): string
    {
        $date = trim($date);
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1) {
            throw ValidationException::withFields(['date' => 'date must be YYYY-MM-DD.']);
        }
        $parts = ['bot' => $bot, 'folder' => $folder, 'text' => $text];
        $limits = ['bot' => 80, 'folder' => 120, 'text' => 2000];
        $clean = [];
        foreach ($parts as $field => $value) {
            $value = trim($value);
            if ($value === '' || str_contains($value, "\n") || str_contains($value, "\r")) {
                throw ValidationException::withFields([$field => $field . ' must be a single line.']);
            }
            self::rejectEscapedNewlines($value, $field);
            if (mb_strlen($value) > $limits[$field]) {
                throw ValidationException::withFields([$field => $field . ' is too long.']);
            }
            $clean[$field] = $value;
        }
        return '- ' . $date . ' · ' . $clean['bot'] . ' · ' . $clean['folder'] . ' · ' . $clean['text'];
    }

    public static function headingLabel(string $heading): string
    {
        return self::cleanHeading($heading);
    }

    /**
     * Date sections strictly older than $before, newest first.
     * A duplicate or out-of-order heading moves only when its own date is older.
     * A date nested inside a section already being moved stays inside that section.
     *
     * @return array{kept: string, headings: list<string>, sections: list<string>}
     */
    public static function takeOlderDates(string $body, string $before): array
    {
        if (!self::isDateHeading($before)) {
            throw ValidationException::withFields(['before' => 'before must be YYYY-MM-DD.']);
        }
        $picked = [];
        foreach (self::sections($body) as $section) {
            $key = self::dateKey($section['text']);
            if ($key === null || $key >= $before) {
                continue;
            }
            $picked[] = $section;
        }
        $top = [];
        foreach ($picked as $section) {
            $nested = false;
            foreach ($picked as $other) {
                if ($other['start'] < $section['start'] && $section['start'] < $other['end']) {
                    $nested = true;
                    break;
                }
            }
            if (!$nested) {
                $top[] = $section;
            }
        }
        $moved = [];
        foreach ($top as $section) {
            $moved[] = [
                'heading' => self::dateKey($section['text']) ?? $section['text'],
                'start'   => $section['start'],
                'text'    => substr($body, $section['start'], $section['end'] - $section['start']),
            ];
        }
        usort($moved, static function (array $a, array $b): int {
            if ($a['heading'] === $b['heading']) {
                return $a['start'] <=> $b['start'];
            }
            return $b['heading'] <=> $a['heading'];
        });
        $cuts = $top;
        usort($cuts, static fn (array $a, array $b): int => $b['start'] <=> $a['start']);
        $kept = $body;
        foreach ($cuts as $section) {
            $kept = self::joinGap(
                substr($kept, 0, $section['start']),
                substr($kept, $section['end'])
            );
        }
        return [
            'kept'     => $kept,
            'headings' => array_map(static fn (array $row): string => $row['heading'], $moved),
            'sections' => array_map(static fn (array $row): string => $row['text'], $moved),
        ];
    }

    /**
     * @param list<string> $sections newest first, each starting with its date heading
     */
    public static function insertMovedDates(string $body, array $sections): string
    {
        foreach (array_reverse($sections) as $section) {
            $text = trim($section, "\n");
            if ($text === '') {
                continue;
            }
            $line = strtok($text, "\n");
            $label = self::cleanHeading(is_string($line) ? $line : '');
            $date = self::dateKey($label);
            if ($date === null) {
                $body = self::insertBlock($body, strlen($body), $text);
                continue;
            }
            $parsed = self::sections($body);
            $dates = [];
            foreach ($parsed as $existing) {
                if (self::dateKey($existing['text']) !== null) {
                    $dates[] = $existing;
                }
            }
            $body = self::insertBlock($body, self::dateInsertAt($body, $parsed, $dates, $date), $text);
        }
        return $body;
    }

    /**
     * @param list<string> $headings
     */
    public static function signArchive(int $pageId, string $before, int $version, array $headings, string $secret): string
    {
        $json = json_encode([
            'v'        => 1,
            'kind'     => 'changelog_archive',
            'page_id'  => $pageId,
            'before'   => $before,
            'version'  => $version,
            'headings' => array_values($headings),
        ], JSON_THROW_ON_ERROR);
        $payload = self::tokenPart($json);
        return $payload . '.' . self::tokenPart(hash_hmac('sha256', $payload, self::archiveKey($secret), true));
    }

    /**
     * @return array{page_id: int, before: string, version: int, headings: list<string>}
     */
    public static function openArchive(string $token, string $secret): array
    {
        $parts = explode('.', $token, 2);
        if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
            throw ValidationException::withFields(['plan_token' => 'plan_token does not match this archive preview. Nothing was written.']);
        }
        $expected = self::tokenPart(hash_hmac('sha256', $parts[0], self::archiveKey($secret), true));
        if (!hash_equals($expected, $parts[1])) {
            throw ValidationException::withFields(['plan_token' => 'plan_token does not match this archive preview. Nothing was written.']);
        }
        $json = self::tokenOpen($parts[0]);
        try {
            $data = json_decode((string) $json, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            $data = null;
        }
        if (!is_array($data) || ($data['kind'] ?? '') !== 'changelog_archive' || !is_array($data['headings'] ?? null)) {
            throw ValidationException::withFields(['plan_token' => 'plan_token does not match this archive preview. Nothing was written.']);
        }
        $headings = [];
        foreach ($data['headings'] as $heading) {
            if (!is_string($heading)) {
                throw ValidationException::withFields(['plan_token' => 'plan_token does not match this archive preview. Nothing was written.']);
            }
            $headings[] = $heading;
        }
        return [
            'page_id'  => (int) ($data['page_id'] ?? 0),
            'before'   => (string) ($data['before'] ?? ''),
            'version'  => (int) ($data['version'] ?? 0),
            'headings' => $headings,
        ];
    }

    private static function archiveKey(string $secret): string
    {
        if (strlen($secret) < 16) {
            throw new \RuntimeException('APP_SECRET must be set (>= 16 chars) to sign a changelog archive plan.');
        }
        return hash_hmac('sha256', 'lifedash.changelog_archive.v1', $secret, true);
    }

    private static function tokenPart(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    private static function tokenOpen(string $value): ?string
    {
        $pad = strlen($value) % 4;
        if ($pad !== 0) {
            $value .= str_repeat('=', 4 - $pad);
        }
        $raw = base64_decode(strtr($value, '-_', '+/'), true);
        return is_string($raw) ? $raw : null;
    }

    private static function joinGap(string $before, string $after): string
    {
        $before = rtrim($before, "\r\n");
        $after = ltrim($after, "\r\n");
        if ($before === '') {
            return $after === '' ? '' : $after . (str_ends_with($after, "\n") ? '' : "\n");
        }
        if ($after === '') {
            return $before . "\n";
        }
        $joined = $before . "\n\n" . $after;
        return str_ends_with($joined, "\n") ? $joined : $joined . "\n";
    }

    private static function insertBlock(string $body, int $at, string $block): string
    {
        $block = trim($block, "\n");
        $before = rtrim(substr($body, 0, $at), "\r\n");
        $after = ltrim(substr($body, $at), "\r\n");
        $chunks = [];
        if ($before !== '') {
            $chunks[] = $before;
        }
        $chunks[] = $block;
        if ($after !== '') {
            $chunks[] = $after;
        }
        $joined = implode("\n\n", $chunks);
        if ($after === '' || str_ends_with($body, "\n")) {
            $joined .= "\n";
        }
        return $joined;
    }

    /**
     * Byte range of one markdown section, including its heading line.
     * Headings inside fenced code are not sections.
     *
     * @return array{start: int, end: int}
     */
    public static function sectionRange(string $body, string $heading): array
    {
        $section = self::findSection($body, $heading);
        return ['start' => $section['start'], 'end' => $section['end']];
    }

    /**
     * @param list<string> $created
     * @return array{body: string, skipped: bool, snippet: string, created_heading: bool, created: list<string>, skipped_lines: int}
     */
    private static function appendResult(string $body, bool $skipped, string $snippet, bool $createdHeading, array $created, int $skippedLines): array
    {
        return [
            'body'            => $body,
            'skipped'         => $skipped,
            'snippet'         => $snippet,
            'created_heading' => $createdHeading,
            'created'         => $created,
            'skipped_lines'   => $skippedLines,
        ];
    }

    /**
     * @return array{0: string, 1: bool, 2: int}
     */
    private static function deduped(string $body, int $from, int $to, string $text, bool $dedupe): array
    {
        if (!$dedupe) {
            return [$text, false, 0];
        }
        $content = substr($body, $from, max(0, $to - $from));
        $existing = [];
        foreach (explode("\n", $content) as $line) {
            $trim = trim($line);
            if ($trim !== '') {
                $existing[$trim] = true;
            }
        }
        $keep = [];
        $skipped = 0;
        foreach (explode("\n", $text) as $line) {
            $trim = trim($line);
            if ($trim === '') {
                continue;
            }
            if (isset($existing[$trim])) {
                $skipped++;
                continue;
            }
            $existing[$trim] = true;
            $keep[] = $line;
        }
        if ($keep === []) {
            return ['', true, $skipped];
        }
        return [implode("\n", $keep), false, $skipped];
    }

    private static function proseHasLiteralNewlineEscape(string $text): bool
    {
        $length = strlen($text);
        $i = 0;
        $inFence = false;
        $fenceChar = '';
        $fenceLen = 0;
        while ($i < $length) {
            $atLine = $i === 0 || $text[$i - 1] === "\n";
            if (!$inFence && $atLine && ($text[$i] === '`' || $text[$i] === '~')) {
                $n = 0;
                while ($i + $n < $length && $text[$i + $n] === $text[$i]) {
                    $n++;
                }
                if ($n >= 3) {
                    $inFence = true;
                    $fenceChar = $text[$i];
                    $fenceLen = $n;
                    $i += $n;
                    continue;
                }
            }
            if ($inFence) {
                if ($atLine && $text[$i] === $fenceChar) {
                    $n = 0;
                    while ($i + $n < $length && $text[$i + $n] === $fenceChar) {
                        $n++;
                    }
                    if ($n >= $fenceLen) {
                        $inFence = false;
                        $i += $n;
                        continue;
                    }
                }
                $i++;
                continue;
            }
            if ($text[$i] === '`') {
                $end = strpos($text, '`', $i + 1);
                if ($end === false) {
                    $i++;
                    continue;
                }
                $i = $end + 1;
                continue;
            }
            if ($text[$i] === '\\' && $i + 1 < $length && $text[$i + 1] === 'n') {
                return true;
            }
            $i++;
        }
        return false;
    }

    private static function normalizePosition(string $position): string
    {
        $position = strtolower(trim($position));
        if ($position === '' || $position === 'end' || $position === 'bottom' || $position === 'append') {
            return 'end';
        }
        if ($position === 'start' || $position === 'top' || $position === 'prepend') {
            return 'start';
        }
        throw ValidationException::withFields(['position' => 'position must be end, top, or prepend.']);
    }

    private static function isDateHeading(string $text): bool
    {
        return self::dateKey($text) === $text;
    }

    /** YYYY-MM-DD, or a heading that starts with that date. */
    public static function dateKey(string $text): ?string
    {
        $text = trim($text);
        if (preg_match('/^(\d{4}-\d{2}-\d{2})(?:$|[\s·|,;:—–-])/u', $text, $match) !== 1
            && preg_match('/^(\d{4}-\d{2}-\d{2})$/', $text, $match) !== 1) {
            return null;
        }
        $date = $match[1];
        $dt = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if ($dt === false || $dt->format('Y-m-d') !== $date) {
            return null;
        }
        return $date;
    }

    private static function headingLine(int $level, string $text): string
    {
        $level = max(1, min(6, $level));
        return str_repeat('#', $level) . ' ' . $text;
    }

    /**
     * @param list<array{start: int, heading_end: int, end: int, text: string, level: int}> $sections
     */
    private static function createHeading(string $body, string $text): string
    {
        $sections = self::sections($body);
        $date = self::dateKey($text);
        if ($date !== null) {
            $level = 2;
            $dates = [];
            foreach ($sections as $section) {
                if (self::dateKey($section['text']) === null) {
                    continue;
                }
                if ($dates === []) {
                    $level = $section['level'];
                }
                $dates[] = $section;
            }
            $at = self::dateInsertAt($body, $sections, $dates, $date);
            return self::splice($body, $at, self::headingLine($level, $text));
        }
        return self::splice($body, strlen($body), self::headingLine(2, $text));
    }

    /**
     * Newest date first, after the intro. Existing date headings stay where they are.
     *
     * @param list<array{start: int, heading_end: int, end: int, text: string, level: int}> $sections
     * @param list<array{start: int, heading_end: int, end: int, text: string, level: int}> $dates
     */
    private static function dateInsertAt(string $body, array $sections, array $dates, string $date): int
    {
        foreach ($dates as $section) {
            $key = self::dateKey($section['text']) ?? $section['text'];
            if ($key < $date) {
                return $section['start'];
            }
        }
        if ($dates !== []) {
            return $dates[count($dates) - 1]['end'];
        }
        // An H1 section runs to the next H1, so its end is not the intro.
        // The new date goes after the title and intro, before the next heading.
        foreach ($sections as $section) {
            if ($section['level'] !== 1) {
                continue;
            }
            foreach ($sections as $next) {
                if ($next['start'] > $section['start']) {
                    return $next['start'];
                }
            }
            return strlen($body);
        }
        if ($sections !== []) {
            return $sections[0]['start'];
        }
        return strlen($body);
    }

    private static function splice(string $body, int $at, string $headingLine): string
    {
        $before = rtrim(substr($body, 0, $at), "\r\n");
        $after = ltrim(substr($body, $at), "\r\n");
        $chunks = [];
        if ($before !== '') {
            $chunks[] = $before;
        }
        $chunks[] = $headingLine;
        if ($after !== '') {
            $chunks[] = $after;
        }
        $joined = implode("\n\n", $chunks);
        if ($after === '' || str_ends_with($body, "\n")) {
            $joined .= "\n";
        }
        return $joined;
    }

    /**
     * @return array{start: int, heading_end: int, end: int, text: string, level: int}
     */
    private static function findSection(string $body, ?string $heading): array
    {
        $found = self::matchOne($body, self::cleanHeading($heading), true, null, null, null, 'heading');
        return $found;
    }

    /**
     * @return array{start: int, heading_end: int, end: int, text: string, level: int}|null
     */
    private static function matchOne(string $body, string $wanted, bool $required, ?int $from, ?int $to, ?int $deeperThan, string $field): ?array
    {
        $wanted = self::cleanHeading($wanted);
        $matches = [];
        foreach (self::sections($body) as $section) {
            if ($from !== null && $section['start'] < $from) {
                continue;
            }
            if ($to !== null && $section['start'] >= $to) {
                continue;
            }
            if ($deeperThan !== null && $section['level'] <= $deeperThan) {
                continue;
            }
            if (mb_strtolower($section['text']) === mb_strtolower($wanted)) {
                $matches[] = $section;
            }
        }
        if ($matches === [] && self::dateKey($wanted) === $wanted) {
            foreach (self::sections($body) as $section) {
                if ($from !== null && $section['start'] < $from) {
                    continue;
                }
                if ($to !== null && $section['start'] >= $to) {
                    continue;
                }
                if ($deeperThan !== null && $section['level'] <= $deeperThan) {
                    continue;
                }
                if (self::dateKey($section['text']) === $wanted) {
                    $matches[] = $section;
                }
            }
        }
        if (count($matches) > 1) {
            throw ValidationException::withFields([
                $field => 'Heading "' . $wanted . '" appears more than once. Nothing was written.',
            ]);
        }
        if ($matches === []) {
            if (!$required) {
                return null;
            }
            $names = array_map(static fn (array $section): string => $section['text'], self::sections($body));
            $hint = $names === [] ? 'This page has no headings.' : 'Headings: ' . implode(', ', $names) . '.';
            throw ValidationException::withFields([$field => 'Heading "' . $wanted . '" was not found. ' . $hint]);
        }
        return $matches[0];
    }

    private static function join(string $left, string $right): string
    {
        $left = rtrim($left, "\r\n");
        $right = ltrim(str_replace("\r\n", "\n", $right), "\n");
        if ($left === '') {
            return $right;
        }
        if (trim($right) === '') {
            return $left;
        }
        return $left . "\n\n" . $right;
    }

    private static function cleanHeading(?string $heading): string
    {
        $heading = trim((string) $heading);
        $heading = preg_replace('/^#{1,6}[ \t]+/u', '', $heading) ?? $heading;
        $heading = trim($heading);
        if ($heading === '' || str_contains($heading, "\n")) {
            throw ValidationException::withFields(['heading' => 'heading is required for a section change.']);
        }
        return $heading;
    }

    /**
     * @param array{start: int, heading_end: int, end: int, text: string} $section
     */
    private static function replace(string $body, array $section, string $text): string
    {
        $before = substr($body, 0, $section['start']);
        $heading = substr($body, $section['start'], $section['heading_end'] - $section['start']);
        $after = substr($body, $section['end']);
        $block = $heading . "\n\n" . trim($text, "\n") . "\n";
        if ($after !== '') {
            $block .= "\n";
        }
        return $before . $block . $after;
    }

    /**
     * @param array{start: int, heading_end: int, end: int, text: string} $section
     */
    private static function insert(string $body, array $section, string $text, string $position): string
    {
        $before = substr($body, 0, $section['heading_end']);
        $content = substr($body, $section['heading_end'], $section['end'] - $section['heading_end']);
        $after = substr($body, $section['end']);
        $piece = trim($text, "\n");
        if ($position === 'start') {
            $introLen = self::sectionIntroLength($content);
            $intro = rtrim(substr($content, 0, $introLen), "\n");
            $rest = ltrim(substr($content, $introLen), "\n");
            if ($intro === '') {
                $block = "\n\n" . $piece . "\n\n" . $rest;
            } else {
                $block = $intro . "\n\n" . $piece . "\n\n" . $rest;
            }
        } else {
            $base = rtrim($content, "\n");
            $block = $base . "\n\n" . $piece . "\n";
        }
        if ($after !== '' && !str_ends_with($block, "\n")) {
            $block .= "\n";
        }
        if ($after !== '' && $position === 'end' && !str_ends_with($block, "\n\n")) {
            $block .= "\n";
        }
        return $before . $block . $after;
    }

    /**
     * @return list<array{start: int, heading_end: int, end: int, text: string, level: int}>
     */
    private static function sections(string $body): array
    {
        $lines = preg_split("/\n/", $body);
        if ($lines === false) {
            return [];
        }
        $starts = [];
        $cursor = 0;
        foreach ($lines as $i => $line) {
            $starts[$i] = $cursor;
            $cursor += strlen($line);
            if ($i < count($lines) - 1) {
                $cursor += 1;
            }
        }
        $inFence = false;
        $fence = '';
        $headings = [];
        foreach ($lines as $i => $line) {
            $bare = rtrim($line, "\r");
            if (preg_match('/^(```+|~~~+)/', $bare, $mark) === 1) {
                $token = $mark[1][0];
                if (!$inFence) {
                    $inFence = true;
                    $fence = $token;
                } elseif ($fence === $token) {
                    $inFence = false;
                }
                continue;
            }
            if ($inFence) {
                continue;
            }
            if (preg_match('/^(#{1,6})[ \t]+(.+?)[ \t]*#*[ \t]*$/u', $bare, $match) !== 1) {
                continue;
            }
            $text = trim((string) preg_replace('/[ \t]+#+\s*$/u', '', (string) $match[2]));
            if ($text === '') {
                continue;
            }
            $headings[] = [
                'level'       => strlen($match[1]),
                'text'        => $text,
                'start'       => $starts[$i],
                'heading_end' => $starts[$i] + strlen($line),
                'end'         => strlen($body),
            ];
        }
        $count = count($headings);
        for ($i = 0; $i < $count; $i++) {
            for ($j = $i + 1; $j < $count; $j++) {
                if ($headings[$j]['level'] <= $headings[$i]['level']) {
                    $headings[$i]['end'] = $headings[$j]['start'];
                    break;
                }
            }
        }
        return $headings;
    }

    /**
     * @return list<array{level: int, text: string}>
     */
    public static function headings(string $body): array
    {
        $out = [];
        foreach (self::sections($body) as $section) {
            $out[] = ['level' => $section['level'], 'text' => $section['text']];
        }
        return $out;
    }

    /**
     * Newest date sections first. A page with no date headings returns the last sections.
     *
     * @return array{body: string, headings: list<string>}
     */
    public static function newestSections(string $body, int $count): array
    {
        if ($count < 1 || $count > 50) {
            throw ValidationException::withFields(['newest_sections' => 'newest_sections must be from 1 to 50.']);
        }
        $sections = self::sections($body);
        $dates = [];
        foreach ($sections as $section) {
            if (self::dateKey($section['text']) !== null) {
                $dates[] = $section;
            }
        }
        $picked = $dates !== [] ? array_slice($dates, 0, $count) : array_slice($sections, -$count);
        $parts = [];
        $names = [];
        foreach ($picked as $section) {
            $parts[] = rtrim(substr($body, $section['start'], $section['end'] - $section['start']), "\n");
            $names[] = $section['text'];
        }
        $introEnd = $sections === [] ? strlen($body) : $sections[0]['start'];
        $intro = rtrim(substr($body, 0, $introEnd), "\n");
        $joined = ($intro !== '' ? $intro . "\n\n" : '') . implode("\n\n", $parts);
        if ($joined !== '' && !str_ends_with($joined, "\n")) {
            $joined .= "\n";
        }
        return ['body' => $joined, 'headings' => $names];
    }

    /**
     * @return array{body: string, offset: int, next_offset: int|null, truncated: bool, bytes: int}
     */
    public static function sliceBytes(string $body, int $offset, int $maxBytes): array
    {
        $bytes = strlen($body);
        $offset = self::utf8Floor($body, max(0, min($offset, $bytes)));
        $maxBytes = max(1, $maxBytes);
        if ($offset === 0 && $bytes <= $maxBytes) {
            return ['body' => $body, 'offset' => 0, 'next_offset' => null, 'truncated' => false, 'bytes' => $bytes];
        }
        $chunk = self::utf8TrimEnd(substr($body, $offset, $maxBytes));
        if ($chunk === '' && $offset < $bytes) {
            $chunk = substr($body, $offset, min(self::utf8CharLen($body, $offset), $bytes - $offset));
        }
        if ($offset + strlen($chunk) < $bytes) {
            $break = strrpos($chunk, "\n");
            if ($break !== false && $break > 0) {
                $chunk = substr($chunk, 0, $break + 1);
            }
        }
        $next = $offset + strlen($chunk);
        return [
            'body'        => $chunk,
            'offset'      => $offset,
            'next_offset' => $next < $bytes ? $next : null,
            'truncated'   => $offset > 0 || $next < $bytes,
            'bytes'       => $bytes,
        ];
    }

    public static function moveSection(string $body, string $heading, ?string $beforeHeading): string
    {
        $section = self::findSection($body, $heading);
        $block = substr($body, $section['start'], $section['end'] - $section['start']);
        $without = self::joinGap(substr($body, 0, $section['start']), substr($body, $section['end']));
        if ($beforeHeading === null || trim($beforeHeading) === '') {
            return self::insertBlock($without, strlen($without), $block);
        }
        $target = self::findSection($without, $beforeHeading);
        return self::insertBlock($without, $target['start'], $block);
    }

    /**
     * @param list<string>|null $order heading texts in the wanted order. Null reverses level-2 headings.
     */
    public static function reorderSections(string $body, ?array $order, bool $reverseH2 = false): string
    {
        $sections = self::sections($body);
        $level = 2;
        $picked = [];
        foreach ($sections as $section) {
            if ($section['level'] === $level) {
                $picked[] = $section;
            }
        }
        if ($picked === []) {
            throw ValidationException::withFields(['heading' => 'This page has no level-2 headings to reorder.']);
        }
        if ($reverseH2 || $order === null) {
            $wanted = array_reverse($picked);
        } else {
            $counts = [];
            foreach ($picked as $section) {
                $key = mb_strtolower($section['text']);
                $counts[$key] = ($counts[$key] ?? 0) + 1;
            }
            foreach ($picked as $section) {
                $key = mb_strtolower($section['text']);
                if (($counts[$key] ?? 0) > 1) {
                    throw ValidationException::withFields([
                        'order' => 'Heading "' . $section['text'] . '" appears more than once. Reorder needs unique level-2 names.',
                    ]);
                }
            }
            $byName = [];
            foreach ($picked as $index => $section) {
                $byName[mb_strtolower($section['text'])] = $index;
            }
            $wanted = [];
            $used = [];
            foreach ($order as $name) {
                $key = mb_strtolower(self::cleanHeading((string) $name));
                if (!isset($byName[$key])) {
                    throw ValidationException::withFields(['order' => 'Heading "' . $name . '" was not found.']);
                }
                if (isset($used[$key])) {
                    throw ValidationException::withFields(['order' => 'Heading "' . $name . '" is listed more than once.']);
                }
                $used[$key] = true;
                $wanted[] = $picked[$byName[$key]];
            }
            foreach ($picked as $section) {
                $key = mb_strtolower($section['text']);
                if (!isset($used[$key])) {
                    $wanted[] = $section;
                }
            }
        }
        $count = count($picked);
        $out = substr($body, 0, $picked[0]['start']);
        for ($i = 0; $i < $count; $i++) {
            $block = $wanted[$i];
            $out .= substr($body, $block['start'], $block['end'] - $block['start']);
            $gapStart = $picked[$i]['end'];
            $gapEnd = $i + 1 < $count ? $picked[$i + 1]['start'] : $picked[$count - 1]['end'];
            if ($gapEnd > $gapStart) {
                $out .= substr($body, $gapStart, $gapEnd - $gapStart);
            }
        }
        $out .= substr($body, $picked[$count - 1]['end']);
        return $out;
    }

    private static function utf8Floor(string $body, int $at): int
    {
        $at = max(0, min($at, strlen($body)));
        while ($at > 0 && $at < strlen($body) && (ord($body[$at]) & 0xC0) === 0x80) {
            $at--;
        }
        return $at;
    }

    private static function utf8CharLen(string $body, int $at): int
    {
        $bytes = strlen($body);
        if ($at < 0 || $at >= $bytes) {
            return 0;
        }
        $lead = ord($body[$at]);
        $len = 1;
        if (($lead & 0xE0) === 0xC0) {
            $len = 2;
        } elseif (($lead & 0xF0) === 0xE0) {
            $len = 3;
        } elseif (($lead & 0xF8) === 0xF0) {
            $len = 4;
        }
        return $len;
    }

    private static function utf8TrimEnd(string $chunk): string
    {
        $len = strlen($chunk);
        if ($len === 0) {
            return $chunk;
        }
        $at = $len;
        while ($at > 0 && (ord($chunk[$at - 1]) & 0xC0) === 0x80) {
            $at--;
        }
        if ($at === 0) {
            return '';
        }
        $need = self::utf8CharLen($chunk, $at - 1);
        if ($at - 1 + $need > $len) {
            return substr($chunk, 0, $at - 1);
        }
        return $chunk;
    }

    public static function snippetAround(string $title, string $body, string $query, int $width = 180): string
    {
        $query = trim($query);
        $hay = $title . "\n" . $body;
        $at = $query === '' ? false : mb_stripos($hay, $query);
        if ($at === false) {
            $words = preg_split('/\s+/u', $query) ?: [];
            foreach ($words as $word) {
                if (mb_strlen($word) < 2) {
                    continue;
                }
                $at = mb_stripos($hay, $word);
                if ($at !== false) {
                    break;
                }
            }
        }
        if ($at === false) {
            $text = trim(preg_replace('/\s+/u', ' ', $body) ?? $body);
            return mb_substr($text, 0, $width);
        }
        $start = max(0, $at - 40);
        $slice = mb_substr($hay, $start, $width);
        $slice = trim(preg_replace('/\s+/u', ' ', $slice) ?? $slice);
        return ($start > 0 ? '...' : '') . $slice;
    }

    /**
     * Lines directly under a heading that are not a list, a fence, or another heading.
     * A top insert goes after those lines.
     */
    private static function sectionIntroLength(string $content): int
    {
        $len = strlen($content);
        $i = 0;
        while ($i < $len && ($content[$i] === "\n" || $content[$i] === "\r")) {
            $i++;
        }
        $saw = false;
        while ($i < $len) {
            $nl = strpos($content, "\n", $i);
            $line = $nl === false ? substr($content, $i) : substr($content, $i, $nl - $i);
            $trim = trim($line);
            if ($trim === '') {
                $i = $nl === false ? $len : $nl + 1;
                continue;
            }
            if (preg_match('/^#{1,6}[ \t]+\S/u', $trim) === 1
                || preg_match('/^([-*+]|\d+\.)\s+/u', $trim) === 1
                || str_starts_with($trim, '```')
                || str_starts_with($trim, '~~~')) {
                break;
            }
            $saw = true;
            $i = $nl === false ? $len : $nl + 1;
        }
        // Prose with no following list is the section body, so a top insert stays at the top.
        if (!$saw) {
            return 0;
        }
        $rest = ltrim(substr($content, $i), "\n");
        if ($rest === '' || preg_match('/^([-*+]|\d+\.|```|~~~|#{1,6}[ \t])/u', $rest) !== 1) {
            return 0;
        }
        return $i;
    }
}
