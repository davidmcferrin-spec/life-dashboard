<?php

declare(strict_types=1);

namespace Dashboard\Health;

use Dashboard\Brief\BriefText;
use Dashboard\DB\Database;
use Dashboard\Support\Clock;
use Dashboard\Support\ValidationException;

/**
 * Stored vitals, readiness, and manual logs.
 * Device samples come from Open Wearables. This service does not call Samsung.
 */
final class HealthService
{
    private HealthSettings $settings;

    public function __construct(private readonly Database $db, private readonly Clock $clock, ?HealthSettings $settings = null)
    {
        $this->settings = $settings ?? new HealthSettings($db);
    }

    /**
     * @return array<string, mixed>
     */
    public function status(int $userId): array
    {
        $view = $this->settings->view();
        $sync = $this->db->fetchOne(
            'SELECT last_ok_at, last_error, last_at FROM health_sync WHERE user_id = ?',
            [$userId]
        );
        $latest = $this->latestDaily($userId);

        return [
            'open_wearables' => [
                'configured'  => $view['configured'],
                'api_url'     => $view['api_url'],
                'user_id'     => $view['user_id'],
                'secret_hint' => $view['secret_hint'],
            ],
            'sync' => [
                'last_ok_at' => $sync['last_ok_at'] ?? null,
                'last_error' => $sync['last_error'] ?? null,
                'last_at'    => $sync['last_at'] ?? null,
            ],
            'latest' => $latest,
            'providers_ready' => ['samsung', 'health_connect', 'garmin', 'whoop', 'oura'],
            'primary' => 'samsung',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function readiness(int $userId, ?string $day = null): array
    {
        $day = $day === null || $day === '' ? null : $this->day($day, 'day');
        $row = $day === null ? $this->latestDaily($userId) : $this->daily($userId, $day);

        return [
            'today' => $this->clock->today(),
            'day'   => $row['day'] ?? null,
            'row'   => $row,
        ];
    }

    /**
     * @return array{sleep: list<array<string, mixed>>}
     */
    public function sleep(int $userId, string $from, string $to, mixed $limit = null, mixed $offset = null, mixed $cursor = null): array
    {
        $page = $this->metrics($userId, 'sleep', $from, $to, $limit, $offset, $cursor);

        return ['sleep' => $page['points'], 'limit' => $page['limit'], 'offset' => $page['offset'], 'next_cursor' => $page['next_cursor']];
    }

    /**
     * @return array{workouts: list<array<string, mixed>>}
     */
    public function workouts(int $userId, string $from, string $to, bool $includeSuperseded = false, mixed $limit = null, mixed $offset = null, mixed $cursor = null): array
    {
        [$from, $to] = $this->range($from, $to);
        $page = HealthPage::parse($limit, $offset, $cursor, 100, 100);
        $live = $includeSuperseded ? '' : ' AND superseded_by IS NULL';
        $rows = $this->db->fetchAll(
            'SELECT id, title, started_at, ended_at, minutes, authority, provenance,
                    sport, distance_m, elevation_m, avg_hr, zone_offset_minutes, origin_pkg,
                    superseded_by, superseded_reason
             FROM health_workouts
             WHERE user_id = ? AND hidden_at IS NULL AND CAST(started_at AS date) >= ? AND CAST(started_at AS date) <= ?' . $live . '
             ORDER BY started_at DESC, id DESC
             LIMIT ? OFFSET ?',
            [$userId, $from, $to, $page['limit'] + 1, $page['offset']]
        );
        $cut = HealthPage::slice($rows, $page['limit'], $page['offset']);
        $shown = $includeSuperseded ? $cut['rows'] : SameWorkout::once($cut['rows']);

        return [
            'workouts' => array_map(fn (array $row): array => $this->workout($row), $shown),
            'limit' => $cut['limit'],
            'offset' => $cut['offset'],
            'next_cursor' => $cut['next_cursor'],
        ];
    }

    /**
     * @return array{points: list<array<string, mixed>>}
     */
    public function metrics(int $userId, string $metric, string $from, string $to, mixed $limit = null, mixed $offset = null, mixed $cursor = null, bool $includeHidden = false): array
    {
        if ($metric !== '' && !in_array($metric, HealthKinds::METRICS, true)) {
            throw ValidationException::withFields(['metric' => 'Unknown metric.']);
        }
        [$from, $to] = $this->range($from, $to);
        $page = HealthPage::parse($limit, $offset, $cursor, 2000, 2000);
        $hidden = $includeHidden ? '' : ' AND hidden_at IS NULL';
        $rows = $this->db->fetchAll(
            'SELECT id, metric, day, value, unit, authority, provenance, note, origin_pkg, previous_value, revised_at, hidden_at
             FROM health_points
             WHERE user_id = ? AND day >= ? AND day <= ? AND (? = \'\' OR metric = ?)' . $hidden . '
             ORDER BY day DESC, metric, id DESC
             LIMIT ? OFFSET ?',
            [$userId, $from, $to, $metric, $metric, $page['limit'] + 1, $page['offset']]
        );
        $cut = HealthPage::slice($rows, $page['limit'], $page['offset']);

        return [
            'points' => array_map(fn (array $row): array => $this->point($row), $cut['rows']),
            'limit' => $cut['limit'],
            'offset' => $cut['offset'],
            'next_cursor' => $cut['next_cursor'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function brief(int $userId): array
    {
        $row = $this->db->fetchOne(
            'SELECT digest_date AS day, body, created_at FROM digests WHERE kind = \'health\' AND user_id = ? ORDER BY digest_date DESC LIMIT 1',
            [$userId]
        );
        if ($row === null) {
            return ['brief' => null];
        }

        return [
            'brief' => [
                'day'        => (string) $row['day'],
                'body'       => (string) $row['body'],
                'created_at' => (string) $row['created_at'],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function snapshot(int $userId): array
    {
        $view = $this->settings->view();
        $latest = $this->latestDaily($userId);
        $stored = $this->brief($userId)['brief'];

        return [
            'configured' => $view['configured'],
            'today'      => $this->clock->today(),
            'stored'     => $latest !== null || $stored !== null,
            'day'        => $latest['day'] ?? ($stored['day'] ?? null),
            'row'        => $latest,
            'brief'      => $stored['body'] ?? null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function sync(int $userId): array
    {
        $connection = $this->settings->connection();
        if ($connection === null) {
            return [
                'connected' => false,
                'detail'    => 'Open Wearables is not connected. Add the URL, API key, and user id in Settings.',
            ];
        }
        $end = $this->clock->today();
        $start = (new \DateTimeImmutable($end))->modify('-6 days')->format('Y-m-d');
        $pulled = (new OpenWearables($connection['base'], $connection['token']))->pull(
            $connection['user_id'],
            $start,
            $end,
            gmdate('Y-m-d H:i:s')
        );
        $this->store($userId, $pulled['points'], $pulled['workouts']);
        $error = $pulled['errors'] === [] ? null : implode(' ', $pulled['errors']);
        $this->rememberSync($userId, $error);

        return [
            'connected' => true,
            'ok'        => $error === null,
            'from'      => $start,
            'to'        => $end,
            'points'    => count($pulled['points']),
            'workouts'  => count($pulled['workouts']),
            'error'     => $error,
            'latest'    => $this->latestDaily($userId),
        ];
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function logWorkout(int $userId, array $input): array
    {
        $title = trim((string) ($input['title'] ?? ''));
        if ($title === '' || mb_strlen($title) > 80) {
            throw ValidationException::withFields(['title' => 'Title must be 1–80 characters.']);
        }
        $minutes = $input['minutes'] ?? null;
        if (!is_numeric($minutes) || (float) $minutes <= 0 || (float) $minutes > 1440) {
            throw ValidationException::withFields(['minutes' => 'Minutes must be between 0 and 1440.']);
        }
        $notes = $this->note($input['notes'] ?? $input['note'] ?? null);
        $source = HealthReadings::source($input['source'] ?? $input['authority'] ?? 'manual');
        $authority = $source === 'manual' ? 'manual' : Authority::fromProvider($source);
        $origin = HealthReadings::origin($input['origin_pkg'] ?? $input['origin'] ?? null);
        $sport = trim((string) ($input['type'] ?? $input['sport'] ?? ''));
        $sport = $sport === '' ? null : mb_substr(preg_replace('/[^a-z0-9_]/', '_', strtolower($sport)) ?? $sport, 0, 32);
        $distance = $input['distance_m'] ?? $input['distance'] ?? null;
        if ($distance !== null && $distance !== '' && (!is_numeric($distance) || (float) $distance < 0 || (float) $distance > 500000)) {
            throw ValidationException::withFields(['distance_m' => 'Distance must be from 0 to 500000 meters.']);
        }
        $distanceM = ($distance === null || $distance === '') ? null : round((float) $distance, 1);
        $kcal = $input['calories'] ?? $input['kcal'] ?? null;
        if ($kcal !== null && $kcal !== '' && (!is_numeric($kcal) || (float) $kcal < 0 || (float) $kcal > 20000)) {
            throw ValidationException::withFields(['calories' => 'Calories must be from 0 to 20000.']);
        }
        $started = $this->workoutInstant($input['start'] ?? $input['started_at'] ?? null);
        $ended = $this->workoutInstant($input['end'] ?? $input['ended_at'] ?? null);
        $day = $this->optionalDay($input['day'] ?? null);
        if ($started === null) {
            $started = $day . ' 12:00:00';
        } else {
            $day = $this->clock->localDateOf(new \DateTimeImmutable($started, new \DateTimeZone('UTC')));
        }
        if ($ended === null) {
            $ended = gmdate('Y-m-d H:i:s', strtotime($started . ' UTC') + (int) round((float) $minutes * 60));
        }
        if ($ended <= $started) {
            throw ValidationException::withFields(['end' => 'The end must be after the start.']);
        }
        $external = trim((string) ($input['external_id'] ?? $input['id'] ?? ''));
        $sampleKey = substr($source . ':exercise:' . ($external !== '' ? $external : hash('sha256', $started . '|' . mb_strtolower($title) . '|' . $minutes)), 0, 160);
        // Manual logs without an id keep the pre-batch key so a re-log updates the stored row.
        $legacyManual = $source === 'manual' && $external === '';
        $dedupe = HealthIngest::workoutKey($source, $external !== '' ? $external : null, $sampleKey, $day, $title, $minutes);
        $existing = $this->db->fetchOne(
            'SELECT id FROM health_workouts WHERE user_id = ? AND dedupe_key = ?',
            [$userId, $dedupe]
        );
        $hadSample = $this->db->fetchScalar(
            'SELECT id FROM health_samples WHERE user_id = ? AND dedupe_key = ?',
            [$userId, $sampleKey]
        );
        $skipSample = $legacyManual && $existing !== null && $hadSample === null;
        $provenance = $authority === 'manual' ? $this->manualProvenance($notes) : [
            'provider' => $source,
            'source' => $source,
            'observed_at' => $started,
            'ingested_at' => gmdate('Y-m-d H:i:s'),
        ];
        if ($notes !== null) {
            $provenance['note'] = $notes;
        }
        if ($origin !== null) {
            $provenance['origin_pkg'] = $origin;
        }
        if ($kcal !== null && $kcal !== '') {
            $provenance['calories'] = round((float) $kcal, 1);
        }
        $this->db->execute(
            'INSERT INTO health_workouts (user_id, title, started_at, ended_at, minutes, authority, provenance, dedupe_key, sport, distance_m, origin_pkg)
             VALUES (?, ?, ?, ?, ?, ?, ?::jsonb, ?, ?, ?, ?)
             ON CONFLICT (user_id, dedupe_key) DO UPDATE
             SET title = EXCLUDED.title, started_at = EXCLUDED.started_at, ended_at = EXCLUDED.ended_at,
                 minutes = EXCLUDED.minutes, authority = EXCLUDED.authority, provenance = EXCLUDED.provenance,
                 sport = EXCLUDED.sport, distance_m = EXCLUDED.distance_m, origin_pkg = EXCLUDED.origin_pkg',
            [$userId, $title, $started, $ended, round((float) $minutes, 2), $authority, json_encode($provenance, JSON_THROW_ON_ERROR), $dedupe, $sport, $distanceM, $origin]
        );
        $detail = [
            'title' => $title,
            'exercise_type' => $sport ?? 'other',
            'duration_min' => round((float) $minutes, 2),
        ];
        if ($notes !== null) {
            $detail['notes'] = $notes;
        }
        if ($origin !== null) {
            $detail['origin_pkg'] = $origin;
        }
        $detail['key_minutes'] = $minutes;
        $detail['workout_dedupe'] = $dedupe;
        if (!$skipSample) {
            $this->db->execute(
                'INSERT INTO health_samples (user_id, kind, source, external_id, started_at, ended_at, zone_offset_minutes, value, detail, dedupe_key, origin_pkg)
                 VALUES (?, \'exercise\', ?, ?, ?, ?, ?, ?, ?::jsonb, ?, ?)
                 ON CONFLICT (user_id, dedupe_key) DO UPDATE SET
                    previous_value = CASE WHEN health_samples.value IS DISTINCT FROM EXCLUDED.value THEN health_samples.value ELSE health_samples.previous_value END,
                    revised_at = CASE WHEN health_samples.value IS DISTINCT FROM EXCLUDED.value THEN (now() AT TIME ZONE \'UTC\') ELSE health_samples.revised_at END,
                    started_at = EXCLUDED.started_at, ended_at = EXCLUDED.ended_at, value = EXCLUDED.value,
                    detail = EXCLUDED.detail, origin_pkg = EXCLUDED.origin_pkg, updated_at = (now() AT TIME ZONE \'UTC\')',
                [$userId, $source, $external !== '' ? $external : null, $started, $ended, (int) round($this->clock->timezone()->getOffset(new \DateTimeImmutable($started, new \DateTimeZone('UTC'))) / 60), round((float) $minutes, 2), json_encode($detail, JSON_THROW_ON_ERROR), $sampleKey, $origin]
            );
            (new HealthIngest($this->db, $this->clock, $this))->reroll($userId, [$day]);
        }
        $row = $this->db->fetchOne(
            'SELECT id, title, started_at, ended_at, minutes, authority, provenance, sport, distance_m, origin_pkg FROM health_workouts WHERE user_id = ? AND dedupe_key = ?',
            [$userId, $dedupe]
        );

        return ['workout' => $this->workout($row ?? [])];
    }

    private function workoutInstant(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        try {
            return $this->clock->utcString($this->clock->parse((string) $value));
        } catch (\InvalidArgumentException $e) {
            throw ValidationException::withFields(['start' => $e->getMessage()]);
        }
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function logMeal(int $userId, array $input): array
    {
        $note = $this->note($input['note'] ?? null);
        if ($note === null) {
            throw ValidationException::withFields(['note' => 'Describe the meal.']);
        }
        $calories = $input['calories'] ?? null;
        if ($calories !== null && $calories !== '' && (!is_numeric($calories) || (float) $calories < 0 || (float) $calories > 20000)) {
            throw ValidationException::withFields(['calories' => 'Calories must be from 0 to 20000, or empty.']);
        }
        $value = ($calories === null || $calories === '') ? null : round((float) $calories, 1);
        $day = $this->optionalDay($input['day'] ?? null);
        $source = HealthReadings::source($input['source'] ?? $input['authority'] ?? 'manual');
        $authority = $source === 'manual' ? 'manual' : Authority::fromProvider($source);
        $dedupe = $source . ':meal:' . hash('sha256', $day . '|' . mb_strtolower($note) . '|' . ($value ?? ''));
        $provenance = $authority === 'manual' ? $this->manualProvenance(null) : ['provider' => $source, 'source' => $source];
        $this->putPoint($userId, 'meal', $day, $value, $value === null ? 'note' : 'kcal', $authority, $note, $dedupe, $provenance);

        return ['meal' => $this->point($this->findPoint($userId, $dedupe))];
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function logBody(int $userId, array $input): array
    {
        $weight = $input['weight_lb'] ?? null;
        if (!is_numeric($weight) || (float) $weight <= 0 || (float) $weight > 1500) {
            throw ValidationException::withFields(['weight_lb' => 'Weight must be a number of pounds.']);
        }
        $day = $this->optionalDay($input['day'] ?? null);
        $note = $this->note($input['note'] ?? null);
        $source = HealthReadings::source($input['source'] ?? $input['authority'] ?? 'manual');
        $authority = $source === 'manual' ? 'manual' : Authority::fromProvider($source);
        $origin = HealthReadings::origin($input['origin_pkg'] ?? $input['origin'] ?? null);
        $dedupe = $source . ':body:' . $day;
        $provenance = $authority === 'manual' ? $this->manualProvenance(null) : ['provider' => $source, 'source' => $source];
        if ($origin !== null) {
            $provenance['origin_pkg'] = $origin;
        }
        $this->putPoint($userId, 'body', $day, round((float) $weight, 2), 'lb', $authority, $note, $dedupe, $provenance, $origin);
        $this->rebuildDays($userId, [$day]);
        $this->refreshBrief($userId, $day);

        return ['body' => $this->point($this->findPoint($userId, $dedupe))];
    }

    /**
     * @param list<array<string, mixed>> $points
     * @param list<array<string, mixed>> $workouts
     */
    public function store(int $userId, array $points, array $workouts): void
    {
        $this->db->transaction(function () use ($userId, $points, $workouts): void {
            $days = [];
            foreach ($points as $point) {
                $this->putPoint(
                    $userId,
                    (string) $point['metric'],
                    (string) $point['day'],
                    isset($point['value']) ? (float) $point['value'] : null,
                    (string) $point['unit'],
                    (string) $point['authority'],
                    $point['note'] ?? null,
                    (string) $point['dedupe_key'],
                    is_array($point['provenance'] ?? null) ? $point['provenance'] : [],
                    isset($point['origin_pkg']) && is_string($point['origin_pkg']) ? $point['origin_pkg'] : null
                );
                $days[(string) $point['day']] = true;
            }
            foreach ($workouts as $workout) {
                $this->db->execute(
                    'INSERT INTO health_workouts (
                        user_id, title, started_at, ended_at, minutes, authority, provenance, dedupe_key,
                        sport, distance_m, elevation_m, avg_hr, zone_offset_minutes
                     ) VALUES (?, ?, ?, ?, ?, ?, ?::jsonb, ?, ?, ?, ?, ?, ?)
                     ON CONFLICT (user_id, dedupe_key) DO UPDATE
                     SET title = EXCLUDED.title, started_at = EXCLUDED.started_at, ended_at = EXCLUDED.ended_at,
                         minutes = EXCLUDED.minutes, authority = EXCLUDED.authority, provenance = EXCLUDED.provenance,
                         sport = EXCLUDED.sport, distance_m = EXCLUDED.distance_m, elevation_m = EXCLUDED.elevation_m,
                         avg_hr = EXCLUDED.avg_hr, zone_offset_minutes = EXCLUDED.zone_offset_minutes',
                    [
                        $userId,
                        (string) $workout['title'],
                        (string) $workout['started_at'],
                        $workout['ended_at'] ?? null,
                        $workout['minutes'] ?? null,
                        (string) $workout['authority'],
                        json_encode($workout['provenance'] ?? new \stdClass(), JSON_THROW_ON_ERROR),
                        (string) $workout['dedupe_key'],
                        $workout['sport'] ?? null,
                        $workout['distance_m'] ?? null,
                        $workout['elevation_m'] ?? null,
                        $workout['avg_hr'] ?? null,
                        $workout['zone_offset_minutes'] ?? null,
                    ]
                );
            }
            if ($days !== []) {
                $this->rebuildDays($userId, array_keys($days));
            }
        });
    }

    /**
     * @param list<string> $days
     */
    public function rebuildDays(int $userId, array $days): void
    {
        if ($days === []) {
            return;
        }
        sort($days);
        $start = $days[0];
        $end = $days[count($days) - 1];
        $rows = $this->db->fetchAll(
            'SELECT metric, day, value, authority FROM health_points
             WHERE user_id = ? AND day >= ? AND day <= ? AND metric IN (\'sleep\', \'hrv\', \'resting_hr\', \'steps\')
               AND value IS NOT NULL AND hidden_at IS NULL',
            [$userId, $start, $end]
        );
        $prior = $this->db->fetchAll(
            'SELECT day, hrv_ms FROM health_daily
             WHERE user_id = ? AND hrv_ms IS NOT NULL AND day < ?
             ORDER BY day DESC LIMIT 14',
            [$userId, $start]
        );
        $prior = array_reverse($prior);
        $points = [];
        foreach ($rows as $row) {
            $points[] = [
                'metric'    => (string) $row['metric'],
                'day'       => (string) $row['day'],
                'value'     => (float) $row['value'],
                'authority' => (string) $row['authority'],
            ];
        }
        $history = [];
        foreach ($prior as $row) {
            $history[] = ['day' => (string) $row['day'], 'hrv_ms' => (float) $row['hrv_ms']];
        }
        $rolled = DailyRollup::days($points, $history);
        foreach ($days as $day) {
            $row = $rolled[$day] ?? null;
            if ($row === null) {
                continue;
            }
            $this->db->execute(
                'INSERT INTO health_daily (
                    user_id, day, sleep_minutes, hrv_ms, resting_hr, steps,
                    readiness_score, readiness_confidence,
                    sleep_authority, hrv_authority, resting_authority, steps_authority
                 ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                 ON CONFLICT (user_id, day) DO UPDATE SET
                    sleep_minutes = EXCLUDED.sleep_minutes,
                    hrv_ms = EXCLUDED.hrv_ms,
                    resting_hr = EXCLUDED.resting_hr,
                    steps = EXCLUDED.steps,
                    readiness_score = EXCLUDED.readiness_score,
                    readiness_confidence = EXCLUDED.readiness_confidence,
                    sleep_authority = EXCLUDED.sleep_authority,
                    hrv_authority = EXCLUDED.hrv_authority,
                    resting_authority = EXCLUDED.resting_authority,
                    steps_authority = EXCLUDED.steps_authority,
                    updated_at = (now() AT TIME ZONE \'UTC\')',
                [
                    $userId,
                    $day,
                    $row['sleep_minutes'],
                    $row['hrv_ms'],
                    $row['resting_hr'],
                    $row['steps'],
                    $row['readiness_score'],
                    $row['readiness_confidence'],
                    $row['sleep_authority'],
                    $row['hrv_authority'],
                    $row['resting_authority'],
                    $row['steps_authority'],
                ]
            );
            $this->refreshBrief($userId, $day);
        }
        $this->rebuildWeightAndExtras($userId, $days);
    }

    /**
     * @param list<string> $days
     */
    private function rebuildWeightAndExtras(int $userId, array $days): void
    {
        $metrics = array_merge(['body'], HealthKinds::extraMetrics());
        $metricPlace = implode(',', array_fill(0, count($metrics), '?'));
        $dayPlace = implode(',', array_fill(0, count($days), '?'));
        $rows = $this->db->fetchAll(
            "SELECT id, metric, day, value, unit, authority
             FROM health_points
             WHERE user_id = ? AND day IN ({$dayPlace}) AND value IS NOT NULL AND hidden_at IS NULL
               AND metric IN ({$metricPlace})
             ORDER BY day, metric, id",
            array_merge([$userId], $days, $metrics)
        );
        $winners = [];
        foreach ($rows as $row) {
            $day = (string) $row['day'];
            $metric = (string) $row['metric'];
            if (!isset($winners[$day][$metric]) || Authority::beats($metric, (string) $row['authority'], (string) $winners[$day][$metric]['authority'])) {
                $winners[$day][$metric] = $row;
            }
        }
        foreach ($days as $day) {
            $body = $winners[$day]['body'] ?? null;
            $weightKg = null;
            $weightAuth = null;
            if ($body !== null) {
                $lb = (float) $body['value'];
                $unit = strtolower((string) $body['unit']);
                $weightKg = $unit === 'kg' ? $lb : round($lb / HealthCanonical::LB_PER_KG, 3);
                $weightAuth = (string) $body['authority'];
            }
            $extras = [];
            foreach (HealthKinds::extraMetrics() as $metric) {
                if (isset($winners[$day][$metric])) {
                    $extras[$metric] = (float) $winners[$day][$metric]['value'];
                }
            }
            $this->db->execute(
                'INSERT INTO health_daily (user_id, day, weight_kg, weight_authority, extras)
                 VALUES (?, ?, ?, ?, ?::jsonb)
                 ON CONFLICT (user_id, day) DO UPDATE SET
                    weight_kg = EXCLUDED.weight_kg,
                    weight_authority = EXCLUDED.weight_authority,
                    extras = EXCLUDED.extras,
                    updated_at = (now() AT TIME ZONE \'UTC\')',
                [
                    $userId,
                    $day,
                    $weightKg,
                    $weightAuth,
                    json_encode($extras === [] ? new \stdClass() : $extras, JSON_THROW_ON_ERROR),
                ]
            );
        }
    }

    private function refreshBrief(int $userId, string $day): void
    {
        $row = $this->daily($userId, $day);
        $body = BriefText::health($day, $row, $this->clock->today());
        $weight = $this->db->fetchOne(
            'SELECT value, authority FROM health_points
             WHERE user_id = ? AND day = ? AND metric = \'body\' AND value IS NOT NULL
             ORDER BY id DESC LIMIT 1',
            [$userId, $day]
        );
        if ($weight !== null) {
            $body .= ' Body weight ' . $weight['value'] . ' lb (' . $weight['authority'] . ').';
        }
        $this->db->execute(
            'INSERT INTO digests (user_id, source, title, digest_date, items, kind, body)
             VALUES (?, \'health\', \'Health brief\', ?, \'[]\'::jsonb, \'health\', ?)
             ON CONFLICT (user_id, digest_date) WHERE kind = \'health\' DO UPDATE
             SET body = EXCLUDED.body, updated_at = (now() AT TIME ZONE \'UTC\')',
            [$userId, $day, $body]
        );
    }

    /**
     * @param array<string, mixed> $provenance
     */
    private function putPoint(
        int $userId,
        string $metric,
        string $day,
        ?float $value,
        string $unit,
        string $authority,
        ?string $note,
        string $dedupe,
        array $provenance,
        ?string $origin = null,
    ): void {
        $this->db->execute(
            'INSERT INTO health_points (user_id, metric, day, value, unit, authority, provenance, note, dedupe_key, origin_pkg)
             VALUES (?, ?, ?, ?, ?, ?, ?::jsonb, ?, ?, ?)
             ON CONFLICT (user_id, dedupe_key) DO UPDATE SET
                previous_value = CASE WHEN health_points.value IS DISTINCT FROM EXCLUDED.value THEN health_points.value ELSE health_points.previous_value END,
                revised_at = CASE WHEN health_points.value IS DISTINCT FROM EXCLUDED.value THEN (now() AT TIME ZONE \'UTC\') ELSE health_points.revised_at END,
                value = EXCLUDED.value, unit = EXCLUDED.unit, authority = EXCLUDED.authority,
                provenance = EXCLUDED.provenance, note = EXCLUDED.note,
                origin_pkg = COALESCE(EXCLUDED.origin_pkg, health_points.origin_pkg)',
            [
                $userId,
                $metric,
                $day,
                $value,
                $unit,
                $authority,
                json_encode($provenance === [] ? new \stdClass() : $provenance, JSON_THROW_ON_ERROR),
                $note,
                $dedupe,
                $origin,
            ]
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function findPoint(int $userId, string $dedupe): array
    {
        $row = $this->db->fetchOne(
            'SELECT id, metric, day, value, unit, authority, provenance, note, origin_pkg, previous_value, revised_at, hidden_at
             FROM health_points WHERE user_id = ? AND dedupe_key = ?',
            [$userId, $dedupe]
        );

        return $row ?? [];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function latestDaily(int $userId): ?array
    {
        $row = $this->db->fetchOne(
            'SELECT day, sleep_minutes, hrv_ms, resting_hr, steps, readiness_score, readiness_confidence,
                    sleep_authority, hrv_authority, resting_authority, steps_authority,
                    sleep_deep_min, sleep_light_min, sleep_rem_min, sleep_awake_min, weight_kg, weight_authority, extras
             FROM health_daily WHERE user_id = ? ORDER BY day DESC LIMIT 1',
            [$userId]
        );

        return $row === null ? null : $this->dailyRow($row);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function daily(int $userId, string $day): ?array
    {
        $row = $this->db->fetchOne(
            'SELECT day, sleep_minutes, hrv_ms, resting_hr, steps, readiness_score, readiness_confidence,
                    sleep_authority, hrv_authority, resting_authority, steps_authority,
                    sleep_deep_min, sleep_light_min, sleep_rem_min, sleep_awake_min, weight_kg, weight_authority, extras
             FROM health_daily WHERE user_id = ? AND day = ?',
            [$userId, $day]
        );

        return $row === null ? null : $this->dailyRow($row);
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function dailyRow(array $row): array
    {
        return [
            'day'                   => (string) $row['day'],
            'sleep_minutes'         => $row['sleep_minutes'] !== null ? (float) $row['sleep_minutes'] : null,
            'hrv_ms'                => $row['hrv_ms'] !== null ? (float) $row['hrv_ms'] : null,
            'resting_hr'            => $row['resting_hr'] !== null ? (float) $row['resting_hr'] : null,
            'steps'                 => $row['steps'] !== null ? (float) $row['steps'] : null,
            'readiness_score'       => $row['readiness_score'] !== null ? (int) $row['readiness_score'] : null,
            'readiness_confidence'  => (float) $row['readiness_confidence'],
            'sleep_authority'       => $row['sleep_authority'] !== null ? (string) $row['sleep_authority'] : null,
            'hrv_authority'         => $row['hrv_authority'] !== null ? (string) $row['hrv_authority'] : null,
            'resting_authority'     => $row['resting_authority'] !== null ? (string) $row['resting_authority'] : null,
            'steps_authority'       => $row['steps_authority'] !== null ? (string) $row['steps_authority'] : null,
            'sleep_deep_min'        => isset($row['sleep_deep_min']) && $row['sleep_deep_min'] !== null ? (float) $row['sleep_deep_min'] : null,
            'sleep_light_min'       => isset($row['sleep_light_min']) && $row['sleep_light_min'] !== null ? (float) $row['sleep_light_min'] : null,
            'sleep_rem_min'         => isset($row['sleep_rem_min']) && $row['sleep_rem_min'] !== null ? (float) $row['sleep_rem_min'] : null,
            'sleep_awake_min'       => isset($row['sleep_awake_min']) && $row['sleep_awake_min'] !== null ? (float) $row['sleep_awake_min'] : null,
            'weight_kg'             => isset($row['weight_kg']) && $row['weight_kg'] !== null ? (float) $row['weight_kg'] : null,
            'weight_authority'      => isset($row['weight_authority']) && $row['weight_authority'] !== null ? (string) $row['weight_authority'] : null,
            'extras'                => self::extras($row['extras'] ?? null),
        ];
    }

    /**
     * @return array<string, float>
     */
    private static function extras(mixed $raw): array
    {
        $decoded = is_string($raw) ? json_decode($raw, true) : $raw;
        if (!is_array($decoded)) {
            return [];
        }
        $out = [];
        foreach ($decoded as $key => $value) {
            if (is_string($key) && is_numeric($value)) {
                $out[$key] = (float) $value;
            }
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function point(array $row): array
    {
        $provenance = is_string($row['provenance'] ?? null) ? json_decode((string) $row['provenance'], true) : ($row['provenance'] ?? []);

        return [
            'id'         => (int) ($row['id'] ?? 0),
            'metric'     => (string) ($row['metric'] ?? ''),
            'day'        => (string) ($row['day'] ?? ''),
            'value'      => isset($row['value']) && $row['value'] !== null ? (float) $row['value'] : null,
            'unit'       => (string) ($row['unit'] ?? ''),
            'authority'  => (string) ($row['authority'] ?? ''),
            'provenance' => is_array($provenance) ? $provenance : [],
            'from'       => self::from($row, $provenance),
            'note'       => isset($row['note']) && $row['note'] !== null ? (string) $row['note'] : null,
            'origin_pkg' => isset($row['origin_pkg']) && $row['origin_pkg'] !== null ? (string) $row['origin_pkg'] : (is_array($provenance) ? ($provenance['origin_pkg'] ?? null) : null),
            'previous_value' => isset($row['previous_value']) && $row['previous_value'] !== null ? (float) $row['previous_value'] : null,
            'revised_at' => isset($row['revised_at']) && $row['revised_at'] !== null ? (string) $row['revised_at'] : null,
            'hidden' => ($row['hidden_at'] ?? null) !== null,
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function workout(array $row): array
    {
        $provenance = is_string($row['provenance'] ?? null) ? json_decode((string) $row['provenance'], true) : ($row['provenance'] ?? []);

        return [
            'id'         => (int) ($row['id'] ?? 0),
            'title'      => (string) ($row['title'] ?? ''),
            'started_at' => (string) ($row['started_at'] ?? ''),
            'ended_at'   => isset($row['ended_at']) && $row['ended_at'] !== null ? (string) $row['ended_at'] : null,
            'minutes'    => isset($row['minutes']) && $row['minutes'] !== null ? (float) $row['minutes'] : null,
            'authority'  => (string) ($row['authority'] ?? ''),
            'sport'      => isset($row['sport']) && $row['sport'] !== null ? (string) $row['sport'] : null,
            'distance_m' => isset($row['distance_m']) && $row['distance_m'] !== null ? (float) $row['distance_m'] : null,
            'elevation_m'=> isset($row['elevation_m']) && $row['elevation_m'] !== null ? (float) $row['elevation_m'] : null,
            'avg_hr'     => isset($row['avg_hr']) && $row['avg_hr'] !== null ? (float) $row['avg_hr'] : null,
            'origin_pkg' => isset($row['origin_pkg']) && $row['origin_pkg'] !== null ? (string) $row['origin_pkg'] : null,
            'from' => self::from($row, $provenance),
            'superseded_by' => isset($row['superseded_by']) && $row['superseded_by'] !== null ? (int) $row['superseded_by'] : null,
            'provenance' => is_array($provenance) ? $provenance : [],
        ];
    }

    /** @param array<string, mixed> $row */
    private static function from(array $row, mixed $provenance): ?string
    {
        $provenance = is_array($provenance) ? $provenance : [];

        return HealthSources::name($row['authority'] ?? null, $row['origin_pkg'] ?? $provenance['origin_pkg'] ?? null)
            ?? HealthSources::name(is_string($provenance['provider'] ?? null) ? $provenance['provider'] : null);
    }

    /**
     * @return array<string, mixed>
     */
    private function manualProvenance(?string $note): array
    {
        $out = [
            'provider'    => 'manual',
            'source'      => 'life-dashboard',
            'observed_at' => gmdate('Y-m-d H:i:s'),
            'ingested_at' => gmdate('Y-m-d H:i:s'),
        ];
        if ($note !== null) {
            $out['note'] = $note;
        }

        return $out;
    }

    private function rememberSync(int $userId, ?string $error): void
    {
        $existing = $this->db->fetchOne('SELECT user_id, last_ok_at FROM health_sync WHERE user_id = ?', [$userId]);
        $okAt = $error === null ? gmdate('Y-m-d H:i:s') : ($existing['last_ok_at'] ?? null);
        if ($existing === null) {
            $this->db->execute(
                'INSERT INTO health_sync (user_id, last_ok_at, last_error, last_at) VALUES (?, ?, ?, (now() AT TIME ZONE \'UTC\'))',
                [$userId, $okAt, $error]
            );
            return;
        }
        $this->db->execute(
            'UPDATE health_sync SET last_ok_at = ?, last_error = ?, last_at = (now() AT TIME ZONE \'UTC\') WHERE user_id = ?',
            [$okAt, $error, $userId]
        );
    }

    private function note(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        $text = trim((string) $value);
        if ($text === '') {
            return null;
        }
        if (mb_strlen($text) > 500) {
            throw ValidationException::withFields(['note' => 'Keep the note under 500 characters.']);
        }

        return $text;
    }

    private function optionalDay(mixed $value): string
    {
        if ($value === null || $value === '') {
            return $this->clock->today();
        }

        return $this->day($value, 'day');
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function range(string $from, string $to): array
    {
        if ($from === '' && $to === '') {
            $to = $this->clock->today();
            $from = (new \DateTimeImmutable($to))->modify('-6 days')->format('Y-m-d');
        }
        $from = $this->day($from, 'from');
        $to = $this->day($to, 'to');
        if ($from > $to) {
            throw ValidationException::withFields(['from' => 'The start day is after the end day.']);
        }

        return [$from, $to];
    }

    private function day(mixed $value, string $field): string
    {
        $text = trim((string) $value);
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $text) !== 1) {
            throw ValidationException::withFields([$field => 'Use YYYY-MM-DD.']);
        }

        return $text;
    }
}
