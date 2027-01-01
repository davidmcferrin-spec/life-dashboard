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
        $purged = $this->svc->trips->delete($this->user, (int) $first['id'], ['confirm' => true, 'purge' => true]);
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
        self::assertTrue($orders[0]['lines'][1]['substituted']);
    }
}
