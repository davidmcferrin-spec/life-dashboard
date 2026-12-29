<?php

declare(strict_types=1);

namespace Dashboard\Settings;

use Dashboard\DB\Database;
use Dashboard\Health\HealthDisplay;
use Dashboard\Shell\NavMap;
use Dashboard\Support\ValidationException;

/**
 * Per-tool drawer fields. Saves go to the same stores the Settings hub uses.
 */
final class ToolSettings
{
    public function __construct(private readonly Database $db) {}

    /**
     * @return array{tool: string, title: string, href: string, fields: list<array<string, mixed>>, values: array<string, mixed>}
     */
    public function get(int $userId, string $tool): array
    {
        $tool = self::normalize($tool);
        $values = $this->read($userId, $tool);

        return [
            'tool' => $tool,
            'title' => self::title($tool),
            'href' => NavMap::settingsHref($tool),
            'fields' => $this->fieldsFor($userId, $tool),
            'values' => $values,
        ];
    }

    /**
     * @param array<string, mixed> $input
     * @return array{tool: string, title: string, href: string, fields: list<array<string, mixed>>, values: array<string, mixed>}
     */
    public function save(int $userId, string $tool, array $input): array
    {
        $tool = self::normalize($tool);
        if ($tool === 'health') {
            (new HealthDisplay($this->db))->save($userId, $input);
        } elseif ($tool === 'todos') {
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
        } elseif ($tool === 'home') {
            $prefs = new PreferenceService($this->db);
            if (isset($input['theme'])) {
                $prefs->setTheme($userId, (string) $input['theme']);
            }
        } else {
            foreach (self::fields($tool) as $field) {
                $key = (string) $field['name'];
                if (!array_key_exists($key, $input)) {
                    continue;
                }
                (new PreferenceService($this->db))->set($userId, 'tool_' . $tool . '_' . $key, is_bool($input[$key]) || $input[$key] === '0' || $input[$key] === '1'
                    ? (self::flag($input[$key]) ? '1' : '0')
                    : (string) $input[$key]);
            }
        }

        return $this->get($userId, $tool);
    }

    /**
     * @return array<string, mixed>
     */
    private function read(int $userId, string $tool): array
    {
        if ($tool === 'health') {
            return (new HealthDisplay($this->db))->get($userId);
        }
        $prefs = new PreferenceService($this->db);
        if ($tool === 'todos') {
            return [
                'default_list' => (string) ($prefs->get($userId, PreferenceService::KEY_TODO_WIDGET_LIST_ID, '') ?? ''),
                'start_view' => (string) ($prefs->get($userId, 'todo_start_view', 'list') ?? 'list'),
                'show_overdue_home' => ($prefs->get($userId, 'todo_show_overdue_home', '1') ?? '1') !== '0',
                'remind_morning' => ($prefs->get($userId, 'todo_remind_morning', '1') ?? '1') !== '0',
            ];
        }
        if ($tool === 'home') {
            return ['theme' => $prefs->getTheme($userId)];
        }
        $values = [];
        foreach (self::fields($tool) as $field) {
            $key = (string) $field['name'];
            $stored = $prefs->get($userId, 'tool_' . $tool . '_' . $key, (string) ($field['default'] ?? ''));
            $values[$key] = ($field['type'] ?? '') === 'checkbox' ? $stored !== '0' && $stored !== '' : (string) $stored;
        }

        return $values;
    }

    public static function normalize(string $tool): string
    {
        $tool = strtolower(trim($tool));
        if ($tool === '' || !preg_match('/^[a-z][a-z0-9_-]{0,31}$/', $tool)) {
            throw ValidationException::withFields(['tool' => 'Unknown tool.']);
        }

        return $tool;
    }

    public static function title(string $tool): string
    {
        return match ($tool) {
            'todos' => 'Todos settings',
            'health' => 'Health settings',
            'money' => 'Money settings',
            'vault' => 'Vault settings',
            'home' => 'Home settings',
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
                ['name' => 'goal_water_ml', 'label' => 'Water, ml', 'type' => 'number'],
                ['name' => 'show_stale', 'label' => 'Show stale readings', 'type' => 'checkbox'],
            ],
            'todos' => [
                ['name' => 'default_list', 'label' => 'New todos go to', 'type' => 'text'],
                ['name' => 'start_view', 'label' => 'Start in', 'type' => 'select', 'options' => ['list' => 'List view', 'board' => 'Board view']],
                ['name' => 'show_overdue_home', 'label' => 'Show overdue on Home', 'type' => 'checkbox'],
                ['name' => 'remind_morning', 'label' => 'Remind me at 8:00 AM', 'type' => 'checkbox'],
            ],
            'home' => [
                ['name' => 'theme', 'label' => 'Theme', 'type' => 'select', 'options' => ['jarvis' => 'JARVIS', 'light' => 'Light', 'dark' => 'Dark', 'system' => 'System']],
            ],
            default => [],
        };
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function fieldsFor(int $userId, string $tool): array
    {
        $fields = self::fields($tool);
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

    private static function flag(mixed $value): bool
    {
        return $value === true || $value === 1 || $value === '1' || $value === 'on' || $value === 'true';
    }
}
