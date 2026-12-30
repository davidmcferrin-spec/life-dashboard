<?php

declare(strict_types=1);

namespace Dashboard\Automation;

use Dashboard\Support\ValidationException;

/**
 * The steps of an automation or a block. Checks them when saved, spells them out, and lays them flat into a
 * program, so that a run can stop at any step and go on from there later.
 */
final class Steps
{
    public const FLOW = ['if', 'wait', 'until', 'repeat', 'stop', 'block'];

    private const DEPTH = 6;

    private const MOST = 60;

    /** A program with its blocks laid in. */
    private const MOST_OPS = 400;

    public const MAX_WAIT = 604_800;

    public const MAX_REPEAT = 50;

    /** @return list<array<string, mixed>> */
    public static function clean(mixed $input, Known $known, ?int $block = null): array
    {
        $count = 0;
        $steps = self::many($input, $known, 0, $count);
        // Laying it out finds a block that uses itself, and a program that is too long.
        self::program($steps, $known, $block);

        return $steps;
    }

    /** @return list<array<string, mixed>> */
    private static function many(mixed $input, Known $known, int $depth, int &$count): array
    {
        $bad = static fn (string $text): ValidationException => ValidationException::withFields(['steps' => $text]);
        if (!is_array($input) || !array_is_list($input) || $input === []) {
            throw $bad('Add at least one step.');
        }
        if ($depth > self::DEPTH) {
            throw $bad('Steps can be ' . self::DEPTH . ' deep. A block can hold the rest.');
        }
        $out = [];
        foreach ($input as $one) {
            if (++$count > self::MOST) {
                throw $bad('An automation can have ' . self::MOST . ' steps. A block can hold more.');
            }
            $do = is_array($one) ? ($one['do'] ?? '') : '';
            if (!is_array($one) || !is_string($do)) {
                throw $bad('Each step needs do.');
            }
            $out[] = in_array($do, self::FLOW, true) ? self::flow($one, $known, $depth, $count) : Actions::clean($one, $known);
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $one
     * @return array<string, mixed>
     */
    private static function flow(array $one, Known $known, int $depth, int &$count): array
    {
        $bad = static fn (string $text): ValidationException => ValidationException::withFields(['steps' => $text]);
        $whole = static function (mixed $value, int $max, string $text) use ($bad): int {
            $value = filter_var($value, FILTER_VALIDATE_INT);

            return $value === false || $value < 1 || $value > $max ? throw $bad($text) : $value;
        };
        $do = $one['do'];
        if ($do === 'stop') {
            return ['do' => 'stop'];
        }
        if ($do === 'wait') {
            return ['do' => 'wait', 'seconds' => $whole($one['seconds'] ?? null, self::MAX_WAIT, 'Wait 1 second to 7 days, in seconds.')];
        }
        if ($do === 'until') {
            return [
                'do' => 'until', 'when' => Conditions::clean($one['when'] ?? null, $known, 'steps'),
                'seconds' => $whole($one['seconds'] ?? 3600, self::MAX_WAIT, 'seconds is the longest to wait: 1 second to 7 days.'), 'then' => ($one['then'] ?? 'stop') === 'go_on' ? 'go_on' : 'stop',
            ];
        }
        if ($do === 'repeat') {
            $times = $whole($one['times'] ?? (isset($one['when']) ? self::MAX_REPEAT : null), self::MAX_REPEAT, 'Repeat 1 to ' . self::MAX_REPEAT . ' times.');

            return ['do' => 'repeat', 'times' => $times] + (isset($one['when']) ? ['when' => Conditions::clean($one['when'], $known, 'steps')] : [])
                + ['steps' => self::many($one['steps'] ?? null, $known, $depth + 1, $count)];
        }
        if ($do === 'block') {
            $id = filter_var($one['block_id'] ?? null, FILTER_VALIDATE_INT);
            if ($id === false || $known->block($id) === null) {
                throw $bad('Pick one of the saved blocks.');
            }
            $with = $one['with'] ?? [];
            $with = $with instanceof \stdClass ? (array) $with : $with;
            if (!is_array($with) || count($with) > 10) {
                throw $bad('with can hold up to 10 values.');
            }
            foreach ($with as $key => $value) {
                if (preg_match('/^[a-z][a-z0-9_]{0,30}$/', (string) $key) !== 1 || !is_scalar($value) || mb_strlen((string) $value) > 500) {
                    throw $bad('A value for a block has a short name in small letters, and up to 500 characters.');
                }
            }
            Actions::values($with, $known);

            return ['do' => 'block', 'block_id' => $id] + ($with === [] ? [] : ['with' => $with]);
        }
        $cases = $one['cases'] ?? null;
        if (!is_array($cases) || !array_is_list($cases) || $cases === [] || count($cases) > 10) {
            throw $bad('An if needs cases with 1 to 10 of {when, steps}.');
        }
        $out = ['do' => 'if', 'cases' => []];
        foreach ($cases as $case) {
            $out['cases'][] = ['when' => Conditions::clean(is_array($case) ? $case['when'] ?? null : null, $known, 'steps'), 'steps' => self::many(is_array($case) ? $case['steps'] ?? null : null, $known, $depth + 1, $count)];
        }
        if (($one['else'] ?? []) !== []) {
            $out['else'] = self::many($one['else'], $known, $depth + 1, $count);
        }

        return $out;
    }

    /**
     * op is act, test (go to `to` when it is not so), jump, wait, until, loop, with, endwith, or stop.
     *
     * @param list<array<string, mixed>> $steps
     * @return list<array<string, mixed>>
     */
    public static function program(array $steps, Known $known, ?int $block = null): array
    {
        $ops = [];
        self::lay($steps, $known, $block === null ? [] : [$block], $ops);

        return $ops;
    }

    /**
     * Whether any step would ask the person first, blocks included. One whose block is gone is not known, so it does.
     *
     * @param list<array<string, mixed>> $steps
     */
    public static function ask(array $steps, Known $known): bool
    {
        try {
            $program = self::program($steps, $known);
        } catch (ValidationException) {
            return true;
        }
        foreach ($program as $op) {
            if ($op['op'] === 'act' && Actions::asks($op['step'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<array<string, mixed>> $steps
     * @param list<int> $inside the blocks these steps are in
     * @param list<array<string, mixed>> $ops
     */
    private static function lay(array $steps, Known $known, array $inside, array &$ops): void
    {
        foreach ($steps as $step) {
            if (count($ops) > self::MOST_OPS) {
                throw ValidationException::withFields(['steps' => 'With its blocks, this is too long.']);
            }
            switch ($step['do']) {
                case 'if':
                    $ends = [];
                    foreach ($step['cases'] as $case) {
                        $test = count($ops);
                        $ops[] = ['op' => 'test', 'when' => $case['when'], 'to' => 0];
                        self::lay($case['steps'], $known, $inside, $ops);
                        $ends[] = count($ops);
                        $ops[] = ['op' => 'jump', 'to' => 0];
                        $ops[$test]['to'] = count($ops);
                    }
                    self::lay($step['else'] ?? [], $known, $inside, $ops);
                    foreach ($ends as $at) {
                        $ops[$at]['to'] = count($ops);
                    }
                    break;
                case 'repeat':
                    $loop = count($ops);
                    $ops[] = ['op' => 'loop', 'times' => $step['times'], 'to' => 0] + (isset($step['when']) ? ['when' => $step['when']] : []);
                    self::lay($step['steps'], $known, $inside, $ops);
                    $ops[] = ['op' => 'jump', 'to' => $loop];
                    $ops[$loop]['to'] = count($ops);
                    break;
                case 'block':
                    $id = (int) $step['block_id'];
                    $found = $known->block($id);
                    if ($found === null) {
                        throw ValidationException::withFields(['steps' => 'It uses a block that was deleted.']);
                    }
                    if (in_array($id, $inside, true)) {
                        throw ValidationException::withFields(['steps' => 'The block "' . $found['name'] . '" would use itself.']);
                    }
                    $ops[] = ['op' => 'with', 'set' => $step['with'] ?? []];
                    self::lay($found['steps'], $known, [...$inside, $id], $ops);
                    $ops[] = ['op' => 'endwith'];
                    break;
                case 'wait':
                    $ops[] = ['op' => 'wait', 'seconds' => $step['seconds']];
                    break;
                case 'until':
                    $ops[] = ['op' => 'until', 'when' => $step['when'], 'seconds' => $step['seconds'], 'then' => $step['then']];
                    break;
                case 'stop':
                    $ops[] = ['op' => 'stop'];
                    break;
                default:
                    $ops[] = ['op' => 'act', 'step' => $step];
            }
        }
    }

    /**
     * What its actions need, blocks included.
     *
     * @param list<array<string, mixed>> $steps
     */
    public static function allowed(array $steps, Known $known): void
    {
        foreach (self::program($steps, $known) as $op) {
            if ($op['op'] === 'act') {
                Actions::allowed($op['step'], $known);
            }
        }
    }

    /**
     * @param list<array<string, mixed>> $steps
     * @return list<string>
     */
    public static function say(array $steps, Known $known): array
    {
        return array_map(static function (array $step) use ($known): string {
            $inner = static fn (array $steps): string => implode(', then ', self::say($steps, $known));
            switch ($step['do']) {
                case 'if':
                    $text = [];
                    foreach ($step['cases'] as $case) {
                        $text[] = 'if ' . Conditions::say($case['when'], $known) . ': ' . $inner($case['steps']);
                    }

                    return '(' . implode('; or else ', $text) . (isset($step['else']) ? '; otherwise: ' . $inner($step['else']) : '') . ')';
                case 'wait':
                    return 'wait ' . Known::span($step['seconds']);
                case 'until':
                    return 'wait until ' . Conditions::say($step['when'], $known) . ', for up to ' . Known::span($step['seconds']) . ($step['then'] === 'stop' ? ', or else stop' : '');
                case 'repeat':
                    return 'repeat ' . (isset($step['when']) ? 'while ' . Conditions::say($step['when'], $known) . ', up to ' : '') . $step['times'] . ' times (' . $inner($step['steps']) . ')';
                case 'block':
                    return 'do the block "' . ($known->block((int) $step['block_id'])['name'] ?? 'deleted') . '"';
                case 'stop':
                    return 'stop';
                default:
                    return Actions::say($step) . (Actions::asks($step) ? ' (asks first)' : '');
            }
        }, $steps);
    }
}
