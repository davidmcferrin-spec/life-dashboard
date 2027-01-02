<?php

declare(strict_types=1);

namespace Dashboard\Health;

use Dashboard\DB\Database;
use Dashboard\Support\Clock;
use Dashboard\Support\ValidationException;

/**
 * One daily value per health metric. Widget keys, life seeds, and fitness
 * log fields resolve here so those surfaces do not keep a second copy.
 */
final class HealthCanonical
{
    public const LB_PER_KG = 2.2046226218;

    /** @var array<string, array{metric: string, unit: string, scale: float}> */
    public const KEYS = [
        'water_ml' => ['metric' => 'hydration', 'unit' => 'ml', 'scale' => 1.0],
        'hydration' => ['metric' => 'hydration', 'unit' => 'ml', 'scale' => 1.0],
        'steps' => ['metric' => 'steps', 'unit' => 'count', 'scale' => 1.0],
        'sleep_hours' => ['metric' => 'sleep', 'unit' => 'min', 'scale' => 60.0],
        'sleep' => ['metric' => 'sleep', 'unit' => 'min', 'scale' => 1.0],
        'exercise_min' => ['metric' => 'exercise_min', 'unit' => 'min', 'scale' => 1.0],
        'weight' => ['metric' => 'body', 'unit' => 'lb', 'scale' => 1.0],
        'body' => ['metric' => 'body', 'unit' => 'lb', 'scale' => 1.0],
        'hrv' => ['metric' => 'hrv', 'unit' => 'ms', 'scale' => 1.0],
        'hrv_ms' => ['metric' => 'hrv', 'unit' => 'ms', 'scale' => 1.0],
        'resting_hr' => ['metric' => 'resting_hr', 'unit' => 'bpm', 'scale' => 1.0],
        'rhr_bpm' => ['metric' => 'resting_hr', 'unit' => 'bpm', 'scale' => 1.0],
        'protein_g' => ['metric' => 'protein_g', 'unit' => 'g', 'scale' => 1.0],
    ];

    public function __construct(
        private readonly Database $db,
        private readonly Clock $clock,
        private readonly ?HealthService $health = null,
    ) {}

    /**
     * @param array<string, mixed> $metric
     * @return array{metric: string, unit: string, scale: float}|null
     */
    public static function forMetric(array $metric): ?array
    {
        $key = (string) ($metric['key'] ?? '');
        $map = self::KEYS[$key] ?? null;
        if ($map === null) {
            return null;
        }
        if ($key === 'exercise_min' && ($metric['kind'] ?? '') === 'duration') {
            $map['scale'] = 1 / 60;
        }
        if (in_array($key, ['weight', 'body'], true) && strtolower((string) ($metric['unit'] ?? 'lb')) === 'kg') {
            $map['scale'] = self::LB_PER_KG;
        }
        if ($key === 'sleep' && in_array(strtolower((string) ($metric['unit'] ?? '')), ['h', 'hr', 'hours'], true)) {
            $map['scale'] = 60.0;
        }

        return $map;
    }

    public static function isHealthKey(string $key): bool
    {
        return isset(self::KEYS[$key]);
    }

    /**
     * Health-backed datapoints use the negated health_points id so they never
     * share an id with a row in datapoints.
     */
    public static function datapointId(int $healthPointId): int
    {
        return $healthPointId > 0 ? -$healthPointId : 0;
    }

    public static function healthPointId(int $datapointId): ?int
    {
        return $datapointId < 0 ? -$datapointId : null;
    }

    public function put(
        int $userId,
        string $metric,
        string $day,
        float $value,
        string $unit,
        string $authority = 'manual',
        ?string $note = null,
        ?string $dedupe = null,
    ): void {
        if (!in_array($metric, HealthKinds::METRICS, true)) {
            throw ValidationException::withFields(['metric' => 'Unknown metric.']);
        }
        $day = $this->day($day);
        $dedupe = $dedupe ?? ('manual:' . $metric . ':' . $day);
        $this->health()->store($userId, [[
            'metric' => $metric,
            'day' => $day,
            'value' => $value,
            'unit' => $unit !== '' ? $unit : HealthKinds::unitForMetric($metric),
            'authority' => $authority,
            'note' => $note,
            'dedupe_key' => $dedupe,
            'provenance' => [
                'provider' => $authority,
                'source' => 'life-dashboard',
                'observed_at' => gmdate('Y-m-d H:i:s'),
            ],
        ]], []);
    }

    public function add(int $userId, string $metric, string $day, float $amount, string $unit): float
    {
        $current = $this->value($userId, $metric, $day) ?? 0.0;
        $next = max(0.0, $current + $amount);
        $this->put($userId, $metric, $day, $next, $unit);

        return $next;
    }

    public function value(int $userId, string $metric, string $day): ?float
    {
        $winner = $this->winner($userId, $metric, $day);

        return $winner === null ? null : (float) $winner['value'];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function winner(int $userId, string $metric, string $day): ?array
    {
        $rows = $this->db->fetchAll(
            'SELECT id, metric, day, value, unit, authority, origin_pkg, provenance, note, dedupe_key
             FROM health_points
             WHERE user_id = ? AND metric = ? AND day = ? AND value IS NOT NULL
             ORDER BY id',
            [$userId, $metric, $day]
        );
        $chosen = null;
        foreach ($rows as $row) {
            if ($chosen === null || Authority::beats($metric, (string) $row['authority'], (string) $chosen['authority'])) {
                $chosen = $row;
            }
        }

        return $chosen;
    }

    /**
     * @return array<string, float>
     */
    public function valuesByDate(int $userId, string $metric, string $from, string $to): array
    {
        $rows = $this->db->fetchAll(
            'SELECT day, value, authority FROM health_points
             WHERE user_id = ? AND metric = ? AND day >= ? AND day <= ? AND value IS NOT NULL
             ORDER BY day, id',
            [$userId, $metric, $from, $to]
        );
        $chosen = [];
        foreach ($rows as $row) {
            $day = (string) $row['day'];
            if (!isset($chosen[$day]) || Authority::beats($metric, (string) $row['authority'], (string) $chosen[$day]['authority'])) {
                $chosen[$day] = $row;
            }
        }
        $out = [];
        foreach ($chosen as $day => $row) {
            $out[$day] = (float) $row['value'];
        }

        return $out;
    }

    /**
     * Latest winning value on or before $asOf, with the day it was recorded.
     *
     * @return array{day: string, value: float, unit: string, authority: string}|null
     */
    public function latest(int $userId, string $metric, ?string $asOf = null): ?array
    {
        $asOf = $asOf ?? $this->clock->today();
        $row = $this->db->fetchOne(
            'SELECT day FROM health_points
             WHERE user_id = ? AND metric = ? AND day <= ? AND value IS NOT NULL
             ORDER BY day DESC LIMIT 1',
            [$userId, $metric, $asOf]
        );
        if ($row === null) {
            return null;
        }
        $winner = $this->winner($userId, $metric, (string) $row['day']);
        if ($winner === null) {
            return null;
        }

        return [
            'day' => (string) $winner['day'],
            'value' => (float) $winner['value'],
            'unit' => (string) $winner['unit'],
            'authority' => (string) $winner['authority'],
        ];
    }

    /**
     * @param array<string, mixed> $metric
     * @return array<string, mixed>
     */
    public function recordMapped(int $userId, array $metric, array $map, float $displayValue, string $day, string $source, ?string $note, ?string $dedupe): array
    {
        $stored = $displayValue * $map['scale'];
        $previous = $this->displayValue($userId, $map, $day);
        $this->put($userId, $map['metric'], $day, $stored, $map['unit'], 'manual', $note, 'manual:' . $map['metric'] . ':' . $day);

        return $this->asDatapoint($userId, $metric, $map, $day, $source, $note, $dedupe, $previous);
    }

    /**
     * @param array<string, mixed> $metric
     * @param array{metric: string, unit: string, scale: float} $map
     * @return array<string, mixed>
     */
    public function addMapped(int $userId, array $metric, array $map, float $displayAmount, string $day, string $source, string $dedupe): array
    {
        $current = $this->displayValue($userId, $map, $day) ?? 0.0;
        $next = max(0.0, $current + $displayAmount);
        $this->put($userId, $map['metric'], $day, $next * $map['scale'], $map['unit']);

        return $this->asDatapoint($userId, $metric, $map, $day, $source, null, $dedupe, $current);
    }

    /**
     * @param array<string, mixed> $metric
     * @param array{metric: string, unit: string, scale: float} $map
     */
    public function displayValue(int $userId, array $map, string $day): ?float
    {
        $raw = $this->value($userId, $map['metric'], $day);
        if ($raw === null) {
            return null;
        }

        return $map['scale'] == 0.0 ? $raw : $raw / $map['scale'];
    }

    /**
     * @param array<string, mixed> $metric
     * @param array{metric: string, unit: string, scale: float} $map
     * @return list<array<string, mixed>>
     */
    public function listMapped(int $userId, array $metric, array $map, ?string $from, ?string $to, int $limit): array
    {
        $from = $from ?: '1970-01-01';
        $to = $to ?: $this->clock->today();
        $values = $this->valuesByDate($userId, $map['metric'], $from, $to);
        krsort($values);
        $out = [];
        foreach ($values as $day => $raw) {
            $winner = $this->winner($userId, $map['metric'], $day);
            $out[] = $this->asDatapoint(
                $userId,
                $metric,
                $map,
                $day,
                (string) ($winner['authority'] ?? 'manual'),
                isset($winner['note']) && $winner['note'] !== null ? (string) $winner['note'] : null,
                $this->displayDedupe((string) ($metric['key'] ?? ''), $day),
                null,
                $raw / $map['scale']
            );
            if (count($out) >= $limit) {
                break;
            }
        }

        return $out;
    }

    public function displayDedupe(string $key, string $day): string
    {
        if ($key === 'water_ml') {
            return 'water:' . $day;
        }
        if ($key !== '') {
            return $key . ':' . $day;
        }

        return 'manual:' . $day;
    }

    /**
     * @param array<string, mixed> $metric
     * @param array{metric: string, unit: string, scale: float} $map
     * @return array<string, mixed>
     */
    private function asDatapoint(
        int $userId,
        array $metric,
        array $map,
        string $day,
        string $source,
        ?string $note,
        ?string $dedupe,
        ?float $previous,
        ?float $display = null,
    ): array {
        $value = $display ?? $this->displayValue($userId, $map, $day) ?? 0.0;
        $winner = $this->winner($userId, $map['metric'], $day);

        return [
            'id' => self::datapointId((int) ($winner['id'] ?? 0)),
            'metric_id' => (int) ($metric['id'] ?? 0),
            'ts' => $day . ' 12:00:00',
            'date' => $day,
            'value' => $value,
            'note' => $note,
            'source' => in_array($source, ['manual', 'widget', 'api', 'ai', 'integration', 'import'], true) ? $source : 'manual',
            'dedupe_key' => $dedupe ?? $this->displayDedupe((string) ($metric['key'] ?? ''), $day),
            'meta' => [],
            'replaced' => $previous !== null,
            'previous' => $previous === null ? null : ['value' => $previous],
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function point(int $userId, int $id): ?array
    {
        return $this->db->fetchOne(
            'SELECT id, metric, day, value, unit, authority, origin_pkg, provenance, note, dedupe_key
             FROM health_points
             WHERE id = ? AND user_id = ?',
            [$id, $userId]
        );
    }

    public function deleteManual(int $userId, int $id): bool
    {
        $row = $this->point($userId, $id);
        if ($row === null || !str_starts_with((string) $row['dedupe_key'], 'manual:')) {
            return false;
        }
        $this->db->execute('DELETE FROM health_points WHERE id = ? AND user_id = ?', [$id, $userId]);
        $this->health()->rebuildDays($userId, [(string) $row['day']]);

        return true;
    }

    public function deleteManualDay(int $userId, string $metric, string $day): int
    {
        $day = $this->day($day);
        $n = $this->db->execute(
            'DELETE FROM health_points
             WHERE user_id = ? AND metric = ? AND day = ? AND dedupe_key LIKE ?',
            [$userId, $metric, $day, 'manual:%']
        );
        if ($n > 0) {
            $this->health()->rebuildDays($userId, [$day]);
        }

        return $n;
    }

    private function health(): HealthService
    {
        return $this->health ?? new HealthService($this->db, $this->clock);
    }

    private function day(string $day): string
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $day) !== 1) {
            throw ValidationException::withFields(['day' => 'Use YYYY-MM-DD.']);
        }

        return $day;
    }
}
