<?php

declare(strict_types=1);

namespace Dashboard\Automation;

use Dashboard\Location\LocationService;
use Dashboard\Support\ValidationException;

/**
 * An if: all, any, and not around single tests. A test that cannot be answered is null. All and any still
 * answer when the rest of them decide it, and otherwise the null goes up, so nobody acts on a guess.
 */
final class Conditions
{
    public const KINDS = ['all', 'any', 'not', 'place', 'both_home', 'both_away', 'reading', 'alert', 'between', 'days', 'sun', 'compare'];

    public const OPS = ['is', 'is_not', 'over', 'under'];

    private const DEPTH = 5;

    private const MOST = 20;

    private const WORDS = ['is' => 'is', 'is_not' => 'is not', 'over' => 'is over', 'under' => 'is under', 'contains' => 'contains', 'changes' => 'changes'];

    /**
     * @param array<string, mixed> $one
     * @param callable(string): mixed $value what a {name} holds, for compare
     */
    public static function holds(array $one, Facts $facts, int $userId, callable $value): ?bool
    {
        switch ($one['kind']) {
            case 'all':
            case 'any':
                $stop = $one['kind'] === 'any';
                $known = true;
                foreach ($one['of'] as $part) {
                    $is = self::holds($part, $facts, $userId, $value);
                    if ($is === $stop) {
                        return $stop;
                    }
                    $known = $known && $is !== null;
                }

                return $known ? !$stop : null;
            case 'not':
                $is = self::holds($one['of'][0], $facts, $userId, $value);

                return $is === null ? null : !$is;
            case 'place':
                $is = $facts->isAt($userId, $one['who'], $one['place_id']);
                if ($is === null) {
                    return null;
                }
                if ($is !== $one['there']) {
                    return false;
                }
                $need = (int) ($one['for_minutes'] ?? 0);
                if ($need < 1) {
                    return true;
                }
                $held = $facts->heldFor($userId, $one['who'], $one['place_id'], $one['there']);

                return $held === null ? null : $held >= $need * 60;
            case 'both_home':
            case 'both_away':
                $is = $facts->bothAtHome($userId, $one['kind'] === 'both_home');
                if ($is !== true) {
                    return $is;
                }
                $need = (int) ($one['for_minutes'] ?? 0);
                if ($need < 1) {
                    return true;
                }
                $held = $facts->bothHeldFor($userId, $one['kind'] === 'both_home');

                return $held === null ? null : $held >= $need * 60;
            case 'reading':
                $now = $facts->reading($userId, $one['key']);

                return $now === null ? null : self::test($now, $one['op'], (string) $one['value']);
            case 'alert':
                $is = $facts->alert($userId, $one['alert_id']);

                return $is === null ? null : $is === $one['on'];
            case 'between':
                $time = $facts->local()->format('H:i');

                return $one['after'] > $one['before'] ? $time >= $one['after'] || $time < $one['before'] : $time >= $one['after'] && $time < $one['before'];
            case 'days':
                return in_array((int) $facts->local()->format('N'), $one['days'], true);
            case 'sun':
                $up = $facts->daylight($userId, ($one['sunrise_offset'] ?? 0) * 60, ($one['sunset_offset'] ?? 0) * 60);

                return $up === null ? null : $up === ($one['is'] === 'up');
            default:
                $left = $value($one['left']);
                if (!is_scalar($left) || $left === '') {
                    return null;
                }
                $left = is_bool($left) ? ($left ? 'true' : 'false') : (string) $left;
                if ($one['op'] === 'contains') {
                    return mb_stripos($left, (string) $one['value']) !== false;
                }

                return self::test(['value' => is_numeric($left) ? (float) $left : null, 'text' => null, 'raw' => $left], $one['op'], (string) $one['value']);
        }
    }

    /** @param array{value: ?float, text: ?string, raw: string} $now */
    public static function test(array $now, string $op, string $want): ?bool
    {
        if ($op === 'over' || $op === 'under') {
            if ($now['value'] === null || !is_numeric($want)) {
                return null;
            }

            return $op === 'over' ? $now['value'] > (float) $want : $now['value'] < (float) $want;
        }
        $same = $now['value'] !== null && is_numeric($want)
            ? abs($now['value'] - (float) $want) < 0.0001
            : in_array(mb_strtolower(trim($want)), array_map(mb_strtolower(...), [$now['text'] ?? $now['raw'], $now['raw']]), true);

        return $same === ($op === 'is');
    }

    /** @return array<string, mixed> the condition as it is stored */
    public static function clean(mixed $input, Known $known, string $field, int $depth = 0): array
    {
        $bad = static fn (string $text): ValidationException => ValidationException::withFields([$field => $text]);
        $kind = is_array($input) ? ($input['kind'] ?? '') : '';
        if (!is_array($input) || !in_array($kind, self::KINDS, true)) {
            throw $bad('A condition needs a kind: ' . implode(', ', self::KINDS) . '.');
        }
        if ($kind === 'all' || $kind === 'any' || $kind === 'not') {
            $of = $input['of'] ?? null;
            if (!is_array($of) || !array_is_list($of) || $of === [] || count($of) > self::MOST || ($kind === 'not' && count($of) !== 1)) {
                throw $bad($kind === 'not' ? 'not needs of with one condition.' : $kind . ' needs of with 1 to ' . self::MOST . ' conditions.');
            }
            if ($depth >= self::DEPTH) {
                throw $bad('Conditions can be ' . self::DEPTH . ' deep.');
            }

            return ['kind' => $kind, 'of' => array_map(static fn (mixed $part): array => self::clean($part, $known, $field, $depth + 1), $of)];
        }
        switch ($kind) {
            case 'place':
                if (!in_array($input['who'] ?? '', LocationService::WHO, true)) {
                    throw $bad('who must be me, them, or car.');
                }
                $minutes = filter_var($input['for_minutes'] ?? 0, FILTER_VALIDATE_INT);
                if ($minutes === false || $minutes < 0 || $minutes > 1440) {
                    throw $bad('for_minutes must be 0 to 1440.');
                }

                return ['kind' => 'place', 'who' => $input['who'], 'place_id' => $known->place($input['place_id'] ?? null, $field), 'there' => ($input['there'] ?? true) !== false, 'for_minutes' => $minutes];
            case 'both_home':
            case 'both_away':
                $minutes = filter_var($input['for_minutes'] ?? 0, FILTER_VALIDATE_INT);
                if ($minutes === false || $minutes < 0 || $minutes > 1440) {
                    throw $bad('for_minutes must be 0 to 1440.');
                }

                return ['kind' => $kind, 'for_minutes' => $minutes];
            case 'reading':
                $op = $input['op'] ?? 'is';
                if (!in_array($op, self::OPS, true)) {
                    throw $bad('op must be ' . implode(', ', self::OPS) . '.');
                }

                return ['kind' => 'reading'] + $known->reading($input, $field) + ['op' => $op, 'value' => $known->want($input, $op, $field)];
            case 'alert':
                return ['kind' => 'alert', 'alert_id' => $known->alert($input['alert_id'] ?? null, $field), 'on' => ($input['on'] ?? true) !== false];
            case 'between':
                $after = Known::time($input['after'] ?? null);
                $before = Known::time($input['before'] ?? null);
                if ($after === null || $before === null || $after === $before) {
                    throw $bad('Pick both times, and make them different.');
                }

                return ['kind' => 'between', 'after' => $after, 'before' => $before];
            case 'days':
                $days = Known::days($input['days'] ?? null, $field);

                return ['kind' => 'days', 'days' => $days === [] ? [1, 2, 3, 4, 5, 6, 7] : $days];
            case 'sun':
                if (!in_array($input['is'] ?? '', ['up', 'down'], true)) {
                    throw $bad('is must be up or down.');
                }
                $known->home($field);
                $out = ['kind' => 'sun', 'is' => $input['is']];
                foreach (['sunrise_offset', 'sunset_offset'] as $key) {
                    $out[$key] = filter_var($input[$key] ?? 0, FILTER_VALIDATE_INT);
                    if ($out[$key] === false || abs($out[$key]) > 240) {
                        throw $bad($key . ' must be -240 to 240 minutes. Minus is before.');
                    }
                }

                return $out;
            default:
                $left = is_string($input['left'] ?? null) ? trim($input['left'], " {}\t\n") : '';
                $op = $input['op'] ?? 'is';
                if (preg_match('/^[a-z][a-z0-9_]*(\.[A-Za-z0-9_-]+){0,8}$/', $left) !== 1 || !in_array($op, [...self::OPS, 'contains'], true)) {
                    throw $bad('compare needs left, such as trigger.value or ai.text, and op: is, is_not, over, under, or contains.');
                }
                $want = $input['value'] ?? null;
                if (!is_scalar($want) || trim((string) $want) === '' || mb_strlen((string) $want) > 200 || (in_array($op, ['over', 'under'], true) && !is_numeric($want))) {
                    throw $bad('Enter what to compare it with.');
                }

                return ['kind' => 'compare', 'left' => $left, 'op' => $op, 'value' => is_bool($want) ? ($want ? 'true' : 'false') : $want];
        }
    }

    /** @param array<string, mixed> $one */
    public static function say(array $one, Known $known, bool $inside = false): string
    {
        switch ($one['kind']) {
            case 'all':
            case 'any':
                $text = implode($one['kind'] === 'all' ? ' and ' : ' or ', array_map(static fn (array $part): string => self::say($part, $known, true), $one['of']));

                return $inside && count($one['of']) > 1 ? '(' . $text . ')' : $text;
            case 'not':
                return 'it is not so that ' . self::say($one['of'][0], $known, true);
            case 'place':
                $who = match ($one['who']) {
                    'me' => 'I am ',
                    'them' => 'the other person is ',
                    default => 'the car is ',
                };
                $for = ($one['for_minutes'] ?? 0) > 0 ? ' for ' . Known::span($one['for_minutes'] * 60) : '';

                return $who . ($one['there'] ? 'at ' : 'not at ') . $known->placeName($one['place_id']) . $for;
            case 'both_home':
            case 'both_away':
                $for = ($one['for_minutes'] ?? 0) > 0 ? ' for ' . Known::span($one['for_minutes'] * 60) : '';

                return ($one['kind'] === 'both_home' ? 'we are both home' : 'we are both away') . $for;
            case 'reading':
                return $one['name'] . ' ' . self::WORDS[$one['op']] . ' ' . $one['value'] . (in_array($one['op'], ['over', 'under'], true) && $one['unit'] !== '' ? ' ' . $one['unit'] : '');
            case 'alert':
                return 'the alert ' . $known->alertName($one['alert_id']) . ($one['on'] ? ' is on' : ' is not on');
            case 'between':
                return 'it is between ' . Known::clock($one['after']) . ' and ' . Known::clock($one['before']);
            case 'days':
                return 'it is' . (Known::dayWords($one['days']) ?: ' any day');
            case 'sun':
                $rise = Known::beside((int) ($one['sunrise_offset'] ?? 0), 'sunrise');
                $set = Known::beside((int) ($one['sunset_offset'] ?? 0), 'sunset');

                return 'it is between ' . ($one['is'] === 'up' ? $rise . ' and ' . $set : $set . ' and ' . $rise);
            default:
                return $one['left'] . ' ' . self::WORDS[$one['op']] . ' "' . $one['value'] . '"';
        }
    }
}
