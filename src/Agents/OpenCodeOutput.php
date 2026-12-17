<?php

declare(strict_types=1);

namespace Dashboard\Agents;

/** Pulls a diff, test text, and reported token usage out of `opencode run --format json`. */
final class OpenCodeOutput
{
    /**
     * @return array{
     *   diff: string,
     *   tests: string,
     *   text: string,
     *   steps: int,
     *   prompt_tokens: ?int,
     *   completion_tokens: ?int,
     *   total_tokens: ?int,
     *   cost_usd: ?string
     * }
     */
    public static function parse(string $stdout): array
    {
        $stdout = mb_substr($stdout, 0, 200000);
        $empty = self::blank();
        $trimmed = trim($stdout);
        if ($trimmed !== '' && ($trimmed[0] === '{' || $trimmed[0] === '[')) {
            try {
                $decoded = json_decode($trimmed, true, 32, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                $decoded = null;
            }
            if (is_array($decoded) && !array_is_list($decoded)) {
                return self::clip(self::fromObject($decoded, $empty));
            }
        }

        $parsed = $empty;
        $diff = [];
        $text = [];
        foreach (preg_split("/\r\n|\n|\r/", $stdout) ?: [] as $line) {
            $line = (string) $line;
            $decoded = null;
            if ($line !== '' && $line[0] === '{') {
                try {
                    $decoded = json_decode($line, true, 16, JSON_THROW_ON_ERROR);
                } catch (\JsonException) {
                    $decoded = null;
                }
            }
            if (is_array($decoded) && !array_is_list($decoded)) {
                $parsed = self::fromObject($decoded, $parsed);
                continue;
            }
            if (str_starts_with($line, 'diff --git') || str_starts_with($line, '+++') || str_starts_with($line, '---') || str_starts_with($line, '@@')) {
                $diff[] = $line;
                continue;
            }
            if ($diff !== [] && ($line === '' || $line[0] === '+' || $line[0] === '-' || $line[0] === ' ')) {
                $diff[] = $line;
                continue;
            }
            $text[] = $line;
        }
        if ($parsed['diff'] === '' && $diff !== []) {
            $parsed['diff'] = implode("\n", $diff);
        }
        if ($parsed['text'] === '') {
            $parsed['text'] = trim(implode("\n", $text));
        }
        if ($parsed['tests'] === '' && self::looksLikeTests($parsed['text'])) {
            $parsed['tests'] = $parsed['text'];
        }

        return self::clip($parsed);
    }

    /**
     * @param array<string, mixed> $object
     * @param array<string, mixed> $base
     * @return array<string, mixed>
     */
    private static function fromObject(array $object, array $base): array
    {
        $diff = $object['diff'] ?? $object['patch'] ?? null;
        if (is_string($diff) && $diff !== '') {
            $base['diff'] = $diff;
        }
        $tests = $object['tests'] ?? $object['test_output'] ?? $object['test'] ?? null;
        if (is_string($tests) && $tests !== '') {
            $base['tests'] = $tests;
        }
        $text = $object['text'] ?? $object['output'] ?? null;
        if (is_string($text) && trim($text) !== '') {
            $base['text'] = trim($text);
        }
        $type = (string) ($object['type'] ?? '');
        if (in_array($type, ['step', 'step_finish', 'step_start'], true)) {
            $base['steps'] = (int) $base['steps'] + 1;
        }
        if (isset($object['steps']) && is_int($object['steps']) && $object['steps'] >= 0) {
            $base['steps'] = $object['steps'];
        }
        $usage = $object['usage'] ?? $object['tokens'] ?? null;
        if (is_array($usage)) {
            $base = self::applyUsage($base, $usage);
        }
        $cost = $object['cost'] ?? $object['cost_usd'] ?? null;
        $formatted = self::money($cost);
        if ($formatted !== null) {
            $base['cost_usd'] = self::add($base['cost_usd'], $formatted);
        }

        return $base;
    }

    /**
     * @param array<string, mixed> $base
     * @param array<string, mixed> $usage
     * @return array<string, mixed>
     */
    private static function applyUsage(array $base, array $usage): array
    {
        $prompt = self::count($usage['prompt_tokens'] ?? $usage['input'] ?? null);
        $completion = self::count($usage['completion_tokens'] ?? $usage['output'] ?? null);
        $total = self::count($usage['total_tokens'] ?? $usage['total'] ?? null);
        if ($prompt !== null) {
            $base['prompt_tokens'] = (int) ($base['prompt_tokens'] ?? 0) + $prompt;
        }
        if ($completion !== null) {
            $base['completion_tokens'] = (int) ($base['completion_tokens'] ?? 0) + $completion;
        }
        if ($total !== null) {
            $base['total_tokens'] = (int) ($base['total_tokens'] ?? 0) + $total;
        } elseif ($prompt !== null || $completion !== null) {
            $base['total_tokens'] = (int) ($base['prompt_tokens'] ?? 0) + (int) ($base['completion_tokens'] ?? 0);
        }
        $cost = self::money($usage['cost_usd'] ?? $usage['cost'] ?? null);
        if ($cost !== null) {
            $base['cost_usd'] = self::add($base['cost_usd'], $cost);
        }

        return $base;
    }

    /** @return array<string, mixed> */
    private static function blank(): array
    {
        return [
            'diff'                => '',
            'tests'               => '',
            'text'                => '',
            'steps'               => 0,
            'prompt_tokens'       => null,
            'completion_tokens'   => null,
            'total_tokens'        => null,
            'cost_usd'            => null,
        ];
    }

    /**
     * @param array<string, mixed> $parsed
     * @return array<string, mixed>
     */
    private static function clip(array $parsed): array
    {
        foreach (['diff', 'tests', 'text'] as $key) {
            $parsed[$key] = mb_substr((string) $parsed[$key], 0, 12000);
        }
        $parsed['steps'] = max(0, min(100000, (int) $parsed['steps']));

        return $parsed;
    }

    private static function looksLikeTests(string $text): bool
    {
        return preg_match('/\b(PHPUnit|OK \(|FAILURES!|pytest|passed|failed)\b/', $text) === 1;
    }

    private static function count(mixed $value): ?int
    {
        if (is_int($value) && $value >= 0) {
            return $value;
        }
        if (is_string($value) && preg_match('/^\d+$/', $value) === 1) {
            return (int) $value;
        }

        return null;
    }

    private static function money(mixed $value): ?string
    {
        if (is_int($value) || is_float($value)) {
            if ($value < 0 || $value > 1000000) {
                return null;
            }

            return number_format((float) $value, 6, '.', '');
        }
        if (!is_string($value) || preg_match('/^\d+(\.\d{1,6})?$/', $value) !== 1) {
            return null;
        }
        if ((float) $value > 1000000) {
            return null;
        }

        return number_format((float) $value, 6, '.', '');
    }

    private static function add(?string $left, string $right): string
    {
        $sum = (int) round(((float) ($left ?? '0')) * 1000000) + (int) round(((float) $right) * 1000000);

        return number_format($sum / 1000000, 6, '.', '');
    }
}
