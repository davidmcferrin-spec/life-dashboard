<?php

declare(strict_types=1);

namespace Dashboard\WakeHub;

use Dashboard\Alerts\AlertState;

/**
 * One readable state for every kind of Wake Hub target. Each kind reports power
 * in its own shape, so the page and the MCP tools read this instead of guessing.
 */
final class WakeHubState
{
    /**
     * level is up, down, warn, or unknown.
     *
     * @param array<string, mixed> $result
     * @return array{level: string, label: string, detail: string}
     */
    public static function of(string $kind, array $result): array
    {
        return match ($kind) {
            'device' => self::reach($result),
            'plug' => self::plug($result),
            'outlet' => self::toggle($result['on'] ?? null),
            'roku' => self::roku($result),
            'samsung' => self::tv($result),
            'android_tv' => self::tv($result),
            'amt' => self::amt($result),
            'jetkvm' => self::jetkvm($result),
            'ups' => self::ups($result),
            'pdu' => self::pdu($result),
            default => self::state('unknown', 'Unknown'),
        };
    }

    /** @return array{level: string, label: string, detail: string} */
    private static function state(string $level, string $label, string $detail = ''): array
    {
        return ['level' => $level, 'label' => $label, 'detail' => $detail];
    }

    /** @return array{level: string, label: string, detail: string} */
    private static function toggle(mixed $on, string $detail = ''): array
    {
        return match ($on) {
            true => self::state('up', 'On', $detail),
            false => self::state('down', 'Off', $detail),
            default => self::state('unknown', 'Unknown', $detail),
        };
    }

    /** @return array{level: string, label: string, detail: string} */
    private static function plug(array $result): array
    {
        $bits = [];
        $fresh = 0;
        $sensors = WakeHubSensors::of($result);
        foreach ($sensors as $one) {
            $name = $one['name'] !== '' ? $one['name'] : $one['label'];
            if ($one['stale'] || $one['value'] === null) {
                $bits[] = $name . ' no reading';
                continue;
            }
            $fresh++;
            $bits[] = $name . ' ' . AlertState::amount(round(AlertState::convert($one['value'], $one['unit'], $one['show']), 1), $one['show']);
        }
        $detail = implode(' · ', $bits);
        if (!WakeHubSensors::only($result)) {
            return self::toggle($result['on'] ?? null, $detail);
        }

        return $sensors !== [] && $fresh === 0 ? self::state('warn', 'No reading', $detail) : self::state('up', 'Reporting', $detail);
    }

    /** @return array{level: string, label: string, detail: string} */
    private static function reach(array $result): array
    {
        return match ($result['reachable'] ?? null) {
            true => self::state('up', 'Up'),
            false => self::state('down', 'Down'),
            // Wake Hub answers null when the device has no reachability check.
            default => self::state('unknown', 'Not checked', 'No address to check in Wake Hub.'),
        };
    }

    /** @return array{level: string, label: string, detail: string} */
    private static function roku(array $result): array
    {
        $model = trim((string) ($result['model'] ?? ''));
        if (($result['power_state'] ?? '') === 'Standby') {
            return self::state('down', 'Standby', $model);
        }

        return self::toggle(is_bool($result['on'] ?? null) ? $result['on'] : null, $model);
    }

    /** @return array{level: string, label: string, detail: string} */
    private static function tv(array $result): array
    {
        $model = trim((string) ($result['model'] ?? ''));
        $app = trim((string) ($result['app'] ?? ''));
        $detail = $app !== '' ? ($model !== '' ? $model . ' · ' . $app : $app) : $model;
        if (($result['power_state'] ?? '') === 'Standby') {
            return self::state('down', 'Standby', $detail);
        }

        return self::toggle(is_bool($result['on'] ?? null) ? $result['on'] : null, $detail);
    }

    /** @return array{level: string, label: string, detail: string} */
    private static function amt(array $result): array
    {
        $name = strtolower((string) ($result['power_name'] ?? $result['power_state'] ?? ''));
        if ($name === 'on' || $name === '2') {
            return self::state('up', 'On');
        }
        if (str_starts_with($name, 'off')) {
            return self::state('down', 'Off');
        }
        if (str_contains($name, 'sleep') || str_contains($name, 'hibernate')) {
            return self::state('down', 'Asleep');
        }

        return $name === '' ? self::state('unknown', 'Unknown') : self::state('unknown', ucfirst(str_replace('_', ' ', $name)));
    }

    /** @return array{level: string, label: string, detail: string} */
    private static function jetkvm(array $result): array
    {
        if (is_array($result['atx'] ?? null) && is_bool($result['atx']['power_led'] ?? null)) {
            return self::toggle($result['atx']['power_led'], 'From the power LED');
        }
        if (is_array($result['dc'] ?? null) && is_bool($result['dc']['on'] ?? null)) {
            return self::toggle($result['dc']['on'], 'DC output');
        }

        return ($result['reachable'] ?? null) === true
            ? self::state('up', 'Up', 'The KVM answers. It does not report host power.')
            : self::state('unknown', 'Unknown');
    }

    /** @return array{level: string, label: string, detail: string} */
    private static function ups(array $result): array
    {
        $bits = [];
        if (is_numeric($result['capacity_pct'] ?? null)) {
            $bits[] = round((float) $result['capacity_pct']) . '% battery';
        }
        if (is_numeric($result['load_pct'] ?? null)) {
            $bits[] = round((float) $result['load_pct']) . '% load';
        }
        $detail = implode(' · ', $bits);
        $status = (string) ($result['output_status'] ?? '');

        return match ($status) {
            '', 'unknown' => self::state('unknown', 'Unknown', $detail),
            'on_line', 'on_eco', 'on_boost', 'on_buck' => self::state('up', 'On line', $detail),
            'off', 'on_sleep' => self::state('down', $status === 'off' ? 'Off' : 'Asleep', $detail),
            default => self::state('warn', ucfirst(str_replace('_', ' ', $status)), $detail),
        };
    }

    /** @return array{level: string, label: string, detail: string} */
    private static function pdu(array $result): array
    {
        $outlets = array_filter(is_array($result['outlets'] ?? null) ? $result['outlets'] : [], 'is_array');
        $on = count(array_filter($outlets, static fn (array $row): bool => ($row['on'] ?? null) === true));
        $bits = $outlets !== [] ? [$on . ' of ' . count($outlets) . ' outlets on'] : [];
        $amps = array_filter(is_array($result['bank_amps'] ?? null) ? $result['bank_amps'] : [], 'is_numeric');
        if ($amps !== []) {
            $bits[] = round(array_sum($amps), 1) . ' A';
        }

        return self::state('up', 'Up', implode(' · ', $bits));
    }
}
