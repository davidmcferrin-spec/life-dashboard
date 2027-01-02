<?php

declare(strict_types=1);

namespace Dashboard\Settings;

use Dashboard\Api\V1\Scope;
use Dashboard\DB\Database;
use Dashboard\Fitness\FitnessService;
use Dashboard\Health\HealthDisplay;
use Dashboard\Home\Privacy;
use Dashboard\Homelab\Catalog;
use Dashboard\Homelab\HomelabService;
use Dashboard\Money\MoneyOptions;
use Dashboard\Shell\NavMap;
use Dashboard\Spotify\SpotifyService;
use Dashboard\Support\Clock;
use Dashboard\Support\ForbiddenException;
use Dashboard\Support\ValidationException;
use Dashboard\Tracking\Services;
use Dashboard\WakeHub\WakeHubSettings;

/**
 * Per-tool drawer fields. Saves go to the same stores the Settings hub uses.
 */
final class ToolSettings
{
    /** @var list<string> */
    private const VAULT_ADMIN = ['append_only_pages', 'mcp_caller_limit', 'mcp_token_limit', 'mcp_window'];

    public function __construct(private readonly Database $db) {}

    /**
     * @param list<string>|null $scopes
     * @return array{tool: string, part: string, title: string, href: string, fields: list<array<string, mixed>>, values: array<string, mixed>}
     */
    public function get(int $userId, string $tool, ?array $scopes = null, string $part = ''): array
    {
        $tool = self::normalize($tool);
        $part = $this->part($tool, $part);
        if ($tool === 'house') {
            $this->assertHouseAdmin($userId);
        }
        $fields = $part !== '' ? $this->homelabFields($userId, $part) : $this->fieldsFor($userId, $tool);
        $values = $part !== '' ? $this->homelabValues($userId, $part) : $this->read($userId, $tool);
        if ($scopes !== null && $tool === 'homelab') {
            [$fields, $values] = $this->visibleHomelab($fields, $values, $scopes, false);
            if ($fields === []) {
                throw new ForbiddenException('Token is missing a homelab read scope.');
            }
        }
        if ($tool === 'vault' && !$this->userIsAdmin($userId)) {
            $fields = array_values(array_filter(
                $fields,
                static fn (array $field): bool => !in_array((string) $field['name'], self::VAULT_ADMIN, true)
            ));
            foreach (self::VAULT_ADMIN as $name) {
                unset($values[$name]);
            }
        }

        return [
            'tool' => $tool,
            'part' => $part,
            'title' => $part !== '' ? Catalog::label($part) . ' settings' : self::title($tool),
            'href' => NavMap::settingsHref($tool),
            'fields' => $fields,
            'values' => $values,
        ];
    }

    /**
     * @param array<string, mixed> $input
     * @param list<string>|null $scopes
     * @return array{tool: string, part: string, title: string, href: string, fields: list<array<string, mixed>>, values: array<string, mixed>}
     */
    public function save(int $userId, string $tool, array $input, ?array $scopes = null, string $part = ''): array
    {
        $tool = self::normalize($tool);
        $part = $this->part($tool, $part);
        if ($tool === 'house') {
            $this->assertHouseAdmin($userId);
        }
        if ($this->fieldsFor($userId, $tool) === []) {
            throw ValidationException::withFields(['tool' => 'This tool has no drawer fields.']);
        }
        if ($scopes !== null && $tool === 'homelab') {
            $this->assertHomelabWrite($input, $scopes);
        }
        if ($tool === 'vault') {
            $this->assertVaultAdminFields($userId, $input);
        }
        match ($tool) {
            'health' => (new HealthDisplay($this->db))->save($userId, $input),
            'todos' => $this->saveTodos($userId, $input),
            'home' => $this->saveHome($userId, $input),
            'clock' => $this->saveClock($userId, $input),
            'money' => MoneyOptions::save($this->db, $userId, $input),
            'fitness' => $this->fitness()->saveProfile($userId, $input),
            'spotify' => $this->saveSpotify($userId, $input),
            'feeds' => $this->saveFeeds($userId, $input),
            'pantry', 'meals' => $this->savePantry($userId, $input),
            'homelab' => $this->saveHomelab($userId, $input),
            'wake' => $this->saveWake($userId, $input),
            'house' => $this->saveHouse($userId, $input),
            default => ToolPrefs::save($this->db, $userId, $tool, $input),
        };

        return $this->get($userId, $tool, $scopes, $part);
    }

    /**
     * @return array<string, mixed>
     */
    private function read(int $userId, string $tool): array
    {
        if (ToolPrefs::has($tool)) {
            return ToolPrefs::read($this->db, $userId, $tool);
        }
        $prefs = new PreferenceService($this->db);
        if ($tool === 'health') {
            return (new HealthDisplay($this->db))->get($userId);
        }
        if ($tool === 'todos') {
            return [
                'default_list' => (string) ($prefs->get($userId, PreferenceService::KEY_TODO_WIDGET_LIST_ID, '') ?? ''),
                'start_view' => (string) ($prefs->get($userId, 'todo_start_view', 'list') ?? 'list'),
                'show_overdue_home' => ($prefs->get($userId, 'todo_show_overdue_home', '1') ?? '1') !== '0',
                'remind_morning' => ($prefs->get($userId, 'todo_remind_morning', '1') ?? '1') !== '0',
            ];
        }
        if ($tool === 'home') {
            return [
                'theme' => $prefs->getTheme($userId),
                'color_scheme' => $prefs->getColorScheme($userId),
                'clock_format' => $prefs->getClockFormat($userId),
                'search_engine' => $prefs->getSearchEngine($userId),
                'jarvis_accent' => $prefs->getJarvisAccent($userId),
                'show_broadcast_week' => $prefs->getShowBroadcastWeek($userId),
                'show_bookmark_icons' => $prefs->getShowBookmarkIcons($userId),
                'ai_presence' => $prefs->getAiPresence($userId),
                'grid_max_width' => $prefs->getGridMaxWidth($userId),
                'starfield_background' => $prefs->getStarfield($userId),
            ] + $this->privacyValues($prefs->getPrivacyItems($userId));
        }
        if ($tool === 'clock') {
            $clock = $prefs->getFocusClock($userId);

            return [
                'background' => (string) ($clock['background'] ?? 'black'),
                'timezone_auto' => !empty($clock['timezone_auto']),
                'timezone' => (string) ($clock['timezone'] ?? 'America/Chicago'),
                'format' => (string) ($clock['format'] ?? '12h'),
                'show_seconds' => !empty($clock['show_seconds']),
                'font' => (string) ($clock['font'] ?? 'dseg7'),
                'colon_blink' => !empty($clock['colon_blink']),
                'date_position' => (string) ($clock['date_position'] ?? 'below'),
                'show_broadcast_week' => !empty($clock['show_broadcast_week']),
            ];
        }
        if ($tool === 'money') {
            $values = Services::fromDatabase($this->db)->ledger->options($userId);
            // An unset floor must stay None in the form. A null select value would show the first account.
            if ($values['floor_amount'] === null) {
                $values['floor_amount'] = '';
            }
            if ($values['floor_account_id'] === null) {
                $values['floor_account_id'] = '';
            }

            return $values;
        }
        if ($tool === 'fitness') {
            $profile = $this->fitness()->profile($userId)['profile'];

            return [
                'experience' => (string) ($profile['experience'] ?? ''),
                'days_per_week' => $profile['days_per_week'],
                'session_min' => $profile['session_min'],
                'preferred_time' => (string) ($profile['preferred_time'] ?? ''),
                'units' => (string) ($profile['units'] ?? 'lb'),
                'safety_screen' => (string) ($profile['safety_screen'] ?? ''),
            ];
        }
        if ($tool === 'spotify') {
            $spotify = SpotifyService::fromDatabase($this->db);

            return [
                'like_on_thumbs_up' => $spotify->likeOnThumbsUp($userId),
                'player_enabled' => $spotify->playerEnabled($userId),
            ];
        }
        if ($tool === 'feeds') {
            $values = [];
            foreach (FeedPreferenceService::fromDatabase($this->db)->listWithState($userId) as $source) {
                $values['feed_' . (int) $source['id']] = !empty($source['enabled']);
            }

            return $values;
        }
        if ($tool === 'pantry' || $tool === 'meals') {
            $values = [];
            foreach (Services::fromDatabase($this->db)->pantry->categories($userId) as $row) {
                $slug = self::slug((string) $row['category']);
                $values['pantry_' . $slug . '_pantry_days'] = $row['pantry_days'];
                $values['pantry_' . $slug . '_fridge_days'] = $row['fridge_days'];
                $values['pantry_' . $slug . '_freezer_days'] = $row['freezer_days'];
                $values['pantry_' . $slug . '_opened_days'] = $row['opened_days'];
            }

            return $values;
        }
        if ($tool === 'homelab') {
            $values = [];
            $view = HomelabService::fromDatabase($this->db)->view($userId);
            foreach (Catalog::ids() as $id) {
                $values[$id . '_base_url'] = (string) ($view[$id]['base_url'] ?? '');
                $values[$id . '_enabled'] = !empty($view[$id]['enabled']);
            }

            return $values;
        }
        if ($tool === 'wake') {
            $view = (new WakeHubSettings($this->db))->view($userId);

            return ['base_url' => (string) ($view['base_url'] ?? '')];
        }
        if ($tool === 'house') {
            $view = (new \Dashboard\Home\HomeSettings($this->db))->view();

            return [
                'base_url' => $view['base_url'],
                'timeout' => $view['timeout'],
                'entities' => $view['entities'],
                'api_secret' => '',
            ];
        }

        return [];
    }

    public static function normalize(string $tool): string
    {
        $tool = strtolower(trim($tool));
        if ($tool === '' || !preg_match('/^[a-z][a-z0-9_-]{0,31}$/', $tool)) {
            throw ValidationException::withFields(['tool' => 'Unknown tool.']);
        }

        return $tool;
    }

    /**
     * Whether the settings button opens the drawer. Without fields it links to the
     * tool's settings page, or the shell leaves it out when there is no page either.
     */
    public static function hasDrawer(string $tool): bool
    {
        return in_array($tool, ['feeds', 'pantry', 'meals', 'homelab'], true) || self::fields($tool) !== [];
    }

    public static function title(string $tool): string
    {
        return match ($tool) {
            'todos' => 'Todos settings',
            'health' => 'Health settings',
            'money' => 'Money settings',
            'vault' => 'Vault settings',
            'home' => 'Home settings',
            'alerts' => 'Which notifications reach the phone',
            default => ucfirst($tool) . ' settings',
        };
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function fields(string $tool): array
    {
        return match ($tool) {
            'health' => [
                ['name' => 'units', 'label' => 'Units', 'type' => 'select', 'options' => ['imperial' => 'Imperial (lb, mi)', 'metric' => 'Metric (kg, km)']],
                ['name' => 'ranges_source', 'label' => 'Ranges source', 'type' => 'select', 'options' => ['cited' => 'Cited clinical ranges', 'trend' => 'Trend only']],
                ['name' => 'goal_steps', 'label' => 'Steps', 'type' => 'number'],
                ['name' => 'goal_sleep_hours', 'label' => 'Sleep, hours', 'type' => 'number'],
                ['name' => 'water_unit', 'label' => 'Show water in', 'type' => 'select', 'options' => \Dashboard\Health\WaterUnit::NAMES],
                ['name' => 'goal_water_ml', 'label' => 'Water goal, ml', 'type' => 'number'],
                ['name' => 'ag1_ml', 'label' => 'AG1 serving, ml', 'type' => 'number'],
                ['name' => 'coffee_ml', 'label' => 'Coffee cup, ml', 'type' => 'number'],
                ['name' => 'show_stale', 'label' => 'Show stale readings', 'type' => 'checkbox'],
            ],
            'todos' => [
                ['name' => 'default_list', 'label' => 'New todos go to', 'type' => 'text'],
                ['name' => 'start_view', 'label' => 'Start in', 'type' => 'select', 'options' => ['list' => 'List view', 'board' => 'Board view']],
                ['name' => 'show_overdue_home', 'label' => 'Show overdue on Home', 'type' => 'checkbox'],
                ['name' => 'remind_morning', 'label' => 'Morning reminder at 8:00 AM', 'type' => 'checkbox'],
            ],
            'home' => [
                ['name' => 'theme', 'label' => 'Mode', 'type' => 'select', 'options' => ['light' => 'Light', 'dark' => 'Dark', 'system' => 'System']],
                ['name' => 'color_scheme', 'label' => 'Colors', 'type' => 'select', 'options' => PreferenceService::SCHEMES],
                ['name' => 'clock_format', 'label' => 'Clock format', 'type' => 'select', 'options' => ['12h' => '12-hour', '24h' => '24-hour']],
                ['name' => 'search_engine', 'label' => 'Search engine', 'type' => 'select', 'options' => [
                    'local' => 'This dashboard', 'google' => 'Google', 'ddg' => 'DuckDuckGo', 'bing' => 'Bing', 'grok' => 'Grok', 'claude' => 'Claude',
                ]],
                ['name' => 'jarvis_accent', 'label' => 'Accent', 'type' => 'text'],
                ['name' => 'show_broadcast_week', 'label' => 'Show broadcast week', 'type' => 'checkbox'],
                ['name' => 'show_bookmark_icons', 'label' => 'Show bookmark icons', 'type' => 'checkbox'],
                ['name' => 'ai_presence', 'label' => 'AI presence', 'type' => 'checkbox'],
                ['name' => 'grid_max_width', 'label' => 'Wide dashboard grid', 'type' => 'checkbox'],
                ['name' => 'starfield_background', 'label' => 'Star field (dark mode)', 'type' => 'checkbox'],
                ...array_map(
                    static fn (string $key, string $label): array => ['name' => 'privacy_' . $key, 'label' => 'Privacy hides: ' . $label, 'type' => 'checkbox'],
                    array_keys(Privacy::ITEMS),
                    Privacy::ITEMS
                ),
            ],
            'clock' => [
                ['name' => 'background', 'label' => 'Background', 'type' => 'select', 'options' => FocusClockPreference::BACKGROUNDS],
                ['name' => 'timezone_auto', 'label' => 'Use my device timezone', 'type' => 'checkbox'],
                ['name' => 'timezone', 'label' => 'Timezone', 'type' => 'select', 'options' => FocusClockPreference::timezoneOptions()],
                ['name' => 'format', 'label' => 'Time format', 'type' => 'select', 'options' => ['12h' => '12-hour', '24h' => '24-hour']],
                ['name' => 'show_seconds', 'label' => 'Show seconds', 'type' => 'checkbox'],
                ['name' => 'font', 'label' => 'Font', 'type' => 'select', 'options' => [
                    'dseg7' => '7-segment LED (DSEG)',
                    'inconsolata' => 'Inconsolata',
                    'space_mono' => 'Space Mono',
                    'ibm_plex_mono' => 'IBM Plex Mono',
                    'source_code_pro' => 'Source Code Pro',
                ]],
                ['name' => 'colon_blink', 'label' => 'Blinking colon', 'type' => 'checkbox'],
                ['name' => 'date_position', 'label' => 'Date position', 'type' => 'select', 'options' => ['above' => 'Above time', 'below' => 'Below time', 'hidden' => 'Hidden']],
                ['name' => 'show_broadcast_week', 'label' => 'Show broadcast week', 'type' => 'checkbox'],
            ],
            'money' => [
                ['name' => 'stale_hours', 'label' => 'Stale after, hours', 'type' => 'number'],
                ['name' => 'groceries_weekly', 'label' => 'Groceries each week', 'type' => 'number'],
                ['name' => 'eating_out_weekly', 'label' => 'Eating out each week', 'type' => 'number'],
                ['name' => 'floor_amount', 'label' => 'Keep at least this much', 'type' => 'number'],
                ['name' => 'floor_account_id', 'label' => 'Account that keeps the floor', 'type' => 'number'],
            ],
            'fitness' => [
                ['name' => 'experience', 'label' => 'Experience', 'type' => 'select', 'options' => ['' => 'Not set', 'new' => 'New', 'returning' => 'Returning', 'intermediate' => 'Intermediate']],
                ['name' => 'days_per_week', 'label' => 'Days per week', 'type' => 'number'],
                ['name' => 'session_min', 'label' => 'Session minutes', 'type' => 'number'],
                ['name' => 'preferred_time', 'label' => 'Preferred time', 'type' => 'text'],
                ['name' => 'units', 'label' => 'Units', 'type' => 'select', 'options' => ['lb' => 'Pounds', 'kg' => 'Kilograms']],
                ['name' => 'safety_screen', 'label' => 'Safety screen', 'type' => 'select', 'options' => ['' => 'Not set', 'clear' => 'Clear', 'needs_clearance' => 'Needs clearance']],
            ],
            'spotify' => [
                ['name' => 'like_on_thumbs_up', 'label' => 'Save thumbs up to Liked Songs', 'type' => 'checkbox'],
                ['name' => 'player_enabled', 'label' => 'Show the floating player', 'type' => 'checkbox'],
            ],
            'wake' => [
                ['name' => 'base_url', 'label' => 'Wake Hub URL', 'type' => 'text'],
            ],
            'house' => [
                ['name' => 'base_url', 'label' => 'Home Assistant URL', 'type' => 'text'],
                ['name' => 'api_secret', 'label' => 'Long-lived token', 'type' => 'password'],
                ['name' => 'timeout', 'label' => 'Timeout, seconds', 'type' => 'number'],
                ['name' => 'entities', 'label' => 'Show only these entities, one id on each line', 'type' => 'textarea'],
            ],
            default => array_map(
                static fn (array $field): array => ['name' => $field['name'], 'label' => $field['label'], 'type' => $field['type']],
                ToolPrefs::FIELDS[$tool] ?? []
            ),
        };
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function fieldsFor(int $userId, string $tool): array
    {
        if ($tool === 'feeds') {
            $fields = [];
            foreach (FeedPreferenceService::fromDatabase($this->db)->listWithState($userId) as $source) {
                $fields[] = [
                    'name' => 'feed_' . (int) $source['id'],
                    'label' => (string) $source['name'],
                    'type' => 'checkbox',
                ];
            }

            return $fields;
        }
        if ($tool === 'pantry' || $tool === 'meals') {
            $fields = [];
            foreach (Services::fromDatabase($this->db)->pantry->categories($userId) as $row) {
                $name = (string) $row['category'];
                $slug = self::slug($name);
                foreach (['pantry_days' => 'pantry', 'fridge_days' => 'fridge', 'freezer_days' => 'freezer', 'opened_days' => 'opened'] as $key => $label) {
                    $fields[] = [
                        'name' => 'pantry_' . $slug . '_' . $key,
                        'label' => $name . ' ' . $label . ' days',
                        'type' => 'number',
                    ];
                }
            }

            return $fields;
        }
        if ($tool === 'homelab') {
            $fields = [];
            foreach (Catalog::ids() as $id) {
                $label = Catalog::label($id);
                $fields[] = ['name' => $id . '_base_url', 'label' => $label . ' URL', 'type' => 'text'];
                $fields[] = ['name' => $id . '_enabled', 'label' => $label . ' enabled', 'type' => 'checkbox'];
            }

            return $fields;
        }
        $fields = self::fields($tool);
        if ($tool === 'money') {
            $options = ['' => 'None'];
            try {
                foreach (Services::fromDatabase($this->db)->money->accounts($userId) as $account) {
                    $options[(string) $account['id']] = (string) $account['name'];
                }
            } catch (\Throwable) {
                $options = ['' => 'None'];
            }
            foreach ($fields as &$field) {
                if (($field['name'] ?? '') === 'floor_account_id') {
                    $field['type'] = 'select';
                    $field['options'] = $options;
                }
            }
            unset($field);

            return $fields;
        }
        if ($tool !== 'todos') {
            return $fields;
        }
        $options = [];
        try {
            foreach (\Dashboard\Todo\TodoService::fromDatabase($this->db)->listSummaries($userId) as $list) {
                $options[(string) $list['id']] = (string) $list['name'];
            }
        } catch (\Throwable) {
            $options = [];
        }
        foreach ($fields as &$field) {
            if (($field['name'] ?? '') === 'default_list' && $options !== []) {
                $field['type'] = 'select';
                $field['options'] = $options;
            }
        }
        unset($field);

        return $fields;
    }

    /**
     * @param array<string, mixed> $input
     */
    private function saveTodos(int $userId, array $input): void
    {
        $prefs = new PreferenceService($this->db);
        if (array_key_exists('default_list', $input)) {
            $prefs->set($userId, PreferenceService::KEY_TODO_WIDGET_LIST_ID, (string) $input['default_list']);
        }
        if (array_key_exists('show_overdue_home', $input)) {
            $prefs->set($userId, 'todo_show_overdue_home', self::flag($input['show_overdue_home']) ? '1' : '0');
        }
        if (array_key_exists('remind_morning', $input)) {
            $prefs->set($userId, 'todo_remind_morning', self::flag($input['remind_morning']) ? '1' : '0');
        }
        if (array_key_exists('start_view', $input)) {
            $view = (string) $input['start_view'] === 'board' ? 'board' : 'list';
            $prefs->set($userId, 'todo_start_view', $view);
        }
    }

    /**
     * @param array<string, mixed> $input
     */
    private function saveHome(int $userId, array $input): void
    {
        $prefs = new PreferenceService($this->db);
        try {
            if (isset($input['theme'])) {
                $prefs->setTheme($userId, (string) $input['theme']);
            }
            if (isset($input['color_scheme'])) {
                $prefs->setColorScheme($userId, (string) $input['color_scheme']);
            }
            if (isset($input['clock_format'])) {
                $prefs->setClockFormat($userId, (string) $input['clock_format']);
            }
            if (isset($input['search_engine'])) {
                $prefs->setSearchEngine($userId, (string) $input['search_engine']);
            }
            if (isset($input['jarvis_accent'])) {
                $prefs->setJarvisAccent($userId, (string) $input['jarvis_accent']);
            }
        } catch (\InvalidArgumentException $e) {
            throw ValidationException::withFields(['theme' => $e->getMessage()]);
        }
        if (array_key_exists('show_broadcast_week', $input)) {
            $prefs->setShowBroadcastWeek($userId, self::flag($input['show_broadcast_week']));
        }
        if (array_key_exists('show_bookmark_icons', $input)) {
            $prefs->setShowBookmarkIcons($userId, self::flag($input['show_bookmark_icons']));
        }
        if (array_key_exists('ai_presence', $input)) {
            $prefs->setAiPresence($userId, self::flag($input['ai_presence']));
        }
        if (array_key_exists('grid_max_width', $input)) {
            $prefs->setGridMaxWidth($userId, self::flag($input['grid_max_width']));
        }
        if (array_key_exists('starfield_background', $input)) {
            $prefs->setStarfield($userId, self::flag($input['starfield_background']));
        }
        $covered = $this->privacyValues($prefs->getPrivacyItems($userId));
        $sent = array_intersect_key($input, $covered);
        if ($sent !== []) {
            $on = array_filter(array_map(self::flag(...), $sent + $covered));
            $prefs->setPrivacyItems($userId, array_map(static fn (string $name): string => substr($name, 8), array_keys($on)));
        }
    }

    /**
     * @param list<string> $items
     * @return array<string, bool>
     */
    private function privacyValues(array $items): array
    {
        $out = [];
        foreach (array_keys(Privacy::ITEMS) as $key) {
            $out['privacy_' . $key] = in_array($key, $items, true);
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $input
     */
    private function saveClock(int $userId, array $input): void
    {
        $prefs = new PreferenceService($this->db);
        $clock = $prefs->getFocusClock($userId);
        if (array_key_exists('timezone_auto', $input)) {
            $clock['timezone_auto'] = self::flag($input['timezone_auto']);
        }
        if (isset($input['background'])) {
            $clock['background'] = (string) $input['background'];
        }
        if (isset($input['timezone'])) {
            $clock['timezone'] = (string) $input['timezone'];
        }
        if (isset($input['format'])) {
            $clock['format'] = (string) $input['format'];
        }
        if (array_key_exists('show_seconds', $input)) {
            $clock['show_seconds'] = self::flag($input['show_seconds']);
        }
        if (isset($input['font'])) {
            $clock['font'] = (string) $input['font'];
        }
        if (array_key_exists('colon_blink', $input)) {
            $clock['colon_blink'] = self::flag($input['colon_blink']);
        }
        if (isset($input['date_position'])) {
            $clock['date_position'] = (string) $input['date_position'];
        }
        if (array_key_exists('show_broadcast_week', $input)) {
            $clock['show_broadcast_week'] = self::flag($input['show_broadcast_week']);
        }
        $prefs->setFocusClock($userId, $clock);
    }

    /**
     * @param array<string, mixed> $input
     */
    private function saveSpotify(int $userId, array $input): void
    {
        $spotify = SpotifyService::fromDatabase($this->db);
        if (array_key_exists('like_on_thumbs_up', $input)) {
            $spotify->setLikeOnThumbsUp($userId, self::flag($input['like_on_thumbs_up']));
        }
        if (array_key_exists('player_enabled', $input)) {
            $spotify->setPlayerEnabled($userId, self::flag($input['player_enabled']));
        }
    }

    /**
     * @param array<string, mixed> $input
     */
    private function saveFeeds(int $userId, array $input): void
    {
        $prefs = FeedPreferenceService::fromDatabase($this->db);
        $enabled = [];
        foreach ($prefs->listWithState($userId) as $source) {
            $id = (int) $source['id'];
            $key = 'feed_' . $id;
            $enabled[$id] = array_key_exists($key, $input) ? self::flag($input[$key]) : !empty($source['enabled']);
        }
        $prefs->save($userId, $enabled);
    }

    /**
     * @param array<string, mixed> $input
     */
    private function savePantry(int $userId, array $input): void
    {
        $pantry = Services::fromDatabase($this->db)->pantry;
        foreach ($pantry->categories($userId) as $row) {
            $slug = self::slug((string) $row['category']);
            $fields = [];
            foreach (['pantry_days', 'fridge_days', 'freezer_days', 'opened_days'] as $key) {
                $name = 'pantry_' . $slug . '_' . $key;
                if (array_key_exists($name, $input)) {
                    $fields[$key] = $input[$name] === '' || $input[$name] === null ? null : $input[$name];
                }
            }
            if ($fields !== []) {
                $pantry->updateCategory($userId, (string) $row['category'], $fields);
            }
        }
    }

    /**
     * The homelab drawer opens for one app. Every other tool has a single form.
     */
    private function part(string $tool, string $part): string
    {
        $part = strtolower(trim($part));
        if ($part === '') {
            return '';
        }
        if ($tool !== 'homelab') {
            throw ValidationException::withFields(['part' => 'Only homelab settings have parts.']);
        }
        Catalog::get($part);

        return $part;
    }

    /**
     * Everything one app needs to connect. A saved secret is described, never returned.
     *
     * @return list<array<string, mixed>>
     */
    private function homelabFields(int $userId, string $id): array
    {
        $meta = Catalog::get($id);
        $view = HomelabService::fromDatabase($this->db)->view($userId)[$id];
        $secret = static fn (string $name, string $label, string $hint): array => [
            'name' => $id . '_' . $name,
            'label' => $label,
            'type' => 'password',
            'placeholder' => $hint !== '' ? 'Saved (' . $hint . '). Blank keeps it.' : 'Not saved yet',
        ];
        $fields = [
            [
                'name' => $id . '_state',
                'label' => $view['ready']
                    ? 'Address and sign-in are saved. The status on the page shows whether it answers.'
                    : ($view['configured'] ? 'Saved, but turned off.' : 'Not set up yet. It needs every field below.'),
                'type' => 'note',
                'tone' => $view['ready'] ? 'ok' : 'warn',
            ],
            ['name' => $id . '_enabled', 'label' => 'Show ' . $meta['label'] . ' on this page', 'type' => 'checkbox'],
            ['name' => $id . '_base_url', 'label' => 'URL', 'type' => 'text'],
        ];
        if ($id === 'qbittorrent') {
            $fields[] = ['name' => $id . '_auth', 'label' => 'Sign-in', 'type' => 'select', 'options' => [
                'password' => 'Username and password', 'token' => 'API token', 'none' => 'None (whitelisted)',
            ]];
            $fields[] = ['name' => $id . '_username', 'label' => 'Username', 'type' => 'text', 'when' => [$id . '_auth' => 'password']];
            $fields[] = $secret('password', 'Password', (string) $view['secret_hint']) + ['when' => [$id . '_auth' => 'password']];
            $fields[] = $secret('token', 'API token', (string) $view['token_hint']) + ['when' => [$id . '_auth' => 'token']];
        } else {
            $fields[] = $secret($meta['secret'], $meta['secret_label'], (string) $view['secret_hint']);
        }
        if ($id === 'jellyfin') {
            $fields[] = ['name' => $id . '_user', 'label' => 'User (blank uses the first administrator)', 'type' => 'text'];
        }
        $fields[] = ['name' => $id . '_where', 'label' => $meta['where'], 'type' => 'help'];

        return $fields;
    }

    /**
     * @return array<string, mixed>
     */
    private function homelabValues(int $userId, string $id): array
    {
        $view = HomelabService::fromDatabase($this->db)->view($userId)[$id];
        $values = [
            $id . '_enabled' => !empty($view['enabled']),
            $id . '_base_url' => (string) $view['base_url'],
            $id . '_ready' => !empty($view['ready']),
        ];
        foreach (['auth', 'username', 'user'] as $key) {
            if (array_key_exists($key, $view)) {
                $values[$id . '_' . $key] = (string) $view[$key];
            }
        }

        return $values;
    }

    /**
     * @param array<string, mixed> $input
     */
    private function saveHomelab(int $userId, array $input): void
    {
        $homelab = HomelabService::fromDatabase($this->db);
        foreach (Catalog::ids() as $id) {
            $payload = [];
            foreach (['base_url', 'enabled', 'api_key', 'password', 'token', 'auth', 'username', 'user'] as $key) {
                if (array_key_exists($id . '_' . $key, $input)) {
                    $payload[$key] = $key === 'enabled' ? self::flag($input[$id . '_' . $key]) : (string) $input[$id . '_' . $key];
                }
            }
            if ($payload === []) {
                continue;
            }
            $current = $homelab->view($userId)[$id] ?? [];
            $url = trim((string) ($payload['base_url'] ?? $current['base_url'] ?? ''));
            // An app nobody has set up stays unsaved. One switched on without an address is refused below.
            if ($url === '' && empty($payload['enabled']) && trim((string) ($current['base_url'] ?? '')) === '') {
                continue;
            }
            $homelab->save($userId, $id, $payload, 'user', 'tool_settings_save', []);
        }
    }

    /**
     * @param array<string, mixed> $input
     */
    private function saveWake(int $userId, array $input): void
    {
        if (!array_key_exists('base_url', $input)) {
            return;
        }
        $wake = new WakeHubSettings($this->db);
        if (empty($wake->view($userId)['configured']) && trim((string) $input['base_url']) === '') {
            return;
        }
        $wake->save($userId, ['base_url' => (string) $input['base_url']]);
    }

    /**
     * @param array<string, mixed> $input
     */
    private function saveHouse(int $userId, array $input): void
    {
        try {
            (new \Dashboard\Home\HomeSettings($this->db))->save($input, $userId);
        } catch (ValidationException $e) {
            throw $e;
        } catch (\InvalidArgumentException $e) {
            throw ValidationException::withFields(['base_url' => $e->getMessage()]);
        }
    }

    private function assertHouseAdmin(int $userId): void
    {
        if ((int) $this->db->fetchScalar('SELECT is_admin FROM users WHERE id = ?', [$userId]) !== 1) {
            throw new ForbiddenException('Only an admin can use Home Assistant.');
        }
    }

    private function userIsAdmin(int $userId): bool
    {
        return (int) $this->db->fetchScalar('SELECT is_admin FROM users WHERE id = ?', [$userId]) === 1;
    }

    /**
     * @param array<string, mixed> $input
     */
    private function assertVaultAdminFields(int $userId, array $input): void
    {
        foreach (self::VAULT_ADMIN as $name) {
            if (array_key_exists($name, $input) && !$this->userIsAdmin($userId)) {
                throw new ForbiddenException('Only an admin can change append-only pages and MCP rate limits.');
            }
        }
    }

    /**
     * @param list<array<string, mixed>> $fields
     * @param array<string, mixed> $values
     * @param list<string> $scopes
     * @return array{0: list<array<string, mixed>>, 1: array<string, mixed>}
     */
    private function visibleHomelab(array $fields, array $values, array $scopes, bool $write): array
    {
        $verb = $write ? 'write' : 'read';
        $kept = [];
        foreach ($fields as $field) {
            $id = $this->homelabFieldService((string) ($field['name'] ?? ''));
            if ($id !== null && Scope::allows($scopes, $id . ':' . $verb)) {
                $kept[] = $field;
            }
        }
        $visible = [];
        foreach ($values as $name => $value) {
            $id = $this->homelabFieldService((string) $name);
            if ($id !== null && Scope::allows($scopes, $id . ':' . $verb)) {
                $visible[$name] = $value;
            }
        }

        return [$kept, $visible];
    }

    /**
     * @param array<string, mixed> $input
     * @param list<string> $scopes
     */
    private function assertHomelabWrite(array $input, array $scopes): void
    {
        foreach (Catalog::ids() as $id) {
            $touched = array_filter(array_keys($input), fn ($name): bool => $this->homelabFieldService((string) $name) === $id) !== [];
            if ($touched && !Scope::allows($scopes, $id . ':write')) {
                throw new ForbiddenException('Token is missing the ' . $id . ':write scope.');
            }
        }
    }

    private function homelabFieldService(string $name): ?string
    {
        foreach (Catalog::ids() as $id) {
            if (str_starts_with($name, $id . '_')) {
                return $id;
            }
        }

        return null;
    }

    private function fitness(): FitnessService
    {
        return new FitnessService($this->db, Clock::fromConfig());
    }

    private static function slug(string $value): string
    {
        $slug = strtolower(trim($value));
        $slug = preg_replace('/[^a-z0-9]+/', '_', $slug) ?? $slug;

        return trim($slug, '_') ?: 'item';
    }

    private static function flag(mixed $value): bool
    {
        return $value === true || $value === 1 || $value === '1' || $value === 'on' || $value === 'true';
    }
}
