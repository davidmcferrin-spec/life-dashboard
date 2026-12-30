<?php

declare(strict_types=1);

namespace Dashboard\WakeHub;

use Dashboard\Support\ValidationException;

/**
 * Shared power verbs. off, cycle, reboot, and shutdown need confirm.
 * Each collection accepts a different subset, so the verb is mapped before the hub call.
 */
final class WakeHubActions
{
    public const DEVICE = ['on', 'off', 'cycle', 'reboot', 'shutdown'];

    public const DESTRUCTIVE = ['off', 'cycle', 'reboot', 'shutdown'];

    public const METHODS = ['auto', 'wol', 'pdu', 'amt', 'jetkvm', 'plug', 'ups', 'roku', 'samsung', 'android_tv'];

    /** The outputs a light controller can have. */
    public const COMPONENTS = ['light', 'rgb', 'rgbw', 'cct', 'switch'];

    /**
     * Check the settings for one light channel. Wake Hub checks them against the controller itself.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public static function light(string $kind, string $action, array $input): array
    {
        $given = array_filter(array_intersect_key($input, array_flip(['channel', 'component', 'brightness', 'rgb', 'white', 'ct'])), static fn (mixed $one): bool => $one !== null);
        if ($given === [] && $action !== 'set') {
            return [];
        }
        $errors = [];
        if ($kind !== 'plug' || !in_array($action, ['on', 'off', 'cycle', 'set'], true)) {
            $errors['action'] = 'Light settings are for a plug such as plug:3, with on, off, cycle, or set.';
        }
        foreach (['channel' => [0, 99], 'brightness' => [0, 100], 'white' => [0, 255], 'ct' => [1000, 20000]] as $key => [$min, $max]) {
            if (isset($given[$key]) && (!is_int($given[$key]) || $given[$key] < $min || $given[$key] > $max)) {
                $errors[$key] = $key . ' must be a whole number from ' . $min . ' to ' . $max . '.';
            }
        }
        if (isset($given['component']) && !in_array($given['component'], self::COMPONENTS, true)) {
            $errors['component'] = 'component must be ' . implode(', ', self::COMPONENTS) . '.';
        }
        if (isset($given['rgb'])) {
            $rgb = $given['rgb'];
            $good = is_array($rgb) && array_is_list($rgb) && count($rgb) === 3
                && array_filter($rgb, static fn (mixed $one): bool => !is_int($one) || $one < 0 || $one > 255) === [];
            if (!$good) {
                $errors['rgb'] = 'rgb must be three whole numbers from 0 to 255.';
            }
        }
        if ($action === 'set' && array_intersect_key($given, array_flip(['brightness', 'rgb', 'white', 'ct'])) === []) {
            $errors['brightness'] ??= 'set needs brightness, rgb, white, or ct.';
        }
        if ($errors !== []) {
            throw ValidationException::withFields($errors);
        }

        return $given;
    }

    public static function normalize(string $action): string
    {
        return strtolower(trim($action));
    }

    public static function destructive(string $action): bool
    {
        return in_array(self::normalize($action), self::DESTRUCTIVE, true);
    }

    public static function forKind(string $kind, string $action): string
    {
        $action = self::normalize($action);
        if (!in_array($action, self::DEVICE, true)) {
            throw ValidationException::withFields(['action' => 'action must be on, off, cycle, reboot, or shutdown.']);
        }
        if ($kind === 'device' || $kind === 'amt' || $kind === 'jetkvm') {
            return $action;
        }
        if ($kind === 'outlet') {
            if ($action === 'shutdown') {
                throw ValidationException::withFields(['action' => 'A PDU outlet can be turned on, off, or rebooted.']);
            }

            return $action === 'cycle' || $action === 'reboot' ? 'reboot' : $action;
        }
        if ($kind === 'plug') {
            if ($action === 'shutdown') {
                throw ValidationException::withFields(['action' => 'A plug can be turned on, off, or cycled.']);
            }

            return $action === 'reboot' ? 'cycle' : $action;
        }
        if ($kind === 'ups') {
            return match ($action) {
                'on' => 'turn_on',
                'off' => 'turn_off',
                'shutdown' => 'shutdown',
                default => 'reboot',
            };
        }
        if ($kind === 'roku' || $kind === 'samsung' || $kind === 'android_tv') {
            if ($action !== 'on' && $action !== 'off') {
                $label = $kind === 'roku' ? 'A Roku' : ($kind === 'samsung' ? 'A Samsung TV' : 'An Android TV');
                throw ValidationException::withFields(['action' => $label . ' can be turned on or off.']);
            }

            return $action;
        }

        throw ValidationException::withFields(['device_id' => 'Pick an outlet on that PDU, such as pdu:1:3.']);
    }
}
