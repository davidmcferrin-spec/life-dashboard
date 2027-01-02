<?php

declare(strict_types=1);

namespace Dashboard\Health;

use Dashboard\DB\Database;
use Dashboard\Support\Clock;
use Dashboard\Support\ValidationException;

/**
 * Glucose readings with a meal context, and snoring and apnea for one night.
 */
final class HealthReadings
{
    public const CONTEXTS = ['fasting', 'pre_meal', 'post_meal', 'bedtime', 'random'];

    public function __construct(
        private readonly Database $db,
        private readonly Clock $clock,
        private readonly ?HealthIngest $ingest = null,
    ) {}

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function logGlucose(int $userId, array $input): array
    {
        $mg = $input['mg_dl'] ?? $input['value'] ?? null;
        if (!is_numeric($mg) || (float) $mg < 20 || (float) $mg > 600) {
            throw ValidationException::withFields(['mg_dl' => 'Glucose must be from 20 to 600 mg/dL.']);
        }
        $context = self::context($input['context'] ?? $input['relation'] ?? 'random');
        $taken = $this->moment($input['taken_at'] ?? $input['start'] ?? null);
        $source = self::source($input['source'] ?? $input['authority'] ?? 'manual');
        $origin = self::origin($input['origin_pkg'] ?? $input['origin'] ?? null);
        $external = isset($input['external_id']) || isset($input['id'])
            ? HealthIngest::dedupeKey($source, 'glucose', $taken, (string) ($input['external_id'] ?? $input['id']))
            : $source . ':glucose:' . preg_replace('/[^0-9]/', '', $taken);
        $detail = ['context' => $context, 'mg_dl' => round((float) $mg, 1)];
        if ($origin !== null) {
            $detail['origin_pkg'] = $origin;
        }
        $this->upsertSample($userId, 'glucose', $source, $taken, null, round((float) $mg, 1), null, $detail, (string) $external, $origin);
        $this->reroll($userId, $taken, $this->offsetOf($taken));

        return ['reading' => $this->one($userId, (string) $external)];
    }

    /**
     * @return array<string, mixed>
     */
    public function listGlucose(int $userId, ?string $from, ?string $to, mixed $limit, mixed $offset, mixed $cursor, bool $includeHidden): array
    {
        return $this->listKind($userId, 'glucose', $from, $to, $limit, $offset, $cursor, $includeHidden, 29);
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function logSleepNight(int $userId, array $input): array
    {
        $day = trim((string) ($input['day'] ?? $input['night'] ?? ''));
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $day) !== 1) {
            throw ValidationException::withFields(['day' => 'Use YYYY-MM-DD for the night.']);
        }
        $source = self::source($input['source'] ?? $input['authority'] ?? 'manual');
        $origin = self::origin($input['origin_pkg'] ?? $input['origin'] ?? null);
        $snore = $input['snore_min'] ?? $input['snore_minutes'] ?? null;
        $ahi = $input['apnea_ahi'] ?? $input['events_per_hour'] ?? null;
        if (($snore === null || $snore === '') && ($ahi === null || $ahi === '')) {
            throw ValidationException::withFields(['snore_min' => 'Give snore minutes, events per hour, or both.']);
        }
        $zone = $this->clock->timezone();
        $start = $this->clock->utcString((new \DateTimeImmutable($day . ' 22:00:00', $zone))->modify('-1 day'));
        $end = $this->clock->utcString(new \DateTimeImmutable($day . ' 06:00:00', $zone));
        if ($snore !== null && $snore !== '') {
            if (!is_numeric($snore) || (float) $snore < 0 || (float) $snore > 1440) {
                throw ValidationException::withFields(['snore_min' => 'Snore minutes must be from 0 to 1440.']);
            }
            $key = $source . ':snore:' . $day;
            $this->upsertSample($userId, 'snore', $source, $start, $end, round((float) $snore, 1), null, [
                'snore_min' => round((float) $snore, 1),
                'night' => $day,
            ], $key, $origin);
        }
        if ($ahi !== null && $ahi !== '') {
            if (!is_numeric($ahi) || (float) $ahi < 0 || (float) $ahi > 200) {
                throw ValidationException::withFields(['apnea_ahi' => 'Events per hour must be from 0 to 200.']);
            }
            $key = $source . ':apnea:' . $day;
            $this->upsertSample($userId, 'apnea', $source, $start, $end, round((float) $ahi, 2), null, [
                'events_per_hour' => round((float) $ahi, 2),
                'night' => $day,
            ], $key, $origin);
        }
        ($this->ingest ?? new HealthIngest($this->db, $this->clock))->reroll($userId, [$day, (new \DateTimeImmutable($day))->modify('+1 day')->format('Y-m-d')]);

        return ['night' => $this->night($userId, $day)];
    }

    /**
     * @return array<string, mixed>
     */
    public function listSleepNights(int $userId, ?string $from, ?string $to, mixed $limit, mixed $offset, mixed $cursor, bool $includeHidden): array
    {
        [$from, $to] = $this->range($from, $to, 29);
        $page = HealthPage::parse($limit, $offset, $cursor, 100, 500);
        $hidden = $includeHidden ? '' : ' AND hidden_at IS NULL';
        $rows = $this->db->fetchAll(
            'SELECT id, kind, source, origin_pkg, started_at, ended_at, zone_offset_minutes, value, detail,
                    hidden_at, hidden_reason, revised_at, previous_value
             FROM health_samples
             WHERE user_id = ? AND kind IN (\'snore\', \'apnea\')' . $hidden . '
               AND (COALESCE(ended_at, started_at) + (zone_offset_minutes * INTERVAL \'1 minute\'))::date >= ?::date
               AND (COALESCE(ended_at, started_at) + (zone_offset_minutes * INTERVAL \'1 minute\'))::date <= ?::date
             ORDER BY started_at DESC, id DESC',
            [$userId, $from, $to]
        );
        $nights = [];
        foreach ($rows as $row) {
            $stamp = $row['ended_at'] !== null ? (string) $row['ended_at'] : (string) $row['started_at'];
            $day = HealthIngest::localDay($stamp, (int) $row['zone_offset_minutes']);
            $nights[$day] ??= ['day' => $day, 'snore_min' => null, 'apnea_ahi' => null, 'source' => (string) $row['source'], 'origin_pkg' => $row['origin_pkg']];
            if ($row['kind'] === 'snore') {
                $nights[$day]['snore_min'] = $row['value'] !== null ? (float) $row['value'] : null;
            } else {
                $nights[$day]['apnea_ahi'] = $row['value'] !== null ? (float) $row['value'] : null;
            }
            $nights[$day]['readings'][] = HealthHide::view($row);
        }
        $ordered = array_values($nights);
        $cut = HealthPage::slice(array_slice($ordered, $page['offset'], $page['limit'] + 1), $page['limit'], $page['offset']);

        return [
            'from' => $from,
            'to' => $to,
            'nights' => $cut['rows'],
            'limit' => $cut['limit'],
            'offset' => $cut['offset'],
            'next_cursor' => $cut['next_cursor'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function listSamples(int $userId, ?string $kind, ?string $from, ?string $to, mixed $limit, mixed $offset, mixed $cursor, bool $includeHidden): array
    {
        if ($kind !== null && $kind !== '' && !in_array($kind, array_merge(HealthKinds::KINDS, ['meal']), true)) {
            throw ValidationException::withFields(['kind' => 'Unknown sample kind.']);
        }

        return $this->listKind($userId, $kind ?? '', $from, $to, $limit, $offset, $cursor, $includeHidden, 6);
    }

    public static function context(mixed $raw): string
    {
        $text = strtolower(trim(str_replace([' ', '-'], '_', (string) $raw)));
        $text = match ($text) {
            'fasting', 'fast', 'relation_to_meal_fasting' => 'fasting',
            'pre_meal', 'premeal', 'before_meal', 'beforemeal', 'relation_to_meal_before_meal' => 'pre_meal',
            'post_meal', 'postmeal', 'after_meal', 'aftermeal', 'relation_to_meal_after_meal' => 'post_meal',
            'bedtime', 'bed' => 'bedtime',
            'random', 'general', 'relation_to_meal_general', 'relation_to_meal_unknown', '' => 'random',
            default => $text,
        };
        if (!in_array($text, self::CONTEXTS, true)) {
            throw ValidationException::withFields(['context' => 'Context must be fasting, pre_meal, post_meal, bedtime, or random.']);
        }

        return $text;
    }

    public static function contextOrRandom(mixed $raw): string
    {
        try {
            return self::context($raw);
        } catch (ValidationException) {
            return 'random';
        }
    }

    public static function source(mixed $raw): string
    {
        $source = strtolower(trim((string) $raw));
        $source = preg_replace('/[^a-z0-9_]/', '', $source) ?? '';
        if ($source === '' || strlen($source) > 32) {
            throw ValidationException::withFields(['source' => 'Source must be a short name.']);
        }

        return $source;
    }

    public static function origin(mixed $raw): ?string
    {
        if (!is_string($raw)) {
            return null;
        }
        $pkg = trim($raw);
        if ($pkg === '' || mb_strlen($pkg) > 120) {
            return null;
        }

        return $pkg;
    }

    /**
     * @return array<string, mixed>
     */
    private function listKind(int $userId, string $kind, ?string $from, ?string $to, mixed $limit, mixed $offset, mixed $cursor, bool $includeHidden, int $defaultBack): array
    {
        [$from, $to] = $this->range($from, $to, $defaultBack);
        $page = HealthPage::parse($limit, $offset, $cursor, 100, 500);
        $hidden = $includeHidden ? '' : ' AND hidden_at IS NULL';
        $kindSql = $kind === '' ? '' : ' AND kind = ?';
        $params = [$userId, $from, $to];
        if ($kind !== '') {
            $params[] = $kind;
        }
        $params[] = $page['limit'] + 1;
        $params[] = $page['offset'];
        $rows = $this->db->fetchAll(
            'SELECT id, kind, source, origin_pkg, started_at, ended_at, value, value_min, value_max, detail,
                    hidden_at, hidden_reason, revised_at, previous_value, previous_value_min
             FROM health_samples
             WHERE user_id = ?
               AND (started_at + (zone_offset_minutes * INTERVAL \'1 minute\'))::date >= ?::date
               AND (started_at + (zone_offset_minutes * INTERVAL \'1 minute\'))::date <= ?::date'
            . $kindSql . $hidden . '
             ORDER BY started_at DESC, id DESC
             LIMIT ? OFFSET ?',
            $params
        );
        $cut = HealthPage::slice($rows, $page['limit'], $page['offset']);
        $readings = [];
        foreach ($cut['rows'] as $row) {
            $detail = is_string($row['detail'] ?? null) ? json_decode((string) $row['detail'], true) : ($row['detail'] ?? []);
            $detail = is_array($detail) ? $detail : [];
            $sample = HealthHide::view($row) + [
                'ended_at' => $row['ended_at'] !== null ? (string) $row['ended_at'] : null,
                'value_max' => $row['value_max'] !== null ? (float) $row['value_max'] : null,
                'context' => isset($detail['context']) ? (string) $detail['context'] : null,
                'detail' => $detail,
            ];
            if (($row['kind'] ?? '') === 'blood_pressure') {
                $pulse = HealthLogService::pulseOf($row);
                $sample['pulse'] = $pulse;
                $sample['value_max'] = $pulse !== null ? (float) $pulse : null;
                $sample['detail']['pulse'] = $pulse;
            }
            $readings[] = $sample;
        }

        return [
            'from' => $from,
            'to' => $to,
            'readings' => $readings,
            'limit' => $cut['limit'],
            'offset' => $cut['offset'],
            'next_cursor' => $cut['next_cursor'],
        ];
    }

    /**
     * @param array<string, mixed> $detail
     */
    private function upsertSample(
        int $userId,
        string $kind,
        string $source,
        string $start,
        ?string $end,
        float $value,
        ?float $min,
        array $detail,
        string $dedupe,
        ?string $origin,
    ): void {
        $this->db->execute(
            'INSERT INTO health_samples (
                user_id, kind, source, started_at, ended_at, zone_offset_minutes, value, value_min, detail, dedupe_key, origin_pkg
             ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?::jsonb, ?, ?)
             ON CONFLICT (user_id, dedupe_key) DO UPDATE SET
                previous_value = CASE WHEN health_samples.value IS DISTINCT FROM EXCLUDED.value THEN health_samples.value ELSE health_samples.previous_value END,
                previous_value_min = CASE WHEN health_samples.value_min IS DISTINCT FROM EXCLUDED.value_min THEN health_samples.value_min ELSE health_samples.previous_value_min END,
                revised_at = CASE WHEN health_samples.value IS DISTINCT FROM EXCLUDED.value OR health_samples.value_min IS DISTINCT FROM EXCLUDED.value_min
                    THEN (now() AT TIME ZONE \'UTC\') ELSE health_samples.revised_at END,
                started_at = EXCLUDED.started_at, ended_at = EXCLUDED.ended_at, zone_offset_minutes = EXCLUDED.zone_offset_minutes,
                value = EXCLUDED.value, value_min = EXCLUDED.value_min, detail = EXCLUDED.detail,
                origin_pkg = COALESCE(EXCLUDED.origin_pkg, health_samples.origin_pkg),
                updated_at = (now() AT TIME ZONE \'UTC\')',
            [$userId, $kind, $source, $start, $end, $this->offsetOf($start), $value, $min, json_encode($detail, JSON_THROW_ON_ERROR), $dedupe, $origin]
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function one(int $userId, string $dedupe): array
    {
        $row = $this->db->fetchOne(
            'SELECT id, kind, source, origin_pkg, started_at, value, value_min, detail, hidden_at, hidden_reason, revised_at, previous_value
             FROM health_samples WHERE user_id = ? AND dedupe_key = ?',
            [$userId, $dedupe]
        ) ?? [];
        $detail = is_string($row['detail'] ?? null) ? json_decode((string) $row['detail'], true) : ($row['detail'] ?? []);

        return HealthHide::view($row) + ['context' => is_array($detail) ? ($detail['context'] ?? null) : null];
    }

    /**
     * @return array<string, mixed>
     */
    private function night(int $userId, string $day): array
    {
        $listed = $this->listSleepNights($userId, $day, $day, 10, 0, null, false);
        foreach ($listed['nights'] as $night) {
            if ($night['day'] === $day) {
                return $night;
            }
        }

        return ['day' => $day, 'snore_min' => null, 'apnea_ahi' => null];
    }

    private function reroll(int $userId, string $startedAt, int $offset): void
    {
        ($this->ingest ?? new HealthIngest($this->db, $this->clock))->reroll($userId, [HealthIngest::localDay($startedAt, $offset)]);
    }

    private function offsetOf(string $utc): int
    {
        $at = new \DateTimeImmutable($utc, new \DateTimeZone('UTC'));

        return (int) round($this->clock->timezone()->getOffset($at) / 60);
    }

    private function moment(mixed $value): string
    {
        if ($value === null || $value === '') {
            return $this->clock->utcString($this->clock->now());
        }
        try {
            return $this->clock->utcString($this->clock->parse((string) $value));
        } catch (\InvalidArgumentException $e) {
            throw ValidationException::withFields(['taken_at' => $e->getMessage()]);
        }
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function range(?string $from, ?string $to, int $back): array
    {
        $today = $this->clock->today();
        $to = $to === null || $to === '' ? $today : $to;
        $from = $from === null || $from === '' ? (new \DateTimeImmutable($to))->modify('-' . $back . ' days')->format('Y-m-d') : $from;
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) !== 1 || preg_match('/^\d{4}-\d{2}-\d{2}$/', $to) !== 1) {
            throw ValidationException::withFields(['from' => 'Use YYYY-MM-DD.']);
        }
        if ($from > $to) {
            throw ValidationException::withFields(['from' => 'The start day is after the end day.']);
        }

        return [$from, $to];
    }
}
