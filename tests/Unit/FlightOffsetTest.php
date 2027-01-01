<?php

declare(strict_types=1);

namespace Dashboard\Tests\Unit;

use Dashboard\Config;
use Dashboard\Flight\FlightTimes;
use PHPUnit\Framework\TestCase;

final class FlightOffsetTest extends TestCase
{
    protected function tearDown(): void
    {
        Config::overlay('APP_TIMEZONE', null);
        parent::tearDown();
    }

    public function testStoredOffsetIsReturnedWithTheLocalTime(): void
    {
        Config::overlay('APP_TIMEZONE', 'America/Chicago');
        $times = FlightTimes::of([
            'departure_at' => '2035-01-04 17:10:00',
            'arrival_at' => '2035-01-04 21:05:00',
            'origin_icao' => 'KSFO',
            'dest_icao' => 'KORD',
            'departure_offset' => '-08:00',
            'arrival_offset' => '-06:00',
        ]);
        self::assertSame('2035-01-04T15:10:00-08:00', $times['departs_at']);
        self::assertSame('-08:00', $times['departs_offset']);
        self::assertSame('-06:00', $times['arrives_offset']);
        self::assertSame('-08:00', FlightTimes::offsetAt('2035-01-04 17:10:00', FlightTimes::zone('SFO')));

        $unknown = FlightTimes::of([
            'departure_at' => '2035-01-04 17:10:00',
            'arrival_at' => null,
            'origin_icao' => '',
            'dest_icao' => '',
            'departure_offset' => '-08:00',
        ]);
        self::assertSame('2035-01-04T15:10:00-08:00', $unknown['departs_at']);
        self::assertSame('-08:00', $unknown['departs_offset']);
        self::assertNull($unknown['departs_zone']);
    }
}
