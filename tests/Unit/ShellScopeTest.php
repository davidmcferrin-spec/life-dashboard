<?php

declare(strict_types=1);

namespace Dashboard\Tests\Unit;

use Dashboard\Api\V1\Scope;
use Dashboard\Settings\ToolSettings;
use PHPUnit\Framework\TestCase;

final class ShellScopeTest extends TestCase
{
    public function testHealthToolSettingsRequireHealthScopes(): void
    {
        self::assertSame('health:read', Scope::forPath('/api/v1/settings/tool/health', false));
        self::assertSame('health:write', Scope::forPath('/api/v1/settings/tool/health', true));
        self::assertFalse(Scope::allows(['*'], 'health:write'));
        self::assertFalse(Scope::allows(['life:write'], 'health:write'));
        self::assertFalse(Scope::allows(['write'], 'health:write'));
        self::assertTrue(Scope::allows(['health:write'], 'health:write'));
        self::assertSame('health:write', Scope::forPath('/api/v1/health/workouts/dedupe', true));
        self::assertSame('health:write', Scope::forPath('/api/v1/health/workouts/restore', true));
        self::assertSame('health:read', Scope::forPath('/api/v1/health/workouts/dedupe-settings', false));
        self::assertSame('health:write', Scope::forPath('/api/v1/health/workouts/dedupe-settings', true));
        self::assertFalse(Scope::allows(['health:read'], 'health:write'));
        self::assertSame('todos:read', Scope::forPath('/api/v1/settings/tool/todos', false));
        self::assertSame('fitness:read', Scope::forPath('/api/v1/settings/tool/fitness', false));
        self::assertSame('fitness:write', Scope::forPath('/api/v1/settings/tool/fitness', true));
        self::assertFalse(Scope::allows(['*'], 'fitness:write'));
        self::assertSame('spotify:read', Scope::forPath('/api/v1/settings/tool/spotify', false));
        self::assertSame('wakehub:write', Scope::forPath('/api/v1/settings/tool/wake', true));
        self::assertSame('homeassistant:read', Scope::forPath('/api/v1/settings/tool/house', false));
        self::assertSame('homeassistant:write', Scope::forPath('/api/v1/settings/tool/house', true));
        self::assertFalse(Scope::allows(['system:read'], 'homeassistant:write'));
        self::assertFalse(Scope::allows(['*'], 'homeassistant:write'));
        self::assertSame('money:read', Scope::forPath('/api/v1/settings/tool/money', false));
        self::assertSame('pantry:write', Scope::forPath('/api/v1/settings/tool/meals', true));
        self::assertSame('home:read', Scope::forPath('/api/v1/settings/tool/home', false));
        self::assertSame('widgets:write', Scope::forPath('/api/v1/settings/tool/clock', true));
        self::assertSame('pages:read', Scope::forPath('/api/v1/settings/tool/vault', false));
        $homelab = Scope::forPath('/api/v1/settings/tool/homelab', false);
        self::assertIsArray($homelab);
        self::assertContains('unraid:read', $homelab);
        self::assertContains('jellyfin:read', $homelab);
        self::assertFalse(Scope::allowsRequired(['*'], $homelab));
        self::assertFalse(Scope::allowsRequired(['life:read'], $homelab));
        self::assertTrue(Scope::allowsRequired(['unraid:read'], $homelab));
        self::assertNotSame('life:read', Scope::forPath('/api/v1/settings/tool/spotify', false));
        self::assertNotSame('life:write', Scope::forPath('/api/v1/settings/tool/wake', true));
    }

    public function testPaletteActionsNameTheirWriteScopes(): void
    {
        self::assertSame('todos:write', Scope::paletteWrite('add_todo'));
        self::assertSame('todos:write', Scope::paletteWrite('move_overdue_friday'));
        self::assertSame('pages:write', Scope::paletteWrite('save_note'));
        self::assertNull(Scope::paletteWrite('open_todos'));
        self::assertFalse(Scope::allows(['search:write'], 'todos:write'));
        self::assertFalse(Scope::allows(['search:write'], 'pages:write'));
    }

    public function testDrawersExposeHubFieldsBeyondTodosHealthAndHome(): void
    {
        foreach (['money', 'clock', 'fitness', 'spotify', 'wake'] as $tool) {
            self::assertNotSame([], ToolSettings::fields($tool), $tool);
        }
        self::assertContains('stale_hours', array_column(ToolSettings::fields('money'), 'name'));
        self::assertContains('timezone', array_column(ToolSettings::fields('clock'), 'name'));
        self::assertContains('days_per_week', array_column(ToolSettings::fields('fitness'), 'name'));
        self::assertContains('like_on_thumbs_up', array_column(ToolSettings::fields('spotify'), 'name'));
        self::assertContains('clock_format', array_column(ToolSettings::fields('home'), 'name'));
        self::assertContains('append_only_pages', array_column(ToolSettings::fields('vault'), 'name'));
        self::assertContains('mcp_caller_limit', array_column(ToolSettings::fields('vault'), 'name'));
        $js = (string) file_get_contents(ROOT_DIR . '/public/assets/js/glass-shell.js');
        self::assertStringContainsString("escapeHtml(field.name)", $js);
        self::assertStringContainsString('tool-settings-save', $js);
        self::assertStringContainsString('paletteSeq', $js);
        $close = (string) file_get_contents(VIEWS_DIR . '/partials/glass-shell-close.php');
        self::assertStringContainsString('role="dialog"', $close);
        self::assertStringContainsString('aria-labelledby="tool-settings-title"', $close);
        $brief = (string) file_get_contents(ROOT_DIR . '/public/assets/js/home-briefing.js');
        self::assertStringNotContainsString('location.reload', $brief);
        $api = (string) file_get_contents(SRC_DIR . '/Api/V1/ShellApi.php');
        self::assertStringContainsString('FactAccess::token', $api);
        self::assertStringContainsString('grantedScopes()', $api);
    }

    public function testThePhoneScopeIsItsOwnPathOnly(): void
    {
        self::assertSame('phone:read', Scope::forPath('/api/v1/phone', false));
        self::assertSame('phone:write', Scope::forPath('/api/v1/phone/tap', true));
        self::assertSame('alerts:read', Scope::forPath('/api/v1/alerts/phone', false));
        self::assertTrue(Scope::allows(['phone:write'], 'phone:read'));
        self::assertFalse(Scope::allows(['*'], 'phone:write'));
        self::assertFalse(Scope::allows(['phone:write'], 'location:read'));
        self::assertFalse(Scope::allows(['phone:write'], 'pages:write'));
    }
}
