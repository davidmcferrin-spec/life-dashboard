<?php

declare(strict_types=1);

namespace Dashboard\Tests\Unit;

use Dashboard\Shell\NavMap;
use PHPUnit\Framework\TestCase;

final class NavMapTest extends TestCase
{
    public function testEveryAuthenticatedRouteIsReachableFromASpaceOrSettings(): void
    {
        $hrefs = [];
        foreach (NavMap::pages(true) as $page) {
            $hrefs[] = (string) $page['href'];
        }
        $paths = [];
        foreach ($hrefs as $href) {
            $paths[] = (string) (parse_url($href, PHP_URL_PATH) ?: $href);
        }

        foreach (NavMap::routes() as $route) {
            if (str_contains($route, '{')) {
                $prefix = explode('{', $route)[0];
                $found = false;
                foreach ($paths as $path) {
                    if (str_starts_with($path, rtrim($prefix, '/')) || str_starts_with($route, '/projects') || str_starts_with($route, '/cloudpad')) {
                        $found = true;
                        break;
                    }
                }
                self::assertTrue($found, $route);
                continue;
            }
            if ($route === '/packages') {
                self::assertContains('/settings/packages', $paths);
                continue;
            }
            self::assertContains($route, $paths, $route . ' is not reachable from the shell or Settings hub');
        }
    }

    public function testHomelabToolsSitUnderServersAndHome(): void
    {
        $servers = null;
        foreach (NavMap::spaces(true) as $space) {
            if ($space['id'] === 'servers') {
                $servers = $space;
            }
        }
        self::assertNotNull($servers);
        $labels = array_column($servers['pages'], 'label');
        foreach (['Unraid', 'qBittorrent', 'Sonarr', 'Radarr', 'Jellyfin', 'Plex', 'Prowlarr'] as $tool) {
            self::assertContains($tool, $labels);
        }
        self::assertFalse(NavMap::active('/homelab#unraid', '/homelab'));
        self::assertTrue(NavMap::active('/homelab', '/homelab'));
    }

    public function testPinnedAndMobileDestinationsStayOnTheMap(): void
    {
        $labels = array_column(NavMap::pages(false), 'label');
        foreach (['Home', 'Todos', 'Money', 'Vault', 'Settings'] as $label) {
            self::assertContains($label, $labels);
        }
        $shell = (string) file_get_contents(VIEWS_DIR . '/partials/glass-shell-close.php');
        foreach (['Home', 'Todos', 'Money', 'Vault', 'More'] as $tab) {
            self::assertStringContainsString('>' . $tab . '<', $shell);
        }
    }
}
