<?php

declare(strict_types=1);

namespace Dashboard\Health;

use Dashboard\Support\Clock;
use Dashboard\Support\ValidationException;
use DateTimeImmutable;

/**
 * Trips to pee, next to the water of the same day. Only the time is needed.
 */
final class PeeLog extends BodyLog
{
    public const COLORS = [
        1 => 'Clear',
        2 => 'Pale yellow',
        3 => 'Yellow',
        4 => 'Dark yellow',
        5 => 'Brown',
        6 => 'Pink or red',
    ];

    public const AMOUNTS = ['small', 'medium', 'large'];

    public const TAGS = ['urgent', 'pain', 'blood'];

    /** With no sleep from the phone, a night is from 11 PM to 6 AM. */
    private const NIGHT_FROM = 23;
    private const NIGHT_TO = 6;

    /** A longer pause says that entries were not logged. */
    private const GAP_MAX_HOURS = 24;

    protected const TABLE = 'pee_logs';

    protected const OWN = ['color', 'amount'];

    protected const MISSING = 'Entry not found.';

    protected static function value(string $field, mixed $value): int|string|null
    {
        if ($value === null || $value === '') {
            return null;
        }
        if ($field === 'amount') {
            return in_array($value, self::AMOUNTS, true) ? $value : throw ValidationException::withFields(['amount' => 'amount is small, medium, or large.']);
        }
        $color = filter_var($value, FILTER_VALIDATE_INT);
        if ($color === false || !isset(self::COLORS[$color])) {
            throw ValidationException::withFields(['color' => 'Pick a color from 1 to 6.']);
        }

        return $color;
    }

    /**
     * Entries from one local day to another, newest first, and a row for each day with its water.
     *
     * @return array{from: string, to: string, entries: list<array<string, mixed>>, days: list<array{date: string, count: int, night: int, longest_gap_hours: float|null, water_ml: int|null}>}
     */
    public function list(int $userId, ?string $from = null, ?string $to = null): array
    {
        [$from, $to] = $this->span($from, $to);
        $entries = $this->marked($userId, $from, $to);
        $water = (new HealthCanonical($this->db, $this->clock))->valuesByDate($userId, 'hydration', $from, $to);
        $gaps = self::gaps($entries);
        $days = [];
        for ($day = $from; $day <= $to; $day = Clock::shiftDate($day, -1)) {
            $here = array_filter($entries, static fn (array $one): bool => $one['date'] === $day);
            $days[] = [
                'date' => $day,
                'count' => count($here),
                'night' => count(array_filter($here, static fn (array $one): bool => $one['night'])),
                'longest_gap_hours' => $gaps[$day] ?? null,
                'water_ml' => isset($water[$day]) ? (int) round($water[$day]) : null,
            ];
        }

        return ['from' => $from, 'to' => $to, 'entries' => $entries, 'days' => $days];
    }

    /**
     * Averages are over the full days that have an entry. Today is not over, so it is not in them.
     *
     * @return array<string, mixed>
     */
    public function summary(int $userId, int $days = 7): array
    {
        if ($days < 1 || $days > 365) {
            throw ValidationException::withFields(['days' => 'Days must be from 1 to 365.']);
        }
        $today = $this->clock->today();
        $listed = $this->list($userId, Clock::shiftDate($today, $days), $today);
        $full = array_values(array_filter($listed['days'], static fn (array $day): bool => $day['date'] < $today && $day['count'] > 0));
        $now = $listed['days'][count($listed['days']) - 1];
        $gaps = array_filter(array_column($listed['days'], 'longest_gap_hours'), is_float(...));
        $average = static fn (string $key): ?float => $full === [] ? null : round(array_sum(array_column($full, $key)) / count($full), 1);
        $latest = $this->latest($userId);

        return [
            'days' => $days,
            'last' => $latest['last'],
            'hours_since_last' => $latest['hours_since_last'],
            'today' => $now['count'],
            'last_night' => count(array_filter($listed['entries'], static fn (array $one): bool => $one['night_of'] === $today)),
            'average_per_day' => $average('count'),
            'average_per_night' => $average('night'),
            'longest_gap_hours' => $gaps === [] ? null : max($gaps),
            'days_logged' => count($full),
            'flags' => self::flags($this->between($userId, Clock::shiftDate($today, 6), $today)),
        ];
    }

    /** @return array{last: array<string, mixed>|null, hours_since_last: float|null, today: int} */
    public function latest(int $userId): array
    {
        $today = $this->clock->today();
        $row = $this->db->fetchOne('SELECT ' . self::columns() . ' FROM pee_logs WHERE user_id = ? ORDER BY logged_at DESC, id DESC LIMIT 1', [$userId]);
        if ($row === null) {
            return ['last' => null, 'hours_since_last' => null, 'today' => 0];
        }
        $seconds = $this->clock->now()->getTimestamp() - self::utc((string) $row['logged_at'])->getTimestamp();

        return [
            'last' => $this->entry($row),
            'hours_since_last' => round(max(0, $seconds) / 3600, 1),
            'today' => (int) $this->db->fetchScalar('SELECT COUNT(*) FROM pee_logs WHERE user_id = ? AND logged_at >= ?', [$userId, $this->startOf($today)]),
        ];
    }

    /**
     * A note, not an alarm. Nothing here is sent as a notification.
     *
     * @param list<array<string, mixed>> $week the last 7 days, newest first
     * @return list<array{key: string, text: string}>
     */
    public static function flags(array $week): array
    {
        $flags = [];
        $first = static function (callable $is) use ($week): ?string {
            foreach ($week as $one) {
                if ($is($one)) {
                    return date('M j', (int) strtotime($one['date'] . ' 12:00 UTC'));
                }
            }

            return null;
        };
        $blood = $first(static fn (array $one): bool => $one['color'] === 6 || in_array('blood', $one['tags'], true));
        if ($blood !== null) {
            $flags[] = ['key' => 'blood', 'text' => 'Blood, or a pink or red color, was logged on ' . $blood . '. Call your doctor about it, even if it was only once. If you cannot pee or there are clots, get care right away.'];
        }
        $pain = $first(static fn (array $one): bool => in_array('pain', $one['tags'], true));
        if ($pain !== null) {
            $flags[] = ['key' => 'pain', 'text' => 'Pain was tagged on ' . $pain . '. Burning or pain can be an infection. Call your doctor if it goes on, and get care the same day with a fever, chills, or back pain.'];
        }
        $colors = array_slice(array_values(array_filter(array_column($week, 'color'))), 0, 3);
        if (count($colors) === 3 && min($colors) >= 4 && max($colors) <= 5) {
            $flags[] = ['key' => 'dark', 'text' => 'The last 3 were dark. That often means too little water. Call your doctor if it stays brown after you drink more.'];
        }

        return $flags;
    }

    /**
     * The longest wait that ended on each day, in hours.
     *
     * @param list<array<string, mixed>> $entries newest first
     * @return array<string, float>
     */
    public static function gaps(array $entries): array
    {
        $out = [];
        foreach ($entries as $i => $one) {
            if (!isset($entries[$i + 1])) {
                break;
            }
            $hours = round((strtotime($one['logged_at']) - strtotime($entries[$i + 1]['logged_at'])) / 3600, 1);
            if ($hours <= self::GAP_MAX_HOURS) {
                $out[$one['date']] = max($out[$one['date']] ?? 0.0, $hours);
            }
        }

        return $out;
    }

    /**
     * The morning a trip's night ends on, or null for one in the day.
     *
     * @param array<string, array{0: int, 1: int}> $slept seconds asleep from and to, by the morning it ended
     */
    public static function nightOf(DateTimeImmutable $at, array $slept): ?string
    {
        $morning = (int) $at->format('G') >= 18 ? $at->modify('+1 day') : $at;
        $day = $morning->format('Y-m-d');
        [$from, $to] = $slept[$day] ?? [
            $morning->modify('-1 day')->setTime(self::NIGHT_FROM, 0)->getTimestamp(),
            $morning->setTime(self::NIGHT_TO, 0)->getTimestamp(),
        ];

        return $at->getTimestamp() > $from && $at->getTimestamp() < $to ? $day : null;
    }

    /** @return list<array<string, mixed>> */
    private function marked(int $userId, string $from, string $to): array
    {
        $slept = $this->slept($userId, $from, Clock::shiftDate($to, -1));

        return array_map(static function (array $one) use ($slept): array {
            $night = self::nightOf(new DateTimeImmutable($one['logged_at']), $slept);

            return $one + ['night' => $night !== null, 'night_of' => $night];
        }, $this->between($userId, $from, $to));
    }

    /**
     * When each night's sleep began and ended. Getting up can split a night in two, so it runs from the first to the last. A nap is no night.
     *
     * @return array<string, array{0: int, 1: int}>
     */
    private function slept(int $userId, string $from, string $to): array
    {
        $rows = $this->db->fetchAll(
            "SELECT started_at, ended_at FROM health_samples
             WHERE user_id = ? AND kind = 'sleep' AND hidden_at IS NULL AND ended_at >= ? AND ended_at < ?",
            [$userId, $this->startOf($from), $this->startOf(Clock::shiftDate($to, -1))]
        );
        $out = [];
        foreach ($rows as $row) {
            $start = $this->local((string) $row['started_at']);
            $end = $this->local((string) $row['ended_at']);
            $hour = (int) $start->format('G');
            if ($hour >= 6 && $hour < 18) {
                continue;
            }
            $day = $end->format('Y-m-d');
            $old = $out[$day] ?? [PHP_INT_MAX, 0];
            $out[$day] = [min($old[0], $start->getTimestamp()), max($old[1], $end->getTimestamp())];
        }

        return $out;
    }

    protected function entry(array $row): array
    {
        $color = $row['color'] !== null ? (int) $row['color'] : null;

        return ['color' => $color, 'color_label' => $color === null ? null : self::COLORS[$color], 'amount' => $row['amount'] !== null ? (string) $row['amount'] : null]
            + $this->base($row);
    }
}
