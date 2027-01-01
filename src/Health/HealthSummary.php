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
    public function summary(int $userId, int $days = 30, mixed $limit = null, mixed $offset = null, mixed $cursor = null): array
    {
        $days = self::days($days);
        $today = $this->clock->today();
        $from = (new \DateTimeImmutable($today))->modify('-' . ($days - 1) . ' days')->format('Y-m-d');
        $rows = $this->db->fetchAll(
            'SELECT day, steps, sleep_minutes, sleep_deep_min, sleep_light_min, sleep_rem_min, sleep_awake_min,
                    resting_hr, weight_kg, hrv_ms, steps_authority, sleep_authority, resting_authority, weight_authority,
                    hrv_authority, extras
             FROM health_daily
             WHERE user_id = ? AND day >= ? AND day <= ?
             ORDER BY day',
            [$userId, $from, $today]
        );
        $steps = [];
        $sleep = [];
        $resting = [];
        $weight = [];
        $metrics = [];
        foreach (HealthKinds::extraMetrics() as $metric) {
            $metrics[$metric] = [];
        }
        $metrics['hrv'] = [];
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
            if ($row['hrv_ms'] !== null) {
                $metrics['hrv'][] = ['day' => $day, 'value' => (float) $row['hrv_ms'], 'authority' => $row['hrv_authority']];
            }
            $extras = is_string($row['extras'] ?? null) ? json_decode((string) $row['extras'], true) : ($row['extras'] ?? []);
            if (is_array($extras)) {
                foreach ($extras as $metric => $value) {
                    if ($metric === 'hrv' || !is_string($metric) || !is_numeric($value) || !isset($metrics[$metric])) {
                        continue;
                    }
                    $metrics[$metric][] = ['day' => $day, 'value' => (float) $value, 'unit' => HealthKinds::unitForMetric($metric)];
                }
            }
        }
        if ($weight === []) {
            $weight = $this->bodyWeight($userId, $from, $today);
        }
        $activities = $this->activities($userId, $from, $limit ?? 12, $offset, $cursor);
        $exercise = $this->sessions($userId, $from, $today, 'exercise', $limit, $offset, $cursor);
        $mindfulness = $this->sessions($userId, $from, $today, 'mindfulness', $limit, $offset, $cursor);
        $strava = (new StravaSettings($this->db))->view();
        $report = $this->bridgeReport($userId);
        $bridgeEmpty = $report['empty_reason'];
        $synced = $report['last_sync'] !== null && $bridgeEmpty === null;
        $rangeNote = $synced ? 'No samples in this range. Last sync ' . $report['last_sync'] . '.' : null;
        $vitalsEmpty = $steps === [] && $sleep === [] && $resting === [] && $weight === [];

        return [
            'metric_ids'  => [],
            'days'        => $days,
            'from'        => $from,
            'to'          => $today,
            'steps'       => $steps,
            'sleep'       => $sleep,
            'resting_hr'  => $resting,
            'weight'      => $weight,
            'metrics'     => $metrics,
            'units'       => (new HealthDays($this->db, $this->clock))->units($userId),
            'exercise'    => $exercise['sessions'],
            'mindfulness' => $mindfulness['sessions'],
            'activities'  => $activities['activities'],
            'exercise_next_cursor' => $exercise['next_cursor'],
            'mindfulness_next_cursor' => $mindfulness['next_cursor'],
            'activities_next_cursor' => $activities['next_cursor'],
            'limit' => $exercise['limit'],
            'offset' => $exercise['offset'],
            'week'        => $this->week($userId, $today),
            'ingest'      => $report['ingest'],
            'strava'      => [
                'connected' => $strava['connected'],
                'athlete_id' => $strava['athlete_id'],
            ],
            'checklist'   => [
                'steps' => $report['steps'],
                'ready' => $report['ready'],
                'last_sync' => $report['last_sync'],
            ],
            'empty_reason' => $vitalsEmpty ? ($bridgeEmpty ?? $rangeNote ?? 'No samples in this range.') : null,
            'empty'       => [
                'steps' => $steps === [] ? ($bridgeEmpty ?? $rangeNote ?? 'Steps show up after the Health bridge on the phone syncs. Settings, Health, create a bridge token, then enter the dashboard URL and that token in the app.') : '',
                'sleep' => $sleep === [] ? ($bridgeEmpty ?? $rangeNote ?? 'Sleep and its stages show up after the Health bridge syncs a night from Health Connect.') : '',
                'resting_hr' => $resting === [] ? ($bridgeEmpty ?? $rangeNote ?? 'Resting heart rate shows up after the Health bridge syncs it from Health Connect.') : '',
                'weight' => $weight === [] ? ($bridgeEmpty ?? $rangeNote ?? 'No weight is stored yet. It appears when Health Connect has a weight, or when you log one here.') : '',
                'activities' => $activities['activities'] === []
                    ? ($strava['connected'] ? 'No Strava activities in this range.' : 'Connect Strava in Settings, Health, to see rides, runs, walks, and hikes.')
                    : '',
                'exercise' => $exercise['sessions'] === [] ? 'No Health Connect exercise sessions in this range.' : '',
                'mindfulness' => $mindfulness['sessions'] === [] ? 'No mindfulness sessions in this range.' : '',
            ],
        ];
    }

    /**
     * @return array{sessions: list<array<string, mixed>>, limit: int, offset: int, next_cursor: string|null}
     */
    private function sessions(int $userId, string $from, string $to, string $kind, mixed $limit = null, mixed $offset = null, mixed $cursor = null): array
    {
        $page = HealthPage::parse($limit, $offset, $cursor, 50, 50);
        $rows = $this->db->fetchAll(
            'SELECT id, started_at, ended_at, value, detail, zone_offset_minutes, source, external_id, dedupe_key
             FROM health_samples
             WHERE user_id = ? AND kind = ? AND hidden_at IS NULL
               AND (started_at + (zone_offset_minutes * INTERVAL \'1 minute\'))::date >= ?::date
               AND (started_at + (zone_offset_minutes * INTERVAL \'1 minute\'))::date <= ?::date
             ORDER BY started_at DESC, id DESC
             LIMIT ? OFFSET ?',
            [$userId, $kind, $from, $to, $page['limit'] + 1, $page['offset']]
        );
        $cut = HealthPage::slice($rows, $page['limit'], $page['offset']);
        $rows = $cut['rows'];
        $hidden = [];
        if ($kind === 'exercise') {
            foreach ($this->db->fetchAll(
                'SELECT dedupe_key FROM health_workouts WHERE user_id = ? AND superseded_by IS NOT NULL',
                [$userId]
            ) as $gone) {
                $hidden[(string) $gone['dedupe_key']] = true;
            }
        }
        $out = [];
        foreach ($rows as $row) {
            if ($kind === 'exercise') {
                $detailPeek = is_string($row['detail']) ? json_decode($row['detail'], true) : $row['detail'];
                $detailPeek = is_array($detailPeek) ? $detailPeek : [];
                $titlePeek = (string) ($detailPeek['title'] ?? 'Exercise');
                $minutesPeek = $detailPeek['key_minutes'] ?? $row['value'];
                $dayPeek = HealthIngest::localDay((string) $row['started_at'], (int) $row['zone_offset_minutes']);
                $key = HealthIngest::workoutKey((string) $row['source'], isset($row['external_id']) ? (string) $row['external_id'] : null, (string) $row['dedupe_key'], $dayPeek, $titlePeek, $minutesPeek);
                if (isset($hidden[$key])) {
                    continue;
                }
            }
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

        return [
            'sessions' => $out,
            'limit' => $cut['limit'],
            'offset' => $cut['offset'],
            'next_cursor' => $cut['next_cursor'],
        ];
    }

    /**
     * Bridge token, whether the phone has posted, and the last sync.
     *
     * @return array<string, mixed>
     */
    public function setup(int $userId): array
    {
        $report = $this->bridgeReport($userId);

        return [
            'steps' => $report['steps'],
            'ready' => $report['ready'],
            'last_sync' => $report['last_sync'],
            'empty_reason' => $report['empty_reason'],
        ];
    }

    /**
     * @return array{steps: list<array<string, mixed>>, ready: bool, last_sync: ?string, empty_reason: ?string, ingest: array<string, mixed>}
     */
    private function bridgeReport(int $userId): array
    {
        $view = (new BridgeToken($this->db))->view($userId);
        $token = is_array($view['token'] ?? null);
        $ingest = is_array($view['ingest'] ?? null) ? $view['ingest'] : [];
        $last = isset($ingest['last_ok_at']) && is_string($ingest['last_ok_at']) && $ingest['last_ok_at'] !== ''
            ? $ingest['last_ok_at']
            : null;
        $error = isset($ingest['last_error']) && is_string($ingest['last_error']) && $ingest['last_error'] !== ''
            ? $ingest['last_error']
            : null;
        $permissionMissing = $error !== null && preg_match('/permission|denied|not granted/i', $error) === 1;
        $reason = null;
        if ($permissionMissing) {
            $reason = 'Health Connect permission is missing. ' . $error;
        } elseif (!$token) {
            $reason = 'No bridge token yet. Create one on Settings, Health, then enter the dashboard URL and that token in the phone app.';
        } elseif ($last === null) {
            $reason = 'No bridge data received yet.';
        }
        $steps = [
            [
                'key' => 'token',
                'label' => 'Bridge token',
                'done' => $token,
                'detail' => $token ? 'A bridge token is saved.' : 'Create a bridge token on Settings, Health.',
            ],
            [
                'key' => 'bridge',
                'label' => 'Health Connect bridge',
                'done' => $last !== null && !$permissionMissing,
                'detail' => $last !== null && !$permissionMissing
                    ? 'The phone has posted Health Connect samples.'
                    : ($permissionMissing ? $error : 'No bridge data received yet.'),
            ],
            [
                'key' => 'last_sync',
                'label' => 'Last sync',
                'done' => $last !== null,
                'detail' => $last !== null ? $last : 'No sync yet.',
            ],
            [
                'key' => 'permission',
                'label' => 'Health Connect permission',
                'done' => $last !== null && !$permissionMissing,
                'detail' => $permissionMissing
                    ? $error
                    : ($last !== null ? 'Health Connect reads are reaching the dashboard.' : 'Not confirmed until the phone syncs.'),
            ],
        ];
        $ready = true;
        foreach ($steps as $step) {
            if ($step['done'] !== true) {
                $ready = false;
                break;
            }
        }

        return [
            'steps' => $steps,
            'ready' => $ready,
            'last_sync' => $last,
            'empty_reason' => $reason,
            'ingest' => $ingest,
        ];
    }

    public static function days(int $days): int
    {
        return in_array($days, [7, 30, 90], true) ? $days : 30;
    }

    /**
     * @return array{activities: list<array<string, mixed>>}
     */
    public function activities(int $userId, string $from, mixed $limit = 12, mixed $offset = null, mixed $cursor = null): array
    {
        $page = HealthPage::parse($limit, $offset, $cursor, 12, 50);
        $rows = $this->db->fetchAll(
            'SELECT id, title, sport, started_at, minutes, distance_m, elevation_m, avg_hr, zone_offset_minutes
             FROM health_workouts
             WHERE user_id = ? AND authority = \'strava\' AND superseded_by IS NULL AND hidden_at IS NULL AND CAST(started_at AS date) >= ?
             ORDER BY started_at DESC, id DESC
             LIMIT ? OFFSET ?',
            [$userId, $from, $page['limit'] + 1, $page['offset']]
        );
        $cut = HealthPage::slice($rows, $page['limit'], $page['offset']);
        $out = [];
        foreach ($cut['rows'] as $row) {
            $out[] = self::activity($row);
        }

        return [
            'activities' => $out,
            'limit' => $cut['limit'],
            'offset' => $cut['offset'],
            'next_cursor' => $cut['next_cursor'],
        ];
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
             WHERE user_id = ? AND authority = \'strava\' AND superseded_by IS NULL AND hidden_at IS NULL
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
