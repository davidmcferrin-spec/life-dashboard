<?php

declare(strict_types=1);

namespace Dashboard\Settings;

use Dashboard\DB\Database;
use Dashboard\Health\HealthIngest;
use Dashboard\Homelab\Catalog;
use Dashboard\Homelab\HomelabService;
use Dashboard\Money\PlaidSettings;
use Dashboard\Ollama\OllamaService;
use Dashboard\Support\Clock;

/**
 * Settings hub groups and live status lines. Forms stay on the existing section pages.
 */
final class SettingsHub
{
    /**
     * @return list<array{id: string, title: string, icon: string, rows: list<array{key: string, label: string, hint: string, href: string, admin?: bool}>}>
     */
    public static function sections(bool $admin = false): array
    {
        $you = [
            ['key' => 'appearance', 'label' => 'Appearance and home', 'hint' => 'Theme, accent, layout', 'href' => '/settings/appearance'],
            ['key' => 'account', 'label' => 'Account', 'hint' => 'Password and sign-in', 'href' => '/settings/account'],
            ['key' => 'notifications', 'label' => 'Notifications', 'hint' => 'What reaches you', 'href' => '/settings/pings'],
            ['key' => 'life', 'label' => 'Life', 'hint' => 'Daily defaults', 'href' => '/settings/life'],
            ['key' => 'trackers', 'label' => 'Habits and trackers', 'hint' => 'Names and goals', 'href' => '/settings/trackers'],
            ['key' => 'todos', 'label' => 'Todo lists', 'hint' => 'Sharing and defaults', 'href' => '/settings/todos'],
            ['key' => 'clock', 'label' => 'Focus clock', 'hint' => 'Alarm and length', 'href' => '/settings/clock'],
            ['key' => 'jarvis', 'label' => 'JARVIS', 'hint' => 'Identity and routines', 'href' => '/settings/jarvis'],
            ['key' => 'bookmarks', 'label' => 'Bookmarks', 'hint' => 'Folders and capture', 'href' => '/settings/bookmarks'],
            ['key' => 'tokens', 'label' => 'Auto-login tokens', 'hint' => 'Device links', 'href' => '/settings/tokens'],
        ];
        $ai = [
            ['key' => 'assist', 'label' => 'Assistant', 'hint' => 'Which model answers', 'href' => '/settings/assist', 'admin' => true],
            ['key' => 'agents', 'label' => 'AI connections', 'hint' => 'Keys and permissions', 'href' => '/settings/agents'],
            ['key' => 'audit', 'label' => 'Audit log', 'hint' => 'Every change, by whom', 'href' => '/settings/audit'],
            ['key' => 'ollama', 'label' => 'Local AI', 'hint' => 'Ollama on this server', 'href' => '/settings/ollama', 'admin' => true],
            ['key' => 'grok', 'label' => 'Grok', 'hint' => 'Cloud model key', 'href' => '/settings/grok', 'admin' => true],
        ];
        $finance = [
            ['key' => 'plaid', 'label' => 'Bank connection', 'hint' => 'Link and map accounts', 'href' => '/money'],
            ['key' => 'budget', 'label' => 'Budget rules', 'hint' => 'Caps and paydays', 'href' => '/money'],
            ['key' => 'stock-sheet', 'label' => 'Stock sheet', 'hint' => 'Google Sheet source', 'href' => '/settings/stock-sheet'],
        ];
        $health = [
            ['key' => 'health', 'label' => 'Phone health data', 'hint' => 'Bridge and Strava', 'href' => '/settings/health', 'admin' => true],
            ['key' => 'fitness', 'label' => 'Fitness', 'hint' => 'Program and units', 'href' => '/fitness'],
            ['key' => 'habits', 'label' => 'Habits', 'hint' => 'Names and order', 'href' => '/settings/trackers'],
        ];
        $servers = [
            ['key' => 'homelab', 'label' => 'Homelab', 'hint' => 'Apps on the LAN', 'href' => '/settings/homelab'],
            ['key' => 'wake', 'label' => 'Wake and power', 'hint' => 'Devices and outlets', 'href' => '/settings/wake-hub'],
            ['key' => 'pings', 'label' => 'Uptime checks', 'hint' => 'What to watch', 'href' => '/settings/pings'],
            ['key' => 'home', 'label' => 'Home Assistant', 'hint' => 'LAN URL and token', 'href' => '/settings/home'],
            ['key' => 'host', 'label' => 'System', 'hint' => 'Host readings', 'href' => '/settings/host', 'admin' => true],
            ['key' => 'system', 'label' => 'System health', 'hint' => 'Services on this box', 'href' => '/settings/system', 'admin' => true],
            ['key' => 'setup', 'label' => 'Setup', 'hint' => 'First-run services', 'href' => '/settings/setup', 'admin' => true],
            ['key' => 'tunnel', 'label' => 'Tunnel', 'hint' => 'Public hostname', 'href' => '/settings/tunnel', 'admin' => true],
            ['key' => 'users', 'label' => 'Users', 'hint' => 'Accounts on this server', 'href' => '/settings/users', 'admin' => true],
            ['key' => 'cloud-storage', 'label' => 'Cloud files', 'hint' => 'Storage defaults', 'href' => '/settings/cloud-storage', 'admin' => true],
        ];
        $travel = [
            ['key' => 'flights', 'label' => 'Flight data', 'hint' => 'Provider and key', 'href' => '/settings/flight-provider', 'admin' => true],
            ['key' => 'weather', 'label' => 'Weather', 'hint' => 'Location and units', 'href' => '/settings/weather'],
            ['key' => 'packages', 'label' => 'Packages', 'hint' => 'Carriers', 'href' => '/settings/packages'],
            ['key' => 'feeds', 'label' => 'News feeds', 'hint' => 'Sources', 'href' => '/settings/feeds'],
            ['key' => 'reddit', 'label' => 'Reddit', 'hint' => 'Subreddits', 'href' => '/settings/reddit'],
            ['key' => 'spotify', 'label' => 'Spotify', 'hint' => 'Account connection', 'href' => '/settings/spotify'],
            ['key' => 'pantry', 'label' => 'Shelf life', 'hint' => 'Kitchen defaults', 'href' => '/settings/pantry'],
        ];

        $groups = [
            ['id' => 'you', 'title' => 'You and this app', 'icon' => 'sun', 'rows' => $you],
            ['id' => 'ai', 'title' => 'AI and access', 'icon' => 'sparkles', 'rows' => $ai],
            ['id' => 'finance', 'title' => 'Finance', 'icon' => 'wallet', 'rows' => $finance],
            ['id' => 'health', 'title' => 'Health', 'icon' => 'heart-pulse', 'rows' => $health],
            ['id' => 'servers', 'title' => 'Servers and home', 'icon' => 'server', 'rows' => $servers],
            ['id' => 'travel', 'title' => 'Travel and weather', 'icon' => 'plane', 'rows' => $travel],
        ];

        if ($admin) {
            return $groups;
        }

        foreach ($groups as &$group) {
            $group['rows'] = array_values(array_filter(
                $group['rows'],
                static fn (array $row): bool => empty($row['admin'])
            ));
        }
        unset($group);

        return array_values(array_filter($groups, static fn (array $group): bool => $group['rows'] !== []));
    }

    /**
     * @return array<string, string>
     */
    public static function statuses(Database $db, int $userId, bool $admin): array
    {
        $clock = Clock::fromConfig();
        $out = [];
        foreach (self::sections($admin) as $group) {
            foreach ($group['rows'] as $row) {
                $out[$row['key']] = $row['hint'];
            }
        }

        try {
            $prefs = new PreferenceService($db);
            $theme = $prefs->getTheme($userId);
            $out['appearance'] = ucfirst($theme) . ' theme';
        } catch (\Throwable) {
        }

        try {
            $ingest = (new HealthIngest($db, $clock))->status($userId);
            $ok = is_string($ingest['last_ok_at'] ?? null) ? (string) $ingest['last_ok_at'] : '';
            $out['health'] = $ok !== '' ? 'Connected, ' . self::ago($ok, $clock) : 'Not connected';
        } catch (\Throwable) {
            $out['health'] = 'Not connected';
        }

        try {
            $strava = (new \Dashboard\Health\StravaSettings($db))->view();
            if (!empty($strava['connected'])) {
                $stamp = is_string($strava['last_ok_at'] ?? null) ? (string) $strava['last_ok_at'] : '';
                $out['health'] = $stamp !== '' ? 'Connected, ' . self::ago($stamp, $clock) : 'Connected';
            }
        } catch (\Throwable) {
        }

        try {
            $plaid = (new PlaidSettings($db))->view($userId);
            $out['plaid'] = !empty($plaid['configured']) ? 'Linked' : 'Not connected';
        } catch (\Throwable) {
            $out['plaid'] = 'Not connected';
        }

        try {
            $view = HomelabService::fromDatabase($db)->view($userId);
            $ready = 0;
            $down = 0;
            foreach (Catalog::ids() as $id) {
                if (!empty($view[$id]['ready'])) {
                    $ready++;
                } elseif (!empty($view[$id]['configured'])) {
                    $down++;
                }
            }
            $total = $ready + $down;
            $out['homelab'] = $total === 0
                ? 'No services saved'
                : $total . ' service' . ($total === 1 ? '' : 's') . ($down > 0 ? ', ' . $down . ' down' : '');
        } catch (\Throwable) {
            $out['homelab'] = 'No services saved';
        }

        if ($admin) {
            try {
                $ollama = (new OllamaService($db))->view();
                $out['ollama'] = !empty($ollama['api_ok']) || !empty($ollama['ok']) ? 'Ready' : 'Not reachable';
            } catch (\Throwable) {
                $out['ollama'] = 'Not reachable';
            }
        }

        return $out;
    }

    /**
     * @return list<array{key: string, label: string, hint: string, href: string, group: string}>
     */
    public static function search(string $q, bool $admin): array
    {
        $q = mb_strtolower(trim($q));
        $ranked = [];
        foreach (self::sections($admin) as $group) {
            foreach ($group['rows'] as $row) {
                $label = mb_strtolower($row['label']);
                $hint = mb_strtolower($row['hint'] . ' ' . $row['key']);
                $groupName = mb_strtolower($group['title']);
                $rank = 3;
                if ($q === '' || $label === $q) {
                    $rank = 0;
                } elseif (str_contains($label, $q)) {
                    $rank = 1;
                } elseif (str_contains($hint, $q)) {
                    $rank = 2;
                } elseif ($groupName !== $q) {
                    continue;
                }
                $ranked[] = [
                    'rank' => $rank,
                    'hit' => [
                        'key' => $row['key'],
                        'label' => $row['label'],
                        'hint' => $row['hint'],
                        'href' => $row['href'],
                        'group' => $group['title'],
                    ],
                ];
            }
        }
        usort($ranked, static fn (array $a, array $b): int => $a['rank'] <=> $b['rank']);

        return array_column($ranked, 'hit');
    }

    private static function ago(string $stamp, Clock $clock): string
    {
        try {
            $then = new \DateTimeImmutable($stamp, new \DateTimeZone('UTC'));
        } catch (\Throwable) {
            return $stamp;
        }
        $seconds = max(0, $clock->now()->getTimestamp() - $then->getTimestamp());
        if ($seconds < 90) {
            return 'just now';
        }
        if ($seconds < 3600) {
            return (int) floor($seconds / 60) . ' minutes ago';
        }
        if ($seconds < 86400) {
            return (int) floor($seconds / 3600) . ' hours ago';
        }

        return (int) floor($seconds / 86400) . ' days ago';
    }
}
