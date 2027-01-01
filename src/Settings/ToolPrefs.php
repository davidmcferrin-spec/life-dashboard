<?php

declare(strict_types=1);

namespace Dashboard\Settings;

use Dashboard\DB\Database;
use Dashboard\Support\ValidationException;

/**
 * Small per-user settings for the tools that have no settings page of their own.
 * One JSON row per tool, so a new option is one line in FIELDS.
 */
final class ToolPrefs
{
    public const MAX_TEXT = 2000;

    /**
     * @var array<string, list<array{name: string, label: string, type: string, default: mixed, min?: int, max?: int}>>
     */
    public const FIELDS = [
        'trips' => [
            ['name' => 'leave_minutes', 'label' => 'Leave this many minutes before a flight', 'type' => 'number', 'default' => 120, 'min' => 0, 'max' => 720],
            ['name' => 'packing', 'label' => 'Packing list for new trips, one item per line', 'type' => 'textarea', 'default' => ''],
            ['name' => 'away_salvo', 'label' => 'Wake Hub salvo to run when you leave', 'type' => 'text', 'default' => ''],
        ],
        'calls' => [
            ['name' => 'show_home', 'label' => 'Show calls to return on Home', 'type' => 'checkbox', 'default' => true],
        ],
        'videos' => [
            ['name' => 'channel', 'label' => 'Channel for new videos', 'type' => 'text', 'default' => 'Disney trivia'],
        ],
        'alerts' => [
            ['name' => 'phone_alert', 'label' => 'Phone: alerts from this page', 'type' => 'checkbox', 'default' => true],
            ['name' => 'phone_reminder', 'label' => 'Phone: the 8:00 AM todo reminder', 'type' => 'checkbox', 'default' => true],
            ['name' => 'phone_document', 'label' => 'Phone: documents about to expire', 'type' => 'checkbox', 'default' => true],
            ['name' => 'phone_job', 'label' => 'Phone: failed backups and scheduled jobs', 'type' => 'checkbox', 'default' => true],
            ['name' => 'phone_system', 'label' => 'Phone: tunnel down or restored', 'type' => 'checkbox', 'default' => true],
            ['name' => 'phone_message', 'label' => 'Phone: messages from agents and scripts', 'type' => 'checkbox', 'default' => true],
            ['name' => 'web_reminder', 'label' => 'Web: the 8:00 AM todo reminder', 'type' => 'checkbox', 'default' => true],
            ['name' => 'web_document', 'label' => 'Web: documents about to expire', 'type' => 'checkbox', 'default' => true],
            ['name' => 'web_job', 'label' => 'Web: failed backups and scheduled jobs', 'type' => 'checkbox', 'default' => true],
            ['name' => 'web_system', 'label' => 'Web: tunnel down or restored', 'type' => 'checkbox', 'default' => true],
            ['name' => 'web_message', 'label' => 'Web: messages from agents and scripts', 'type' => 'checkbox', 'default' => true],
            ['name' => 'pod_reminder', 'label' => 'Pod: the 8:00 AM todo reminder', 'type' => 'checkbox', 'default' => false],
            ['name' => 'pod_document', 'label' => 'Pod: documents about to expire', 'type' => 'checkbox', 'default' => false],
            ['name' => 'pod_job', 'label' => 'Pod: failed backups and scheduled jobs', 'type' => 'checkbox', 'default' => false],
            ['name' => 'pod_system', 'label' => 'Pod: tunnel down or restored', 'type' => 'checkbox', 'default' => false],
            ['name' => 'pod_message', 'label' => 'Pod: messages from agents and scripts', 'type' => 'checkbox', 'default' => false],
        ],
        'location' => [
            ['name' => 'person_entity', 'label' => 'Home Assistant person or phone', 'type' => 'text', 'default' => ''],
            ['name' => 'car_entity', 'label' => 'Home Assistant device tracker for the car', 'type' => 'text', 'default' => ''],
            ['name' => 'partner_entity', 'label' => 'Home Assistant person for the other person', 'type' => 'text', 'default' => ''],
            ['name' => 'keep_days', 'label' => 'Days to keep location points, or 0 for always', 'type' => 'number', 'default' => 730, 'min' => 0, 'max' => 36500],
        ],
        'handoffs' => [
            ['name' => 'show_finished', 'label' => 'Show done and cancelled columns', 'type' => 'checkbox', 'default' => false],
        ],
        'vault' => [
            ['name' => 'append_only_pages', 'label' => 'Append-only page ids, separated by commas', 'type' => 'text', 'default' => '91'],
            ['name' => 'mcp_caller_limit', 'label' => 'MCP calls per minute for one caller', 'type' => 'number', 'default' => 60, 'min' => 10, 'max' => 600],
            ['name' => 'mcp_token_limit', 'label' => 'MCP calls per minute for one token', 'type' => 'number', 'default' => 240, 'min' => 20, 'max' => 2000],
            ['name' => 'mcp_window', 'label' => 'MCP rate-limit window, seconds', 'type' => 'number', 'default' => 60, 'min' => 10, 'max' => 3600],
            ['name' => 'page_read_bytes', 'label' => 'Bytes of a page body returned before a read is truncated', 'type' => 'number', 'default' => 12000, 'min' => 2000, 'max' => 200000],
        ],
    ];

    public static function has(string $tool): bool
    {
        return isset(self::FIELDS[$tool]);
    }

    /**
     * @return array<string, mixed>
     */
    public static function read(Database $db, int $userId, string $tool): array
    {
        $saved = (new SettingsRegistry($db))->getUserJson($userId, self::key($tool)) ?? [];
        $out = [];
        foreach (self::FIELDS[$tool] ?? [] as $field) {
            $value = $saved[$field['name']] ?? $field['default'];
            $out[$field['name']] = match ($field['type']) {
                'checkbox' => (bool) $value,
                'number' => (int) $value,
                default => (string) $value,
            };
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $input
     */
    public static function save(Database $db, int $userId, string $tool, array $input): void
    {
        $next = self::read($db, $userId, $tool);
        foreach (self::FIELDS[$tool] ?? [] as $field) {
            if (array_key_exists($field['name'], $input)) {
                $next[$field['name']] = self::clean($field, $input[$field['name']]);
            }
        }
        (new SettingsRegistry($db))->setUserJson($userId, self::key($tool), $next, 'tool_settings_save');
    }

    /**
     * @param array{name: string, label: string, type: string, default: mixed, min?: int, max?: int} $field
     */
    private static function clean(array $field, mixed $value): mixed
    {
        if ($field['type'] === 'checkbox') {
            return in_array($value, [true, 1, '1', 'on', 'true'], true);
        }
        if ($field['type'] === 'number') {
            $min = $field['min'] ?? 0;
            $max = $field['max'] ?? PHP_INT_MAX;
            if (!is_numeric($value) || (int) $value < $min || (int) $value > $max) {
                throw ValidationException::withFields([$field['name'] => $field['label'] . ' must be ' . $min . ' to ' . $max . '.']);
            }

            return (int) $value;
        }
        if (!is_scalar($value)) {
            throw ValidationException::withFields([$field['name'] => 'Enter text.']);
        }
        $text = trim(str_replace("\r\n", "\n", (string) $value));
        if (mb_strlen($text) > self::MAX_TEXT) {
            throw ValidationException::withFields([$field['name'] => 'Keep this under ' . self::MAX_TEXT . ' characters.']);
        }

        return $text;
    }

    private static function key(string $tool): string
    {
        return 'tool.' . $tool;
    }
}
