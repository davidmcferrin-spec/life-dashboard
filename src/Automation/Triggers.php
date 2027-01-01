<?php

declare(strict_types=1);

namespace Dashboard\Automation;

use Dashboard\Location\LocationService;
use Dashboard\Support\ValidationException;

/** What can set an automation off. Checks one when it is saved, and spells it out. AutomationRunner watches them. */
final class Triggers
{
    public const KINDS = ['arrive', 'leave', 'both_home', 'both_away', 'reading', 'alert', 'time', 'sun', 'every', 'calendar', 'timer', 'webhook', 'event'];

    public const MOST = 10;

    /** Those that are so for a while, and can be asked to stay so first. */
    public const LASTING = ['arrive', 'leave', 'both_home', 'both_away', 'reading', 'alert'];

    /** @return list<array<string, mixed>> */
    public static function clean(mixed $input, Known $known): array
    {
        if (!is_array($input) || !array_is_list($input) || count($input) > self::MOST) {
            throw ValidationException::withFields(['triggers' => 'triggers must be a list of up to ' . self::MOST . '. Leave it empty for one that is only run by hand.']);
        }
        $out = array_map(static fn (mixed $one): array => self::one($one, $known), $input);
        if (count(array_filter($out, static fn (array $one): bool => $one['kind'] === 'webhook')) > 1) {
            throw ValidationException::withFields(['triggers' => 'One web address is enough for an automation.']);
        }

        return $out;
    }

    /** @return array<string, mixed> */
    private static function one(mixed $input, Known $known): array
    {
        $bad = static fn (string $text): ValidationException => ValidationException::withFields(['triggers' => $text]);
        $kind = is_array($input) ? ($input['kind'] ?? '') : '';
        if (!is_array($input) || !in_array($kind, self::KINDS, true)) {
            throw $bad('A trigger needs a kind: ' . implode(', ', self::KINDS) . '.');
        }
        $whole = static function (string $key, int $default, int $min, int $max) use ($input, $bad): int {
            $value = filter_var($input[$key] ?? $default, FILTER_VALIDATE_INT);

            return $value === false || $value < $min || $value > $max ? throw $bad($key . ' must be ' . $min . ' to ' . $max . '.') : $value;
        };
        $text = static function (string $key) use ($input, $bad): string {
            $value = is_string($input[$key] ?? '') ? trim($input[$key] ?? '') : null;

            return $value === null || mb_strlen($value) > 100 ? throw $bad($key . ' must be up to 100 characters.') : $value;
        };
        switch ($kind) {
            case 'arrive':
            case 'leave':
                if (!in_array($input['who'] ?? '', LocationService::WHO, true)) {
                    throw $bad('who must be me, them, or car.');
                }
                $out = ['kind' => $kind, 'who' => $input['who'], 'place_id' => $known->place($input['place_id'] ?? null, 'triggers')];
                break;
            case 'both_home':
            case 'both_away':
                $out = ['kind' => $kind];
                break;
            case 'reading':
                $op = $input['op'] ?? 'is';
                if ($op !== 'changes' && !in_array($op, Conditions::OPS, true)) {
                    throw $bad('op must be ' . implode(', ', Conditions::OPS) . ', or changes.');
                }
                $out = ['kind' => 'reading'] + $known->reading($input, 'triggers') + ['op' => $op];
                if ($op === 'changes') {
                    return $out;
                }
                $out['value'] = $known->want($input, $op, 'triggers');
                break;
            case 'alert':
                $out = ['kind' => 'alert', 'alert_id' => $known->alert($input['alert_id'] ?? null, 'triggers'), 'on' => ($input['on'] ?? true) !== false];
                break;
            case 'time':
                return ['kind' => 'time', 'at' => Known::time($input['at'] ?? null) ?? throw $bad('Pick a time, such as 17:30.'), 'days' => Known::days($input['days'] ?? [], 'triggers')];
            case 'sun':
                if (!in_array($input['is'] ?? '', ['rise', 'set'], true)) {
                    throw $bad('is must be rise or set.');
                }
                $known->home('triggers');

                return ['kind' => 'sun', 'is' => $input['is'], 'offset_minutes' => $whole('offset_minutes', 0, -240, 240), 'days' => Known::days($input['days'] ?? [], 'triggers')];
            case 'every':
                return ['kind' => 'every', 'minutes' => $whole('minutes', 60, 5, 1440)];
            case 'calendar':
                return ['kind' => 'calendar', 'match' => $text('match'), 'before_minutes' => $whole('before_minutes', 0, 0, 1440)];
            case 'timer':
                return ['kind' => 'timer', 'match' => $text('match')];
            case 'webhook':
                return ['kind' => 'webhook'];
            default:
                $type = $text('type');
                if (preg_match('/^[A-Za-z0-9_.]{1,100}$/', $type) !== 1 || $type === 'state_changed') {
                    throw $bad('type is a Home Assistant event, such as zha_event or tag_scanned. For an entity, use kind reading.');
                }
                $known->allow('homeassistant:read', true, 'reads Home Assistant');
                $data = $input['data'] ?? [];
                if (!is_array($data) || count($data) > 10 || array_filter($data, static fn (mixed $one): bool => !is_scalar($one)) !== []) {
                    throw $bad('data must be up to 10 names with the value each must have.');
                }

                return ['kind' => 'event', 'type' => $type, 'data' => $data];
        }

        return $out + ['for_minutes' => $whole('for_minutes', 0, 0, 1440)];
    }

    /** @param array<string, mixed> $one */
    public static function say(array $one, Known $known): string
    {
        $for = ($one['for_minutes'] ?? 0) > 0 ? ' for ' . Known::span($one['for_minutes'] * 60) : '';
        $who = match ($one['who'] ?? '') {
            'me' => 'I',
            'them' => 'the other person',
            default => 'the car',
        };
        $verb = ($one['who'] ?? '') === 'me' ? '' : 's';

        return match ($one['kind']) {
            'arrive' => ($who === 'I' ? 'I arrive at ' : $who . ' arrives at ') . $known->placeName($one['place_id']) . ($for === '' ? '' : ' and stay' . $verb . $for),
            'leave' => ($who === 'I' ? 'I leave ' : $who . ' leaves ') . $known->placeName($one['place_id']) . ($for === '' ? '' : ' and stay' . $verb . ' away' . $for),
            'both_home' => 'we are both home' . $for,
            'both_away' => 'we are both away' . $for,
            'reading' => $one['op'] === 'changes' ? $one['name'] . ' changes' : Conditions::say($one, $known) . $for,
            'alert' => 'the alert ' . $known->alertName($one['alert_id']) . ($one['on'] ? ' starts' : ' is over') . ($for === '' ? '' : ' and stays so' . $for),
            'time' => 'it is ' . Known::clock($one['at']) . Known::dayWords($one['days']),
            'sun' => ($one['offset_minutes'] === 0 ? 'the sun ' : 'it is ' . Known::span(abs($one['offset_minutes']) * 60) . ($one['offset_minutes'] < 0 ? ' before' : ' after') . ' the sun ') . ($one['is'] === 'rise' ? 'rises' : 'sets') . Known::dayWords($one['days']),
            'every' => Known::span($one['minutes'] * 60) . ' went by',
            'calendar' => ($one['match'] === '' ? 'an event' : 'an event with "' . $one['match'] . '"') . ($one['before_minutes'] === 0 ? ' starts' : ' starts in ' . Known::span($one['before_minutes'] * 60)),
            'timer' => ($one['match'] === '' ? 'a timer' : 'the timer "' . $one['match'] . '"') . ' finishes',
            'webhook' => 'its web address is called',
            default => 'Home Assistant sends ' . $one['type'],
        };
    }
}
