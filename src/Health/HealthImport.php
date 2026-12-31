<?php

declare(strict_types=1);

namespace Dashboard\Health;

use Dashboard\DB\Database;
use Dashboard\Support\Clock;
use Dashboard\Support\ValidationException;

/**
 * Writes a batch of Samsung Health export points. Health Connect and manual
 * rows for the same metric and day stay as they are.
 */
final class HealthImport
{
    public const MAX_POINTS = 500;
    public const SOURCE = 'samsung_health_export';
    public const AUTHORITY = 'samsung';

    public function __construct(
        private readonly Database $db,
        private readonly Clock $clock,
        private readonly ?HealthService $health = null,
    ) {}

    /**
     * @param array<string, mixed> $body
     * @return array{ok: bool, dry_run: bool, metrics: array<string, array<string, mixed>>}
     */
    public function import(int $userId, array $body): array
    {
        $source = strtolower(trim((string) ($body['source'] ?? self::SOURCE)));
        if ($source !== self::SOURCE) {
            throw ValidationException::withFields(['source' => 'Source must be samsung_health_export.']);
        }
        $authority = strtolower(trim((string) ($body['authority'] ?? self::AUTHORITY)));
        if ($authority !== self::AUTHORITY) {
            throw ValidationException::withFields(['authority' => 'Authority must be samsung.']);
        }
        $dry = !empty($body['dry_run']);
        $raw = $body['points'] ?? null;
        if (!is_array($raw) || $raw === []) {
            throw ValidationException::withFields(['points' => 'Provide at least one point.']);
        }
        if (count($raw) > self::MAX_POINTS) {
            throw ValidationException::withFields(['points' => 'Send at most ' . self::MAX_POINTS . ' points.']);
        }

        $parsed = [];
        $invalid = [];
        foreach ($raw as $index => $point) {
            if (!is_array($point)) {
                $invalid['unknown'] = ($invalid['unknown'] ?? 0) + 1;
                continue;
            }
            try {
                $parsed[] = $this->parsePoint($point, (int) $index);
            } catch (ValidationException) {
                $metric = strtolower(trim((string) ($point['metric'] ?? 'unknown')));
                $invalid[$metric !== '' ? $metric : 'unknown'] = ($invalid[$metric !== '' ? $metric : 'unknown'] ?? 0) + 1;
            }
        }

        $metrics = [];
        foreach ($invalid as $metric => $count) {
            $metrics[$metric] = $this->emptyCounts();
            $metrics[$metric]['invalid'] = $count;
        }

        $days = [];
        $sleepDays = [];
        $write = function () use ($userId, $parsed, $dry, &$metrics, &$days, &$sleepDays): void {
            foreach ($parsed as $point) {
                $metric = $point['metric'];
                if (!isset($metrics[$metric])) {
                    $metrics[$metric] = $this->emptyCounts();
                }
                $this->touchDay($metrics[$metric], $point['day']);
                if ($this->blocked($userId, $point)) {
                    $metrics[$metric]['skipped_hc_or_manual']++;
                    continue;
                }
                $existing = $this->existing($userId, $point);
                if ($existing !== null) {
                    if ($this->sameValue($existing, $point)) {
                        $metrics[$metric]['skipped_duplicate']++;
                        continue;
                    }
                    if (!$dry) {
                        $this->writePoint($userId, $point);
                    }
                    $metrics[$metric]['updated']++;
                    $days[$point['day']] = true;
                    if ($metric === 'sleep' && !$point['session_only']) {
                        $sleepDays[$point['day']] = $point;
                    }
                    continue;
                }
                if (!$dry) {
                    $this->writePoint($userId, $point);
                }
                $metrics[$metric]['inserted']++;
                $days[$point['day']] = true;
                if ($metric === 'sleep' && !$point['session_only']) {
                    $sleepDays[$point['day']] = $point;
                }
            }
        };

        if ($dry) {
            $write();
        } else {
            $this->db->transaction($write);
            if ($days !== []) {
                $this->health()->rebuildDays($userId, array_keys($days));
            }
            foreach ($sleepDays as $day => $point) {
                $this->applySleepStages($userId, (string) $day, $point);
            }
        }

        ksort($metrics);

        return ['ok' => true, 'dry_run' => $dry, 'metrics' => $metrics];
    }

    /**
     * @param array<string, mixed> $point
     * @return array<string, mixed>
     */
    private function parsePoint(array $point, int $index): array
    {
        $metric = strtolower(str_replace([' ', '-'], '_', trim((string) ($point['metric'] ?? ''))));
        if ($metric === '' || !$this->knownMetric($metric)) {
            throw ValidationException::withFields(['points' => 'Point ' . $index . ' has an unknown metric.']);
        }
        $external = trim((string) ($point['external_id'] ?? ''));
        if ($external === '' || strlen($external) > 80) {
            throw ValidationException::withFields(['points' => 'Point ' . $index . ' needs an external_id.']);
        }
        $offset = 0;
        if (isset($point['zone_offset_minutes']) && is_numeric($point['zone_offset_minutes'])) {
            $offset = (int) $point['zone_offset_minutes'];
        }
        $start = $this->instant($point['start'] ?? $point['start_time'] ?? null);
        $end = $this->instant($point['end'] ?? $point['end_time'] ?? null);
        $day = trim((string) ($point['day'] ?? ''));
        if ($day === '' && $start !== null) {
            $stamp = ($metric === 'sleep' && $end !== null) ? $end : $start;
            $day = HealthIngest::localDay($stamp, $offset);
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $day) !== 1 || $day < '2010-01-01') {
            throw ValidationException::withFields(['points' => 'Point ' . $index . ' needs a local day.']);
        }
        $values = is_array($point['values'] ?? null) ? $point['values'] : [];
        $value = $point['value'] ?? ($values['value'] ?? $values['avg'] ?? $values['mean'] ?? null);
        $sessionOnly = false;
        if ($metric === 'exercise') {
            if ($start === null || $end === null) {
                throw ValidationException::withFields(['points' => 'Point ' . $index . ' needs exercise start and end.']);
            }
            $minutes = (strtotime($end . ' UTC') - strtotime($start . ' UTC')) / 60;
            if ($minutes <= 0 || $minutes > 1440) {
                throw ValidationException::withFields(['points' => 'Point ' . $index . ' exercise length is out of range.']);
            }
            $value = $minutes;
            $sessionOnly = true;
        } elseif ($metric === 'sleep' && $start !== null && $end !== null && !str_starts_with($external, 'sleep:')) {
            $sessionOnly = true;
            if ($value === null || $value === '') {
                $value = (strtotime($end . ' UTC') - strtotime($start . ' UTC')) / 60;
            }
        } elseif ($metric === 'sleep' && $start !== null && $end !== null && ($value === null || $value === '')) {
            $value = (strtotime($end . ' UTC') - strtotime($start . ' UTC')) / 60;
        }
        if (!is_numeric($value)) {
            throw ValidationException::withFields(['points' => 'Point ' . $index . ' needs a value.']);
        }
        if ($metric === 'oxygen_sat' && ((float) $value < 70 || (float) $value > 100)) {
            throw ValidationException::withFields(['points' => 'Point ' . $index . ' SpO2 is out of range.']);
        }
        if ($metric === 'sleep' && $start !== null && $end !== null && !str_starts_with($external, 'sleep:')) {
            $sessionMin = (strtotime($end . ' UTC') - strtotime($start . ' UTC')) / 60;
            if ($sessionMin > 16 * 60) {
                throw ValidationException::withFields(['points' => 'Point ' . $index . ' sleep session is longer than 16 hours.']);
            }
        }
        $unit = trim((string) ($point['unit'] ?? ''));
        if ($unit === '') {
            $unit = match ($metric) {
                'heart_rate' => 'bpm',
                'exercise' => 'min',
                default => HealthKinds::unitForMetric($metric),
            };
        }
        $provenance = is_array($point['provenance'] ?? null) ? $point['provenance'] : [];
        $provenance['source'] = self::SOURCE;
        $provenance['provider'] = 'samsung';
        foreach (['device', 'pkg', 'pkg_name', 'deviceuuid'] as $key) {
            $raw = $point[$key] ?? $provenance[$key] ?? null;
            if (is_string($raw) && $raw !== '') {
                $provenance[$key === 'pkg_name' ? 'pkg' : $key] = mb_substr($raw, 0, 80, 'UTF-8');
            }
        }

        return [
            'metric' => $metric,
            'day' => $day,
            'value' => (float) $value,
            'unit' => mb_substr($unit, 0, 16, 'UTF-8'),
            'external_id' => $external,
            'start' => $start,
            'end' => $end,
            'offset' => $offset,
            'values' => $values,
            'provenance' => $provenance,
            'session_only' => $sessionOnly,
        ];
    }

    private function knownMetric(string $metric): bool
    {
        return in_array($metric, HealthKinds::METRICS, true)
            || in_array($metric, ['heart_rate', 'exercise'], true);
    }

    /**
     * @param array<string, mixed> $point
     */
    private function blocked(int $userId, array $point): bool
    {
        $metric = $point['metric'];
        $day = $point['day'];
        if ($metric === 'exercise') {
            return $this->db->fetchOne(
                'SELECT id FROM health_workouts
                 WHERE user_id = ? AND authority IN (\'health_connect\', \'manual\')
                   AND (started_at + (COALESCE(zone_offset_minutes, 0) * INTERVAL \'1 minute\'))::date = ?::date
                 LIMIT 1',
                [$userId, $day]
            ) !== null;
        }
        if ($metric === 'heart_rate') {
            return $this->db->fetchOne(
                'SELECT id FROM health_samples
                 WHERE user_id = ? AND kind = \'heart_rate\'
                   AND source IN (\'health_connect\', \'manual\')
                   AND (started_at + (zone_offset_minutes * INTERVAL \'1 minute\'))::date = ?::date
                 LIMIT 1',
                [$userId, $day]
            ) !== null;
        }
        if (!in_array($metric, HealthKinds::METRICS, true)) {
            return false;
        }

        return $this->db->fetchOne(
            'SELECT id FROM health_points
             WHERE user_id = ? AND metric = ? AND day = ?
               AND authority IN (\'health_connect\', \'manual\')
             LIMIT 1',
            [$userId, $metric, $day]
        ) !== null;
    }

    /**
     * @param array<string, mixed> $point
     * @return array<string, mixed>|null
     */
    private function existing(int $userId, array $point): ?array
    {
        if ($point['metric'] === 'exercise') {
            return $this->db->fetchOne(
                'SELECT id, minutes AS value FROM health_workouts WHERE user_id = ? AND dedupe_key = ?',
                [$userId, $this->dedupe($point)]
            );
        }
        if ($point['metric'] === 'heart_rate' || $point['session_only']) {
            return $this->db->fetchOne(
                'SELECT id, value, value_min, value_max FROM health_samples WHERE user_id = ? AND dedupe_key = ?',
                [$userId, $this->dedupe($point)]
            );
        }

        return $this->db->fetchOne(
            'SELECT id, value FROM health_points WHERE user_id = ? AND dedupe_key = ?',
            [$userId, $this->dedupe($point)]
        );
    }

    /**
     * @param array<string, mixed> $existing
     * @param array<string, mixed> $point
     */
    private function sameValue(array $existing, array $point): bool
    {
        if (!isset($existing['value']) || !is_numeric($existing['value'])) {
            return false;
        }
        if (abs((float) $existing['value'] - (float) $point['value']) >= 0.0001) {
            return false;
        }
        if ($point['metric'] === 'heart_rate') {
            $min = $point['values']['min'] ?? $point['value'];
            $max = $point['values']['max'] ?? $point['value'];
            if (isset($existing['value_min']) && is_numeric($min) && abs((float) $existing['value_min'] - (float) $min) >= 0.0001) {
                return false;
            }
            if (isset($existing['value_max']) && is_numeric($max) && abs((float) $existing['value_max'] - (float) $max) >= 0.0001) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<string, mixed> $point
     */
    private function writePoint(int $userId, array $point): void
    {
        if ($point['metric'] === 'exercise') {
            $this->writeWorkout($userId, $point);
            $this->writeSample($userId, $point, 'exercise');

            return;
        }
        if ($point['metric'] === 'heart_rate') {
            $this->writeSample($userId, $point, 'heart_rate');

            return;
        }
        if ($point['session_only'] && $point['metric'] === 'sleep') {
            $this->writeSample($userId, $point, 'sleep');

            return;
        }
        if ($point['metric'] === 'snoring_min') {
            $this->writeSample($userId, $point, 'snoring');
        }
        if ($point['metric'] === 'sleep_apnea') {
            $this->writeSample($userId, $point, 'sleep_apnea');
        }
        $this->db->execute(
            'INSERT INTO health_points (user_id, metric, day, value, unit, authority, provenance, note, dedupe_key)
             VALUES (?, ?, ?, ?, ?, ?, ?::jsonb, ?, ?)
             ON CONFLICT (user_id, dedupe_key) DO UPDATE SET
                value = EXCLUDED.value, unit = EXCLUDED.unit, authority = EXCLUDED.authority,
                provenance = EXCLUDED.provenance, day = EXCLUDED.day, metric = EXCLUDED.metric',
            [
                $userId,
                $point['metric'],
                $point['day'],
                $point['value'],
                $point['unit'],
                self::AUTHORITY,
                json_encode($point['provenance'], JSON_THROW_ON_ERROR),
                null,
                $this->dedupe($point),
            ]
        );
    }

    /**
     * @param array<string, mixed> $point
     */
    private function writeSample(int $userId, array $point, string $kind): void
    {
        $start = $point['start'] ?? ($point['day'] . ' 12:00:00');
        $detail = $kind === 'sleep' ? $this->cappedStages($point) : $point['values'];
        $min = isset($point['values']['min']) && is_numeric($point['values']['min']) ? (float) $point['values']['min'] : null;
        $max = isset($point['values']['max']) && is_numeric($point['values']['max']) ? (float) $point['values']['max'] : null;
        $this->db->execute(
            'INSERT INTO health_samples (
                user_id, kind, source, external_id, started_at, ended_at, zone_offset_minutes,
                value, value_min, value_max, detail, dedupe_key
             ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?::jsonb, ?)
             ON CONFLICT (user_id, dedupe_key) DO UPDATE SET
                started_at = EXCLUDED.started_at, ended_at = EXCLUDED.ended_at,
                zone_offset_minutes = EXCLUDED.zone_offset_minutes, value = EXCLUDED.value,
                value_min = EXCLUDED.value_min, value_max = EXCLUDED.value_max,
                detail = EXCLUDED.detail, updated_at = (now() AT TIME ZONE \'UTC\')',
            [
                $userId,
                $kind,
                self::SOURCE,
                $point['external_id'],
                $start,
                $point['end'],
                $point['offset'],
                $point['value'],
                $min,
                $max,
                json_encode($detail === [] ? new \stdClass() : $detail, JSON_THROW_ON_ERROR),
                $this->dedupe($point),
            ]
        );
    }

    /**
     * @param array<string, mixed> $point
     */
    private function writeWorkout(int $userId, array $point): void
    {
        $values = $point['values'];
        $title = trim((string) ($values['title'] ?? $values['activity'] ?? 'Exercise'));
        $title = mb_substr($title !== '' ? $title : 'Exercise', 0, 80, 'UTF-8');
        $sport = isset($values['activity']) ? mb_substr((string) $values['activity'], 0, 32, 'UTF-8') : null;
        $distance = isset($values['distance']) && is_numeric($values['distance']) ? (float) $values['distance'] : null;
        $avgHr = isset($values['mean_heart_rate']) && is_numeric($values['mean_heart_rate']) ? (float) $values['mean_heart_rate'] : null;
        $this->db->execute(
            'INSERT INTO health_workouts (
                user_id, title, started_at, ended_at, minutes, authority, provenance, dedupe_key,
                sport, distance_m, avg_hr, zone_offset_minutes
             ) VALUES (?, ?, ?, ?, ?, ?, ?::jsonb, ?, ?, ?, ?, ?)
             ON CONFLICT (user_id, dedupe_key) DO UPDATE SET
                title = EXCLUDED.title, started_at = EXCLUDED.started_at, ended_at = EXCLUDED.ended_at,
                minutes = EXCLUDED.minutes, sport = EXCLUDED.sport, distance_m = EXCLUDED.distance_m,
                avg_hr = EXCLUDED.avg_hr, zone_offset_minutes = EXCLUDED.zone_offset_minutes,
                provenance = EXCLUDED.provenance',
            [
                $userId,
                $title,
                $point['start'],
                $point['end'],
                round((float) $point['value'], 2),
                self::AUTHORITY,
                json_encode($point['provenance'] + [
                    'calories' => $values['calories'] ?? null,
                    'max_heart_rate' => $values['max_heart_rate'] ?? null,
                ], JSON_THROW_ON_ERROR),
                $this->dedupe($point),
                $sport,
                $distance,
                $avgHr,
                $point['offset'],
            ]
        );
    }

    /**
     * @param array<string, mixed> $point
     * @return array<string, float>
     */
    public static function cappedStages(array $point): array
    {
        $stages = [
            'deep_min' => (float) ($point['values']['deep_min'] ?? 0),
            'light_min' => (float) ($point['values']['light_min'] ?? 0),
            'rem_min' => (float) ($point['values']['rem_min'] ?? 0),
            'awake_min' => (float) ($point['values']['awake_min'] ?? 0),
        ];
        $sleep = $stages['deep_min'] + $stages['light_min'] + $stages['rem_min'];
        $total = (float) $point['value'];
        if ($sleep > $total && $sleep > 0) {
            $scale = $total / $sleep;
            $stages['deep_min'] *= $scale;
            $stages['light_min'] *= $scale;
            $stages['rem_min'] *= $scale;
        }
        foreach ($stages as $key => $minutes) {
            $stages[$key] = round($minutes, 2);
        }
        $stages['total_min'] = round($total, 2);

        return $stages;
    }

    /**
     * @param array<string, mixed> $point
     */
    private function applySleepStages(int $userId, string $day, array $point): void
    {
        $stages = self::cappedStages($point);
        $this->db->execute(
            'INSERT INTO health_daily (
                user_id, day, sleep_deep_min, sleep_light_min, sleep_rem_min, sleep_awake_min
             ) VALUES (?, ?, ?, ?, ?, ?)
             ON CONFLICT (user_id, day) DO UPDATE SET
                sleep_deep_min = CASE WHEN health_daily.sleep_authority = \'samsung\' OR health_daily.sleep_authority IS NULL
                    THEN EXCLUDED.sleep_deep_min ELSE health_daily.sleep_deep_min END,
                sleep_light_min = CASE WHEN health_daily.sleep_authority = \'samsung\' OR health_daily.sleep_authority IS NULL
                    THEN EXCLUDED.sleep_light_min ELSE health_daily.sleep_light_min END,
                sleep_rem_min = CASE WHEN health_daily.sleep_authority = \'samsung\' OR health_daily.sleep_authority IS NULL
                    THEN EXCLUDED.sleep_rem_min ELSE health_daily.sleep_rem_min END,
                sleep_awake_min = CASE WHEN health_daily.sleep_authority = \'samsung\' OR health_daily.sleep_authority IS NULL
                    THEN EXCLUDED.sleep_awake_min ELSE health_daily.sleep_awake_min END,
                updated_at = (now() AT TIME ZONE \'UTC\')',
            [$userId, $day, $stages['deep_min'], $stages['light_min'], $stages['rem_min'], $stages['awake_min']]
        );
    }

    /**
     * @param array<string, mixed> $counts
     */
    private function touchDay(array &$counts, string $day): void
    {
        if ($counts['first_day'] === null || $day < $counts['first_day']) {
            $counts['first_day'] = $day;
        }
        if ($counts['last_day'] === null || $day > $counts['last_day']) {
            $counts['last_day'] = $day;
        }
    }

    /**
     * @return array{inserted: int, updated: int, skipped_hc_or_manual: int, skipped_duplicate: int, invalid: int, first_day: ?string, last_day: ?string}
     */
    private function emptyCounts(): array
    {
        return [
            'inserted' => 0,
            'updated' => 0,
            'skipped_hc_or_manual' => 0,
            'skipped_duplicate' => 0,
            'invalid' => 0,
            'first_day' => null,
            'last_day' => null,
        ];
    }

    /**
     * @param array<string, mixed> $point
     */
    private function dedupe(array $point): string
    {
        return substr(self::SOURCE . ':' . $point['metric'] . ':' . $point['external_id'], 0, 160);
    }

    private function instant(mixed $value): ?string
    {
        if (!is_string($value) || trim($value) === '') {
            return null;
        }
        $parsed = HealthIngest::instant(trim($value), 0);
        if ($parsed !== null) {
            return $parsed['utc'];
        }
        if (preg_match('/^(\d{4}-\d{2}-\d{2})[ T](\d{2}:\d{2}:\d{2})(?:\.\d+)?$/', trim($value), $m) === 1) {
            return $m[1] . ' ' . $m[2];
        }

        return null;
    }

    private function health(): HealthService
    {
        return $this->health ?? new HealthService($this->db, $this->clock);
    }
}
