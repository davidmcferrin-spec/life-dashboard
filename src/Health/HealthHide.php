<?php

declare(strict_types=1);

namespace Dashboard\Health;

use Dashboard\DB\Database;
use Dashboard\Support\Clock;
use Dashboard\Support\NotFoundException;
use Dashboard\Support\ValidationException;

/**
 * Exclude a bad reading from daily values without deleting it, and put it back.
 */
final class HealthHide
{
    public function __construct(
        private readonly Database $db,
        private readonly Clock $clock,
        private readonly ?HealthIngest $ingest = null,
    ) {}

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function hide(int $userId, array $input): array
    {
        return $this->mark($userId, $input, true);
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function restore(int $userId, array $input): array
    {
        return $this->mark($userId, $input, false);
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function mark(int $userId, array $input, bool $hide): array
    {
        $reason = trim((string) ($input['reason'] ?? ''));
        if ($hide && mb_strlen($reason) > 200) {
            throw ValidationException::withFields(['reason' => 'Keep the reason under 200 characters.']);
        }
        $ids = $this->ids($userId, $input);
        if ($ids === []) {
            throw new NotFoundException('Reading not found.');
        }
        $days = [];
        $exerciseStarts = [];
        foreach ($ids as $id) {
            $row = $this->db->fetchOne(
                'SELECT id, kind, started_at, ended_at, zone_offset_minutes, hidden_at FROM health_samples WHERE id = ? AND user_id = ?',
                [$id, $userId]
            );
            if ($row === null) {
                continue;
            }
            if ($hide) {
                $this->db->execute(
                    'UPDATE health_samples SET hidden_at = (now() AT TIME ZONE \'UTC\'), hidden_reason = ? WHERE id = ? AND user_id = ?',
                    [$reason === '' ? null : $reason, $id, $userId]
                );
            } else {
                $this->db->execute(
                    'UPDATE health_samples SET hidden_at = NULL, hidden_reason = NULL WHERE id = ? AND user_id = ?',
                    [$id, $userId]
                );
            }
            $stamp = (string) $row['kind'] === 'sleep' && $row['ended_at'] !== null
                ? (string) $row['ended_at']
                : (string) $row['started_at'];
            $days[HealthIngest::localDay($stamp, (int) $row['zone_offset_minutes'])] = true;
            if ((string) $row['kind'] === 'exercise') {
                $exerciseStarts[] = (string) $row['started_at'];
            }
        }
        $ingest = $this->ingest ?? new HealthIngest($this->db, $this->clock);
        foreach ($exerciseStarts as $started) {
            $ingest->syncExerciseSessions($userId, $started);
        }
        $ingest->reroll($userId, array_keys($days));
        $shown = [];
        foreach ($ids as $id) {
            $row = $this->db->fetchOne(
                'SELECT id, kind, source, origin_pkg, started_at, value, value_min, hidden_at, hidden_reason, revised_at, previous_value
                 FROM health_samples WHERE id = ? AND user_id = ?',
                [$id, $userId]
            );
            if ($row !== null) {
                $shown[] = self::view($row);
            }
        }

        return ['readings' => $shown, 'hidden' => $hide];
    }

    /**
     * @param array<string, mixed> $input
     * @return list<int>
     */
    private function ids(int $userId, array $input): array
    {
        if (isset($input['id']) && is_numeric($input['id']) && (int) $input['id'] > 0) {
            return [(int) $input['id']];
        }
        $kind = trim((string) ($input['kind'] ?? ''));
        $day = trim((string) ($input['day'] ?? ''));
        if ($kind === '' || preg_match('/^\d{4}-\d{2}-\d{2}$/', $day) !== 1) {
            throw ValidationException::withFields(['id' => 'Give a reading id, or a kind and a day.']);
        }
        $origin = trim((string) ($input['origin_pkg'] ?? $input['origin'] ?? ''));
        $sql = 'SELECT id FROM health_samples
                WHERE user_id = ? AND kind = ?
                  AND (started_at + (zone_offset_minutes * INTERVAL \'1 minute\'))::date = ?::date';
        $params = [$userId, $kind, $day];
        if ($origin !== '') {
            $sql .= ' AND origin_pkg = ?';
            $params[] = $origin;
        }
        if (isset($input['value']) && is_numeric($input['value'])) {
            $sql .= ' AND value = ?';
            $params[] = (float) $input['value'];
        }

        return array_map(static fn (array $row): int => (int) $row['id'], $this->db->fetchAll($sql, $params));
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public static function view(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'kind' => (string) $row['kind'],
            'source' => (string) ($row['source'] ?? ''),
            'origin_pkg' => isset($row['origin_pkg']) && $row['origin_pkg'] !== null ? (string) $row['origin_pkg'] : null,
            'started_at' => (string) ($row['started_at'] ?? ''),
            'value' => isset($row['value']) && $row['value'] !== null ? (float) $row['value'] : null,
            'value_min' => isset($row['value_min']) && $row['value_min'] !== null ? (float) $row['value_min'] : null,
            'hidden' => ($row['hidden_at'] ?? null) !== null,
            'hidden_reason' => isset($row['hidden_reason']) && $row['hidden_reason'] !== null ? (string) $row['hidden_reason'] : null,
            'revised_at' => isset($row['revised_at']) && $row['revised_at'] !== null ? (string) $row['revised_at'] : null,
            'previous_value' => isset($row['previous_value']) && $row['previous_value'] !== null ? (float) $row['previous_value'] : null,
        ];
    }
}
