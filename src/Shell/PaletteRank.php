<?php

declare(strict_types=1);

namespace Dashboard\Shell;

/**
 * How well a page or setting answers what was typed. Zero means leave it out.
 */
final class PaletteRank
{
    /** Words that say what to do, not where to go. */
    private const FILLER = [
        'a', 'an', 'and', 'any', 'are', 'can', 'do', 'for', 'go', 'have', 'how', 'i', 'in', 'is', 'it', 'me', 'my',
        'of', 'on', 'open', 'page', 'settings', 'setting', 'show', 'tell', 'the', 'to', 'was', 'what', 'whats',
        'when', 'where', 'which', 'who', 'why', 'with', 's',
    ];

    public static function score(string $label, string $extra, string $q): int
    {
        $q = self::flat($q);
        if ($q === '') {
            return 1;
        }
        $label = self::flat($label);
        if ($label === $q) {
            return 100;
        }
        if (str_starts_with($label, $q)) {
            return 80;
        }
        if (str_contains(' ' . $label, ' ' . $q)) {
            return 70;
        }
        $words = self::words($q);
        if ($words === []) {
            return 0;
        }
        $names = explode(' ', $label);
        $hits = 0;
        foreach ($words as $word) {
            foreach ($names as $name) {
                if ($name === $word || (strlen($word) >= 3 && str_starts_with($name, $word))) {
                    $hits++;
                    break;
                }
            }
        }
        if ($hits > 0) {
            return 30 + (int) round(($hits / count($words)) * 30);
        }
        // A group name ("finance") lists its pages, but only when it is the whole query.
        if (count($words) === 1 && strlen($words[0]) >= 4 && in_array($words[0], explode(' ', self::flat($extra)), true)) {
            return 10;
        }

        return 0;
    }

    /**
     * @param list<string> $terms
     */
    public static function mentions(string $q, array $terms): bool
    {
        return array_intersect(explode(' ', self::flat($q)), $terms) !== [];
    }

    /**
     * @return list<string>
     */
    private static function words(string $q): array
    {
        return array_values(array_filter(
            explode(' ', $q),
            static fn (string $word): bool => strlen($word) >= 2 && !in_array($word, self::FILLER, true)
        ));
    }

    private static function flat(string $text): string
    {
        return trim((string) preg_replace('/[^a-z0-9]+/', ' ', mb_strtolower($text)));
    }
}
