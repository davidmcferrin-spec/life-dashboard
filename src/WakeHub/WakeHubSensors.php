<?php

declare(strict_types=1);

namespace Dashboard\WakeHub;

/**
 * Temperature and humidity probes on a Wake Hub plug record, such as The Pill by Shelly.
 */
final class WakeHubSensors
{
    /**
     * @param array<string, mixed> $row a plug from the list, or one plug's status
     * @return list<array{key: string, name: string, label: string, kind: string, value: ?float, unit: string, show: string, stale: bool}>
     */
    public static function of(array $row): array
    {
        $out = [];
        foreach (is_array($row['sensors'] ?? null) ? $row['sensors'] : [] as $one) {
            $kind = is_array($one) ? ($one['component'] ?? null) : null;
            if (($kind !== 'temperature' && $kind !== 'humidity') || !is_numeric($one['id'] ?? null)) {
                continue;
            }
            $raw = $one[$kind === 'temperature' ? 'temperature_c' : 'humidity'] ?? null;
            $out[] = [
                'key' => $kind . ':' . (int) $one['id'],
                'name' => trim((string) ($one['name'] ?? '')),
                // The number Wake Hub's own page shows.
                'label' => ucfirst($kind) . ' ' . ((int) $one['id'] + 1),
                'kind' => $kind,
                'value' => is_numeric($raw) ? (float) $raw : null,
                'unit' => $kind === 'temperature' ? '°C' : '%',
                'show' => $kind === 'temperature' ? (($one['temperature_unit'] ?? 'F') === 'C' ? '°C' : '°F') : '%',
                'stale' => ($one['stale'] ?? false) === true,
            ];
        }

        return $out;
    }

    /** A Pill whose mode has no output has nothing to turn on or off. */
    public static function only(array $status): bool
    {
        return ($status['controllable'] ?? null) === false;
    }
}
