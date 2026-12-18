<?php

declare(strict_types=1);

namespace Dashboard\Agents;

use Dashboard\Support\ValidationException;

/** Recent agent runs and the token and cost totals beside them. */
final class AgentActivity
{
    public const SOURCES = ['hermes', 'opencode', 'openclaw', 'ollama', 'mcp'];

    public const KINDS = ['chat', 'code', 'review', 'preflight', 'generate'];

    public const STATUSES = ['running', 'completed', 'failed', 'cancelled'];

    public function __construct(private readonly AgentLedger $ledger) {}

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function record(int $userId, array $input): array
    {
        $source = (string) ($input['source'] ?? '');
        $kind = (string) ($input['kind'] ?? '');
        $status = (string) ($input['status'] ?? '');
        if (!in_array($source, self::SOURCES, true)) {
            throw ValidationException::withFields(['source' => 'Unknown source.']);
        }
        if (!in_array($kind, self::KINDS, true)) {
            throw ValidationException::withFields(['kind' => 'Unknown kind.']);
        }
        if (!in_array($status, self::STATUSES, true)) {
            throw ValidationException::withFields(['status' => 'Unknown status.']);
        }
        $external = $input['external_id'] ?? null;
        if ($external !== null && $external !== '') {
            $external = (string) $external;
            if (preg_match('/^[A-Za-z0-9_.:-]{1,80}$/', $external) !== 1) {
                throw ValidationException::withFields(['external_id' => 'That id is not valid.']);
            }
        } else {
            $external = null;
        }
        $row = [
            'source'              => $source,
            'kind'                => $kind,
            'title'               => self::line($input['title'] ?? '', 200),
            'provider'            => self::line($input['provider'] ?? '', 40),
            'model'               => self::line($input['model'] ?? '', 161),
            'status'              => $status,
            'steps'               => self::bounded($input['steps'] ?? 0, 100000, 'steps'),
            'duration_ms'         => self::bounded($input['duration_ms'] ?? 0, 86400000, 'duration_ms'),
            'prompt_tokens'       => self::optionalCount($input['prompt_tokens'] ?? null, 'prompt_tokens'),
            'completion_tokens'   => self::optionalCount($input['completion_tokens'] ?? null, 'completion_tokens'),
            'total_tokens'        => self::optionalCount($input['total_tokens'] ?? null, 'total_tokens'),
            'cost_usd'            => self::cost($input['cost_usd'] ?? null),
            'detail'              => self::line($input['detail'] ?? '', 2000),
            'external_id'         => $external,
        ];
        if ($row['total_tokens'] === null && ($row['prompt_tokens'] !== null || $row['completion_tokens'] !== null)) {
            $row['total_tokens'] = (int) ($row['prompt_tokens'] ?? 0) + (int) ($row['completion_tokens'] ?? 0);
        }

        return self::publicRun($this->ledger->insertRun($userId, $row));
    }

    /**
     * @return array{runs: list<array<string, mixed>>, totals: array<string, mixed>}
     */
    public function list(int $userId, int $limit): array
    {
        if ($limit < 1 || $limit > 50) {
            throw ValidationException::withFields(['limit' => 'Limit must be from 1 to 50.']);
        }
        $runs = [];
        foreach ($this->ledger->listRuns($userId, $limit) as $row) {
            $runs[] = self::publicRun($row);
        }

        return [
            'runs'   => $runs,
            'totals' => $this->ledger->totals($userId),
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public static function publicRun(array $row): array
    {
        $cost = $row['cost_usd'] ?? null;

        return [
            'id'                 => (int) ($row['id'] ?? 0),
            'source'             => (string) ($row['source'] ?? ''),
            'kind'               => (string) ($row['kind'] ?? ''),
            'title'              => (string) ($row['title'] ?? ''),
            'provider'           => (string) ($row['provider'] ?? ''),
            'model'              => (string) ($row['model'] ?? ''),
            'status'             => (string) ($row['status'] ?? ''),
            'steps'              => (int) ($row['steps'] ?? 0),
            'duration_ms'        => (int) ($row['duration_ms'] ?? 0),
            'prompt_tokens'      => self::nullableInt($row['prompt_tokens'] ?? null),
            'completion_tokens'  => self::nullableInt($row['completion_tokens'] ?? null),
            'total_tokens'       => self::nullableInt($row['total_tokens'] ?? null),
            'cost_usd'           => $cost === null || $cost === '' ? null : number_format((float) $cost, 6, '.', ''),
            'detail'             => (string) ($row['detail'] ?? ''),
            'external_id'        => isset($row['external_id']) && $row['external_id'] !== '' ? (string) $row['external_id'] : null,
            'created_at'         => (string) ($row['created_at'] ?? ''),
        ];
    }

    private static function line(mixed $value, int $max): string
    {
        $text = trim(str_replace(["\r", "\n", "\0"], ' ', (string) $value));

        return mb_substr($text, 0, $max);
    }

    private static function bounded(mixed $value, int $max, string $field): int
    {
        if (is_string($value) && preg_match('/^\d+$/', $value) === 1) {
            $value = (int) $value;
        }
        if (!is_int($value) || $value < 0 || $value > $max) {
            throw ValidationException::withFields([$field => $field . ' is out of range.']);
        }

        return $value;
    }

    private static function optionalCount(mixed $value, string $field): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        return self::bounded($value, 100000000, $field);
    }

    private static function cost(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (is_int($value) || is_float($value)) {
            if ($value < 0 || $value > 1000000) {
                throw ValidationException::withFields(['cost_usd' => 'Cost cannot be negative.']);
            }

            return number_format((float) $value, 6, '.', '');
        }
        if (!is_string($value) || preg_match('/^\d+(\.\d{1,6})?$/', $value) !== 1) {
            throw ValidationException::withFields(['cost_usd' => 'Cost must be a positive amount.']);
        }
        if ((float) $value > 1000000) {
            throw ValidationException::withFields(['cost_usd' => 'Cost is too large.']);
        }

        return number_format((float) $value, 6, '.', '');
    }

    private static function nullableInt(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        return (int) $value;
    }
}
