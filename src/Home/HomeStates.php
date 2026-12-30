<?php

declare(strict_types=1);

namespace Dashboard\Home;

use Dashboard\DB\Database;
use Dashboard\Homelab\HomelabException;

/** Home Assistant's entities as readings: a number with its unit, or a state in plain words. */
final class HomeStates
{
    /** A large house has thousands of entities, at about 500 bytes each. */
    public const MAX_BYTES = 8_000_000;

    private const MAX_ROWS = 600;

    /** device_class of a binary sensor => [on, off] */
    private const WORDS = [
        'door' => ['Open', 'Closed'], 'window' => ['Open', 'Closed'], 'garage_door' => ['Open', 'Closed'], 'opening' => ['Open', 'Closed'],
        'lock' => ['Unlocked', 'Locked'], 'moisture' => ['Wet', 'Dry'], 'battery' => ['Low', 'Normal'], 'connectivity' => ['Connected', 'Disconnected'],
        'motion' => ['Detected', 'Clear'], 'occupancy' => ['Occupied', 'Empty'], 'presence' => ['Home', 'Away'], 'smoke' => ['Detected', 'Clear'], 'gas' => ['Detected', 'Clear'],
        'carbon_monoxide' => ['Detected', 'Clear'], 'vibration' => ['Detected', 'Clear'], 'sound' => ['Detected', 'Clear'], 'problem' => ['Problem', 'OK'], 'safety' => ['Unsafe', 'Safe'],
        'tamper' => ['Tampered', 'OK'], 'power' => ['On', 'Off'], 'plug' => ['Plugged in', 'Unplugged'], 'running' => ['Running', 'Stopped'],
    ];

    /** @param (\Closure(): ?list<array<string, mixed>>)|null $read for tests */
    public function __construct(private readonly Database $db, private readonly ?\Closure $read = null) {}

    public function configured(): bool
    {
        return $this->read !== null || (new HomeSettings($this->db))->connection() !== null;
    }

    /** @return list<array<string, mixed>>|null every entity, or null when Home Assistant did not answer */
    public function all(): ?array
    {
        if ($this->read !== null) {
            return ($this->read)();
        }
        $read = HomeRead::fromSettings(new HomeSettings($this->db));
        if ($read === null) {
            return null;
        }
        try {
            return $read->states();
        } catch (HomelabException) {
            return null;
        }
    }

    /** @return array<string, mixed>|null one entity with every attribute, or null when it is missing or Home Assistant did not answer */
    public function one(string $id): ?array
    {
        if ($this->read !== null) {
            foreach (($this->read)() ?? [] as $row) {
                if (($row['entity_id'] ?? null) === $id) {
                    return $row;
                }
            }

            return null;
        }
        $read = HomeRead::fromSettings(new HomeSettings($this->db));
        if ($read === null) {
            return null;
        }
        try {
            return $read->entity($id);
        } catch (HomelabException) {
            return null;
        }
    }

    /**
     * What can be watched, by name.
     *
     * @param list<array<string, mixed>> $states
     * @param (callable(array{id: string, name: string, unit: string, choices: list<string>}): bool)|null $keep picks rows before the list is cut to its longest
     * @return list<array{id: string, name: string, unit: string, choices: list<string>}>
     */
    public static function catalog(array $states, ?callable $keep = null): array
    {
        $out = [];
        foreach ($states as $row) {
            $id = (string) ($row['entity_id'] ?? '');
            $attributes = is_array($row['attributes'] ?? null) ? $row['attributes'] : [];
            $domain = strtok($id, '.');
            $choices = self::choices((string) $domain, $attributes);
            $unit = self::unit($attributes);
            // A sensor with no unit is text, such as a version. It cannot be over or under anything.
            if (strlen($id) > 200 || ($choices === null && ($domain !== 'sensor' || $unit === ''))) {
                continue;
            }
            $name = is_string($attributes['friendly_name'] ?? null) ? trim($attributes['friendly_name']) : '';
            $one = ['id' => $id, 'name' => mb_substr($name === '' ? $id : $name, 0, 100), 'unit' => $choices === null ? $unit : '', 'choices' => $choices ?? []];
            if ($keep === null || $keep($one)) {
                $out[] = $one;
            }
        }
        usort($out, static fn (array $a, array $b): int => strnatcasecmp($a['name'], $b['name']));

        return array_slice($out, 0, self::MAX_ROWS);
    }

    /**
     * @param list<array<string, mixed>> $states
     * @return array{value: ?float, text: ?string, unit: string}|null
     */
    public static function reading(array $states, string $id): ?array
    {
        foreach ($states as $row) {
            if (($row['entity_id'] ?? null) !== $id) {
                continue;
            }
            $state = is_scalar($row['state'] ?? null) ? trim((string) $row['state']) : '';
            if ($state === '' || in_array($state, ['unknown', 'unavailable', 'none'], true)) {
                return null;
            }
            $attributes = is_array($row['attributes'] ?? null) ? $row['attributes'] : [];
            $domain = (string) strtok($id, '.');
            $choices = self::choices($domain, $attributes);
            if ($choices === null) {
                return is_numeric($state) ? ['value' => (float) $state, 'text' => null, 'unit' => self::unit($attributes)] : null;
            }
            $text = match ($domain) {
                'person', 'device_tracker' => $state === 'home' ? 'Home' : 'Away',
                'lock', 'cover', 'alarm_control_panel' => ucfirst(str_replace('_', ' ', $state)),
                default => $state === 'on' ? $choices[0] : ($state === 'off' ? $choices[1] : null),
            };

            return $text === null ? null : ['value' => null, 'text' => $text, 'unit' => ''];
        }

        return null;
    }

    /**
     * @param array<string, mixed> $attributes
     * @return list<string>|null null when it is a number
     */
    private static function choices(string $domain, array $attributes): ?array
    {
        return match ($domain) {
            'binary_sensor' => self::WORDS[$attributes['device_class'] ?? ''] ?? ['On', 'Off'],
            'switch', 'light', 'input_boolean' => ['On', 'Off'],
            'person', 'device_tracker' => ['Home', 'Away'],
            'lock' => ['Locked', 'Unlocked', 'Jammed'],
            'cover' => ['Open', 'Closed'],
            'alarm_control_panel' => ['Disarmed', 'Armed home', 'Armed away', 'Armed night', 'Triggered'],
            default => null,
        };
    }

    /** @param array<string, mixed> $attributes */
    private static function unit(array $attributes): string
    {
        $unit = $attributes['unit_of_measurement'] ?? '';

        return is_string($unit) && mb_strlen($unit) <= 12 ? $unit : '';
    }
}
