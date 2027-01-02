<?php

declare(strict_types=1);

namespace Dashboard\Tests\Unit;

use Dashboard\Pantry\WalmartOrder;
use Dashboard\Support\ValidationException;
use PHPUnit\Framework\TestCase;

final class WalmartOrderTest extends TestCase
{
    public function testJsonKeepsSubstitutionsAndTheOrderNumber(): void
    {
        $parsed = WalmartOrder::fromBody([
            'json' => [
                'orderId' => '2000123-456789',
                'orderDate' => '2026-12-30',
                'items' => [
                    ['name' => 'Great Value Milk', 'quantity' => 2, 'price' => 3.48],
                    [
                        'name' => 'Oat Milk',
                        'quantity' => 1,
                        'price' => 4.12,
                        'substitution' => ['original' => 'Whole Milk', 'approved' => false],
                    ],
                ],
            ],
        ]);
        self::assertNotNull($parsed);
        self::assertSame('Walmart', $parsed['store']);
        self::assertSame('2000123-456789', $parsed['order_ref']);
        self::assertSame('2026-12-30', $parsed['purchased_at']);
        self::assertCount(2, $parsed['items']);
        self::assertTrue($parsed['items'][1]['substituted']);
        self::assertSame('Whole Milk', $parsed['items'][1]['original_name']);
        self::assertFalse($parsed['items'][1]['approved']);
    }

    public function testCsvAndPastedTextReadLines(): void
    {
        $csv = WalmartOrder::fromBody([
            'csv' => "order_number,item,qty,price,substituted_from,approved\n555,Bread,1,2.50,,\n555,Almond Milk,1,3.10,Whole Milk,yes\n",
        ]);
        self::assertSame('555', $csv['order_ref']);
        self::assertSame('Almond Milk', $csv['items'][1]['name']);
        self::assertTrue($csv['items'][1]['substituted']);

        $text = WalmartOrder::fromBody([
            'text' => "Order #9876543210\n2026-12-28\n2 x Bananas $1.20\nSubstitution: Whole Milk -> Oat Milk declined\n",
        ]);
        self::assertSame('9876543210', $text['order_ref']);
        self::assertSame('Bananas', $text['items'][0]['name']);
        self::assertEquals(2.0, $text['items'][0]['quantity']);
        self::assertSame('Whole Milk', $text['items'][1]['original_name']);
        self::assertSame('Oat Milk', $text['items'][1]['name']);
        self::assertFalse($text['items'][1]['approved']);
    }

    public function testOmittedApprovalStaysUnknownAndSaltWordingStays(): void
    {
        $json = WalmartOrder::fromBody([
            'json' => [
                'orderId' => '2000999',
                'items' => [
                    [
                        'name' => 'Salted Butter',
                        'quantity' => 1,
                        'substitution' => ['original' => 'Unsalted Butter'],
                    ],
                ],
            ],
        ]);
        self::assertSame('Salted Butter', $json['items'][0]['name']);
        self::assertNull($json['items'][0]['approved']);

        $text = WalmartOrder::fromBody([
            'text' => "Order #55555\nSubstitution: Unsalted Butter -> Salted Butter declined\n",
        ]);
        self::assertSame('Salted Butter', $text['items'][0]['name']);
        self::assertSame('Unsalted Butter', $text['items'][0]['original_name']);
        self::assertFalse($text['items'][0]['approved']);
    }

    public function testAReceiptWithWrappedSubstitutionsKeepsApprovalAndSaltWords(): void
    {
        $text = WalmartOrder::fromBody([
            'text' => "Walmart order #2000142-88351706\nDelivered Dec 30, 2026\n"
                . "Dry Roasted Peanuts, Unsalted  1  \$4.98\n"
                . "  sub: Planters Dry Roasted\n"
                . "  Peanuts, Lightly Salted (approved)\n"
                . "Dave's Killer Bread 21 Grains  1  \$5.96\n"
                . "  sub: Nature's Own Honey\n"
                . "  Wheat 20 oz (declined)\n",
        ]);
        self::assertSame('2000142-88351706', $text['order_ref']);
        self::assertSame('2026-12-30', $text['purchased_at']);
        self::assertCount(2, $text['items']);
        self::assertSame('Planters Dry Roasted Peanuts, Lightly Salted', $text['items'][0]['name']);
        self::assertTrue($text['items'][0]['approved']);
        self::assertTrue(\Dashboard\Pantry\OrderSalt::differs($text['items'][0]['original_name'], $text['items'][0]['name']));
        self::assertFalse($text['items'][1]['approved']);
        self::assertFalse(\Dashboard\Pantry\OrderSalt::differs('Late July Sea Salt Tortilla Chips', 'Siete Grain Free Tortilla Chips 5 oz'));

        $inline = WalmartOrder::fromBody([
            'text' => "Order #2000142\nDry Roasted Peanuts, Unsalted 1 \$4.98\nsubstituted with Planters Dry Roasted Peanuts, Lightly Salted Approved\n",
        ]);
        self::assertCount(1, $inline['items']);
        self::assertSame('Planters Dry Roasted Peanuts, Lightly Salted', $inline['items'][0]['name']);
        self::assertSame('Dry Roasted Peanuts, Unsalted', $inline['items'][0]['original_name']);
        self::assertTrue($inline['items'][0]['approved']);
    }

    public function testAnOversizedImportIsRefusedBeforeParsing(): void
    {
        $this->expectException(ValidationException::class);
        WalmartOrder::fromBody(['text' => str_repeat('a', WalmartOrder::MAX_BYTES + 1)]);
    }

    public function testAMissingOrderNumberIsRefused(): void
    {
        $this->expectException(ValidationException::class);
        WalmartOrder::fromBody(['text' => "2 x Milk\n"]);
    }
}
