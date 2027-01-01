<?php

declare(strict_types=1);

namespace Dashboard\Trips;

use Dashboard\Board\Fields;
use Dashboard\Calls\CallGuard;
use Dashboard\DB\Database;
use Dashboard\Handoff\HandoffInput;
use Dashboard\Handoff\PgArray;
use Dashboard\Knowledge\PageService;
use Dashboard\Knowledge\PageUrl;
use Dashboard\Support\Clock;
use Dashboard\Support\NotFoundException;
use Dashboard\Settings\ToolPrefs;
use Dashboard\Support\ValidationException;

/**
 * Trips for the bots that plan them. A vault page, a shopping wave, or a
 * handoff links by trip_id, or by a tag that matches order_wave.
 */
final class TripService
{
    public const STATUSES = ['idea', 'planning', 'booked', 'done'];

    public const FOLDER = '04 Travel';

    public function __construct(
        private readonly Database $db,
        private readonly Clock $clock,
        private readonly PageService $pages,
    ) {}

    /**
     * @param array<string, mixed> $input
     * @return array{trip: array<string, mixed>}
     */
    public function create(int $userId, array $input, string $actor, bool $ai): array
    {
        $fields = $this->fields($input, true, $actor);
        if ($fields['confirmation'] !== '') {
            $same = $this->db->fetchOne(
                'SELECT id FROM trips WHERE user_id = ? AND lower(confirmation) = lower(?) AND hidden_at IS NULL ORDER BY id ASC',
                [$userId, $fields['confirmation']]
            );
            if ($same !== null) {
                $updated = $this->update($userId, (int) $same['id'], $input, $actor, $ai);
                $updated['updated'] = true;

                return $updated;
            }
        }
        $now = $this->stamp();
        $id = (int) $this->db->fetchScalar(
            'INSERT INTO trips (
                user_id, name, destination, start_date, end_date, status, owner_bot, tags, notes,
                address, check_in, check_out, confirmation, created_at, updated_at
             ) VALUES (?, ?, ?, ?, ?, ?, ?, ?::text[], ?, ?, ?, ?, ?, ?, ?) RETURNING id',
            [
                $userId, $fields['name'], $fields['destination'], $fields['start_date'], $fields['end_date'],
                $fields['status'], $fields['owner_bot'], PgArray::text($fields['tags']), $fields['notes'],
                $fields['address'], $fields['check_in'], $fields['check_out'], $fields['confirmation'], $now, $now,
            ]
        );
        if (!empty($input['template'])) {
            $this->template($userId, $id, $actor, $ai);
        }
        $this->link($userId, $id, $input);

        return ['trip' => $this->present($userId, $id, true)];
    }

    /**
     * @param array<string, mixed> $input
     * @return array{trip: array<string, mixed>}
     */
    public function update(int $userId, int $id, array $input, string $actor, bool $ai): array
    {
        $restore = ($input['restore'] ?? false) === true;
        $current = $this->raw($userId, $id, true);
        $fields = $this->fields($input, false, $actor, $current);
        if ($restore && $fields['confirmation'] !== '') {
            $clash = $this->db->fetchOne(
                'SELECT id FROM trips WHERE user_id = ? AND lower(confirmation) = lower(?) AND hidden_at IS NULL AND id <> ?',
                [$userId, $fields['confirmation'], $id]
            );
            if ($clash !== null) {
                throw ValidationException::withFields(['confirmation' => 'That confirmation is already on another trip.']);
            }
        }
        $this->db->execute(
            'UPDATE trips
             SET name = ?, destination = ?, start_date = ?, end_date = ?, status = ?, owner_bot = ?,
                 tags = ?::text[], notes = ?, address = ?, check_in = ?, check_out = ?, confirmation = ?,
                 updated_at = ?
             WHERE id = ? AND user_id = ?',
            [
                $fields['name'], $fields['destination'], $fields['start_date'], $fields['end_date'],
                $fields['status'], $fields['owner_bot'], PgArray::text($fields['tags']), $fields['notes'],
                $fields['address'], $fields['check_in'], $fields['check_out'], $fields['confirmation'],
                $this->stamp(), $id, $userId,
            ]
        );
        if ($restore) {
            $this->db->execute(
                'UPDATE trips SET hidden_at = NULL, updated_at = ? WHERE id = ? AND user_id = ?',
                [$this->stamp(), $id, $userId]
            );
        }
        if (!empty($input['template'])) {
            $this->template($userId, $id, $actor, $ai);
        }
        $this->link($userId, $id, $input);

        return ['trip' => $this->present($userId, $id, true, true)];
    }

    /**
     * @param array<string, mixed> $filters
     * @return array{trips: list<array<string, mixed>>}
     */
    public function list(int $userId, array $filters): array
    {
        $status = '';
        if (isset($filters['status']) && $filters['status'] !== '' && $filters['status'] !== null) {
            $status = Fields::status($filters['status'], self::STATUSES);
        }
        $owner = Fields::text($filters['owner_bot'] ?? null, 'owner_bot', 80, false) ?? '';
        $tags = Fields::tags($filters['tag'] ?? null);
        $tag = $tags[0] ?? '';
        $upcoming = !empty($filters['upcoming']);
        $today = $this->clock->today();
        $hidden = !empty($filters['include_hidden']);
        $rows = $this->db->fetchAll(
            "SELECT * FROM trips
             WHERE user_id = ?
               AND (? = 1 OR hidden_at IS NULL)
               AND (? = '' OR status = ?)
               AND (? = '' OR lower(owner_bot) = lower(?))
               AND (? = '' OR ? = ANY (tags))
               AND (
                    ? = 0
                    OR (
                        status IN ('idea', 'planning', 'booked')
                        AND (end_date IS NULL OR end_date >= ?::date)
                    )
               )
             ORDER BY start_date NULLS LAST, id DESC
             LIMIT 100",
            [$userId, $hidden ? 1 : 0, $status, $status, $owner, $owner, $tag, $tag, $upcoming ? 1 : 0, $today]
        );
        $out = [];
        foreach ($rows as $row) {
            $out[] = $this->card($row);
        }

        return ['trips' => $out];
    }

    /**
     * @return array{trip: array<string, mixed>}
     */
    public function get(int $userId, int $id): array
    {
        return ['trip' => $this->present($userId, $id, true)];
    }

    /**
     * Hide a trip. The row stays unless purge and confirm are both true.
     *
     * @param array<string, mixed> $input
     * @return array{ok: true, id: int, hidden: bool, purged: bool}
     */
    public function delete(int $userId, int $id, array $input): array
    {
        $this->raw($userId, $id, true);
        $confirm = ($input['confirm'] ?? false) === true;
        $purge = ($input['purge'] ?? false) === true;
        if (!$confirm) {
            throw ValidationException::withFields(['confirm' => 'Deleting this needs confirm set to true.']);
        }
        if ($purge) {
            $name = (string) ($this->raw($userId, $id, true)['name'] ?? '');
            if (!array_key_exists('confirm_name', $input) || (string) $input['confirm_name'] !== $name) {
                throw ValidationException::withFields(['confirm_name' => 'Type the trip name exactly to purge it.']);
            }
            $this->db->execute('UPDATE travel_stays SET trip_id = NULL WHERE trip_id = ? AND user_id = ?', [$id, $userId]);
            $this->db->execute('UPDATE pages SET trip_id = NULL WHERE trip_id = ? AND user_id = ?', [$id, $userId]);
            $this->db->execute('UPDATE shopping_items SET trip_id = NULL WHERE trip_id = ? AND user_id = ?', [$id, $userId]);
            $this->db->execute('UPDATE handoffs SET trip_id = NULL WHERE trip_id = ? AND user_id = ?', [$id, $userId]);
            $this->db->execute('DELETE FROM trips WHERE id = ? AND user_id = ?', [$id, $userId]);

            return ['ok' => true, 'id' => $id, 'hidden' => false, 'purged' => true];
        }
        $this->db->execute(
            'UPDATE trips SET hidden_at = ?, updated_at = ? WHERE id = ? AND user_id = ?',
            [$this->stamp(), $this->stamp(), $id, $userId]
        );

        return ['ok' => true, 'id' => $id, 'hidden' => true, 'purged' => false];
    }

    /**
     * Trips and flight watches that share a confirmation. dry_run lists them and changes nothing.
     *
     * @return array{dry_run: bool, trips: list<array<string, mixed>>, flights: list<array<string, mixed>>}
     */
    public function dedupe(int $userId, bool $dryRun, bool $confirm, bool $flightsWrite = true, array $skip = []): array
    {
        $skipKeys = [];
        foreach ($skip as $one) {
            $key = mb_strtolower(trim((string) $one));
            if ($key !== '') {
                $skipKeys[$key] = true;
            }
        }
        $tripGroups = [];
        $byConfirm = [];
        foreach ($this->db->fetchAll(
            "SELECT * FROM trips WHERE user_id = ? AND confirmation <> '' AND hidden_at IS NULL ORDER BY id ASC",
            [$userId]
        ) as $row) {
            $byConfirm[mb_strtolower((string) $row['confirmation'])][] = $row;
        }
        foreach ($byConfirm as $rows) {
            if (count($rows) < 2) {
                continue;
            }
            $keep = $rows[0];
            $drop = array_slice($rows, 1);
            $keepCard = $this->previewCard($keep);
            $dropCards = [];
            $diffs = [];
            foreach ($drop as $row) {
                $card = $this->previewCard($row);
                $dropCards[] = $card;
                $diffs[] = $this->tripDiff($keepCard, $card);
            }
            $confirmation = (string) $keep['confirmation'];
            $skipped = isset($skipKeys[mb_strtolower($confirmation)]);
            $tripGroups[] = [
                'confirmation' => $confirmation,
                'keep_id' => (int) $keep['id'],
                'drop_ids' => array_map(static fn (array $row): int => (int) $row['id'], $drop),
                'keep' => $keepCard,
                'drop' => $dropCards,
                'differs' => $diffs,
                'skipped' => $skipped,
            ];
            if (!$dryRun && !$skipped) {
                if (!$confirm) {
                    throw ValidationException::withFields(['confirm' => 'Applying this needs confirm set to true.']);
                }
                $this->db->transaction(function () use ($userId, $keep, $drop): void {
                    foreach ($drop as $row) {
                        $this->mergeInto($userId, (int) $keep['id'], (int) $row['id']);
                        $this->db->execute(
                            'UPDATE trips SET hidden_at = ?, updated_at = ? WHERE id = ? AND user_id = ? AND hidden_at IS NULL',
                            [$this->stamp(), $this->stamp(), (int) $row['id'], $userId]
                        );
                    }
                });
            }
        }
        $flightGroups = [];
        if ($flightsWrite) {
            $flights = \Dashboard\Flight\FlightWatchService::fromDatabase($this->db)->dedupe($userId, $dryRun, $confirm);
            $flightGroups = $flights['groups'];
        } elseif (!$dryRun) {
            $peek = \Dashboard\Flight\FlightWatchService::fromDatabase($this->db)->dedupe($userId, true, false);
            if ($peek['groups'] !== []) {
                throw new \Dashboard\Support\ForbiddenException('Hiding extra flight watches needs flights:write.');
            }
        }

        return ['dry_run' => $dryRun, 'trips' => $tripGroups, 'flights' => $flightGroups];
    }

    /**
     * @return array<string, mixed>
     */
    public function widget(int $userId): array
    {
        $listed = $this->list($userId, ['upcoming' => true]);
        $trips = array_slice($listed['trips'], 0, 5);

        return [
            'metric_ids' => [],
            'trips'      => $trips,
        ];
    }

    /**
     * @param array<string, mixed> $input
     * @param array<string, mixed>|null $current
     * @return array{name: string, destination: string, start_date: ?string, end_date: ?string, status: string, owner_bot: ?string, tags: list<string>, notes: string, address: string, check_in: ?string, check_out: ?string, confirmation: string}
     */
    private function fields(array $input, bool $creating, string $actor, ?array $current = null): array
    {
        $name = array_key_exists('name', $input) || $creating
            ? Fields::text($input['name'] ?? null, 'name', 200, true)
            : (string) $current['name'];
        $destination = array_key_exists('destination', $input)
            ? (Fields::text($input['destination'], 'destination', 200, false) ?? '')
            : ($current === null ? '' : (string) $current['destination']);
        $start = array_key_exists('start_date', $input)
            ? CallGuard::date($input['start_date'], 'start_date')
            : ($current !== null && $current['start_date'] !== null ? (string) $current['start_date'] : null);
        $end = array_key_exists('end_date', $input)
            ? CallGuard::date($input['end_date'], 'end_date')
            : ($current !== null && $current['end_date'] !== null ? (string) $current['end_date'] : null);
        if ($start !== null && $end !== null && $end < $start) {
            throw ValidationException::withFields(['end_date' => 'The end date is before the start date.']);
        }
        $status = array_key_exists('status', $input) || $creating
            ? Fields::status($input['status'] ?? null, self::STATUSES, 'idea')
            : (string) $current['status'];
        if (array_key_exists('owner_bot', $input)) {
            $owner = Fields::text($input['owner_bot'], 'owner_bot', 80, false);
        } elseif ($creating) {
            $owner = Fields::text($actor, 'owner_bot', 80, false);
        } else {
            $owner = $current['owner_bot'] !== null ? (string) $current['owner_bot'] : null;
        }
        $tags = array_key_exists('tags', $input) || $creating
            ? Fields::tags($input['tags'] ?? [])
            : PgArray::readText($current['tags'] ?? '{}');
        $notes = array_key_exists('notes', $input) || $creating
            ? HandoffInput::note($input['notes'] ?? '', 8000, 'notes', false)
            : (string) $current['notes'];
        $address = array_key_exists('address', $input)
            ? (Fields::text($input['address'], 'address', 240, false) ?? '')
            : ($current === null ? '' : (string) ($current['address'] ?? ''));
        $checkIn = array_key_exists('check_in', $input)
            ? CallGuard::date($input['check_in'], 'check_in')
            : ($current !== null && ($current['check_in'] ?? null) !== null ? (string) $current['check_in'] : null);
        $checkOut = array_key_exists('check_out', $input)
            ? CallGuard::date($input['check_out'], 'check_out')
            : ($current !== null && ($current['check_out'] ?? null) !== null ? (string) $current['check_out'] : null);
        if ($checkIn !== null && $checkOut !== null && $checkOut < $checkIn) {
            throw ValidationException::withFields(['check_out' => 'Check out is before check in.']);
        }
        $confirmation = array_key_exists('confirmation', $input) || array_key_exists('confirmation_number', $input)
            ? (Fields::text($input['confirmation'] ?? $input['confirmation_number'] ?? '', 'confirmation', 80, false) ?? '')
            : ($current === null ? '' : (string) ($current['confirmation'] ?? ''));

        return [
            'name'        => (string) $name,
            'destination' => $destination,
            'start_date'  => $start,
            'end_date'    => $end,
            'status'      => $status,
            'owner_bot'   => $owner,
            'tags'        => $tags,
            'notes'       => $notes,
            'address'     => $address,
            'check_in'    => $checkIn,
            'check_out'   => $checkOut,
            'confirmation'=> $confirmation,
        ];
    }

    private function template(int $userId, int $id, string $actor, bool $ai): void
    {
        $row = $this->raw($userId, $id);
        if ($row['page_id'] !== null) {
            return;
        }
        $folderId = $this->ensureFolder($userId, $actor, $ai);
        $title = $this->pageTitle($row);
        $packing = (string) ToolPrefs::read($this->db, $userId, 'trips')['packing'];
        $body = PackingList::add($this->templateBody($row), explode("\n", $packing));
        $kind = $ai ? 'ai' : 'user';
        try {
            $page = $this->pages->create($userId, [
                'title'     => $title,
                'body'      => $body,
                'folder_id' => $folderId,
            ], $kind, 'create_trip', $actor);
        } catch (ValidationException $e) {
            if (!isset($e->fields()['title'])) {
                throw $e;
            }
            $page = $this->pages->create($userId, [
                'title'     => $title . ' #' . $id,
                'body'      => $body,
                'folder_id' => $folderId,
            ], $kind, 'create_trip', $actor);
        }
        $pageId = (int) $page['id'];
        $this->db->execute(
            'UPDATE pages SET trip_id = ? WHERE id = ? AND user_id = ?',
            [$id, $pageId, $userId]
        );
        $this->db->execute(
            'UPDATE trips SET folder_id = ?, page_id = ?, updated_at = ? WHERE id = ? AND user_id = ?',
            [$folderId, $pageId, $this->stamp(), $id, $userId]
        );
    }

    /**
     * @param array<string, mixed> $row
     */
    private function pageTitle(array $row): string
    {
        $title = (string) $row['name'];
        if ((string) $row['destination'] !== '') {
            $title .= ' — ' . $row['destination'];
        }
        if (mb_strlen($title) > 200) {
            $title = mb_substr($title, 0, 200);
        }

        return $title;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function templateBody(array $row): string
    {
        $when = 'Dates are not set yet.';
        if ($row['start_date'] !== null || $row['end_date'] !== null) {
            $when = trim((string) ($row['start_date'] ?? '')) . ' to ' . trim((string) ($row['end_date'] ?? ''));
        }
        $where = (string) $row['destination'] !== '' ? (string) $row['destination'] : 'Destination not set.';

        return "# Overview\n\n{$row['name']}. {$where}\n\n# Dates\n\n{$when}\n\n# Flights\n\n# Lodging\n\n# Budget\n\n# Packing\n\n# To-dos\n";
    }

    private function ensureFolder(int $userId, string $actor, bool $ai): int
    {
        try {
            return $this->pages->folderIdByPath($userId, self::FOLDER);
        } catch (NotFoundException) {
            $created = $this->pages->createFolder($userId, self::FOLDER, null, $ai ? 'ai' : 'user', 'create_trip');

            return (int) $created['id'];
        }
    }

    /**
     * @param array<string, mixed> $input
     */
    private function link(int $userId, int $id, array $input): void
    {
        $pages = Fields::ids($input['page_ids'] ?? null, 'page_ids', 20);
        $items = Fields::ids($input['shopping_item_ids'] ?? null, 'shopping_item_ids', 40);
        $handoffs = Fields::ids($input['handoff_ids'] ?? null, 'handoff_ids', 20);
        if ($pages !== []) {
            $this->assign($userId, $pages, $id, 'page_ids', 'pages');
        }
        if ($items !== []) {
            $this->assign($userId, $items, $id, 'shopping_item_ids', 'shopping_items');
        }
        if ($handoffs !== []) {
            $this->assign($userId, $handoffs, $id, 'handoff_ids', 'handoffs');
        }
    }

    /**
     * @param list<int> $ids
     */
    private function assign(int $userId, array $ids, int $tripId, string $field, string $table): void
    {
        $literal = PgArray::ints($ids);
        if ($table === 'pages') {
            $found = $this->db->fetchAll(
                'SELECT id FROM pages WHERE user_id = ? AND id = ANY(?::bigint[])',
                [$userId, $literal]
            );
        } elseif ($table === 'shopping_items') {
            $found = $this->db->fetchAll(
                'SELECT id FROM shopping_items WHERE user_id = ? AND id = ANY(?::bigint[])',
                [$userId, $literal]
            );
        } else {
            $found = $this->db->fetchAll(
                'SELECT id FROM handoffs WHERE user_id = ? AND id = ANY(?::bigint[])',
                [$userId, $literal]
            );
        }
        if (count($found) !== count($ids)) {
            throw ValidationException::withFields([$field => 'One of those rows was not found.']);
        }
        if ($table === 'pages') {
            $this->db->execute(
                'UPDATE pages SET trip_id = ? WHERE user_id = ? AND id = ANY(?::bigint[])',
                [$tripId, $userId, $literal]
            );
        } elseif ($table === 'shopping_items') {
            $this->db->execute(
                'UPDATE shopping_items SET trip_id = ? WHERE user_id = ? AND id = ANY(?::bigint[])',
                [$tripId, $userId, $literal]
            );
        } else {
            $this->db->execute(
                'UPDATE handoffs SET trip_id = ? WHERE user_id = ? AND id = ANY(?::bigint[])',
                [$tripId, $userId, $literal]
            );
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function present(int $userId, int $id, bool $withLinks, bool $hiddenOk = false): array
    {
        $card = $this->card($this->raw($userId, $id, $hiddenOk));
        if (!$withLinks) {
            return $card;
        }
        $tags = $card['tags'];
        $name = mb_strtolower($card['name']);
        $card['pages'] = $this->linkedPages($userId, $id);
        $card['shopping_items'] = $this->linkedItems($userId, $id, $name, $tags);
        $card['handoffs'] = $this->linkedHandoffs($userId, $id, $tags);
        $card['stay_count'] = (int) $this->db->fetchScalar(
            'SELECT COUNT(*) FROM travel_stays WHERE user_id = ? AND trip_id = ?',
            [$userId, $id]
        );
        if ($card['page_id'] !== null) {
            $card['url'] = PageUrl::forId((int) $card['page_id']);
        }

        return $card;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function card(array $row): array
    {
        $pageId = $row['page_id'] !== null ? (int) $row['page_id'] : null;
        $lodging = $this->lodging((int) $row['user_id'], (int) $row['id'], $row);

        return [
            'id'          => (int) $row['id'],
            'name'        => (string) $row['name'],
            'destination' => (string) $row['destination'],
            'start_date'  => $row['start_date'] !== null ? (string) $row['start_date'] : null,
            'end_date'    => $row['end_date'] !== null ? (string) $row['end_date'] : null,
            'status'      => (string) $row['status'],
            'owner_bot'   => $row['owner_bot'] !== null ? (string) $row['owner_bot'] : null,
            'tags'        => PgArray::readText($row['tags'] ?? '{}'),
            'folder_id'   => $row['folder_id'] !== null ? (int) $row['folder_id'] : null,
            'page_id'     => $pageId,
            'url'         => $pageId === null ? null : PageUrl::forId($pageId),
            'notes'       => (string) $row['notes'],
            'address'     => $lodging['address'],
            'check_in'    => $lodging['check_in'],
            'check_out'   => $lodging['check_out'],
            'lodging_from'=> $lodging['from'],
            'confirmation'=> (string) ($row['confirmation'] ?? ''),
            'hidden'      => ($row['hidden_at'] ?? null) !== null,
            'created_at'  => (string) $row['created_at'],
            'updated_at'  => (string) $row['updated_at'],
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function previewCard(array $row): array
    {
        $card = $this->card($row);
        $userId = (int) $row['user_id'];
        $id = (int) $row['id'];
        $stays = $this->db->fetchAll(
            'SELECT check_in, check_out FROM travel_stays WHERE user_id = ? AND trip_id = ?',
            [$userId, $id]
        );
        $nights = 0;
        foreach ($stays as $stay) {
            $in = (string) ($stay['check_in'] ?? '');
            $out = (string) ($stay['check_out'] ?? '');
            if ($in !== '' && $out !== '') {
                $nights += max(0, (int) ((strtotime($out) - strtotime($in)) / 86400));
            }
        }
        $card['stay_count'] = count($stays);
        $card['stay_nights'] = $nights;
        $card['flight_count'] = (int) $this->db->fetchScalar(
            "SELECT COUNT(*) FROM user_flight_watches WHERE user_id = ? AND is_active = 1 AND lower(confirmation) = lower(?)",
            [$userId, (string) ($row['confirmation'] ?? '')]
        );
        $pageId = $card['page_id'];
        $card['page_title'] = $pageId === null ? null : $this->db->fetchScalar(
            'SELECT title FROM pages WHERE id = ? AND user_id = ?',
            [$pageId, $userId]
        );

        return $card;
    }

    /**
     * Stored lodging wins. Empty fields come from the trip's stays.
     *
     * @param array<string, mixed> $row
     * @return array{address: string, check_in: ?string, check_out: ?string, from: string}
     */
    private function lodging(int $userId, int $id, array $row): array
    {
        $address = (string) ($row['address'] ?? '');
        $checkIn = ($row['check_in'] ?? null) !== null && $row['check_in'] !== '' ? (string) $row['check_in'] : null;
        $checkOut = ($row['check_out'] ?? null) !== null && $row['check_out'] !== '' ? (string) $row['check_out'] : null;
        if ($address !== '' && $checkIn !== null && $checkOut !== null) {
            return ['address' => $address, 'check_in' => $checkIn, 'check_out' => $checkOut, 'from' => 'trip'];
        }
        $stays = $this->db->fetchAll(
            'SELECT address, check_in, check_out FROM travel_stays WHERE user_id = ? AND trip_id = ? ORDER BY check_in, id',
            [$userId, $id]
        );
        if ($stays === []) {
            return ['address' => $address, 'check_in' => $checkIn, 'check_out' => $checkOut, 'from' => $address === '' && $checkIn === null ? '' : 'trip'];
        }
        $fromStay = false;
        if ($address === '') {
            foreach ($stays as $stay) {
                if (trim((string) $stay['address']) !== '') {
                    $address = (string) $stay['address'];
                    $fromStay = true;
                    break;
                }
            }
        }
        if ($checkIn === null) {
            $checkIn = (string) $stays[0]['check_in'];
            $fromStay = true;
        }
        if ($checkOut === null) {
            $checkOut = (string) $stays[array_key_last($stays)]['check_out'];
            $fromStay = true;
        }

        return ['address' => $address, 'check_in' => $checkIn, 'check_out' => $checkOut, 'from' => $fromStay ? 'stays' : 'trip'];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function linkedPages(int $userId, int $id): array
    {
        $rows = $this->db->fetchAll(
            'SELECT id, title FROM pages
             WHERE user_id = ? AND trip_id = ? AND archived_at IS NULL
             ORDER BY updated_at DESC, id DESC
             LIMIT 40',
            [$userId, $id]
        );
        $out = [];
        foreach ($rows as $row) {
            $pageId = (int) $row['id'];
            $out[] = [
                'id'    => $pageId,
                'title' => (string) $row['title'],
                'url'   => PageUrl::forId($pageId),
            ];
        }

        return $out;
    }

    /**
     * @param list<string> $tags
     * @return list<array<string, mixed>>
     */
    private function linkedItems(int $userId, int $id, string $name, array $tags): array
    {
        $labels = $tags;
        if ($name !== '') {
            $labels[] = $name;
        }
        $rows = $this->db->fetchAll(
            "SELECT id, name, order_wave, trip_id, list_id
             FROM shopping_items
             WHERE user_id = ?
               AND (
                    trip_id = ?
                    OR (? <> '' AND lower(btrim(COALESCE(order_wave, ''))) = ANY (?::text[]))
               )
             ORDER BY id DESC
             LIMIT 40",
            [$userId, $id, $labels === [] ? '' : '1', PgArray::text($labels)]
        );
        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'id'         => (int) $row['id'],
                'list_id'    => (int) $row['list_id'],
                'name'       => (string) $row['name'],
                'order_wave' => $row['order_wave'] !== null ? (string) $row['order_wave'] : null,
                'trip_id'    => $row['trip_id'] !== null ? (int) $row['trip_id'] : null,
            ];
        }

        return $out;
    }

    /**
     * @param list<string> $tags
     * @return list<array<string, mixed>>
     */
    private function linkedHandoffs(int $userId, int $id, array $tags): array
    {
        $rows = $this->db->fetchAll(
            'SELECT id, title, status, to_agent, trip_id
             FROM handoffs
             WHERE user_id = ?
               AND (trip_id = ? OR tags && ?::text[])
             ORDER BY updated_at DESC, id DESC
             LIMIT 40',
            [$userId, $id, PgArray::text($tags)]
        );
        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'id'       => (int) $row['id'],
                'title'    => (string) $row['title'],
                'status'   => (string) $row['status'],
                'to_agent' => $row['to_agent'] !== null ? (string) $row['to_agent'] : null,
                'trip_id'  => $row['trip_id'] !== null ? (int) $row['trip_id'] : null,
            ];
        }

        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    private function raw(int $userId, int $id, bool $hiddenOk = false): array
    {
        $row = $this->db->fetchOne('SELECT * FROM trips WHERE id = ? AND user_id = ?', [$id, $userId]);
        if ($row === null || (!$hiddenOk && ($row['hidden_at'] ?? null) !== null)) {
            throw new NotFoundException('That trip was not found.');
        }

        return $row;
    }

    /**
     * @param array<string, mixed> $keep
     * @param array<string, mixed> $drop
     * @return list<string>
     */
    private function tripDiff(array $keep, array $drop): array
    {
        $fields = [];
        foreach (['destination', 'start_date', 'end_date', 'status', 'address', 'check_in', 'check_out', 'page_id', 'stay_count', 'flight_count'] as $key) {
            $a = $keep[$key] ?? null;
            $b = $drop[$key] ?? null;
            if ((string) ($a ?? '') !== (string) ($b ?? '')) {
                $fields[] = $key;
            }
        }
        $keepTags = $keep['tags'] ?? [];
        $dropTags = $drop['tags'] ?? [];
        sort($keepTags);
        sort($dropTags);
        if ($keepTags !== $dropTags) {
            $fields[] = 'tags';
        }

        return $fields;
    }

    private function mergeInto(int $userId, int $keepId, int $dropId): void
    {
        $keep = $this->raw($userId, $keepId);
        $drop = $this->raw($userId, $dropId);
        $address = (string) ($keep['address'] ?? '');
        $checkIn = $keep['check_in'] ?? null;
        $checkOut = $keep['check_out'] ?? null;
        if ($address === '' && trim((string) ($drop['address'] ?? '')) !== '') {
            $address = (string) $drop['address'];
        }
        if (($checkIn === null || $checkIn === '') && ($drop['check_in'] ?? null)) {
            $checkIn = $drop['check_in'];
        }
        if (($checkOut === null || $checkOut === '') && ($drop['check_out'] ?? null)) {
            $checkOut = $drop['check_out'];
        }
        $keepTags = PgArray::readText($keep['tags'] ?? '{}');
        $dropTags = PgArray::readText($drop['tags'] ?? '{}');
        $tags = $keepTags === [] ? $dropTags : $keepTags;
        $pageId = $keep['page_id'];
        if ($pageId === null && $drop['page_id'] !== null) {
            $pageId = $drop['page_id'];
            $this->db->execute(
                'UPDATE pages SET trip_id = ? WHERE id = ? AND user_id = ?',
                [$keepId, (int) $pageId, $userId]
            );
        }
        $this->db->execute(
            'UPDATE trips SET address = ?, check_in = ?, check_out = ?, tags = ?::text[], page_id = ?, updated_at = ? WHERE id = ? AND user_id = ?',
            [$address, $checkIn, $checkOut, PgArray::text($tags), $pageId, $this->stamp(), $keepId, $userId]
        );
        $this->db->execute(
            'UPDATE travel_stays SET trip_id = ? WHERE user_id = ? AND trip_id = ?',
            [$keepId, $userId, $dropId]
        );
    }

    private function stamp(): string
    {
        return $this->clock->utcString($this->clock->now());
    }
}
