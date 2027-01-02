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
        $today = $this->clock->today();
        $winners = $this->latestWinners($userId, $today);
        $metrics = [];
        $have = [];
        foreach (HealthKinds::METRICS as $metric) {
            if ($metric === 'meal' || !isset($winners[$metric])) {
                continue;
            }
            $row = $winners[$metric];
            $have[$metric] = true;
            $metrics[] = [
                'metric' => $metric,
                'value' => (float) $row['value'],
                'unit' => (string) $row['unit'] !== '' ? (string) $row['unit'] : HealthKinds::unitForMetric($metric),
                'day' => (string) $row['day'],
                'authority' => (string) $row['authority'],
                'origin_pkg' => isset($row['origin_pkg']) && $row['origin_pkg'] !== null ? (string) $row['origin_pkg'] : null,
            ];
        }
        foreach ($this->dailyLatest($userId, $today) as $row) {
            if (isset($have[$row['metric']])) {
                continue;
            }
            $metrics[] = $row;
        }

        return [
            'today' => $today,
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
        $workoutDay = $this->localDaySql('started_at', 'zone_offset_minutes');
        $sampleDay = $this->localDaySql('started_at', 'zone_offset_minutes');
        $sql = 'SELECT day FROM (
                    SELECT day FROM health_daily WHERE user_id = ?
                      AND (steps IS NOT NULL OR sleep_minutes IS NOT NULL OR resting_hr IS NOT NULL
                           OR weight_kg IS NOT NULL OR hrv_ms IS NOT NULL
                           OR (extras IS NOT NULL AND extras <> \'{}\'::jsonb))
                    UNION
                    SELECT day FROM health_points WHERE user_id = ? AND value IS NOT NULL AND hidden_at IS NULL
                    UNION
                    SELECT ' . $workoutDay . ' AS day FROM health_workouts WHERE user_id = ? AND superseded_by IS NULL AND hidden_at IS NULL
                    UNION
                    SELECT ' . $sampleDay . ' AS day
                    FROM health_samples WHERE user_id = ? AND kind IN (\'exercise\', \'mindfulness\') AND hidden_at IS NULL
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
        $days = [];
        foreach ($rows as $row) {
            $days[] = (string) $row['day'];
        }
        $recordedByDay = $this->recordedForDays($userId, $days);
        $out = [];
        foreach ($days as $day) {
            $recorded = $recordedByDay[$day] ?? [];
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
    public function oneDay(int $userId, string $day, bool $asOf = false, bool $includeSuperseded = false, bool $includeHidden = false): array
    {
        $day = $this->parseDay($day, 'date');
        $recorded = $this->recordedForDays($userId, [$day])[$day] ?? [];
        $asOfRows = [];
        if ($asOf) {
            $have = [];
            foreach ($recorded as $item) {
                $have[$item['metric']] = true;
            }
            $winners = $this->latestWinners($userId, $day);
            $dailyLatest = [];
            foreach ($this->dailyLatest($userId, $day) as $row) {
                $dailyLatest[$row['metric']] = $row;
            }
            foreach (HealthKinds::METRICS as $metric) {
                if ($metric === 'meal' || isset($have[$metric])) {
                    continue;
                }
                $latest = $winners[$metric] ?? ($dailyLatest[$metric] ?? null);
                if ($latest === null) {
                    continue;
                }
                $asOfRows[] = [
                    'metric' => $metric,
                    'value' => (float) $latest['value'],
                    'unit' => (string) ($latest['unit'] ?? '') !== '' ? (string) $latest['unit'] : HealthKinds::unitForMetric($metric),
                    'day' => (string) $latest['day'],
                    'authority' => (string) $latest['authority'],
                    'origin_pkg' => isset($latest['origin_pkg']) && $latest['origin_pkg'] !== null ? (string) $latest['origin_pkg'] : null,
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
            'workouts' => $this->workouts($userId, $day, $includeSuperseded),
            'mindfulness' => $this->sessions($userId, $day, 'mindfulness', $includeHidden),
            'exercise' => $this->sessions($userId, $day, 'exercise', $includeHidden),
            'readings' => $this->dayReadings($userId, $day, $includeHidden),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function dayReadings(int $userId, string $day, bool $includeHidden = false): array
    {
        $daySql = $this->localDaySql('started_at', 'zone_offset_minutes');
        $wakeSql = $this->localDaySql('COALESCE(ended_at, started_at)', 'zone_offset_minutes');
        $hidden = $includeHidden ? '' : ' AND hidden_at IS NULL';
        $rows = $this->db->fetchAll(
            'SELECT id, kind, source, origin_pkg, started_at, ended_at, zone_offset_minutes, value, value_min, value_max, detail, hidden_at, hidden_reason
             FROM health_samples
             WHERE user_id = ?' . $hidden . '
               AND (
                    (kind IN (\'sleep\', \'snore\', \'apnea\') AND ' . $wakeSql . ' = ?::date)
                    OR (kind NOT IN (\'sleep\', \'snore\', \'apnea\') AND ' . $daySql . ' = ?::date)
               )
             ORDER BY started_at, id',
            [$userId, $day, $day]
        );
        $out = [];
        foreach ($rows as $row) {
            $detail = is_string($row['detail']) ? json_decode($row['detail'], true) : $row['detail'];
            $detail = is_array($detail) ? $detail : [];
            $out[] = [
                'id' => (int) $row['id'],
                'kind' => (string) $row['kind'],
                'source' => (string) ($row['source'] ?? ''),
                'origin_pkg' => isset($row['origin_pkg']) && $row['origin_pkg'] !== null ? (string) $row['origin_pkg'] : null,
                'from' => HealthSources::name($row['source'] ?? null, $row['origin_pkg'] ?? null),
                'started_at' => (string) $row['started_at'],
                'zone_offset_minutes' => (int) $row['zone_offset_minutes'],
                'value' => $row['value'] !== null ? (float) $row['value'] : null,
                'value_min' => $row['value_min'] !== null ? (float) $row['value_min'] : null,
                'pulse' => ($row['kind'] ?? '') === 'blood_pressure' ? HealthLogService::pulseOf($row) : null,
                'context' => isset($detail['context']) ? (string) $detail['context'] : null,
                'hidden' => $row['hidden_at'] !== null,
                'hidden_reason' => isset($row['hidden_reason']) && $row['hidden_reason'] !== null ? (string) $row['hidden_reason'] : null,
            ];
        }

        return $out;
    }

    /**
     * @return array{distance: string, weight: string, speed: string, system: string, water: string}
     */
    public function units(int $userId): array
    {
        $display = (new HealthBoard($this->db, $this->clock))->display($userId);
        $pack = HealthUnits::pack($display['units'], $display['water_unit']);

        return [
            'weight' => $pack['weight'],
            'distance' => $pack['distance'],
            'speed' => $pack['speed'],
            'system' => $pack['system'],
            'water' => $pack['water'],
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function workouts(int $userId, string $day, bool $includeSuperseded = false): array
    {
        $localDay = $this->localDaySql('started_at', 'zone_offset_minutes');
        $live = $includeSuperseded ? '' : ' AND superseded_by IS NULL';
        $rows = $this->db->fetchAll(
            'SELECT id, title, started_at, ended_at, minutes, authority, sport, distance_m, elevation_m, avg_hr,
                    superseded_by, superseded_reason, origin_pkg, provenance->>\'provider\' AS provider
             FROM health_workouts
             WHERE user_id = ? AND hidden_at IS NULL
               AND ' . $localDay . ' = ?::date' . $live . '
             ORDER BY started_at',
            [$userId, $day]
        );
        $out = [];
        foreach (($includeSuperseded ? $rows : SameWorkout::once($rows)) as $row) {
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
                'origin_pkg' => isset($row['origin_pkg']) && $row['origin_pkg'] !== null ? (string) $row['origin_pkg'] : null,
                'from' => HealthSources::name($row['authority'] ?? null, $row['origin_pkg'] ?? null) ?? HealthSources::name($row['provider'] ?? null),
                'superseded_by' => isset($row['superseded_by']) && $row['superseded_by'] !== null ? (int) $row['superseded_by'] : null,
            ];
        }

        return $out;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function sessions(int $userId, string $day, string $kind, bool $includeHidden = false): array
    {
        $daySql = $this->localDaySql('started_at', 'zone_offset_minutes');
        $hidden = $includeHidden ? '' : ' AND hidden_at IS NULL';
        $rows = $this->db->fetchAll(
            'SELECT id, started_at, ended_at, value, detail, source, external_id, dedupe_key, origin_pkg, hidden_at, zone_offset_minutes
             FROM health_samples
             WHERE user_id = ? AND kind = ?' . $hidden . '
               AND ' . $daySql . ' = ?::date
             ORDER BY started_at, id',
            [$userId, $kind, $day]
        );
        $gone = [];
        if ($kind === 'exercise') {
            foreach ($this->db->fetchAll(
                'SELECT dedupe_key FROM health_workouts WHERE user_id = ? AND superseded_by IS NOT NULL',
                [$userId]
            ) as $rowGone) {
                $gone[(string) $rowGone['dedupe_key']] = true;
            }
        }
        $out = [];
        foreach ($rows as $row) {
            if ($kind === 'exercise') {
                $detailPeek = is_string($row['detail']) ? json_decode($row['detail'], true) : $row['detail'];
                $detailPeek = is_array($detailPeek) ? $detailPeek : [];
                $titlePeek = (string) ($detailPeek['title'] ?? 'Exercise');
                $minutesPeek = $detailPeek['key_minutes'] ?? $row['value'];
                $dayPeek = HealthIngest::localDay((string) $row['started_at'], (int) ($row['zone_offset_minutes'] ?? 0));
                $key = HealthIngest::workoutKey((string) $row['source'], isset($row['external_id']) ? (string) $row['external_id'] : null, (string) $row['dedupe_key'], $dayPeek, $titlePeek, $minutesPeek);
                if (isset($gone[$key])) {
                    continue;
                }
            }
            $detail = is_string($row['detail']) ? json_decode($row['detail'], true) : $row['detail'];
            $detail = is_array($detail) ? $detail : [];
            $out[] = [
                'id' => (int) $row['id'],
                'title' => (string) ($detail['title'] ?? ''),
                'exercise_type' => isset($detail['exercise_type']) ? (string) $detail['exercise_type'] : null,
                'session_type' => isset($detail['session_type']) ? (string) $detail['session_type'] : null,
                'started_at' => (string) $row['started_at'],
                'ended_at' => $row['ended_at'] !== null ? (string) $row['ended_at'] : null,
                'duration_min' => $row['value'] !== null ? (float) $row['value'] : null,
                'source' => (string) ($row['source'] ?? ''),
                'origin_pkg' => isset($row['origin_pkg']) && $row['origin_pkg'] !== null ? (string) $row['origin_pkg'] : null,
                'hidden' => $row['hidden_at'] !== null,
            ];
        }

        return $out;
    }

    /**
     * @param list<string> $days
     * @return array<string, list<array<string, mixed>>>
     */
    public function recordedForDays(int $userId, array $days): array
    {
        if ($days === []) {
            return [];
        }
        $place = implode(',', array_fill(0, count($days), '?'));
        $points = $this->db->fetchAll(
            "SELECT id, metric, day, value, unit, authority, origin_pkg
             FROM health_points
             WHERE user_id = ? AND day IN ({$place}) AND value IS NOT NULL AND hidden_at IS NULL
             ORDER BY day, metric, id",
            array_merge([$userId], $days)
        );
        $daily = $this->db->fetchAll(
            "SELECT day, steps, steps_authority, sleep_minutes, sleep_authority,
                    hrv_ms, hrv_authority, resting_hr, resting_authority, weight_kg, weight_authority
             FROM health_daily
             WHERE user_id = ? AND day IN ({$place})",
            array_merge([$userId], $days)
        );
        $winners = [];
        foreach ($points as $row) {
            $day = (string) $row['day'];
            $metric = (string) $row['metric'];
            if ($metric === 'meal') {
                continue;
            }
            if (!isset($winners[$day][$metric]) || Authority::beats($metric, (string) $row['authority'], (string) $winners[$day][$metric]['authority'])) {
                $winners[$day][$metric] = $row;
            }
        }
        $dailyByDay = [];
        foreach ($daily as $row) {
            $dailyByDay[(string) $row['day']] = $row;
        }
        $out = [];
        foreach ($days as $day) {
            $recorded = [];
            foreach (HealthKinds::METRICS as $metric) {
                if ($metric === 'meal') {
                    continue;
                }
                $winner = $winners[$day][$metric] ?? $this->dailyWinnerFromRow($dailyByDay[$day] ?? null, $metric, $day);
                if ($winner === null) {
                    continue;
                }
                $recorded[] = [
                    'metric' => $metric,
                    'value' => (float) $winner['value'],
                    'unit' => (string) ($winner['unit'] ?? '') !== '' ? (string) $winner['unit'] : HealthKinds::unitForMetric($metric),
                    'day' => $day,
                    'authority' => (string) $winner['authority'],
                    'origin_pkg' => isset($winner['origin_pkg']) && $winner['origin_pkg'] !== null ? (string) $winner['origin_pkg'] : null,
                    'as_of' => false,
                ];
            }
            $out[$day] = $recorded;
        }

        return $out;
    }

    /**
     * Days in the list that have a workout or an exercise session.
     *
     * @param list<string> $days
     * @return array<string, true>
     */
    public function activityOnDays(int $userId, array $days): array
    {
        if ($days === []) {
            return [];
        }
        $from = min($days);
        $to = max($days);
        $workoutDay = $this->localDaySql('started_at', 'zone_offset_minutes');
        $sampleDay = $this->localDaySql('started_at', 'zone_offset_minutes');
        $rows = $this->db->fetchAll(
            'SELECT DISTINCT day FROM (
                SELECT ' . $workoutDay . ' AS day FROM health_workouts WHERE user_id = ? AND superseded_by IS NULL AND hidden_at IS NULL
                UNION
                SELECT ' . $sampleDay . ' AS day FROM health_samples WHERE user_id = ? AND kind = \'exercise\' AND hidden_at IS NULL
             ) activity
             WHERE day >= ?::date AND day <= ?::date',
            [$userId, $userId, $from, $to]
        );
        $want = array_fill_keys($days, true);
        $out = [];
        foreach ($rows as $row) {
            $day = (string) $row['day'];
            if (isset($want[$day])) {
                $out[$day] = true;
            }
        }

        return $out;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function latestWinners(int $userId, string $asOf): array
    {
        $rows = $this->db->fetchAll(
            'SELECT p.id, p.metric, p.day, p.value, p.unit, p.authority, p.origin_pkg
             FROM health_points p
             INNER JOIN (
                 SELECT metric, MAX(day) AS day
                 FROM health_points
                 WHERE user_id = ? AND day <= ? AND value IS NOT NULL AND hidden_at IS NULL AND metric <> \'meal\'
                 GROUP BY metric
             ) latest ON latest.metric = p.metric AND latest.day = p.day
             WHERE p.user_id = ? AND p.value IS NOT NULL AND p.hidden_at IS NULL
             ORDER BY p.metric, p.id',
            [$userId, $asOf, $userId]
        );
        $winners = [];
        foreach ($rows as $row) {
            $metric = (string) $row['metric'];
            if (!isset($winners[$metric]) || Authority::beats($metric, (string) $row['authority'], (string) $winners[$metric]['authority'])) {
                $winners[$metric] = $row;
            }
        }

        return $winners;
    }

    /**
     * @return list<array{metric: string, value: float, unit: string, day: string, authority: string}>
     */
    private function dailyLatest(int $userId, string $asOf): array
    {
        $rows = $this->db->fetchAll(
            '(SELECT \'steps\' AS metric, day, steps, steps_authority, sleep_minutes, sleep_authority,
                     hrv_ms, hrv_authority, resting_hr, resting_authority, weight_kg, weight_authority
              FROM health_daily
              WHERE user_id = ? AND day <= ? AND steps IS NOT NULL
              ORDER BY day DESC LIMIT 1)
             UNION ALL
             (SELECT \'sleep\' AS metric, day, steps, steps_authority, sleep_minutes, sleep_authority,
                     hrv_ms, hrv_authority, resting_hr, resting_authority, weight_kg, weight_authority
              FROM health_daily
              WHERE user_id = ? AND day <= ? AND sleep_minutes IS NOT NULL
              ORDER BY day DESC LIMIT 1)
             UNION ALL
             (SELECT \'hrv\' AS metric, day, steps, steps_authority, sleep_minutes, sleep_authority,
                     hrv_ms, hrv_authority, resting_hr, resting_authority, weight_kg, weight_authority
              FROM health_daily
              WHERE user_id = ? AND day <= ? AND hrv_ms IS NOT NULL
              ORDER BY day DESC LIMIT 1)
             UNION ALL
             (SELECT \'resting_hr\' AS metric, day, steps, steps_authority, sleep_minutes, sleep_authority,
                     hrv_ms, hrv_authority, resting_hr, resting_authority, weight_kg, weight_authority
              FROM health_daily
              WHERE user_id = ? AND day <= ? AND resting_hr IS NOT NULL
              ORDER BY day DESC LIMIT 1)
             UNION ALL
             (SELECT \'body\' AS metric, day, steps, steps_authority, sleep_minutes, sleep_authority,
                     hrv_ms, hrv_authority, resting_hr, resting_authority, weight_kg, weight_authority
              FROM health_daily
              WHERE user_id = ? AND day <= ? AND weight_kg IS NOT NULL
              ORDER BY day DESC LIMIT 1)',
            [$userId, $asOf, $userId, $asOf, $userId, $asOf, $userId, $asOf, $userId, $asOf]
        );
        $out = [];
        foreach ($rows as $row) {
            $metric = (string) $row['metric'];
            $found = $this->dailyValue($row, $metric);
            if ($found === null) {
                continue;
            }
            $out[] = [
                'metric' => $metric,
                'value' => $found['value'],
                'unit' => $found['unit'],
                'day' => (string) $row['day'],
                'authority' => $found['authority'],
            ];
        }

        return $out;
    }

    /**
     * @param array<string, mixed>|null $row
     * @return array{value: float, unit: string, authority: string, day: string}|null
     */
    private function dailyWinnerFromRow(?array $row, string $metric, string $day): ?array
    {
        if ($row === null) {
            return null;
        }
        $found = $this->dailyValue($row, $metric);
        if ($found === null) {
            return null;
        }
        $found['day'] = $day;

        return $found;
    }

    /**
     * @param array<string, mixed> $row
     * @return array{value: float, unit: string, authority: string}|null
     */
    private function dailyValue(array $row, string $metric): ?array
    {
        $column = match ($metric) {
            'steps' => 'steps',
            'sleep' => 'sleep_minutes',
            'hrv' => 'hrv_ms',
            'resting_hr' => 'resting_hr',
            'body' => 'weight_kg',
            default => null,
        };
        if ($column === null || $row[$column] === null) {
            return null;
        }
        $auth = match ($metric) {
            'steps' => 'steps_authority',
            'sleep' => 'sleep_authority',
            'hrv' => 'hrv_authority',
            'resting_hr' => 'resting_authority',
            default => 'weight_authority',
        };
        $value = (float) $row[$column];
        $unit = HealthKinds::unitForMetric($metric);
        if ($metric === 'body') {
            $value = round($value * HealthCanonical::LB_PER_KG, 2);
            $unit = 'lb';
        }

        return [
            'value' => $value,
            'unit' => $unit,
            'authority' => (string) ($row[$auth] ?? ''),
        ];
    }

    private function localDaySql(string $started, string $offset): string
    {
        $tz = str_replace("'", "''", $this->clock->timezone()->getName());

        return "CASE WHEN {$offset} IS NOT NULL
                    THEN ({$started} + ({$offset} * INTERVAL '1 minute'))::date
                    ELSE (({$started} AT TIME ZONE 'UTC') AT TIME ZONE '{$tz}')::date
               END";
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
