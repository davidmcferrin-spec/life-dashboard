<?php

declare(strict_types=1);

namespace Dashboard\Tests\Unit;

use Dashboard\Shell\NavMap;
use PHPUnit\Framework\TestCase;

final class DashboardNavTest extends TestCase
{
    public function testSidebarMapsRealRoutes(): void
    {
        $html = (string) file_get_contents(VIEWS_DIR . '/partials/glass-shell-open.php');
        foreach (['Home', 'Pinned', 'Todos', 'Money', 'Vault', 'Spaces', 'Settings'] as $needle) {
            self::assertStringContainsString($needle, $html);
        }
        self::assertStringContainsString('id="glass-ask"', $html);
        self::assertStringContainsString('id="live-clock"', $html);
        self::assertStringContainsString('id="app-notify-btn"', $html);
        self::assertStringNotContainsString('id="brain-show-map"', $html);
        self::assertStringContainsString('href="/logout"', $html);
        $labels = array_column(NavMap::pages(true), 'label');
        foreach (['Music', 'Investing', 'Stocks', 'Pantry', 'Meal prep', 'Brain', 'Clipboard', 'CloudPad', 'Clock', 'Shopping', 'Flights', 'Feeds', 'Release notes'] as $label) {
            self::assertContains($label, $labels);
        }
        $retired = (string) file_get_contents(VIEWS_DIR . '/partials/app-shell-open.php');
        self::assertStringContainsString('glass-shell-open.php', $retired);
        self::assertStringNotContainsString('Pro workspace', $retired);
        self::assertStringNotContainsString('Alex Sterling', $retired);

        $gear = (string) file_get_contents(ROOT_DIR . '/public/assets/vendor/lucide/settings.svg');
        self::assertStringContainsString('class="lucide lucide-settings"', $gear);
        self::assertStringContainsString('lucide-static v1.61.0 - ISC', $gear);
    }

    public function testPhoneDrawerDoesNotStretchTheHeader(): void
    {
        $css = (string) file_get_contents(ROOT_DIR . '/public/assets/css/glass.css');
        self::assertStringContainsString('.g-tabbar', $css);
        self::assertMatchesRegularExpression('/@media \(max-width: 900px\)/', $css);

        foreach ([
            'dashboard.php',
            'pantry.php',
            'news.php',
            'reddit.php',
            'todos.php',
            'brain.php',
            'brain-graph.php',
            'clock.php',
            'digest.php',
            'spotify.php',
            'cloudpad/canvas.php',
        ] as $view) {
            $html = (string) file_get_contents(VIEWS_DIR . '/' . $view);
            self::assertTrue(
                str_contains($html, 'app-shell-open.php') || str_contains($html, 'glass-shell-open.php'),
                $view
            );
            self::assertTrue(
                str_contains($html, 'app-shell-close.php') || str_contains($html, 'glass-shell-close.php'),
                $view
            );
            self::assertStringContainsString('glass-shell', $html);
        }

        $settingsTop = (string) file_get_contents(VIEWS_DIR . '/settings/_shell-top.php');
        $settingsBottom = (string) file_get_contents(VIEWS_DIR . '/settings/_shell-bottom.php');
        self::assertStringContainsString('glass-shell', $settingsTop);
        self::assertStringContainsString('app-shell-close.php', $settingsBottom);
        self::assertStringContainsString('settings-footer', $settingsBottom);
        self::assertStringContainsString('Saved automatically', $settingsBottom);
        self::assertStringContainsString('Unsaved changes', $settingsBottom);

        $flights = (string) file_get_contents(VIEWS_DIR . '/flights.php');
        self::assertStringNotContainsString('FLIGHT_PROVIDER', $flights);
        self::assertStringContainsString('flight-add-modal', $flights);

        $index = (string) file_get_contents(ROOT_DIR . '/public/index.php');
        foreach ([
            "get('/api/notifications'",
            "post('/api/notifications'",
            "post('/api/notifications/read'",
            "post('/api/notifications/{id}/read'",
            'new NotificationsHandler($db)',
        ] as $route) {
            self::assertStringContainsString($route, $index);
        }
    }

    public function testHomeKeepsTheWidgetBoardUnderTheBriefing(): void
    {
        $html = (string) file_get_contents(VIEWS_DIR . '/dashboard.php');
        self::assertStringContainsString('id="home-briefing"', (string) file_get_contents(VIEWS_DIR . '/partials/home-briefing.php'));
        self::assertStringContainsString('home-briefing.php', $html);
        self::assertStringContainsString('id="ld-grid"', $html);
        self::assertStringContainsString('aria-label="Dashboard widgets"', $html);
        self::assertDoesNotMatchRegularExpression('/href="\/systems"/', $html);
    }

    public function testSearchStaysAvailableOnTheDashboard(): void
    {
        $html = (string) file_get_contents(VIEWS_DIR . '/dashboard.php');
        self::assertStringContainsString('id="search-form"', $html);
        self::assertStringContainsString('id="ld-grid"', $html);
        $js = (string) file_get_contents(ROOT_DIR . '/public/assets/js/lifedash-grid.js');
        self::assertStringContainsString('function fillWidth', $js);
        self::assertStringContainsString('editBtn.disabled = phone', $js);
    }
}
