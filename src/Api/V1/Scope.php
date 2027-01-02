<?php

declare(strict_types=1);

namespace Dashboard\Api\V1;

use Dashboard\Support\ForbiddenException;
use Dashboard\Support\ValidationException;

/**
 * Bearer scopes are "{area}:read" or "{area}:write".
 * The required scope is inferred from the request path and verb.
 * "read" / "write" are shorthand for every area. "*" is both.
 * system:read and system:deploy are explicit. They are not areas, and
 * read, write, and "*" do not grant them.
 * agents:read and agents:write are the same kind of grant: a token lists them
 * on their own. read, write, and "*" do not include them.
 * fs:read and fs:write follow that same rule.
 * repos:read and repos:write follow that same rule.
 */
final class Scope
{
    /** Areas that a full read or full write token already covered before bookmarks and the rest were added. */
    public const CORE = ['metrics', 'widgets', 'life', 'pages', 'money', 'invest', 'search'];

    public const AREAS = [
        'metrics', 'widgets', 'life', 'pages', 'money', 'invest', 'search', 'reddit',
        'bookmarks', 'todos', 'projects', 'flights', 'packages', 'stocks', 'clipboards', 'audit', 'shopping', 'calls', 'pantry',
        'spotify', 'ollama', 'digest', 'home', 'mail', 'handoffs', 'assist',
        'trips', 'videos', 'findings', 'wakehub', 'timers', 'alerts', 'notifications',
        'calendar', 'documents',
    ];

    public const MONEY_ENTITIES = [
        'debt', 'account', 'transaction', 'budget', 'sinking_fund', 'bill', 'envelope', 'payday',
        'payment', 'inflow', 'benefit_pot', 'money_options', 'plaid',
    ];

    public const TODO_ENTITIES = ['todo', 'todo_category'];

    public const PROJECT_ENTITIES = ['project'];

    public const METRIC_ENTITIES = ['habit'];

    public const SHOPPING_ENTITIES = ['shopping_list', 'shopping_item'];

    public const CALL_ENTITIES = ['call', 'contact', 'vetted_agency'];

    public const PANTRY_ENTITIES = ['pantry_lot', 'product', 'recipe', 'pantry_category', 'meal_component', 'meal_plan_day'];

    public const SPOTIFY_ENTITIES = ['spotify'];

    public const DIGEST_ENTITIES = ['digest', 'news_digest'];

    public const HEALTH_ENTITIES = ['health_point', 'health_workout', 'meal_log', 'blood_pressure', 'medication', 'medication_dose', 'appointment'];

    public const FITNESS_ENTITIES = ['fitness_profile', 'fitness_program', 'fitness_day', 'fitness_benchmark', 'fitness_flag', 'fitness_workout'];

    public const BRIEF_ENTITIES = ['brief'];

    public const HANDOFF_ENTITIES = ['handoff'];

    public const TRIP_ENTITIES = ['trip'];

    public const VIDEO_ENTITIES = ['video'];

    public const FINDING_ENTITIES = ['finding'];

    public const STOCK_ENTITIES = ['stock_sheet'];

    /**
     * Homelab apps. Not implied by read, write, "*", or a full core token.
     * An existing key stays as it was until someone adds these on AI connections.
     */
    public const HOMELAB = ['sonarr', 'radarr', 'prowlarr', 'qbittorrent', 'unraid', 'jellyfin', 'plex'];

    /**
     * Local agents, the MCP filesystem, repositories, and Home Assistant. Not implied by read, write, or "*".
     * An existing key stays as it was until someone adds these on AI connections.
     * write includes read for the same area.
     */
    public const PRIVILEGED = ['agents', 'fs', 'repos', 'homeassistant'];

    /**
     * Strava is not implied by read, write, "*", or a full core token.
     * health:read still is. health:write is not, including ingest.
     * An explicit health:write still includes health:read.
     * fitness:read follows health:read. fitness:write is explicit.
     * location and automations are explicit for read and write: one says where the person is, and the other
     * acts on the house by itself. phone is what the phone app sends.
     */
    public const GUARDED = ['health', 'strava', 'fitness', 'location', 'automations', 'phone'];

    /** Privileged scopes. Present only when an admin put them on the token. */
    public const EXPLICIT = ['system:read', 'system:deploy'];

    /**
     * Vault-wide find and replace. Not implied by read, write, "*", or pages:write.
     * An existing key stays as it was until someone adds this on AI connections.
     */
    public const BULK = 'pages:bulk';

    public const SYSTEM_ENTITIES = ['deploy', 'host'];

    public const AUDIT_ENTITIES = [
        'debt', 'account', 'transaction', 'budget', 'sinking_fund', 'bill', 'envelope', 'payday',
        'payment', 'inflow', 'benefit_pot', 'money_options', 'plaid',
        'todo', 'todo_category', 'project', 'habit',
        'shopping_list', 'shopping_item',
        'call', 'contact', 'vetted_agency',
        'pantry_lot', 'product', 'recipe', 'pantry_category', 'meal_component', 'meal_plan_day',
        'spotify',
        'digest',
        'health_point', 'health_workout', 'meal_log', 'blood_pressure', 'medication', 'medication_dose', 'appointment',
        'fitness_profile', 'fitness_program', 'fitness_day', 'fitness_benchmark', 'fitness_flag', 'fitness_workout',
        'strava',
        'brief',
        'handoff',
        'news_digest',
        'trip',
        'video',
        'finding',
        'stock_sheet',
        'wake_hub',
        'sonarr',
        'radarr',
        'prowlarr',
        'qbittorrent',
        'unraid',
        'jellyfin',
        'plex',
        'deploy',
        'host',
        'assist',
        'fs',
        'repos',
        'timer',
        'alert',
        'notification',
        'calendar',
        'document',
        'location',
        'automation',
        'home_assistant',
    ];

    /**
     * @param list<string> $requested
     * @return list<string>
     */
    public static function normalize(array $requested): array
    {
        if ($requested === []) {
            throw ValidationException::withFields(['scopes' => 'Choose at least one scope.']);
        }
        $out = [];
        $star = false;
        foreach ($requested as $raw) {
            $scope = strtolower(trim((string) $raw));
            if ($scope === '*' || $scope === 'all') {
                $star = true;
                continue;
            }
            if ($scope === 'read' || $scope === 'write') {
                foreach (self::AREAS as $area) {
                    $out[] = $area . ':' . $scope;
                }
                $out[] = 'health:read';
                $out[] = 'fitness:read';
                continue;
            }
            if (in_array($scope, self::EXPLICIT, true)) {
                $out[] = $scope;
                continue;
            }
            if ($scope === 'health:read' || $scope === 'fitness:read' || $scope === self::BULK || self::isHomelab($scope) || self::isGuarded($scope) || self::isPrivileged($scope)) {
                $out[] = $scope;
                continue;
            }
            if ($scope === 'spotify:playback') {
                $out[] = $scope;
                continue;
            }
            if (!preg_match('/^([a-z]+):(read|write)$/', $scope, $m) || !in_array($m[1], self::AREAS, true)) {
                throw ValidationException::withFields(['scopes' => "Unknown scope '{$scope}'."]);
            }
            $out[] = $scope;
        }
        if ($star) {
            $kept = array_values(array_filter(
                $out,
                static fn (string $scope): bool => in_array($scope, self::EXPLICIT, true) || $scope === self::BULK || self::isHomelab($scope) || self::isGuarded($scope) || self::isPrivileged($scope)
            ));
            return array_values(array_unique(array_merge(['*'], $kept)));
        }
        if ($out === []) {
            throw ValidationException::withFields(['scopes' => 'Choose at least one scope.']);
        }
        return array_values(array_unique($out));
    }

    public static function isHomelab(string $scope): bool
    {
        if (preg_match('/^([a-z]+):(read|write)$/', $scope, $m) !== 1) {
            return false;
        }

        return in_array($m[1], self::HOMELAB, true);
    }

    public static function isGuarded(string $scope): bool
    {
        if (preg_match('/^([a-z]+):(read|write)$/', $scope, $m) !== 1) {
            return false;
        }
        if ($m[1] === 'health' || $m[1] === 'fitness') {
            return $m[2] === 'write';
        }

        return in_array($m[1], self::GUARDED, true);
    }

    public static function isPrivileged(string $scope): bool
    {
        if (preg_match('/^([a-z]+):(read|write)$/', $scope, $m) !== 1) {
            return false;
        }

        return in_array($m[1], self::PRIVILEGED, true);
    }

    /**
     * @return string|list<string>
     */
    public static function forPath(string $path, bool $write): string|array
    {
        // Exact prefix so a later segment such as /widgets/fs-note cannot take fs:read.
        if ($path === '/api/v1/fs' || str_starts_with($path, '/api/v1/fs/')) {
            return 'fs' . ($write ? ':write' : ':read');
        }
        // Existing metrics:read tokens already called this path, and wakehub:read covers it too.
        if (!$write && preg_match('#^/api/v1/wakehub/devices/[^/]+/metrics$#', $path) === 1) {
            return ['metrics:read', 'wakehub:read'];
        }
        if ($path === '/api/v1/wakehub' || str_starts_with($path, '/api/v1/wakehub/')) {
            return 'wakehub' . ($write ? ':write' : ':read');
        }
        if ($path === '/api/v1/repos' || str_starts_with($path, '/api/v1/repos/')) {
            return 'repos' . ($write ? ':write' : ':read');
        }
        if (str_starts_with($path, '/api/v1/homeassistant/')) {
            return 'homeassistant' . ($write ? ':write' : ':read');
        }
        // /api/v1/alerts/phone belongs to alerts.
        if ($path === '/api/v1/phone' || str_starts_with($path, '/api/v1/phone/')) {
            return 'phone' . ($write ? ':write' : ':read');
        }
        if ($path === '/api/v1/opencode' || str_starts_with($path, '/api/v1/opencode/')) {
            return 'agents' . ($write ? ':write' : ':read');
        }
        if (preg_match('#/api/v1/settings/tool(?:/([a-z0-9_-]+))?/?$#', $path, $toolMatch) === 1) {
            return self::toolSettingsScope((string) ($toolMatch[1] ?? ''), $write);
        }
        if ($path === '/api/v1/health/workouts/dedupe' || $path === '/api/v1/health/workouts/restore' || $path === '/api/v1/health/workouts/dedupe-settings' || $path === '/api/v1/health/workouts/hidden') {
            return $write ? 'health:write' : 'health:read';
        }
        foreach (array_merge(self::HOMELAB, self::GUARDED, self::PRIVILEGED) as $area) {
            if ($area === 'fs' || $area === 'repos' || $area === 'phone') {
                continue;
            }
            if (str_contains($path, '/' . $area)) {
                return $area . ($write ? ':write' : ':read');
            }
        }
        if (str_contains($path, '/spotify/playback')) {
            return 'spotify:playback';
        }
        if (str_contains($path, '/api/v1/graph')) {
            return 'pages:' . ($write ? 'write' : 'read');
        }
        if (str_contains($path, '/api/v1/brief')) {
            return 'digest:' . ($write ? 'write' : 'read');
        }
        if ($path === '/api/weather' || $path === '/api/time' || $path === '/api/pings' || str_starts_with($path, '/api/pings/') || str_starts_with($path, '/api/v1/clock') || $path === '/api/clock' || str_starts_with($path, '/api/clock/')) {
            return 'widgets:' . ($write ? 'write' : 'read');
        }
        if ($path === '/api/cloudpad' || str_starts_with($path, '/api/cloudpad/')) {
            return 'clipboards:' . ($write ? 'write' : 'read');
        }
        $area = 'metrics';
        foreach (self::AREAS as $candidate) {
            if (str_contains($path, '/' . $candidate)) {
                $area = $candidate;
                break;
            }
        }
        if (str_contains($path, '/datapoints') || str_contains($path, '/habits')) {
            $area = 'metrics';
        }
        if (str_contains($path, '/widget') || str_contains($path, '/layout') || str_contains($path, '/realtime')) {
            $area = 'widgets';
        }
        if (str_contains($path, '/speech') || str_contains($path, '/features')) {
            $area = 'widgets';
        }
        return $area . ($write ? ':write' : ':read');
    }

    /**
     * Drawer settings use the same scope as that tool's own API.
     * Homelab is per service: any matching service scope opens the route,
     * and ToolSettings then filters fields the token cannot see.
     *
     * @return string|list<string>
     */
    public static function toolSettingsScope(string $tool, bool $write): string|array
    {
        $verb = $write ? 'write' : 'read';
        $tool = strtolower(trim($tool));
        if ($tool === 'homelab') {
            return array_map(static fn (string $id): string => $id . ':' . $verb, self::HOMELAB);
        }
        $area = match ($tool) {
            'health' => 'health',
            'fitness' => 'fitness',
            'spotify' => 'spotify',
            'wake' => 'wakehub',
            'house' => 'homeassistant',
            'money' => 'money',
            'todos' => 'todos',
            'pantry', 'meals' => 'pantry',
            'home' => 'home',
            'clock', 'feeds', 'settings' => 'widgets',
            'vault' => 'pages',
            'investing' => 'invest',
            'stocks' => 'stocks',
            'trips' => 'trips',
            'flights' => 'flights',
            'packages' => 'packages',
            'clipboards', 'cloudpad' => 'clipboards',
            'reddit' => 'reddit',
            'digest', 'brief' => 'digest',
            'projects' => 'projects',
            'handoffs' => 'handoffs',
            'calls' => 'calls',
            'videos' => 'videos',
            'agents', 'hermes' => 'agents',
            'repos' => 'repos',
            'location' => 'location',
            default => in_array($tool, self::AREAS, true) ? $tool : '',
        };
        if ($area === '') {
            return 'system:read';
        }

        return $area . ':' . $verb;
    }

    /**
     * @param list<string> $granted
     * @param string|list<string> $required
     */
    public static function allowsRequired(array $granted, string|array $required): bool
    {
        if (is_array($required)) {
            foreach ($required as $scope) {
                if (self::allows($granted, $scope)) {
                    return true;
                }
            }

            return false;
        }

        return self::allows($granted, $required);
    }

    public static function paletteWrite(string $action): ?string
    {
        return match ($action) {
            'add_todo', 'move_overdue_friday', 'undo_move' => 'todos:write',
            'save_note' => 'pages:write',
            default => null,
        };
    }

    /** Token and OAuth client edits stay on the browser session. */
    public static function sessionOnly(string $path): bool
    {
        return str_contains($path, '/api/v1/tokens')
            || str_contains($path, '/api/v1/oauth/clients')
            || str_contains($path, '/api/v1/hermes');
    }

    /**
     * @param list<string> $granted
     */
    public static function allows(array $granted, string $required): bool
    {
        if ($required === self::BULK) {
            return in_array(self::BULK, $granted, true);
        }
        if (self::isHomelab($required) || self::isGuarded($required) || self::isPrivileged($required)) {
            if (in_array($required, $granted, true)) {
                return true;
            }
            if (str_ends_with($required, ':read')) {
                $write = substr($required, 0, -5) . ':write';

                return in_array($write, $granted, true);
            }

            return false;
        }
        if (in_array($required, self::EXPLICIT, true)) {
            if (in_array($required, $granted, true)) {
                return true;
            }
            // Deploy can read status and the log. Read cannot deploy.
            return $required === 'system:read' && in_array('system:deploy', $granted, true);
        }
        if (in_array('*', $granted, true) || self::hasCore($granted, 'write')) {
            return true;
        }
        if (str_ends_with($required, ':read') && self::hasCore($granted, 'read')) {
            return true;
        }
        if (in_array($required, $granted, true)) {
            return true;
        }
        if ($required === 'spotify:read' && in_array('spotify:playback', $granted, true)) {
            return true;
        }
        // write implies read for the same area
        if (str_ends_with($required, ':read')) {
            $write = substr($required, 0, -5) . ':write';
            return in_array($write, $granted, true);
        }
        return false;
    }

    /**
     * Null scopes are a browser session and can read every entity.
     * audit:read can too. A narrower token is limited to the entities its areas cover.
     * Returns null when the caller is unrestricted, otherwise the entity names they may see.
     *
     * @param list<string>|null $granted
     * @return list<string>|null
     */
    public static function auditEntityAllow(?array $granted, ?string $entity): ?array
    {
        if ($entity !== null && !in_array($entity, self::AUDIT_ENTITIES, true)) {
            throw ValidationException::withFields(['entity' => 'Unknown entity type.']);
        }
        if ($granted === null || self::allows($granted, 'audit:read')) {
            return null;
        }
        $allow = [];
        if (self::allows($granted, 'money:read')) {
            $allow = array_merge($allow, self::MONEY_ENTITIES);
        }
        if (self::allows($granted, 'todos:read')) {
            $allow = array_merge($allow, self::TODO_ENTITIES);
        }
        if (self::allows($granted, 'projects:read')) {
            $allow = array_merge($allow, self::PROJECT_ENTITIES);
        }
        if (self::allows($granted, 'metrics:read')) {
            $allow = array_merge($allow, self::METRIC_ENTITIES);
        }
        if (self::allows($granted, 'shopping:read')) {
            $allow = array_merge($allow, self::SHOPPING_ENTITIES);
        }
        if (self::allows($granted, 'calls:read')) {
            $allow = array_merge($allow, self::CALL_ENTITIES);
        }
        if (self::allows($granted, 'pantry:read')) {
            $allow = array_merge($allow, self::PANTRY_ENTITIES);
        }
        if (self::allows($granted, 'spotify:read')) {
            $allow = array_merge($allow, self::SPOTIFY_ENTITIES);
        }
        if (self::allows($granted, 'digest:read')) {
            $allow = array_merge($allow, self::DIGEST_ENTITIES, self::BRIEF_ENTITIES);
        }
        if (self::allows($granted, 'health:read')) {
            $allow = array_merge($allow, self::HEALTH_ENTITIES);
        }
        if (self::allows($granted, 'fitness:read')) {
            $allow = array_merge($allow, self::FITNESS_ENTITIES);
        }
        if (self::allows($granted, 'strava:read')) {
            $allow[] = 'strava';
        }
        if (self::allows($granted, 'handoffs:read')) {
            $allow = array_merge($allow, self::HANDOFF_ENTITIES);
        }
        if (self::allows($granted, 'trips:read')) {
            $allow = array_merge($allow, self::TRIP_ENTITIES);
        }
        if (self::allows($granted, 'videos:read')) {
            $allow = array_merge($allow, self::VIDEO_ENTITIES);
        }
        if (self::allows($granted, 'findings:read')) {
            $allow = array_merge($allow, self::FINDING_ENTITIES);
        }
        if (self::allows($granted, 'stocks:read')) {
            $allow = array_merge($allow, self::STOCK_ENTITIES);
        }
        if (self::allows($granted, 'timers:read')) {
            $allow[] = 'timer';
        }
        if (self::allows($granted, 'alerts:read')) {
            $allow[] = 'alert';
        }
        if (self::allows($granted, 'notifications:read')) {
            $allow[] = 'notification';
        }
        if (self::allows($granted, 'calendar:read')) {
            $allow[] = 'calendar';
        }
        if (self::allows($granted, 'documents:read')) {
            $allow[] = 'document';
        }
        if (self::allows($granted, 'location:read')) {
            $allow[] = 'location';
        }
        if (self::allows($granted, 'automations:read')) {
            $allow[] = 'automation';
        }
        if (self::allows($granted, 'wakehub:read')) {
            $allow = array_merge($allow, ['wake_hub']);
        }
        foreach (self::HOMELAB as $area) {
            if (self::allows($granted, $area . ':read')) {
                $allow[] = $area;
            }
        }
        if (self::allows($granted, 'system:read')) {
            $allow = array_merge($allow, self::SYSTEM_ENTITIES);
        }
        if (self::allows($granted, 'assist:read')) {
            $allow[] = 'assist';
        }
        if (self::allows($granted, 'fs:read')) {
            $allow[] = 'fs';
        }
        if (self::allows($granted, 'repos:read')) {
            $allow[] = 'repos';
        }
        if (self::allows($granted, 'homeassistant:read')) {
            $allow[] = 'home_assistant';
        }
        if ($entity !== null && !in_array($entity, $allow, true)) {
            throw new ForbiddenException('This token cannot read that audit entity.');
        }
        return $allow;
    }

    /**
     * A token issued as full read or full write lists every core area.
     * Those tokens keep that reach when a new area is added.
     *
     * @param list<string> $granted
     */
    private static function hasCore(array $granted, string $verb): bool
    {
        foreach (self::CORE as $area) {
            if (!in_array($area . ':' . $verb, $granted, true)) {
                return false;
            }
        }
        return true;
    }
}
