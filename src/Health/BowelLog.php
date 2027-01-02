<?php

declare(strict_types=1);

namespace Dashboard\Health;

use Dashboard\Support\Clock;
use Dashboard\Support\ValidationException;

/**
 * Bowel movements by Bristol type, to spot constipation and changes.
 */
final class BowelLog extends BodyLog
{
    /** Hard to loose. 3 to 5 is the usual range. */
    public const TYPES = [
        1 => 'Hard lumps',
        2 => 'Lumpy',
        3 => 'Cracked',
        4 => 'Smooth and soft',
        5 => 'Soft pieces',
        6 => 'Mushy',
        7 => 'Watery',
    ];

    public const TAGS = ['strained', 'urgent', 'incomplete', 'smelly', 'blood'];

    /** This many whole days in a row with nothing logged is a gap. */
    public const GAP_DAYS = 3;

    protected const TABLE = 'bowel_movements';

    protected const OWN = ['bristol_type'];

    protected const MISSING = 'Bowel movement not found.';

    protected static function value(string $field, mixed $value): int
    {
        return self::type($value);
    }

    /**
     * Entries from one local day to another, newest first, and the runs of days with nothing logged.
     *
     * @return array{from: string, to: string, entries: list<array<string, mixed>>, gaps: list<array{from: string, to: string, days: int}>}
     */
    public function list(int $userId, ?string $from = null, ?string $to = null): array
    {
        $today = $this->clock->today();
        [$from, $to] = $this->span($from, $to);
        $entries = $this->between($userId, $from, $to);
        $before = $this->db->fetchScalar('SELECT MAX(logged_at) FROM bowel_movements WHERE user_id = ? AND logged_at < ?', [$userId, $this->startOf($from)]);
        $days = array_values(array_unique(array_column(array_reverse($entries), 'date')));
        if (is_string($before)) {
            array_unshift($days, $this->clock->localDateOf(self::utc($before)));
        }

        return ['from' => $from, 'to' => $to, 'entries' => $entries, 'gaps' => self::gaps($days, $from, $to, $today)];
    }

    /**
     * @return array{days: int, last: array<string, mixed>|null, days_since_last: float|null, count: int, average_type: float|null, flags: list<array{key: string, text: string}>}
     */
    public function summary(int $userId, int $days = 7): array
    {
        if ($days < 1 || $days > 365) {
            throw ValidationException::withFields(['days' => 'Days must be from 1 to 365.']);
        }
        $from = Clock::shiftDate($this->clock->today(), $days - 1);
        $row = $this->db->fetchOne(
            'SELECT COUNT(*) AS n, AVG(bristol_type) AS mean FROM bowel_movements WHERE user_id = ? AND logged_at >= ?',
            [$userId, $this->startOf($from)]
        ) ?? [];
        $latest = $this->latest($userId);
        // Blood stays worth a mention for a week, whatever span was asked for.
        $blood = $this->db->fetchScalar(
            "SELECT MAX(logged_at) FROM bowel_movements WHERE user_id = ? AND logged_at >= ? AND tags @> '[\"blood\"]'::jsonb",
            [$userId, $this->startOf(Clock::shiftDate($this->clock->today(), 6))]
        );

        return [
            'days' => $days,
            'last' => $latest['last'],
            'days_since_last' => $latest['days_since_last'],
            'count' => (int) ($row['n'] ?? 0),
            'average_type' => is_numeric($row['mean'] ?? null) ? round((float) $row['mean'], 1) : null,
            'flags' => self::flags($latest['days_since_last'], is_string($blood) ? $this->local($blood)->format('M j') : null),
        ];
    }

    /**
     * What the phone widget shows. The phone reads it often.
     *
     * @return array{last: array<string, mixed>|null, days_since_last: float|null}
     */
    public function latest(int $userId): array
    {
        $row = $this->db->fetchOne('SELECT ' . self::columns() . ' FROM bowel_movements WHERE user_id = ? ORDER BY logged_at DESC, id DESC LIMIT 1', [$userId]);
        if ($row === null) {
            return ['last' => null, 'days_since_last' => null];
        }
        $seconds = $this->clock->now()->getTimestamp() - self::utc((string) $row['logged_at'])->getTimestamp();

        return ['last' => $this->entry($row), 'days_since_last' => round(max(0, $seconds) / 86400, 2)];
    }

    /**
     * A note, not an alarm. Nothing here is sent as a notification.
     *
     * @return list<array{key: string, text: string}>
     */
    public static function flags(?float $daysSince, ?string $bloodOn): array
    {
        $flags = [];
        if ($bloodOn !== null) {
            $flags[] = [
                'key' => 'blood',
                'text' => 'Blood was tagged on ' . $bloodOn . '. It is worth calling your doctor about it. If there is a lot of blood, or you feel faint, get care right away.',
            ];
        }
        if ($daysSince !== null && $daysSince > self::GAP_DAYS) {
            $flags[] = [
                'key' => 'gap',
                'text' => 'It has been more than ' . self::GAP_DAYS . ' days. Water, fiber, and a walk can help. If it goes on, or you have belly pain or vomiting, call your doctor.',
            ];
        }

        return $flags;
    }

    /**
     * Runs of whole days with nothing logged. Today is not over, so it never counts as missed.
     * Days before the first entry ever are unknown and are not a gap.
     *
     * @param list<string> $logged days with an entry, oldest first. The first can be before $from.
     * @return list<array{from: string, to: string, days: int}>
     */
    public static function gaps(array $logged, string $from, string $to, string $today): array
    {
        if ($logged === []) {
            return [];
        }
        $gaps = [];
        // The day after the last one that can be missed.
        $end = $to >= $today ? $today : Clock::shiftDate($to, -1);
        foreach ($logged as $i => $day) {
            $first = Clock::shiftDate($day, -1);
            $next = $logged[$i + 1] ?? $end;
            $length = (int) round((strtotime($next . ' UTC') - strtotime($first . ' UTC')) / 86400);
            $last = Clock::shiftDate($next, 1);
            if ($length >= self::GAP_DAYS && $last >= $from) {
                $gaps[] = ['from' => max($first, $from), 'to' => $last, 'days' => $length];
            }
        }

        return $gaps;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    protected function entry(array $row): array
    {
        $type = (int) $row['bristol_type'];

        return ['bristol_type' => $type, 'type_label' => self::TYPES[$type]] + $this->base($row);
    }

    private static function type(mixed $value): int
    {
        $type = filter_var($value, FILTER_VALIDATE_INT);
        if ($type === false || !isset(self::TYPES[$type])) {
            throw ValidationException::withFields(['bristol_type' => 'Pick a type from 1 to 7.']);
        }

        return $type;
    }
}
