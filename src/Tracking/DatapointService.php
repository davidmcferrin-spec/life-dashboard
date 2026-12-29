<?php

declare(strict_types=1);

namespace Dashboard\Tracking;

use Dashboard\DB\Database;
use Dashboard\Health\HealthCanonical;
use Dashboard\Support\Clock;
use Dashboard\Support\NotFoundException;
use Dashboard\Support\ValidationException;

/**
 * DatapointService — write and read the time series.
 *
 * Writes are validated against the metric kind (habit 0/1, scale bounds, …).
 * A dedupe_key turns a write into an upsert, so retries from Home Assistant,
 * cron jobs or AI tools never create duplicates.
 */
final class DatapointService
{
    public const SOURCES = ['manual', 'widget', 'api', 'ai', 'integration', 'import'];
    public const AGGREGATES = ['avg', 'sum', 'min', 'max', 'count', 'last'];
    public const BUCKETS = ['day', 'week', 'month'];
    public const MAX_NOTE = 2000;
    public const MAX_LIST = 1000;

    public function __construct(
        private readonly Database $db,
        private readonly MetricService $metrics,
        private readonly Clock $clock,
    ) {}

    /** @var null|\Closure(int, int, string, string): void */
    private ?\Closure $afterRecord = null;

    private ?HealthCanonical $health = null;

    /**
     * Called after a non-habit write. Arguments: user id, metric id, local date, source.
     *
     * @param \Closure(int, int, string, string): void $callback
     */
    public function afterRecord(\Closure $callback): void
    {
        $this->afterRecord = $callback;
    }

    public function useHealth(HealthCanonical $health): void
    {
        $this->health = $health;
    }

    /**
     * Record one value.
     *
     * @param array{value: mixed, ts?: string|null, date?: string|null, note?: string|null,
     *              source?: string, dedupe_key?: string|null, meta?: array<string, mixed>} $input
     * @return array<string, mixed> the stored datapoint
     */
    public function record(int $userId, int $metricId, array $input): array
    {
        $metric = $this->metrics->get($userId, $metricId);
        if ($metric['archived']) {
            throw new ValidationException('Metric is archived.');
        }
        $map = $this->healthMap($metric);
        if ($map !== null) {
            $value = self::validateValue($metric, $input['value'] ?? null);
            $source = (string) ($input['source'] ?? 'manual');
            if (!in_array($source, self::SOURCES, true)) {
                throw ValidationException::withFields(['source' => 'Invalid source.']);
            }
            $day = $this->dayFromInput($input);
            $note = isset($input['note']) ? trim((string) $input['note']) : null;
            $note = $note === '' ? null : $note;
            $dedupe = isset($input['dedupe_key']) && $input['dedupe_key'] !== '' ? (string) $input['dedupe_key'] : $this->health->displayDedupe((string) $metric['key'], $day);
            $stored = $this->health->recordMapped($userId, $metric, $map, $value, $day, $source, $note, $dedupe);
            if ($this->afterRecord !== null) {
                ($this->afterRecord)($userId, $metricId, $day, $source);
            }

            return $stored;
        }

        $value  = self::validateValue($metric, $input['value'] ?? null);
        $source = (string) ($input['source'] ?? 'manual');
        if (!in_array($source, self::SOURCES, true)) {
            throw ValidationException::withFields(['source' => 'Invalid source.']);
        }

        // Timestamp: explicit ts, or a calendar date (stored at local noon — or
        // "now" when the date is today, so a morning entry isn't in the future), or now.
        if (!empty($input['ts'])) {
            $ts = $this->clock->parse((string) $input['ts']);
        } elseif (!empty($input['date'])) {
            try {
                $date = Clock::normalizeDate((string) $input['date']);
            } catch (\InvalidArgumentException $e) {
                throw ValidationException::withFields(['date' => $e->getMessage()]);
            }
            if ($date > $this->clock->today()) {
                throw ValidationException::withFields(['date' => 'Date cannot be in the future.']);
            }
            $ts = $date === $this->clock->today() ? $this->clock->now() : $this->clock->noonOf($date);
        } else {
            $ts = $this->clock->now();
        }
        if ($ts > $this->clock->now()->modify('+5 minutes')) {
            throw ValidationException::withFields(['ts' => 'Timestamp cannot be in the future.']);
        }
        $localDate = $this->clock->localDateOf($ts);

        $note = isset($input['note']) ? trim((string) $input['note']) : null;
        if ($note !== null && mb_strlen($note) > self::MAX_NOTE) {
            throw ValidationException::withFields(['note' => 'Note must be at most ' . self::MAX_NOTE . ' characters.']);
        }
        $note = $note === '' ? null : $note;

        $dedupe = isset($input['dedupe_key']) && $input['dedupe_key'] !== '' ? (string) $input['dedupe_key'] : null;
        if ($metric['kind'] === 'habit') {
            $dedupe = 'day:' . $localDate; // exactly one entry per habit per day
        }
        if ($dedupe !== null && (mb_strlen($dedupe) > 128 || !preg_match('/^[\x21-\x7e]+$/', $dedupe))) {
            throw ValidationException::withFields(['dedupe_key' => 'dedupe_key must be 1–128 printable ASCII characters.']);
        }

        $meta = $input['meta'] ?? [];
        if (!is_array($meta)) {
            throw ValidationException::withFields(['meta' => 'meta must be an object.']);
        }
        $metaJson = json_encode($meta === [] ? new \stdClass() : $meta, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        if (strlen($metaJson) > 4096) {
            throw ValidationException::withFields(['meta' => 'meta must be at most 4 KB.']);
        }

        $previous = null;
        if ($dedupe !== null) {
            $prior = $this->db->fetchOne(
                'SELECT * FROM datapoints WHERE user_id = ? AND metric_id = ? AND dedupe_key = ?',
                [$userId, $metricId, $dedupe]
            );
            if ($prior !== null) {
                $previous = self::format($prior);
            }
        }

        $id = $this->db->fetchScalar(
            "INSERT INTO datapoints (metric_id, user_id, ts, local_date, value, note, source, dedupe_key, meta)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?::jsonb)
             ON CONFLICT (metric_id, dedupe_key) DO UPDATE
                SET ts = EXCLUDED.ts, local_date = EXCLUDED.local_date, value = EXCLUDED.value,
                    note = EXCLUDED.note, source = EXCLUDED.source, meta = EXCLUDED.meta,
                    updated_at = (now() AT TIME ZONE 'UTC')
             RETURNING id",
            [$metricId, $userId, $this->clock->utcString($ts), $localDate, $value, $note, $source, $dedupe, $metaJson]
        );

        $stored = $this->get($userId, (int) $id);
        $stored['replaced'] = $previous !== null;
        $stored['previous'] = $previous;
        if ($metric['kind'] !== 'habit' && $this->afterRecord !== null) {
            ($this->afterRecord)($userId, $metricId, $localDate, $source);
        }
        return $stored;
    }

    /**
     * Add $amount to the one row for this dedupe key.
     *
     * One INSERT … ON CONFLICT statement so two writers cannot both read the
     * same total and drop a count. $cap keeps a check-off habit at 1.
     *
     * @return array<string, mixed>
     */
    public function addToDay(
        int $userId,
        int $metricId,
        float $amount,
        string $localDate,
        string $source,
        string $dedupeKey,
        ?float $cap = null,
    ): array {
        $metric = $this->metrics->get($userId, $metricId);
        if ($metric['archived']) {
            throw new ValidationException('Metric is archived.');
        }
        $map = $this->healthMap($metric);
        if ($map !== null) {
            if (!is_finite($amount) || $amount == 0.0 || abs($amount) > 1e9) {
                throw ValidationException::withFields(['amount' => 'Amount must be a non-zero number.']);
            }
            if (!in_array($source, self::SOURCES, true)) {
                throw ValidationException::withFields(['source' => 'Invalid source.']);
            }
            try {
                $localDate = Clock::normalizeDate($localDate);
            } catch (\InvalidArgumentException $e) {
                throw ValidationException::withFields(['date' => $e->getMessage()]);
            }
            $stored = $this->health->addMapped($userId, $metric, $map, $amount, $localDate, $source, $dedupeKey);
            if ($this->afterRecord !== null) {
                ($this->afterRecord)($userId, $metricId, $localDate, $source);
            }

            return $stored;
        }
        if (!is_finite($amount) || $amount == 0.0 || abs($amount) > 1e9) {
            throw ValidationException::withFields(['amount' => 'Amount must be a non-zero number.']);
        }
        if (!in_array($source, self::SOURCES, true)) {
            throw ValidationException::withFields(['source' => 'Invalid source.']);
        }
        if ($dedupeKey === '' || mb_strlen($dedupeKey) > 128 || preg_match('/^[\x21-\x7e]+$/', $dedupeKey) !== 1) {
            throw ValidationException::withFields(['dedupe_key' => 'dedupe_key must be 1–128 printable ASCII characters.']);
        }
        try {
            $localDate = Clock::normalizeDate($localDate);
        } catch (\InvalidArgumentException $e) {
            throw ValidationException::withFields(['date' => $e->getMessage()]);
        }
        if ($localDate > $this->clock->today()) {
            throw ValidationException::withFields(['date' => 'Date cannot be in the future.']);
        }
        $ts = $localDate === $this->clock->today() ? $this->clock->now() : $this->clock->noonOf($localDate);
        $utc = $this->clock->utcString($ts);

        if ($cap === null) {
            $id = $this->db->fetchScalar(
                "INSERT INTO datapoints (metric_id, user_id, ts, local_date, value, note, source, dedupe_key, meta)
                 VALUES (?, ?, ?, ?, GREATEST(0, ?::double precision), NULL, ?, ?, '{}'::jsonb)
                 ON CONFLICT (metric_id, dedupe_key) DO UPDATE
                    SET value = GREATEST(0, datapoints.value + ?::double precision),
                        ts = EXCLUDED.ts,
                        local_date = EXCLUDED.local_date,
                        source = EXCLUDED.source,
                        updated_at = (now() AT TIME ZONE 'UTC')
                 RETURNING id",
                [$metricId, $userId, $utc, $localDate, $amount, $source, $dedupeKey, $amount]
            );
        } else {
            if ($cap <= 0.0) {
                throw ValidationException::withFields(['amount' => 'Amount must be a non-zero number.']);
            }
            $id = $this->db->fetchScalar(
                "INSERT INTO datapoints (metric_id, user_id, ts, local_date, value, note, source, dedupe_key, meta)
                 VALUES (?, ?, ?, ?, LEAST(?::double precision, GREATEST(0, ?::double precision)), NULL, ?, ?, '{}'::jsonb)
                 ON CONFLICT (metric_id, dedupe_key) DO UPDATE
                    SET value = LEAST(?::double precision, GREATEST(0, datapoints.value + ?::double precision)),
                        ts = EXCLUDED.ts,
                        local_date = EXCLUDED.local_date,
                        source = EXCLUDED.source,
                        updated_at = (now() AT TIME ZONE 'UTC')
                 RETURNING id",
                [$metricId, $userId, $utc, $localDate, $cap, $amount, $source, $dedupeKey, $cap, $amount]
            );
        }

        $stored = $this->get($userId, (int) $id);
        if ($metric['kind'] !== 'habit' && $this->afterRecord !== null) {
            ($this->afterRecord)($userId, $metricId, $localDate, $source);
        }

        return $stored;
    }

    /**
     * Store an exact daily total on one dedupe key. Used when a count habit
     * is marked done at its target without adding one more.
     *
     * @return array<string, mixed>
     */
    public function putDaily(int $userId, int $metricId, float $value, string $localDate, string $source, string $dedupeKey): array
    {
        $metric = $this->metrics->get($userId, $metricId);
        if ($metric['archived']) {
            throw new ValidationException('Metric is archived.');
        }
        $map = $this->healthMap($metric);
        if ($map !== null) {
            if (!is_finite($value) || $value < 0.0 || $value > 1e9) {
                throw ValidationException::withFields(['value' => 'Value out of range.']);
            }
            $stored = $this->health->recordMapped($userId, $metric, $map, $value, $localDate, $source, null, $dedupeKey);
            if ($this->afterRecord !== null) {
                ($this->afterRecord)($userId, $metricId, $localDate, $source);
            }

            return $stored;
        }
        if (!is_finite($value) || $value < 0.0 || $value > 1e9) {
            throw ValidationException::withFields(['value' => 'Value out of range.']);
        }
        if (!in_array($source, self::SOURCES, true)) {
            throw ValidationException::withFields(['source' => 'Invalid source.']);
        }
        try {
            $localDate = Clock::normalizeDate($localDate);
        } catch (\InvalidArgumentException $e) {
            throw ValidationException::withFields(['date' => $e->getMessage()]);
        }
        if ($localDate > $this->clock->today()) {
            throw ValidationException::withFields(['date' => 'Date cannot be in the future.']);
        }
        $ts = $localDate === $this->clock->today() ? $this->clock->now() : $this->clock->noonOf($localDate);
        $id = $this->db->fetchScalar(
            "INSERT INTO datapoints (metric_id, user_id, ts, local_date, value, note, source, dedupe_key, meta)
             VALUES (?, ?, ?, ?, ?, NULL, ?, ?, '{}'::jsonb)
             ON CONFLICT (metric_id, dedupe_key) DO UPDATE
                SET value = EXCLUDED.value,
                    ts = EXCLUDED.ts,
                    local_date = EXCLUDED.local_date,
                    source = EXCLUDED.source,
                    updated_at = (now() AT TIME ZONE 'UTC')
             RETURNING id",
            [$metricId, $userId, $this->clock->utcString($ts), $localDate, $value, $source, $dedupeKey]
        );
        $stored = $this->get($userId, (int) $id);
        if ($metric['kind'] !== 'habit' && $this->afterRecord !== null) {
            ($this->afterRecord)($userId, $metricId, $localDate, $source);
        }

        return $stored;
    }

    /**
     * @return array<string, mixed>
     */
    public function get(int $userId, int $datapointId): array
    {
        $healthId = HealthCanonical::healthPointId($datapointId);
        if ($healthId !== null) {
            $mapped = $this->healthPoint($userId, $healthId);
            if ($mapped === null) {
                throw new NotFoundException('Datapoint not found.');
            }

            return $mapped;
        }
        if ($datapointId < 1) {
            throw new NotFoundException('Datapoint not found.');
        }
        $row = $this->db->fetchOne('SELECT * FROM datapoints WHERE id = ? AND user_id = ?', [$datapointId, $userId]);
        if ($row === null) {
            throw new NotFoundException('Datapoint not found.');
        }
        $metric = $this->metrics->get($userId, (int) $row['metric_id']);
        if ($this->healthMap($metric) !== null) {
            $mapped = $this->legacyHealthPoint($userId, $row);
            if ($mapped === null) {
                throw new NotFoundException('Datapoint not found.');
            }

            return $mapped;
        }

        return self::format($row);
    }

    public function delete(int $userId, int $datapointId): void
    {
        $healthId = HealthCanonical::healthPointId($datapointId);
        if ($healthId !== null) {
            if ($this->health !== null && $this->health->deleteManual($userId, $healthId)) {
                return;
            }
            throw new NotFoundException('Datapoint not found.');
        }
        if ($datapointId < 1) {
            throw new NotFoundException('Datapoint not found.');
        }
        $row = $this->db->fetchOne('SELECT * FROM datapoints WHERE id = ? AND user_id = ?', [$datapointId, $userId]);
        if ($row === null) {
            throw new NotFoundException('Datapoint not found.');
        }
        $metric = $this->metrics->get($userId, (int) $row['metric_id']);
        $map = $this->healthMap($metric);
        if ($map !== null && $this->health !== null) {
            $this->health->deleteManualDay($userId, $map['metric'], (string) $row['local_date']);

            return;
        }
        $n = $this->db->execute('DELETE FROM datapoints WHERE id = ? AND user_id = ?', [$datapointId, $userId]);
        if ($n < 1) {
            throw new NotFoundException('Datapoint not found.');
        }
    }

    /** Delete a habit's entry for one local day (used by toggle). Returns rows removed. */
    public function deleteForDay(int $userId, int $metricId, string $date): int
    {
        $metric = $this->metrics->get($userId, $metricId);
        $map = $this->healthMap($metric);
        if ($map !== null) {
            return $this->health->deleteManualDay($userId, $map['metric'], Clock::normalizeDate($date));
        }

        return $this->db->execute(
            'DELETE FROM datapoints WHERE user_id = ? AND metric_id = ? AND local_date = ?',
            [$userId, $metricId, Clock::normalizeDate($date)]
        );
    }

    /**
     * Raw points, newest first.
     *
     * @return list<array<string, mixed>>
     */
    public function list(int $userId, int $metricId, ?string $fromDate = null, ?string $toDate = null, int $limit = 100): array
    {
        $metric = $this->metrics->get($userId, $metricId);
        $map = $this->healthMap($metric);
        if ($map !== null) {
            return $this->health->listMapped($userId, $metric, $map, $fromDate, $toDate, max(1, min(self::MAX_LIST, $limit)));
        }
        [$where, $params] = $this->rangeClause($userId, $metricId, $fromDate, $toDate);
        $limit = max(1, min(self::MAX_LIST, $limit));

        return array_map(
            [self::class, 'format'],
            $this->db->fetchAll("SELECT * FROM datapoints WHERE {$where} ORDER BY ts DESC, id DESC LIMIT {$limit}", $params)
        );
    }

    /**
     * Bucketed series, oldest first: [{bucket: 'YYYY-MM-DD', value: float, count: int}].
     * Buckets are local calendar periods (week starts Monday).
     *
     * @return list<array{bucket: string, value: float, count: int}>
     */
    public function series(int $userId, int $metricId, string $bucket, string $agg, string $fromDate, string $toDate): array
    {
        if (!in_array($bucket, self::BUCKETS, true)) {
            throw ValidationException::withFields(['bucket' => 'bucket must be day, week or month.']);
        }
        if (!in_array($agg, self::AGGREGATES, true)) {
            throw ValidationException::withFields(['agg' => 'agg must be one of ' . implode(', ', self::AGGREGATES) . '.']);
        }
        $metric = $this->metrics->get($userId, $metricId);
        $map = $this->healthMap($metric);
        if ($map !== null) {
            $values = $this->health->valuesByDate($userId, $map['metric'], Clock::normalizeDate($fromDate), Clock::normalizeDate($toDate));
            $buckets = [];
            foreach ($values as $day => $raw) {
                $start = $this->bucketStart($day, $bucket);
                $buckets[$start][] = $raw / $map['scale'];
            }
            ksort($buckets);
            $out = [];
            foreach ($buckets as $start => $display) {
                $out[] = [
                    'bucket' => $start,
                    'value' => round($this->aggregateValues($display, $agg), 6),
                    'count' => count($display),
                ];
            }

            return $out;
        }
        [$where, $params] = $this->rangeClause($userId, $metricId, $fromDate, $toDate);

        // $bucket and $agg are whitelisted above.
        $valueExpr = match ($agg) {
            'avg'   => 'AVG(value)',
            'sum'   => 'SUM(value)',
            'min'   => 'MIN(value)',
            'max'   => 'MAX(value)',
            'count' => 'COUNT(*)',
            'last'  => '(ARRAY_AGG(value ORDER BY ts DESC, id DESC))[1]',
        };
        $rows = $this->db->fetchAll(
            "SELECT to_char(date_trunc('{$bucket}', local_date::timestamp), 'YYYY-MM-DD') AS bucket,
                    {$valueExpr}::double precision AS value, COUNT(*) AS n
             FROM datapoints WHERE {$where}
             GROUP BY 1 ORDER BY 1",
            $params
        );

        return array_map(static fn (array $r): array => [
            'bucket' => (string) $r['bucket'],
            'value'  => round((float) $r['value'], 6),
            'count'  => (int) $r['n'],
        ], $rows);
    }

    /**
     * Single aggregate over a date range (null when there is no data).
     */
    public function aggregate(int $userId, int $metricId, string $agg, ?string $fromDate, ?string $toDate): ?float
    {
        if (!in_array($agg, self::AGGREGATES, true)) {
            throw ValidationException::withFields(['agg' => 'Invalid aggregate.']);
        }
        $metric = $this->metrics->get($userId, $metricId);
        $map = $this->healthMap($metric);
        if ($map !== null) {
            $from = $fromDate ?: '1970-01-01';
            $to = $toDate ?: '9999-12-31';
            $values = array_values($this->health->valuesByDate($userId, $map['metric'], $from, $to));
            if ($values === []) {
                return $agg === 'count' ? 0.0 : null;
            }
            $display = array_map(fn (float $raw): float => $raw / $map['scale'], $values);
            return match ($agg) {
                'avg' => array_sum($display) / count($display),
                'sum' => array_sum($display),
                'min' => min($display),
                'max' => max($display),
                'count' => (float) count($display),
                'last' => $display[count($display) - 1],
            };
        }
        [$where, $params] = $this->rangeClause($userId, $metricId, $fromDate, $toDate);
        $valueExpr = match ($agg) {
            'avg'   => 'AVG(value)',
            'sum'   => 'SUM(value)',
            'min'   => 'MIN(value)',
            'max'   => 'MAX(value)',
            'count' => 'COUNT(*)',
            'last'  => '(ARRAY_AGG(value ORDER BY ts DESC, id DESC))[1]',
        };
        $v = $this->db->fetchScalar("SELECT {$valueExpr}::double precision FROM datapoints WHERE {$where}", $params);
        if ($agg === 'count') {
            return (float) ($v ?? 0);
        }
        return $v === null ? null : (float) $v;
    }

    /**
     * The value stored on one dedupe key, or null when that key has no row.
     * Goal logging reads this before writing the same key, so a second writer
     * updates the row instead of adding a parallel total.
     */
    public function valueForDedupe(int $userId, int $metricId, string $dedupeKey): ?float
    {
        $metric = $this->metrics->get($userId, $metricId);
        $map = $this->healthMap($metric);
        if ($map !== null) {
            $day = substr($dedupeKey, -10);
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $day) === 1) {
                return $this->health->displayValue($userId, $map, $day);
            }

            return $this->health->displayValue($userId, $map, $this->clock->today());
        }
        $v = $this->db->fetchScalar(
            'SELECT value FROM datapoints WHERE user_id = ? AND metric_id = ? AND dedupe_key = ?',
            [$userId, $metricId, $dedupeKey]
        );
        return $v === null ? null : (float) $v;
    }

    /**
     * Local dates with an entry (habits), within a range.
     *
     * @return list<string>
     */
    public function datesWithValue(int $userId, int $metricId, string $fromDate, string $toDate): array
    {
        $metric = $this->metrics->get($userId, $metricId);
        $map = $this->healthMap($metric);
        if ($map !== null) {
            $values = $this->health->valuesByDate($userId, $map['metric'], Clock::normalizeDate($fromDate), Clock::normalizeDate($toDate));
            $out = [];
            foreach ($values as $day => $raw) {
                if (($raw / $map['scale']) > 0) {
                    $out[] = $day;
                }
            }

            return $out;
        }
        $rows = $this->db->fetchAll(
            'SELECT DISTINCT local_date FROM datapoints
             WHERE user_id = ? AND metric_id = ? AND local_date BETWEEN ? AND ? AND value > 0
             ORDER BY local_date',
            [$userId, $metricId, $fromDate, $toDate]
        );
        return array_map(static fn (array $r): string => (string) $r['local_date'], $rows);
    }

    /**
     * Last value on each local date. A daily dedupe key has one row, and that
     * row is the running total.
     *
     * @return array<string, float>
     */
    public function valuesByDate(int $userId, int $metricId, string $fromDate, string $toDate): array
    {
        $metric = $this->metrics->get($userId, $metricId);
        $map = $this->healthMap($metric);
        if ($map !== null) {
            $values = $this->health->valuesByDate($userId, $map['metric'], Clock::normalizeDate($fromDate), Clock::normalizeDate($toDate));
            $out = [];
            foreach ($values as $day => $raw) {
                $out[$day] = $raw / $map['scale'];
            }

            return $out;
        }
        $rows = $this->db->fetchAll(
            'SELECT to_char(local_date, \'YYYY-MM-DD\') AS day,
                    (ARRAY_AGG(value ORDER BY ts DESC, id DESC))[1] AS value
             FROM datapoints
             WHERE user_id = ? AND metric_id = ? AND local_date BETWEEN ? AND ?
             GROUP BY local_date',
            [$userId, $metricId, Clock::normalizeDate($fromDate), Clock::normalizeDate($toDate)]
        );
        $out = [];
        foreach ($rows as $row) {
            $out[(string) $row['day']] = (float) $row['value'];
        }

        return $out;
    }

    // ------------------------------------------------------------------

    /**
     * @param array<string, mixed> $metric
     */
    public static function validateValue(array $metric, mixed $raw): float
    {
        if ($raw === null || $raw === '' || (!is_numeric($raw) && !is_bool($raw))) {
            throw ValidationException::withFields(['value' => 'Value must be a number.']);
        }
        $v = is_bool($raw) ? ($raw ? 1.0 : 0.0) : (float) $raw;
        if (!is_finite($v)) {
            throw ValidationException::withFields(['value' => 'Value must be finite.']);
        }

        switch ($metric['kind']) {
            case 'habit':
                if ($v !== 0.0 && $v !== 1.0) {
                    throw ValidationException::withFields(['value' => 'Habit values are 0 or 1.']);
                }
                break;
            case 'scale':
                $min = (int) ($metric['config']['min'] ?? 1);
                $max = (int) ($metric['config']['max'] ?? 5);
                if ($v < $min || $v > $max || floor($v) !== $v) {
                    throw ValidationException::withFields(['value' => "Value must be a whole number {$min}–{$max}."]);
                }
                break;
            case 'duration':
                if ($v < 0 || $v > 86400 * 31) {
                    throw ValidationException::withFields(['value' => 'Duration must be 0 to 31 days in seconds.']);
                }
                break;
            default:
                if (abs($v) > 1e15) {
                    throw ValidationException::withFields(['value' => 'Value out of range.']);
                }
        }
        return $v;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public static function format(array $row): array
    {
        $meta = is_string($row['meta'] ?? null) ? json_decode($row['meta'], true) : ($row['meta'] ?? []);
        return [
            'id'         => (int) $row['id'],
            'metric_id'  => (int) $row['metric_id'],
            'ts'         => (string) $row['ts'],
            'date'       => (string) $row['local_date'],
            'value'      => (float) $row['value'],
            'note'       => $row['note'] !== null ? (string) $row['note'] : null,
            'source'     => (string) $row['source'],
            'dedupe_key' => $row['dedupe_key'] !== null ? (string) $row['dedupe_key'] : null,
            'meta'       => is_array($meta) ? $meta : [],
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>|null
     */
    private function legacyHealthPoint(int $userId, array $row): ?array
    {
        if ($this->health === null) {
            return null;
        }
        $metric = $this->metrics->get($userId, (int) $row['metric_id']);
        $map = $this->healthMap($metric);
        if ($map === null) {
            return null;
        }
        $listed = $this->health->listMapped($userId, $metric, $map, (string) $row['local_date'], (string) $row['local_date'], 1);

        return $listed[0] ?? null;
    }

    private function healthPoint(int $userId, int $id): ?array
    {
        if ($this->health === null) {
            return null;
        }
        $point = $this->health->point($userId, $id);
        if ($point === null) {
            return null;
        }
        $metric = null;
        $map = null;
        foreach (HealthCanonical::KEYS as $key => $candidate) {
            if ($candidate['metric'] !== (string) $point['metric']) {
                continue;
            }
            $found = $this->metrics->findByKey($userId, $key);
            if ($found !== null) {
                $metric = $found;
                $map = HealthCanonical::forMetric($found) ?? $candidate;
                break;
            }
            $map = $candidate;
        }
        if ($map === null) {
            return null;
        }
        $scale = $map['scale'] == 0.0 ? 1.0 : $map['scale'];

        return [
            'id' => HealthCanonical::datapointId((int) $point['id']),
            'metric_id' => (int) ($metric['id'] ?? 0),
            'ts' => (string) $point['day'] . ' 12:00:00',
            'date' => (string) $point['day'],
            'value' => (float) $point['value'] / $scale,
            'note' => $point['note'] !== null ? (string) $point['note'] : null,
            'source' => 'manual',
            'dedupe_key' => $point['dedupe_key'] !== null ? (string) $point['dedupe_key'] : null,
            'meta' => [],
        ];
    }

    /**
     * @param list<float> $values
     */
    private function aggregateValues(array $values, string $agg): float
    {
        return match ($agg) {
            'avg' => array_sum($values) / count($values),
            'sum' => array_sum($values),
            'min' => min($values),
            'max' => max($values),
            'count' => (float) count($values),
            'last' => $values[count($values) - 1],
        };
    }

    private function bucketStart(string $day, string $bucket): string
    {
        if ($bucket === 'day') {
            return $day;
        }
        $date = new \DateTimeImmutable($day . ' 12:00:00');
        if ($bucket === 'month') {
            return $date->format('Y-m-01');
        }
        $weekday = (int) $date->format('N');

        return $date->modify('-' . ($weekday - 1) . ' days')->format('Y-m-d');
    }

    /**
     * @param array<string, mixed> $metric
     * @return array{metric: string, unit: string, scale: float}|null
     */
    private function healthMap(array $metric): ?array
    {
        if ($this->health === null) {
            return null;
        }

        return HealthCanonical::forMetric($metric);
    }

    /**
     * @param array<string, mixed> $input
     */
    private function dayFromInput(array $input): string
    {
        if (!empty($input['ts'])) {
            return $this->clock->localDateOf($this->clock->parse((string) $input['ts']));
        }
        if (!empty($input['date'])) {
            return Clock::normalizeDate((string) $input['date']);
        }

        return $this->clock->today();
    }

    /**
     * @return array{0: string, 1: list<mixed>}
     */
    private function rangeClause(int $userId, int $metricId, ?string $fromDate, ?string $toDate): array
    {
        $where  = 'user_id = ? AND metric_id = ?';
        $params = [$userId, $metricId];
        if ($fromDate !== null && $fromDate !== '') {
            $where   .= ' AND local_date >= ?';
            $params[] = Clock::normalizeDate($fromDate);
        }
        if ($toDate !== null && $toDate !== '') {
            $where   .= ' AND local_date <= ?';
            $params[] = Clock::normalizeDate($toDate);
        }
        return [$where, $params];
    }
}
