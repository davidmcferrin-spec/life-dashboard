<?php

declare(strict_types=1);

namespace Dashboard\Health;

use Dashboard\Support\Clock;
use Dashboard\Support\NotFoundException;
use Dashboard\Support\ValidationException;
use Dashboard\Tracking\Services;
use DateTimeImmutable;
use DateTimeZone;

/**
 * AG1 and coffee, and what they add to the day's water. The water total stays in the water_ml tracker.
 * Each row remembers the ml it added, so an edit or a delete changes the total by exactly that much.
 */
final class DrinkLog
{
    public const NAMES = ['ag1' => 'AG1', 'coffee' => 'Coffee'];

    /** Coffees after this many in one day are logged but are not water. */
    public const COFFEES_THAT_COUNT = 2;

    private const BACK_DAYS = 7;

    public function __construct(private readonly Services $svc) {}

    /**
     * Log one drink. AG1 is once a day, so a second tap returns the first.
     *
     * @param array<string, mixed> $input kind, and optional logged_at, ml, and client_id
     * @return array<string, mixed> today's water and drinks, with the drink and whether it was already logged
     */
    public function add(int $userId, array $input, string $source = 'manual'): array
    {
        $kind = strtolower(trim((string) ($input['kind'] ?? '')));
        if (!isset(self::NAMES[$kind])) {
            throw ValidationException::withFields(['kind' => 'Drink is ag1 or coffee.']);
        }
        $client = self::clientId($input['client_id'] ?? null);
        $at = BowelLog::moment($this->svc->clock, $input['logged_at'] ?? null);
        $date = $this->recentDay($at);
        $display = (new HealthDisplay($this->svc->db))->get($userId);
        $ml = self::ml($input['ml'] ?? $display[$kind . '_ml']);

        return $this->svc->db->transaction(function () use ($userId, $kind, $client, $at, $date, $ml, $source): array {
            $this->lock($userId);
            $id = $this->svc->db->fetchScalar(
                'INSERT INTO drink_logs (user_id, kind, logged_at, local_date, ml, source, client_id) VALUES (?, ?, ?, ?, ?, ?, ?)
                 ON CONFLICT DO NOTHING RETURNING id',
                [$userId, $kind, $at, $date, $ml, $source, $client]
            );
            $repeated = !is_numeric($id);
            if ($repeated) {
                $id = $this->svc->db->fetchScalar(
                    "SELECT id FROM drink_logs WHERE user_id = ? AND (client_id = ? OR (? = 'ag1' AND kind = 'ag1' AND local_date = ?)) ORDER BY client_id = ? DESC NULLS LAST LIMIT 1",
                    [$userId, $client, $kind, $date, $client]
                );
            } else {
                $this->settle($userId, $date);
            }

            return $this->today($userId) + ['drink' => $this->get($userId, (int) $id), 'repeated' => $repeated];
        });
    }

    /**
     * @param array<string, mixed> $input logged_at or ml
     * @return array<string, mixed>
     */
    public function update(int $userId, int $id, array $input): array
    {
        return $this->svc->db->transaction(function () use ($userId, $id, $input): array {
            $this->lock($userId);
            $row = $this->row($userId, $id);
            $at = array_key_exists('logged_at', $input) ? BowelLog::moment($this->svc->clock, $input['logged_at']) : (string) $row['logged_at'];
            $ml = array_key_exists('ml', $input) ? self::ml($input['ml']) : (int) $row['ml'];
            $old = (string) $row['local_date'];
            $this->recentDay((string) $row['logged_at']);
            $new = $this->recentDay($at);
            if ($new !== $old && $row['kind'] === 'ag1' && $this->svc->db->fetchScalar("SELECT 1 FROM drink_logs WHERE user_id = ? AND kind = 'ag1' AND local_date = ?", [$userId, $new])) {
                throw ValidationException::withFields(['logged_at' => 'AG1 is already logged for that day.']);
            }
            if ($new !== $old) {
                // Its water leaves the old day before the row joins the new one.
                $this->water($userId, -(int) $row['water_ml'], $old);
                $row['water_ml'] = 0;
            }
            $this->svc->db->execute('UPDATE drink_logs SET logged_at = ?, local_date = ?, ml = ?, water_ml = ? WHERE id = ?', [$at, $new, $ml, (int) $row['water_ml'], $id]);
            foreach (array_unique([$old, $new]) as $date) {
                $this->settle($userId, $date);
            }

            return $this->today($userId) + ['drink' => $this->get($userId, $id)];
        });
    }

    /** @return array<string, mixed> */
    public function delete(int $userId, int $id): array
    {
        return $this->svc->db->transaction(function () use ($userId, $id): array {
            $this->lock($userId);
            $row = $this->row($userId, $id);
            $this->recentDay((string) $row['logged_at']);
            $this->svc->db->execute('DELETE FROM drink_logs WHERE id = ?', [$id]);
            $this->water($userId, -(int) $row['water_ml'], (string) $row['local_date']);
            $this->settle($userId, (string) $row['local_date']);

            return $this->today($userId) + ['removed' => true];
        });
    }

    /**
     * Take back a phone tap by the id the phone gave it.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function undo(int $userId, array $input): array
    {
        $id = $this->svc->db->fetchScalar('SELECT id FROM drink_logs WHERE user_id = ? AND client_id = ?', [$userId, self::clientId($input['client_id'] ?? null, true)]);

        return is_numeric($id) ? $this->delete($userId, (int) $id) : $this->today($userId) + ['removed' => false];
    }

    /**
     * Today's water with today's drinks. The phone, Home, and the Health page read this.
     *
     * @return array<string, mixed>
     */
    public function today(int $userId): array
    {
        $water = (new WaterLog($this->svc))->today($userId);
        $display = (new HealthDisplay($this->svc->db))->get($userId);
        $rows = $this->rows($userId, $water['date'], $water['date']);
        $ag1 = array_values(array_filter($rows, static fn (array $row): bool => $row['kind'] === 'ag1'))[0] ?? null;

        return $water + ['drinks' => [
            'ag1' => $ag1,
            'coffees' => count(array_filter($rows, static fn (array $row): bool => $row['kind'] === 'coffee')),
            'coffees_that_count' => self::COFFEES_THAT_COUNT,
            'ag1_ml' => $display['ag1_ml'],
            'coffee_ml' => $display['coffee_ml'],
            'entries' => $rows,
        ]];
    }

    /**
     * Drinks over the last days, and how steadily AG1 is taken.
     *
     * @return array<string, mixed>
     */
    public function history(int $userId, int $days = 30): array
    {
        if ($days < 1 || $days > 365) {
            throw ValidationException::withFields(['days' => 'Days must be from 1 to 365.']);
        }
        $today = $this->svc->clock->today();
        $from = Clock::shiftDate($today, $days - 1);
        $rows = $this->rows($userId, $from, $today);
        $taken = $this->svc->db->fetchAll("SELECT local_date FROM drink_logs WHERE user_id = ? AND kind = 'ag1' ORDER BY local_date DESC LIMIT 1000", [$userId]);
        $minutes = [];
        foreach ($rows as $row) {
            if ($row['kind'] === 'ag1') {
                $minutes[] = (int) substr($row['logged_at'], 11, 2) * 60 + (int) substr($row['logged_at'], 14, 2);
            }
        }

        return ['today' => $this->today($userId), 'from' => $from, 'to' => $today, 'days' => $days, 'entries' => $rows, 'ag1' => [
            'days_taken' => count($minutes),
            'streak' => self::streak(array_map(static fn (array $row): string => (string) $row['local_date'], $taken), $today),
            'usual_time' => self::usualTime($minutes),
        ]];
    }

    /**
     * Days in a row, newest first. A day that is not over does not break it.
     *
     * @param list<string> $dates newest first, each once
     */
    public static function streak(array $dates, string $today): int
    {
        $want = ($dates[0] ?? '') === $today ? $today : Clock::shiftDate($today, 1);
        $count = 0;
        foreach ($dates as $date) {
            if ($date !== $want) {
                break;
            }
            $count++;
            $want = Clock::shiftDate($want, 1);
        }

        return $count;
    }

    /**
     * The middle time of day. Three times are the fewest that say anything.
     *
     * @param list<int> $minutes past midnight
     */
    public static function usualTime(array $minutes): ?string
    {
        if (count($minutes) < 3) {
            return null;
        }
        sort($minutes);
        $n = count($minutes);
        $middle = intdiv($minutes[intdiv($n - 1, 2)] + $minutes[intdiv($n, 2)], 2);

        return gmdate('g:i A', $middle * 60);
    }

    /** The id a phone gives a tap, or null. */
    public static function clientId(mixed $value, bool $required = false): ?string
    {
        $client = is_scalar($value) ? trim((string) $value) : '';
        if ($client === '' && !$required) {
            return null;
        }
        if (preg_match('/^[A-Za-z0-9_-]{8,64}$/', $client) !== 1) {
            throw ValidationException::withFields(['client_id' => 'Client id is 8 to 64 letters, digits, dashes, or underscores.']);
        }

        return $client;
    }

    /**
     * Give each drink of the day the water it should count for. Coffee goes by time of day,
     * so logging an earlier cup or deleting one moves the count to the right cups.
     */
    private function settle(int $userId, string $date): void
    {
        $change = 0;
        $coffees = 0;
        foreach ($this->svc->db->fetchAll('SELECT id, kind, ml, water_ml FROM drink_logs WHERE user_id = ? AND local_date = ? ORDER BY logged_at, id', [$userId, $date]) as $row) {
            $counts = $row['kind'] !== 'coffee' || ++$coffees <= self::COFFEES_THAT_COUNT;
            $want = $counts ? (int) $row['ml'] : 0;
            if ($want !== (int) $row['water_ml']) {
                $change += $want - (int) $row['water_ml'];
                $this->svc->db->execute('UPDATE drink_logs SET water_ml = ? WHERE id = ?', [$want, $row['id']]);
            }
        }
        $this->water($userId, $change, $date);
    }

    private function water(int $userId, int $ml, string $date): void
    {
        if ($ml !== 0) {
            (new WaterLog($this->svc))->change($userId, $ml, $date);
        }
    }

    /** Two taps at once must not both be the second coffee. */
    private function lock(int $userId): void
    {
        $this->svc->db->fetchOne('SELECT id FROM users WHERE id = ? FOR UPDATE', [$userId]);
    }

    private function recentDay(string $utc): string
    {
        $date = $this->svc->clock->localDateOf(new DateTimeImmutable($utc, new DateTimeZone('UTC')));
        if ($date < Clock::shiftDate($this->svc->clock->today(), self::BACK_DAYS)) {
            throw ValidationException::withFields(['logged_at' => 'Drinks can be changed for the last ' . self::BACK_DAYS . ' days.']);
        }

        return $date;
    }

    private static function ml(mixed $value): int
    {
        $ml = filter_var($value, FILTER_VALIDATE_INT);
        if ($ml === false || $ml < 1 || $ml > WaterLog::MAX_ML) {
            throw ValidationException::withFields(['ml' => 'A drink is between 1 and ' . number_format(WaterLog::MAX_ML) . ' ml.']);
        }

        return $ml;
    }

    /** @return list<array<string, mixed>> newest first */
    private function rows(int $userId, string $from, string $to): array
    {
        return array_map($this->entry(...), $this->svc->db->fetchAll(
            'SELECT * FROM drink_logs WHERE user_id = ? AND local_date BETWEEN ? AND ? ORDER BY logged_at DESC, id DESC',
            [$userId, $from, $to]
        ));
    }

    /** @return array<string, mixed> */
    private function row(int $userId, int $id): array
    {
        return $this->svc->db->fetchOne('SELECT * FROM drink_logs WHERE id = ? AND user_id = ?', [$id, $userId]) ?? throw new NotFoundException('Drink not found.');
    }

    /** @return array<string, mixed> */
    private function get(int $userId, int $id): array
    {
        return $this->entry($this->row($userId, $id));
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function entry(array $row): array
    {
        $local = (new DateTimeImmutable((string) $row['logged_at'], new DateTimeZone('UTC')))->setTimezone($this->svc->clock->timezone());

        return [
            'id' => (int) $row['id'],
            'kind' => (string) $row['kind'],
            'name' => self::NAMES[(string) $row['kind']],
            'logged_at' => $local->format('Y-m-d\TH:i:sP'),
            'date' => (string) $row['local_date'],
            'time' => $local->format('g:i A'),
            'ml' => (int) $row['ml'],
            'water_ml' => (int) $row['water_ml'],
            'source' => (string) $row['source'],
        ];
    }
}
