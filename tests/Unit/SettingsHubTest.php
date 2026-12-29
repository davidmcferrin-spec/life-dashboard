<?php

declare(strict_types=1);

namespace Dashboard\Tests\Unit;

use Dashboard\Settings\SettingsHub;
use Dashboard\Settings\ToolSettings;
use PHPUnit\Framework\TestCase;

final class SettingsHubTest extends TestCase
{
    public function testHubGroupsMatchTheSettingsScreen(): void
    {
        $titles = array_column(SettingsHub::sections(true), 'title');
        self::assertSame([
            'You and this app',
            'AI and access',
            'Finance',
            'Health',
            'Servers and home',
            'Travel and weather',
        ], $titles);
        $hub = (string) file_get_contents(VIEWS_DIR . '/settings.php');
        self::assertStringContainsString('Find a setting', $hub);
        self::assertStringContainsString('id="settings-find"', $hub);
        $nav = (string) file_get_contents(VIEWS_DIR . '/settings/_shell-top.php');
        self::assertStringNotContainsString('settings-rail', $nav);
        self::assertFileDoesNotExist(VIEWS_DIR . '/settings/money.php');
        self::assertFileDoesNotExist(VIEWS_DIR . '/settings/investing.php');
        self::assertFileDoesNotExist(VIEWS_DIR . '/settings/stocks.php');
    }

    public function testDrawerAndHubShareTodoAndHealthFields(): void
    {
        $todo = ToolSettings::fields('todos');
        $names = array_column($todo, 'name');
        self::assertContains('default_list', $names);
        self::assertContains('start_view', $names);
        self::assertContains('show_overdue_home', $names);
        $health = ToolSettings::fields('health');
        self::assertContains('goal_steps', array_column($health, 'name'));
        $src = (string) file_get_contents(SRC_DIR . '/Settings/ToolSettings.php');
        self::assertStringContainsString('HealthDisplay', $src);
        self::assertStringContainsString('KEY_TODO_WIDGET_LIST_ID', $src);
        self::assertStringContainsString('todo_start_view', $src);
        self::assertContains('search_engine', array_column(ToolSettings::fields('home'), 'name'));
        self::assertNotSame([], ToolSettings::fields('money'));
        self::assertNotSame([], ToolSettings::fields('clock'));
        self::assertSame(['Weather'], array_column(SettingsHub::search('weather', true), 'label'));
    }
}
