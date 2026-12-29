<?php

declare(strict_types=1);

namespace Dashboard\Tests\Unit;

use Dashboard\Location\Airports;
use Dashboard\Location\Geo;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class GeoTest extends TestCase
{
    /** A degree of latitude is about 111.2 km. */
    private const HOME = ['id' => 1, 'latitude' => 40.0, 'longitude' => -100.0, 'radius_m' => 200];

    public function testDistances(): void
    {
        self::assertEqualsWithDelta(111195, Geo::meters(40, -100, 41, -100), 5);
        self::assertSame(0.0, Geo::meters(40, -100, 40, -100));
        self::assertEqualsWithDelta(2 * 111195, Geo::meters(0, 179, 0, -179), 10);
    }

    public function testAReadingIsInTheNearestPlaceItIsInside(): void
    {
        $shop = ['id' => 2, 'latitude' => 40.001, 'longitude' => -100.0, 'radius_m' => 200];
        self::assertSame(1, Geo::place([self::HOME, $shop], 40.0001, -100.0, 20, null));
        self::assertSame(2, Geo::place([self::HOME, $shop], 40.0009, -100.0, 20, 1));
        self::assertNull(Geo::place([self::HOME], 40.1, -100.0, 20, 1));
    }

    public function testAWanderingReadingDoesNotLeave(): void
    {
        // 230 m out is past the 200 m edge and inside the 250 m it takes to leave.
        self::assertFalse(Geo::place([self::HOME], 40.00207, -100.0, 0, 1));
        self::assertNull(Geo::place([self::HOME], 40.00207, -100.0, 0, null));
        // 600 m out, give or take 500 m, could still be home.
        self::assertFalse(Geo::place([self::HOME], 40.0054, -100.0, 500, 1));
        // One good to 3 km says nothing near home, and says away far from it.
        self::assertFalse(Geo::place([self::HOME], 40.0, -100.0, 3000, null));
        self::assertNull(Geo::place([self::HOME], 41.0, -100.0, 3000, 1));
    }

    #[DataProvider('spots')]
    public function testCoordinatesAreReadFromWhatPeoplePaste(string $text, ?array $want): void
    {
        self::assertSame($want, Geo::parse($text));
    }

    public static function spots(): array
    {
        return [
            ['40.5, -100.25', [40.5, -100.25]],
            ['40.5 -100.25', [40.5, -100.25]],
            ['https://www.google.com/maps/place/X/@40.1,-100.1,17z/data=!3m1!4b1!4m6!8m2!3d40.5!4d-100.25', [40.5, -100.25]],
            ['https://www.google.com/maps/@40.5,-100.25,15z', [40.5, -100.25]],
            ['https://maps.apple.com/?ll=40.5,-100.25&q=X', [40.5, -100.25]],
            ['https://www.google.com/maps?q=40.5%2C-100.25', [40.5, -100.25]],
            ['https://www.openstreetmap.org/?mlat=40.5&mlon=-100.25#map=15', [40.5, -100.25]],
            ['geo:40.5,-100.25', [40.5, -100.25]],
            ['140, 10', null],
            ['https://maps.app.goo.gl/abc123', null],
            ['12 Main Street', null],
        ];
    }

    public function testAirportsAreFoundByCodeAndCity(): void
    {
        self::assertSame('HSV', Airports::find('khsv')['iata'] ?? null);
        self::assertNull(Airports::find(''));
        self::assertNull(Airports::find('ZZZZ'));
        self::assertSame('BNA', Airports::search('bna')[0]['iata']);
        self::assertContains('BNA', array_column(Airports::search('Nashville'), 'iata'));
        self::assertSame([], Airports::search('x'));
        self::assertSame('Nashville', Airports::near(36.16, -86.78));
        self::assertNull(Airports::near(0.0, -30.0));
    }
}
