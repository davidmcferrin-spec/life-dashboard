<?php

declare(strict_types=1);

namespace Dashboard\Health;

use Dashboard\Support\ValidationException;

/**
 * Cursor and offset paging for a capped health list. The cursor is the next offset.
 */
final class HealthPage
{
    /**
     * @return array{limit: int, offset: int}
     */
    public static function parse(mixed $limit, mixed $offset, mixed $cursor, int $default, int $max): array
    {
        $size = $default;
        if ($limit !== null && $limit !== '') {
            if (!is_numeric($limit) || (int) $limit < 1) {
                throw ValidationException::withFields(['limit' => 'Limit must be a positive number.']);
            }
            $size = min($max, (int) $limit);
        }
        $start = 0;
        if ($cursor !== null && $cursor !== '') {
            $start = self::offsetOf((string) $cursor);
        } elseif ($offset !== null && $offset !== '') {
            if (!is_numeric($offset) || (int) $offset < 0) {
                throw ValidationException::withFields(['offset' => 'Offset must be zero or more.']);
            }
            $start = (int) $offset;
        }
        if ($start > 100000) {
            throw ValidationException::withFields(['offset' => 'Offset must be 100000 or less.']);
        }

        return ['limit' => $size, 'offset' => $start];
    }

    /**
     * @param list<array<string, mixed>> $rows fetched with limit + 1
     * @return array{rows: list<array<string, mixed>>, limit: int, offset: int, next_cursor: string|null}
     */
    public static function slice(array $rows, int $limit, int $offset): array
    {
        $more = count($rows) > $limit;
        if ($more) {
            $rows = array_slice($rows, 0, $limit);
        }

        return [
            'rows' => $rows,
            'limit' => $limit,
            'offset' => $offset,
            'next_cursor' => $more ? (string) ($offset + $limit) : null,
        ];
    }

    public static function offsetOf(string $cursor): int
    {
        if (preg_match('/^\d{1,9}$/', $cursor) !== 1) {
            throw ValidationException::withFields(['cursor' => 'Cursor must be the next_cursor from the previous page.']);
        }

        return (int) $cursor;
    }
}
