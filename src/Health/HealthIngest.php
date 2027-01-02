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
    /** History read from a Samsung Health export. What the phone sent for the same day always wins. */
    public const IMPORTED = 'samsung_health';

    public function __construct(
        private readonly Database $db,
        private readonly Clock $clock,
        private readonly ?HealthService $health = null,
    ) {}

    /**
     * @param array<string, mixed> $body
     * @return array{ok: bool, counts: array<string, int>, rejected: int, covered: int} covered is how many imported records the phone already had
     */
    public function ingest(int $userId, array $body): array
    {
        $length = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
        if ($length > self::MAX_BYTES) {
            throw ValidationException::withFields(['body' => 'The batch is larger than 1 MB.']);
        }
        $batch = self::parseBatch($body);
        $parsed = $batch['records'];
        $rejected = $batch['rejected'];
        $source = self::normalizeSource($body['source'] ?? 'health_connect');
        if ($source === 'manual') {
            throw ValidationException::withFields(['source' => 'Bulk writes are for device data. Log a manual reading on its own write.']);
        }
        if (!empty($body['import'])) {
            foreach ($parsed as &$record) {
                $record['dedupe_key'] = self::importKey((string) $record['dedupe_key']);
            }
            unset($record);
        }
        $windows = self::windows($body);
        $counts = ['deleted' => 0];
        foreach (HealthKinds::KINDS as $kind) {
            $counts[$kind] = 0;
        }
        $days = [];
        $warning = self::bridgeWarning($body);
        if ($parsed === [] && $windows === [] && $warning !== null) {
            $this->rememberError($userId, $warning);

            return ['ok' => true, 'counts' => $counts, 'rejected' => $rejected, 'covered' => 0];
        }
        $imported = self::isImport($body);
        $covered = 0;
        $this->db->transaction(function () use ($userId, $parsed, $windows, $warning, $imported, &$counts, &$days, &$covered): void {
            foreach ($windows as $window) {
                $rows = $this->db->fetchAll(
                    'SELECT started_at, ended_at, zone_offset_minutes, kind, dedupe_key FROM health_samples
                     WHERE user_id = ? AND source = ? AND kind = ? AND started_at >= ? AND started_at < ?',
                    [$userId, $window['source'], $window['kind'], $window['start'], $window['end']]
                );
                $keep = [];
                foreach ($parsed as $record) {
                    if (($record['kind'] ?? '') === $window['kind'] && ($record['source'] ?? '') === $window['source']
                        && ($record['started_at'] ?? '') >= $window['start'] && ($record['started_at'] ?? '') < $window['end']) {
                        $keep[(string) $record['dedupe_key']] = true;
                    }
                }
                foreach ($rows as $row) {
                    $stamp = (string) $row['kind'] === 'sleep' && $row['ended_at'] !== null
                        ? (string) $row['ended_at']
                        : (string) $row['started_at'];
                    $days[self::localDay($stamp, (int) $row['zone_offset_minutes'])] = true;
                    if (isset($keep[(string) $row['dedupe_key']])) {
                        continue;
                    }
                    // Hidden readings stay so a replace cannot erase an exclusion.
                    if ((string) $row['kind'] === 'blood_pressure') {
                        (new HealthLogService($this->db, $this->clock))->stashBloodPressureEdits($userId, (string) $row['dedupe_key']);
                    }
                    $this->db->execute(
                        'DELETE FROM health_samples
                         WHERE user_id = ? AND dedupe_key = ? AND hidden_at IS NULL',
                        [$userId, $row['dedupe_key']]
                    );
                }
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
                    if ($existing !== null && (string) $existing['kind'] === 'blood_pressure') {
                        (new HealthLogService($this->db, $this->clock))->stashBloodPressureEdits($userId, (string) $record['dedupe_key']);
                    }
                    $this->db->execute(
                        'DELETE FROM health_samples WHERE user_id = ? AND dedupe_key = ? AND hidden_at IS NULL',
                        [$userId, $record['dedupe_key']]
                    );
                    $counts['deleted']++;
                    continue;
                }
                if (($record['kind'] ?? '') === 'blood_pressure') {
                    [$record['value_max'], $record['detail']] = (new HealthLogService($this->db, $this->clock))
                        ->keepBloodPressureEdits($userId, (string) $record['dedupe_key'], $record['value_max'], is_array($record['detail']) ? $record['detail'] : []);
                }
                $this->db->execute(
                    'INSERT INTO health_samples (
                        user_id, kind, source, external_id, started_at, ended_at, zone_offset_minutes,
                        value, value_min, value_max, detail, dedupe_key, origin_pkg
                     ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?::jsonb, ?, ?)
                     ON CONFLICT (user_id, dedupe_key) DO UPDATE SET
                        kind = EXCLUDED.kind,
                        source = EXCLUDED.source,
                        external_id = EXCLUDED.external_id,
                        started_at = EXCLUDED.started_at,
                        ended_at = EXCLUDED.ended_at,
                        zone_offset_minutes = EXCLUDED.zone_offset_minutes,
                        previous_value = CASE WHEN health_samples.value IS DISTINCT FROM EXCLUDED.value THEN health_samples.value ELSE health_samples.previous_value END,
                        previous_value_min = CASE WHEN health_samples.value_min IS DISTINCT FROM EXCLUDED.value_min THEN health_samples.value_min ELSE health_samples.previous_value_min END,
                        previous_value_max = CASE WHEN health_samples.value_max IS DISTINCT FROM EXCLUDED.value_max THEN health_samples.value_max ELSE health_samples.previous_value_max END,
                        revised_at = CASE WHEN health_samples.value IS DISTINCT FROM EXCLUDED.value
                            OR health_samples.value_min IS DISTINCT FROM EXCLUDED.value_min
                            OR (health_samples.kind = \'blood_pressure\' AND health_samples.value_max IS DISTINCT FROM EXCLUDED.value_max)
                            THEN (now() AT TIME ZONE \'UTC\') ELSE health_samples.revised_at END,
                        value = EXCLUDED.value,
                        value_min = EXCLUDED.value_min,
                        value_max = EXCLUDED.value_max,
                        detail = EXCLUDED.detail,
                        origin_pkg = COALESCE(EXCLUDED.origin_pkg, health_samples.origin_pkg),
                        updated_at = (now() AT TIME ZONE \'UTC\')
                     WHERE health_samples.source <> \'manual\' OR EXCLUDED.source = \'manual\'',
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
                        $record['origin_pkg'] ?? null,
                    ]
                );
                $counts[$record['kind']]++;
            }
            $covered = $this->dropCovered($userId, array_keys($days));
            $this->rollDays($userId, array_keys($days));
            $this->syncSessions($userId, $windows, $parsed);
            if ($this->exerciseTouched($windows, $parsed)) {
                (new WorkoutDedupe($this->db, $this->clock, $this->health, new \Dashboard\Audit\AuditLog($this->db)))
                    ->afterIngest($userId, array_keys($days));
            }
            if (!$imported) {
                $this->remember($userId, $counts, $warning);
            }
        });

        return ['ok' => true, 'counts' => $counts, 'rejected' => $rejected, 'covered' => $imported ? $covered : 0];
    }

    /**
     * An import says nothing about whether the phone still syncs, so it leaves the last sync alone.
     *
     * @param array<string, mixed> $body
     */
    public static function isImport(array $body): bool
    {
        $source = strtolower(trim((string) ($body['source'] ?? 'health_connect')));

        return $source === self::IMPORTED || !empty($body['import']) || ($source !== '' && $source !== 'health_connect');
    }

    /**
     * Take out imported records of a kind that Health Connect has on the same day. It runs on every ingest,
     * so it makes no difference which of the two came first and nothing is counted twice.
     *
     * @param list<string> $days
     */
    private function dropCovered(int $userId, array $days): int
    {
        if ($days === []) {
            return 0;
        }
        $day = static fn (string $t): string => "((CASE WHEN {$t}.kind = 'sleep' THEN COALESCE({$t}.ended_at, {$t}.started_at) ELSE {$t}.started_at END) + ({$t}.zone_offset_minutes * INTERVAL '1 minute'))::date";
        $family = static fn (string $t): string => "(CASE WHEN {$t}.kind = 'steps_bucket' THEN 'steps_day' ELSE {$t}.kind END)";
        $near = static fn (string $t): string => "{$t}.started_at >= ?::date - INTERVAL '3 days' AND {$t}.started_at < ?::date + INTERVAL '3 days'";
        $from = min($days);
        $to = max($days);
        $coveredBp = $this->db->fetchAll(
            'SELECT s.dedupe_key FROM health_samples s
             WHERE s.user_id = ? AND s.source = ? AND s.kind = \'blood_pressure\' AND ' . $near('s') . ' AND ' . $day('s') . ' IN (' . implode(',', array_fill(0, count($days), '?')) . ')
               AND EXISTS (
                    SELECT 1 FROM health_samples h
                    WHERE h.user_id = s.user_id AND h.source = \'health_connect\' AND ' . $near('h') . '
                      AND ' . $family('h') . ' = ' . $family('s') . ' AND ' . $day('h') . ' = ' . $day('s') . '
               )',
            [$userId, self::IMPORTED, $from, $to, ...$days, $from, $to]
        );
        $log = new HealthLogService($this->db, $this->clock);
        foreach ($coveredBp as $row) {
            $log->stashBloodPressureEdits($userId, (string) $row['dedupe_key']);
        }

        return $this->db->execute(
            'DELETE FROM health_samples s
             WHERE s.user_id = ? AND s.source = ? AND ' . $near('s') . ' AND ' . $day('s') . ' IN (' . implode(',', array_fill(0, count($days), '?')) . ')
               AND EXISTS (
                    SELECT 1 FROM health_samples h
                    WHERE h.user_id = s.user_id AND h.source = \'health_connect\' AND ' . $near('h') . '
                      AND ' . $family('h') . ' = ' . $family('s') . ' AND ' . $day('h') . ' = ' . $day('s') . '
               )',
            [$userId, self::IMPORTED, $from, $to, ...$days, $from, $to]
        );
    }

    public function rememberError(int $userId, string $error): void
    {
        $text = mb_substr(trim($error), 0, 500, 'UTF-8');
        if ($text === '') {
            $text = 'Health ingest failed.';
        }
        $existing = $this->db->fetchOne('SELECT user_id FROM health_ingest WHERE user_id = ?', [$userId]);
        if ($existing === null) {
            $this->db->execute(
                'INSERT INTO health_ingest (user_id, last_ok_at, last_error, last_at, counts)
                 VALUES (?, NULL, ?, (now() AT TIME ZONE \'UTC\'), \'{}\'::jsonb)',
                [$userId, $text]
            );
            return;
        }
        $this->db->execute(
            'UPDATE health_ingest
             SET last_error = ?, last_at = (now() AT TIME ZONE \'UTC\')
             WHERE user_id = ?',
            [$text, $userId]
        );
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
        return self::parseBatch($body)['records'];
    }

    /**
     * @param array<string, mixed> $body
     * @return array{records: list<array<string, mixed>>, rejected: int}
     */
    public static function parseBatch(array $body): array
    {
        $source = self::normalizeSource($body['source'] ?? 'health_connect');
        if ($source === 'manual') {
            throw ValidationException::withFields(['source' => 'Bulk writes are for device data. Log a manual reading on its own write.']);
        }
        $records = $body['records'] ?? null;
        $hasReplace = is_array($body['replace'] ?? null) && $body['replace'] !== [];
        $hasWarning = self::bridgeWarning($body) !== null;
        if ($records === null && ($hasReplace || $hasWarning)) {
            $records = [];
        }
        if (!is_array($records) || ($records === [] && !$hasReplace && !$hasWarning)) {
            throw ValidationException::withFields(['records' => 'Provide at least one record.']);
        }
        if ($records === []) {
            return ['records' => [], 'rejected' => 0];
        }
        if (count($records) > self::MAX_RECORDS) {
            throw ValidationException::withFields(['records' => 'Send at most ' . self::MAX_RECORDS . ' records.']);
        }
        $defaultOffset = self::offset($body['zone_offset_minutes'] ?? 0, 'zone_offset_minutes');
        $out = [];
        $rejected = 0;
        foreach ($records as $index => $record) {
            if (!is_array($record)) {
                throw ValidationException::withFields(['records' => 'Record ' . $index . ' must be an object.']);
            }
            $type = strtolower(str_replace([' ', '-'], '_', trim((string) ($record['type'] ?? ''))));
            try {
                $origin = self::originPkg($record);
                foreach (self::expand($record, $source, $defaultOffset, (int) $index) as $item) {
                    $item['origin_pkg'] = $origin;
                    $out[] = $item;
                }
            } catch (ValidationException $e) {
                if (self::coreType($type) || HealthKinds::kindForType($type) === null) {
                    throw $e;
                }
                $rejected++;
                continue;
            }
            if (count($out) > self::MAX_RECORDS) {
                throw ValidationException::withFields(['records' => 'Send at most ' . self::MAX_RECORDS . ' records.']);
            }
        }

        return ['records' => $out, 'rejected' => $rejected];
    }

    private static function coreType(string $type): bool
    {
        return in_array($type, ['steps', 'sleep', 'heart_rate', 'resting_heart_rate', 'resting_hr', 'weight'], true);
    }

    /** @param array<string, mixed> $body */
    private static function bridgeWarning(array $body): ?string
    {
        $warning = trim((string) ($body['bridge_warning'] ?? ''));
        $skipped = $body['skipped_types'] ?? null;
        $names = [];
        if (is_array($skipped)) {
            foreach ($skipped as $name) {
                if (is_string($name) && $name !== '') {
                    $names[] = mb_substr($name, 0, 40, 'UTF-8');
                }
            }
        }
        if ($names !== []) {
            $warning = trim($warning . ' Skipped: ' . implode(', ', $names) . '.');
        }
        if ($warning === '') {
            return null;
        }

        return mb_substr($warning, 0, 500, 'UTF-8');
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
        if (!is_array($raw) || count($raw) > 64) {
            throw ValidationException::withFields(['replace' => 'Replace windows must be a short list.']);
        }
        $source = self::normalizeSource($body['source'] ?? 'health_connect');
        $allowed = HealthKinds::KINDS;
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
        // No id: collapse records of one kind and source that share the same UTC second.
        $stamp = preg_replace('/[^0-9]/', '', $startedAt) ?? '';

        return $source . ':' . $kind . ':' . substr($stamp, 0, 14);
    }

    public static function importKey(string $dedupeKey): string
    {
        return str_starts_with($dedupeKey, 'import:') ? $dedupeKey : 'import:' . $dedupeKey;
    }

    public static function normalizeSource(mixed $raw): string
    {
        $source = strtolower(trim((string) $raw));
        $source = preg_replace('/[^a-z0-9_]/', '', $source) ?? '';
        if ($source === '' || strlen($source) > 32) {
            throw ValidationException::withFields(['source' => 'Source must be a short name.']);
        }

        return $source;
    }

    public static function workoutKey(string $source, ?string $externalId, string $sampleDedupe, string $day, string $title, mixed $minutes): string
    {
        $external = trim((string) $externalId);
        if ($source === 'manual' && $external === '') {
            return 'manual:workout:' . hash('sha256', $day . '|' . mb_strtolower($title) . '|' . self::keyMinutes($minutes));
        }
        $id = $external !== '' ? $external : $sampleDedupe;

        return substr('hc:' . $source . ':exercise:' . $id, 0, 160);
    }

    private static function keyMinutes(mixed $minutes): mixed
    {
        if (!is_numeric($minutes)) {
            return $minutes;
        }
        $n = (float) $minutes;

        return abs($n - round($n)) < 0.0000001 ? (string) (int) round($n) : (string) $n;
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
            'blood_pressure' => [self::bloodPressure($record, $source, $externalId, $when, $offset, $index)],
            'skin_temperature', 'skin_temp' => [self::skinTemp($record, $source, $externalId, $when, $endAt, $offset, $index)],
            'exercise' => [self::session($record, $source, $externalId, $when, $endAt, $offset, $index, 'exercise')],
            'planned_exercise' => [self::session($record, $source, $externalId, $when, $endAt, $offset, $index, 'planned_exercise')],
            'mindfulness' => [self::session($record, $source, $externalId, $when, $endAt, $offset, $index, 'mindfulness')],
            'nutrition' => [self::nutrition($record, $source, $externalId, $when, $endAt, $offset, $index)],
            default => [self::extra($record, $type, $source, $externalId, $when, $endAt, $offset, $index)],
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
     * @param array<string, mixed> $record
     * @param array{utc: string, offset: int} $when
     * @return array<string, mixed>
     */
    private static function extra(
        array $record,
        string $type,
        string $source,
        ?string $externalId,
        array $when,
        ?string $endAt,
        int $offset,
        int $index,
    ): array {
        $spec = HealthKinds::EXTRA[$type] ?? null;
        if ($spec === null) {
            throw ValidationException::withFields(['records' => 'Record ' . $index . ' has an unknown type.']);
        }
        $raw = null;
        foreach ($spec['fields'] as $field) {
            if (array_key_exists($field, $record) && $record[$field] !== null && $record[$field] !== '') {
                $raw = $record[$field];
                break;
            }
        }
        if ($spec['kind'] === 'height') {
            $raw = self::heightCm($record, $raw);
        } elseif ($spec['kind'] === 'hydration') {
            $raw = self::hydrationMl($record, $raw);
        } elseif ($spec['kind'] === 'glucose') {
            $raw = self::glucoseMgDl($record, $raw);
        }
        $value = self::number($raw, $spec['min'], $spec['max'], $index, $spec['kind']);
        $min = isset($record['min']) ? self::number($record['min'], $spec['min'], $spec['max'], $index, $spec['kind'] . ' min') : null;
        $max = isset($record['max']) ? self::number($record['max'], $spec['min'], $spec['max'], $index, $spec['kind'] . ' max') : null;
        $detail = [];
        if (isset($record['samples']) && is_numeric($record['samples'])) {
            $detail['samples'] = (int) $record['samples'];
        }
        foreach (['meal_type', 'relation', 'specimen', 'method', 'location'] as $key) {
            if (isset($record[$key]) && is_string($record[$key]) && $record[$key] !== '') {
                $detail[$key] = mb_substr($record[$key], 0, 40, 'UTF-8');
            }
        }
        if ($spec['kind'] === 'glucose') {
            $detail['context'] = HealthReadings::contextOrRandom($record['context'] ?? $record['relation'] ?? $record['meal_context'] ?? 'random');
        }
        if ($spec['kind'] === 'apnea' && isset($record['events_per_hour']) && is_numeric($record['events_per_hour'])) {
            $detail['events_per_hour'] = (float) $record['events_per_hour'];
        }
        if ($spec['kind'] === 'snore' && isset($record['snore_min']) && is_numeric($record['snore_min'])) {
            $detail['snore_min'] = (float) $record['snore_min'];
        }

        return self::row($source, $spec['kind'], $externalId, $when, $endAt, $offset, round($value, 3), $min, $max, $detail, 'upsert');
    }

    /**
     * @param array<string, mixed> $record
     * @param array{utc: string, offset: int} $when
     * @return array<string, mixed>
     */
    private static function bloodPressure(array $record, string $source, ?string $externalId, array $when, int $offset, int $index): array
    {
        $sys = self::number($record['systolic'] ?? $record['sys'] ?? null, 50, 260, $index, 'systolic');
        $dia = self::number($record['diastolic'] ?? $record['dia'] ?? null, 30, 180, $index, 'diastolic');
        if ($dia >= $sys) {
            throw ValidationException::withFields(['records' => 'Record ' . $index . ' diastolic must be below systolic.']);
        }
        $pulse = self::bloodPressurePulse($record, $index);

        return self::row($source, 'blood_pressure', $externalId, $when, null, $offset, $sys, $dia, $pulse, [
            'systolic' => $sys,
            'diastolic' => $dia,
            'pulse' => $pulse,
        ], 'upsert');
    }

    /**
     * Pulse comes only from the source pulse or heart-rate field. Systolic is never a stand-in.
     *
     * @param array<string, mixed> $record
     */
    private static function bloodPressurePulse(array $record, int $index): ?float
    {
        $raw = $record['pulse'] ?? $record['heart_rate'] ?? $record['hr'] ?? $record['bpm'] ?? null;
        if ($raw === null || $raw === '') {
            return null;
        }

        return self::number($raw, 20, 250, $index, 'pulse');
    }

    /**
     * @param array<string, mixed> $record
     * @param array{utc: string, offset: int} $when
     * @return array<string, mixed>
     */
    private static function skinTemp(
        array $record,
        string $source,
        ?string $externalId,
        array $when,
        ?string $endAt,
        int $offset,
        int $index,
    ): array {
        $baseline = $record['baseline_c'] ?? $record['baseline'] ?? null;
        $delta = $record['delta_c'] ?? $record['delta'] ?? $record['value'] ?? null;
        if (!is_numeric($delta)) {
            throw ValidationException::withFields(['records' => 'Record ' . $index . ' needs a skin temperature delta.']);
        }
        $detail = ['delta_c' => self::number($delta, -30, 30, $index, 'skin temperature delta')];
        if (is_numeric($baseline)) {
            $detail['baseline_c'] = self::number($baseline, 0, 100, $index, 'skin temperature baseline');
        }

        return self::row($source, 'skin_temp', $externalId, $when, $endAt, $offset, $detail['delta_c'], null, null, $detail, 'upsert');
    }

    /**
     * @param array<string, mixed> $record
     * @param array{utc: string, offset: int} $when
     * @return array<string, mixed>
     */
    private static function session(
        array $record,
        string $source,
        ?string $externalId,
        array $when,
        ?string $endAt,
        int $offset,
        int $index,
        string $kind,
    ): array {
        if ($endAt === null) {
            throw ValidationException::withFields(['records' => 'Record ' . $index . ' needs an end time.']);
        }
        $minutes = (strtotime($endAt . ' UTC') - strtotime($when['utc'] . ' UTC')) / 60;
        if ($minutes <= 0 || $minutes > 1440) {
            throw ValidationException::withFields(['records' => 'Record ' . $index . ' session length is out of range.']);
        }
        $typeKey = $kind === 'mindfulness' ? 'session_type' : 'exercise_type';
        $typeName = strtolower(trim((string) ($record[$typeKey] ?? $record['type_name'] ?? 'other')));
        $typeName = preg_replace('/[^a-z0-9_]/', '_', $typeName) ?? 'other';
        $title = trim((string) ($record['title'] ?? ''));
        if ($title === '') {
            $title = str_replace('_', ' ', $typeName);
        }
        $detail = [
            $typeKey => mb_substr($typeName, 0, 40, 'UTF-8'),
            'title' => mb_substr($title, 0, 80, 'UTF-8'),
            'duration_min' => round($minutes, 2),
        ];
        if (isset($record['notes']) && is_string($record['notes']) && $record['notes'] !== '') {
            $detail['notes'] = mb_substr($record['notes'], 0, 200, 'UTF-8');
        }
        $origin = self::originPkg($record);
        if ($origin !== null) {
            $detail['origin_pkg'] = $origin;
        }

        return self::row($source, $kind, $externalId, $when, $endAt, $offset, round($minutes, 2), null, null, $detail, 'upsert');
    }

    /**
     * @param array<string, mixed> $record
     * @param array{utc: string, offset: int} $when
     * @return array<string, mixed>
     */
    private static function nutrition(
        array $record,
        string $source,
        ?string $externalId,
        array $when,
        ?string $endAt,
        int $offset,
        int $index,
    ): array {
        $kcal = $record['kcal'] ?? $record['energy'] ?? $record['calories'] ?? null;
        $value = $kcal === null || $kcal === '' ? 0.0 : self::number($kcal, 0, 100000, $index, 'nutrition energy');
        $detail = [
            'name' => mb_substr(trim((string) ($record['name'] ?? '')), 0, 80, 'UTF-8'),
            'meal_type' => mb_substr(strtolower(trim((string) ($record['meal_type'] ?? 'unknown'))), 0, 20, 'UTF-8'),
        ];
        if (isset($record['energy_from_fat_kcal']) && $record['energy_from_fat_kcal'] !== '') {
            $detail['energy_from_fat_kcal'] = round(self::number($record['energy_from_fat_kcal'], 0, 100000, $index, 'energy from fat'), 3);
        }
        foreach (self::NUTRIENTS as $store => $alias) {
            $raw = $record[$store] ?? $record[$alias] ?? null;
            if ($raw === null || $raw === '') {
                continue;
            }
            $detail[$store] = round(self::number($raw, 0, 100000, $index, $store), 9);
        }

        return self::row($source, 'nutrition', $externalId, $when, $endAt, $offset, round($value, 3), null, null, $detail, 'upsert');
    }

    /** @var array<string, string> */
    private const NUTRIENTS = [
        'protein_g' => 'protein',
        'carb_g' => 'carbs',
        'fat_g' => 'fat',
        'fiber_g' => 'fiber',
        'sugar_g' => 'sugar',
        'sodium_g' => 'sodium',
        'saturated_fat_g' => 'saturated_fat',
        'unsaturated_fat_g' => 'unsaturated_fat',
        'monounsaturated_fat_g' => 'monounsaturated_fat',
        'polyunsaturated_fat_g' => 'polyunsaturated_fat',
        'trans_fat_g' => 'trans_fat',
        'cholesterol_g' => 'cholesterol',
        'caffeine_g' => 'caffeine',
        'biotin_g' => 'biotin',
        'calcium_g' => 'calcium',
        'chloride_g' => 'chloride',
        'chromium_g' => 'chromium',
        'copper_g' => 'copper',
        'folate_g' => 'folate',
        'folic_acid_g' => 'folic_acid',
        'iodine_g' => 'iodine',
        'iron_g' => 'iron',
        'magnesium_g' => 'magnesium',
        'manganese_g' => 'manganese',
        'molybdenum_g' => 'molybdenum',
        'niacin_g' => 'niacin',
        'pantothenic_acid_g' => 'pantothenic_acid',
        'phosphorus_g' => 'phosphorus',
        'potassium_g' => 'potassium',
        'riboflavin_g' => 'riboflavin',
        'selenium_g' => 'selenium',
        'thiamin_g' => 'thiamin',
        'vitamin_a_g' => 'vitamin_a',
        'vitamin_b12_g' => 'vitamin_b12',
        'vitamin_b6_g' => 'vitamin_b6',
        'vitamin_c_g' => 'vitamin_c',
        'vitamin_d_g' => 'vitamin_d',
        'vitamin_e_g' => 'vitamin_e',
        'vitamin_k_g' => 'vitamin_k',
        'zinc_g' => 'zinc',
    ];

    /** @param array<string, mixed> $record */
    private static function heightCm(array $record, mixed $raw): mixed
    {
        if (is_numeric($record['meters'] ?? null)) {
            return ((float) $record['meters']) * 100;
        }
        if (is_numeric($raw) && (float) $raw > 0 && (float) $raw <= 3) {
            return ((float) $raw) * 100;
        }

        return $raw;
    }

    /** @param array<string, mixed> $record */
    private static function hydrationMl(array $record, mixed $raw): mixed
    {
        if (is_numeric($record['liters'] ?? null)) {
            return ((float) $record['liters']) * 1000;
        }

        return $raw;
    }

    /** @param array<string, mixed> $record */
    private static function glucoseMgDl(array $record, mixed $raw): mixed
    {
        if (is_numeric($record['mmol'] ?? $record['mmol_l'] ?? null)) {
            return ((float) ($record['mmol'] ?? $record['mmol_l'])) * 18.0182;
        }

        return $raw;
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
            'local_day'            => $localDay ?? self::localDay(in_array($kind, ['sleep', 'snore', 'apnea'], true) && $endAt !== null ? $endAt : $when['utc'], $offset),
        ];
    }

    /** @param array<string, mixed> $record */
    private static function originPkg(array $record): ?string
    {
        $raw = $record['origin_pkg'] ?? $record['data_origin'] ?? $record['origin'] ?? $record['package_name'] ?? null;
        if (!is_string($raw)) {
            return null;
        }
        $pkg = trim($raw);
        if ($pkg === '' || mb_strlen($pkg) > 120) {
            return null;
        }

        return $pkg;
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
            default => HealthKinds::kindForType($type) ?? throw ValidationException::withFields(['records' => 'Unknown record type.']),
        };
    }

    /**
     * Rebuild daily points for these days from the samples that are still visible.
     *
     * @param list<string> $days
     */
    public function reroll(int $userId, array $days): void
    {
        $this->rollDays($userId, $days);
    }

    public function syncExerciseSessions(int $userId, string $startedAt): void
    {
        $this->writeSessions($userId, [], [[
            'kind' => 'exercise',
            'op' => 'upsert',
            'started_at' => $startedAt,
        ]]);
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
        $health = $this->health ?? new HealthService($this->db, $this->clock);
        $rebuilt = [];
        if ($points !== []) {
            $health->store($userId, $points, []);
            foreach ($points as $point) {
                $rebuilt[(string) $point['day']] = true;
            }
        }
        $missing = [];
        foreach ($days as $day) {
            if (!isset($rebuilt[$day])) {
                $missing[] = $day;
            }
        }
        if ($missing !== []) {
            $health->rebuildDays($userId, $missing);
        }
        foreach ($details as $day => $detail) {
            $this->applyDetail($userId, $day, $detail);
        }
    }

    /**
     * Correct stored days where overlapping sleep sessions were added together. Only sleep is written.
     * A day that is already right is left alone, so this can run on every deploy.
     * A day with a manual sleep session stays as stored. New rolls apply manual-wins.
     *
     * @return int the days corrected
     */
    public function recountSleep(): int
    {
        $rows = $this->db->fetchAll(
            "SELECT * FROM (
                SELECT user_id, value, detail, started_at, ended_at,
                       (COALESCE(ended_at, started_at) + (zone_offset_minutes * INTERVAL '1 minute'))::date AS day,
                       COUNT(*) OVER (PARTITION BY user_id, (COALESCE(ended_at, started_at) + (zone_offset_minutes * INTERVAL '1 minute'))::date) AS sessions
                FROM health_samples WHERE kind = 'sleep' AND value IS NOT NULL AND hidden_at IS NULL
             ) s WHERE sessions > 1"
        );
        $days = [];
        foreach ($rows as $row) {
            $days[(int) $row['user_id']][(string) $row['day']][] = SleepSessions::fromSample($row);
        }
        $health = $this->health ?? new HealthService($this->db, $this->clock);
        $fixed = 0;
        foreach ($days as $userId => $byDay) {
            foreach ($byDay as $day => $sessions) {
                if ($this->dayHasManual($userId, $day, 'sleep')) {
                    continue;
                }
                $sleep = SleepSessions::day($sessions);
                $stored = $this->db->fetchScalar('SELECT value FROM health_points WHERE user_id = ? AND dedupe_key = ?', [$userId, 'hc:health_connect:sleep:' . $day]);
                if (!is_numeric($stored) || abs((float) $stored - $sleep['total']) < 0.02) {
                    continue;
                }
                $health->store($userId, [$this->point('sleep', $day, round($sleep['total'], 2), 'min', gmdate('Y-m-d H:i:s'))], []);
                $this->db->execute(
                    "UPDATE health_daily SET sleep_deep_min = ?, sleep_light_min = ?, sleep_rem_min = ?, sleep_awake_min = ?
                     WHERE user_id = ? AND day = ? AND sleep_authority = 'health_connect'",
                    [...array_map(static fn (float $min): float => round($min, 2), array_values($sleep['stages'])), $userId, $day]
                );
                $fixed++;
            }
        }

        return $fixed;
    }

    /**
     * The same for a workout that several apps wrote. A day with a manual exercise session stays as stored.
     *
     * @return int the days corrected
     */
    public function recountExercise(): int
    {
        $rows = $this->db->fetchAll(
            "SELECT user_id, value, started_at, ended_at, (started_at + (zone_offset_minutes * INTERVAL '1 minute'))::date AS day
             FROM health_samples WHERE kind = 'exercise' AND value IS NOT NULL AND hidden_at IS NULL ORDER BY started_at"
        );
        $days = [];
        foreach ($rows as $row) {
            $days[(int) $row['user_id']][(string) $row['day']][] = $row;
        }
        $dedupe = new WorkoutDedupe($this->db, $this->clock, $this->health, new \Dashboard\Audit\AuditLog($this->db));
        $health = $this->health ?? new HealthService($this->db, $this->clock);
        $fixed = 0;
        foreach ($days as $userId => $byDay) {
            foreach ($byDay as $day => $sessions) {
                if ($this->dayHasManual($userId, $day, 'exercise')) {
                    continue;
                }
                if ($dedupe->exerciseKept($userId, $day)) {
                    continue;
                }
                if ($dedupe->autoEnabled($userId)) {
                    if ($dedupe->recountUnion($userId, $day)) {
                        $fixed++;
                    }
                    continue;
                }
                if (count($sessions) < 2) {
                    continue;
                }
                $minutes = self::exerciseMinutes($sessions);
                $stored = $this->db->fetchScalar('SELECT value FROM health_points WHERE user_id = ? AND dedupe_key = ?', [$userId, 'hc:health_connect:exercise_min:' . $day]);
                if (!is_numeric($stored) || abs((float) $stored - $minutes) < 0.02) {
                    continue;
                }
                $health->store($userId, [$this->point('exercise_min', $day, round($minutes, 3), 'min', gmdate('Y-m-d H:i:s'))], []);
                $this->db->execute(
                    "UPDATE health_daily SET extras = jsonb_set(extras, '{exercise_min}', to_jsonb(?::numeric)) WHERE user_id = ? AND day = ? AND jsonb_exists(extras, 'exercise_min')",
                    [round($minutes, 3), $userId, $day]
                );
                $fixed++;
            }
        }

        return $fixed;
    }

    private function dayHasManual(int $userId, string $day, string $kind): bool
    {
        $stamp = $kind === 'sleep' ? 'COALESCE(ended_at, started_at)' : 'started_at';

        return (bool) $this->db->fetchScalar(
            "SELECT 1 FROM health_samples
             WHERE user_id = ? AND kind = ? AND source = 'manual' AND value IS NOT NULL
               AND ({$stamp} + (zone_offset_minutes * INTERVAL '1 minute'))::date = ?::date
             LIMIT 1",
            [$userId, $kind, $day]
        );
    }

    /**
     * @param list<array<string, mixed>> $rows the exercise samples of one day
     */
    private static function exerciseMinutes(array $rows): float
    {
        $rows = array_map(static fn (array $row): array => ['authority' => 'health_connect', 'minutes' => $row['value']] + $row, $rows);

        return array_sum(array_map(static fn (array $row): float => (float) $row['value'], SameWorkout::once($rows)));
    }

    /**
     * @return array{points: list<array<string, mixed>>, detail: array<string, mixed>, present: array<string, bool>}
     */
    private function dayPoints(int $userId, string $day): array
    {
        $rows = $this->db->fetchAll(
            'SELECT kind, source, origin_pkg, value, value_min, value_max, detail, started_at, ended_at, zone_offset_minutes
             FROM health_samples
             WHERE user_id = ? AND hidden_at IS NULL
               -- A record is at most 36 hours long and an offset at most 14, so no other can belong to this day.
               AND started_at >= ?::date - INTERVAL \'3 days\' AND started_at < ?::date + INTERVAL \'3 days\'
               AND (
                    (kind IN (\'sleep\', \'snore\', \'apnea\') AND (COALESCE(ended_at, started_at) + (zone_offset_minutes * INTERVAL \'1 minute\'))::date = ?::date)
                    OR (kind NOT IN (\'sleep\', \'snore\', \'apnea\') AND (started_at + (zone_offset_minutes * INTERVAL \'1 minute\'))::date = ?::date)
               )
             ORDER BY started_at',
            [$userId, $day, $day, $day, $day]
        );
        $rows = $this->preferOrigins($userId, $rows);
        $allImported = $rows !== [] && array_unique(array_column($rows, 'source')) === [self::IMPORTED];
        $origins = [];
        $stepsDay = null;
        $stepsBuckets = 0.0;
        $sessions = [];
        $exercise = [];
        $resting = null;
        $weight = null;
        $latest = [];
        $sums = [];
        $avgs = [];
        $avgN = [];
        $bpSys = null;
        $bpDia = null;
        $nutrition = ['nutrition_kcal' => 0.0, 'protein_g' => 0.0, 'carb_g' => 0.0, 'fat_g' => 0.0, 'fiber_g' => 0.0, 'sugar_g' => 0.0, 'sodium_g' => 0.0];
        $nutritionSeen = [];
        foreach ($rows as $row) {
            $kind = (string) $row['kind'];
            $value = $row['value'] !== null ? (float) $row['value'] : null;
            $origin = isset($row['origin_pkg']) && is_string($row['origin_pkg']) && $row['origin_pkg'] !== '' ? $row['origin_pkg'] : null;
            // A day's value has one authority, so what was typed is kept in its origin. Without this it would be called Health Connect's.
            $origin = ($row['source'] ?? '') === 'manual' ? 'manual' : $origin;
            if ($kind === 'steps_day' && $value !== null) {
                $stepsDay = $value;
                $origins['steps'] = $origin;
            } elseif ($kind === 'steps_bucket' && $value !== null) {
                $stepsBuckets += $value;
                $origins['steps'] = $origin ?? ($origins['steps'] ?? null);
            } elseif ($kind === 'sleep' && $value !== null) {
                $sessions[] = SleepSessions::fromSample($row);
                $origins['sleep'] = $origin;
            } elseif ($kind === 'exercise' && $value !== null) {
                $exercise[] = $row;
            } elseif ($kind === 'resting_hr' && $value !== null) {
                $resting = $value;
                $origins['resting_hr'] = $origin;
            } elseif ($kind === 'weight' && $value !== null) {
                $weight = $value;
                $origins['body'] = $origin;
            } elseif ($kind === 'blood_pressure' && $value !== null) {
                $bpSys = $value;
                $bpDia = $row['value_min'] !== null ? (float) $row['value_min'] : $bpDia;
                $origins['bp_sys'] = $origin;
                $origins['bp_dia'] = $origin;
            } elseif ($kind === 'meal') {
                foreach (MealLog::counted($row, $rows) as $metric => $amount) {
                    $nutrition[$metric] += $amount;
                    $nutritionSeen[$metric] = true;
                    $origins[$metric] ??= $origin;
                }
            } elseif ($kind === 'nutrition') {
                $nutritionSeen = array_fill_keys(array_keys($nutrition), true);
                $origins = array_fill_keys(array_keys($nutrition), $origin) + $origins;
                $nutrition['nutrition_kcal'] += $value ?? 0.0;
                $detail = is_string($row['detail']) ? json_decode($row['detail'], true) : $row['detail'];
                if (is_array($detail)) {
                    foreach (['protein_g', 'carb_g', 'fat_g', 'fiber_g', 'sugar_g', 'sodium_g'] as $key) {
                        if (isset($detail[$key]) && is_numeric($detail[$key])) {
                            $nutrition[$key] += (float) $detail[$key];
                        }
                    }
                }
            } else {
                $roll = HealthKinds::rollForKind($kind);
                $metric = HealthKinds::metricForKind($kind);
                if ($roll === null || $metric === null || $value === null) {
                    continue;
                }
                if ($roll === 'latest') {
                    $latest[$metric] = $value;
                    $origins[$metric] = $origin;
                } elseif ($roll === 'sum') {
                    $sums[$metric] = ($sums[$metric] ?? 0.0) + $value;
                    $origins[$metric] = $origin ?? ($origins[$metric] ?? null);
                } elseif ($roll === 'avg') {
                    $avgs[$metric] = ($avgs[$metric] ?? 0.0) + $value;
                    $avgN[$metric] = ($avgN[$metric] ?? 0) + 1;
                    $origins[$metric] = $origin ?? ($origins[$metric] ?? null);
                }
            }
        }
        ['total' => $sleep, 'stages' => $stages] = SleepSessions::day($sessions);
        $dedupe = new WorkoutDedupe($this->db, $this->clock, $this->health);
        if ($dedupe->exerciseKept($userId, $day)) {
            $kept = $this->db->fetchScalar(
                'SELECT value FROM health_points WHERE user_id = ? AND metric = \'exercise_min\' AND day = ? AND value IS NOT NULL
                 ORDER BY CASE authority WHEN \'manual\' THEN 0 ELSE 1 END, id DESC LIMIT 1',
                [$userId, $day]
            );
            if (is_numeric($kept)) {
                $sums['exercise_min'] = (float) $kept;
            }
        } elseif ($exercise !== []) {
            $sums['exercise_min'] = self::exerciseMinutes($exercise);
        }
        $steps = $stepsDay ?? ($stepsBuckets > 0 ? $stepsBuckets : null);
        $points = [];
        $present = [];
        $now = gmdate('Y-m-d H:i:s');
        if ($steps !== null) {
            $points[] = $this->point('steps', $day, $steps, 'count', $now, $origins['steps'] ?? null);
            $present['steps'] = true;
        }
        if ($sleep > 0) {
            $points[] = $this->point('sleep', $day, round($sleep, 2), 'min', $now, $origins['sleep'] ?? null);
            $present['sleep'] = true;
        }
        if ($resting !== null) {
            $points[] = $this->point('resting_hr', $day, $resting, 'bpm', $now, $origins['resting_hr'] ?? null);
            $present['resting_hr'] = true;
        }
        if ($weight !== null) {
            $points[] = $this->point('body', $day, round($weight * 2.2046226218, 2), 'lb', $now, $origins['body'] ?? null);
            $present['weight'] = true;
        }
        $extras = [];
        foreach ($latest as $metric => $value) {
            $points[] = $this->point($metric, $day, round($value, 3), HealthKinds::unitForMetric($metric), $now, $origins[$metric] ?? null);
            $present[$metric] = true;
            $extras[$metric] = round($value, 3);
        }
        foreach ($sums as $metric => $value) {
            $points[] = $this->point($metric, $day, round($value, 3), HealthKinds::unitForMetric($metric), $now, $origins[$metric] ?? null);
            $present[$metric] = true;
            $extras[$metric] = round($value, 3);
        }
        foreach ($avgs as $metric => $value) {
            $mean = $value / max(1, $avgN[$metric] ?? 1);
            $points[] = $this->point($metric, $day, round($mean, 3), HealthKinds::unitForMetric($metric), $now, $origins[$metric] ?? null);
            $present[$metric] = true;
            $extras[$metric] = round($mean, 3);
        }
        if ($bpSys !== null) {
            $points[] = $this->point('bp_sys', $day, round($bpSys, 1), 'mmHg', $now, $origins['bp_sys'] ?? null);
            $present['bp_sys'] = true;
            $extras['bp_sys'] = round($bpSys, 1);
            if ($bpDia !== null) {
                $points[] = $this->point('bp_dia', $day, round($bpDia, 1), 'mmHg', $now, $origins['bp_dia'] ?? null);
                $present['bp_dia'] = true;
                $extras['bp_dia'] = round($bpDia, 1);
            }
        }
        if ($nutritionSeen !== []) {
            foreach (array_intersect_key($nutrition, $nutritionSeen) as $metric => $value) {
                $points[] = $this->point($metric, $day, round($value, 3), HealthKinds::unitForMetric($metric), $now, $origins[$metric] ?? null);
                $present[$metric] = true;
                $extras[$metric] = round($value, 3);
            }
        }

        if ($allImported) {
            foreach ($points as &$point) {
                $point['provenance']['provider'] = 'Samsung Health export';
                $point['provenance']['source'] = self::IMPORTED;
            }
            unset($point);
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
                'extras'           => $extras,
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function point(string $metric, string $day, float $value, string $unit, string $ingestedAt, ?string $origin = null): array
    {
        $provenance = [
            'provider'    => 'Health Connect',
            'source'      => 'health_connect',
            'ingested_at' => $ingestedAt,
        ];
        if ($origin !== null) {
            $provenance['origin_pkg'] = $origin;
        }

        return [
            'metric'     => $metric,
            'day'        => $day,
            'value'      => $value,
            'unit'       => $unit,
            'authority'  => 'health_connect',
            'note'       => null,
            'origin_pkg' => $origin,
            'dedupe_key' => 'hc:health_connect:' . $metric . ':' . $day,
            'provenance' => $provenance,
        ];
    }

    /**
     * Manual samples always stay and win the day. Device samples keep a preferred origin when that origin wrote.
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function preferOrigins(int $userId, array $rows): array
    {
        $preferred = (new HealthDisplay($this->db))->get($userId)['preferred_sources'] ?? [];
        $manual = [];
        foreach ($rows as $row) {
            if (($row['source'] ?? '') === 'manual') {
                $manual[self::metricOfKind((string) $row['kind'])] = true;
            }
        }
        $have = [];
        if ($preferred !== []) {
            foreach ($rows as $row) {
                if (($row['source'] ?? '') === 'manual') {
                    continue;
                }
                $metric = self::metricOfKind((string) $row['kind']);
                $want = $preferred[$metric] ?? ($metric === 'bp_sys' || $metric === 'bp_dia' ? ($preferred['bp'] ?? null) : null);
                if ($want !== null && ($row['origin_pkg'] ?? null) === $want) {
                    $have[$metric] = true;
                }
            }
        }
        $out = [];
        foreach ($rows as $row) {
            $metric = self::metricOfKind((string) $row['kind']);
            if (($row['source'] ?? '') === 'manual') {
                $out[] = $row;
                continue;
            }
            if (isset($manual[$metric])) {
                continue;
            }
            $want = $preferred[$metric] ?? (in_array($metric, ['bp_sys', 'bp_dia'], true) ? ($preferred['bp'] ?? null) : null);
            if ($want !== null && isset($have[$metric]) && ($row['origin_pkg'] ?? null) !== $want) {
                continue;
            }
            $out[] = $row;
        }

        return $out;
    }

    public static function metricOfKind(string $kind): string
    {
        return match ($kind) {
            'weight' => 'body',
            'blood_pressure' => 'bp_sys',
            'steps_day', 'steps_bucket' => 'steps',
            default => HealthKinds::metricForKind($kind) ?? $kind,
        };
    }

    /**
     * @param array<string, bool> $present
     */
    private function dropGone(int $userId, string $day, array $present): void
    {
        $drop = ['steps' => 'steps', 'sleep' => 'sleep', 'resting_hr' => 'resting_hr', 'body' => 'weight'];
        foreach (HealthKinds::extraMetrics() as $metric) {
            $drop[$metric] = $metric;
        }
        $drop['hrv'] = 'hrv';
        foreach ($drop as $metric => $flag) {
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
        if (!($present['hrv'] ?? false)) {
            $this->db->execute(
                'UPDATE health_daily SET hrv_ms = NULL, hrv_authority = NULL
                 WHERE user_id = ? AND day = ? AND hrv_authority = \'health_connect\'',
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
                user_id, day, sleep_deep_min, sleep_light_min, sleep_rem_min, sleep_awake_min
             ) VALUES (?, ?, ?, ?, ?, ?)
             ON CONFLICT (user_id, day) DO UPDATE SET
                sleep_deep_min = EXCLUDED.sleep_deep_min,
                sleep_light_min = EXCLUDED.sleep_light_min,
                sleep_rem_min = EXCLUDED.sleep_rem_min,
                sleep_awake_min = EXCLUDED.sleep_awake_min,
                updated_at = (now() AT TIME ZONE \'UTC\')',
            [
                $userId,
                $day,
                $detail['sleep_deep_min'],
                $detail['sleep_light_min'],
                $detail['sleep_rem_min'],
                $detail['sleep_awake_min'],
            ]
        );
    }

    /**
     * @param list<array{source: string, kind: string, start: string, end: string}> $windows
     * @param list<array<string, mixed>> $parsed
     */
    private function syncSessions(int $userId, array $windows, array $parsed): void
    {
        $exerciseTouched = false;
        foreach ($windows as $window) {
            if ($window['kind'] === 'exercise') {
                $exerciseTouched = true;
                break;
            }
        }
        if (!$exerciseTouched) {
            foreach ($parsed as $record) {
                if (($record['kind'] ?? '') === 'exercise') {
                    $exerciseTouched = true;
                    break;
                }
            }
        }
        if (!$exerciseTouched) {
            return;
        }
        $this->writeSessions($userId, $windows, $parsed);
    }

    /**
     * @param list<array{source: string, kind: string, start: string, end: string}> $windows
     * @param list<array<string, mixed>> $parsed
     */
    private function exerciseTouched(array $windows, array $parsed): bool
    {
        foreach ($windows as $window) {
            if ($window['kind'] === 'exercise') {
                return true;
            }
        }
        foreach ($parsed as $record) {
            if (($record['kind'] ?? '') === 'exercise') {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<array{source: string, kind: string, start: string, end: string}> $windows
     * @param list<array<string, mixed>> $parsed
     */
    private function writeSessions(int $userId, array $windows, array $parsed): void
    {
        // Only the time around what changed. Years of older workouts are not written again at each sync.
        $from = '0001-01-01 00:00:00';
        $to = '9999-01-01 00:00:00';
        $deletes = array_filter($parsed, static fn (array $record): bool => $record['kind'] === 'exercise' && $record['op'] === 'delete');
        if ($deletes === []) {
            $starts = [];
            foreach ($windows as $window) {
                if ($window['kind'] === 'exercise') {
                    array_push($starts, $window['start'], $window['end']);
                }
            }
            foreach ($parsed as $record) {
                if ($record['kind'] === 'exercise') {
                    $starts[] = $record['started_at'];
                }
            }
            $from = gmdate('Y-m-d H:i:s', strtotime(min($starts) . ' UTC') - 2 * 86400);
            $to = gmdate('Y-m-d H:i:s', strtotime(max($starts) . ' UTC') + 2 * 86400);
        }
        $rows = $this->db->fetchAll(
            'SELECT source, external_id, started_at, ended_at, value, detail, zone_offset_minutes, dedupe_key, origin_pkg
             FROM health_samples
             WHERE user_id = ? AND kind = \'exercise\' AND hidden_at IS NULL AND started_at >= ? AND started_at < ?
             ORDER BY started_at',
            [$userId, $from, $to]
        );
        $keep = [];
        foreach ($rows as $row) {
            $detail = is_string($row['detail']) ? json_decode($row['detail'], true) : $row['detail'];
            $detail = is_array($detail) ? $detail : [];
            $title = mb_substr((string) ($detail['title'] ?? 'Exercise'), 0, 80, 'UTF-8');
            $sport = isset($detail['exercise_type']) ? mb_substr((string) $detail['exercise_type'], 0, 32, 'UTF-8') : null;
            $minutes = $row['value'] !== null ? (float) $row['value'] : ($detail['duration_min'] ?? null);
            $imported = $row['source'] === self::IMPORTED;
            $origin = isset($row['origin_pkg']) && is_string($row['origin_pkg']) && $row['origin_pkg'] !== ''
                ? $row['origin_pkg']
                : (isset($detail['origin_pkg']) && is_string($detail['origin_pkg']) ? $detail['origin_pkg'] : null);
            $manual = $row['source'] === 'manual';
            $other = !$imported && !$manual && $row['source'] !== 'health_connect';
            $provenance = $imported
                ? ['provider' => 'Samsung Health export', 'source' => self::IMPORTED]
                : ($manual ? ['provider' => 'manual', 'source' => 'life-dashboard']
                    : ($other ? ['provider' => (string) $row['source'], 'source' => (string) $row['source']]
                        : ['provider' => 'Health Connect', 'source' => 'health_connect']));
            if ($origin !== null) {
                $provenance['origin_pkg'] = $origin;
            }
            $day = self::localDay((string) $row['started_at'], (int) $row['zone_offset_minutes']);
            $keyMinutes = $detail['key_minutes'] ?? $minutes;
            $dedupe = self::workoutKey((string) $row['source'], isset($row['external_id']) ? (string) $row['external_id'] : null, (string) $row['dedupe_key'], $day, $title, $keyMinutes);
            $keep[$dedupe] = true;
            $before = $this->db->fetchOne(
                'SELECT id, started_at, ended_at, authority FROM health_workouts WHERE user_id = ? AND dedupe_key = ?',
                [$userId, $dedupe]
            );
            $titleValue = $title === '' ? 'Exercise' : $title;
            $authority = $imported ? 'samsung' : ($manual ? 'manual' : ($other ? Authority::fromProvider((string) $row['source']) : 'health_connect'));
            if ($before !== null && ((string) $before['authority'] === 'manual' || $manual)) {
                // A later sync may fill a blank on the manual row. Source, calories, distance, and notes stay.
                $this->db->execute(
                    'UPDATE health_workouts SET
                        title = COALESCE(NULLIF(title, \'\'), ?),
                        ended_at = COALESCE(ended_at, ?),
                        minutes = COALESCE(minutes, ?),
                        sport = COALESCE(sport, ?),
                        zone_offset_minutes = COALESCE(zone_offset_minutes, ?),
                        origin_pkg = COALESCE(origin_pkg, ?),
                        hidden_at = NULL,
                        hidden_reason = NULL
                     WHERE id = ? AND user_id = ?',
                    [
                        $titleValue,
                        $row['ended_at'],
                        $minutes,
                        $sport,
                        (int) $row['zone_offset_minutes'],
                        $origin,
                        (int) $before['id'],
                        $userId,
                    ]
                );
            } else {
                $this->db->execute(
                    'INSERT INTO health_workouts (
                        user_id, title, started_at, ended_at, minutes, authority, provenance, dedupe_key,
                        sport, zone_offset_minutes, origin_pkg
                     ) VALUES (?, ?, ?, ?, ?, ?, ?::jsonb, ?, ?, ?, ?)
                     ON CONFLICT (user_id, dedupe_key) DO UPDATE SET
                        title = EXCLUDED.title, started_at = EXCLUDED.started_at, ended_at = EXCLUDED.ended_at,
                        minutes = EXCLUDED.minutes, sport = EXCLUDED.sport, zone_offset_minutes = EXCLUDED.zone_offset_minutes,
                        provenance = EXCLUDED.provenance, origin_pkg = EXCLUDED.origin_pkg,
                        hidden_at = NULL, hidden_reason = NULL',
                    [
                        $userId,
                        $titleValue,
                        (string) $row['started_at'],
                        $row['ended_at'],
                        $minutes,
                        $authority,
                        json_encode($provenance, JSON_THROW_ON_ERROR),
                        $dedupe,
                        $sport,
                        (int) $row['zone_offset_minutes'],
                        $origin,
                    ]
                );
            }
            if ($before !== null && self::timesMoved($before, (string) $row['started_at'], $row['ended_at'] !== null ? (string) $row['ended_at'] : null)) {
                $tool = new WorkoutDedupe($this->db, $this->clock, $this->health);
                if ($tool->autoEnabled($userId)) {
                    $tool->clearLinksFor($userId, (int) $before['id']);
                }
            }
        }
        $sampled = [];
        $hiddenKeys = [];
        foreach ($this->db->fetchAll(
            'SELECT source, external_id, started_at, value, detail, zone_offset_minutes, dedupe_key, hidden_at
             FROM health_samples
             WHERE user_id = ? AND kind = \'exercise\' AND started_at >= ? AND started_at < ?',
            [$userId, $from, $to]
        ) as $row) {
            $detail = is_string($row['detail']) ? json_decode($row['detail'], true) : $row['detail'];
            $detail = is_array($detail) ? $detail : [];
            $title = mb_substr((string) ($detail['title'] ?? 'Exercise'), 0, 80, 'UTF-8');
            $minutes = $row['value'] !== null ? (float) $row['value'] : ($detail['duration_min'] ?? null);
            $day = self::localDay((string) $row['started_at'], (int) $row['zone_offset_minutes']);
            $keyMinutes = $detail['key_minutes'] ?? $minutes;
            $key = self::workoutKey((string) $row['source'], isset($row['external_id']) ? (string) $row['external_id'] : null, (string) $row['dedupe_key'], $day, $title, $keyMinutes);
            $sampled[$key] = true;
            if ($row['hidden_at'] !== null) {
                $hiddenKeys[$key] = true;
            }
        }
        $existing = $this->db->fetchAll(
            'SELECT dedupe_key FROM health_workouts
             WHERE user_id = ? AND (dedupe_key LIKE \'hc:%:exercise:%\' OR dedupe_key LIKE \'manual:workout:%\')
               AND started_at >= ? AND started_at < ?',
            [$userId, $from, $to]
        );
        foreach ($existing as $row) {
            $key = (string) $row['dedupe_key'];
            if (isset($keep[$key])) {
                continue;
            }
            // A pre-batch manual workout has no sample. Leave it unless a sample for that key is hidden.
            if (str_starts_with($key, 'manual:workout:') && !isset($sampled[$key])) {
                continue;
            }
            if (isset($hiddenKeys[$key])) {
                $this->db->execute(
                    'UPDATE health_workouts SET hidden_at = COALESCE(hidden_at, (now() AT TIME ZONE \'UTC\'))
                     WHERE user_id = ? AND dedupe_key = ?',
                    [$userId, $key]
                );
                continue;
            }
            $this->db->execute(
                'DELETE FROM health_workouts WHERE user_id = ? AND dedupe_key = ?',
                [$userId, $key]
            );
        }
    }

    /**
     * @param array<string, mixed> $before
     */
    private static function timesMoved(array $before, string $start, ?string $end): bool
    {
        $oldStart = strtotime((string) $before['started_at'] . ' UTC');
        $newStart = strtotime($start . ' UTC');
        $oldEnd = $before['ended_at'] !== null && $before['ended_at'] !== '' ? strtotime((string) $before['ended_at'] . ' UTC') : null;
        $newEnd = $end !== null && $end !== '' ? strtotime($end . ' UTC') : null;

        return $oldStart !== $newStart || $oldEnd !== $newEnd;
    }

    /**
     * @param array<string, int> $counts
     */
    private function remember(int $userId, array $counts, ?string $warning = null): void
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
                 VALUES (?, (now() AT TIME ZONE \'UTC\'), ?, (now() AT TIME ZONE \'UTC\'), ?::jsonb)',
                [$userId, $warning, $json]
            );
            return;
        }
        $this->db->execute(
            'UPDATE health_ingest
             SET last_ok_at = (now() AT TIME ZONE \'UTC\'), last_error = ?,
                 last_at = (now() AT TIME ZONE \'UTC\'), counts = ?::jsonb
             WHERE user_id = ?',
            [$warning, $json, $userId]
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
