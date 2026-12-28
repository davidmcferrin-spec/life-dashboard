<?php

declare(strict_types=1);

namespace Dashboard\Health;

use Dashboard\DB\Database;
use Dashboard\Support\Clock;
use Dashboard\Support\ValidationException;

/**
 * Latest known metrics and one calendar day of stored health rows.
 */
final class HealthDays
{
    public function __construct(
        private readonly Database $db,
        private readonly Clock $clock,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function latest(int $userId): array
    {
        $canonical = new HealthCanonical($this->db, $this->clock);
        $metrics = [];
        $have = [];
        foreach (HealthKinds::METRICS as $metric) {
            if ($metric === 'meal') {
                continue;
            }
            $row = $canonical->latest($userId, $metric);
            if ($row === null) {
                continue;
            }
            $have[$metric] = true;
            $metrics[] = [
                'metric' => $metric,
                'value' => $row['value'],
                'unit' => $row['unit'] !== '' ? $row['unit'] : HealthKinds::unitForMetric($metric),
                'day' => $row['day'],
                'authority' => $row['authority'],
            ];
        }
        foreach ($this->dailyLatest($userId, $this->clock->today()) as $row) {
            if (isset($have[$row['metric']])) {
                continue;
            }
            $metrics[] = $row;
        }

        return [
            'today' => $this->clock->today(),
            'units' => $this->units($userId),
            'metrics' => $metrics,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function listDays(int $userId, int $limit = 30, ?string $before = null): array
    {
        $limit = max(1, min(90, $limit));
        $before = $before === null || $before === '' ? null : $this->parseDay($before, 'before');
        $sql = 'SELECT day FROM (
                    SELECT day FROM health_daily WHERE user_id = ?
                    UNION
                    SELECT day FROM health_points WHERE user_id = ? AND value IS NOT NULL
                    UNION
                    SELECT (started_at + (COALESCE(zone_offset_minutes, 0) * INTERVAL \'1 minute\'))::date AS day FROM health_workouts WHERE user_id = ?
                    UNION
                    SELECT (started_at + (zone_offset_minutes * INTERVAL \'1 minute\'))::date AS day
                    FROM health_samples WHERE user_id = ? AND kind IN (\'exercise\', \'mindfulness\')
                ) days';
        $params = [$userId, $userId, $userId, $userId];
        if ($before !== null) {
            $sql .= ' WHERE day < ?';
            $params[] = $before;
        }
        $sql .= ' ORDER BY day DESC LIMIT ' . ($limit + 1);
        $rows = $this->db->fetchAll($sql, $params);
        $more = count($rows) > $limit;
        $rows = array_slice($rows, 0, $limit);
        $out = [];
        foreach ($rows as $row) {
            $day = (string) $row['day'];
            $detail = $this->oneDay($userId, $day, false);
            $recorded = $detail['recorded'];
            $summary = [];
            foreach (['steps', 'sleep', 'body'] as $key) {
                foreach ($recorded as $item) {
                    if ($item['metric'] === $key) {
                        $summary[$key] = $item;
                        break;
                    }
                }
            }
            $out[] = [
                'day' => $day,
                'metric_count' => count($recorded),
                'summary' => $summary,
            ];
        }

        return [
            'today' => $this->clock->today(),
            'units' => $this->units($userId),
            'days' => $out,
            'has_more' => $more,
            'next_before' => $more && $out !== [] ? $out[count($out) - 1]['day'] : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function oneDay(int $userId, string $day, bool $asOf = false): array
    {
        $day = $this->parseDay($day, 'date');
        $canonical = new HealthCanonical($this->db, $this->clock);
        $recorded = [];
        foreach (HealthKinds::METRICS as $metric) {
            if ($metric === 'meal') {
                continue;
            }
            $winner = $canonical->winner($userId, $metric, $day);
            if ($winner === null) {
                $winner = $this->dailyWinner($userId, $metric, $day);
            }
            if ($winner === null) {
                continue;
            }
            $recorded[] = [
                'metric' => $metric,
                'value' => (float) $winner['value'],
                'unit' => (string) $winner['unit'] !== '' ? (string) $winner['unit'] : HealthKinds::unitForMetric($metric),
                'day' => $day,
                'authority' => (string) $winner['authority'],
                'as_of' => false,
            ];
        }
        $asOfRows = [];
        if ($asOf) {
            $have = [];
            foreach ($recorded as $item) {
                $have[$item['metric']] = true;
            }
            foreach (HealthKinds::METRICS as $metric) {
                if ($metric === 'meal' || isset($have[$metric])) {
                    continue;
                }
                $latest = $canonical->latest($userId, $metric, $day);
                if ($latest === null) {
                    $latest = $this->dailyLatestMetric($userId, $metric, $day);
                }
                if ($latest === null) {
                    continue;
                }
                $asOfRows[] = [
                    'metric' => $metric,
                    'value' => $latest['value'],
                    'unit' => $latest['unit'] !== '' ? $latest['unit'] : HealthKinds::unitForMetric($metric),
                    'day' => $latest['day'],
                    'authority' => $latest['authority'],
                    'as_of' => true,
                ];
            }
        }

        return [
            'today' => $this->clock->today(),
            'day' => $day,
            'units' => $this->units($userId),
            'recorded' => $recorded,
            'as_of' => $asOfRows,
            'workouts' => $this->workouts($userId, $day),
            'mindfulness' => $this->sessions($userId, $day, 'mindfulness'),
            'exercise' => $this->sessions($userId, $day, 'exercise'),
        ];
    }

    /**
     * @return array{distance: string, weight: string}
     */
    public function units(int $userId): array
    {
        $units = 'lb';
        $row = $this->db->fetchOne('SELECT units FROM fitness_profiles WHERE user_id = ?', [$userId]);
        if (is_array($row) && ($row['units'] ?? '') === 'kg') {
            $units = 'kg';
        }

        return [
            'weight' => $units,
            'distance' => $units === 'kg' ? 'km' : 'mi',
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function workouts(int $userId, string $day): array
    {
        $rows = $this->db->fetchAll(
            'SELECT id, title, started_at, ended_at, minutes, authority, sport, distance_m, elevation_m, avg_hr
             FROM health_workouts
             WHERE user_id = ?
               AND (started_at + (COALESCE(zone_offset_minutes, 0) * INTERVAL \'1 minute\'))::date = ?::date
             ORDER BY started_at',
            [$userId, $day]
        );
        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'id' => (int) ($row['id'] ?? 0),
                'title' => (string) ($row['title'] ?? ''),
                'started_at' => (string) ($row['started_at'] ?? ''),
                'ended_at' => isset($row['ended_at']) && $row['ended_at'] !== null ? (string) $row['ended_at'] : null,
                'minutes' => isset($row['minutes']) && $row['minutes'] !== null ? (float) $row['minutes'] : null,
                'authority' => (string) ($row['authority'] ?? ''),
                'sport' => isset($row['sport']) && $row['sport'] !== null ? (string) $row['sport'] : null,
                'distance_m' => isset($row['distance_m']) && $row['distance_m'] !== null ? (float) $row['distance_m'] : null,
                'elevation_m' => isset($row['elevation_m']) && $row['elevation_m'] !== null ? (float) $row['elevation_m'] : null,
                'avg_hr' => isset($row['avg_hr']) && $row['avg_hr'] !== null ? (float) $row['avg_hr'] : null,
            ];
        }

        return $out;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function sessions(int $userId, string $day, string $kind): array
    {
        $rows = $this->db->fetchAll(
            'SELECT started_at, ended_at, value, detail
             FROM health_samples
             WHERE user_id = ? AND kind = ?
               AND (started_at + (zone_offset_minutes * INTERVAL \'1 minute\'))::date = ?::date
             ORDER BY started_at',
            [$userId, $kind, $day]
        );
        $out = [];
        foreach ($rows as $row) {
            $detail = is_string($row['detail']) ? json_decode($row['detail'], true) : $row['detail'];
            $detail = is_array($detail) ? $detail : [];
            $out[] = [
                'title' => (string) ($detail['title'] ?? ''),
                'exercise_type' => isset($detail['exercise_type']) ? (string) $detail['exercise_type'] : null,
                'session_type' => isset($detail['session_type']) ? (string) $detail['session_type'] : null,
                'started_at' => (string) $row['started_at'],
                'ended_at' => $row['ended_at'] !== null ? (string) $row['ended_at'] : null,
                'duration_min' => $row['value'] !== null ? (float) $row['value'] : null,
            ];
        }

        return $out;
    }

    /**
     * @return list<array{metric: string, value: float, unit: string, day: string, authority: string}>
     */
    private function dailyLatest(int $userId, string $asOf): array
    {
        $out = [];
        foreach (['steps', 'sleep', 'hrv', 'resting_hr', 'body'] as $metric) {
            $row = $this->dailyLatestMetric($userId, $metric, $asOf);
            if ($row !== null) {
                $out[] = $row;
            }
        }

        return $out;
    }

    /**
     * @return array{metric: string, value: float, unit: string, day: string, authority: string}|null
     */
    private function dailyLatestMetric(int $userId, string $metric, string $asOf): ?array
    {
        $column = match ($metric) {
            'steps' => 'steps',
            'sleep' => 'sleep_minutes',
            'hrv' => 'hrv_ms',
            'resting_hr' => 'resting_hr',
            'body' => 'weight_kg',
            default => null,
        };
        if ($column === null) {
            return null;
        }
        $auth = match ($metric) {
            'steps' => 'steps_authority',
            'sleep' => 'sleep_authority',
            'hrv' => 'hrv_authority',
            'resting_hr' => 'resting_authority',
            default => 'weight_authority',
        };
        $row = $this->db->fetchOne(
            "SELECT day, {$column} AS value, {$auth} AS authority
             FROM health_daily
             WHERE user_id = ? AND day <= ? AND {$column} IS NOT NULL
             ORDER BY day DESC LIMIT 1",
            [$userId, $asOf]
        );
        if ($row === null) {
            return null;
        }
        $value = (float) $row['value'];
        $unit = HealthKinds::unitForMetric($metric);
        if ($metric === 'body') {
            $value = round($value * HealthCanonical::LB_PER_KG, 2);
            $unit = 'lb';
        }

        return [
            'metric' => $metric,
            'value' => $value,
            'unit' => $unit,
            'day' => (string) $row['day'],
            'authority' => (string) ($row['authority'] ?? ''),
        ];
    }

    /**
     * @return array{value: float, unit: string, authority: string}|null
     */
    private function dailyWinner(int $userId, string $metric, string $day): ?array
    {
        $row = $this->dailyLatestMetric($userId, $metric, $day);
        if ($row === null || $row['day'] !== $day) {
            return null;
        }

        return [
            'value' => $row['value'],
            'unit' => $row['unit'],
            'authority' => $row['authority'],
        ];
    }

    private function parseDay(string $value, string $field): string
    {
        $text = trim($value);
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $text) !== 1) {
            throw ValidationException::withFields([$field => 'Use YYYY-MM-DD.']);
        }

        return $text;
    }
}
