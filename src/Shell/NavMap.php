<?php

declare(strict_types=1);

namespace Dashboard\Shell;

use Dashboard\Homelab\Catalog;
use Dashboard\Settings\SettingsHub;

/**
 * Grouped IA for the glass shell, command palette, and settings hub.
 * Every authenticated page route is listed here so a Space can reach it.
 */
final class NavMap
{
    /**
     * @return list<array{id: string, label: string, icon: string, href: string, pages: list<array{label: string, href: string, icon: string, admin?: bool}>}>
     */
    public static function spaces(bool $admin = false): array
    {
        $spaces = [
            [
                'id' => 'today',
                'label' => 'Today',
                'icon' => 'calendar-days',
                'href' => '/brief',
                'pages' => [
                    ['label' => 'Morning brief', 'href' => '/brief', 'icon' => 'sun'],
                    ['label' => 'Calendar', 'href' => '/calendar', 'icon' => 'calendar-days'],
                    ['label' => 'Todos', 'href' => '/todos', 'icon' => 'list-checks'],
                    ['label' => 'Projects', 'href' => '/projects', 'icon' => 'folder'],
                    ['label' => 'Handoffs', 'href' => '/handoffs', 'icon' => 'inbox'],
                    ['label' => 'Calls', 'href' => '/calls', 'icon' => 'phone'],
                    ['label' => 'Clock', 'href' => '/clock', 'icon' => 'clock-3'],
                ],
            ],
            [
                'id' => 'finance',
                'label' => 'Finance',
                'icon' => 'wallet',
                'href' => '/money',
                'pages' => [
                    ['label' => 'Money', 'href' => '/money', 'icon' => 'wallet'],
                    ['label' => 'Investing', 'href' => '/investing', 'icon' => 'trending-up'],
                ],
            ],
            [
                'id' => 'knowledge',
                'label' => 'Knowledge',
                'icon' => 'brain',
                'href' => '/brain',
                'pages' => [
                    ['label' => 'Vault', 'href' => '/brain', 'icon' => 'vault'],
                    ['label' => 'Brain', 'href' => '/brain/graph', 'icon' => 'brain'],
                    ['label' => 'Links', 'href' => '/graph', 'icon' => 'link'],
                    ['label' => 'Documents', 'href' => '/documents', 'icon' => 'file-text'],
                    ['label' => 'Clipboard', 'href' => '/clipboards', 'icon' => 'clipboard-list'],
                    ['label' => 'CloudPad', 'href' => '/cloudpad', 'icon' => 'cloud'],
                    ['label' => 'News', 'href' => '/news', 'icon' => 'newspaper'],
                ],
            ],
            [
                'id' => 'health',
                'label' => 'Health',
                'icon' => 'heart-pulse',
                'href' => '/health',
                'pages' => [
                    ['label' => 'Health', 'href' => '/health', 'icon' => 'heart-pulse'],
                    ['label' => 'Food log', 'href' => '/health/meals', 'icon' => 'utensils'],
                    ['label' => 'Bathroom', 'href' => '/health/bathroom', 'icon' => 'clipboard-list'],
                    ['label' => 'Workout duplicates', 'href' => '/health/duplicates', 'icon' => 'git-compare', 'admin' => true],
                    ['label' => 'Hidden workouts', 'href' => '/health/hidden', 'icon' => 'eye-off', 'admin' => true],
                    ['label' => 'Fitness', 'href' => '/fitness', 'icon' => 'activity'],
                ],
            ],
            [
                'id' => 'kitchen',
                'label' => 'Kitchen',
                'icon' => 'chef-hat',
                'href' => '/pantry',
                'pages' => [
                    ['label' => 'Shopping', 'href' => '/shopping', 'icon' => 'shopping-cart'],
                    ['label' => 'Pantry', 'href' => '/pantry', 'icon' => 'shopping-basket'],
                    ['label' => 'Meal prep', 'href' => '/pantry?view=meals', 'icon' => 'cooking-pot'],
                ],
            ],
            [
                'id' => 'travel',
                'label' => 'Travel',
                'icon' => 'plane',
                'href' => '/trips',
                'pages' => [
                    ['label' => 'Trips', 'href' => '/trips', 'icon' => 'map-pin'],
                    ['label' => 'Trip duplicates', 'href' => '/trips/duplicates', 'icon' => 'git-compare'],
                    ['label' => 'Flights', 'href' => '/flights', 'icon' => 'plane'],
                    ['label' => 'Packages', 'href' => '/packages', 'icon' => 'package'],
                ],
            ],
            [
                'id' => 'media',
                'label' => 'Media',
                'icon' => 'music',
                'href' => '/spotify',
                'pages' => [
                    ['label' => 'Music', 'href' => '/spotify', 'icon' => 'music'],
                    ['label' => 'Videos', 'href' => '/videos', 'icon' => 'play'],
                ],
            ],
            [
                'id' => 'servers',
                'label' => 'Servers and home',
                'icon' => 'server',
                'href' => '/homelab',
                'pages' => [
                    ['label' => 'Homelab', 'href' => '/homelab', 'icon' => 'monitor'],
                    ['label' => 'House', 'href' => '/house', 'icon' => 'house', 'admin' => true],
                    ['label' => 'Wake', 'href' => '/wake', 'icon' => 'zap'],
                    ['label' => 'Alerts', 'href' => '/alerts', 'icon' => 'bell'],
                    ['label' => 'Automations', 'href' => '/automations', 'icon' => 'workflow'],
                    ['label' => 'Agents', 'href' => '/agents', 'icon' => 'bot', 'admin' => true],
                    ['label' => 'Hermes', 'href' => '/hermes', 'icon' => 'message-square', 'admin' => true],
                    ['label' => 'Repos', 'href' => '/repos', 'icon' => 'git-compare', 'admin' => true],
                ],
            ],
        ];

        if ($admin) {
            return $spaces;
        }

        foreach ($spaces as &$space) {
            $space['pages'] = array_values(array_filter(
                $space['pages'],
                static fn (array $page): bool => empty($page['admin'])
            ));
        }
        unset($space);

        return $spaces;
    }

    /**
     * Pages that are a tab on another page. They keep their address and the palette
     * finds them, but the sidebar only lists the page that carries the tabs.
     *
     * @param list<string>|null $homelabIds apps turned on for this person; null lists every app
     * @return array<string, list<array{label: string, href: string, group: string, tab?: string}>>
     */
    public static function tabs(?array $homelabIds = null): array
    {
        $homelab = [];
        foreach ($homelabIds ?? Catalog::ids() as $id) {
            $homelab[] = ['label' => Catalog::label($id), 'href' => '/homelab#' . $id, 'group' => 'Servers and home'];
        }

        return [
            '/investing' => [
                ['label' => 'Investing', 'href' => '/investing', 'group' => 'Finance', 'tab' => 'Portfolio'],
                ['label' => 'Stocks', 'href' => '/stocks', 'group' => 'Finance'],
            ],
            '/news' => [
                ['label' => 'News', 'href' => '/news', 'group' => 'Knowledge', 'tab' => 'Headlines'],
                ['label' => 'Feeds', 'href' => '/feeds', 'group' => 'Knowledge'],
                ['label' => 'Reddit', 'href' => '/reddit', 'group' => 'Knowledge'],
                ['label' => 'Release notes', 'href' => '/digest', 'group' => 'Knowledge'],
            ],
            '/health' => [
                ['label' => 'Health', 'href' => '/health', 'group' => 'Health'],
                ['label' => 'Duplicates', 'href' => '/health/duplicates', 'group' => 'Health'],
                ['label' => 'Hidden workouts', 'href' => '/health/hidden', 'group' => 'Health'],
            ],
            '/trips' => [
                ['label' => 'Trips', 'href' => '/trips', 'group' => 'Travel'],
                ['label' => 'Duplicates', 'href' => '/trips/duplicates', 'group' => 'Travel'],
                ['label' => 'Travel map', 'href' => '/trips/map', 'group' => 'Travel', 'tab' => 'Map'],
            ],
            '/homelab' => $homelab,
        ];
    }

    /**
     * The page whose sidebar entry stands for this path.
     */
    public static function parent(string $path): string
    {
        foreach (self::tabs() as $owner => $tabs) {
            foreach ($tabs as $tab) {
                if ($tab['href'] === $path) {
                    return $owner;
                }
            }
        }

        return $path;
    }

    /**
     * Front-facing pages plus settings sections. Used by the palette and the reachability test.
     *
     * @param list<string>|null $homelabIds
     * @return list<array{label: string, href: string, group: string, admin?: bool}>
     */
    public static function pages(bool $admin = false, ?array $homelabIds = null): array
    {
        $pages = [
            ['label' => 'Home', 'href' => '/', 'group' => 'Home'],
            ['label' => 'Todos', 'href' => '/todos', 'group' => 'Pinned'],
            ['label' => 'Money', 'href' => '/money', 'group' => 'Pinned'],
            ['label' => 'Vault', 'href' => '/brain', 'group' => 'Pinned'],
            ['label' => 'Settings', 'href' => '/settings', 'group' => 'Settings'],
        ];
        foreach (self::spaces($admin) as $space) {
            foreach ($space['pages'] as $page) {
                $pages[] = [
                    'label' => $page['label'],
                    'href' => $page['href'],
                    'group' => $space['label'],
                    'admin' => !empty($page['admin']),
                ];
            }
        }
        foreach (self::tabs($homelabIds) as $owner => $tabs) {
            foreach ($tabs as $tab) {
                if ($tab['href'] !== $owner) {
                    $pages[] = ['label' => $tab['label'], 'href' => $tab['href'], 'group' => $tab['group']];
                }
            }
        }
        foreach (SettingsHub::sections($admin) as $section) {
            foreach ($section['rows'] as $row) {
                $pages[] = [
                    'label' => $row['label'],
                    'href' => $row['href'],
                    'group' => 'Settings',
                    'admin' => !empty($row['admin']),
                ];
            }
        }

        return $pages;
    }

    /**
     * Authenticated GET routes that must stay reachable from the shell or Settings hub.
     *
     * @return list<string>
     */
    public static function routes(): array
    {
        return [
            '/',
            '/todos',
            '/money',
            '/brain',
            '/brief',
            '/calendar',
            '/documents',
            '/projects',
            '/projects/{slug}',
            '/handoffs',
            '/clock',
            '/investing',
            '/stocks',
            '/brain/graph',
            '/graph',
            '/clipboards',
            '/cloudpad',
            '/cloudpad/canvas/{id}',
            '/feeds',
            '/news',
            '/reddit',
            '/digest',
            '/health',
            '/health/meals',
            '/health/bathroom',
            '/health/duplicates',
            '/health/hidden',
            '/fitness',
            '/shopping',
            '/pantry',
            '/trips',
            '/trips/map',
            '/trips/duplicates',
            '/flights',
            '/packages',
            '/spotify',
            '/videos',
            '/homelab',
            '/wake',
            '/alerts',
            '/automations',
            '/house',
            '/calls',
            '/agents',
            '/hermes',
            '/repos',
            '/settings',
            '/settings/appearance',
            '/settings/jarvis',
            '/settings/clock',
            '/settings/bookmarks',
            '/settings/feeds',
            '/settings/flight-provider',
            '/settings/weather',
            '/settings/pings',
            '/settings/todos',
            '/settings/tokens',
            '/settings/setup',
            '/settings/tunnel',
            '/settings/backups',
            '/settings/ollama',
            '/settings/host',
            '/settings/system',
            '/settings/cloud-storage',
            '/settings/users',
            '/settings/trackers',
            '/settings/agents',
            '/settings/grok',
            '/settings/assist',
            '/settings/pantry',
            '/settings/audit',
            '/settings/stock-sheet',
            '/settings/wake-hub',
            '/settings/homelab',
            '/settings/health',
            '/settings/home',
            '/settings/life',
            '/settings/spotify',
            '/settings/reddit',
            '/settings/account',
        ];
    }

    public static function crumb(string $path, string $query = ''): string
    {
        if ($path === '/' || $path === '') {
            return 'Home';
        }
        $full = $query !== '' ? $path . '?' . $query : $path;
        foreach (self::pages(true) as $page) {
            if ($page['href'] === $full || $page['href'] === $path) {
                return $page['label'];
            }
        }
        if (str_starts_with($path, '/projects/')) {
            return 'Projects';
        }
        if (str_starts_with($path, '/cloudpad/')) {
            return 'CloudPad';
        }
        if (str_starts_with($path, '/settings')) {
            return 'Settings';
        }

        return 'Home';
    }

    /**
     * The space a page belongs to, for the breadcrumb. Empty for Home and Settings.
     */
    public static function spaceOf(string $path): string
    {
        $owner = self::parent($path);
        foreach (self::spaces(true) as $space) {
            foreach ($space['pages'] as $page) {
                if (self::active($page['href'], $owner)) {
                    return $space['label'];
                }
            }
        }

        return '';
    }

    public static function toolId(string $path, string $query = ''): string
    {
        if ($path === '/' || $path === '') {
            return 'home';
        }
        if ($path === '/pantry' && str_contains($query, 'view=meals')) {
            return 'meals';
        }
        $map = [
            '/todos' => 'todos',
            '/money' => 'money',
            '/brain' => 'vault',
            '/health' => 'health',
            '/fitness' => 'fitness',
            '/investing' => 'investing',
            '/stocks' => 'stocks',
            '/shopping' => 'shopping',
            '/pantry' => 'pantry',
            '/trips' => 'trips',
            '/flights' => 'flights',
            '/spotify' => 'spotify',
            '/homelab' => 'homelab',
            '/wake' => 'wake',
            '/alerts' => 'alerts',
            '/automations' => 'automations',
            '/house' => 'house',
            '/calendar' => 'calendar',
            '/documents' => 'documents',
            '/clipboards' => 'clipboards',
            '/cloudpad' => 'cloudpad',
            '/feeds' => 'feeds',
            '/news' => 'feeds',
            '/reddit' => 'reddit',
            '/digest' => 'digest',
            '/clock' => 'clock',
            '/projects' => 'projects',
            '/handoffs' => 'handoffs',
            '/brief' => 'brief',
            '/calls' => 'calls',
            '/videos' => 'videos',
            '/graph' => 'vault',
            '/agents' => 'agents',
            '/hermes' => 'hermes',
            '/repos' => 'repos',
            '/packages' => 'packages',
        ];
        foreach ($map as $prefix => $tool) {
            if ($path === $prefix || str_starts_with($path, $prefix . '/')) {
                return $tool;
            }
        }
        if (str_starts_with($path, '/settings')) {
            return 'settings';
        }

        return 'home';
    }

    /**
     * Where a tool's full settings live. Empty when the tool has none, so the shell
     * shows no settings button instead of one that leads back to the same page.
     */
    public static function settingsHref(string $tool): string
    {
        return match ($tool) {
            'todos' => '/settings/todos',
            'money' => '/money?view=setup',
            'vault' => '/brain',
            'health', 'fitness' => '/settings/health',
            'stocks', 'investing' => '/settings/stock-sheet',
            'pantry', 'meals' => '/settings/pantry',
            'flights' => '/settings/flight-provider',
            'packages' => '/settings/setup',
            'spotify' => '/settings/spotify',
            'homelab' => '/settings/homelab',
            'wake', 'trips' => '/settings/wake-hub',
            'clipboards', 'cloudpad' => '/settings/cloud-storage',
            'feeds' => '/settings/feeds',
            'reddit' => '/settings/reddit',
            'digest' => '/settings/grok',
            'house' => '/settings/home',
            'clock' => '/settings/clock',
            'brief' => '/settings/jarvis',
            'agents', 'hermes', 'handoffs', 'calls' => '/settings/agents',
            'repos' => '/settings/agents#github-repos',
            'home' => '/settings/appearance',
            'projects', 'videos', 'shopping', 'alerts', 'calendar', 'documents', 'automations' => '',
            default => '/settings',
        };
    }

    public static function active(string $href, string $path, string $query = ''): bool
    {
        $parts = parse_url($href);
        $hrefPath = is_array($parts) ? (string) ($parts['path'] ?? '/') : $href;
        $hrefQuery = is_array($parts) ? (string) ($parts['query'] ?? '') : '';
        $hrefHash = is_array($parts) ? (string) ($parts['fragment'] ?? '') : '';
        if ($hrefHash !== '') {
            return false;
        }
        if ($hrefPath === '/') {
            return $path === '/';
        }
        if ($hrefQuery !== '') {
            return $path === $hrefPath && $query === $hrefQuery;
        }
        if ($hrefPath === '/pantry') {
            return $path === '/pantry' && !str_contains($query, 'view=meals');
        }
        if ($hrefPath === '/brain' || $hrefPath === '/health') {
            return $path === $hrefPath;
        }

        return $path === $hrefPath || str_starts_with($path, $hrefPath . '/');
    }
}
