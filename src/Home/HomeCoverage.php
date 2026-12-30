<?php

declare(strict_types=1);

namespace Dashboard\Home;

/**
 * Each Home Assistant dashboard route, the MCP tool that reaches it, and the
 * automation action or fact that uses the same data. An exclusion is only for a
 * route whose answer cannot be a comparable fact or a step.
 */
final class HomeCoverage
{
    /** Subjects an automation may name after ha|. Entity ids, areas, history, and the rest. */
    public const SUBJECT = '/^([a-z0-9_]+\.[a-z0-9_]+|area\.[a-z0-9_]+|history\.[a-z0-9_]+\.[a-z0-9_]+|logbook\.[a-z0-9_]+\.[a-z0-9_]+|services\.[a-z0-9_]+|calendar\.[a-z0-9_]+\.[a-z0-9_]+|config|components|summary|events|calendars|error_log)$/';

    /**
     * @var array<string, array{mcp: string, action?: string, fact?: string, sample?: string, exclude?: string}>
     */
    public const ROUTES = [
        'GET /api/v1/homeassistant/config' => ['mcp' => 'ha_config', 'fact' => 'ha|config|version'],
        'GET /api/v1/homeassistant/components' => ['mcp' => 'ha_components', 'fact' => 'ha|components|count'],
        'GET /api/v1/homeassistant/areas' => ['mcp' => 'ha_list_areas', 'fact' => 'ha|area.{id}|count', 'sample' => 'ha|area.kitchen|count'],
        'GET /api/v1/homeassistant/states' => ['mcp' => 'ha_list_states', 'fact' => 'ha|{entity_id}|state', 'sample' => 'ha|light.kitchen|state'],
        'GET /api/v1/homeassistant/state' => ['mcp' => 'ha_get_state', 'fact' => 'ha|{entity_id}|{attribute}', 'sample' => 'ha|light.kitchen|friendly_name'],
        'GET /api/v1/homeassistant/history' => ['mcp' => 'ha_history', 'fact' => 'ha|history.{entity_id}|state', 'sample' => 'ha|history.lock.front|state'],
        'GET /api/v1/homeassistant/logbook' => ['mcp' => 'ha_logbook', 'fact' => 'ha|logbook.{entity_id}|state', 'sample' => 'ha|logbook.lock.front|state'],
        'GET /api/v1/homeassistant/error-log' => ['mcp' => 'ha_error_log', 'fact' => 'ha|error_log|lines'],
        'GET /api/v1/homeassistant/services' => ['mcp' => 'ha_list_services', 'fact' => 'ha|services.{domain}|count', 'sample' => 'ha|services.lock|count'],
        'GET /api/v1/homeassistant/events' => ['mcp' => 'ha_list_events', 'fact' => 'ha|events|count'],
        'GET /api/v1/homeassistant/calendars' => ['mcp' => 'ha_list_calendars', 'fact' => 'ha|calendars|count'],
        'GET /api/v1/homeassistant/calendar-events' => ['mcp' => 'ha_calendar_events', 'fact' => 'ha|calendar.{entity_id}|count', 'sample' => 'ha|calendar.calendar.home|count'],
        // The route returns a picture. The camera entity state is already a fact.
        'GET /api/v1/homeassistant/camera' => ['mcp' => 'ha_camera', 'exclude' => 'The route returns a picture. The camera entity state is already a fact as ha|{entity_id}|state.'],
        'GET /api/v1/homeassistant/summary' => ['mcp' => 'ha_summary', 'fact' => 'ha|summary|people_home'],
        'POST /api/v1/homeassistant/call' => ['mcp' => 'ha_call_service', 'action' => 'home'],
        'POST /api/v1/homeassistant/state' => ['mcp' => 'ha_set_state', 'action' => 'ha_set_state'],
        'POST /api/v1/homeassistant/state/delete' => ['mcp' => 'ha_delete_state', 'action' => 'ha_delete_state'],
        'POST /api/v1/homeassistant/event' => ['mcp' => 'ha_fire_event', 'action' => 'ha_event'],
        'POST /api/v1/homeassistant/template' => ['mcp' => 'ha_render_template', 'action' => 'ha_template'],
        'POST /api/v1/homeassistant/check-config' => ['mcp' => 'ha_check_config', 'action' => 'ha_check_config'],
        'POST /api/v1/homeassistant/intent' => ['mcp' => 'ha_handle_intent', 'action' => 'ha_intent'],
        'POST /api/v1/homeassistant/request' => ['mcp' => 'ha_request', 'action' => 'ha_request'],
        'POST /api/v1/homeassistant/command' => ['mcp' => 'ha_command', 'action' => 'ha_command'],
    ];

    public static function allowsSubject(string $subject): bool
    {
        return preg_match(self::SUBJECT, $subject) === 1;
    }

    /** An entity id, as opposed to area.kitchen or services.lock, which look the same. */
    public static function isEntity(string $subject): bool
    {
        return preg_match('/^[a-z0-9_]+\.[a-z0-9_]+$/', $subject) === 1
            && !str_starts_with($subject, 'area.')
            && !str_starts_with($subject, 'services.');
    }

    /** A fact key with placeholders filled, for a test that asks Home Assistant. */
    public static function sampleFact(array $row): string
    {
        return $row['sample'] ?? $row['fact'] ?? '';
    }
}
