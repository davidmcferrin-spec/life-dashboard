<?php

declare(strict_types=1);

namespace Dashboard\Tests\Integration;

use Dashboard\Flight\FlightWatchService;
use Dashboard\Location\TravelMap;
use Dashboard\Support\Clock;
use Dashboard\Support\NotFoundException;
use Dashboard\Support\ValidationException;
use Dashboard\Tracking\Services;

final class TravelPantryBatchTest extends PgsqlTestCase
{
    private int $user;

    private Services $svc;

    protected function setUp(): void
    {
        parent::setUp();
        $this->migrate();
        $this->db->execute(
            'INSERT INTO users (username, email, password_hash) VALUES (?, ?, ?)',
            ['ada', 'ada@x', 'h']
        );
        $this->user = (int) $this->db->lastInsertId();
        $this->svc = new Services($this->db, new Clock('America/Chicago'));
    }

    public function testHotelStayKeepsChainPaymentTripAndLoyalty(): void
    {
        $trip = $this->svc->trips->create($this->user, [
            'name' => 'Nashville',
            'destination' => 'Nashville',
            'start_date' => '2026-12-30',
            'end_date' => '2027-01-03',
        ], 'ada', false)['trip'];
        $map = new TravelMap($this->db, new Clock('America/Chicago'));
        $stay = $map->saveStay($this->user, null, [
            'name' => 'Hilton Nashville',
            'chain' => 'Hilton',
            'confirmation' => 'H123',
            'address' => '1 Hotel Way',
            'check_in' => '2026-12-30',
            'check_out' => '2027-01-02',
            'points_used' => 40000,
            'trip_id' => $trip['id'],
        ])['stay'];
        self::assertSame('Hilton', $stay['chain']);
        self::assertSame(3, $stay['nights']);
        self::assertSame(40000, $stay['points_used']);
        self::assertSame((int) $trip['id'], $stay['trip_id']);

        $again = $map->saveStay($this->user, null, [
            'name' => 'Hilton Nashville Downtown',
            'chain' => 'Hilton',
            'confirmation' => 'H123',
            'check_in' => '2026-12-30',
            'check_out' => '2027-01-02',
            'paid_amount' => 0,
        ])['stay'];
        self::assertSame($stay['id'], $again['id']);
        self::assertSame('Hilton Nashville Downtown', $again['name']);
        self::assertCount(1, $map->listStays($this->user, [])['stays']);

        $loyalty = $map->loyalty($this->user, null);
        $byYear = [];
        foreach ($loyalty['chains'] as $row) {
            $byYear[$row['year']] = $row;
        }
        self::assertSame(2, $byYear[2026]['nights']);
        self::assertSame(1, $byYear[2027]['nights']);
        self::assertSame('Hilton', $byYear[2026]['chain']);

        $got = $this->svc->trips->get($this->user, (int) $trip['id'])['trip'];
        self::assertSame('1 Hotel Way', $got['address']);
        self::assertSame('2026-12-30', $got['check_in']);
        self::assertSame('2027-01-02', $got['check_out']);
        self::assertSame('stays', $got['lodging_from']);
    }

    public function testTripLodgingDeleteAndConfirmationDedupe(): void
    {
        $first = $this->svc->trips->create($this->user, [
            'name' => 'Work trip',
            'confirmation' => 'ABC99',
            'address' => '9 Main',
            'check_in' => '2027-02-01',
            'check_out' => '2027-02-03',
        ], 'ada', false)['trip'];
        self::assertSame('trip', $first['lodging_from']);
        $again = $this->svc->trips->create($this->user, [
            'name' => 'Work trip updated',
            'confirmation_number' => 'ABC99',
        ], 'ada', false);
        self::assertTrue($again['updated']);
        self::assertSame($first['id'], $again['trip']['id']);
        self::assertSame('Work trip updated', $again['trip']['name']);

        $this->db->execute('DROP INDEX uq_trips_confirmation');
        $this->db->execute(
            "INSERT INTO trips (user_id, name, confirmation) VALUES (?, 'Dup', 'ZZ1'), (?, 'Dup 2', 'ZZ1')",
            [$this->user, $this->user]
        );
        $dry = $this->svc->trips->dedupe($this->user, true, false);
        self::assertTrue($dry['dry_run']);
        self::assertNotSame([], $dry['trips']);
        self::assertCount(3, $this->svc->trips->list($this->user, [])['trips']);
        try {
            $this->svc->trips->dedupe($this->user, false, false);
            self::fail('apply needs confirm');
        } catch (ValidationException) {
        }
        $applied = $this->svc->trips->dedupe($this->user, false, true);
        self::assertFalse($applied['dry_run']);
        self::assertCount(2, $this->svc->trips->list($this->user, [])['trips']);

        try {
            $this->svc->trips->delete($this->user, (int) $first['id'], []);
            self::fail('delete needs confirm');
        } catch (ValidationException) {
        }
        $hidden = $this->svc->trips->delete($this->user, (int) $first['id'], ['confirm' => true]);
        self::assertTrue($hidden['hidden']);
        try {
            $this->svc->trips->get($this->user, (int) $first['id']);
            self::fail('hidden trip is gone from get');
        } catch (NotFoundException) {
        }
        self::assertNotNull($this->db->fetchOne('SELECT id FROM trips WHERE id = ?', [(int) $first['id']]));
        try {
            $this->svc->trips->delete($this->user, (int) $first['id'], ['confirm' => true, 'purge' => true]);
            self::fail('purge needs the trip name');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('confirm_name', $e->fields());
        }
        try {
            $this->svc->trips->delete($this->user, (int) $first['id'], ['confirm' => true, 'purge' => true, 'confirm_name' => 'Wrong name']);
            self::fail('purge needs the exact trip name');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('confirm_name', $e->fields());
        }
        self::assertNotNull($this->db->fetchOne('SELECT id FROM trips WHERE id = ?', [(int) $first['id']]));
        $tripName = (string) $this->db->fetchScalar('SELECT name FROM trips WHERE id = ?', [(int) $first['id']]);
        $purged = $this->svc->trips->delete($this->user, (int) $first['id'], ['confirm' => true, 'purge' => true, 'confirm_name' => $tripName]);
        self::assertTrue($purged['purged']);
        self::assertNull($this->db->fetchOne('SELECT id FROM trips WHERE id = ?', [(int) $first['id']]));
    }

    public function testFlightStoresOffsetsAndDedupesByConfirmation(): void
    {
        $flights = FlightWatchService::fromDatabase($this->db);
        $one = $flights->create($this->user, 'UA1', '', null, 'SFO', 'ORD', '2035-01-04 15:10', '2035-01-04 21:05', 'CONF1');
        self::assertSame('-08:00', $one['departs_offset']);
        self::assertSame('-06:00', $one['arrives_offset']);
        self::assertSame('CONF1', $one['confirmation']);
        $again = $flights->create($this->user, 'UA1', '', null, 'SFO', 'ORD', '2035-01-04 15:10', '2035-01-04 21:05', 'CONF1');
        self::assertSame($one['id'], $again['id']);
        self::assertSame(1, (int) $this->db->fetchScalar(
            "SELECT COUNT(*) FROM user_flight_watches WHERE user_id = ? AND ident = 'UA1'",
            [$this->user]
        ));
    }

    public function testPantryBulkCapAndWalmartReimport(): void
    {
        $items = [];
        for ($i = 0; $i < 201; $i++) {
            $items[] = ['name' => 'Item ' . $i, 'quantity' => 1];
        }
        try {
            $this->svc->pantry->addItems($this->user, $items, 'ada');
            self::fail('201 items should be refused');
        } catch (ValidationException $e) {
            self::assertStringContainsString('200', $e->getMessage() . json_encode($e->fields()));
        }
        $ok = [];
        for ($i = 0; $i < 41; $i++) {
            $ok[] = ['name' => 'Bulk ' . $i, 'quantity' => 1];
        }
        self::assertCount(41, $this->svc->pantry->addItems($this->user, $ok, 'ada')['lots']);

        $this->svc->pantry->upsertProduct($this->user, ['name' => 'Great Value Milk', 'category' => 'Dairy']);
        $this->svc->pantry->upsertProduct($this->user, ['name' => 'Oat Milk', 'category' => 'Dairy']);
        $first = $this->svc->pantry->importOrder($this->user, [
            'store' => 'Walmart',
            'text' => "Order #WM-1001\n2026-12-30\n2 x Great Value Milk $3.48\nSubstitution: Whole Milk -> Oat Milk\n",
        ], 'ada');
        self::assertFalse($first['updated']);
        self::assertSame('WM-1001', $first['order_ref']);
        self::assertNotSame([], $first['substitutions']);
        $lots = count($this->svc->pantry->listLots($this->user, ['status' => 'on_hand'])['lots']);
        $second = $this->svc->pantry->importOrder($this->user, [
            'store' => 'Walmart',
            'order_ref' => 'WM-1001',
            'items' => [
                ['name' => 'Great Value Milk', 'quantity' => 2, 'unit_price' => 3.48],
                ['name' => 'Oat Milk', 'quantity' => 1, 'original_name' => 'Whole Milk', 'substituted' => true, 'approved' => true],
            ],
        ], 'ada');
        self::assertTrue($second['updated']);
        self::assertSame($lots, count($this->svc->pantry->listLots($this->user, ['status' => 'on_hand'])['lots']));
        $orders = $this->svc->pantry->listOrders($this->user, 'Walmart')['orders'];
        self::assertCount(1, $orders);
        self::assertSame('walmart', $orders[0]['store']);
        self::assertTrue($orders[0]['lines'][1]['substituted']);

        $preview = $this->svc->pantry->importOrder($this->user, [
            'store' => 'Walmart',
            'order_ref' => 'WM-1001',
            'dry_run' => true,
            'items' => [
                ['name' => 'Great Value Milk', 'quantity' => 2, 'unit_price' => 3.48],
            ],
        ], 'ada');
        self::assertTrue($preview['dry_run']);
        self::assertSame(1, $preview['changes']['dropped']);
        self::assertCount(2, $this->svc->pantry->listOrders($this->user, 'Walmart')['orders'][0]['lines']);

        $this->svc->pantry->upsertProduct($this->user, ['name' => 'Salted Nuts', 'category' => 'Snacks']);
        $declined = $this->svc->pantry->importOrder($this->user, [
            'store' => 'Walmart',
            'order_ref' => 'WM-DECLINE',
            'items' => [
                ['name' => 'Salted Nuts', 'quantity' => 1, 'original_name' => 'Unsalted Nuts', 'substituted' => true, 'approved' => false],
            ],
        ], 'ada');
        self::assertSame([], $declined['lots']);
        $line = $this->svc->pantry->listOrders($this->user, 'Walmart')['orders'];
        $found = null;
        foreach ($line as $order) {
            if ($order['order_ref'] === 'WM-DECLINE') {
                $found = $order;
            }
        }
        self::assertNotNull($found);
        self::assertTrue($found['lines'][0]['declined']);
        self::assertTrue($found['lines'][0]['salt_differs']);
        self::assertFalse($found['lines'][0]['added']);
    }

    public function testSharedConfirmationMergesEmptyLodgingAndKeepsDifferingTripsTogether(): void
    {
        $this->db->execute('DROP INDEX uq_trips_confirmation');
        $keep = $this->svc->trips->create($this->user, [
            'name' => 'Denver ski trip',
            'destination' => 'Denver, CO',
            'start_date' => '2027-03-12',
            'end_date' => '2027-03-16',
            'confirmation' => 'QZ20LM',
            'tags' => ['family'],
        ], 'ada', false)['trip'];
        $this->db->execute(
            "INSERT INTO trips (user_id, name, destination, start_date, end_date, confirmation, address, tags)
             VALUES (?, 'Denver, March', 'Breckenridge, CO', '2027-03-12', '2027-03-16', 'QZ20LM', 'Ski lodge', '{family}')",
            [$this->user]
        );
        $dropId = (int) $this->db->lastInsertId();
        $map = new TravelMap($this->db, new Clock('America/Chicago'));
        $map->saveStay($this->user, null, [
            'name' => 'Lodge',
            'check_in' => '2027-03-12',
            'check_out' => '2027-03-16',
            'trip_id' => $dropId,
        ]);
        $dry = $this->svc->trips->dedupe($this->user, true, false);
        $group = null;
        foreach ($dry['trips'] as $row) {
            if ($row['confirmation'] === 'QZ20LM') {
                $group = $row;
            }
        }
        self::assertNotNull($group);
        self::assertFalse($group['skipped']);
        self::assertContains('destination', $group['differs'][0]);
        self::assertSame('', $this->svc->trips->get($this->user, (int) $keep['id'])['trip']['address']);
        $this->svc->trips->dedupe($this->user, false, true, true, ['OTHER']);
        $kept = $this->svc->trips->get($this->user, (int) $keep['id'])['trip'];
        self::assertSame('Ski lodge', $kept['address']);
        self::assertSame('Denver, CO', $kept['destination']);
        self::assertSame(['family'], $kept['tags']);
        self::assertSame($dropId, (int) $this->db->fetchScalar('SELECT id FROM trips WHERE id = ? AND hidden_at IS NOT NULL', [$dropId]));
        self::assertSame((int) $keep['id'], (int) $this->db->fetchScalar('SELECT trip_id FROM travel_stays WHERE user_id = ? AND name = ?', [$this->user, 'Lodge']));
        $actions = new \Dashboard\Automation\Actions($this->db, new Clock('America/Chicago'));
        $actions->run($this->user, ['do' => 'trip_dedupe', 'dry_run' => true], 'test');
    }

    public function testAutomationTripDedupeDoesNotHideFlightsWithoutFlightsWrite(): void
    {
        $flights = FlightWatchService::fromDatabase($this->db);
        $one = $flights->create($this->user, 'UA8', '', null, 'SFO', 'ORD', '2035-03-04 15:10', '2035-03-04 21:05', 'AUTO1');
        $this->db->execute('DROP INDEX uq_flight_watches_confirmation');
        $row = $this->db->fetchOne('SELECT departure_at FROM user_flight_watches WHERE id = ?', [(int) $one['id']]);
        $this->db->execute(
            "INSERT INTO user_flight_watches (user_id, ident, departure_at, origin_icao, dest_icao, is_active, confirmation)
             VALUES (?, 'UA8', ?, 'SFO', 'ORD', 1, 'AUTO1')",
            [$this->user, $row['departure_at']]
        );
        $actions = new \Dashboard\Automation\Actions($this->db, new Clock('America/Chicago'));
        $actions->run($this->user, ['do' => 'trip_dedupe', 'dry_run' => false], 'test');
        self::assertSame(2, (int) $this->db->fetchScalar(
            "SELECT COUNT(*) FROM user_flight_watches WHERE user_id = ? AND confirmation = 'AUTO1' AND is_active = 1",
            [$this->user]
        ));
    }

    public function testReviewTablesAnnounceChangesToOpenPages(): void
    {
        foreach ([
            'trips' => 'trg_trips_notify',
            'travel_stays' => 'trg_travel_stays_notify',
            'user_flight_watches' => 'trg_user_flight_watches_notify',
            'health_workouts' => 'trg_health_workouts_notify',
            'health_points' => 'trg_health_points_notify',
            'pantry_orders' => 'trg_pantry_orders_notify',
            'pantry_order_lines' => 'trg_pantry_order_lines_notify',
        ] as $table => $trigger) {
            self::assertSame(1, (int) $this->db->fetchScalar(
                'SELECT COUNT(*) FROM pg_trigger WHERE tgname = ? AND tgrelid = ?::regclass',
                [$trigger, $table]
            ), $trigger);
        }
    }

    public function testHiddenTripStaysHiddenAndDedupeKeepsTheVisibleRow(): void
    {
        $visible = $this->svc->trips->create($this->user, [
            'name' => 'Keep me',
            'confirmation' => 'HID1',
        ], 'ada', false)['trip'];
        $this->svc->trips->delete($this->user, (int) $visible['id'], ['confirm' => true]);
        $fresh = $this->svc->trips->create($this->user, [
            'name' => 'New visible',
            'confirmation' => 'HID1',
        ], 'ada', false)['trip'];
        self::assertNotSame($visible['id'], $fresh['id']);
        self::assertNotNull($this->db->fetchOne('SELECT hidden_at FROM trips WHERE id = ? AND hidden_at IS NOT NULL', [(int) $visible['id']]));

        $this->svc->trips->update($this->user, (int) $visible['id'], ['name' => 'Still hidden'], 'ada', false);
        self::assertNotNull($this->db->fetchOne('SELECT hidden_at FROM trips WHERE id = ? AND hidden_at IS NOT NULL', [(int) $visible['id']]));
        $this->svc->trips->delete($this->user, (int) $fresh['id'], ['confirm' => true]);
        $restored = $this->svc->trips->update($this->user, (int) $visible['id'], ['restore' => true, 'name' => 'Back'], 'ada', false);
        self::assertFalse($restored['trip']['hidden']);

        $this->svc->trips->delete($this->user, (int) $visible['id'], ['confirm' => true]);
        $fresh = $this->svc->trips->create($this->user, [
            'name' => 'New visible',
            'confirmation' => 'HID1',
        ], 'ada', false)['trip'];
        $this->db->execute('DROP INDEX uq_trips_confirmation');
        $this->db->execute(
            "INSERT INTO trips (user_id, name, confirmation, hidden_at) VALUES (?, 'Hidden dup', 'HID1', NOW())",
            [$this->user]
        );
        $this->db->execute(
            "INSERT INTO trips (user_id, name, confirmation) VALUES (?, 'Visible dup', 'HID1')",
            [$this->user]
        );
        $dry = $this->svc->trips->dedupe($this->user, true, false);
        $group = null;
        foreach ($dry['trips'] as $row) {
            if ($row['confirmation'] === 'HID1') {
                $group = $row;
            }
        }
        self::assertNotNull($group);
        self::assertSame((int) $fresh['id'], $group['keep_id']);
        self::assertNotContains((int) $visible['id'], $group['drop_ids']);
        $this->svc->trips->dedupe($this->user, false, true);
        self::assertNotNull($this->db->fetchOne('SELECT id FROM trips WHERE id = ? AND hidden_at IS NULL', [(int) $fresh['id']]));
    }

    public function testStayConfirmationIsPerHotelAndHiddenTripIsRejected(): void
    {
        $map = new TravelMap($this->db, new Clock('America/Chicago'));
        $hilton = $map->saveStay($this->user, null, [
            'name' => 'Hilton Garden',
            'chain' => 'Hilton',
            'confirmation' => 'SAME1',
            'check_in' => '2027-03-01',
            'check_out' => '2027-03-03',
        ])['stay'];
        $marriott = $map->saveStay($this->user, null, [
            'name' => 'Marriott Downtown',
            'chain' => 'Marriott',
            'confirmation' => 'SAME1',
            'check_in' => '2027-03-01',
            'check_out' => '2027-03-03',
        ])['stay'];
        self::assertNotSame($hilton['id'], $marriott['id']);
        self::assertCount(2, $map->listStays($this->user, [])['stays']);
        try {
            $map->saveStay($this->user, (int) $marriott['id'], [
                'name' => 'Marriott Downtown',
                'chain' => 'Hilton',
                'confirmation' => 'SAME1',
                'check_in' => '2027-03-01',
                'check_out' => '2027-03-03',
            ]);
            self::fail('same hotel confirmation should be a field error');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('confirmation', $e->fields());
        }

        $trip = $this->svc->trips->create($this->user, ['name' => 'Gone'], 'ada', false)['trip'];
        $this->svc->trips->delete($this->user, (int) $trip['id'], ['confirm' => true]);
        try {
            $map->saveStay($this->user, null, [
                'name' => 'Hyatt',
                'check_in' => '2027-04-01',
                'check_out' => '2027-04-02',
                'trip_id' => $trip['id'],
            ]);
            self::fail('hidden trip_id should be refused');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('trip_id', $e->fields());
        }
        $listId = (int) $this->svc->shopping->lists($this->user)[0]['id'];
        $item = $this->svc->shopping->addItems($this->user, $listId, [['name' => 'Socks']], 'user')[0];
        try {
            $this->svc->shopping->updateItem($this->user, (int) $item['id'], ['trip_id' => $trip['id']]);
            self::fail('shopping should refuse a hidden trip');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('trip_id', $e->fields());
        }
        try {
            $this->svc->handoffs->create($this->user, ['title' => 'Pack', 'trip_id' => $trip['id']], 'ada');
            self::fail('handoff should refuse a hidden trip');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('trip_id', $e->fields());
        }
    }

    public function testFlightDedupeHidesExtrasAndNeedsFlightsWriteToApply(): void
    {
        $flights = FlightWatchService::fromDatabase($this->db);
        $one = $flights->create($this->user, 'UA9', '', null, 'SFO', 'ORD', '2035-02-04 15:10', '2035-02-04 21:05', 'FD1');
        $this->db->execute('DROP INDEX uq_flight_watches_confirmation');
        $row = $this->db->fetchOne('SELECT departure_at FROM user_flight_watches WHERE id = ?', [(int) $one['id']]);
        $this->db->execute(
            "INSERT INTO user_flight_watches (user_id, ident, departure_at, origin_icao, dest_icao, is_active, confirmation)
             VALUES (?, 'UA9', ?, 'SFO', 'ORD', 1, 'FD1')",
            [$this->user, $row['departure_at']]
        );
        $skipped = $this->svc->trips->dedupe($this->user, false, true, false);
        self::assertTrue($skipped['flights_skipped']);
        self::assertSame([], $skipped['flights']);
        self::assertSame(2, (int) $this->db->fetchScalar(
            "SELECT COUNT(*) FROM user_flight_watches WHERE user_id = ? AND confirmation = 'FD1' AND is_active = 1",
            [$this->user]
        ));
        $applied = $flights->dedupe($this->user, false, true);
        self::assertSame(1, $applied['hidden']);
        self::assertSame(1, (int) $this->db->fetchScalar(
            "SELECT COUNT(*) FROM user_flight_watches WHERE user_id = ? AND confirmation = 'FD1' AND is_active = 1",
            [$this->user]
        ));
        self::assertSame((int) $one['id'], (int) $this->db->fetchScalar(
            "SELECT id FROM user_flight_watches WHERE user_id = ? AND confirmation = 'FD1' AND is_active = 1",
            [$this->user]
        ));
        self::assertSame(2, (int) $this->db->fetchScalar(
            "SELECT COUNT(*) FROM user_flight_watches WHERE user_id = ? AND confirmation = 'FD1'",
            [$this->user]
        ));
    }

    public function testPantryReimportUsesTheLineLedger(): void
    {
        $this->svc->pantry->upsertProduct($this->user, ['name' => 'Great Value Milk', 'category' => 'Dairy']);
        $this->svc->pantry->upsertProduct($this->user, ['name' => 'Oat Milk', 'category' => 'Dairy']);
        $this->svc->pantry->upsertProduct($this->user, ['name' => 'Almond Milk', 'category' => 'Dairy']);
        $this->svc->pantry->upsertProduct($this->user, ['name' => 'Salted Butter', 'category' => 'Dairy']);

        $first = $this->svc->pantry->importOrder($this->user, [
            'store' => 'Walmart',
            'order_ref' => 'LEDGER1',
            'items' => [
                ['name' => 'Great Value Milk', 'quantity' => 2],
                ['name' => 'Great Value Milk', 'quantity' => 1],
                ['name' => 'Oat Milk', 'quantity' => 2, 'original_name' => 'Whole Milk', 'substituted' => true],
                ['name' => 'Salted Butter', 'quantity' => 1],
            ],
        ], 'ada');
        self::assertCount(4, $first['lots']);
        $milkLots = array_values(array_filter($first['lots'], static fn (array $lot): bool => $lot['name'] === 'Great Value Milk'));
        self::assertCount(2, $milkLots);
        $oat = null;
        $butter = null;
        foreach ($first['lots'] as $lot) {
            if ($lot['name'] === 'Oat Milk') {
                $oat = $lot;
            }
            if ($lot['name'] === 'Salted Butter') {
                $butter = $lot;
            }
        }
        self::assertNotNull($oat);
        self::assertNotNull($butter);
        $this->svc->pantry->consume($this->user, ['lot_id' => $oat['id'], 'quantity' => 1], 'ada');
        $this->svc->pantry->toss($this->user, [$butter['id']], 'ada');

        $again = $this->svc->pantry->importOrder($this->user, [
            'store' => 'walmart',
            'order_ref' => 'LEDGER1',
            'items' => [
                ['name' => 'Great Value Milk', 'quantity' => 2],
                ['name' => 'Great Value Milk', 'quantity' => 1],
                ['name' => 'Almond Milk', 'quantity' => 2, 'original_name' => 'Whole Milk', 'substituted' => true],
            ],
        ], 'ada');
        self::assertTrue($again['updated']);
        $oatAfter = $this->db->fetchOne('SELECT quantity, status FROM pantry_lots WHERE id = ?', [(int) $oat['id']]);
        self::assertSame('used', $oatAfter['status']);
        $butterAfter = $this->db->fetchOne('SELECT status FROM pantry_lots WHERE id = ?', [(int) $butter['id']]);
        self::assertSame('tossed', $butterAfter['status']);
        $almond = $this->db->fetchOne(
            "SELECT l.quantity, l.status FROM pantry_lots l JOIN pantry_products p ON p.id = l.product_id
             WHERE l.user_id = ? AND p.name = 'Almond Milk' AND l.order_ref = 'LEDGER1'",
            [$this->user]
        );
        self::assertSame('on_hand', $almond['status']);
        self::assertEquals(2.0, (float) $almond['quantity']);
        $milkQty = $this->db->fetchAll(
            "SELECT l.quantity FROM pantry_lots l JOIN pantry_products p ON p.id = l.product_id
             WHERE l.user_id = ? AND p.name = 'Great Value Milk' AND l.order_ref = 'LEDGER1' AND l.status = 'on_hand'
             ORDER BY l.id",
            [$this->user]
        );
        self::assertCount(2, $milkQty);
        self::assertEquals(2.0, (float) $milkQty[0]['quantity']);
        self::assertEquals(1.0, (float) $milkQty[1]['quantity']);

        $partial = $this->svc->pantry->importOrder($this->user, [
            'store' => 'Walmart',
            'order_ref' => 'LEDGER2',
            'items' => [['name' => 'Oat Milk', 'quantity' => 3]],
        ], 'ada');
        $lotId = (int) $partial['lots'][0]['id'];
        $this->svc->pantry->consume($this->user, ['lot_id' => $lotId, 'quantity' => 1], 'ada');
        $this->svc->pantry->importOrder($this->user, [
            'store' => 'Walmart',
            'order_ref' => 'LEDGER2',
            'items' => [['name' => 'Oat Milk', 'quantity' => 3]],
        ], 'ada');
        $left = $this->db->fetchOne('SELECT quantity, status FROM pantry_lots WHERE id = ?', [$lotId]);
        self::assertSame('on_hand', $left['status']);
        self::assertEquals(2.0, (float) $left['quantity']);

        $expired = $this->svc->pantry->importOrder($this->user, [
            'store' => 'Walmart',
            'order_ref' => 'LEDGER3',
            'items' => [['name' => 'Oat Milk', 'quantity' => 1]],
        ], 'ada');
        $expiredId = (int) $expired['lots'][0]['id'];
        $this->db->execute("UPDATE pantry_lots SET status = 'expired' WHERE id = ?", [$expiredId]);
        $this->svc->pantry->importOrder($this->user, [
            'store' => 'Walmart',
            'order_ref' => 'LEDGER3',
            'items' => [['name' => 'Oat Milk', 'quantity' => 2]],
        ], 'ada');
        self::assertSame('expired', $this->db->fetchOne('SELECT status FROM pantry_lots WHERE id = ?', [$expiredId])['status']);

        try {
            $this->svc->pantry->importOrder($this->user, [
                'store' => 'Walmart',
                'order_ref' => 'BIG1',
                'text' => str_repeat('x', 256001),
            ], 'ada');
            self::fail('oversized import should be refused');
        } catch (ValidationException $e) {
            self::assertStringContainsString('256000', $e->getMessage() . json_encode($e->fields()));
        }

        $actions = new \Dashboard\Automation\Actions($this->db, new Clock('America/Chicago'));
        $actions->run($this->user, [
            'do' => 'pantry_order',
            'text' => "Order #KR-9001\n1 x Great Value Milk\n",
            'store' => 'Kroger',
        ], 'test');
        $kroger = $this->svc->pantry->listOrders($this->user, 'Kroger')['orders'];
        self::assertCount(1, $kroger);
        self::assertSame('kroger', $kroger[0]['store']);
    }

    public function testPantryReimportScalesPackSizeDeltas(): void
    {
        $this->svc->pantry->upsertProduct($this->user, [
            'name' => 'Cola',
            'category' => 'Beverages',
            'units_per_package' => 12,
            'piece_unit' => 'bottles',
        ]);
        $this->svc->pantry->upsertProduct($this->user, ['name' => 'Chips', 'category' => 'Snacks']);

        $first = $this->svc->pantry->importOrder($this->user, [
            'store' => 'Walmart',
            'order_ref' => 'PACK1',
            'items' => [
                ['name' => 'Cola', 'quantity' => 1],
                ['name' => 'Chips', 'quantity' => 1],
            ],
        ], 'ada');
        $colaId = (int) $first['lots'][0]['id'];
        self::assertSame('Cola', $first['lots'][0]['name']);
        self::assertEquals(12.0, (float) $first['lots'][0]['quantity']);

        $this->svc->pantry->importOrder($this->user, [
            'store' => 'Walmart',
            'order_ref' => 'PACK1',
            'items' => [
                ['name' => 'Cola', 'quantity' => 1],
                ['name' => 'Chips', 'quantity' => 1],
            ],
        ], 'ada');
        $same = $this->db->fetchOne('SELECT quantity, status FROM pantry_lots WHERE id = ?', [$colaId]);
        self::assertSame('on_hand', $same['status']);
        self::assertEquals(12.0, (float) $same['quantity']);

        $this->svc->pantry->importOrder($this->user, [
            'store' => 'Walmart',
            'order_ref' => 'PACK1',
            'items' => [
                ['name' => 'Cola', 'quantity' => 2],
                ['name' => 'Chips', 'quantity' => 1],
            ],
        ], 'ada');
        $raised = $this->db->fetchOne('SELECT quantity, status FROM pantry_lots WHERE id = ?', [$colaId]);
        self::assertSame('on_hand', $raised['status']);
        self::assertEquals(24.0, (float) $raised['quantity']);

        $this->svc->pantry->importOrder($this->user, [
            'store' => 'Walmart',
            'order_ref' => 'PACK1',
            'items' => [['name' => 'Chips', 'quantity' => 1]],
        ], 'ada');
        $dropped = $this->db->fetchOne('SELECT quantity, status FROM pantry_lots WHERE id = ?', [$colaId]);
        self::assertSame('used', $dropped['status']);
        self::assertEquals(0.0, (float) $dropped['quantity']);

        $partial = $this->svc->pantry->importOrder($this->user, [
            'store' => 'Walmart',
            'order_ref' => 'PACK2',
            'items' => [
                ['name' => 'Cola', 'quantity' => 1],
                ['name' => 'Chips', 'quantity' => 1],
            ],
        ], 'ada');
        $partialId = (int) $partial['lots'][0]['id'];
        self::assertEquals(12.0, (float) $partial['lots'][0]['quantity']);
        $this->svc->pantry->consume($this->user, ['lot_id' => $partialId, 'quantity' => 3], 'ada');
        $this->svc->pantry->importOrder($this->user, [
            'store' => 'Walmart',
            'order_ref' => 'PACK2',
            'items' => [
                ['name' => 'Cola', 'quantity' => 1],
                ['name' => 'Chips', 'quantity' => 1],
            ],
        ], 'ada');
        $kept = $this->db->fetchOne('SELECT quantity, status FROM pantry_lots WHERE id = ?', [$partialId]);
        self::assertSame('on_hand', $kept['status']);
        self::assertEquals(9.0, (float) $kept['quantity']);

        $this->svc->pantry->importOrder($this->user, [
            'store' => 'Walmart',
            'order_ref' => 'PACK2',
            'items' => [['name' => 'Chips', 'quantity' => 1]],
        ], 'ada');
        $gone = $this->db->fetchOne('SELECT quantity, status FROM pantry_lots WHERE id = ?', [$partialId]);
        self::assertSame('used', $gone['status']);
        self::assertEquals(0.0, (float) $gone['quantity']);
    }

    public function testReimportKeepsThePackSizeStoredOnTheLine(): void
    {
        $cola = $this->svc->pantry->upsertProduct($this->user, [
            'name' => 'Cola',
            'category' => 'Beverages',
            'units_per_package' => 12,
            'piece_unit' => 'bottles',
        ]);
        $first = $this->svc->pantry->importOrder($this->user, [
            'store' => 'Walmart',
            'order_ref' => 'PACK3',
            'items' => [['name' => 'Cola', 'quantity' => 2]],
        ], 'ada');
        $lotId = (int) $first['lots'][0]['id'];
        self::assertEquals(24.0, (float) $first['lots'][0]['quantity']);
        $line = $this->db->fetchOne('SELECT product_id, units_per_package, scaled_quantity FROM pantry_order_lines WHERE lot_id = ?', [$lotId]);
        self::assertSame((int) $cola['id'], (int) $line['product_id']);
        self::assertEquals(12.0, (float) $line['units_per_package']);
        self::assertEquals(24.0, (float) $line['scaled_quantity']);

        $this->svc->pantry->upsertProduct($this->user, [
            'product_id' => $cola['id'],
            'name' => 'Cola',
            'units_per_package' => 6,
            'piece_unit' => 'bottles',
        ]);
        $this->svc->pantry->importOrder($this->user, [
            'store' => 'Walmart',
            'order_ref' => 'PACK3',
            'items' => [['name' => 'Chips', 'quantity' => 1]],
        ], 'ada');
        $dropped = $this->db->fetchOne('SELECT quantity, status FROM pantry_lots WHERE id = ?', [$lotId]);
        self::assertSame('used', $dropped['status']);
        self::assertEquals(0.0, (float) $dropped['quantity']);
    }

    public function testADroppedLineSkipsALotWhoseProductIsGone(): void
    {
        $cola = $this->svc->pantry->upsertProduct($this->user, ['name' => 'Cola', 'category' => 'Beverages']);
        $this->svc->pantry->upsertProduct($this->user, ['name' => 'Chips', 'category' => 'Snacks']);
        $first = $this->svc->pantry->importOrder($this->user, [
            'store' => 'Walmart',
            'order_ref' => 'PACK4',
            'items' => [
                ['name' => 'Cola', 'quantity' => 1],
                ['name' => 'Chips', 'quantity' => 1],
            ],
        ], 'ada');
        $lotId = (int) $first['lots'][0]['id'];
        $fk = (string) $this->db->fetchScalar(
            "SELECT conname FROM pg_constraint WHERE conrelid = 'pantry_lots'::regclass AND contype = 'f' AND pg_get_constraintdef(oid) LIKE '%product_id%'"
        );
        self::assertNotSame('', $fk);
        $this->db->execute('ALTER TABLE pantry_lots DROP CONSTRAINT "' . str_replace('"', '', $fk) . '"');
        $this->db->execute('DELETE FROM pantry_products WHERE id = ?', [(int) $cola['id']]);
        $again = $this->svc->pantry->importOrder($this->user, [
            'store' => 'Walmart',
            'order_ref' => 'PACK4',
            'items' => [['name' => 'Chips', 'quantity' => 1]],
        ], 'ada');
        self::assertTrue($again['updated']);
        $lot = $this->db->fetchOne('SELECT quantity, status FROM pantry_lots WHERE id = ?', [$lotId]);
        self::assertNotNull($lot);
        self::assertSame('used', $lot['status']);
        self::assertEquals(0.0, (float) $lot['quantity']);
    }

    public function testMigrationBackfillKeepsArrivalAndPackSizeApart(): void
    {
        $sql = (string) file_get_contents(dirname(__DIR__, 2) . '/database/pgsql/0112_bot_batch_home.sql');
        $this->db->execute(
            "INSERT INTO places (user_id, name, kind, latitude, longitude, radius_m) VALUES (?, 'Home', 'home', 40, -100, 200)",
            [$this->user]
        );
        $place = (int) $this->db->lastInsertId();
        $this->db->execute(
            "INSERT INTO location_points (user_id, who, latitude, longitude, accuracy_m, source, at) VALUES (?, 'me', 40, -100, 10, 'phone', '2027-01-04 13:00:00')",
            [$this->user]
        );
        $this->db->execute(
            "INSERT INTO location_now (user_id, who, place_id, since, seen_at, tracking_started_at, arrived_at) VALUES (?, 'me', ?, '2027-01-04 13:00:00', '2027-01-04 13:00:00', NULL, NULL)",
            [$this->user, $place]
        );
        $cola = $this->svc->pantry->upsertProduct($this->user, [
            'name' => 'Cola',
            'category' => 'Beverages',
            'units_per_package' => 12,
            'piece_unit' => 'bottles',
        ]);
        $order = $this->svc->pantry->importOrder($this->user, [
            'store' => 'Walmart',
            'order_ref' => 'PACK5',
            'items' => [['name' => 'Cola', 'quantity' => 2]],
        ], 'ada');
        $this->db->execute(
            'UPDATE pantry_order_lines SET units_per_package = NULL, scaled_quantity = NULL WHERE order_id = (SELECT id FROM pantry_orders WHERE order_ref = ?)',
            ['PACK5']
        );
        $this->db->pdo()->exec($sql);
        $now = $this->db->fetchOne("SELECT tracking_started_at, arrived_at FROM location_now WHERE user_id = ? AND who = 'me'", [$this->user]);
        self::assertSame('2027-01-04 13:00:00', $now['tracking_started_at']);
        self::assertNull($now['arrived_at']);
        $line = $this->db->fetchOne(
            'SELECT units_per_package, scaled_quantity FROM pantry_order_lines WHERE product_id = ?',
            [(int) $cola['id']]
        );
        self::assertEquals(12.0, (float) $line['units_per_package']);
        self::assertEquals(24.0, (float) $line['scaled_quantity']);
        self::assertNotEmpty($order['lots']);
    }
}
