<?php

declare(strict_types=1);

namespace Dashboard\Agents;

/**
 * Reads one preflight.run.v1 bundle. The dashboard does not write that directory.
 */
final class PreflightRun
{
    public const SCHEMA = 'preflight.run.v1';

    /**
     * @return array{record: array<string, mixed>, summary: string, diff: string}|null
     */
    public static function load(string $stateDir, string $repo): ?array
    {
        $repo = basename($repo);
        if (preg_match('/^[A-Za-z0-9._-]+$/', $repo) !== 1) {
            return null;
        }
        $state = realpath($stateDir);
        if ($state === false) {
            return null;
        }
        $link = $state . '/latest-' . $repo;
        if (!is_link($link)) {
            return null;
        }
        $target = readlink($link);
        if (!is_string($target) || $target === '' || str_contains($target, "\0")) {
            return null;
        }
        if (!str_starts_with($target, '/')) {
            $target = $state . '/' . $target;
        }
        $run = realpath($target);
        if ($run === false || !str_starts_with($run, $state . DIRECTORY_SEPARATOR)) {
            return null;
        }
        $record = self::json($run . '/record.json');
        if ($record === null || ($record['schema'] ?? '') !== self::SCHEMA) {
            return null;
        }
        $summary = self::text($run . '/summary.md');
        $diff = '';
        $artifacts = $record['artifacts'] ?? null;
        if (is_array($artifacts) && is_string($artifacts['diff'] ?? null)) {
            $diff = self::text(self::contained($state, $artifacts['diff']));
        }

        return [
            'record'  => $record,
            'summary' => $summary,
            'diff'    => $diff,
        ];
    }

    /**
     * @param array<string, mixed> $record
     * @return array{code: int, out: string, err: string}
     */
    public static function asOutput(array $record, string $summary, string $diff, int $code, string $err): array
    {
        $review = is_array($record['review'] ?? null) ? $record['review'] : [];
        $tokens = is_array($review['tokens'] ?? null) ? $review['tokens'] : [];
        $out = [
            'steps' => (int) ($review['tool_calls'] ?? 0),
            'usage' => [
                'prompt_tokens'     => (int) ($tokens['input'] ?? 0),
                'completion_tokens' => (int) ($tokens['output'] ?? 0),
            ],
            'cost' => $review['cost_usd'] ?? 0,
            'text' => $summary,
            'diff' => $diff,
        ];
        $encoded = json_encode($out);
        if (!is_string($encoded)) {
            $encoded = '';
        }
        if (($record['schema'] ?? '') !== self::SCHEMA && $code === 0) {
            $code = 4;
            $err = trim($err . ' Preflight did not write preflight.run.v1.');
        }

        return ['code' => $code, 'out' => $encoded, 'err' => $err];
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function json(string $path): ?array
    {
        $text = self::text($path);
        if ($text === '') {
            return null;
        }
        $decoded = json_decode($text, true);

        return is_array($decoded) ? $decoded : null;
    }

    private static function text(string $path): string
    {
        if ($path === '' || !is_file($path)) {
            return '';
        }
        $raw = file_get_contents($path);

        return is_string($raw) ? mb_substr($raw, 0, 12000) : '';
    }

    private static function contained(string $state, string $path): string
    {
        if ($path === '' || str_contains($path, "\0")) {
            return '';
        }
        $real = realpath($path);
        if ($real === false || !str_starts_with($real, $state . DIRECTORY_SEPARATOR)) {
            return '';
        }

        return $real;
    }
}
