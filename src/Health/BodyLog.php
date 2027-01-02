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
 * What the bowel log and the pee log share: an entry has a time, tags, notes, and the id of the phone tap it came from.
 * Each log adds its own fields, and what its numbers mean.
 */
abstract class BodyLog
{
    public const TAGS = [];

    protected const TABLE = '';

    /** The columns only this log has. */
    protected const OWN = [];

    protected const MISSING = 'Entry not found.';

    private const NOTES_MAX = 1000;

    final public function __construct(protected readonly Database $db, protected readonly Clock $clock) {}

    /** One of this log's own fields, checked. */
    abstract protected static function value(string $field, mixed $value): int|string|null;

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    abstract protected function entry(array $row): array;

    protected static function columns(): string
    {
        return 'id, logged_at, ' . implode(', ', static::OWN) . ', tags, notes, source';
    }

    /**
     * @param array<string, mixed> $input this log's own fields, and optional logged_at, tags, notes, and client_id
     * @return array{entry: array<string, mixed>, repeated: bool}
     */
    public function add(int $userId, array $input, string $source = 'manual'): array
    {
        $client = DrinkLog::clientId($input['client_id'] ?? null);
        $own = array_map(static fn (string $field): int|string|null => static::value($field, $input[$field] ?? null), static::OWN);
        $id = $this->db->fetchScalar(
            'INSERT INTO ' . static::TABLE . ' (user_id, logged_at, tags, notes, source, client_id, ' . implode(', ', static::OWN) . ')
             VALUES (?, ?, ?::jsonb, ?, ?, ?' . str_repeat(', ?', count($own)) . ') ON CONFLICT DO NOTHING RETURNING id',
            [$userId, self::moment($this->clock, $input['logged_at'] ?? null), self::tags($input['tags'] ?? []), self::notes($input['notes'] ?? null), $source, $client, ...$own]
        );
        if (!is_numeric($id)) {
            $id = $this->db->fetchScalar('SELECT id FROM ' . static::TABLE . ' WHERE user_id = ? AND client_id = ?', [$userId, $client]);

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
        foreach (['logged_at', 'tags', 'notes', ...static::OWN] as $field) {
            if (!array_key_exists($field, $input)) {
                continue;
            }
            $set[] = $field . ' = ?' . ($field === 'tags' ? '::jsonb' : '');
            $values[] = match ($field) {
                'logged_at' => self::moment($this->clock, $input[$field]),
                'tags' => self::tags($input[$field]),
                'notes' => self::notes($input[$field]),
                default => static::value($field, $input[$field]),
            };
        }
        if ($set === []) {
            throw ValidationException::withFields(['logged_at' => 'Send a field to change.']);
        }
        $this->db->execute(
            'UPDATE ' . static::TABLE . ' SET ' . implode(', ', $set) . ", updated_at = now() AT TIME ZONE 'UTC' WHERE id = ? AND user_id = ?",
            [...$values, $id, $userId]
        );

        return ['entry' => $this->get($userId, $id)];
    }

    /** @return array{removed: bool} */
    public function delete(int $userId, int $id): array
    {
        $this->get($userId, $id);
        $this->db->execute('DELETE FROM ' . static::TABLE . ' WHERE id = ? AND user_id = ?', [$id, $userId]);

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

        return ['removed' => $this->db->execute('DELETE FROM ' . static::TABLE . ' WHERE user_id = ? AND client_id = ?', [$userId, $client]) > 0];
    }

    /**
     * The local days asked for. The default is the last 30.
     *
     * @return array{0: string, 1: string}
     */
    protected function span(?string $from, ?string $to): array
    {
        $today = $this->clock->today();
        $to = min(self::day($to, 'to') ?? $today, $today);
        $from = self::day($from, 'from') ?? Clock::shiftDate($to, 29);
        if ($from > $to) {
            throw ValidationException::withFields(['from' => 'from has to be on or before to.']);
        }

        return [$from, $to];
    }

    /** @return list<array<string, mixed>> the entries of these local days, newest first */
    protected function between(int $userId, string $from, string $to): array
    {
        return array_map($this->entry(...), $this->db->fetchAll(
            'SELECT ' . self::columns() . ' FROM ' . static::TABLE . ' WHERE user_id = ? AND logged_at >= ? AND logged_at < ? ORDER BY logged_at DESC, id DESC',
            [$userId, $this->startOf($from), $this->startOf(Clock::shiftDate($to, -1))]
        ));
    }

    /** @return array<string, mixed> */
    protected function get(int $userId, int $id): array
    {
        $row = $this->db->fetchOne('SELECT ' . self::columns() . ' FROM ' . static::TABLE . ' WHERE id = ? AND user_id = ?', [$id, $userId]);
        if ($row === null) {
            throw new NotFoundException(static::MISSING);
        }

        return $this->entry($row);
    }

    /**
     * What every entry shows.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    protected function base(array $row): array
    {
        $local = $this->local((string) $row['logged_at']);

        return [
            'id' => (int) $row['id'],
            'logged_at' => $local->format('Y-m-d\TH:i:sP'),
            'date' => $local->format('Y-m-d'),
            'time' => $local->format('g:i A'),
            'tags' => json_decode((string) $row['tags'], true) ?: [],
            'notes' => $row['notes'] !== null ? (string) $row['notes'] : null,
            'source' => (string) $row['source'],
        ];
    }

    protected function local(string $utc): DateTimeImmutable
    {
        return self::utc($utc)->setTimezone($this->clock->timezone());
    }

    protected static function utc(string $value): DateTimeImmutable
    {
        return new DateTimeImmutable($value, new DateTimeZone('UTC'));
    }

    /** UTC moment a local day starts. */
    protected function startOf(string $day): string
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

    protected static function day(?string $value, string $field): ?string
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

    protected static function tags(mixed $value): string
    {
        $tags = is_array($value) ? array_values(array_unique($value, SORT_REGULAR)) : ($value === null || $value === '' ? [] : [$value]);
        foreach ($tags as $tag) {
            if (!in_array($tag, static::TAGS, true)) {
                throw ValidationException::withFields(['tags' => 'Tags are ' . implode(', ', static::TAGS) . '.']);
            }
        }

        return json_encode($tags, JSON_THROW_ON_ERROR);
    }

    protected static function notes(mixed $value): ?string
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
