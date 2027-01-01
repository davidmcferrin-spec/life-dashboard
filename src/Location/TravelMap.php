<?php

declare(strict_types=1);

namespace Dashboard\Location;

use DateTimeImmutable;
use DateTimeZone;
use Dashboard\DB\Database;
use Dashboard\Support\Clock;
use Dashboard\Support\NotFoundException;
use Dashboard\Support\ValidationException;

/** Where the person has been: flights flown, hotel stays, and the phone's points gathered into cities. */
final class TravelMap
{
    private const MILE = 1609.344;

    public function __construct(private readonly Database $db, private readonly Clock $clock) {}

    /**
     * @param int|null $year null for every year
     * @return array<string, mixed>
     */
    public function read(int $userId, ?int $year): array
    {
        [$from, $to] = $year === null ? ['0001-01-01', '9999-12-31'] : [$year . '-01-01', $year . '-12-31'];
        $flights = [];
        $airports = [];
        $countries = [];
        $miles = 0.0;
        foreach ($this->db->fetchAll('SELECT * FROM travel_flights WHERE user_id = ? AND flown_on BETWEEN ? AND ? ORDER BY flown_on DESC, id DESC', [$userId, $from, $to]) as $row) {
            $ends = [Airports::find((string) $row['origin']), Airports::find((string) $row['dest'])];
            $long = null;
            if ($ends[0] !== null && $ends[1] !== null) {
                $long = Geo::meters($ends[0]['latitude'], $ends[0]['longitude'], $ends[1]['latitude'], $ends[1]['longitude']) / self::MILE;
                $miles += $long;
            }
            foreach ($ends as $end) {
                if ($end !== null) {
                    $airports[$end['iata']] ??= ['iata' => $end['iata'], 'name' => $end['name'], 'city' => $end['city'], 'latitude' => $end['latitude'], 'longitude' => $end['longitude'], 'visits' => 0];
                    $airports[$end['iata']]['visits']++;
                    $countries[$end['country']] = true;
                }
            }
            $flights[] = [
                'id' => (int) $row['id'], 'ident' => (string) $row['ident'], 'flown_on' => (string) $row['flown_on'],
                'origin' => $ends[0]['iata'] ?? (string) $row['origin'], 'dest' => $ends[1]['iata'] ?? (string) $row['dest'],
                'miles' => $long === null ? null : (int) round($long),
            ];
        }
        $stays = [];
        $nights = 0;
        foreach ($this->db->fetchAll('SELECT * FROM travel_stays WHERE user_id = ? AND check_in <= ? AND check_out >= ? ORDER BY check_in DESC, id DESC', [$userId, $to, $from]) as $row) {
            $stay = $this->stay($userId, $row);
            // A stay over New Year counts its nights in the year they were.
            $nights += max(0, self::days(max($stay['check_in'], $from), min($stay['check_out'], $year === null ? $to : ($year + 1) . '-01-01')));
            $stays[] = $stay;
        }

        return [
            'year' => $year,
            'years' => $this->years($userId),
            'flights' => $flights,
            'airports' => array_values($airports),
            'stays' => $stays,
            'visited' => $this->visited($userId, $from, $to),
            'totals' => ['flights' => count($flights), 'miles' => (int) round($miles), 'airports' => count($airports), 'countries' => count($countries), 'nights' => $nights],
        ];
    }

    /**
     * @param array<string, mixed> $input
     * @return array{flight: array<string, mixed>}
     */
    public function addFlight(int $userId, array $input): array
    {
        $errors = [];
        $ends = [];
        foreach (['origin', 'dest'] as $key) {
            $ends[$key] = Airports::find(is_string($input[$key] ?? null) ? $input[$key] : '');
            if ($ends[$key] === null) {
                $errors[$key] = 'Use an airport code, such as HSV.';
            }
        }
        if ($errors === [] && $ends['origin'] === $ends['dest']) {
            $errors['dest'] = 'A flight goes somewhere else.';
        }
        $ident = strtoupper((string) preg_replace('/\s+/', '', is_string($input['ident'] ?? null) ? $input['ident'] : ''));
        if (preg_match('/^[A-Z0-9]{0,16}$/', $ident) !== 1) {
            $errors['ident'] = 'A flight number has letters and digits only.';
        }
        $day = self::day($input['flown_on'] ?? null, 'flown_on', $errors);
        if ($errors !== [] || $ends['origin'] === null || $ends['dest'] === null) {
            throw ValidationException::withFields($errors);
        }
        $row = $this->db->fetchOne(
            'INSERT INTO travel_flights (user_id, ident, origin, dest, flown_on) VALUES (?, ?, ?, ?, ?)
             ON CONFLICT (user_id, flown_on, ident, origin, dest) DO UPDATE SET ident = EXCLUDED.ident RETURNING *',
            [$userId, $ident, $ends['origin']['iata'], $ends['dest']['iata'], $day]
        ) ?? [];

        return ['flight' => ['id' => (int) $row['id'], 'ident' => (string) $row['ident'], 'flown_on' => (string) $row['flown_on'], 'origin' => (string) $row['origin'], 'dest' => (string) $row['dest']]];
    }

    /** @return array{ok: true, id: int} */
    public function deleteFlight(int $userId, int $id, bool $confirm): array
    {
        return $this->delete('travel_flights', $userId, $id, $confirm);
    }

    /**
     * @param array<string, mixed> $input
     * @return array{stay: array<string, mixed>}
     */
    public function saveStay(int $userId, ?int $id, array $input): array
    {
        $old = $id === null ? null : ($this->db->fetchOne('SELECT * FROM travel_stays WHERE id = ? AND user_id = ?', [$id, $userId]) ?? throw new NotFoundException('That is not here.'));
        $errors = [];
        $set = [];
        foreach (['name' => 160, 'city' => 120, 'airport' => 4, 'notes' => 4000, 'chain' => 80, 'confirmation' => 80, 'address' => 240] as $key => $max) {
            $raw = $input[$key] ?? ($key === 'name' && isset($input['property']) ? $input['property'] : null);
            $value = $raw ?? ($old !== null ? ($old[$key] ?? '') : '');
            $set[$key] = is_string($value) || is_numeric($value) ? trim((string) $value) : '';
            if ((!is_string($value) && !is_numeric($value) && $value !== null) || mb_strlen($set[$key]) > $max) {
                $errors[$key] = 'Keep this to ' . $max . ' characters.';
            }
        }
        if ($set['name'] === '') {
            $errors['name'] = 'Enter the hotel\'s name.';
        }
        $brand = $set['chain'] !== '' ? $set['chain'] : $set['name'];
        if ($id === null && $set['confirmation'] !== '') {
            $same = $this->db->fetchOne(
                'SELECT id FROM travel_stays
                 WHERE user_id = ? AND lower(confirmation) = lower(?)
                   AND lower(CASE WHEN chain <> \'\' THEN chain ELSE name END) = lower(?)
                 ORDER BY id ASC',
                [$userId, $set['confirmation'], $brand]
            );
            if ($same !== null) {
                return $this->saveStay($userId, (int) $same['id'], $input);
            }
        }
        $paid = array_key_exists('paid_amount', $input) ? $input['paid_amount'] : ($old !== null ? ($old['paid_amount'] ?? null) : null);
        $points = array_key_exists('points_used', $input) ? $input['points_used'] : ($old !== null ? ($old['points_used'] ?? null) : null);
        $set['paid_amount'] = $paid === null || $paid === '' ? null : (is_numeric($paid) && (float) $paid >= 0 ? round((float) $paid, 2) : null);
        if ($paid !== null && $paid !== '' && $set['paid_amount'] === null) {
            $errors['paid_amount'] = 'paid_amount must be zero or more.';
        }
        $set['points_used'] = $points === null || $points === '' ? null : (filter_var($points, FILTER_VALIDATE_INT) !== false && (int) $points >= 0 ? (int) $points : null);
        if ($points !== null && $points !== '' && $set['points_used'] === null) {
            $errors['points_used'] = 'points_used must be a whole number, zero or more.';
        }
        $tripId = array_key_exists('trip_id', $input) ? $input['trip_id'] : ($old !== null ? ($old['trip_id'] ?? null) : null);
        $set['trip_id'] = $tripId === null || $tripId === '' ? null : (filter_var($tripId, FILTER_VALIDATE_INT) ?: null);
        if ($tripId !== null && $tripId !== '' && $set['trip_id'] === null) {
            $errors['trip_id'] = 'trip_id must be a trip.';
        }
        if ($set['trip_id'] !== null && $this->db->fetchOne('SELECT id FROM trips WHERE id = ? AND user_id = ? AND hidden_at IS NULL', [$set['trip_id'], $userId]) === null) {
            $errors['trip_id'] = 'That trip was not found.';
        }
        if ($set['airport'] !== '' && !isset($errors['airport'])) {
            $airport = Airports::find($set['airport']);
            if ($airport === null) {
                $errors['airport'] = 'Use an airport code, such as BNA.';
            }
            $set['airport'] = $airport['iata'] ?? '';
        }
        $set['check_in'] = self::day($input['check_in'] ?? $old['check_in'] ?? null, 'check_in', $errors);
        $set['check_out'] = self::day($input['check_out'] ?? $old['check_out'] ?? null, 'check_out', $errors);
        if ($errors === [] && ($set['check_out'] < $set['check_in'] || self::days($set['check_in'], $set['check_out']) > 366)) {
            $errors['check_out'] = 'Check out must be 0 to 366 days after check in.';
        }
        if ($errors === [] && $set['confirmation'] !== '') {
            $clash = $this->db->fetchOne(
                'SELECT id FROM travel_stays
                 WHERE user_id = ? AND lower(confirmation) = lower(?)
                   AND lower(CASE WHEN chain <> \'\' THEN chain ELSE name END) = lower(?)
                   AND (?::bigint IS NULL OR id <> ?)',
                [$userId, $set['confirmation'], $brand, $id, $id]
            );
            if ($clash !== null) {
                $errors['confirmation'] = 'That confirmation is already on another stay at this hotel.';
            }
        }
        if ($errors !== []) {
            throw ValidationException::withFields($errors);
        }
        $point = (new LocationService($this->db, $this->clock))->point($userId, $input);
        if ($point !== null) {
            [$set['latitude'], $set['longitude']] = $point;
        } elseif (array_key_exists('where', $input) && $input['where'] === '') {
            $set['latitude'] = $set['longitude'] = null;
        }
        $columns = array_keys($set);
        $row = $id === null
            ? $this->db->fetchOne('INSERT INTO travel_stays (user_id, ' . implode(', ', $columns) . ') VALUES (?' . str_repeat(', ?', count($columns)) . ') RETURNING *', [$userId, ...array_values($set)])
            : $this->db->fetchOne('UPDATE travel_stays SET ' . implode(', ', array_map(static fn (string $column): string => $column . ' = ?', $columns)) . ' WHERE id = ? AND user_id = ? RETURNING *', [...array_values($set), $id, $userId]);

        return ['stay' => $this->stay($userId, $row ?? [])];
    }

    /** @return array{ok: true, id: int} */
    public function deleteStay(int $userId, int $id, bool $confirm): array
    {
        return $this->delete('travel_stays', $userId, $id, $confirm);
    }

    /** @return array{ok: true, id: int} */
    private function delete(string $table, int $userId, int $id, bool $confirm): array
    {
        if ($this->db->fetchOne("SELECT id FROM {$table} WHERE id = ? AND user_id = ?", [$id, $userId]) === null) {
            throw new NotFoundException('That is not here.');
        }
        if (!$confirm) {
            throw ValidationException::withFields(['confirm' => 'Deleting this needs confirm set to true.']);
        }
        $this->db->execute("DELETE FROM {$table} WHERE id = ? AND user_id = ?", [$id, $userId]);

        return ['ok' => true, 'id' => $id];
    }

    /**
     * A stay goes on the map where it was typed, else where the phone slept, else at its airport.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function stay(int $userId, array $row): array
    {
        $placed = 'typed';
        $latitude = $row['latitude'];
        $longitude = $row['longitude'];
        if ($latitude === null) {
            $slept = $this->db->fetchOne(
                "SELECT percentile_disc(0.5) WITHIN GROUP (ORDER BY latitude) AS latitude, percentile_disc(0.5) WITHIN GROUP (ORDER BY longitude) AS longitude
                 FROM location_points WHERE user_id = ? AND who = 'me' AND at >= ? AND at < ? AND EXTRACT(HOUR FROM at AT TIME ZONE 'UTC' AT TIME ZONE ?) < 6",
                [$userId, $this->utc(Clock::shiftDate((string) $row['check_in'], -1)), $this->utc(Clock::shiftDate((string) $row['check_out'], -1)), $this->clock->timezone()->getName()]
            );
            $latitude = $slept['latitude'] ?? null;
            $longitude = $slept['longitude'] ?? null;
            $placed = 'phone';
        }
        if ($latitude === null) {
            $airport = $row['airport'] === '' ? null : Airports::find((string) $row['airport']);
            $latitude = $airport['latitude'] ?? null;
            $longitude = $airport['longitude'] ?? null;
            $placed = $airport === null ? '' : 'airport';
        }

        return [
            'id' => (int) $row['id'], 'name' => (string) $row['name'], 'property' => (string) $row['name'],
            'chain' => (string) ($row['chain'] ?? ''), 'confirmation' => (string) ($row['confirmation'] ?? ''),
            'address' => (string) ($row['address'] ?? ''), 'city' => (string) $row['city'], 'airport' => (string) $row['airport'],
            'check_in' => (string) $row['check_in'], 'check_out' => (string) $row['check_out'], 'nights' => self::days((string) $row['check_in'], (string) $row['check_out']),
            'paid_amount' => isset($row['paid_amount']) && $row['paid_amount'] !== null && $row['paid_amount'] !== '' ? (float) $row['paid_amount'] : null,
            'points_used' => isset($row['points_used']) && $row['points_used'] !== null && $row['points_used'] !== '' ? (int) $row['points_used'] : null,
            'trip_id' => isset($row['trip_id']) && $row['trip_id'] !== null && $row['trip_id'] !== '' ? (int) $row['trip_id'] : null,
            'notes' => (string) $row['notes'], 'latitude' => $latitude === null ? null : (float) $latitude, 'longitude' => $longitude === null ? null : (float) $longitude, 'placed_by' => $placed,
        ];
    }

    /**
     * @param array<string, mixed> $filters
     * @return array{stays: list<array<string, mixed>>}
     */
    public function listStays(int $userId, array $filters): array
    {
        $trip = isset($filters['trip_id']) && $filters['trip_id'] !== '' && $filters['trip_id'] !== null
            ? (int) $filters['trip_id'] : 0;
        $chain = is_string($filters['chain'] ?? null) ? trim($filters['chain']) : '';
        $rows = $this->db->fetchAll(
            "SELECT * FROM travel_stays
             WHERE user_id = ?
               AND (? = 0 OR trip_id = ?)
               AND (? = '' OR lower(chain) = lower(?))
             ORDER BY check_in DESC, id DESC",
            [$userId, $trip, $trip, $chain, $chain]
        );
        $stays = [];
        foreach ($rows as $row) {
            $stays[] = $this->stay($userId, $row);
        }

        return ['stays' => $stays];
    }

    /**
     * Nights per chain per year. A stay over New Year counts each night in the year it fell.
     *
     * @return array{year: int|null, chains: list<array{chain: string, year: int, nights: int, stays: int}>}
     */
    public function loyalty(int $userId, ?int $year): array
    {
        $rows = $this->db->fetchAll('SELECT * FROM travel_stays WHERE user_id = ? ORDER BY check_in, id', [$userId]);
        $tally = [];
        foreach ($rows as $row) {
            $chain = trim((string) ($row['chain'] ?? '')) !== '' ? (string) $row['chain'] : (string) $row['name'];
            $day = new DateTimeImmutable((string) $row['check_in']);
            $end = new DateTimeImmutable((string) $row['check_out']);
            $seen = [];
            while ($day < $end) {
                $y = (int) $day->format('Y');
                if ($year === null || $y === $year) {
                    $key = mb_strtolower($chain) . '|' . $y;
                    $tally[$key] ??= ['chain' => $chain, 'year' => $y, 'nights' => 0, 'stays' => 0];
                    $tally[$key]['nights']++;
                    $seen[$y] = true;
                }
                $day = $day->modify('+1 day');
            }
            foreach (array_keys($seen) as $y) {
                $key = mb_strtolower($chain) . '|' . $y;
                $tally[$key]['stays']++;
            }
        }
        $chains = array_values($tally);
        usort($chains, static fn (array $a, array $b): int => [$b['year'], $a['chain']] <=> [$a['year'], $b['chain']]);

        return ['year' => $year, 'chains' => $chains];
    }

    /**
     * The phone's points in squares about 10 km wide, with how many days each was seen.
     *
     * @return list<array{latitude: float, longitude: float, days: int, first: string, last: string, near: ?string}>
     */
    private function visited(int $userId, string $from, string $to): array
    {
        $rows = $this->db->fetchAll(
            "SELECT round(latitude::numeric, 1) AS lat, round(longitude::numeric, 1) AS lon, COUNT(DISTINCT day) AS days, MIN(day) AS first, MAX(day) AS last
             FROM (SELECT latitude, longitude, (at AT TIME ZONE 'UTC' AT TIME ZONE ?)::date AS day FROM location_points WHERE user_id = ? AND who = 'me') p
             WHERE day BETWEEN ? AND ? GROUP BY 1, 2 ORDER BY days DESC, last DESC LIMIT 400",
            [$this->clock->timezone()->getName(), $userId, $from, $to]
        );
        $out = [];
        foreach ($rows as $i => $row) {
            // Naming each one reads every airport, so only the most visited get a name.
            $out[] = [
                'latitude' => (float) $row['lat'], 'longitude' => (float) $row['lon'], 'days' => (int) $row['days'], 'first' => (string) $row['first'], 'last' => (string) $row['last'],
                'near' => $i < 60 ? Airports::near((float) $row['lat'], (float) $row['lon']) : null,
            ];
        }

        return $out;
    }

    /** @return list<int> */
    private function years(int $userId): array
    {
        $rows = $this->db->fetchAll(
            "SELECT DISTINCT y FROM (
                SELECT EXTRACT(YEAR FROM flown_on)::int AS y FROM travel_flights WHERE user_id = ?
                UNION SELECT EXTRACT(YEAR FROM check_in)::int FROM travel_stays WHERE user_id = ?
                UNION SELECT EXTRACT(YEAR FROM at)::int FROM location_points WHERE user_id = ? AND who = 'me'
             ) all_years ORDER BY y DESC",
            [$userId, $userId, $userId]
        );

        return array_map('intval', array_column($rows, 'y'));
    }

    /** @param array<string, string> $errors */
    private static function day(mixed $value, string $key, array &$errors): string
    {
        try {
            $day = Clock::normalizeDate(is_string($value) ? $value : '');
        } catch (\InvalidArgumentException $e) {
            $errors[$key] = $e->getMessage();

            return '';
        }
        if ($day < '1950-01-01' || $day > '2100-01-01') {
            $errors[$key] = 'Check the year.';
        }

        return $day;
    }

    private static function days(string $from, string $to): int
    {
        return (int) (new DateTimeImmutable($from))->diff(new DateTimeImmutable($to))->format('%r%a');
    }

    private function utc(string $day): string
    {
        return (new DateTimeImmutable($day, $this->clock->timezone()))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
}
