<?php

declare(strict_types=1);

namespace Dashboard\Agents;

/** Pulls a diff, reply, tool errors, and token usage out of `opencode run --format json`. */
final class OpenCodeOutput
{
    /**
     * @return array{
     *   diff: string,
     *   tests: string,
     *   text: string,
     *   tool_output: string,
     *   tool_errors: string,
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
                return self::clip(self::collapse(self::fromObject($decoded, $empty)));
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
                    $decoded = json_decode($line, true, 64, JSON_THROW_ON_ERROR);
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
        $parsed = self::collapse($parsed);
        if ($parsed['tests'] === '' && self::looksLikeTests((string) $parsed['text'])) {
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
        $part = $object['part'] ?? null;
        $partType = is_array($part) ? (string) ($part['type'] ?? '') : '';
        if (self::isStep($type) || (!self::isStep($type) && self::isStep($partType))) {
            $base['steps'] = (int) $base['steps'] + 1;
        }
        if (isset($object['steps']) && is_int($object['steps']) && $object['steps'] >= 0) {
            $base['steps'] = $object['steps'];
        }
        $sawUsage = false;
        $usage = $object['usage'] ?? $object['tokens'] ?? null;
        if (is_array($usage)) {
            $base = self::applyUsage($base, $usage);
            $sawUsage = true;
        }
        $sawCost = array_key_exists('cost', $object) || array_key_exists('cost_usd', $object);
        $cost = $object['cost'] ?? $object['cost_usd'] ?? null;
        $formatted = self::money($cost);
        if ($formatted !== null) {
            $base['cost_usd'] = self::add($base['cost_usd'], $formatted);
        }
        if (is_array($part) && !array_is_list($part)) {
            $base = self::applyPart($base, $type !== '' ? $type : $partType, $part, $sawUsage, $sawCost);
        }

        return $base;
    }

    /**
     * @param array<string, mixed> $base
     * @param array<string, mixed> $part
     * @return array<string, mixed>
     */
    private static function applyPart(array $base, string $type, array $part, bool $sawUsage, bool $sawCost): array
    {
        $partType = (string) ($part['type'] ?? $type);
        if ($type === 'text' || $partType === 'text') {
            $text = $part['text'] ?? null;
            if (is_string($text) && trim($text) !== '') {
                $base = self::rememberText($base, $part, trim($text));
            }
        }
        if (in_array($type, ['tool_use', 'tool', 'tool_result'], true) || in_array($partType, ['tool', 'tool_use', 'tool_result'], true)) {
            $state = $part['state'] ?? null;
            if (is_array($state) && !array_is_list($state)) {
                $base = self::applyTool($base, $part, $state);
            }
        }
        if (!$sawUsage) {
            $usage = $part['tokens'] ?? $part['usage'] ?? null;
            if (is_array($usage)) {
                $base = self::applyUsage($base, $usage);
            }
        }
        if (!$sawCost) {
            $formatted = self::money($part['cost'] ?? $part['cost_usd'] ?? null);
            if ($formatted !== null) {
                $base['cost_usd'] = self::add($base['cost_usd'], $formatted);
            }
        }

        return $base;
    }

    /**
     * Later events for the same part id replace the text, because OpenCode resends the whole part.
     *
     * @param array<string, mixed> $base
     * @param array<string, mixed> $part
     * @return array<string, mixed>
     */
    private static function rememberText(array $base, array $part, string $text): array
    {
        $id = $part['id'] ?? null;
        if (is_string($id) && $id !== '') {
            if (!isset($base['text_by_id'][$id])) {
                $base['text_order'][] = $id;
            }
            $base['text_by_id'][$id] = $text;

            return $base;
        }
        $current = (string) $base['text'];
        if ($current === '' || str_starts_with($text, $current)) {
            $base['text'] = $text;
        } elseif (!str_contains($current, $text)) {
            $base['text'] = $current . "\n" . $text;
        }

        return $base;
    }

    /**
     * @param array<string, mixed> $base
     * @param array<string, mixed> $part
     * @param array<string, mixed> $state
     * @return array<string, mixed>
     */
    private static function applyTool(array $base, array $part, array $state): array
    {
        $id = $part['id'] ?? $part['callID'] ?? null;
        if (!is_string($id) || $id === '') {
            $base['tool_seq'] = (int) ($base['tool_seq'] ?? 0) + 1;
            $id = 'anon' . $base['tool_seq'];
        }
        $tool = $part['tool'] ?? 'tool';
        $tool = is_string($tool) ? trim(str_replace(["\r", "\n", "\0"], ' ', $tool)) : 'tool';
        if ($tool === '') {
            $tool = 'tool';
        }
        $tool = mb_substr($tool, 0, 40);
        $status = (string) ($state['status'] ?? '');
        $error = self::toolMessage($state['error'] ?? null);
        if ($status === 'error' || $error !== '') {
            $base['tool_errors_by_id'][$id] = $tool . ': ' . ($error !== '' ? $error : 'failed');
        } elseif ($status === 'completed') {
            unset($base['tool_errors_by_id'][$id]);
        }
        $output = self::toolMessage($state['output'] ?? null);
        if ($output !== '' && ($status === '' || $status === 'completed' || $status === 'error')) {
            $base['tool_output_by_id'][$id] = $tool . ': ' . $output;
        }

        return $base;
    }

    private static function toolMessage(mixed $value): string
    {
        if (is_array($value)) {
            $value = $value['message'] ?? $value['error'] ?? '';
        }
        if (!is_string($value)) {
            return '';
        }

        return trim(str_replace("\0", '', $value));
    }

    private static function isStep(string $type): bool
    {
        return in_array($type, ['step', 'step_finish', 'step_start', 'step-finish', 'step-start'], true);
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
            'tool_output'         => '',
            'tool_errors'         => '',
            'text_order'          => [],
            'text_by_id'          => [],
            'tool_output_by_id'   => [],
            'tool_errors_by_id'   => [],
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
        foreach (['diff', 'tests', 'text', 'tool_output', 'tool_errors'] as $key) {
            $parsed[$key] = mb_substr((string) ($parsed[$key] ?? ''), 0, 12000);
        }
        $parsed['steps'] = max(0, min(100000, (int) $parsed['steps']));
        unset(
            $parsed['text_order'],
            $parsed['text_by_id'],
            $parsed['tool_output_by_id'],
            $parsed['tool_errors_by_id'],
            $parsed['tool_seq']
        );

        return $parsed;
    }

    /**
     * @param array<string, mixed> $parsed
     * @return array<string, mixed>
     */
    private static function collapse(array $parsed): array
    {
        $order = $parsed['text_order'] ?? [];
        $byId = $parsed['text_by_id'] ?? [];
        if (is_array($order) && is_array($byId) && $order !== []) {
            $chunks = [];
            foreach ($order as $id) {
                $chunk = $byId[$id] ?? '';
                if (is_string($chunk) && $chunk !== '') {
                    $chunks[] = $chunk;
                }
            }
            $joined = trim(implode("\n", $chunks));
            if ($joined !== '') {
                $parsed['text'] = $joined;
            }
        }
        $outputs = [];
        foreach (is_array($parsed['tool_output_by_id'] ?? null) ? $parsed['tool_output_by_id'] : [] as $line) {
            if (is_string($line) && $line !== '') {
                $outputs[] = $line;
            }
        }
        if ($outputs !== []) {
            $parsed['tool_output'] = implode("\n", $outputs);
        }
        $errors = [];
        foreach (is_array($parsed['tool_errors_by_id'] ?? null) ? $parsed['tool_errors_by_id'] : [] as $line) {
            if (is_string($line) && $line !== '') {
                $errors[] = $line;
            }
        }
        if ($errors !== []) {
            $parsed['tool_errors'] = implode("\n", $errors);
        }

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
