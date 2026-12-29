<?php

declare(strict_types=1);

namespace Dashboard\Tests\Unit;

use Dashboard\Shell\NavMap;
use PHPUnit\Framework\TestCase;

final class FinanceNavTest extends TestCase
{
    public function testMoneyInvestingAndStocksAreTopLevelNavItems(): void
    {
        $hrefs = array_column(NavMap::pages(false), 'href');
        self::assertContains('/money', $hrefs);
        self::assertContains('/investing', $hrefs);
        self::assertContains('/stocks', $hrefs);
        $pinned = (string) file_get_contents(VIEWS_DIR . '/partials/glass-shell-open.php');
        self::assertStringContainsString('href="/money"', $pinned);
    }

    public function testOlderSettingsUrlsRedirectToTheNewPages(): void
    {
        $routes = (string) file_get_contents(ROOT_DIR . '/public/index.php');
        self::assertStringContainsString("redirect('/money')", $routes);
        self::assertStringContainsString("redirect('/investing')", $routes);
        self::assertStringContainsString("redirect('/stocks')", $routes);
        self::assertFileDoesNotExist(VIEWS_DIR . '/settings/money.php');
        self::assertFileDoesNotExist(VIEWS_DIR . '/settings/investing.php');
        self::assertFileDoesNotExist(VIEWS_DIR . '/settings/stocks.php');
    }

    public function testCreatorLabelAssetVersionAndFunnelIconStayExact(): void
    {
        $money = (string) file_get_contents(ROOT_DIR . '/public/assets/js/settings-money.js');
        self::assertStringContainsString('Creator subscription', $money);

        $head = (string) file_get_contents(VIEWS_DIR . '/partials/head.php');
        self::assertStringContainsString('AssetStamp::current()', $head);
        self::assertStringNotContainsString("\$assetVer = '20261023bs';", $head);

        $funnel = (string) file_get_contents(ROOT_DIR . '/public/assets/vendor/lucide/funnel.svg');
        self::assertStringContainsString('lucide-static v1.61.0 - ISC', $funnel);
        self::assertStringContainsString('class="lucide lucide-funnel"', $funnel);
    }
}
