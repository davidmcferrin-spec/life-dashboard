<?php

declare(strict_types=1);

namespace Dashboard\Trips;

use Dashboard\DB\Database;
use Dashboard\Flight\FlightWatchService;
use Dashboard\Knowledge\PageService;
use Dashboard\Settings\ToolPrefs;
use Dashboard\Support\Clock;
use Dashboard\Support\ConflictException;
use Dashboard\Support\NotFoundException;
use Dashboard\Support\ValidationException;

/**
 * The Travel page: the next trip with its flights and packing, then everything else.
 */
final class TravelBoard
{
    public function __construct(
        private readonly Database $db,
        private readonly Clock $clock,
        private readonly TripService $trips,
        private readonly PageService $pages,
    ) {}

    /**
     * @return array{today: string, next: array<string, mixed>|null, later: list<array<string, mixed>>, ideas: list<array<string, mixed>>, past: list<array<string, mixed>>, settings: array{leave_minutes: int, away_salvo: string}}
     */
    public function read(int $userId, bool $withFlights = true): array
    {
        $today = $this->clock->today();
        $prefs = ToolPrefs::read($this->db, $userId, 'trips');
        $dated = [];
        $ideas = [];
        $past = [];
        foreach ($this->trips->list($userId, [])['trips'] as $trip) {
            $end = $trip['end_date'] ?? $trip['start_date'];
            if ($trip['status'] === 'done' || ($end !== null && $end < $today)) {
                $past[] = $trip;
            } elseif ($trip['start_date'] === null) {
                $ideas[] = $trip;
            } else {
                $dated[] = $trip;
            }
        }
        usort($past, static fn (array $a, array $b): int => (string) $b['start_date'] <=> (string) $a['start_date']);
        $next = array_shift($dated);

        return [
            'today' => $today,
            'next' => $next === null ? null : $this->detail($userId, $next, $withFlights, (int) $prefs['leave_minutes']),
            'later' => $dated,
            'ideas' => $ideas,
            'past' => array_slice($past, 0, 12),
            'settings' => ['leave_minutes' => (int) $prefs['leave_minutes'], 'away_salvo' => (string) $prefs['away_salvo']],
        ];
    }

    /**
     * One trip's packing list. A trip without a vault page has an empty one.
     *
     * @return array{trip_id: int, name: string, packing: list<array{line: int, text: string, done: bool}>, left: int, url: string|null}
     */
    public function packing(int $userId, int $tripId): array
    {
        $trip = $this->trips->get($userId, $tripId)['trip'];
        $items = [];
        if ($trip['page_id'] !== null) {
            try {
                $items = PackingList::read((string) $this->pages->get($userId, (int) $trip['page_id'])['body']);
            } catch (NotFoundException) {
                $trip['url'] = null;
            }
        }

        return [
            'trip_id' => $tripId,
            'name' => (string) $trip['name'],
            'packing' => $items,
            'left' => count(array_filter($items, static fn (array $item): bool => !$item['done'])),
            'url' => $trip['url'],
        ];
    }

    /**
     * An item can be checked by its text alone. The line is what the page sends, and
     * it catches an edit in between.
     *
     * @param array<string, mixed> $input {done, line, text} to check an item, or {add} to add one
     * @return array{packing: list<array{line: int, text: string, done: bool}>, url: string|null}
     */
    public function pack(int $userId, int $tripId, array $input, string $actor, bool $ai): array
    {
        $trip = $this->trips->get($userId, $tripId)['trip'];
        $kind = $ai ? 'ai' : 'user';
        if ($trip['page_id'] === null) {
            $trip = $this->trips->update($userId, $tripId, ['template' => true], $actor, $ai)['trip'];
        }
        $page = $this->pages->get($userId, (int) $trip['page_id']);
        $body = (string) $page['body'];
        if (isset($input['add'])) {
            $text = trim((string) $input['add']);
            if ($text === '') {
                throw ValidationException::withFields(['add' => 'Type something to pack.']);
            }
            $next = PackingList::add($body, explode("\n", $text));
        } else {
            $text = (string) ($input['text'] ?? '');
            $line = $input['line'] ?? null;
            if ($line === null) {
                $item = PackingList::find($body, $text);
                if ($item === null) {
                    throw ValidationException::withFields(['text' => 'No single packing item has that text. Read the list and send its line too.']);
                }
                $line = $item['line'];
                $text = $item['text'];
            }
            $next = PackingList::mark($body, (int) $line, $text, filter_var($input['done'] ?? false, FILTER_VALIDATE_BOOLEAN));
            if ($next === null) {
                throw new ConflictException('The packing list changed on the vault page. Reload and try again.', 'stale_write');
            }
        }
        $saved = $this->pages->update($userId, (int) $trip['page_id'], [
            'body' => $next,
            'expected_version' => $page['version'],
        ], $kind, 'trip_packing', $actor);

        return ['packing' => PackingList::read((string) ($saved['body'] ?? $next)), 'url' => $trip['url']];
    }

    /**
     * @param array<string, mixed> $trip
     * @return array<string, mixed>
     */
    private function detail(int $userId, array $trip, bool $withFlights, int $leaveMinutes): array
    {
        $full = $this->trips->get($userId, (int) $trip['id'])['trip'];
        $start = (string) $trip['start_date'];
        $end = (string) ($trip['end_date'] ?? $start);
        $today = $this->clock->today();
        $full['days_until'] = (int) (new \DateTimeImmutable($today))->diff(new \DateTimeImmutable($start))->format('%r%a');
        $full['flights'] = $withFlights ? $this->flights($userId, $start, $end, $leaveMinutes) : [];
        $full['packing'] = [];
        if ($full['page_id'] !== null) {
            try {
                $full['packing'] = PackingList::read((string) $this->pages->get($userId, (int) $full['page_id'])['body']);
            } catch (NotFoundException) {
                $full['url'] = null;
            }
        }

        return $full;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function flights(int $userId, string $start, string $end, int $leaveMinutes): array
    {
        $out = [];
        foreach (FlightWatchService::fromDatabase($this->db)->listForDashboard($userId) as $flight) {
            // A trip's dates are the days where it happens, so the airport's day counts.
            $day = substr((string) $flight['departs_at'], 0, 10);
            if ($day < $start || $day > $end) {
                continue;
            }
            $departs = new \DateTimeImmutable((string) $flight['departs_at']);
            $out[] = [
                'id' => (int) $flight['id'],
                'ident' => (string) $flight['ident'],
                'departs_at' => $flight['departs_at'],
                'departs_zone' => $flight['departs_zone'],
                'departs_text' => $flight['departs_text'],
                'arrives_at' => $flight['arrives_at'],
                'arrives_zone' => $flight['arrives_zone'],
                'arrives_text' => $flight['arrives_text'],
                'leave_at' => $departs->modify('-' . $leaveMinutes . ' minutes')->format(DATE_ATOM),
                'from' => (string) ($flight['origin_display'] ?? $flight['origin_icao'] ?? ''),
                'to' => (string) ($flight['dest_display'] ?? $flight['dest_icao'] ?? ''),
                'status' => (string) ($flight['status_label'] ?? ''),
                'url' => (string) ($flight['external_url'] ?? ''),
            ];
        }
        usort($out, static fn (array $a, array $b): int => strtotime($a['departs_at']) <=> strtotime($b['departs_at']));

        return $out;
    }
}
