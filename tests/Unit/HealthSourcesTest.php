<?php

declare(strict_types=1);

namespace Dashboard\Tests\Unit;

use Dashboard\Health\HealthSources;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class HealthSourcesTest extends TestCase
{
    /** @return iterable<string, array{?string, ?string, ?string}> */
    public static function places(): iterable
    {
        yield 'an app behind Health Connect' => ['health_connect', 'com.withings.wiscale2', 'Withings'];
        yield 'its letters run together' => ['health_connect', 'com.keto_mojo.app', 'Keto-Mojo'];
        yield 'Samsung Health' => ['samsung', 'com.sec.android.app.shealth', 'Samsung Health'];
        yield 'Health Connect did not say which app' => ['health_connect', null, 'Health Connect'];
        yield 'typed' => ['manual', null, 'Typed in'];
        yield 'typed from a device' => ['manual', 'com.withings.wiscale2', 'Typed in'];
        yield 'typed, as a day keeps it' => ['health_connect', 'manual', 'Typed in'];
        yield 'an app nobody listed' => ['health_connect', 'com.example.watch', 'Example'];
        yield 'Strava by its own sync' => ['strava', null, 'Strava'];
        yield 'not known' => ['other', null, null];
        yield 'nothing at all' => [null, null, null];
    }

    #[DataProvider('places')]
    public function testAReadingIsNamedAsAPersonWould(?string $source, ?string $origin, ?string $name): void
    {
        self::assertSame($name, HealthSources::name($source, $origin));
    }
}
