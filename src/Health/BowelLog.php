<?php

declare(strict_types=1);

namespace Dashboard\Health;

use Dashboard\DB\Database;
use Dashboard\Support\Clock;
use Dashboard\Support\NotFoundException;
use Dashboard\Support\ValidationException;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Bowel movements by Bristol type, to spot constipation and changes.
 */
final class BowelLog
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

    private const NOTES_MAX = 1000;

    private const COLUMNS = 'id, logged_at, bristol_type, tags, notes, source';

    public function __construct(private readonly Database $db, private readonly Clock $clock) {}

    /**
     * @param array<string, mixed> $input bristol_type, and optional logged_at, tags, notes, and client_id
     * @return array{entry: array<string, mixed>, repeated: bool}
     */
    public function add(int $userId, array $input, string $source = 'manual'): array
    {
        $client = DrinkLog::clientId($input['client_id'] ?? null);
        $id = $this->db->fetchScalar(
            'INSERT INTO bowel_movements (user_id, logged_at, bristol_type, tags, notes, source, client_id) VALUES (?, ?, ?, ?::jsonb, ?, ?, ?)
             ON CONFLICT DO NOTHING RETURNING id',
            [
                $userId, self::moment($this->clock, $input['logged_at'] ?? null), self::type($input['bristol_type'] ?? null),
                self::tags($input['tags'] ?? []), self::notes($input['notes'] ?? null), $source, $client,
            ]
        );
        if (!is_numeric($id)) {
            $id = $this->db->fetchScalar('SELECT id FROM bowel_movements WHERE user_id = ? AND client_id = ?', [$userId, $client]);

            return ['entry' => $this->get($userId, (int) $id), 'repeated' => true];
        }

        return ['entry' => $this->get($userId, (int) $id), 'repeated' => false];
    }

    /**
     * Fields that are left out stay as they are.
     *
     * @param array<string, mixed> $input
     * @return array{entry: array<string, mixed>}
     */
    public function update(int $userId, int $id, array $input): array
    {
        $this->get($userId, $id);
        $set = [];
        $values = [];
        if (array_key_exists('logged_at', $input)) {
            $set[] = 'logged_at = ?';
            $values[] = self::moment($this->clock, $input['logged_at']);
        }
        if (array_key_exists('bristol_type', $input)) {
            $set[] = 'bristol_type = ?';
            $values[] = self::type($input['bristol_type']);
        }
        if (array_key_exists('tags', $input)) {
            $set[] = 'tags = ?::jsonb';
            $values[] = self::tags($input['tags']);
        }
        if (array_key_exists('notes', $input)) {
            $set[] = 'notes = ?';
            $values[] = self::notes($input['notes']);
        }
        if ($set === []) {
            throw ValidationException::withFields(['bristol_type' => 'Send a field to change.']);
        }
        $this->db->execute(
            'UPDATE bowel_movements SET ' . implode(', ', $set) . ", updated_at = now() AT TIME ZONE 'UTC' WHERE id = ? AND user_id = ?",
            [...$values, $id, $userId]
        );

        return ['entry' => $this->get($userId, $id)];
    }

    /** @return array{removed: bool} */
    public function delete(int $userId, int $id): array
    {
        $this->get($userId, $id);
        $this->db->execute('DELETE FROM bowel_movements WHERE id = ? AND user_id = ?', [$id, $userId]);

        return ['removed' => true];
    }

    /**
     * Take back a phone tap by the id the phone gave it.
     *
     * @param array<string, mixed> $input
     * @return array{removed: bool}
     */
    public function undo(int $userId, array $input): array
    {
        $client = DrinkLog::clientId($input['client_id'] ?? null, true);

        return ['removed' => $this->db->execute('DELETE FROM bowel_movements WHERE user_id = ? AND client_id = ?', [$userId, $client]) > 0];
    }

    /**
     * Entries from one local day to another, newest first, and the runs of days with nothing logged.
     *
     * @return array{from: string, to: string, entries: list<array<string, mixed>>, gaps: list<array{from: string, to: string, days: int}>}
     */
    public function list(int $userId, ?string $from = null, ?string $to = null): array
    {
        $today = $this->clock->today();
        $to = min(self::day($to, 'to') ?? $today, $today);
        $from = self::day($from, 'from') ?? Clock::shiftDate($to, 29);
        if ($from > $to) {
            throw ValidationException::withFields(['from' => 'from has to be on or before to.']);
        }
        $rows = $this->db->fetchAll(
            'SELECT ' . self::COLUMNS . ' FROM bowel_movements WHERE user_id = ? AND logged_at >= ? AND logged_at < ? ORDER BY logged_at DESC, id DESC',
            [$userId, $this->startOf($from), $this->startOf(Clock::shiftDate($to, -1))]
        );
        $entries = array_map($this->entry(...), $rows);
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
        $row = $this->db->fetchOne('SELECT ' . self::COLUMNS . ' FROM bowel_movements WHERE user_id = ? ORDER BY logged_at DESC, id DESC LIMIT 1', [$userId]);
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

    /** @return array<string, mixed> */
    private function get(int $userId, int $id): array
    {
        $row = $this->db->fetchOne('SELECT ' . self::COLUMNS . ' FROM bowel_movements WHERE id = ? AND user_id = ?', [$id, $userId]);
        if ($row === null) {
            throw new NotFoundException('Bowel movement not found.');
        }

        return $this->entry($row);
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function entry(array $row): array
    {
        $local = $this->local((string) $row['logged_at']);
        $type = (int) $row['bristol_type'];

        return [
            'id' => (int) $row['id'],
            'logged_at' => $local->format('Y-m-d\TH:i:sP'),
            'date' => $local->format('Y-m-d'),
            'time' => $local->format('g:i A'),
            'bristol_type' => $type,
            'type_label' => self::TYPES[$type],
            'tags' => json_decode((string) $row['tags'], true) ?: [],
            'notes' => $row['notes'] !== null ? (string) $row['notes'] : null,
            'source' => (string) $row['source'],
        ];
    }

    private function local(string $utc): DateTimeImmutable
    {
        return self::utc($utc)->setTimezone($this->clock->timezone());
    }

    private static function utc(string $value): DateTimeImmutable
    {
        return new DateTimeImmutable($value, new DateTimeZone('UTC'));
    }

    /** UTC moment a local day starts. */
    private function startOf(string $day): string
    {
        return $this->clock->utcString(new DateTimeImmutable($day . ' 00:00:00', $this->clock->timezone()));
    }

    /** Now when it is empty. Never in the future. */
    public static function moment(Clock $clock, mixed $value): string
    {
        $now = $clock->now();
        if ($value === null || $value === '') {
            return $clock->utcString($now);
        }
        try {
            $when = $clock->parse(is_string($value) ? $value : '');
        } catch (\InvalidArgumentException $e) {
            throw ValidationException::withFields(['logged_at' => $e->getMessage()]);
        }
        // A phone's clock can run a little ahead.
        if ($when > $now->modify('+5 minutes')) {
            throw ValidationException::withFields(['logged_at' => 'The time cannot be in the future.']);
        }

        return $clock->utcString(min($when, $now));
    }

    private static function day(?string $value, string $field): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        try {
            return Clock::normalizeDate($value);
        } catch (\InvalidArgumentException $e) {
            throw ValidationException::withFields([$field => $e->getMessage()]);
        }
    }

    private static function type(mixed $value): int
    {
        $type = filter_var($value, FILTER_VALIDATE_INT);
        if ($type === false || !isset(self::TYPES[$type])) {
            throw ValidationException::withFields(['bristol_type' => 'Pick a type from 1 to 7.']);
        }

        return $type;
    }

    private static function tags(mixed $value): string
    {
        $tags = is_array($value) ? array_values(array_unique($value, SORT_REGULAR)) : ($value === null || $value === '' ? [] : [$value]);
        foreach ($tags as $tag) {
            if (!in_array($tag, self::TAGS, true)) {
                throw ValidationException::withFields(['tags' => 'Tags are ' . implode(', ', self::TAGS) . '.']);
            }
        }

        return json_encode($tags, JSON_THROW_ON_ERROR);
    }

    private static function notes(mixed $value): ?string
    {
        if ($value !== null && !is_string($value)) {
            throw ValidationException::withFields(['notes' => 'Notes must be text.']);
        }
        $notes = trim((string) $value);
        if (mb_strlen($notes) > self::NOTES_MAX) {
            throw ValidationException::withFields(['notes' => 'Notes can be up to ' . number_format(self::NOTES_MAX) . ' characters.']);
        }

        return $notes === '' ? null : $notes;
    }
}
