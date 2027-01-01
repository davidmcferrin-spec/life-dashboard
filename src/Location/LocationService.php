<?php

declare(strict_types=1);

namespace Dashboard\Location;

use DateTimeImmutable;
use DateTimeZone;
use Dashboard\DB\Database;
use Dashboard\Home\HomeStates;
use Dashboard\Settings\ToolPrefs;
use Dashboard\Support\Clock;
use Dashboard\Support\NotFoundException;
use Dashboard\Support\ValidationException;

/**
 * Places, and where the person and the car are and have been. The phone sends the person's points, and
 * Home Assistant can give both. A change of place is returned as an event, for the rules to act on.
 * Places can overlap, so someone can be in several: at home, and in the city around it.
 */
final class LocationService
{
    public const WHO = ['me', 'car', 'them'];

    public const KINDS = ['home', 'office', 'other'];

    /** A change seen later than this is kept, and starts no rule. */
    private const FRESH = 15 * 60;

    /** A point in the same spot is stored again only this often. */
    private const AGAIN = 3300;

    private const MAX_POINTS = 200;

    /** 100 miles. */
    private const MAX_RADIUS = 160934;

    private const UTC = 'Y-m-d H:i:s';

    public function __construct(
        private readonly Database $db,
        private readonly Clock $clock,
        private readonly ?HomeStates $home = null,
    ) {}

    /** @return array{people: list<array<string, mixed>>, places: list<array<string, mixed>>, settings: array<string, mixed>} */
    public function now(int $userId): array
    {
        $places = $this->places($userId);
        $names = array_column($places, 'name', 'id');
        $people = [];
        foreach (self::WHO as $who) {
            $row = $this->db->fetchOne('SELECT * FROM location_now WHERE user_id = ? AND who = ?', [$userId, $who]);
            $point = $this->db->fetchOne('SELECT * FROM location_points WHERE user_id = ? AND who = ? ORDER BY at DESC LIMIT 1', [$userId, $who]);
            $people[] = [
                'who' => $who,
                'known' => $row !== null,
                'place_id' => $row === null || $row['place_id'] === null ? null : (int) $row['place_id'],
                'place' => $row === null ? null : ($names[(int) $row['place_id']] ?? 'Away'),
                // The bigger places around that one.
                'also' => $row === null ? [] : array_map(static fn (int $id): string => $names[$id], array_values(array_diff(self::insideOf($row, $names), [(int) $row['place_id']]))),
                'since' => self::iso($row['since'] ?? null),
                'arrived_at' => self::iso($row['arrived_at'] ?? null),
                'tracking_started_at' => self::iso($row['tracking_started_at'] ?? $row['since'] ?? null),
                'seen_at' => self::iso($row['seen_at'] ?? null),
                'latitude' => $point === null ? null : (float) $point['latitude'],
                'longitude' => $point === null ? null : (float) $point['longitude'],
                'point_at' => self::iso($point['at'] ?? null),
                'near' => $point === null ? null : Airports::near((float) $point['latitude'], (float) $point['longitude']),
            ];
        }

        return ['people' => $people, 'places' => $places, 'settings' => ToolPrefs::read($this->db, $userId, 'location')];
    }

    /**
     * Points from the phone. The same one twice is stored once.
     *
     * @param array<string, mixed> $input
     * @return array{stored: int, events: list<array{who: string, kind: string, place_id: int}>}
     */
    public function add(int $userId, array $input, string $source = 'phone'): array
    {
        $points = $input['points'] ?? null;
        if (!is_array($points) || !array_is_list($points) || $points === [] || count($points) > self::MAX_POINTS) {
            throw ValidationException::withFields(['points' => 'points must be a list of 1 to ' . self::MAX_POINTS . '.']);
        }
        $clean = [];
        $now = $this->clock->now()->getTimestamp();
        foreach ($points as $one) {
            $latitude = is_array($one) ? filter_var($one['latitude'] ?? null, FILTER_VALIDATE_FLOAT) : false;
            $longitude = is_array($one) ? filter_var($one['longitude'] ?? null, FILTER_VALIDATE_FLOAT) : false;
            $at = is_array($one) && is_string($one['at'] ?? null) ? strtotime($one['at']) : false;
            if ($latitude === false || $longitude === false || abs($latitude) > 90 || abs($longitude) > 180 || $at === false || preg_match('/(Z|[+-]\d\d:?\d\d)$/', $one['at']) !== 1) {
                throw ValidationException::withFields(['points' => 'Each point needs latitude, longitude, and at with its time zone.']);
            }
            // A clock that is wrong would put the person somewhere for good.
            if ($at > $now + 300 || $at < $now - 31 * 86400) {
                continue;
            }
            $clean[] = ['latitude' => $latitude, 'longitude' => $longitude, 'accuracy' => min(100000, max(0, (int) round((float) (is_numeric($one['accuracy_m'] ?? null) ? $one['accuracy_m'] : 0)))), 'at' => $at];
        }
        usort($clean, static fn (array $a, array $b): int => $a['at'] <=> $b['at']);

        return $this->db->transaction(function () use ($userId, $clean, $source): array {
            $stored = 0;
            $events = [];
            foreach ($clean as $one) {
                $stored += $this->store($userId, 'me', $one['latitude'], $one['longitude'], $one['accuracy'], $one['at'], $source) ? 1 : 0;
                array_push($events, ...$this->move($userId, 'me', $one['at'], $one));
            }

            return ['stored' => $stored, 'events' => $events];
        });
    }

    /**
     * Read the person and the car from Home Assistant, when they are set.
     *
     * @return list<array{who: string, kind: string, place_id: int}>
     */
    public function poll(int $userId): array
    {
        $prefs = ToolPrefs::read($this->db, $userId, 'location');
        $wanted = array_filter(['me' => (string) $prefs['person_entity'], 'car' => (string) $prefs['car_entity'], 'them' => (string) ($prefs['partner_entity'] ?? '')]);
        if ($wanted === [] || $this->home === null) {
            return [];
        }
        $events = [];
        foreach ($wanted as $who => $id) {
            // The list leaves out where someone is, so each is read by itself.
            $row = $this->home->one($id);
            if ($row === null) {
                continue;
            }
            $state = is_string($row['state'] ?? null) ? $row['state'] : '';
            $attributes = is_array($row['attributes'] ?? null) ? $row['attributes'] : [];
            $at = is_string($row['last_updated'] ?? null) ? strtotime($row['last_updated']) : false;
            if ($at === false || in_array($state, ['', 'unknown', 'unavailable'], true)) {
                continue;
            }
            $at = min($at, $this->clock->now()->getTimestamp());
            $latitude = $attributes['latitude'] ?? null;
            $longitude = $attributes['longitude'] ?? null;
            $point = is_numeric($latitude) && is_numeric($longitude) && abs((float) $latitude) <= 90 && abs((float) $longitude) <= 180
                ? ['latitude' => (float) $latitude, 'longitude' => (float) $longitude, 'accuracy' => is_numeric($attributes['gps_accuracy'] ?? null) ? (int) $attributes['gps_accuracy'] : 0] : null;
            $events = [...$events, ...$this->db->transaction(function () use ($userId, $who, $state, $at, $point): array {
                if ($point !== null) {
                    $this->store($userId, $who, $point['latitude'], $point['longitude'], $point['accuracy'], $at, 'home');
                }

                return $this->move($userId, $who, $at, $point, $state);
            })];
        }

        return $events;
    }

    /** @return list<array{id: int, name: string, kind: string, latitude: float, longitude: float, radius_m: int}> */
    public function places(int $userId): array
    {
        return array_map(static fn (array $row): array => [
            'id' => (int) $row['id'], 'name' => (string) $row['name'], 'kind' => (string) $row['kind'],
            'latitude' => (float) $row['latitude'], 'longitude' => (float) $row['longitude'], 'radius_m' => (int) $row['radius_m'],
        ], $this->db->fetchAll("SELECT * FROM places WHERE user_id = ? ORDER BY array_position(ARRAY['home', 'office', 'other'], kind::text), lower(name)", [$userId]));
    }

    /**
     * @param array<string, mixed> $input
     * @return array{place: array<string, mixed>}
     */
    public function savePlace(int $userId, ?int $id, array $input): array
    {
        $old = $id === null ? null : ($this->db->fetchOne('SELECT * FROM places WHERE id = ? AND user_id = ?', [$id, $userId]) ?? throw new NotFoundException('That place is not here.'));
        $errors = [];
        $name = $input['name'] ?? $old['name'] ?? '';
        $name = is_string($name) ? trim($name) : '';
        if ($name === '' || mb_strlen($name) > 80) {
            $errors['name'] = 'Name must be 1 to 80 characters.';
        }
        $kind = $input['kind'] ?? $old['kind'] ?? 'other';
        if (!in_array($kind, self::KINDS, true)) {
            $errors['kind'] = 'kind must be home, office, or other.';
        }
        $city = is_string($input['where'] ?? null) && ($input['here'] ?? false) !== true ? (Cities::matches($input['where'])[0] ?? null) : null;
        $radius = filter_var($input['radius_m'] ?? $city['radius_m'] ?? $old['radius_m'] ?? 200, FILTER_VALIDATE_INT);
        if ($radius === false || $radius < 50 || $radius > self::MAX_RADIUS) {
            $errors['radius_m'] = 'The radius must be 50 to ' . self::MAX_RADIUS . ' meters, which is 100 miles.';
        }
        $point = $this->point($userId, $input) ?? ($old === null ? null : [(float) $old['latitude'], (float) $old['longitude']]);
        if ($point === null) {
            $errors['where'] = 'Type a city, paste a map link or coordinates such as 34.7, -86.6, or use where the phone is now.';
        }
        if (!isset($errors['name']) && (int) $this->db->fetchScalar('SELECT COUNT(*) FROM places WHERE user_id = ? AND lower(name) = lower(?) AND id <> ?', [$userId, $name, $id ?? 0]) > 0) {
            $errors['name'] = 'There is already a place with that name.';
        }
        if ($kind === 'home' && (int) $this->db->fetchScalar("SELECT COUNT(*) FROM places WHERE user_id = ? AND kind = 'home' AND id <> ?", [$userId, $id ?? 0]) > 0) {
            $errors['kind'] = 'There is already a home. Change that one.';
        }
        if ($errors !== [] || $point === null) {
            throw ValidationException::withFields($errors);
        }
        $values = [$name, $kind, $point[0], $point[1], $radius];
        if ($id === null) {
            $id = (int) $this->db->fetchScalar('INSERT INTO places (name, kind, latitude, longitude, radius_m, user_id) VALUES (?, ?, ?, ?, ?, ?) RETURNING id', [...$values, $userId]);
        } else {
            $this->db->execute('UPDATE places SET name = ?, kind = ?, latitude = ?, longitude = ?, radius_m = ? WHERE id = ? AND user_id = ?', [...$values, $id, $userId]);
        }
        $this->settle($userId);

        return ['place' => array_column($this->places($userId), null, 'id')[$id]];
    }

    /** @return array{ok: true, id: int} */
    public function deletePlace(int $userId, int $id, bool $confirm): array
    {
        if ($this->db->fetchOne('SELECT id FROM places WHERE id = ? AND user_id = ?', [$id, $userId]) === null) {
            throw new NotFoundException('That place is not here.');
        }
        $used = $this->db->fetchAll(
            "SELECT name FROM automations WHERE user_id = ? AND concat(triggers::text, only_if::text, steps::text) ~ ? UNION ALL SELECT name FROM automation_blocks WHERE user_id = ? AND steps::text ~ ?",
            [$userId, '"place_id": ' . $id . '\\M', $userId, '"place_id": ' . $id . '\\M']
        );
        if ($used !== []) {
            throw ValidationException::withFields(['place' => 'An automation uses this place: ' . implode(', ', array_slice(array_column($used, 'name'), 0, 5)) . '. Change it first.']);
        }
        if (!$confirm) {
            throw ValidationException::withFields(['confirm' => 'Deleting a place needs confirm set to true.']);
        }
        $this->db->execute('DELETE FROM places WHERE id = ? AND user_id = ?', [$id, $userId]);
        $this->settle($userId);

        return ['ok' => true, 'id' => $id];
    }

    /**
     * Forget where someone has been, all of it or what is older than a day. Places, stays, and flights stay.
     *
     * @return array{deleted: int}
     */
    public function forget(int $userId, ?string $before, bool $confirm): array
    {
        if (!$confirm) {
            throw ValidationException::withFields(['confirm' => 'Deleting location history needs confirm set to true.']);
        }
        if ($before !== null && $before !== '') {
            try {
                $cut = $this->utc(Clock::normalizeDate($before));
            } catch (\InvalidArgumentException $e) {
                throw ValidationException::withFields(['before' => $e->getMessage()]);
            }

            return ['deleted' => $this->db->execute('DELETE FROM location_points WHERE user_id = ? AND at < ?', [$userId, $cut])];
        }
        $this->db->execute('DELETE FROM location_now WHERE user_id = ?', [$userId]);

        return ['deleted' => $this->db->execute('DELETE FROM location_points WHERE user_id = ?', [$userId])];
    }

    /** Drop points older than the person keeps them. */
    public function prune(int $userId): int
    {
        $days = (int) ToolPrefs::read($this->db, $userId, 'location')['keep_days'];

        return $days === 0 ? 0 : $this->db->execute('DELETE FROM location_points WHERE user_id = ? AND at < ?', [$userId, gmdate(self::UTC, $this->clock->now()->getTimestamp() - $days * 86400)]);
    }

    /**
     * What Home Assistant can say about the person and the car.
     *
     * @return array{entities: list<array{id: string, name: string}>, answered: bool}
     */
    public function entities(): array
    {
        $states = $this->home?->all();
        $rows = HomeStates::catalog($states ?? [], static fn (array $one): bool => preg_match('/^(person|device_tracker)\./', $one['id']) === 1);

        return ['entities' => array_map(static fn (array $one): array => ['id' => $one['id'], 'name' => $one['name']], $rows), 'answered' => $states !== null];
    }

    /** Whether someone is in a place now. Null when it is not known. */
    public function isAt(int $userId, string $who, int $placeId): ?bool
    {
        $row = $this->db->fetchOne('SELECT place_id, inside FROM location_now WHERE user_id = ? AND who = ?', [$userId, $who]);

        return $row === null ? null : in_array($placeId, self::insideOf($row, [$placeId => '']), true);
    }

    /** How long someone has been at or away from a place, in seconds. Null when it is not known. */
    public function heldFor(int $userId, string $who, int $placeId, bool $there): ?int
    {
        $is = $this->isAt($userId, $who, $placeId);
        if ($is === null || $is !== $there) {
            return $is === null ? null : 0;
        }
        $row = $this->db->fetchOne('SELECT arrived_at, tracking_started_at, since FROM location_now WHERE user_id = ? AND who = ?', [$userId, $who]);
        $stamp = $row['arrived_at'] ?? null;
        if (!is_string($stamp) || $stamp === '') {
            return null;
        }

        return max(0, $this->clock->now()->getTimestamp() - (int) strtotime($stamp . ' UTC'));
    }

    public function homeId(int $userId): ?int
    {
        foreach ($this->places($userId) as $place) {
            if ($place['kind'] === 'home') {
                return $place['id'];
            }
        }

        return null;
    }

    /** Both people at home, or both away from it. Null when either is not known. */
    public function bothAtHome(int $userId, bool $home): ?bool
    {
        $place = $this->homeId($userId);
        if ($place === null) {
            return null;
        }
        $me = $this->isAt($userId, 'me', $place);
        $them = $this->isAt($userId, 'them', $place);
        if ($me === null || $them === null) {
            return null;
        }

        return $home ? ($me && $them) : (!$me && !$them);
    }

    public function bothHeldFor(int $userId, bool $home): ?int
    {
        $is = $this->bothAtHome($userId, $home);
        if ($is === null || $is === false) {
            return $is === null ? null : 0;
        }
        $place = $this->homeId($userId);
        if ($place === null) {
            return null;
        }
        $me = $this->heldFor($userId, 'me', $place, $home);
        $them = $this->heldFor($userId, 'them', $place, $home);
        if ($me === null || $them === null) {
            return null;
        }

        return min($me, $them);
    }

    /**
     * Coordinates typed, pasted as a map link, looked up by city, or taken from the phone's last point.
     *
     * @param array<string, mixed> $input
     * @return array{0: float, 1: float}|null
     */
    public function point(int $userId, array $input): ?array
    {
        if (($input['here'] ?? false) === true) {
            $row = $this->db->fetchOne("SELECT latitude, longitude FROM location_points WHERE user_id = ? AND who = 'me' ORDER BY at DESC LIMIT 1", [$userId]);
            if ($row === null) {
                throw ValidationException::withFields(['where' => 'The phone has not sent a location yet.']);
            }

            return [(float) $row['latitude'], (float) $row['longitude']];
        }
        $text = is_string($input['where'] ?? null) ? trim($input['where']) : '';
        if ($text === '') {
            return null;
        }

        $point = Geo::parse($text);
        if ($point !== null) {
            return $point;
        }
        $cities = Cities::matches($text);
        if (count($cities) > 1) {
            throw ValidationException::withFields(['where' => 'Which one? ' . implode('; ', array_column(array_slice($cities, 0, 5), 'label')) . '.']);
        }

        return $cities !== [] ? [$cities[0]['latitude'], $cities[0]['longitude']]
            : throw ValidationException::withFields(['where' => 'No city or coordinates were found in that. A short map link has none: open it first, then copy the long address.']);
    }

    private function store(int $userId, string $who, float $latitude, float $longitude, int $accuracy, int $at, string $source): bool
    {
        // One that could be anywhere in a city says nothing about where someone was.
        if ($accuracy > 5000) {
            return false;
        }
        $last = $this->db->fetchOne('SELECT latitude, longitude, EXTRACT(EPOCH FROM at)::bigint AS at FROM location_points WHERE user_id = ? AND who = ? AND at <= ? ORDER BY at DESC LIMIT 1', [$userId, $who, gmdate(self::UTC, $at)]);
        if ($last !== null && $at - (int) $last['at'] < self::AGAIN && Geo::meters($latitude, $longitude, (float) $last['latitude'], (float) $last['longitude']) < 150) {
            return false;
        }

        return $this->db->execute(
            'INSERT INTO location_points (user_id, who, latitude, longitude, accuracy_m, source, at) VALUES (?, ?, ?, ?, ?, ?, ?) ON CONFLICT (user_id, who, at) DO NOTHING',
            [$userId, $who, round($latitude, 5), round($longitude, 5), $accuracy, $source, gmdate(self::UTC, $at)]
        ) > 0;
    }

    /**
     * Move someone to where a reading puts them, and say what changed.
     *
     * @param array{latitude: float, longitude: float, accuracy: int}|null $point
     * @param string $state Home Assistant's own word for it, which knows about Wi-Fi at home
     * @return list<array{who: string, kind: string, place_id: int}>
     */
    private function move(int $userId, string $who, int $at, ?array $point, string $state = ''): array
    {
        $now = $this->db->fetchOne('SELECT place_id, inside, EXTRACT(EPOCH FROM seen_at)::bigint AS seen_at FROM location_now WHERE user_id = ? AND who = ? FOR UPDATE', [$userId, $who]);
        if ($now !== null && $at <= (int) $now['seen_at']) {
            return [];
        }
        $places = array_column($this->places($userId), null, 'id');
        $was = $now === null ? [] : self::insideOf($now, $places);
        $known = null;
        if ($state !== '' && ($point === null || $state === 'home')) {
            foreach ($places as $one) {
                if ($state === 'home' ? $one['kind'] === 'home' : mb_strtolower($one['name']) === mb_strtolower($state)) {
                    $known = $one['id'];
                    $point ??= ['latitude' => $one['latitude'], 'longitude' => $one['longitude'], 'accuracy' => 0];
                }
            }
        }
        [$inside, $rough] = $point === null ? [[], false] : self::around($places, $point['latitude'], $point['longitude'], $point['accuracy'], $was, true, $known);
        if ($rough && ($now === null || $inside === $was)) {
            return [];
        }
        $next = $inside[0] ?? null;
        $current = $now === null || $now['place_id'] === null ? null : (int) $now['place_id'];
        $stamp = gmdate(self::UTC, $at);
        $this->db->execute(
            'INSERT INTO location_now (user_id, who, place_id, inside, since, seen_at, tracking_started_at, arrived_at) VALUES (?, ?, ?, ?::jsonb, ?, ?, ?, NULL)
             ON CONFLICT (user_id, who) DO UPDATE SET since = CASE WHEN location_now.place_id IS DISTINCT FROM EXCLUDED.place_id THEN EXCLUDED.since ELSE location_now.since END,
                 arrived_at = CASE WHEN location_now.place_id IS DISTINCT FROM EXCLUDED.place_id THEN EXCLUDED.since ELSE location_now.arrived_at END,
                 tracking_started_at = COALESCE(location_now.tracking_started_at, EXCLUDED.tracking_started_at),
                 place_id = EXCLUDED.place_id, inside = EXCLUDED.inside, seen_at = EXCLUDED.seen_at',
            [$userId, $who, $next, json_encode($inside, JSON_THROW_ON_ERROR), $stamp, $stamp, $stamp]
        );
        // The first reading says where someone is, not that they went there.
        if ($now === null || $this->clock->now()->getTimestamp() - $at > self::FRESH) {
            return [];
        }
        // A row from before places could overlap does not say which others someone was in already.
        if ($now['inside'] === null && $next === $current) {
            return [];
        }
        $event = static fn (string $kind): callable => static fn (int $id): array => ['who' => $who, 'kind' => $kind, 'place_id' => $id];

        return [...array_map($event('leave'), array_values(array_diff($was, $inside))), ...array_map($event('arrive'), array_values(array_diff($inside, $was)))];
    }

    /**
     * Every place a reading is in, the smallest first, and whether it was too rough to say anything.
     * A place it cannot decide on stays as it was.
     *
     * @param array<int, array{id: int, latitude: float, longitude: float, radius_m: int}> $places
     * @param list<int> $was
     * @param bool $moving false draws the edge where it is, for a place that was just changed
     * @param int|null $known a place someone is in whatever the reading says
     * @return array{0: list<int>, 1: bool}
     */
    private static function around(array $places, float $latitude, float $longitude, int $accuracy, array $was, bool $moving, ?int $known = null): array
    {
        $in = [];
        $sure = false;
        $unsure = false;
        foreach ($places as $id => $one) {
            $answer = $id === $known ? true : Geo::inside($one, $latitude, $longitude, $accuracy, $moving && in_array($id, $was, true));
            $sure = $sure || $answer === true;
            $unsure = $unsure || $answer === null;
            if ($answer ?? in_array($id, $was, true)) {
                $in[$id] = [$one['radius_m'], Geo::meters($latitude, $longitude, $one['latitude'], $one['longitude'])];
            }
        }
        uasort($in, static fn (array $a, array $b): int => $a <=> $b);

        return [array_keys($in), $unsure && !$sure];
    }

    /**
     * @param array<string, mixed> $row from location_now
     * @param array<int, mixed> $places by id, since a deleted place stays in the row until the next reading
     * @return list<int>
     */
    private static function insideOf(array $row, array $places): array
    {
        $ids = $row['inside'] === null ? ($row['place_id'] === null ? [] : [(int) $row['place_id']]) : json_decode((string) $row['inside'], true);

        return array_values(array_filter($ids, static fn (int $id): bool => isset($places[$id])));
    }

    /** After a place is made, moved, or deleted, say where everyone is again. Nobody moved, so nothing runs. */
    private function settle(int $userId): void
    {
        $places = array_column($this->places($userId), null, 'id');
        foreach (self::WHO as $who) {
            $point = $this->db->fetchOne('SELECT * FROM location_points WHERE user_id = ? AND who = ? ORDER BY at DESC LIMIT 1', [$userId, $who]);
            $now = $this->db->fetchOne('SELECT place_id, inside FROM location_now WHERE user_id = ? AND who = ?', [$userId, $who]);
            if ($point === null || $now === null) {
                continue;
            }
            [$inside] = self::around($places, (float) $point['latitude'], (float) $point['longitude'], (int) $point['accuracy_m'], self::insideOf($now, $places), false);
            $next = $inside[0] ?? null;
            $current = $now['place_id'] === null ? null : (int) $now['place_id'];
            $this->db->execute(
                'UPDATE location_now SET place_id = ?, inside = ?::jsonb, since = CASE WHEN ? = 1 THEN ?::timestamp ELSE since END, arrived_at = CASE WHEN ? = 1 THEN ?::timestamp ELSE arrived_at END WHERE user_id = ? AND who = ?',
                [$next, json_encode($inside, JSON_THROW_ON_ERROR), $next === $current ? 0 : 1, $point['at'], $next === $current ? 0 : 1, $point['at'], $userId, $who]
            );
        }
    }

    private function utc(string $day): string
    {
        return (new DateTimeImmutable($day, $this->clock->timezone()))->setTimezone(new DateTimeZone('UTC'))->format(self::UTC);
    }

    private static function iso(?string $stamp): ?string
    {
        return $stamp === null ? null : str_replace(' ', 'T', $stamp) . 'Z';
    }
}
