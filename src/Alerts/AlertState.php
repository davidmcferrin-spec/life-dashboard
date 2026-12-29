<?php

declare(strict_types=1);

namespace Dashboard\Alerts;

/**
 * Decides what one check means for one rule. No database and no clock, so every case can be tested.
 */
final class AlertState
{
    /** Checks run every 5 minutes and a little late. Without this, "for 10 minutes" would take 15. */
    private const SLACK = 60;

    /** A rule that cannot be read is not a rule that is fine, so say so after this long. */
    public const BLIND_AFTER = 1800;

    /** Checks in range before an alert is over. One is not enough for a reading that sits on the limit. */
    private const OK_CHECKS = 2;

    /**
     * @param array{test: string, threshold: ?float, want: ?string, unit: string, for_minutes: int, repeat_minutes: int, state: string, since: ?int, ok_checks: int, blind_since: ?int, blind_told: bool, notified_at: ?int} $rule
     * @param array{value: ?float, text: ?string, unit: string}|null $reading null when there is no answer
     * @return array{state: string, since: ?int, ok_checks: int, blind_since: ?int, blind_told: bool, notified_at: ?int, event: string}
     *         event is fire, again, clear, blind, or an empty string.
     */
    public static function next(array $rule, ?array $reading, int $now): array
    {
        $out = [
            'state' => $rule['state'], 'since' => $rule['since'], 'ok_checks' => $rule['ok_checks'],
            'blind_since' => $rule['blind_since'], 'blind_told' => $rule['blind_told'], 'notified_at' => $rule['notified_at'], 'event' => '',
        ];
        if ($reading === null && $rule['test'] !== 'silent') {
            $out['blind_since'] ??= $now;
            if (!$out['blind_told'] && $now - $out['blind_since'] >= self::BLIND_AFTER - self::SLACK) {
                $out['blind_told'] = true;
                $out['event'] = 'blind';
            }

            return $out;
        }
        $out['blind_since'] = null;
        $out['blind_told'] = false;

        if (self::hit($rule, $reading)) {
            $out['ok_checks'] = 0;
            if ($rule['state'] === 'firing') {
                if ($rule['repeat_minutes'] > 0 && $now - (int) $rule['notified_at'] >= $rule['repeat_minutes'] * 60 - self::SLACK) {
                    $out['notified_at'] = $now;
                    $out['event'] = 'again';
                }

                return $out;
            }
            $out['since'] = $rule['state'] === 'pending' ? ($rule['since'] ?? $now) : $now;
            $out['state'] = 'pending';
            if ($now - $out['since'] >= $rule['for_minutes'] * 60 - self::SLACK) {
                $out['state'] = 'firing';
                $out['notified_at'] = $now;
                $out['event'] = 'fire';
            }

            return $out;
        }

        if ($rule['state'] === 'firing') {
            $out['ok_checks'] = $rule['ok_checks'] + 1;
            if ($out['ok_checks'] < self::OK_CHECKS) {
                return $out;
            }
            $out['event'] = 'clear';
        }
        $out['state'] = 'ok';
        $out['since'] = null;
        $out['ok_checks'] = 0;

        return $out;
    }

    /**
     * @param array<string, mixed> $rule
     * @param array{value: ?float, text: ?string, unit: string}|null $reading
     */
    private static function hit(array $rule, ?array $reading): bool
    {
        if ($rule['test'] === 'silent') {
            return $reading === null;
        }
        if ($reading === null) {
            return false;
        }
        if ($rule['test'] === 'is') {
            return $reading['text'] !== null && strcasecmp($reading['text'], (string) $rule['want']) === 0;
        }
        if ($reading['value'] === null) {
            return false;
        }
        $value = self::convert($reading['value'], $reading['unit'], (string) $rule['unit']);

        return $rule['test'] === 'above' ? $value > (float) $rule['threshold'] : $value < (float) $rule['threshold'];
    }

    /** Readings are °C. A rule may be written in °F. */
    public static function convert(float $value, string $from, string $to): float
    {
        return match (true) {
            $from === '°C' && $to === '°F' => $value * 9 / 5 + 32,
            $from === '°F' && $to === '°C' => ($value - 32) * 5 / 9,
            default => $value,
        };
    }

    public static function amount(float $value, string $unit): string
    {
        $digits = abs($value) >= 100 ? 0 : (abs($value) >= 10 ? 1 : 2);
        $text = number_format($value, $digits, '.', ',');
        if (str_contains($text, '.')) {
            $text = rtrim(rtrim($text, '0'), '.');
        }

        return $text . ($unit === '' ? '' : ($unit === '%' ? '%' : ' ' . $unit));
    }
}
