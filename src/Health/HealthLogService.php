<?php

declare(strict_types=1);

namespace Dashboard\Health;

use Dashboard\Audit\AuditLog;
use Dashboard\DB\Database;
use Dashboard\Support\Clock;
use Dashboard\Support\NotFoundException;
use Dashboard\Support\ValidationException;

/**
 * Blood pressure, medicines, and appointments for one user. Meals are in MealLog.
 * Device samples stay in HealthService. These rows are what a person logs.
 */
final class HealthLogService
{
    private const ARMS = ['left', 'right'];

    private const POSITIONS = ['sitting', 'standing', 'lying'];

    private const APPOINTMENT_STATUS = ['scheduled', 'completed', 'cancelled', 'missed'];

    /** Pulse is detail.pulse, or value_max when that is a real pulse rather than a copied systolic. */
    private const PULSE_SQL = 'CASE
        WHEN jsonb_typeof(detail->\'pulse\') = \'number\' THEN (detail->>\'pulse\')::double precision
        WHEN jsonb_typeof(detail->\'pulse\') = \'string\' AND (detail->>\'pulse\') ~ \'^[0-9]+$\' THEN (detail->>\'pulse\')::double precision
        WHEN source = \'manual\' AND value_max IS NOT NULL THEN value_max
        WHEN value_max IS NOT NULL AND value IS NOT NULL AND value_max <> value THEN value_max
        ELSE NULL
    END';

    public function __construct(
        private readonly Database $db,
        private readonly Clock $clock,
    ) {}

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function logBloodPressure(int $userId, array $input): array
    {
        $systolic = $this->whole($input['systolic'] ?? null, 50, 300, 'systolic');
        $diastolic = $this->whole($input['diastolic'] ?? null, 30, 200, 'diastolic');
        if ($systolic <= $diastolic) {
            throw ValidationException::withFields(['systolic' => 'Systolic must be higher than diastolic.']);
        }
        $pulse = $this->optionalWhole($input['pulse'] ?? null, 20, 250, 'pulse');
        $taken = $this->moment($input['taken_at'] ?? null, 'taken_at', true);
        $arm = $this->choice($input['arm'] ?? null, self::ARMS, 'arm');
        $position = $this->choice($input['position'] ?? null, self::POSITIONS, 'position');
        $notes = $this->optionalText($input['notes'] ?? null, 500, 'notes');
        $created = $this->clock->utcString($this->clock->now());
        $source = HealthReadings::source($input['source'] ?? $input['authority'] ?? 'manual');
        $origin = HealthReadings::origin($input['origin_pkg'] ?? $input['origin'] ?? null);
        $external = trim((string) ($input['external_id'] ?? ''));
        $dedupe = $external !== ''
            ? HealthIngest::dedupeKey($source, 'blood_pressure', $taken, $external)
            : $source . ':bp:' . $userId . ':' . $taken . ':' . ($source === 'manual' ? bin2hex(random_bytes(4)) : '');
        $detail = [
            'systolic' => $systolic,
            'diastolic' => $diastolic,
            'pulse' => $pulse,
            'arm' => $arm,
            'position' => $position,
            'notes' => $notes,
            'created_at' => $created,
        ];
        [$pulse, $detail] = $this->keepBloodPressureEdits($userId, $dedupe, $pulse, $detail);
        $id = $this->db->fetchScalar(
            'INSERT INTO health_samples (user_id, kind, source, started_at, zone_offset_minutes, value, value_min, value_max, detail, dedupe_key, origin_pkg)
             VALUES (?, \'blood_pressure\', ?, ?, ?, ?, ?, ?, ?::jsonb, ?, ?)
             ON CONFLICT (user_id, dedupe_key) DO UPDATE SET
                previous_value = CASE WHEN health_samples.value IS DISTINCT FROM EXCLUDED.value THEN health_samples.value ELSE health_samples.previous_value END,
                previous_value_min = CASE WHEN health_samples.value_min IS DISTINCT FROM EXCLUDED.value_min THEN health_samples.value_min ELSE health_samples.previous_value_min END,
                previous_value_max = CASE WHEN health_samples.value_max IS DISTINCT FROM EXCLUDED.value_max THEN health_samples.value_max ELSE health_samples.previous_value_max END,
                revised_at = CASE WHEN health_samples.value IS DISTINCT FROM EXCLUDED.value OR health_samples.value_min IS DISTINCT FROM EXCLUDED.value_min
                    OR health_samples.value_max IS DISTINCT FROM EXCLUDED.value_max
                    THEN (now() AT TIME ZONE \'UTC\') ELSE health_samples.revised_at END,
                value = EXCLUDED.value, value_min = EXCLUDED.value_min, value_max = EXCLUDED.value_max,
                detail = EXCLUDED.detail, origin_pkg = COALESCE(EXCLUDED.origin_pkg, health_samples.origin_pkg),
                updated_at = (now() AT TIME ZONE \'UTC\')
             RETURNING id',
            [
                $userId,
                $source,
                $taken,
                (int) round($this->clock->timezone()->getOffset($this->clock->parse($taken . 'Z')) / 60),
                $systolic,
                $diastolic,
                $pulse,
                json_encode($detail, JSON_THROW_ON_ERROR),
                $dedupe,
                $origin,
            ]
        );
        $day = $this->clock->localDateOf($this->clock->parse($taken . 'Z'));
        if ($source === 'manual') {
            $latest = $this->latestReadingOn($userId, $day);
            $canonical = new HealthCanonical($this->db, $this->clock);
            $canonical->put($userId, 'bp_sys', $day, (float) $latest['systolic'], 'mmHg');
            $canonical->put($userId, 'bp_dia', $day, (float) $latest['diastolic'], 'mmHg');
        } else {
            (new HealthIngest($this->db, $this->clock))->reroll($userId, [$day]);
        }

        return ['reading' => $this->reading($this->mustReading($userId, (int) $id))];
    }

    /**
     * Set or clear pulse, and optionally arm, position, and notes, on one reading.
     * dry_run defaults to true and writes nothing.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function updateBloodPressure(int $userId, int $id, array $input, string $actor = 'user', ?string $tool = 'update_blood_pressure'): array
    {
        $dry = !array_key_exists('dry_run', $input) || !in_array($input['dry_run'], [false, 0, '0', 'false'], true);
        if ($dry) {
            $row = $this->mustReading($userId, $id);
            $current = $this->reading($row);

            return [
                'dry_run' => true,
                'reading' => $current,
                'proposed' => $this->proposedBloodPressure($current, $input),
            ];
        }

        return $this->db->transaction(function () use ($userId, $id, $input, $actor, $tool): array {
            $row = $this->mustReading($userId, $id, true);
            $current = $this->reading($row);
            $next = $this->proposedBloodPressure($current, $input);
            $detail = $this->detail($row);
            $detail['systolic'] = $current['systolic'];
            $detail['diastolic'] = $current['diastolic'];
            $detail['pulse'] = $next['pulse'];
            $detail['arm'] = $next['arm'];
            $detail['position'] = $next['position'];
            $detail['notes'] = $next['notes'];
            $detail['previous'] = [
                'pulse' => $current['pulse'],
                'arm' => $current['arm'],
                'position' => $current['position'],
                'notes' => $current['notes'],
            ];
            $corrected = [];
            foreach (is_array($detail['corrected'] ?? null) ? $detail['corrected'] : [] as $field) {
                if (is_string($field) && in_array($field, ['pulse', 'arm', 'position', 'notes'], true)) {
                    $corrected[$field] = true;
                }
            }
            foreach (['pulse', 'arm', 'position', 'notes'] as $field) {
                if (array_key_exists($field, $input)) {
                    $corrected[$field] = true;
                }
            }
            $detail['corrected'] = array_keys($corrected);
            $pulseChanged = $current['pulse'] !== $next['pulse'];
            // previous_value_max keeps the last pulse a person saw. The migration backup stays in its own table.
            $this->db->execute(
                'UPDATE health_samples
                 SET previous_value_max = CASE WHEN ?::boolean THEN ? ELSE previous_value_max END,
                     revised_at = (now() AT TIME ZONE \'UTC\'),
                     value_max = ?,
                     detail = ?::jsonb,
                     updated_at = (now() AT TIME ZONE \'UTC\')
                 WHERE id = ? AND user_id = ? AND kind = \'blood_pressure\'',
                [$pulseChanged ? 'true' : 'false', $current['pulse'], $next['pulse'], json_encode($detail, JSON_THROW_ON_ERROR), $id, $userId]
            );
            $this->storeBloodPressureEdits($userId, (string) ($row['dedupe_key'] ?? ''), $next, $detail['corrected'], $detail['previous']);
            (new AuditLog($this->db))->record(
                $userId,
                $actor,
                $tool,
                'POST',
                '/api/v1/health/blood-pressure/' . $id . '/update',
                ['entity' => 'blood_pressure', 'entity_id' => $id, 'dry_run' => false]
            );

            return [
                'dry_run' => false,
                'reading' => $this->reading($this->mustReading($userId, $id)),
                'previous' => $detail['previous'],
            ];
        });
    }

    /**
     * @param array<string, mixed> $current
     * @param array<string, mixed> $input
     * @return array{pulse: ?int, arm: ?string, position: ?string, notes: ?string}
     */
    private function proposedBloodPressure(array $current, array $input): array
    {
        $next = [
            'pulse' => $current['pulse'],
            'arm' => $current['arm'],
            'position' => $current['position'],
            'notes' => $current['notes'],
        ];
        if (array_key_exists('pulse', $input)) {
            $next['pulse'] = $this->optionalWhole($input['pulse'] === '' ? null : $input['pulse'], 20, 250, 'pulse');
        }
        if (array_key_exists('arm', $input)) {
            $next['arm'] = $this->choice($input['arm'], self::ARMS, 'arm');
        }
        if (array_key_exists('position', $input)) {
            $next['position'] = $this->choice($input['position'], self::POSITIONS, 'position');
        }
        if (array_key_exists('notes', $input)) {
            $next['notes'] = $this->optionalText($input['notes'], 500, 'notes');
        }

        return $next;
    }

    /**
     * Keep pulse, arm, position, and notes a person already corrected, and the previous values stored with them.
     *
     * @param array<string, mixed> $incoming
     * @return array{0: mixed, 1: array<string, mixed>}
     */
    public function keepBloodPressureEdits(int $userId, string $dedupeKey, mixed $incomingPulse, array $incoming): array
    {
        $existing = $this->db->fetchOne(
            'SELECT value_max, detail FROM health_samples WHERE user_id = ? AND dedupe_key = ? AND kind = \'blood_pressure\'',
            [$userId, $dedupeKey]
        );
        $saved = $this->db->fetchOne(
            'SELECT pulse, arm, position, notes, corrected, previous FROM health_bp_user_edits WHERE user_id = ? AND dedupe_key = ?',
            [$userId, $dedupeKey]
        );
        $detail = $existing !== null ? $this->detail($existing) : [];
        $corrected = [];
        foreach (is_array($detail['corrected'] ?? null) ? $detail['corrected'] : [] as $field) {
            if (is_string($field)) {
                $corrected[$field] = true;
            }
        }
        if ($saved !== null) {
            $savedCorrected = $saved['corrected'] ?? [];
            if (is_string($savedCorrected)) {
                $savedCorrected = json_decode($savedCorrected, true);
            }
            foreach (is_array($savedCorrected) ? $savedCorrected : [] as $field) {
                if (is_string($field)) {
                    $corrected[$field] = true;
                }
            }
        }
        $out = $incoming;
        $pulse = $incomingPulse;
        $source = $detail !== [] ? $detail : [];
        if ($saved !== null) {
            foreach (['pulse', 'arm', 'position', 'notes'] as $field) {
                if (!array_key_exists($field, $source) || $source[$field] === null) {
                    $source[$field] = $saved[$field] ?? null;
                }
            }
            if (!isset($source['previous']) && isset($saved['previous'])) {
                $source['previous'] = is_string($saved['previous']) ? json_decode($saved['previous'], true) : $saved['previous'];
            }
        }
        foreach (['pulse', 'arm', 'position', 'notes'] as $field) {
            if (!isset($corrected[$field])) {
                continue;
            }
            $out[$field] = array_key_exists($field, $source) ? $source[$field] : null;
            if ($field === 'pulse') {
                $pulse = $out['pulse'] !== null && $out['pulse'] !== '' ? $out['pulse'] : null;
            }
        }
        if ($corrected !== []) {
            $out['corrected'] = array_keys($corrected);
        }
        if (isset($source['previous']) && is_array($source['previous'])) {
            $out['previous'] = $source['previous'];
        }

        return [$pulse, $out];
    }

    public function stashBloodPressureEdits(int $userId, string $dedupeKey): void
    {
        $row = $this->db->fetchOne(
            'SELECT value_max, detail FROM health_samples WHERE user_id = ? AND dedupe_key = ? AND kind = \'blood_pressure\'',
            [$userId, $dedupeKey]
        );
        if ($row === null) {
            return;
        }
        $detail = $this->detail($row);
        $corrected = is_array($detail['corrected'] ?? null) ? $detail['corrected'] : [];
        if ($corrected === []) {
            return;
        }
        $this->storeBloodPressureEdits(
            $userId,
            $dedupeKey,
            [
                'pulse' => $detail['pulse'] ?? $row['value_max'] ?? null,
                'arm' => $detail['arm'] ?? null,
                'position' => $detail['position'] ?? null,
                'notes' => $detail['notes'] ?? null,
            ],
            $corrected,
            is_array($detail['previous'] ?? null) ? $detail['previous'] : null
        );
    }

    /**
     * @param array<string, mixed> $next
     * @param list<mixed> $corrected
     * @param array<string, mixed>|null $previous
     */
    private function storeBloodPressureEdits(int $userId, string $dedupeKey, array $next, array $corrected, ?array $previous): void
    {
        if ($dedupeKey === '') {
            return;
        }
        $this->db->execute(
            'INSERT INTO health_bp_user_edits (user_id, dedupe_key, pulse, arm, position, notes, corrected, previous, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?::jsonb, ?::jsonb, (now() AT TIME ZONE \'UTC\'))
             ON CONFLICT (user_id, dedupe_key) DO UPDATE SET
                pulse = EXCLUDED.pulse,
                arm = EXCLUDED.arm,
                position = EXCLUDED.position,
                notes = EXCLUDED.notes,
                corrected = EXCLUDED.corrected,
                previous = EXCLUDED.previous,
                updated_at = EXCLUDED.updated_at',
            [
                $userId,
                $dedupeKey,
                $next['pulse'] ?? null,
                $next['arm'] ?? null,
                $next['position'] ?? null,
                $next['notes'] ?? null,
                json_encode(array_values($corrected), JSON_THROW_ON_ERROR),
                $previous === null ? null : json_encode($previous, JSON_THROW_ON_ERROR),
            ]
        );
    }

    /**
     * @return array{from: string, to: string, readings: list<array<string, mixed>>, average: array<string, mixed>}
     */
    public function listBloodPressure(int $userId, ?string $from, ?string $to, mixed $limit = null, mixed $offset = null, mixed $cursor = null, bool $includeHidden = false): array
    {
        [$from, $to] = $this->range($from, $to, 29);
        $page = HealthPage::parse($limit, $offset, $cursor, 100, 100);
        $hidden = $includeHidden ? '' : ' AND hidden_at IS NULL';
        $daySql = '(started_at + (zone_offset_minutes * INTERVAL \'1 minute\'))::date';
        $rows = $this->db->fetchAll(
            'SELECT id, started_at, value, value_min, value_max, detail, source, origin_pkg, hidden_at, hidden_reason, revised_at, previous_value, previous_value_min, previous_value_max
             FROM health_samples
             WHERE user_id = ? AND kind = \'blood_pressure\'' . $hidden . '
               AND ' . $daySql . ' >= ?::date AND ' . $daySql . ' <= ?::date
             ORDER BY started_at DESC, id DESC
             LIMIT ? OFFSET ?',
            [$userId, $from, $to, $page['limit'] + 1, $page['offset']]
        );
        $avg = $this->db->fetchOne(
            'SELECT AVG(value)::double precision AS systolic,
                    AVG(value_min)::double precision AS diastolic,
                    AVG(' . self::PULSE_SQL . ')::double precision AS pulse,
                    COUNT(*) AS n
             FROM health_samples
             WHERE user_id = ? AND kind = \'blood_pressure\'' . $hidden . '
               AND ' . $daySql . ' >= ?::date AND ' . $daySql . ' <= ?::date',
            [$userId, $from, $to]
        );
        $cut = HealthPage::slice($rows, $page['limit'], $page['offset']);
        $readings = array_map(fn (array $row): array => $this->reading($row), $cut['rows']);

        return [
            'from'     => $from,
            'to'       => $to,
            'readings' => $readings,
            'average'  => self::averages($avg ?? []),
            'limit' => $cut['limit'],
            'offset' => $cut['offset'],
            'next_cursor' => $cut['next_cursor'],
        ];
    }

    /**
     * @param array<string, mixed>|null $row
     * @return array{systolic: float|null, diastolic: float|null, pulse: float|null, count: int}
     */
    public static function averages(?array $row): array
    {
        $row = $row ?? [];
        $count = (int) ($row['n'] ?? $row['count'] ?? 0);

        return [
            'systolic'  => $count === 0 || !isset($row['systolic']) || $row['systolic'] === null ? null : round((float) $row['systolic'], 1),
            'diastolic' => $count === 0 || !isset($row['diastolic']) || $row['diastolic'] === null ? null : round((float) $row['diastolic'], 1),
            'pulse'     => $count === 0 || !isset($row['pulse']) || $row['pulse'] === null ? null : round((float) $row['pulse'], 1),
            'count'     => $count,
        ];
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function addMedication(int $userId, array $input): array
    {
        $fields = $this->medicationFields($input, true);
        $id = $this->db->fetchScalar(
            'INSERT INTO medications (user_id, name, dose, schedule, active, started_on, stopped_on, notes)
             VALUES (?, ?, ?, ?, ?::boolean, ?, ?, ?)
             RETURNING id',
            [$userId, $fields['name'], $fields['dose'], $fields['schedule'], $fields['active'] ? 'true' : 'false', $fields['started_on'], $fields['stopped_on'], $fields['notes']]
        );

        return ['medication' => $this->medication($this->mustMedication($userId, (int) $id))];
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function updateMedication(int $userId, int $id, array $input): array
    {
        $current = $this->medication($this->mustMedication($userId, $id));
        $merged = $input;
        foreach (['name', 'dose', 'schedule', 'active', 'started_on', 'stopped_on', 'notes'] as $key) {
            if (!array_key_exists($key, $merged)) {
                $merged[$key] = $current[$key];
            }
        }
        $fields = $this->medicationFields($merged, true);
        $this->db->execute(
            'UPDATE medications
             SET name = ?, dose = ?, schedule = ?, active = ?::boolean, started_on = ?, stopped_on = ?, notes = ?,
                 updated_at = (now() AT TIME ZONE \'UTC\')
             WHERE id = ? AND user_id = ?',
            [$fields['name'], $fields['dose'], $fields['schedule'], $fields['active'] ? 'true' : 'false', $fields['started_on'], $fields['stopped_on'], $fields['notes'], $id, $userId]
        );

        return ['medication' => $this->medication($this->mustMedication($userId, $id))];
    }

    /**
     * @return array{medications: list<array<string, mixed>>}
     */
    public function listMedications(int $userId, ?bool $active, mixed $limit = null, mixed $offset = null, mixed $cursor = null): array
    {
        $flag = $active === null ? '' : ($active ? '1' : '0');
        $page = HealthPage::parse($limit, $offset, $cursor, 200, 200);
        $rows = $this->db->fetchAll(
            'SELECT id, name, dose, schedule, active, started_on, stopped_on, notes, created_at, updated_at
             FROM medications
             WHERE user_id = ? AND (? = \'\' OR active = (? = \'1\'))
             ORDER BY active DESC, name ASC, id ASC
             LIMIT ? OFFSET ?',
            [$userId, $flag, $flag, $page['limit'] + 1, $page['offset']]
        );
        $cut = HealthPage::slice($rows, $page['limit'], $page['offset']);

        return [
            'medications' => array_map(fn (array $row): array => $this->medication($row), $cut['rows']),
            'limit' => $cut['limit'],
            'offset' => $cut['offset'],
            'next_cursor' => $cut['next_cursor'],
        ];
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function logDose(int $userId, int $medicationId, array $input): array
    {
        $this->mustMedication($userId, $medicationId);
        $taken = $this->moment($input['taken_at'] ?? null, 'taken_at', true);
        $notes = $this->optionalText($input['notes'] ?? null, 500, 'notes');
        $id = $this->db->fetchScalar(
            'INSERT INTO medication_doses (user_id, medication_id, taken_at, notes)
             VALUES (?, ?, ?, ?)
             RETURNING id',
            [$userId, $medicationId, $taken, $notes]
        );

        return ['dose' => $this->dose($this->mustDose($userId, (int) $id))];
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function addAppointment(int $userId, array $input): array
    {
        $fields = $this->appointmentFields($input, true);
        $id = $this->db->fetchScalar(
            'INSERT INTO appointments (user_id, provider, specialty, starts_at, location, reason, status, follow_up)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)
             RETURNING id',
            [$userId, $fields['provider'], $fields['specialty'], $fields['starts_at'], $fields['location'], $fields['reason'], $fields['status'], $fields['follow_up']]
        );

        return ['appointment' => $this->appointment($this->mustAppointment($userId, (int) $id))];
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function updateAppointment(int $userId, int $id, array $input): array
    {
        $current = $this->appointment($this->mustAppointment($userId, $id));
        $merged = $input + [
            'provider'  => $current['provider'],
            'specialty' => $current['specialty'],
            'location'  => $current['location'],
            'reason'    => $current['reason'],
            'status'    => $current['status'],
            'follow_up' => $current['follow_up'],
        ];
        $changingTime = array_key_exists('starts_at', $input) || array_key_exists('datetime', $input) || array_key_exists('at', $input);
        if ($changingTime) {
            unset($merged['starts_at']);
        } else {
            $merged['starts_at'] = $current['starts_at'];
        }
        $fields = $this->appointmentFields($merged, true);
        if (!$changingTime) {
            // The stored clock time is already UTC. Parsing it again would shift the zone.
            $fields['starts_at'] = (string) $current['starts_at'];
        }
        $this->db->execute(
            'UPDATE appointments
             SET provider = ?, specialty = ?, starts_at = ?, location = ?, reason = ?, status = ?, follow_up = ?,
                 updated_at = (now() AT TIME ZONE \'UTC\')
             WHERE id = ? AND user_id = ?',
            [$fields['provider'], $fields['specialty'], $fields['starts_at'], $fields['location'], $fields['reason'], $fields['status'], $fields['follow_up'], $id, $userId]
        );

        return ['appointment' => $this->appointment($this->mustAppointment($userId, $id))];
    }

    /**
     * @return array{appointments: list<array<string, mixed>>}
     */
    public function listAppointments(int $userId, bool $upcoming, ?string $from, ?string $to, mixed $limit = null, mixed $offset = null, mixed $cursor = null): array
    {
        $page = HealthPage::parse($limit, $offset, $cursor, 100, 100);
        if ($upcoming) {
            $rows = $this->db->fetchAll(
                'SELECT id, provider, specialty, starts_at, location, reason, status, follow_up, created_at, updated_at
                 FROM appointments
                 WHERE user_id = ? AND status = \'scheduled\' AND starts_at >= ?
                 ORDER BY starts_at ASC, id ASC
                 LIMIT ? OFFSET ?',
                [$userId, $this->clock->utcString($this->clock->now()), $page['limit'] + 1, $page['offset']]
            );
        } else {
            [$from, $to] = $this->range($from, $to, 30);
            $rows = $this->db->fetchAll(
                'SELECT id, provider, specialty, starts_at, location, reason, status, follow_up, created_at, updated_at
                 FROM appointments
                 WHERE user_id = ? AND starts_at::date >= ?::date AND starts_at::date <= ?::date
                 ORDER BY starts_at ASC, id ASC
                 LIMIT ? OFFSET ?',
                [$userId, $from, $to, $page['limit'] + 1, $page['offset']]
            );
        }
        $cut = HealthPage::slice($rows, $page['limit'], $page['offset']);

        return [
            'appointments' => array_map(fn (array $row): array => $this->appointment($row), $cut['rows']),
            'limit' => $cut['limit'],
            'offset' => $cut['offset'],
            'next_cursor' => $cut['next_cursor'],
        ];
    }

    /**
     * @return list<array{name: string, quantity: string|null}>
     */
    public static function normalizeItems(mixed $raw): array
    {
        if ($raw === null || $raw === '') {
            return [];
        }
        if (!is_array($raw) || !array_is_list($raw)) {
            throw ValidationException::withFields(['items' => 'Items must be a list.']);
        }
        if (count($raw) > 40) {
            throw ValidationException::withFields(['items' => 'At most 40 items.']);
        }
        $out = [];
        foreach ($raw as $i => $item) {
            if (is_string($item) || is_numeric($item)) {
                $name = trim((string) $item);
                $quantity = null;
            } elseif (is_array($item)) {
                $name = trim((string) ($item['name'] ?? ''));
                $quantity = isset($item['quantity']) && $item['quantity'] !== '' ? trim((string) $item['quantity']) : null;
            } else {
                throw ValidationException::withFields(["items.{$i}" => 'Each item needs a name.']);
            }
            if ($name === '' || mb_strlen($name) > 120) {
                throw ValidationException::withFields(["items.{$i}" => 'Each item name must be 1–120 characters.']);
            }
            if ($quantity !== null && mb_strlen($quantity) > 40) {
                throw ValidationException::withFields(["items.{$i}" => 'Quantity must be at most 40 characters.']);
            }
            $out[] = ['name' => $name, 'quantity' => $quantity];
        }

        return $out;
    }

    public static function flag(mixed $value, string $field): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if ($value === null || $value === '' || $value === 0 || $value === '0' || $value === 'false' || $value === 'f' || $value === 'no') {
            return false;
        }
        if ($value === 1 || $value === '1' || $value === 'true' || $value === 't' || $value === 'yes') {
            return true;
        }
        throw ValidationException::withFields([$field => $field . ' must be true or false.']);
    }

    /**
     * @param array<string, mixed> $input
     * @return array{name: string, dose: string|null, schedule: string|null, active: bool, started_on: string|null, stopped_on: string|null, notes: string|null}
     */
    private function medicationFields(array $input, bool $requireName): array
    {
        $name = $requireName
            ? $this->requiredText($input['name'] ?? null, 160, 'name')
            : $this->optionalText($input['name'] ?? null, 160, 'name');
        if ($name === null) {
            throw ValidationException::withFields(['name' => 'Name is required.']);
        }
        $started = $this->optionalDay($input['started_on'] ?? null, 'started_on');
        $stopped = $this->optionalDay($input['stopped_on'] ?? null, 'stopped_on');
        if ($started !== null && $stopped !== null && $stopped < $started) {
            throw ValidationException::withFields(['stopped_on' => 'Stop date cannot be before the start date.']);
        }

        return [
            'name'       => $name,
            'dose'       => $this->optionalText($input['dose'] ?? null, 80, 'dose'),
            'schedule'   => $this->optionalText($input['schedule'] ?? null, 160, 'schedule'),
            'active'     => array_key_exists('active', $input) ? self::flag($input['active'], 'active') : true,
            'started_on' => $started,
            'stopped_on' => $stopped,
            'notes'      => $this->optionalText($input['notes'] ?? null, 500, 'notes'),
        ];
    }

    /**
     * @param array<string, mixed> $input
     * @return array{provider: string, specialty: string|null, starts_at: string, location: string|null, reason: string|null, status: string, follow_up: string|null}
     */
    private function appointmentFields(array $input, bool $requireProvider): array
    {
        $provider = $this->requiredText($input['provider'] ?? null, 160, 'provider');
        if (!$requireProvider && $provider === '') {
            throw ValidationException::withFields(['provider' => 'Provider is required.']);
        }
        $status = $input['status'] ?? 'scheduled';
        $status = strtolower(trim((string) $status));
        if (!in_array($status, self::APPOINTMENT_STATUS, true)) {
            throw ValidationException::withFields(['status' => 'Status must be scheduled, completed, cancelled, or missed.']);
        }
        $when = $input['starts_at'] ?? $input['datetime'] ?? $input['at'] ?? null;

        return [
            'provider'  => $provider,
            'specialty' => $this->optionalText($input['specialty'] ?? null, 80, 'specialty'),
            'starts_at' => $this->moment($when, 'starts_at', false),
            'location'  => $this->optionalText($input['location'] ?? null, 200, 'location'),
            'reason'    => $this->optionalText($input['reason'] ?? null, 500, 'reason'),
            'status'    => $status,
            'follow_up' => $this->optionalText($input['follow_up'] ?? null, 1000, 'follow_up'),
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function reading(array $row): array
    {
        $detail = $this->detail($row);

        return [
            'id'         => (int) $row['id'],
            'systolic'   => (int) ($detail['systolic'] ?? $row['value'] ?? 0),
            'diastolic'  => (int) ($detail['diastolic'] ?? $row['value_min'] ?? 0),
            'pulse'      => self::pulseOf($row),
            'taken_at'   => (string) ($row['started_at'] ?? $row['taken_at'] ?? ''),
            'arm'        => isset($detail['arm']) && $detail['arm'] !== null ? (string) $detail['arm'] : null,
            'position'   => isset($detail['position']) && $detail['position'] !== null ? (string) $detail['position'] : null,
            'notes'      => isset($detail['notes']) && $detail['notes'] !== null ? (string) $detail['notes'] : null,
            'created_at' => (string) ($detail['created_at'] ?? $row['started_at'] ?? ''),
            'source'     => (string) ($row['source'] ?? 'manual'),
            'origin_pkg' => isset($row['origin_pkg']) && $row['origin_pkg'] !== null ? (string) $row['origin_pkg'] : null,
            'from'       => HealthSources::name($row['source'] ?? null, $row['origin_pkg'] ?? null),
            'hidden'     => ($row['hidden_at'] ?? null) !== null,
            'revised_at' => isset($row['revised_at']) && $row['revised_at'] !== null ? (string) $row['revised_at'] : null,
            'previous_systolic' => isset($row['previous_value']) && $row['previous_value'] !== null ? (float) $row['previous_value'] : null,
            'previous_diastolic' => isset($row['previous_value_min']) && $row['previous_value_min'] !== null ? (float) $row['previous_value_min'] : null,
            'previous_pulse' => isset($detail['previous']['pulse']) && $detail['previous']['pulse'] !== null
                ? (float) $detail['previous']['pulse']
                : (isset($row['previous_value_max']) && $row['previous_value_max'] !== null ? (float) $row['previous_value_max'] : null),
        ];
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function pulseOf(array $row): ?int
    {
        $detail = $row['detail'] ?? [];
        if (is_string($detail)) {
            $detail = json_decode($detail, true);
        }
        $detail = is_array($detail) ? $detail : [];
        if (array_key_exists('pulse', $detail) && $detail['pulse'] !== null && $detail['pulse'] !== '') {
            return (int) $detail['pulse'];
        }
        if (!isset($row['value_max']) || $row['value_max'] === null || $row['value_max'] === '') {
            return null;
        }
        $pulse = (int) $row['value_max'];
        $systolic = isset($row['value']) && $row['value'] !== null
            ? (int) $row['value']
            : (isset($detail['systolic']) ? (int) $detail['systolic'] : null);
        $source = (string) ($row['source'] ?? '');
        if ($source !== 'manual' && $systolic !== null && $pulse === $systolic) {
            return null;
        }

        return $pulse;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function medication(array $row): array
    {
        return [
            'id'         => (int) $row['id'],
            'name'       => (string) $row['name'],
            'dose'       => $row['dose'] !== null ? (string) $row['dose'] : null,
            'schedule'   => $row['schedule'] !== null ? (string) $row['schedule'] : null,
            'active'     => self::flag($row['active'] ?? false, 'active'),
            'started_on' => $row['started_on'] !== null ? (string) $row['started_on'] : null,
            'stopped_on' => $row['stopped_on'] !== null ? (string) $row['stopped_on'] : null,
            'notes'      => $row['notes'] !== null ? (string) $row['notes'] : null,
            'created_at' => isset($row['created_at']) ? (string) $row['created_at'] : null,
            'updated_at' => isset($row['updated_at']) ? (string) $row['updated_at'] : null,
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function dose(array $row): array
    {
        return [
            'id'            => (int) $row['id'],
            'medication_id' => (int) $row['medication_id'],
            'taken_at'      => (string) $row['taken_at'],
            'notes'         => $row['notes'] !== null ? (string) $row['notes'] : null,
            'created_at'    => (string) $row['created_at'],
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function appointment(array $row): array
    {
        return [
            'id'         => (int) $row['id'],
            'provider'   => (string) $row['provider'],
            'specialty'  => $row['specialty'] !== null ? (string) $row['specialty'] : null,
            'starts_at'  => (string) $row['starts_at'],
            'location'   => $row['location'] !== null ? (string) $row['location'] : null,
            'reason'     => $row['reason'] !== null ? (string) $row['reason'] : null,
            'status'     => (string) $row['status'],
            'follow_up'  => $row['follow_up'] !== null ? (string) $row['follow_up'] : null,
            'created_at' => isset($row['created_at']) ? (string) $row['created_at'] : null,
            'updated_at' => isset($row['updated_at']) ? (string) $row['updated_at'] : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function mustReading(int $userId, int $id, bool $lock = false): array
    {
        $row = $this->db->fetchOne(
            'SELECT id, started_at, value, value_min, value_max, detail, source, origin_pkg, hidden_at, hidden_reason, revised_at, previous_value, previous_value_min, previous_value_max, dedupe_key
             FROM health_samples WHERE id = ? AND user_id = ? AND kind = \'blood_pressure\'' . ($lock ? ' FOR UPDATE' : ''),
            [$id, $userId]
        );
        if ($row === null) {
            throw new NotFoundException('Reading not found.');
        }

        return $row;
    }

    /**
     * @return array<string, mixed>
     */
    private function mustMedication(int $userId, int $id): array
    {
        $row = $this->db->fetchOne(
            'SELECT id, name, dose, schedule, active, started_on, stopped_on, notes, created_at, updated_at
             FROM medications WHERE id = ? AND user_id = ?',
            [$id, $userId]
        );
        if ($row === null) {
            throw new NotFoundException('Medication not found.');
        }

        return $row;
    }

    /**
     * @return array<string, mixed>
     */
    private function mustDose(int $userId, int $id): array
    {
        $row = $this->db->fetchOne(
            'SELECT id, medication_id, taken_at, notes, created_at
             FROM medication_doses WHERE id = ? AND user_id = ?',
            [$id, $userId]
        );
        if ($row === null) {
            throw new NotFoundException('Dose not found.');
        }

        return $row;
    }

    /**
     * @return array<string, mixed>
     */
    private function mustAppointment(int $userId, int $id): array
    {
        $row = $this->db->fetchOne(
            'SELECT id, provider, specialty, starts_at, location, reason, status, follow_up, created_at, updated_at
             FROM appointments WHERE id = ? AND user_id = ?',
            [$id, $userId]
        );
        if ($row === null) {
            throw new NotFoundException('Appointment not found.');
        }

        return $row;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function detail(array $row): array
    {
        $detail = $row['detail'] ?? [];
        if (is_string($detail)) {
            $detail = json_decode($detail, true);
        }

        return is_array($detail) ? $detail : [];
    }

    private function requiredText(mixed $value, int $max, string $field): string
    {
        $text = trim((string) ($value ?? ''));
        if ($text === '' || mb_strlen($text) > $max) {
            throw ValidationException::withFields([$field => ucfirst(str_replace('_', ' ', $field)) . " must be 1–{$max} characters."]);
        }

        return $text;
    }

    private function optionalText(mixed $value, int $max, string $field): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        $text = trim((string) $value);
        if ($text === '') {
            return null;
        }
        if (mb_strlen($text) > $max) {
            throw ValidationException::withFields([$field => ucfirst(str_replace('_', ' ', $field)) . " must be at most {$max} characters."]);
        }

        return $text;
    }

    private function whole(mixed $value, int $min, int $max, string $field): int
    {
        if (!is_numeric($value) || (float) $value != (int) $value) {
            throw ValidationException::withFields([$field => ucfirst($field) . " must be a whole number from {$min} to {$max}."]);
        }
        $n = (int) $value;
        if ($n < $min || $n > $max) {
            throw ValidationException::withFields([$field => ucfirst($field) . " must be a whole number from {$min} to {$max}."]);
        }

        return $n;
    }

    private function optionalWhole(mixed $value, int $min, int $max, string $field): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        return $this->whole($value, $min, $max, $field);
    }

    /**
     * @param list<string> $allowed
     */
    private function choice(mixed $value, array $allowed, string $field): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        $text = strtolower(trim((string) $value));
        if (!in_array($text, $allowed, true)) {
            throw ValidationException::withFields([$field => ucfirst($field) . ' must be ' . implode(', ', $allowed) . '.']);
        }

        return $text;
    }

    private function day(mixed $value, string $field, bool $defaultToday): string
    {
        if (($value === null || $value === '') && $defaultToday) {
            return $this->clock->today();
        }
        try {
            return Clock::normalizeDate(trim((string) $value));
        } catch (\InvalidArgumentException $e) {
            throw ValidationException::withFields([$field => $e->getMessage()]);
        }
    }

    private function optionalDay(mixed $value, string $field): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return $this->day($value, $field, false);
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function range(?string $from, ?string $to, int $back): array
    {
        if (($from === null || $from === '') && ($to === null || $to === '')) {
            $to = $this->clock->today();
            $from = Clock::shiftDate($to, $back);
        }
        $from = $this->day($from, 'from', false);
        $to = $this->day($to, 'to', false);
        if ($from > $to) {
            throw ValidationException::withFields(['from' => 'The start day is after the end day.']);
        }

        return [$from, $to];
    }

    /**
     * @return array<string, mixed>
     */
    private function latestReadingOn(int $userId, string $day): array
    {
        $start = new \DateTimeImmutable($day . ' 00:00:00', $this->clock->timezone());
        $end = $start->modify('+1 day');
        $row = $this->db->fetchOne(
            'SELECT id, value AS systolic, value_min AS diastolic, started_at AS taken_at
             FROM health_samples
             WHERE user_id = ? AND kind = \'blood_pressure\' AND source = \'manual\' AND hidden_at IS NULL
               AND started_at >= ? AND started_at < ?
             ORDER BY started_at DESC, id DESC
             LIMIT 1',
            [$userId, $this->clock->utcString($start), $this->clock->utcString($end)]
        );
        if ($row === null) {
            throw new NotFoundException('Blood pressure reading not found.');
        }

        return $row;
    }

    private function moment(mixed $value, string $field, bool $defaultNow): string
    {
        if (($value === null || $value === '') && $defaultNow) {
            return $this->clock->utcString($this->clock->now());
        }
        if ($value === null || $value === '') {
            throw ValidationException::withFields([$field => 'A date and time is required.']);
        }
        try {
            $parsed = $this->clock->parse((string) $value);
        } catch (\InvalidArgumentException $e) {
            throw ValidationException::withFields([$field => $e->getMessage()]);
        }
        if ($defaultNow && $parsed > $this->clock->now()->modify('+5 minutes')) {
            throw ValidationException::withFields([$field => 'Time cannot be in the future.']);
        }

        return $this->clock->utcString($parsed);
    }
}
