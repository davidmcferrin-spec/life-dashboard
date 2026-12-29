<?php

declare(strict_types=1);

namespace Dashboard\Tests\Unit;

use Dashboard\Alerts\AlertReadings;
use Dashboard\Alerts\AlertState;
use PHPUnit\Framework\TestCase;

final class AlertStateTest extends TestCase
{
    private const START = 1_800_000_000;

    public function testItFiresOnceAfterTheWaitAndClearsAfterTwoGoodChecks(): void
    {
        $rule = $this->rule(['for_minutes' => 10]);
        self::assertSame(['', '', 'fire', '', '', 'clear', ''], $this->walk($rule, [31.0, 31.0, 31.0, 32.0, 29.0, 29.0, 29.0]));
    }

    public function testAReadingThatSitsOnTheLimitDoesNotFlap(): void
    {
        self::assertSame(['fire', '', '', '', ''], $this->walk($this->rule(), [31.0, 29.0, 31.0, 29.0, 31.0]));
        // A dip starts the wait over.
        self::assertSame(['', '', '', '', 'fire'], $this->walk($this->rule(['for_minutes' => 10]), [31.0, 29.0, 31.0, 31.0, 31.0]));
    }

    public function testItRepeatsWhileItLasts(): void
    {
        $rule = $this->rule(['repeat_minutes' => 15]);
        self::assertSame(['fire', '', '', 'again', '', '', 'again'], $this->walk($rule, array_fill(0, 7, 31.0)));
    }

    public function testNoReadingIsNeverNormalAndIsToldOnce(): void
    {
        $events = $this->walk($this->rule(), array_fill(0, 10, null));
        self::assertSame(['blind'], array_values(array_filter($events)));
        self::assertSame('blind', $events[6]);
        // An alert that was on stays on while its source is away.
        self::assertSame(['fire', '', '', ''], $this->walk($this->rule(), [31.0, null, null, 31.0]));
    }

    public function testSilentFiresOnNoAnswer(): void
    {
        $rule = $this->rule(['test' => 'silent', 'for_minutes' => 5]);
        self::assertSame(['', '', 'fire', '', 'clear'], $this->walk($rule, [20.0, null, null, 20.0, 20.0]));
    }

    public function testStatesAndUnits(): void
    {
        $off = $this->rule(['test' => 'is', 'want' => 'Off']);
        self::assertSame('fire', AlertState::next($off, ['value' => null, 'text' => 'Off', 'unit' => ''], self::START)['event']);
        self::assertSame('', AlertState::next($off, ['value' => null, 'text' => 'On', 'unit' => ''], self::START)['event']);
        $warm = $this->rule(['threshold' => 86.0, 'unit' => '°F']);
        self::assertSame('', AlertState::next($warm, ['value' => 30.0, 'text' => null, 'unit' => '°C'], self::START)['event']);
        self::assertSame('fire', AlertState::next($warm, ['value' => 30.1, 'text' => null, 'unit' => '°C'], self::START)['event']);
        self::assertSame('31.5 °C', AlertState::amount(31.46, '°C'));
        self::assertSame('1,250 W', AlertState::amount(1250.2, 'W'));
        self::assertSame('80%', AlertState::amount(80.0, '%'));
    }

    public function testAKeyKeepsBarsInsideTheSubject(): void
    {
        self::assertSame(['wake', 'pdu:1:3', 'state'], AlertReadings::parts('wake|pdu:1:3|state'));
        self::assertSame(['host', '', 'cpu.util'], AlertReadings::parts('host||cpu.util'));
        self::assertSame(['host', 'a|b', 'disk'], AlertReadings::parts('host|a|b|disk'));
        self::assertSame(['', '', ''], AlertReadings::parts('nonsense'));
    }

    /**
     * One check every 5 minutes.
     *
     * @param array<string, mixed> $rule
     * @param list<?float> $values
     * @return list<string>
     */
    private function walk(array $rule, array $values): array
    {
        $events = [];
        foreach ($values as $i => $value) {
            $next = AlertState::next($rule, $value === null ? null : ['value' => $value, 'text' => null, 'unit' => '°C'], self::START + $i * 300);
            $events[] = $next['event'];
            unset($next['event']);
            $rule = array_merge($rule, $next);
        }

        return $events;
    }

    /**
     * @param array<string, mixed> $change
     * @return array<string, mixed>
     */
    private function rule(array $change = []): array
    {
        return $change + [
            'test' => 'above', 'threshold' => 30.0, 'want' => null, 'unit' => '°C', 'for_minutes' => 0, 'repeat_minutes' => 0,
            'state' => 'new', 'since' => null, 'ok_checks' => 0, 'blind_since' => null, 'blind_told' => false, 'notified_at' => null,
        ];
    }
}
