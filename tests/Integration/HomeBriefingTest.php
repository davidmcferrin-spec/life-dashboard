<?php

declare(strict_types=1);

namespace Dashboard\Tests\Integration;

use Dashboard\Home\HomeBriefing;
use Dashboard\Settings\PreferenceService;
use Dashboard\Settings\ToolSettings;
use Dashboard\Shell\Palette;
use Dashboard\Todo\TodoService;

final class HomeBriefingTest extends PgsqlTestCase
{
    private int $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->migrate();
        $this->db->execute(
            'INSERT INTO users (username, email, password_hash, is_admin) VALUES (?, ?, ?, ?)',
            ['brief', 'brief@example.com', 'h', 1]
        );
        $this->user = (int) $this->db->lastInsertId();
    }

    public function testEmptySourcesStayEmptyAndNeverInventCards(): void
    {
        $brief = HomeBriefing::fromDatabase($this->db)->assemble($this->user, true);
        self::assertArrayHasKey('greeting', $brief);
        self::assertIsArray($brief['needs']);
        self::assertIsArray($brief['coming']);
        self::assertNull($brief['trip']);
        self::assertTrue($brief['money'] === null || is_array($brief['money']));
        self::assertIsArray($brief['servers']);
        self::assertTrue($brief['playing'] === null || is_array($brief['playing']));
        self::assertStringNotContainsString('sample', strtolower(json_encode($brief, JSON_THROW_ON_ERROR)));
        $coming = json_encode($brief['coming'], JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('AA100', $coming);
        self::assertStringNotContainsString('UA500', $coming);
        self::assertStringNotContainsString('DL200', $coming);
        foreach ($brief['coming'] as $row) {
            self::assertDoesNotMatchRegularExpression('/\d{4}-\d{2}-\d{2}/', (string) ($row['when'] ?? ''));
        }
    }

    public function testOverdueTodosAppearInNeedsYou(): void
    {
        $todos = TodoService::fromDatabase($this->db);
        $todos->agentCreate($this->user, [
            'title' => 'Renew the car tag',
            'due_date' => '2020-01-01',
        ]);
        $brief = HomeBriefing::fromDatabase($this->db)->assemble($this->user, false);
        self::assertGreaterThan(0, $brief['needs_count']);
        $kinds = array_column($brief['needs'], 'kind');
        self::assertContains('todos', $kinds);
        self::assertContains('todos', $brief['sources']);
    }

    public function testTodoDrawerAndHubShareTheSamePreference(): void
    {
        $tool = new ToolSettings($this->db);
        $saved = $tool->save($this->user, 'todos', [
            'start_view' => 'board',
            'show_overdue_home' => false,
            'remind_morning' => true,
            'default_list' => '3',
        ]);
        self::assertSame('board', $saved['values']['start_view']);
        self::assertFalse($saved['values']['show_overdue_home']);
        $prefs = new PreferenceService($this->db);
        self::assertSame('board', $prefs->get($this->user, 'todo_start_view'));
        self::assertSame('0', $prefs->get($this->user, 'todo_show_overdue_home'));
        self::assertSame('3', $prefs->get($this->user, PreferenceService::KEY_TODO_WIDGET_LIST_ID));
        $again = $tool->get($this->user, 'todos');
        self::assertSame($saved['values'], $again['values']);
        self::assertSame('/settings/todos', $again['href']);
    }

    public function testPaletteSearchFindsPagesAndCanAddATodo(): void
    {
        $palette = Palette::fromDatabase($this->db);
        $found = $palette->query($this->user, 'todos', \Dashboard\Assist\FactAccess::session(false), false);
        $labels = array_column($found['goto'], 'label');
        self::assertContains('Todos', $labels);
        $asked = $palette->query($this->user, "what's overdue in todos", \Dashboard\Assist\FactAccess::session(false), false);
        self::assertContains('Todos', array_column($asked['goto'], 'label'));
        self::assertNotSame([], $found['actions']);
        $added = $palette->act($this->user, ['id' => 'add_todo', 'title' => 'Pack for tomorrow']);
        self::assertTrue($added['ok']);
        self::assertSame('/todos', $added['href']);
        $listed = TodoService::fromDatabase($this->db)->agentList($this->user, ['status' => 'open', 'limit' => 20]);
        $titles = array_column($listed, 'title');
        self::assertContains('Pack for tomorrow', $titles);
    }

    public function testTheFeedRendersTheSamePanelsAsThePage(): void
    {
        $svc = \Dashboard\Tracking\Services::fromDatabase($this->db);
        $list = (int) $svc->shopping->lists($this->user)[0]['id'];
        $item = (int) $svc->shopping->addItems($this->user, $list, ['2 lb <b>rice</b>'], 'user')[0]['id'];
        $render = fn (): string => \Dashboard\Home\HomeView::html(HomeBriefing::fromDatabase($this->db)->assemble($this->user, true));

        $html = $render();
        foreach (['hero', 'needs', 'coming', 'notes', 'shopping'] as $key) {
            self::assertStringContainsString('data-live="' . $key . '"', $html);
        }
        self::assertStringContainsString('data-shop="' . $item . '"', $html);
        self::assertStringNotContainsString('<b>rice</b>', $html);

        $svc->shopping->checkItem($this->user, $item, true);
        self::assertStringNotContainsString('data-shop="' . $item . '"', $render());
    }
}
