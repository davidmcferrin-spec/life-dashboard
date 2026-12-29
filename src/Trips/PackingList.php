<?php

declare(strict_types=1);

namespace Dashboard\Trips;

/**
 * The checkboxes under "# Packing" on a trip's vault page.
 * The page is the only copy, so the vault and Travel always agree.
 */
final class PackingList
{
    private const ITEM = '/^(\s*[-*]\s+\[)([ xX])(\]\s+)(.+?)\s*$/';

    /**
     * @return list<array{line: int, text: string, done: bool}>
     */
    public static function read(string $body): array
    {
        $items = [];
        foreach (self::section($body) as $number => $line) {
            if (preg_match(self::ITEM, $line, $m) === 1) {
                $items[] = ['line' => $number, 'text' => $m[4], 'done' => strtolower($m[2]) === 'x'];
            }
        }

        return $items;
    }

    /**
     * Checks one item. The text has to match the line, so an edit in between is caught.
     */
    public static function mark(string $body, int $line, string $text, bool $done): ?string
    {
        $lines = explode("\n", $body);
        if (!array_key_exists($line, self::section($body)) || preg_match(self::ITEM, $lines[$line], $m) !== 1 || $m[4] !== trim($text)) {
            return null;
        }
        $lines[$line] = $m[1] . ($done ? 'x' : ' ') . $m[3] . $m[4];

        return implode("\n", $lines);
    }

    /**
     * The one item with this text, upper and lower case alike.
     * Null when there is none, or when two items share it.
     *
     * @return array{line: int, text: string, done: bool}|null
     */
    public static function find(string $body, string $text): ?array
    {
        $want = mb_strtolower(trim($text));
        $hits = array_values(array_filter(
            self::read($body),
            static fn (array $item): bool => mb_strtolower($item['text']) === $want
        ));

        return count($hits) === 1 ? $hits[0] : null;
    }

    /**
     * Adds items at the end of the section, and the section when the page has none.
     *
     * @param list<string> $texts
     */
    public static function add(string $body, array $texts): string
    {
        $new = [];
        foreach ($texts as $text) {
            $text = trim((string) preg_replace('/\s+/', ' ', $text));
            if ($text !== '') {
                $new[] = '- [ ] ' . mb_substr($text, 0, 200);
            }
        }
        if ($new === []) {
            return $body;
        }
        $lines = explode("\n", $body);
        $section = self::section($body);
        $heading = self::heading($lines);
        if ($heading === null) {
            return rtrim($body) . "\n\n# Packing\n\n" . implode("\n", $new) . "\n";
        }
        $at = $heading;
        foreach ($section as $number => $line) {
            if (trim($line) !== '') {
                $at = $number;
            }
        }
        array_splice($lines, $at + 1, 0, $at === $heading ? array_merge([''], $new) : $new);

        return implode("\n", $lines);
    }

    /**
     * @return array<int, string> line number to line, the heading left out
     */
    private static function section(string $body): array
    {
        $lines = explode("\n", $body);
        $start = self::heading($lines);
        if ($start === null) {
            return [];
        }
        $level = strspn($lines[$start], '#');
        $out = [];
        for ($i = $start + 1, $n = count($lines); $i < $n; $i++) {
            if (preg_match('/^(#{1,6})\s/', $lines[$i], $m) === 1 && strlen($m[1]) <= $level) {
                break;
            }
            $out[$i] = $lines[$i];
        }

        return $out;
    }

    /**
     * @param list<string> $lines
     */
    private static function heading(array $lines): ?int
    {
        foreach ($lines as $i => $line) {
            if (preg_match('/^#{1,6}\s+packing\b/i', $line) === 1) {
                return $i;
            }
        }

        return null;
    }
}
