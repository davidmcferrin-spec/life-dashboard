<?php

declare(strict_types=1);

namespace Dashboard\Tests\Unit;

use Dashboard\Api\V1\ApiRunner;
use Dashboard\Api\V1\Scope;
use Dashboard\Audit\AgentPresence;
use Dashboard\Project\KanbanBoard;
use Dashboard\Project\ProjectHub;
use Dashboard\Project\ProjectInput;
use Dashboard\Support\ForbiddenException;
use Dashboard\Support\ValidationException;
use PHPUnit\Framework\TestCase;

final class ProjectHubTest extends TestCase
{
    public function testProjectScopeIsItsOwnArea(): void
    {
        self::assertContains('projects', Scope::AREAS);
        self::assertSame('projects:read', Scope::forPath('/api/v1/projects', false));
        self::assertSame('projects:write', Scope::forPath('/api/v1/projects/4/links', true));
        self::assertSame('todos:read', Scope::forPath('/api/v1/todos/board', false));
        self::assertSame('todos:write', Scope::forPath('/api/v1/todos/items/9/move', true));
        self::assertSame(['projects:read', 'projects:write'], Scope::normalize(['projects:read', 'projects:write']));
        self::assertTrue(Scope::allows(['projects:write'], 'projects:read'));
        self::assertFalse(Scope::allows(['todos:read', 'todos:write'], 'projects:read'));
        self::assertFalse(Scope::allows(['projects:read'], 'todos:read'));
        self::assertSame(['project'], Scope::auditEntityAllow(['projects:read'], 'project'));
        self::assertSame('project', ApiRunner::entityFromPath('/api/v1/projects/4/links/2'));
        self::assertSame('todo', ApiRunner::entityFromPath('/api/v1/todos/items/9/move'));
        self::assertSame(4, ApiRunner::entityIdFromPath('/api/v1/projects/4/delete'));
        self::assertSame(8, ApiRunner::entityIdFromPayload(['project' => ['id' => 8]]));
        try {
            Scope::auditEntityAllow(['projects:read'], 'todo');
            self::fail('a projects token cannot read todo audit rows');
        } catch (ForbiddenException $e) {
            self::assertStringContainsString('cannot read', $e->getMessage());
        }
    }

    public function testPresenceNamesProjectTools(): void
    {
        $row = AgentPresence::describe([
            'id' => 2,
            'actor' => 'ai',
            'tool' => 'create_project',
            'action' => 'POST',
            'resource' => '/api/v1/projects',
            'detail' => ['token_name' => 'Planner'],
            'created_at' => '2026-12-17 18:00:00',
        ]);
        self::assertNotNull($row);
        self::assertSame('Projects', $row['area']);
        self::assertSame('create_project', $row['tool']);
    }

    public function testLinkRulesKeepPointers(): void
    {
        self::assertSame('life-dashboard', ProjectInput::slug('Life Dashboard'));
        self::assertSame('https://github.com/acme/life-dashboard', ProjectInput::github('acme/life-dashboard'));
        self::assertSame('https://github.com/acme/life-dashboard', ProjectInput::github('https://github.com/acme/life-dashboard'));
        self::assertSame('/Work/Life Dashboard', ProjectInput::dropboxPath('/Work/Life Dashboard'));
        self::assertSame('https://example.com/notes', ProjectInput::url('https://example.com/notes'));
        self::assertSame('Ship the board', ProjectInput::snippet(" Ship the board \n"));

        foreach ([
            ['github', 'https://gitlab.com/acme/app', 'target'],
            ['github', 'https://user:token@github.com/acme/app', 'target'],
            ['github', 'https://github.com/acme/app?access_token=secret', 'target'],
            ['dropbox', 'https://www.dropbox.com/home/Work', 'target'],
            ['dropbox', '/Work/../Secrets', 'target'],
            ['link', 'javascript:alert(1)', 'target'],
        ] as [$kind, $value, $field]) {
            try {
                if ($kind === 'github') {
                    ProjectInput::github($value);
                } elseif ($kind === 'dropbox') {
                    ProjectInput::dropboxPath($value);
                } else {
                    ProjectInput::url($value);
                }
                self::fail($value . ' should be rejected');
            } catch (ValidationException $e) {
                self::assertArrayHasKey($field, $e->fields());
            }
        }
    }

    public function testHubShowsPointersAndTheSameTodos(): void
    {
        $hub = ProjectHub::present(
            ['id' => 3, 'name' => 'Life Dashboard', 'slug' => 'life-dashboard', 'summary' => 'Home'],
            [
                ['id' => 1, 'kind' => 'github', 'label' => 'acme/life-dashboard', 'target' => 'https://github.com/acme/life-dashboard', 'ref_id' => null],
                ['id' => 2, 'kind' => 'vault', 'label' => 'Coding Rules', 'target' => null, 'ref_id' => 62],
                ['id' => 3, 'kind' => 'dropbox', 'label' => '/Work/Life Dashboard', 'target' => '/Work/Life Dashboard', 'ref_id' => null],
                ['id' => 4, 'kind' => 'snippet', 'label' => 'Note', 'target' => 'Keep the board on the todo row.', 'ref_id' => null],
            ],
            [
                ['id' => 9, 'title' => 'Add the board', 'status' => 'open', 'list_id' => 1, 'list_name' => 'Work', 'due_date' => null, 'project_id' => 3],
            ]
        );

        self::assertSame('/projects/life-dashboard', $hub['href']);
        self::assertSame('https://github.com/acme/life-dashboard', $hub['sections']['github'][0]['href']);
        self::assertStringEndsWith('/brain?page=62', $hub['sections']['vault'][0]['href']);
        self::assertNull($hub['sections']['dropbox'][0]['href']);
        self::assertSame('/Work/Life Dashboard', $hub['sections']['dropbox'][0]['target']);
        self::assertSame('Keep the board on the todo row.', $hub['sections']['snippet'][0]['target']);
        self::assertArrayNotHasKey('body', $hub['sections']['vault'][0]);
        self::assertSame(9, $hub['todos'][0]['id']);
        self::assertSame('open', $hub['todos'][0]['status']);
        self::assertSame(1, $hub['open_todos']);
    }

    public function testBoardGroupsByStatusAndProject(): void
    {
        $items = [
            ['id' => 1, 'title' => 'Open', 'status' => 'open', 'sort_order' => 2, 'project' => 'Hub', 'project_id' => 4],
            ['id' => 2, 'title' => 'Earlier', 'status' => 'open', 'sort_order' => 1, 'project' => 'Hub', 'project_id' => 4],
            ['id' => 3, 'title' => 'Done', 'status' => 'completed', 'sort_order' => 0, 'project' => null, 'project_id' => null],
            ['id' => 4, 'title' => 'Filed', 'status' => 'archived', 'sort_order' => 0, 'project' => 'Notes', 'project_id' => null],
        ];
        $columns = KanbanBoard::columns($items);
        self::assertSame(['open', 'completed', 'archived'], array_column($columns, 'status'));
        self::assertSame([2, 1], array_column($columns[0]['items'], 'id'));
        self::assertSame([3], array_column($columns[1]['items'], 'id'));
        self::assertSame([4], array_column($columns[2]['items'], 'id'));

        $lanes = KanbanBoard::lanes($items);
        self::assertSame(['Hub', 'Notes', 'Unassigned'], array_column($lanes, 'label'));
        self::assertSame(4, $lanes[0]['project_id']);
        self::assertNull($lanes[2]['project_id']);
        self::assertSame([2, 1], array_column($lanes[0]['columns'][0]['items'], 'id'));
    }

    public function testStatusMovesStayOnTheTodoRow(): void
    {
        self::assertSame(
            ['status' => 'completed', 'sort_order' => 1],
            KanbanBoard::changes('done', false, null, 1)
        );
        self::assertSame(
            ['status' => 'open', 'project_id' => 4],
            KanbanBoard::changes('active', true, 4, null)
        );
        self::assertSame(
            ['status' => 'archived', 'project_id' => null],
            KanbanBoard::changes('archived', true, null, null)
        );
        try {
            KanbanBoard::changes('later', false, null, null);
            self::fail('unknown status');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('status', $e->fields());
        }
    }
}
