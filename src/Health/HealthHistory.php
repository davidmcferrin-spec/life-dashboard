<?php

declare(strict_types=1);

namespace Dashboard\Health;

use Dashboard\DB\Database;
use Dashboard\Support\Clock;
use Dashboard\Support\ValidationException;

/**
 * One metric over a range, up to everything stored. A long range is told in weeks or months, as the average of the
 * days that have a value. Workouts are added up instead.
 */
final class HealthHistory
{
    /** The days a range can cover. 0 is everything. */
    public const RANGES = [7, 30, 90, 365, 0];

    /** What the page offers, in its order. Those that add up over a day are drawn as bars. */
    public const METRICS = [
        'steps' => 'bar', 'sleep' => 'bar', 'workouts' => 'bar', 'body' => 'line', 'bp' => 'line', 'heart_rate' => 'line', 'resting_hr' => 'line',
        'hrv' => 'line', 'oxygen_sat' => 'line', 'distance' => 'bar', 'floors' => 'bar', 'active_kcal' => 'bar', 'total_kcal' => 'bar',
        'exercise_min' => 'bar', 'hydration' => 'bar', 'body_fat' => 'line', 'lean_mass' => 'line', 'body_water' => 'line', 'bmr' => 'line',
        'glucose' => 'line', 'skin_temp' => 'line', 'resp_rate' => 'line', 'vo2_max' => 'line',
        'snore_min' => 'bar', 'apnea_ahi' => 'line',
    ];

    private const LABELS = [
        'workouts' => 'Workouts', 'bp' => 'Blood pressure', 'heart_rate' => 'Heart rate', 'hrv' => 'HRV', 'oxygen_sat' => 'Blood oxygen',
        'floors' => 'Floors', 'lean_mass' => 'Lean mass', 'body_water' => 'Body water', 'skin_temp' => 'Skin temperature, change',
        'resp_rate' => 'Breathing rate', 'vo2_max' => 'VO2 max', 'exercise_min' => 'Exercise from the phone', 'hydration' => 'Water',
        'snore_min' => 'Snoring', 'apnea_ahi' => 'Sleep apnea',
    ];

    public function __construct(private readonly Database $db, private readonly Clock $clock) {}

    public static function range(?string $days): int
    {
        $value = $days !== null && preg_match('/^\d{1,3}$/', $days) === 1 ? (int) $days : 30;

        return in_array($value, self::RANGES, true) ? $value : 30;
    }

    /**
     * @return array<string, mixed>
     */
    public function read(int $userId, string $metric, int $days): array
    {
        if (!isset(self::METRICS[$metric])) {
            throw ValidationException::withFields(['metric' => 'Use one of ' . implode(', ', array_keys(self::METRICS)) . '.']);
        }
        $display = (new HealthDisplay($this->db))->get($userId);
        $all = $this->days($userId, $metric);
        $second = $metric === 'bp' ? $this->days($userId, 'bp_dia') : [];
        $today = $this->clock->today();
        $from = $days > 0 ? self::shift($today, 1 - $days) : (array_key_first($all) ?? $today);
        $rows = self::between($all, $from, $today);
        $before = $days > 0 ? self::between($all, self::shift($from, -$days), self::shift($from, -1)) : [];
        $size = self::size($days, $from, $today);
        $points = [];
        foreach (self::buckets($rows, $size) as $start => $values) {
            $points[] = ['from' => $start, 'to' => min($today, self::last($start, $size))] + $this->sum($metric, $values, $second, $display);
        }
        $years = [];
        foreach (self::buckets($all, 'year') as $start => $values) {
            $years[] = ['year' => (int) substr($start, 0, 4)] + $this->sum($metric, $values, $second, $display);
        }

        return [
            'metric' => $metric,
            'label' => self::label($metric),
            'draw' => self::METRICS[$metric],
            'time' => in_array($metric, ['sleep', 'exercise_min', 'workouts'], true),
            'added' => $metric === 'workouts',
            'unit' => self::shown($metric, 0.0, $display)['unit'],
            'days' => $days,
            'size' => $size,
            'from' => $from,
            'to' => $today,
            'points' => $points,
            'whole' => $rows === [] ? null : $this->sum($metric, $rows, $second, $display),
            'before' => $before === [] ? null : $this->sum($metric, $before, $second, $display),
            'years' => array_reverse($years),
            'metrics' => $this->stored($userId),
        ];
    }

    /**
     * Only the values, for the small line on a card.
     *
     * @return list<array{day: string, value: float}>
     */
    public function line(int $userId, string $metric, int $days): array
    {
        $display = (new HealthDisplay($this->db))->get($userId);
        $rows = $this->days($userId, $metric);
        $today = $this->clock->today();
        $from = $days > 0 ? self::shift($today, 1 - $days) : (array_key_first($rows) ?? $today);
        $out = [];
        foreach (self::buckets(self::between($rows, $from, $today), self::size($days, $from, $today)) as $start => $values) {
            $out[] = ['day' => $start, 'value' => $this->sum($metric, $values, [], $display)['value']];
        }

        return $out;
    }

    /**
     * The metrics that have something stored.
     *
     * @return list<array{metric: string, label: string}>
     */
    private function stored(int $userId): array
    {
        $have = array_fill_keys(array_column($this->db->fetchAll('SELECT DISTINCT metric FROM health_points WHERE user_id = ? AND value IS NOT NULL AND hidden_at IS NULL', [$userId]), 'metric'), true);
        $row = $this->db->fetchOne(
            "SELECT count(steps) AS steps, count(sleep_minutes) AS sleep, count(hrv_ms) AS hrv, count(resting_hr) AS resting_hr, count(weight_kg) AS body,
                    (SELECT count(*) FROM health_workouts w WHERE w.user_id = ? AND w.superseded_by IS NULL AND w.hidden_at IS NULL) AS workouts,
                    (SELECT count(*) FROM (SELECT 1 FROM health_samples s WHERE s.user_id = ? AND s.kind = 'heart_rate' LIMIT 1) one) AS heart_rate
             FROM health_daily WHERE user_id = ?",
            [$userId, $userId, $userId]
        ) ?? [];
        foreach ($row as $metric => $count) {
            if ((int) $count > 0) {
                $have[$metric] = true;
            }
        }
        $have['bp'] = isset($have['bp_sys'], $have['bp_dia']) ?: null;
        $out = [];
        foreach (array_keys(self::METRICS) as $metric) {
            if (isset($have[$metric])) {
                $out[] = ['metric' => $metric, 'label' => self::label($metric)];
            }
        }

        return $out;
    }

    /**
     * Every stored day of a metric, the oldest first. The same value wins a day as on the cards.
     *
     * @return array<string, list<float>> one value a day, or one for each workout
     */
    private function days(int $userId, string $metric): array
    {
        if ($metric === 'workouts') {
            $rows = $this->db->fetchAll(
                'SELECT started_at, ended_at, minutes, authority, zone_offset_minutes FROM health_workouts
                 WHERE user_id = ? AND superseded_by IS NULL AND hidden_at IS NULL ORDER BY started_at',
                [$userId]
            );
            $spans = [];
            foreach (SameWorkout::once($rows) as $row) {
                $at = new \DateTimeImmutable((string) $row['started_at'], new \DateTimeZone('UTC'));
                $at = $row['zone_offset_minutes'] === null ? $at->setTimezone($this->clock->timezone()) : $at->modify((int) $row['zone_offset_minutes'] . ' minutes');
                $span = WorkoutOverlap::span($row);
                if ($span !== null) {
                    $spans[$at->format('Y-m-d')][] = $span;
                }
            }
            $out = [];
            foreach ($spans as $day => $daySpans) {
                $out[$day] = [WorkoutOverlap::unionMinutes($daySpans)];
            }
            ksort($out);

            return $out;
        }
        if ($metric === 'heart_rate') {
            $rows = $this->db->fetchAll(
                "SELECT (started_at + zone_offset_minutes * INTERVAL '1 minute')::date AS day, avg(value) AS value
                 FROM health_samples WHERE user_id = ? AND kind = 'heart_rate' AND value IS NOT NULL AND hidden_at IS NULL GROUP BY 1 ORDER BY 1",
                [$userId]
            );

            return array_map(static fn (string $value): array => [(float) $value], array_column($rows, 'value', 'day'));
        }
        $best = [];
        $column = ['steps' => 'steps', 'sleep' => 'sleep_minutes', 'hrv' => 'hrv_ms', 'resting_hr' => 'resting_hr', 'body' => 'weight_kg'][$metric] ?? null;
        if ($column !== null) {
            foreach ($this->db->fetchAll("SELECT day, {$column} AS value FROM health_daily WHERE user_id = ? AND {$column} IS NOT NULL", [$userId]) as $row) {
                $best[(string) $row['day']] = ['value' => (float) $row['value'] * ($metric === 'body' ? HealthUnits::LB_PER_KG : 1), 'authority' => null];
            }
        }
        $rows = $this->db->fetchAll(
            'SELECT day, value, authority FROM health_points WHERE user_id = ? AND metric = ? AND value IS NOT NULL AND hidden_at IS NULL ORDER BY day, id',
            [$userId, $metric === 'bp' ? 'bp_sys' : $metric]
        );
        foreach ($rows as $row) {
            $day = (string) $row['day'];
            $held = $best[$day]['authority'] ?? null;
            if ($held === null || Authority::beats($metric === 'bp' ? 'bp_sys' : $metric, (string) $row['authority'], $held)) {
                $best[$day] = ['value' => (float) $row['value'], 'authority' => (string) $row['authority']];
            }
        }
        ksort($best);

        return array_map(static fn (array $row): array => [$row['value']], $best);
    }

    /**
     * @param array<string, list<float>> $days
     * @param array<string, list<float>> $second the lower number of a blood pressure
     * @param array<string, mixed> $display
     * @return array<string, mixed>
     */
    private function sum(string $metric, array $days, array $second, array $display): array
    {
        $values = array_merge(...array_values($days));
        $total = array_sum($values);
        $main = self::shown($metric, $metric === 'workouts' ? $total : $total / count($values), $display);
        $out = [
            'value' => $main['value'],
            'text' => $main['display'],
            'high' => self::shown($metric, max($values), $display)['display'],
            'low' => self::shown($metric, min($values), $display)['display'],
            'count' => count($values),
        ];
        $low = array_merge(...array_values(array_intersect_key($second, $days)));
        if ($low !== []) {
            $mean = array_sum($low) / count($low);
            $out['second'] = round($mean, 1);
            $out['text'] .= '/' . (int) round($mean);
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $display
     * @return array{value: float, unit: string, display: string}
     */
    private static function shown(string $metric, float $value, array $display): array
    {
        if (in_array($metric, ['bp', 'heart_rate'], true)) {
            return ['value' => round($value, 1), 'unit' => $metric === 'bp' ? 'mmHg' : 'bpm', 'display' => (string) (int) round($value)];
        }
        $out = HealthBoard::convert($metric === 'workouts' ? 'exercise_min' : $metric, $value, HealthKinds::unitForMetric($metric), $display);
        $out['value'] = round($out['value'], 2);
        if ($metric === 'skin_temp') {
            $out['unit'] = '°C';
        }

        return $out;
    }

    private static function label(string $metric): string
    {
        return self::LABELS[$metric] ?? HealthBoard::label($metric);
    }

    private static function size(int $days, string $from, string $to): string
    {
        $span = $days > 0 ? $days : (int) (new \DateTimeImmutable($from))->diff(new \DateTimeImmutable($to))->days;

        return $span <= 120 ? 'day' : ($span <= 730 ? 'week' : 'month');
    }

    /**
     * @param array<string, list<float>> $days
     * @return array<string, array<string, list<float>>> the days of each bucket, by its first day
     */
    private static function buckets(array $days, string $size): array
    {
        $out = [];
        foreach ($days as $day => $values) {
            $start = match ($size) {
                'week' => (new \DateTimeImmutable($day))->modify('monday this week')->format('Y-m-d'),
                'month' => substr($day, 0, 7) . '-01',
                'year' => substr($day, 0, 4) . '-01-01',
                default => $day,
            };
            $out[$start][$day] = $values;
        }

        return $out;
    }

    private static function last(string $start, string $size): string
    {
        return $size === 'day' ? $start : (new \DateTimeImmutable($start))->modify($size === 'week' ? '+6 days' : 'last day of this month')->format('Y-m-d');
    }

    /**
     * @param array<string, list<float>> $days
     * @return array<string, list<float>>
     */
    private static function between(array $days, string $from, string $to): array
    {
        return array_filter($days, static fn (string $day): bool => $day >= $from && $day <= $to, ARRAY_FILTER_USE_KEY);
    }

    private static function shift(string $day, int $by): string
    {
        return (new \DateTimeImmutable($day))->modify($by . ' days')->format('Y-m-d');
    }
}
