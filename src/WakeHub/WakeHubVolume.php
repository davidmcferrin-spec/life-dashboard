<?php

declare(strict_types=1);

namespace Dashboard\WakeHub;

/**
 * Volume and mute for a Roku, Samsung, or Android TV. Wake Hub has keys, not a volume route.
 * A set needs the current volume, because the keys only step.
 */
final class WakeHubVolume
{
    public const ACTIONS = ['set', 'up', 'down', 'mute', 'unmute'];

    public const TV = ['roku', 'samsung', 'android_tv'];

    /**
     * @param array<string, mixed> $result
     * @return array{volume: ?int, mute: ?bool, supports: bool}
     */
    public static function of(string $kind, array $result): array
    {
        $volume = null;
        foreach (['volume', 'volume_level', 'audio_volume', 'level'] as $key) {
            if (isset($result[$key]) && is_numeric($result[$key])) {
                $volume = max(0, min(100, (int) round((float) $result[$key])));
                break;
            }
        }
        $mute = null;
        foreach (['mute', 'muted', 'is_muted', 'volume_mute'] as $key) {
            if (!array_key_exists($key, $result)) {
                continue;
            }
            $raw = $result[$key];
            if (is_bool($raw)) {
                $mute = $raw;
                break;
            }
            if (is_int($raw) || $raw === '0' || $raw === '1' || $raw === 'true' || $raw === 'false') {
                $mute = filter_var($raw, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
                break;
            }
        }
        $supports = in_array($kind, self::TV, true)
            || ($result['supports_audio_volume_control'] ?? false) === true
            || $volume !== null
            || $mute !== null;

        return ['volume' => $volume, 'mute' => $mute, 'supports' => $supports];
    }

    public static function key(string $kind, string $action): string
    {
        return match ([$kind, $action]) {
            ['roku', 'up'] => 'VolumeUp',
            ['roku', 'down'] => 'VolumeDown',
            ['roku', 'mute'], ['roku', 'unmute'] => 'VolumeMute',
            ['android_tv', 'up'] => 'VolumeUp',
            ['android_tv', 'down'] => 'VolumeDown',
            ['android_tv', 'mute'], ['android_tv', 'unmute'] => 'VolumeMute',
            ['samsung', 'up'] => 'KEY_VOLUP',
            ['samsung', 'down'] => 'KEY_VOLDOWN',
            ['samsung', 'mute'], ['samsung', 'unmute'] => 'KEY_MUTE',
            default => throw new WakeHubException('Volume is for a Roku, Samsung, or Android TV.', 'wakehub_invalid', 422),
        };
    }
}
