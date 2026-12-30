<?php

declare(strict_types=1);

namespace Dashboard\Tests\Unit;

use Dashboard\Location\Airports;
use Dashboard\Location\Cities;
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

    public function testAReadingIsInsideOrNot(): void
    {
        self::assertTrue(Geo::inside(self::HOME, 40.0001, -100.0, 20, false));
        self::assertFalse(Geo::inside(self::HOME, 40.1, -100.0, 20, true));
    }

    public function testAWanderingReadingDoesNotLeave(): void
    {
        // 230 m out is past the 200 m edge and inside the 250 m it takes to leave.
        self::assertNull(Geo::inside(self::HOME, 40.00207, -100.0, 0, true));
        self::assertFalse(Geo::inside(self::HOME, 40.00207, -100.0, 0, false));
        // 600 m out, give or take 500 m, could still be home.
        self::assertNull(Geo::inside(self::HOME, 40.0054, -100.0, 500, true));
        // One good to 3 km says nothing near home, and says away far from it.
        self::assertNull(Geo::inside(self::HOME, 40.0, -100.0, 3000, false));
        self::assertFalse(Geo::inside(self::HOME, 41.0, -100.0, 3000, true));
        // 100 miles is left within a mile of its edge, not 25 miles out.
        $region = ['radius_m' => 160934] + self::HOME;
        self::assertTrue(Geo::inside($region, 41.4, -100.0, 3000, false));
        self::assertNull(Geo::inside($region, 41.455, -100.0, 20, true));
        self::assertFalse(Geo::inside($region, 41.48, -100.0, 20, true));
    }

    #[DataProvider('cities')]
    public function testCitiesAreFoundByName(string $text, array $want): void
    {
        self::assertSame($want, array_slice(array_column(Cities::matches($text), 'label'), 0, 2));
    }

    public static function cities(): array
    {
        return [
            ['Huntsville, AL', ['Huntsville, AL, US']],
            ['huntsville, alabama', ['Huntsville, AL, US']],
            ['Huntsville, AL, US', ['Huntsville, AL, US']],
            ['Huntsville', ['Huntsville, AL, US', 'Huntsville, TX, US']],
            ['St Louis, MO', ['St. Louis, MO, US']],
            ['Washington, D.C.', ['Washington, DC, US']],
            ['New York, NY', ['New York City, NY, US']],
            ['London, CA', ['London, CA, US']],
            ['London, ON', ['London, ON, Canada']],
            ['London, UK', ['London, United Kingdom']],
            ['Paris, France', ['Paris, France']],
            ['Tbilisi, Georgia', ['Tbilisi, Georgia']],
            ['Main Street', []],
            ['', []],
        ];
    }

    public function testCitiesAreSuggestedWithTheirSize(): void
    {
        $first = Cities::search('huntsv, ala')[0];
        self::assertSame(['Huntsville, AL, US', 16093], [$first['label'], $first['radius_m']]);
        self::assertSame([], Cities::search('x'));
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
