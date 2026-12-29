<?php

declare(strict_types=1);

namespace Dashboard\Calendar;

use DateTimeImmutable;
use DateTimeZone;
use Dashboard\CloudStorage\CredentialCrypto;
use Dashboard\DB\Database;
use Dashboard\Digest\DigestUrl;
use Dashboard\Support\Clock;
use Dashboard\Support\NotFoundException;
use Dashboard\Support\ValidationException;

/**
 * Calendars read from their iCalendar address, any number of them. Read only: nothing is sent back.
 * The address is kept encrypted and only its host is shown, since a secret address is a password.
 */
final class CalendarService
{
    public const MAX_SOURCES = 20;

    public const COLORS = ['blue', 'green', 'amber', 'red', 'purple', 'gray'];

    private const BACK_DAYS = 31;

    private const AHEAD_DAYS = 400;

    private const MAX_BYTES = 10_000_000;

    /** @var \Closure(string): string */
    private readonly \Closure $fetch;

    /** @param (callable(string): string)|null $fetch gives the text at an address, or throws */
    public function __construct(private readonly Database $db, private readonly Clock $clock, ?callable $fetch = null)
    {
        $this->fetch = $fetch === null ? self::download(...) : $fetch(...);
    }

    /** @return array{calendars: list<array<string, mixed>>, colors: list<string>} */
    public function sources(int $userId): array
    {
        $rows = $this->db->fetchAll(
            'SELECT s.*, (SELECT COUNT(*) FROM calendar_events e WHERE e.source_id = s.id) AS events
             FROM calendar_sources s WHERE s.user_id = ? ORDER BY lower(s.name), s.id',
            [$userId]
        );

        return ['calendars' => array_map(self::present(...), $rows), 'colors' => self::COLORS];
    }

    /**
     * @param array<string, mixed> $input
     * @return array{calendar: array<string, mixed>}
     */
    public function add(int $userId, array $input): array
    {
        if ((int) $this->db->fetchScalar('SELECT COUNT(*) FROM calendar_sources WHERE user_id = ?', [$userId]) >= self::MAX_SOURCES) {
            throw ValidationException::withFields(['url' => 'There are already ' . self::MAX_SOURCES . ' calendars. Remove one first.']);
        }
        $set = $this->clean($input, null);
        $columns = array_keys($set);
        $id = (int) $this->db->fetchScalar(
            'INSERT INTO calendar_sources (user_id, ' . implode(', ', $columns) . ') VALUES (?' . str_repeat(', ?', count($columns)) . ') RETURNING id',
            [$userId, ...array_values($set)]
        );
        $this->sync($id);

        return ['calendar' => $this->one($userId, $id)];
    }

    /**
     * @param array<string, mixed> $input
     * @return array{calendar: array<string, mixed>}
     */
    public function update(int $userId, int $id, array $input): array
    {
        $old = $this->find($userId, $id);
        $set = $this->clean($input, $old);
        $this->db->execute(
            'UPDATE calendar_sources SET ' . implode(', ', array_map(static fn (string $column): string => $column . ' = ?', array_keys($set)))
                . (isset($set['url']) ? ', content_hash = NULL' : '') . ' WHERE id = ? AND user_id = ?',
            [...array_values($set), $id, $userId]
        );
        if (isset($set['url']) || ($set['enabled'] === 1 && !self::truthy($old['enabled']))) {
            $this->sync($id);
        }

        return ['calendar' => $this->one($userId, $id)];
    }

    /** @return array{ok: true, id: int} */
    public function delete(int $userId, int $id, bool $confirm): array
    {
        $this->find($userId, $id);
        if (!$confirm) {
            throw ValidationException::withFields(['confirm' => 'Removing a calendar needs confirm set to true.']);
        }
        $this->db->execute('DELETE FROM calendar_sources WHERE id = ? AND user_id = ?', [$id, $userId]);

        return ['ok' => true, 'id' => $id];
    }

    /**
     * Read every calendar that is on, for everyone or for one person. One that fails keeps its last events.
     *
     * @return array{checked: int, failed: int}
     */
    public function syncAll(?int $userId = null): array
    {
        $ids = $this->db->fetchAll(
            'SELECT id FROM calendar_sources WHERE enabled AND (?::bigint = 0 OR user_id = ?::bigint) ORDER BY id',
            [$userId ?? 0, $userId ?? 0]
        );
        $failed = 0;
        foreach ($ids as $row) {
            $failed += $this->sync((int) $row['id']) ? 0 : 1;
        }

        return ['checked' => count($ids), 'failed' => $failed];
    }

    /**
     * What happens on these days, across every calendar that is on.
     *
     * @return array{from: string, to: string, events: list<array<string, mixed>>, problems: list<string>}
     */
    public function events(int $userId, ?string $from, ?string $to, bool $homeOnly = false): array
    {
        $today = $this->clock->today();
        try {
            $from = Clock::normalizeDate($from === null || $from === '' ? $today : $from);
            $to = Clock::normalizeDate($to === null || $to === '' ? Clock::shiftDate($from, -30) : $to);
        } catch (\InvalidArgumentException $e) {
            throw ValidationException::withFields(['from' => $e->getMessage()]);
        }
        if ($to < $from || $to > Clock::shiftDate($from, -self::AHEAD_DAYS)) {
            throw ValidationException::withFields(['to' => 'to must be from 0 to ' . self::AHEAD_DAYS . ' days after from.']);
        }
        $rows = $this->db->fetchAll(
            'SELECT e.*, s.name AS calendar, s.color FROM calendar_events e JOIN calendar_sources s ON s.id = e.source_id
             WHERE s.user_id = ? AND s.enabled AND (? = 0 OR s.show_home) AND e.first_day <= ? AND e.last_day >= ?
             ORDER BY e.first_day, e.all_day DESC, e.starts_at, e.id LIMIT 1000',
            [$userId, $homeOnly ? 1 : 0, $to, $from]
        );
        $problems = [];
        foreach ($this->sources($userId)['calendars'] as $source) {
            if ($source['enabled'] && $source['error'] !== null) {
                $problems[] = $source['name'] . ': ' . $source['error'];
            }
        }
        $zone = $this->clock->timezone();
        $utc = new DateTimeZone('UTC');

        return ['from' => $from, 'to' => $to, 'events' => array_map(static function (array $row) use ($zone, $utc): array {
            $day = self::truthy($row['all_day']);

            return [
                'title' => (string) $row['title'],
                'location' => (string) $row['location'],
                'all_day' => $day,
                'first_day' => (string) $row['first_day'],
                'last_day' => (string) $row['last_day'],
                'starts_at' => $day ? null : (new DateTimeImmutable((string) $row['starts_at'], $utc))->setTimezone($zone)->format(DATE_ATOM),
                'ends_at' => $day ? null : (new DateTimeImmutable((string) $row['ends_at'], $utc))->setTimezone($zone)->format(DATE_ATOM),
                'calendar_id' => (int) $row['source_id'],
                'calendar' => (string) $row['calendar'],
                'color' => (string) $row['color'],
            ];
        }, $rows), 'problems' => $problems];
    }

    public function connected(int $userId): bool
    {
        return (int) $this->db->fetchScalar('SELECT COUNT(*) FROM calendar_sources WHERE user_id = ? AND enabled', [$userId]) > 0;
    }

    private function sync(int $id): bool
    {
        $row = $this->db->fetchOne('SELECT * FROM calendar_sources WHERE id = ?', [$id]);
        if ($row === null) {
            return true;
        }
        $now = $this->clock->utcString($this->clock->now());
        $today = $this->clock->today();
        try {
            $text = ($this->fetch)((string) (CredentialCrypto::decryptJson((string) $row['url'])['url'] ?? ''));
            if (!Ics::looksRight($text)) {
                throw new \RuntimeException('That address did not answer with a calendar. Use the iCal address, not the page.');
            }
            $hash = hash('sha256', $text);
            // The window moves each day, so an unchanged calendar is still read once a day.
            if ($hash !== $row['content_hash'] || $row['synced_on'] !== $today) {
                $this->store($id, (string) $row['url'], $text, $hash, $today);
            }
        } catch (\Throwable $e) {
            $said = $e instanceof \RuntimeException && !$e instanceof \PDOException ? $e->getMessage()
                : ($e instanceof ValidationException ? (string) (array_values($e->fields())[0] ?? '') : 'This calendar could not be read.');
            $this->db->execute('UPDATE calendar_sources SET tried_at = ?, error = ? WHERE id = ?', [$now, mb_substr($said === '' ? 'This calendar could not be read.' : $said, 0, 200), $id]);

            return false;
        }
        $this->db->execute('UPDATE calendar_sources SET tried_at = ?, synced_at = ?, error = NULL WHERE id = ?', [$now, $now, $id]);

        return true;
    }

    private function store(int $id, string $url, string $text, string $hash, string $today): void
    {
        $zone = $this->clock->timezone();
        $utc = new DateTimeZone('UTC');
        $from = new DateTimeImmutable(Clock::shiftDate($today, self::BACK_DAYS), $zone);
        $events = Ics::events($text, $from, new DateTimeImmutable(Clock::shiftDate($today, -self::AHEAD_DAYS), $zone), $zone);
        $this->db->transaction(function () use ($id, $url, $events, $hash, $today, $zone, $utc): void {
            // Another sync may be running, or the address may have changed while this one read it.
            $current = $this->db->fetchScalar('SELECT url FROM calendar_sources WHERE id = ? FOR UPDATE', [$id]);
            if ($current !== $url) {
                return;
            }
            $this->db->execute('DELETE FROM calendar_events WHERE source_id = ?', [$id]);
            foreach (array_chunk($events, 200) as $chunk) {
                $values = [];
                foreach ($chunk as $one) {
                    $first = $one['start']->setTimezone($zone)->format('Y-m-d');
                    // The end is the moment after, so midnight belongs to the day before.
                    $last = $one['end'] > $one['start'] ? $one['end']->modify('-1 second')->setTimezone($zone)->format('Y-m-d') : $first;
                    array_push(
                        $values,
                        $id,
                        $one['title'],
                        $one['location'],
                        $one['start']->setTimezone($utc)->format('Y-m-d H:i:s'),
                        $one['end']->setTimezone($utc)->format('Y-m-d H:i:s'),
                        (int) $one['all_day'],
                        $first,
                        $last
                    );
                }
                $this->db->execute(
                    'INSERT INTO calendar_events (source_id, title, location, starts_at, ends_at, all_day, first_day, last_day) VALUES '
                        . implode(', ', array_fill(0, count($chunk), '(?, ?, ?, ?, ?, ?::int::boolean, ?, ?)')),
                    $values
                );
            }
            $this->db->execute('UPDATE calendar_sources SET content_hash = ?, synced_on = ? WHERE id = ?', [$hash, $today, $id]);
        });
    }

    /**
     * @param array<string, mixed> $input
     * @param array<string, mixed>|null $old
     * @return array<string, mixed>
     */
    private function clean(array $input, ?array $old): array
    {
        $errors = [];
        $name = $input['name'] ?? $old['name'] ?? '';
        $name = is_string($name) ? trim($name) : '';
        if ($name === '' || mb_strlen($name) > 80) {
            $errors['name'] = 'Name must be 1 to 80 characters.';
        }
        $color = $input['color'] ?? $old['color'] ?? 'blue';
        if (!in_array($color, self::COLORS, true)) {
            $errors['color'] = 'color must be ' . implode(', ', self::COLORS) . '.';
        }
        $set = ['name' => $name, 'color' => $color];
        foreach (['show_home', 'enabled'] as $key) {
            $set[$key] = (int) self::truthy($input[$key] ?? $old[$key] ?? true);
        }
        $url = is_string($input['url'] ?? null) ? trim($input['url']) : '';
        if ($url === '' && $old === null) {
            $errors['url'] = 'Paste the calendar\'s iCal address.';
        } elseif ($url !== '') {
            $url = (string) preg_replace('#^webcals?://#i', 'https://', $url);
            try {
                $set['url'] = CredentialCrypto::encryptJson(['url' => DigestUrl::assert($url)]);
                $set['host'] = mb_substr((string) parse_url($url, PHP_URL_HOST), 0, 255);
            } catch (ValidationException $e) {
                $errors += $e->fields();
            }
        }
        if ($errors !== []) {
            throw ValidationException::withFields($errors);
        }

        return $set;
    }

    /** Each hop is checked, so a redirect cannot lead to something on this network. */
    private static function download(string $url): string
    {
        for ($hop = 0; $hop < 4; $hop++) {
            DigestUrl::assert($url);
            $context = stream_context_create(['http' => [
                'timeout' => 20, 'follow_location' => 0, 'ignore_errors' => true, 'header' => "Accept: text/calendar\r\nUser-Agent: life-dashboard\r\n",
            ]]);
            $text = @file_get_contents($url, false, $context, 0, self::MAX_BYTES + 1);
            $headers = $http_response_header ?? [];
            if ($text === false || $headers === []) {
                throw new \RuntimeException('The calendar did not answer.');
            }
            $status = preg_match('/\s(\d{3})\b/', (string) $headers[0], $m) === 1 ? (int) $m[1] : 0;
            if (in_array($status, [301, 302, 303, 307, 308], true)) {
                $next = '';
                foreach ($headers as $line) {
                    $next = stripos($line, 'location:') === 0 ? trim(substr($line, 9)) : $next;
                }
                if (str_starts_with($next, '/') && !str_starts_with($next, '//')) {
                    $next = 'https://' . parse_url($url, PHP_URL_HOST) . $next;
                }
                $url = $next;
                continue;
            }
            if ($status !== 200) {
                throw new \RuntimeException($status === 401 || $status === 403 || $status === 404
                    ? 'The calendar refused that address (' . $status . '). Copy it again.' : 'The calendar answered ' . $status . '.');
            }
            if (strlen($text) > self::MAX_BYTES) {
                throw new \RuntimeException('That calendar is larger than 10 MB.');
            }

            return $text;
        }
        throw new \RuntimeException('That address redirects too many times.');
    }

    /** @return array<string, mixed> */
    private function find(int $userId, int $id): array
    {
        return $this->db->fetchOne('SELECT * FROM calendar_sources WHERE id = ? AND user_id = ?', [$id, $userId])
            ?? throw new NotFoundException('That calendar is not here.');
    }

    /** @return array<string, mixed> */
    private function one(int $userId, int $id): array
    {
        return array_column($this->sources($userId)['calendars'], null, 'id')[$id] ?? throw new NotFoundException('That calendar is not here.');
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function present(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'name' => (string) $row['name'],
            'host' => (string) $row['host'],
            'color' => (string) $row['color'],
            'show_home' => self::truthy($row['show_home']),
            'enabled' => self::truthy($row['enabled']),
            'events' => (int) $row['events'],
            'synced_at' => $row['synced_at'] === null ? null : str_replace(' ', 'T', (string) $row['synced_at']) . 'Z',
            'error' => $row['error'],
        ];
    }

    private static function truthy(mixed $value): bool
    {
        return in_array($value, [true, 1, '1', 't', 'true', 'on'], true);
    }
}
