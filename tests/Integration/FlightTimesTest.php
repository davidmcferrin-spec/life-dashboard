<?php

declare(strict_types=1);

namespace Dashboard\Tests\Integration;

use Dashboard\Config;
use Dashboard\Flight\FlightTimes;
use Dashboard\Flight\FlightWatchRepository;
use Dashboard\Flight\FlightWatchService;
use Dashboard\Location\Airports;

/** A flight is read in the time of each airport, whatever zone the dashboard is in. */
final class FlightTimesTest extends PgsqlTestCase
{
    private int $user;

    private FlightWatchService $flights;

    protected function setUp(): void
    {
        parent::setUp();
        $this->migrate();
        Config::overlay('APP_TIMEZONE', 'America/Chicago');
        $this->db->execute("INSERT INTO users (username, email, password_hash) VALUES ('ada', 'ada@x', 'h')");
        $this->user = (int) $this->db->lastInsertId();
        $this->flights = FlightWatchService::fromDatabase($this->db);
    }

    protected function tearDown(): void
    {
        Config::overlay('APP_TIMEZONE', null);
        parent::tearDown();
    }

    /** @return array<string, mixed> */
    private function add(string $leaves, ?string $lands, string $from, ?string $to): array
    {
        return $this->flights->create($this->user, 'XX1', '', null, $from, $to, $leaves, $lands);
    }

    public function testATicketTimeIsReadWhereTheAirportIs(): void
    {
        $one = $this->add('2035-01-04T15:10', '2035-01-04 21:05', 'sfo', 'KORD');
        self::assertSame(['2035-01-04 17:10:00', '2035-01-04 21:05:00'], [$one['departure_at'], $one['arrival_at']]);
        self::assertSame(['2035-01-04T15:10:00-08:00', 'America/Los_Angeles', '3:10 PM PST (5:10 PM CST)'], [$one['departs_at'], $one['departs_zone'], $one['departs_text']]);
        self::assertSame('9:05 PM CST', $one['arrives_text'], 'Both clocks agree, so it is said once.');

        // One saved before the airport counted is the same moment, and now reads right.
        $old = $this->flights->create($this->user, 'XX2', '2035-01-04 17:10:00', null, 'KSFO');
        self::assertSame('3:10 PM PST (5:10 PM CST)', $old['departs_text']);
        $given = $this->flights->create($this->user, 'XX3', '2035-01-04T15:10:00-08:00', null, 'KSFO');
        self::assertSame($old['departure_at'], $given['departure_at'], 'An offset counts.');
    }

    public function testDaysAndSummerTimeFollowTheAirport(): void
    {
        $late = $this->add('2035-07-04 23:30', '2035-07-05 07:45', 'SFO', 'JFK');
        self::assertSame(['11:30 PM PDT (Thu 1:30 AM CDT)', 'Thu 7:45 AM EDT (6:45 AM CDT)'], [$late['departs_text'], $late['arrives_text']]);
        // Phoenix keeps one time all year.
        self::assertSame('8:00 AM MST (10:00 AM CDT)', $this->add('2035-07-04 08:00', null, 'PHX', null)['departs_text']);
        self::assertSame('8:00 AM MST (9:00 AM CST)', $this->add('2035-01-04 08:00', null, 'PHX', null)['departs_text']);
        self::assertStringStartsWith('9:00 AM GMT+', $this->add('2035-01-04 09:00', null, 'DXB', null)['departs_text']);
        // Across the date line it lands on an earlier date than it left, and that is right.
        self::assertSame('2035-01-04', substr((string) $this->add('2035-01-05 01:00', '2035-01-04 17:30', 'NRT', 'LAX')['arrives_at'], 0, 10));
    }

    public function testATimeThatCannotBeReadIsRefused(): void
    {
        $bad = [
            ['2035-01-04 15:10', null, '', null], ['2035-01-04 15:10', null, 'QQQQ', null], ['2035-01-04 15:10', '2035-01-04 20:00', 'SFO', null],
            ['tomorrow', null, 'SFO', null], ['2035-02-30 10:00', null, 'SFO', null], ['', null, 'SFO', null],
            ['2035-01-04 15:10', '2035-01-04 15:00', 'SFO', 'LAX'],
        ];
        foreach ($bad as [$leaves, $lands, $from, $to]) {
            try {
                $this->add($leaves, $lands, $from, $to);
                self::fail("{$leaves} from {$from} was taken.");
            } catch (\InvalidArgumentException $e) {
                self::assertNotSame('', $e->getMessage());
            }
        }
        self::assertSame(0, (int) $this->db->fetchScalar("SELECT COUNT(*) FROM user_flight_watches WHERE ident = 'XX1'"));
    }

    public function testAnEditMovesOnlyWhatItNames(): void
    {
        $one = $this->flights->create($this->user, 'XX1', '2035-01-04 17:10');
        self::assertSame([null, '5:10 PM CST'], [$one['departs_zone'], $one['departs_text']]);
        $placed = $this->flights->update($one['id'], $this->user, ['origin_icao' => 'SFO']);
        self::assertSame('3:10 PM PST (5:10 PM CST)', $placed['departs_text']);
        $moved = $this->flights->update($one['id'], $this->user, ['departure_local' => '2035-01-04 16:00', 'arrival_local' => '2035-01-04 23:59', 'dest_icao' => 'ORD']);
        self::assertSame(['4:00 PM PST (6:00 PM CST)', '11:59 PM CST'], [$moved['departs_text'], $moved['arrives_text']]);
        self::assertNull($this->flights->update($one['id'], $this->user, ['arrival_local' => ''])['arrival_at']);
        self::assertNull($this->flights->update($one['id'], $this->user + 1, ['departure_local' => '2035-01-04 16:00']));
    }

    public function testTheMapKeepsTheDayItLeftThere(): void
    {
        $this->db->execute(
            "INSERT INTO user_flight_watches (user_id, ident, origin_icao, dest_icao, departure_at, is_complete, completed_at) VALUES (?, 'XX1', 'KSFO', 'KJFK', '2026-07-05 01:30:00', 1, '2026-07-05 12:00:00')",
            [$this->user]
        );
        (new FlightWatchRepository($this->db))->deleteExpiredBefore('2026-07-06 00:00:00');
        self::assertSame('2026-07-04', $this->db->fetchScalar('SELECT flown_on FROM travel_flights'));
    }

    public function testEveryAirportHasAZoneThisServerKnows(): void
    {
        $known = array_flip(\DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC));
        $missing = [];
        foreach (file(ROOT_DIR . '/resources/geo/airports.csv') as $line) {
            $code = substr($line, 0, 3);
            $zone = Airports::find($code)['timezone'] ?? '';
            if (!isset($known[$zone])) {
                $missing[] = $code . ' ' . $zone;
            }
        }
        self::assertSame([], $missing);
        self::assertSame('Pacific/Honolulu', FlightTimes::zone(null, '', 'nope', 'PHNL')?->getName());
    }
}
