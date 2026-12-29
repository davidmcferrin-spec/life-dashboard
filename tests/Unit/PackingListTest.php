<?php

declare(strict_types=1);

namespace Dashboard\Tests\Unit;

use Dashboard\Trips\PackingList;
use PHPUnit\Framework\TestCase;

final class PackingListTest extends TestCase
{
    private const PAGE = "# Overview\n\n- [ ] Not packing\n\n# Packing\n\n- [ ] Charger\n- [x] Badge\n\n# To-dos\n\n- [ ] Call hotel\n";

    public function testReadsOnlyThePackingSection(): void
    {
        self::assertSame(
            [['Charger', false], ['Badge', true]],
            array_map(static fn (array $row): array => [$row['text'], $row['done']], PackingList::read(self::PAGE))
        );
        self::assertSame([], PackingList::read("# Overview\n\n- [ ] Milk\n"));
    }

    public function testChecksOneItemAndLeavesTheRest(): void
    {
        $line = PackingList::read(self::PAGE)[0]['line'];
        $next = PackingList::mark(self::PAGE, $line, 'Charger', true);
        self::assertSame(str_replace('- [ ] Charger', '- [x] Charger', self::PAGE), $next);
    }

    public function testRefusesALineThatMoved(): void
    {
        $line = PackingList::read(self::PAGE)[0]['line'];
        self::assertNull(PackingList::mark(self::PAGE, $line, 'Laptop', true));
        self::assertNull(PackingList::mark(self::PAGE, 2, 'Not packing', true));
        self::assertNull(PackingList::mark(self::PAGE, 999, 'Charger', true));
    }

    public function testFindsAnItemByItsTextWhenOnlyOneHasIt(): void
    {
        self::assertSame(PackingList::read(self::PAGE)[1], PackingList::find(self::PAGE, ' badge '));
        self::assertNull(PackingList::find(self::PAGE, 'Not packing'));
        self::assertNull(PackingList::find(PackingList::add(self::PAGE, ['Charger']), 'Charger'));
    }

    public function testAddsAfterTheLastItemAndMakesTheSection(): void
    {
        self::assertSame(['Charger', 'Badge', 'Boots'], array_column(PackingList::read(PackingList::add(self::PAGE, [' Boots ', ''])), 'text'));
        $empty = PackingList::add("# Packing\n\n# To-dos\n", ['Socks']);
        self::assertSame(['Socks'], array_column(PackingList::read($empty), 'text'));
        self::assertStringContainsString("# To-dos", $empty);
        self::assertSame(['Socks'], array_column(PackingList::read(PackingList::add('Just notes', ['Socks'])), 'text'));
        self::assertSame(self::PAGE, PackingList::add(self::PAGE, ['', '  ']));
    }
}
