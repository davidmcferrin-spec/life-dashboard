<?php

declare(strict_types=1);

namespace Dashboard\Tests\Unit;

use Dashboard\Settings\SettingsHub;
use Dashboard\Shell\NavMap;
use PHPUnit\Framework\TestCase;

final class PaletteCatalogTest extends TestCase
{
    public function testPaletteCanReachPagesAndSettings(): void
    {
        $pages = NavMap::pages(true);
        $labels = array_column($pages, 'label');
        self::assertContains('Todos', $labels);
        self::assertContains('Vault', $labels);
        $settings = SettingsHub::search('weather', true);
        self::assertNotSame([], $settings);
        self::assertSame('/settings/weather', $settings[0]['href']);
        self::assertSame(['Weather'], array_column($settings, 'label'));
        $todoSettings = SettingsHub::search('todo', false);
        self::assertNotSame([], $todoSettings);
    }

    public function testPaletteActionsNameExistingMcpTools(): void
    {
        $src = (string) file_get_contents(SRC_DIR . '/Shell/Palette.php');
        foreach (['create_todo', 'write_page', 'update_todo', 'list_todos'] as $tool) {
            self::assertStringContainsString("'" . $tool . "'", $src);
        }
        foreach (['add_todo', 'save_note', 'move_overdue_friday', 'open_todos'] as $id) {
            self::assertStringContainsString("'" . $id . "'", $src);
        }
        $js = (string) file_get_contents(ROOT_DIR . '/public/assets/js/glass-shell.js');
        self::assertStringContainsString('/api/v1/search/palette', $js);
        self::assertStringContainsString('Escape', $js);
        self::assertStringContainsString('ArrowDown', $js);
        self::assertStringContainsString('SpeechRecognition', $js);
    }
}
