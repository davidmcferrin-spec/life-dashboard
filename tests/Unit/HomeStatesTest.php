<?php

declare(strict_types=1);

namespace Dashboard\Tests\Unit;

use Dashboard\Home\HomeStates;
use PHPUnit\Framework\TestCase;

final class HomeStatesTest extends TestCase
{
    /** @return list<array<string, mixed>> */
    private static function states(): array
    {
        $row = static fn (string $id, string $state, array $attributes): array => ['entity_id' => $id, 'state' => $state, 'attributes' => $attributes];

        return [
            $row('sensor.freezer', '-17.5', ['friendly_name' => 'Freezer', 'unit_of_measurement' => '°C']),
            $row('sensor.version', '2026.12', ['friendly_name' => 'Version']),
            $row('sensor.gone', 'unavailable', ['friendly_name' => 'Attic', 'unit_of_measurement' => '%']),
            $row('binary_sensor.back', 'on', ['friendly_name' => 'Back door', 'device_class' => 'door']),
            $row('person.ada', 'Office', ['friendly_name' => 'Ada']),
            $row('lock.front', 'locked', []),
            $row('light.hall', 'unavailable', ['friendly_name' => 'Hall']),
            $row('automation.x', 'on', ['friendly_name' => 'Not watched']),
        ];
    }

    public function testOnlyWhatCanBeWatchedIsListed(): void
    {
        $rows = array_column(HomeStates::catalog(self::states()), null, 'id');
        self::assertSame(['person.ada', 'sensor.gone', 'binary_sensor.back', 'sensor.freezer', 'light.hall', 'lock.front'], array_keys($rows));
        self::assertSame(['°C', []], [$rows['sensor.freezer']['unit'], $rows['sensor.freezer']['choices']]);
        self::assertSame(['Open', 'Closed'], $rows['binary_sensor.back']['choices']);
        self::assertSame('lock.front', $rows['lock.front']['name']);
    }

    public function testReadings(): void
    {
        $read = static fn (string $id): ?array => HomeStates::reading(self::states(), $id);
        self::assertSame(['value' => -17.5, 'text' => null, 'unit' => '°C'], $read('sensor.freezer'));
        self::assertSame('Open', $read('binary_sensor.back')['text']);
        self::assertSame('Away', $read('person.ada')['text'], 'a named zone other than home is away');
        self::assertSame('Locked', $read('lock.front')['text']);
        self::assertNull($read('sensor.gone'));
        self::assertNull($read('light.hall'), 'an unavailable light is not off');
        self::assertNull($read('sensor.missing'));
    }
}
