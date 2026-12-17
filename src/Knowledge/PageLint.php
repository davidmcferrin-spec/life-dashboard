<?php

declare(strict_types=1);

namespace Dashboard\Knowledge;

/**
 * Save-time checks. Flags are returned to the caller. The body is not rewritten.
 */
final class PageLint
{
    /**
     * @param list<array<string, mixed>> $links
     * @return list<array{code: string, message: string, excerpt: string}>
     */
    public static function flags(string $body, array $links = []): array
    {
        $flags = [];
        $prose = self::withoutCode($body);
        if (preg_match_all(
            '/(?:\d+|(?:Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Sept|Oct|Nov|Dec)[a-z]*)\s+ind\d/i',
            $prose,
            $matches
        )) {
            $seen = [];
            foreach ($matches[0] as $hit) {
                if (isset($seen[$hit])) {
                    continue;
                }
                $seen[$hit] = true;
                $flags[] = [
                    'code'    => 'inserted_ind',
                    'message' => 'A date or number contains " ind", which looks like a corrupted digit. The page was not rewritten.',
                    'excerpt' => $hit,
                ];
                if (count($flags) >= 8) {
                    break;
                }
            }
        }

        $reported = [];
        foreach ($links as $link) {
            if (!is_array($link)) {
                continue;
            }
            if (array_key_exists('id', $link) && $link['id'] !== null && $link['id'] !== '') {
                continue;
            }
            $title = trim((string) ($link['title'] ?? ''));
            if ($title === '') {
                continue;
            }
            $key = mb_strtolower($title);
            if (isset($reported[$key])) {
                continue;
            }
            $reported[$key] = true;
            $flags[] = [
                'code'    => 'broken_wikilink',
                'message' => '[[' . $title . ']] does not resolve to a page (link id is null). The page was not rewritten.',
                'excerpt' => '[[' . $title . ']]',
            ];
        }
        if (preg_match_all('/\[\[(\s*|null)(?:[#|][^\]]*)?\]\]/i', $prose, $nulls)) {
            foreach ($nulls[0] as $hit) {
                $excerpt = $hit;
                if (isset($reported[mb_strtolower(trim($hit, '[]'))])) {
                    continue;
                }
                $flags[] = [
                    'code'    => 'broken_wikilink',
                    'message' => 'A wikilink has no page id. The page was not rewritten.',
                    'excerpt' => $excerpt,
                ];
            }
        }

        return $flags;
    }

    private static function withoutCode(string $body): string
    {
        $lines = explode("\n", $body);
        $out = '';
        $inFence = false;
        $fence = '';
        foreach ($lines as $line) {
            if (preg_match('/^(```+|~~~+)/', $line, $mark) === 1) {
                $token = $mark[1][0];
                if (!$inFence) {
                    $inFence = true;
                    $fence = $token;
                } elseif ($fence === $token) {
                    $inFence = false;
                }
                $out .= "\n";
                continue;
            }
            if ($inFence) {
                $out .= "\n";
                continue;
            }
            $bare = preg_replace('/`[^`]*`/', ' ', $line);
            $out .= (is_string($bare) ? $bare : $line) . "\n";
        }

        return $out;
    }
}
