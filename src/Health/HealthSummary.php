<?php

declare(strict_types=1);

namespace Dashboard\Health;

use Dashboard\DB\Database;
use Dashboard\Support\Clock;

/**
 * Reads stored days and Strava workouts for the health card and page.
 */
final class HealthSummary
{
    public function __construct(
        private readonly Database $db,
        private readonly Clock $clock,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function summary(int $userId, int $days = 30): array
    {
        $days = self::days($days);
        $today = $this->clock->today();
        $from = (new \DateTimeImmutable($today))->modify('-' . ($days - 1) . ' days')->format('Y-m-d');
        $rows = $this->db->fetchAll(
            'SELECT day, steps, sleep_minutes, sleep_deep_min, sleep_light_min, sleep_rem_min, sleep_awake_min,
                    resting_hr, weight_kg, steps_authority, sleep_authority, resting_authority, weight_authority
             FROM health_daily
             WHERE user_id = ? AND day >= ? AND day <= ?
             ORDER BY day',
            [$userId, $from, $today]
        );
        $steps = [];
        $sleep = [];
        $resting = [];
        $weight = [];
        foreach ($rows as $row) {
            $day = (string) $row['day'];
            if ($row['steps'] !== null) {
                $steps[] = ['day' => $day, 'value' => (float) $row['steps'], 'authority' => $row['steps_authority']];
            }
            if ($row['sleep_minutes'] !== null) {
                $sleep[] = [
                    'day'     => $day,
                    'minutes' => (float) $row['sleep_minutes'],
                    'deep'    => $row['sleep_deep_min'] !== null ? (float) $row['sleep_deep_min'] : null,
                    'light'   => $row['sleep_light_min'] !== null ? (float) $row['sleep_light_min'] : null,
                    'rem'     => $row['sleep_rem_min'] !== null ? (float) $row['sleep_rem_min'] : null,
                    'awake'   => $row['sleep_awake_min'] !== null ? (float) $row['sleep_awake_min'] : null,
                    'authority' => $row['sleep_authority'],
                ];
            }
            if ($row['resting_hr'] !== null) {
                $resting[] = ['day' => $day, 'value' => (float) $row['resting_hr'], 'authority' => $row['resting_authority']];
            }
            if ($row['weight_kg'] !== null) {
                $weight[] = [
                    'day' => $day,
                    'kg'  => (float) $row['weight_kg'],
                    'lb'  => round(((float) $row['weight_kg']) * 2.2046226218, 1),
                    'authority' => $row['weight_authority'],
                ];
            }
        }
        if ($weight === []) {
            $weight = $this->bodyWeight($userId, $from, $today);
        }
        $activities = $this->activities($userId, $from);
        $strava = (new StravaSettings($this->db))->view();

        return [
            'metric_ids'  => [],
            'days'        => $days,
            'from'        => $from,
            'to'          => $today,
            'steps'       => $steps,
            'sleep'       => $sleep,
            'resting_hr'  => $resting,
            'weight'      => $weight,
            'activities'  => $activities['activities'],
            'week'        => $this->week($userId, $today),
            'ingest'      => (new HealthIngest($this->db, $this->clock))->status($userId),
            'strava'      => [
                'connected' => $strava['connected'],
                'athlete_id' => $strava['athlete_id'],
            ],
            'empty'       => [
                'steps' => 'Steps show up after the Health bridge on the phone syncs. Settings, Health, create a bridge token, then enter the dashboard URL and that token in the app.',
                'sleep' => 'Sleep and its stages show up after the Health bridge syncs a night from Health Connect.',
                'resting_hr' => 'Resting heart rate shows up after the Health bridge syncs it from Health Connect.',
                'weight' => 'No weight is stored yet. It appears when Health Connect has a weight, or when you log one here.',
                'activities' => 'Connect Strava in Settings, Health, to see rides, runs, walks, and hikes.',
            ],
        ];
    }

    public static function days(int $days): int
    {
        return in_array($days, [7, 30, 90], true) ? $days : 30;
    }

    /**
     * @return array{activities: list<array<string, mixed>>}
     */
    public function activities(int $userId, string $from, int $limit = 12): array
    {
        $limit = max(1, min(50, $limit));
        $rows = $this->db->fetchAll(
            'SELECT id, title, sport, started_at, minutes, distance_m, elevation_m, avg_hr, zone_offset_minutes
             FROM health_workouts
             WHERE user_id = ? AND authority = \'strava\' AND CAST(started_at AS date) >= ?
             ORDER BY started_at DESC
             LIMIT 50',
            [$userId, $from]
        );
        $rows = array_slice($rows, 0, $limit);
        $out = [];
        foreach ($rows as $row) {
            $out[] = self::activity($row);
        }

        return ['activities' => $out];
    }

    /**
     * @return array<string, mixed>
     */
    public function week(int $userId, ?string $today = null): array
    {
        $today = $today ?? $this->clock->today();
        $start = (new \DateTimeImmutable($today))->modify('monday this week')->format('Y-m-d');
        $rows = $this->db->fetchAll(
            'SELECT sport, distance_m, minutes
             FROM health_workouts
             WHERE user_id = ? AND authority = \'strava\'
               AND CAST(started_at AS date) >= ? AND CAST(started_at AS date) <= ?',
            [$userId, $start, $today]
        );
        $totals = ['rides' => 0, 'runs' => 0, 'walks' => 0, 'hikes' => 0, 'other' => 0, 'distance_m' => 0.0, 'moving_min' => 0.0];
        foreach ($rows as $row) {
            $sport = strtolower((string) ($row['sport'] ?? ''));
            $bucket = match (true) {
                str_contains($sport, 'ride') || str_contains($sport, 'cycl') => 'rides',
                str_contains($sport, 'run') => 'runs',
                str_contains($sport, 'walk') => 'walks',
                str_contains($sport, 'hike') => 'hikes',
                default => 'other',
            };
            $totals[$bucket]++;
            $totals['distance_m'] += (float) ($row['distance_m'] ?? 0);
            $totals['moving_min'] += (float) ($row['minutes'] ?? 0);
        }
        $totals['distance_m'] = round($totals['distance_m'], 1);
        $totals['moving_min'] = round($totals['moving_min'], 1);
        $totals['from'] = $start;
        $totals['to'] = $today;

        return $totals;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function bodyWeight(int $userId, string $from, string $to): array
    {
        $rows = $this->db->fetchAll(
            'SELECT day, value, authority FROM health_points
             WHERE user_id = ? AND metric = \'body\' AND value IS NOT NULL AND day >= ? AND day <= ?
             ORDER BY day',
            [$userId, $from, $to]
        );
        $out = [];
        foreach ($rows as $row) {
            $lb = (float) $row['value'];
            $out[] = [
                'day' => (string) $row['day'],
                'lb' => $lb,
                'kg' => round($lb / 2.2046226218, 2),
                'authority' => (string) $row['authority'],
            ];
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public static function activity(array $row): array
    {
        return [
            'id'          => (int) ($row['id'] ?? 0),
            'title'       => (string) ($row['title'] ?? ''),
            'sport'       => isset($row['sport']) && $row['sport'] !== null ? (string) $row['sport'] : null,
            'started_at'  => (string) ($row['started_at'] ?? ''),
            'minutes'     => isset($row['minutes']) && $row['minutes'] !== null ? (float) $row['minutes'] : null,
            'distance_m'  => isset($row['distance_m']) && $row['distance_m'] !== null ? (float) $row['distance_m'] : null,
            'elevation_m' => isset($row['elevation_m']) && $row['elevation_m'] !== null ? (float) $row['elevation_m'] : null,
            'avg_hr'      => isset($row['avg_hr']) && $row['avg_hr'] !== null ? (float) $row['avg_hr'] : null,
            'zone_offset_minutes' => isset($row['zone_offset_minutes']) && $row['zone_offset_minutes'] !== null ? (int) $row['zone_offset_minutes'] : null,
        ];
    }
}
