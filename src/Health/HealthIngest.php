<?php

declare(strict_types=1);

namespace Dashboard\Health;

use Dashboard\DB\Database;
use Dashboard\Support\Clock;
use Dashboard\Support\ValidationException;

/**
 * Accepts a Health Connect batch and folds it into health_samples,
 * health_points, and health_daily. A second post of the same source,
 * type, and start updates the row.
 */
final class HealthIngest
{
    public const MAX_RECORDS = 500;
    public const MAX_BYTES = 1000000;

    public function __construct(
        private readonly Database $db,
        private readonly Clock $clock,
        private readonly ?HealthService $health = null,
    ) {}

    /**
     * @param array<string, mixed> $body
     * @return array{ok: bool, counts: array<string, int>, rejected: int}
     */
    public function ingest(int $userId, array $body): array
    {
        $length = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
        if ($length > self::MAX_BYTES) {
            throw ValidationException::withFields(['body' => 'The batch is larger than 1 MB.']);
        }
        $parsed = self::parse($body);
        $windows = self::windows($body);
        $counts = ['steps_day' => 0, 'steps_bucket' => 0, 'sleep' => 0, 'heart_rate' => 0, 'resting_hr' => 0, 'weight' => 0, 'deleted' => 0];
        $days = [];
        $this->db->transaction(function () use ($userId, $parsed, $windows, &$counts, &$days): void {
            foreach ($windows as $window) {
                $rows = $this->db->fetchAll(
                    'SELECT started_at, ended_at, zone_offset_minutes, kind FROM health_samples
                     WHERE user_id = ? AND source = ? AND kind = ? AND started_at >= ? AND started_at < ?',
                    [$userId, $window['source'], $window['kind'], $window['start'], $window['end']]
                );
                foreach ($rows as $row) {
                    $stamp = (string) $row['kind'] === 'sleep' && $row['ended_at'] !== null
                        ? (string) $row['ended_at']
                        : (string) $row['started_at'];
                    $days[self::localDay($stamp, (int) $row['zone_offset_minutes'])] = true;
                }
                $this->db->execute(
                    'DELETE FROM health_samples
                     WHERE user_id = ? AND source = ? AND kind = ? AND started_at >= ? AND started_at < ?',
                    [$userId, $window['source'], $window['kind'], $window['start'], $window['end']]
                );
            }
            foreach ($parsed as $record) {
                $days[$record['local_day']] = true;
                if ($record['op'] === 'delete') {
                    $existing = $this->db->fetchOne(
                        'SELECT kind, started_at, ended_at, zone_offset_minutes FROM health_samples WHERE user_id = ? AND dedupe_key = ?',
                        [$userId, $record['dedupe_key']]
                    );
                    if ($existing !== null) {
                        $stamp = (string) $existing['kind'] === 'sleep' && $existing['ended_at'] !== null
                            ? (string) $existing['ended_at']
                            : (string) $existing['started_at'];
                        $days[self::localDay($stamp, (int) $existing['zone_offset_minutes'])] = true;
                    }
                    $this->db->execute(
                        'DELETE FROM health_samples WHERE user_id = ? AND dedupe_key = ?',
                        [$userId, $record['dedupe_key']]
                    );
                    $counts['deleted']++;
                    continue;
                }
                $this->db->execute(
                    'INSERT INTO health_samples (
                        user_id, kind, source, external_id, started_at, ended_at, zone_offset_minutes,
                        value, value_min, value_max, detail, dedupe_key
                     ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?::jsonb, ?)
                     ON CONFLICT (user_id, dedupe_key) DO UPDATE SET
                        kind = EXCLUDED.kind,
                        source = EXCLUDED.source,
                        external_id = EXCLUDED.external_id,
                        started_at = EXCLUDED.started_at,
                        ended_at = EXCLUDED.ended_at,
                        zone_offset_minutes = EXCLUDED.zone_offset_minutes,
                        value = EXCLUDED.value,
                        value_min = EXCLUDED.value_min,
                        value_max = EXCLUDED.value_max,
                        detail = EXCLUDED.detail,
                        updated_at = (now() AT TIME ZONE \'UTC\')',
                    [
                        $userId,
                        $record['kind'],
                        $record['source'],
                        $record['external_id'],
                        $record['started_at'],
                        $record['ended_at'],
                        $record['zone_offset_minutes'],
                        $record['value'],
                        $record['value_min'],
                        $record['value_max'],
                        json_encode($record['detail'], JSON_THROW_ON_ERROR),
                        $record['dedupe_key'],
                    ]
                );
                $counts[$record['kind']]++;
            }
            $this->rollDays($userId, array_keys($days));
            $this->remember($userId, $counts);
        });

        return ['ok' => true, 'counts' => $counts, 'rejected' => 0];
    }

    /**
     * @return array<string, mixed>
     */
    public function status(int $userId): array
    {
        $row = $this->db->fetchOne(
            'SELECT last_ok_at, last_error, last_at, counts FROM health_ingest WHERE user_id = ?',
            [$userId]
        );
        $counts = [];
        if ($row !== null) {
            $decoded = is_string($row['counts']) ? json_decode($row['counts'], true) : $row['counts'];
            if (is_array($decoded)) {
                foreach ($decoded as $key => $value) {
                    if (is_string($key) && is_numeric($value)) {
                        $counts[$key] = (int) $value;
                    }
                }
            }
        }

        return [
            'last_ok_at' => $row['last_ok_at'] ?? null,
            'last_error' => $row['last_error'] ?? null,
            'last_at'    => $row['last_at'] ?? null,
            'counts'     => $counts,
        ];
    }

    /**
     * @param array<string, mixed> $body
     * @return list<array<string, mixed>>
     */
    public static function parse(array $body): array
    {
        $source = strtolower(trim((string) ($body['source'] ?? 'health_connect')));
        $source = preg_replace('/[^a-z0-9_]/', '', $source) ?? '';
        if ($source === '' || strlen($source) > 32) {
            throw ValidationException::withFields(['source' => 'Source must be a short name.']);
        }
        $records = $body['records'] ?? null;
        $hasReplace = is_array($body['replace'] ?? null) && $body['replace'] !== [];
        if (!is_array($records) || ($records === [] && !$hasReplace)) {
            throw ValidationException::withFields(['records' => 'Provide at least one record.']);
        }
        if ($records === []) {
            return [];
        }
        if (count($records) > self::MAX_RECORDS) {
            throw ValidationException::withFields(['records' => 'Send at most ' . self::MAX_RECORDS . ' records.']);
        }
        $defaultOffset = self::offset($body['zone_offset_minutes'] ?? 0, 'zone_offset_minutes');
        $out = [];
        foreach ($records as $index => $record) {
            if (!is_array($record)) {
                throw ValidationException::withFields(['records' => 'Record ' . $index . ' must be an object.']);
            }
            foreach (self::expand($record, $source, $defaultOffset, (int) $index) as $item) {
                $out[] = $item;
            }
            if (count($out) > self::MAX_RECORDS) {
                throw ValidationException::withFields(['records' => 'Send at most ' . self::MAX_RECORDS . ' records.']);
            }
        }

        return $out;
    }

    /**
     * A replace window is the phone saying "these samples are the whole range."
     *
     * @param array<string, mixed> $body
     * @return list<array{source: string, kind: string, start: string, end: string}>
     */
    public static function windows(array $body): array
    {
        $raw = $body['replace'] ?? null;
        if ($raw === null) {
            return [];
        }
        if (!is_array($raw) || count($raw) > 20) {
            throw ValidationException::withFields(['replace' => 'Replace windows must be a short list.']);
        }
        $source = strtolower(trim((string) ($body['source'] ?? 'health_connect')));
        $source = preg_replace('/[^a-z0-9_]/', '', $source) ?? '';
        $allowed = ['steps_day', 'steps_bucket', 'sleep', 'heart_rate', 'resting_hr', 'weight'];
        $out = [];
        foreach ($raw as $window) {
            if (!is_array($window)) {
                throw ValidationException::withFields(['replace' => 'Each replace window must be an object.']);
            }
            $kind = (string) ($window['kind'] ?? '');
            if (!in_array($kind, $allowed, true)) {
                throw ValidationException::withFields(['replace' => 'Unknown replace kind.']);
            }
            $start = self::instant($window['start'] ?? null, 0);
            $end = self::instant($window['end'] ?? null, 0);
            if ($start === null || $end === null || $start['utc'] >= $end['utc']) {
                throw ValidationException::withFields(['replace' => 'A replace window needs a start before its end.']);
            }
            $out[] = ['source' => $source, 'kind' => $kind, 'start' => $start['utc'], 'end' => $end['utc']];
        }

        return $out;
    }

    public static function dedupeKey(string $source, string $kind, string $startedAt, ?string $externalId): string
    {
        $id = self::externalId($externalId);
        if ($id !== null) {
            return $source . ':' . $kind . ':' . $id;
        }
        $stamp = preg_replace('/[^0-9]/', '', $startedAt) ?? '';

        return $source . ':' . $kind . ':' . substr($stamp, 0, 14);
    }

    /**
     * @param array<string, mixed> $record
     * @return list<array<string, mixed>>
     */
    private static function expand(array $record, string $source, int $defaultOffset, int $index): array
    {
        $type = strtolower(str_replace([' ', '-'], '_', trim((string) ($record['type'] ?? ''))));
        $op = !empty($record['deleted']) || (($record['op'] ?? '') === 'delete') ? 'delete' : 'upsert';
        $externalId = self::externalId($record['id'] ?? $record['record_id'] ?? null);
        $offset = array_key_exists('zone_offset_minutes', $record)
            ? self::offset($record['zone_offset_minutes'], 'records')
            : $defaultOffset;
        $when = self::instant($record['start'] ?? $record['start_time'] ?? null, $offset);
        if ($op === 'delete') {
            if ($externalId === null) {
                throw ValidationException::withFields(['records' => 'Record ' . $index . ' needs an id to delete.']);
            }
            $when = $when ?? ['utc' => '1970-01-01 00:00:00', 'offset' => $offset];
            $end = self::instant($record['end'] ?? $record['end_time'] ?? null, $when['offset']);

            return [self::row($source, self::kindFor($type, $when['utc'], $end['utc'] ?? null), $externalId, $when, $end['utc'] ?? null, $when['offset'], null, null, null, [], 'delete')];
        }
        if ($when === null) {
            throw ValidationException::withFields(['records' => 'Record ' . $index . ' needs a start time.']);
        }
        $offset = $when['offset'];
        $end = self::instant($record['end'] ?? $record['end_time'] ?? null, $offset);
        $endAt = $end['utc'] ?? null;

        return match ($type) {
            'steps' => self::steps($record, $source, $externalId, $when, $endAt, $offset, $index),
            'sleep' => [self::sleep($record, $source, $externalId, $when, $endAt, $offset, $index)],
            'heart_rate' => [self::heart($record, $source, $externalId, $when, $endAt, $offset, $index)],
            'resting_heart_rate', 'resting_hr' => [self::resting($record, $source, $externalId, $when, $offset, $index)],
            'weight' => [self::weight($record, $source, $externalId, $when, $offset, $index)],
            default => throw ValidationException::withFields(['records' => 'Record ' . $index . ' has an unknown type.']),
        };
    }

    /**
     * @param array<string, mixed> $record
     * @param array{utc: string, offset: int} $when
     * @return list<array<string, mixed>>
     */
    private static function steps(array $record, string $source, ?string $externalId, array $when, ?string $endAt, int $offset, int $index): array
    {
        $count = self::number($record['count'] ?? $record['steps'] ?? null, 0, 200000, $index, 'step count');
        $span = $endAt === null ? 0 : strtotime($endAt . ' UTC') - strtotime($when['utc'] . ' UTC');
        $kind = $span >= 20 * 3600 ? 'steps_day' : 'steps_bucket';
        $rows = [self::row($source, $kind, $externalId, $when, $endAt, $offset, $count, null, null, [], 'upsert')];
        $buckets = $record['buckets'] ?? null;
        if (!is_array($buckets)) {
            return $rows;
        }
        if (count($buckets) > 48) {
            throw ValidationException::withFields(['records' => 'Record ' . $index . ' has too many step buckets.']);
        }
        foreach ($buckets as $bucket) {
            if (!is_array($bucket)) {
                throw ValidationException::withFields(['records' => 'Record ' . $index . ' has a step bucket that is not an object.']);
            }
            $start = self::instant($bucket['start'] ?? null, $offset);
            if ($start === null) {
                throw ValidationException::withFields(['records' => 'Record ' . $index . ' has a step bucket without a start.']);
            }
            $bucketEnd = self::instant($bucket['end'] ?? null, $start['offset']);
            $bucketCount = self::number($bucket['count'] ?? null, 0, 100000, $index, 'step bucket');
            $rows[] = self::row(
                $source,
                'steps_bucket',
                null,
                $start,
                $bucketEnd['utc'] ?? null,
                $start['offset'],
                $bucketCount,
                null,
                null,
                [],
                'upsert'
            );
        }

        return $rows;
    }

    /**
     * @param array<string, mixed> $record
     * @param array{utc: string, offset: int} $when
     * @return array<string, mixed>
     */
    private static function sleep(array $record, string $source, ?string $externalId, array $when, ?string $endAt, int $offset, int $index): array
    {
        if ($endAt === null) {
            throw ValidationException::withFields(['records' => 'Record ' . $index . ' needs a sleep end.']);
        }
        $stages = ['deep_min' => 0.0, 'light_min' => 0.0, 'rem_min' => 0.0, 'awake_min' => 0.0];
        $listed = $record['stages'] ?? null;
        if (is_array($listed)) {
            if (count($listed) > 200) {
                throw ValidationException::withFields(['records' => 'Record ' . $index . ' has too many sleep stages.']);
            }
            foreach ($listed as $stage) {
                if (!is_array($stage)) {
                    continue;
                }
                $name = strtolower(trim((string) ($stage['stage'] ?? '')));
                $key = match (true) {
                    str_contains($name, 'deep') => 'deep_min',
                    str_contains($name, 'light') || str_contains($name, 'core') => 'light_min',
                    str_contains($name, 'rem') => 'rem_min',
                    str_contains($name, 'awake') || str_contains($name, 'wake') => 'awake_min',
                    default => null,
                };
                if ($key === null) {
                    continue;
                }
                $start = self::instant($stage['start'] ?? null, $offset);
                $end = self::instant($stage['end'] ?? null, $offset);
                if ($start === null || $end === null) {
                    continue;
                }
                $minutes = (strtotime($end['utc'] . ' UTC') - strtotime($start['utc'] . ' UTC')) / 60;
                if ($minutes > 0 && $minutes <= 1440) {
                    $stages[$key] += $minutes;
                }
            }
        }
        $total = (strtotime($endAt . ' UTC') - strtotime($when['utc'] . ' UTC')) / 60;
        if ($total <= 0 || $total > 2160) {
            throw ValidationException::withFields(['records' => 'Record ' . $index . ' sleep length is out of range.']);
        }
        $stages['total_min'] = round($total, 2);
        foreach (['deep_min', 'light_min', 'rem_min', 'awake_min'] as $key) {
            $stages[$key] = round($stages[$key], 2);
        }
        $day = self::localDay($endAt, $offset);

        return self::row($source, 'sleep', $externalId, $when, $endAt, $offset, round($total, 2), null, null, $stages, 'upsert', $day);
    }

    /**
     * @param array<string, mixed> $record
     * @param array{utc: string, offset: int} $when
     * @return array<string, mixed>
     */
    private static function heart(array $record, string $source, ?string $externalId, array $when, ?string $endAt, int $offset, int $index): array
    {
        $mean = self::number($record['mean'] ?? $record['bpm'] ?? null, 20, 250, $index, 'heart rate');
        $min = isset($record['min']) ? self::number($record['min'], 20, 250, $index, 'heart rate min') : $mean;
        $max = isset($record['max']) ? self::number($record['max'], 20, 250, $index, 'heart rate max') : $mean;
        if ($min > $mean || $mean > $max) {
            throw ValidationException::withFields(['records' => 'Record ' . $index . ' heart rate min, mean, and max are out of order.']);
        }
        $samples = isset($record['samples']) ? (int) $record['samples'] : 1;
        if ($samples < 1 || $samples > 5000) {
            throw ValidationException::withFields(['records' => 'Record ' . $index . ' sample count is out of range.']);
        }

        return self::row($source, 'heart_rate', $externalId, $when, $endAt, $offset, $mean, $min, $max, ['samples' => $samples], 'upsert');
    }

    /**
     * @param array<string, mixed> $record
     * @param array{utc: string, offset: int} $when
     * @return array<string, mixed>
     */
    private static function resting(array $record, string $source, ?string $externalId, array $when, int $offset, int $index): array
    {
        $bpm = self::number($record['bpm'] ?? $record['value'] ?? null, 20, 120, $index, 'resting heart rate');

        return self::row($source, 'resting_hr', $externalId, $when, null, $offset, $bpm, null, null, [], 'upsert');
    }

    /**
     * @param array<string, mixed> $record
     * @param array{utc: string, offset: int} $when
     * @return array<string, mixed>
     */
    private static function weight(array $record, string $source, ?string $externalId, array $when, int $offset, int $index): array
    {
        $kg = $record['kg'] ?? $record['kilograms'] ?? null;
        if (!is_numeric($kg) && is_numeric($record['lb'] ?? $record['pounds'] ?? null)) {
            $kg = ((float) ($record['lb'] ?? $record['pounds'])) / 2.2046226218;
        }
        $kg = self::number($kg, 20, 400, $index, 'weight');

        return self::row($source, 'weight', $externalId, $when, null, $offset, round($kg, 3), null, null, [], 'upsert');
    }

    /**
     * @param array{utc: string, offset: int} $when
     * @param array<string, mixed> $detail
     * @return array<string, mixed>
     */
    private static function row(
        string $source,
        string $kind,
        ?string $externalId,
        array $when,
        ?string $endAt,
        int $offset,
        ?float $value,
        ?float $min,
        ?float $max,
        array $detail,
        string $op,
        ?string $localDay = null,
    ): array {
        return [
            'op'                   => $op,
            'kind'                 => $kind,
            'source'               => $source,
            'external_id'          => $externalId,
            'started_at'           => $when['utc'],
            'ended_at'             => $endAt,
            'zone_offset_minutes'  => $offset,
            'value'                => $value,
            'value_min'            => $min,
            'value_max'            => $max,
            'detail'               => $detail,
            'dedupe_key'           => self::dedupeKey($source, $kind, $when['utc'], $externalId),
            'local_day'            => $localDay ?? self::localDay($kind === 'sleep' && $endAt !== null ? $endAt : $when['utc'], $offset),
        ];
    }

    private static function kindFor(string $type, string $start, ?string $end): string
    {
        $span = $end === null ? 0 : strtotime($end . ' UTC') - strtotime($start . ' UTC');

        return match ($type) {
            'steps' => $span >= 20 * 3600 ? 'steps_day' : 'steps_bucket',
            'sleep' => 'sleep',
            'heart_rate' => 'heart_rate',
            'resting_heart_rate', 'resting_hr' => 'resting_hr',
            'weight' => 'weight',
            default => throw ValidationException::withFields(['records' => 'Unknown record type.']),
        };
    }

    /**
     * @param list<string> $days
     */
    private function rollDays(int $userId, array $days): void
    {
        $points = [];
        $details = [];
        foreach ($days as $day) {
            $built = $this->dayPoints($userId, $day);
            array_push($points, ...$built['points']);
            $details[$day] = $built['detail'];
            $this->dropGone($userId, $day, $built['present']);
        }
        if ($points !== []) {
            ($this->health ?? new HealthService($this->db, $this->clock))->store($userId, $points, []);
        }
        foreach ($details as $day => $detail) {
            $this->applyDetail($userId, $day, $detail);
        }
    }

    /**
     * @return array{points: list<array<string, mixed>>, detail: array<string, mixed>, present: array<string, bool>}
     */
    private function dayPoints(int $userId, string $day): array
    {
        $rows = $this->db->fetchAll(
            'SELECT kind, value, detail, started_at, ended_at, zone_offset_minutes
             FROM health_samples
             WHERE user_id = ?
               AND (
                    (kind = \'sleep\' AND (COALESCE(ended_at, started_at) + (zone_offset_minutes * INTERVAL \'1 minute\'))::date = ?::date)
                    OR (kind <> \'sleep\' AND (started_at + (zone_offset_minutes * INTERVAL \'1 minute\'))::date = ?::date)
               )
               AND kind IN (\'steps_day\', \'steps_bucket\', \'sleep\', \'resting_hr\', \'weight\')
             ORDER BY started_at',
            [$userId, $day, $day]
        );
        $stepsDay = null;
        $stepsBuckets = 0.0;
        $sleep = 0.0;
        $stages = ['deep_min' => 0.0, 'light_min' => 0.0, 'rem_min' => 0.0, 'awake_min' => 0.0];
        $resting = null;
        $weight = null;
        foreach ($rows as $row) {
            $kind = (string) $row['kind'];
            $value = $row['value'] !== null ? (float) $row['value'] : null;
            if ($kind === 'steps_day' && $value !== null) {
                $stepsDay = $value;
            } elseif ($kind === 'steps_bucket' && $value !== null) {
                $stepsBuckets += $value;
            } elseif ($kind === 'sleep' && $value !== null) {
                $sleep += $value;
                $detail = is_string($row['detail']) ? json_decode($row['detail'], true) : $row['detail'];
                if (is_array($detail)) {
                    foreach ($stages as $key => $_) {
                        if (isset($detail[$key]) && is_numeric($detail[$key])) {
                            $stages[$key] += (float) $detail[$key];
                        }
                    }
                }
            } elseif ($kind === 'resting_hr' && $value !== null) {
                $resting = $value;
            } elseif ($kind === 'weight' && $value !== null) {
                $weight = $value;
            }
        }
        $steps = $stepsDay ?? ($stepsBuckets > 0 ? $stepsBuckets : null);
        $points = [];
        $present = [];
        $now = gmdate('Y-m-d H:i:s');
        if ($steps !== null) {
            $points[] = $this->point('steps', $day, $steps, 'count', $now);
            $present['steps'] = true;
        }
        if ($sleep > 0) {
            $points[] = $this->point('sleep', $day, round($sleep, 2), 'min', $now);
            $present['sleep'] = true;
        }
        if ($resting !== null) {
            $points[] = $this->point('resting_hr', $day, $resting, 'bpm', $now);
            $present['resting_hr'] = true;
        }
        if ($weight !== null) {
            $points[] = $this->point('body', $day, round($weight * 2.2046226218, 2), 'lb', $now);
            $present['weight'] = true;
        }

        return [
            'points'  => $points,
            'present' => $present,
            'detail'  => [
                'sleep_deep_min'   => $present['sleep'] ?? false ? round($stages['deep_min'], 2) : null,
                'sleep_light_min'  => $present['sleep'] ?? false ? round($stages['light_min'], 2) : null,
                'sleep_rem_min'    => $present['sleep'] ?? false ? round($stages['rem_min'], 2) : null,
                'sleep_awake_min'  => $present['sleep'] ?? false ? round($stages['awake_min'], 2) : null,
                'weight_kg'        => $weight,
                'weight_authority' => $weight !== null ? 'health_connect' : null,
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function point(string $metric, string $day, float $value, string $unit, string $ingestedAt): array
    {
        return [
            'metric'     => $metric,
            'day'        => $day,
            'value'      => $value,
            'unit'       => $unit,
            'authority'  => 'health_connect',
            'note'       => null,
            'dedupe_key' => 'hc:health_connect:' . $metric . ':' . $day,
            'provenance' => [
                'provider'    => 'Health Connect',
                'source'      => 'health_connect',
                'ingested_at' => $ingestedAt,
            ],
        ];
    }

    /**
     * @param array<string, bool> $present
     */
    private function dropGone(int $userId, string $day, array $present): void
    {
        foreach (['steps', 'sleep', 'resting_hr', 'body'] as $metric) {
            $flag = $metric === 'body' ? 'weight' : $metric;
            if ($present[$flag] ?? false) {
                continue;
            }
            $this->db->execute(
                'DELETE FROM health_points WHERE user_id = ? AND dedupe_key = ?',
                [$userId, 'hc:health_connect:' . $metric . ':' . $day]
            );
        }
        if (!($present['steps'] ?? false)) {
            $this->db->execute(
                'UPDATE health_daily SET steps = NULL, steps_authority = NULL
                 WHERE user_id = ? AND day = ? AND steps_authority = \'health_connect\'',
                [$userId, $day]
            );
        }
        if (!($present['sleep'] ?? false)) {
            $this->db->execute(
                'UPDATE health_daily SET sleep_minutes = NULL, sleep_authority = NULL,
                    sleep_deep_min = NULL, sleep_light_min = NULL, sleep_rem_min = NULL, sleep_awake_min = NULL
                 WHERE user_id = ? AND day = ? AND sleep_authority = \'health_connect\'',
                [$userId, $day]
            );
        }
        if (!($present['resting_hr'] ?? false)) {
            $this->db->execute(
                'UPDATE health_daily SET resting_hr = NULL, resting_authority = NULL
                 WHERE user_id = ? AND day = ? AND resting_authority = \'health_connect\'',
                [$userId, $day]
            );
        }
        if (!($present['weight'] ?? false)) {
            $this->db->execute(
                'UPDATE health_daily SET weight_kg = NULL, weight_authority = NULL
                 WHERE user_id = ? AND day = ? AND weight_authority = \'health_connect\'',
                [$userId, $day]
            );
        }
    }

    /**
     * @param array<string, mixed> $detail
     */
    private function applyDetail(int $userId, string $day, array $detail): void
    {
        $this->db->execute(
            'INSERT INTO health_daily (
                user_id, day, sleep_deep_min, sleep_light_min, sleep_rem_min, sleep_awake_min, weight_kg, weight_authority
             ) VALUES (?, ?, ?, ?, ?, ?, ?, ?)
             ON CONFLICT (user_id, day) DO UPDATE SET
                sleep_deep_min = EXCLUDED.sleep_deep_min,
                sleep_light_min = EXCLUDED.sleep_light_min,
                sleep_rem_min = EXCLUDED.sleep_rem_min,
                sleep_awake_min = EXCLUDED.sleep_awake_min,
                weight_kg = EXCLUDED.weight_kg,
                weight_authority = EXCLUDED.weight_authority,
                updated_at = (now() AT TIME ZONE \'UTC\')',
            [
                $userId,
                $day,
                $detail['sleep_deep_min'],
                $detail['sleep_light_min'],
                $detail['sleep_rem_min'],
                $detail['sleep_awake_min'],
                $detail['weight_kg'],
                $detail['weight_authority'],
            ]
        );
    }

    /**
     * @param array<string, int> $counts
     */
    private function remember(int $userId, array $counts): void
    {
        $existing = $this->db->fetchOne('SELECT counts FROM health_ingest WHERE user_id = ?', [$userId]);
        $prior = [];
        if ($existing !== null) {
            $decoded = is_string($existing['counts']) ? json_decode($existing['counts'], true) : $existing['counts'];
            if (is_array($decoded)) {
                foreach ($decoded as $key => $value) {
                    if (is_string($key) && is_numeric($value)) {
                        $prior[$key] = (int) $value;
                    }
                }
            }
        }
        foreach ($counts as $key => $value) {
            $prior[$key] = ($prior[$key] ?? 0) + $value;
        }
        $json = json_encode($prior, JSON_THROW_ON_ERROR);
        if ($existing === null) {
            $this->db->execute(
                'INSERT INTO health_ingest (user_id, last_ok_at, last_error, last_at, counts)
                 VALUES (?, (now() AT TIME ZONE \'UTC\'), NULL, (now() AT TIME ZONE \'UTC\'), ?::jsonb)',
                [$userId, $json]
            );
            return;
        }
        $this->db->execute(
            'UPDATE health_ingest
             SET last_ok_at = (now() AT TIME ZONE \'UTC\'), last_error = NULL,
                 last_at = (now() AT TIME ZONE \'UTC\'), counts = ?::jsonb
             WHERE user_id = ?',
            [$json, $userId]
        );
    }

    private static function offset(mixed $value, string $field): int
    {
        if ($value === null || $value === '') {
            return 0;
        }
        if (!is_numeric($value)) {
            throw ValidationException::withFields([$field => 'Zone offset must be minutes.']);
        }
        $offset = (int) $value;
        if ($offset < -840 || $offset > 840) {
            throw ValidationException::withFields([$field => 'Zone offset is out of range.']);
        }

        return $offset;
    }

    /**
     * @return array{utc: string, offset: int}|null
     */
    public static function instant(mixed $value, int $fallbackOffset): ?array
    {
        if (!is_string($value)) {
            return null;
        }
        $text = trim($value);
        if ($text === '' || strlen($text) > 40) {
            return null;
        }
        if (preg_match('/^(\d{4}-\d{2}-\d{2})[ T](\d{2}:\d{2}:\d{2})(?:\.\d{1,9})?([Zz]|[+-]\d{2}:\d{2})?$/', $text, $m) !== 1) {
            return null;
        }
        $offset = $fallbackOffset;
        $suffix = $m[3] ?? '';
        $zone = self::zone($offset);
        if ($suffix === 'Z' || $suffix === 'z') {
            $zone = new \DateTimeZone('UTC');
        } elseif ($suffix !== '') {
            $sign = $suffix[0] === '-' ? -1 : 1;
            $hours = (int) substr($suffix, 1, 2);
            $mins = (int) substr($suffix, 4, 2);
            if ($mins >= 60) {
                return null;
            }
            $offset = $sign * ($hours * 60 + $mins);
            if ($offset < -840 || $offset > 840) {
                return null;
            }
            $zone = self::zone($offset);
        }
        $local = $m[1] . ' ' . $m[2];
        $dt = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $local, $zone);
        $errors = \DateTimeImmutable::getLastErrors();
        if ($dt === false || ($errors['warning_count'] ?? 0) > 0 || ($errors['error_count'] ?? 0) > 0) {
            return null;
        }
        if ($dt->format('Y-m-d H:i:s') !== $local) {
            return null;
        }

        return [
            'utc'    => $dt->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
            'offset' => $offset,
        ];
    }

    public static function localDay(string $utc, int $offset): string
    {
        $dt = new \DateTimeImmutable($utc, new \DateTimeZone('UTC'));

        return $dt->setTimezone(self::zone($offset))->format('Y-m-d');
    }

    private static function zone(int $offset): \DateTimeZone
    {
        $sign = $offset >= 0 ? '+' : '-';
        $abs = abs($offset);

        return new \DateTimeZone(sprintf('%s%02d:%02d', $sign, intdiv($abs, 60), $abs % 60));
    }

    private static function externalId(mixed $value): ?string
    {
        if (!is_string($value) && !is_int($value)) {
            return null;
        }
        $text = preg_replace('/[^A-Za-z0-9_-]/', '', (string) $value) ?? '';
        if ($text === '') {
            return null;
        }

        return substr($text, 0, 80);
    }

    private static function number(mixed $value, float $min, float $max, int $index, string $label): float
    {
        if (!is_numeric($value)) {
            throw ValidationException::withFields(['records' => 'Record ' . $index . ' needs a ' . $label . '.']);
        }
        $number = (float) $value;
        if ($number < $min || $number > $max) {
            throw ValidationException::withFields(['records' => 'Record ' . $index . ' ' . $label . ' is out of range.']);
        }

        return $number;
    }
}
