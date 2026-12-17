<?php

declare(strict_types=1);

namespace Dashboard\Tests\Unit;

use Dashboard\Money\TransactionReplacement;
use PHPUnit\Framework\TestCase;

final class PendingReplacementTest extends TestCase
{
    public function testAHoldIsNotTheSamePurchaseAsTheLaterCharge(): void
    {
        self::assertFalse(TransactionReplacement::amountsClose(-1.0, -42.0));
        self::assertFalse(TransactionReplacement::samePurchase(-40.0, -40.0, '2026-12-06', '2026-12-08', 'Rent', 'Cafe'));
        self::assertFalse(TransactionReplacement::samePurchase(-4.5, -4.5, '2026-12-01', '2026-12-12', 'Cafe', 'Cafe'));
        self::assertTrue(TransactionReplacement::samePurchase(-4.5, -4.75, '2026-12-06', '2026-12-08', 'Cafe', 'CAFE STORE'));
        self::assertTrue(TransactionReplacement::amountsClose(-20.0, -21.0));
        self::assertTrue(TransactionReplacement::datesWithin('2026-12-06', '2026-12-08', 5));
        self::assertFalse(TransactionReplacement::datesWithin('2026-12-01', '2026-12-12', 5));
    }
}
