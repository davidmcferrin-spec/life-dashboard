<?php

declare(strict_types=1);

namespace Dashboard\Api\V1;

use Dashboard\Project\KanbanBoard;
use Dashboard\Router\Router;
use Dashboard\Support\NotFoundException;
use Dashboard\Support\ValidationException;
use Dashboard\Tracking\Services;

/** Project hubs and the todo board. Writes are audited by ApiRunner. */
final class ProjectApi
{
    public function __construct(
        private readonly ApiRunner $runner,
        private readonly Services $svc,
    ) {}

    public function register(Router $r): void
    {
        $r->get('/api/v1/projects', fn () => $this->run(fn (int $u) => $this->svc->projects->list($u)));
        $r->post('/api/v1/projects', fn () => $this->run(fn (int $u) => $this->svc->projects->create($u, $this->runner->body()), 201, true));
        $r->get('/api/v1/projects/slug/{slug}', fn (array $p) => $this->run(fn (int $u) => $this->svc->projects->getBySlug($u, (string) ($p['slug'] ?? ''))));
        $r->get('/api/v1/projects/{id}', fn (array $p) => $this->run(fn (int $u) => $this->svc->projects->get($u, self::id($p, 'project'))));
        $r->post('/api/v1/projects/{id}', fn (array $p) => $this->run(
            fn (int $u) => $this->svc->projects->update($u, self::id($p, 'project'), $this->runner->body()),
            200,
            true
        ));
        $r->post('/api/v1/projects/{id}/delete', fn (array $p) => $this->run(function (int $u) use ($p): array {
            $this->svc->projects->delete($u, self::id($p, 'project'), self::confirm($this->runner->body()));

            return ['ok' => true];
        }, 200, true));
        $r->post('/api/v1/projects/{id}/links', fn (array $p) => $this->run(
            fn (int $u) => $this->svc->projects->addLink($u, self::id($p, 'project'), $this->runner->body()),
            201,
            true
        ));
        $r->post('/api/v1/projects/{id}/links/{linkId}', fn (array $p) => $this->run(
            fn (int $u) => $this->svc->projects->updateLink(
                $u,
                self::id($p, 'project'),
                self::linkId($p),
                $this->runner->body()
            ),
            200,
            true
        ));
        $r->post('/api/v1/projects/{id}/links/{linkId}/delete', fn (array $p) => $this->run(function (int $u) use ($p): array {
            return $this->svc->projects->removeLink(
                $u,
                self::id($p, 'project'),
                self::linkId($p),
                self::confirm($this->runner->body())
            );
        }, 200, true));

        $r->get('/api/v1/todos/board', fn () => $this->run(fn (int $u) => $this->board($u)));
        $r->post('/api/v1/todos/items/{id}/move', fn (array $p) => $this->run(
            fn (int $u) => $this->move($u, self::id($p, 'task')),
            200,
            true
        ));
    }

    /**
     * @return array<string, mixed>
     */
    public function board(int $userId): array
    {
        $group = strtolower(trim((string) ($_GET['group'] ?? 'status')));
        if ($group !== 'status' && $group !== 'project') {
            throw ValidationException::withFields(['group' => 'Group must be status or project.']);
        }
        $projectId = null;
        $projectMode = 'all';
        if (isset($_GET['project_id']) && $_GET['project_id'] !== '') {
            if ((string) $_GET['project_id'] === 'none') {
                $projectMode = 'none';
            } else {
                $projectId = KanbanBoard::projectId($_GET['project_id']);
                $projectMode = 'id';
            }
        }
        $project = isset($_GET['project']) ? trim((string) $_GET['project']) : '';
        if ($project !== '' && $projectMode === 'all') {
            $projectMode = 'name';
        }
        if (mb_strlen($project) > 120) {
            throw ValidationException::withFields(['project' => 'Project must be 120 characters or less.']);
        }
        $listId = isset($_GET['list_id']) && $_GET['list_id'] !== '' ? (int) $_GET['list_id'] : 0;
        if ($listId < 0) {
            $listId = 0;
        }
        $name = $project;
        $slug = $project;
        if ($projectMode === 'id' && $projectId !== null) {
            $match = $this->svc->projects->match($userId, $projectId);
            $name = $match['name'];
            $slug = $match['slug'];
        }
        $items = $this->svc->todos->boardItems($userId, [
            'mode'       => $projectMode,
            'project_id' => $projectId ?? 0,
            'name'       => $name,
            'slug'       => $slug,
            'list_id'    => $listId,
        ]);
        $payload = [
            'group'    => $group,
            'projects' => $this->svc->projects->options($userId),
            'statuses' => array_map(
                static fn (string $status): array => ['status' => $status, 'label' => KanbanBoard::LABELS[$status]],
                KanbanBoard::STATUSES
            ),
        ];
        if ($group === 'project') {
            $payload['lanes'] = KanbanBoard::lanes($items);
        } else {
            $payload['columns'] = KanbanBoard::columns($items);
        }

        return $payload;
    }

    /**
     * @return array{todo: array<string, mixed>}
     */
    public function move(int $userId, int $todoId): array
    {
        $body = $this->runner->body();
        $sort = array_key_exists('sort_order', $body) ? $body['sort_order'] : null;
        $changes = KanbanBoard::changes(
            $body['status'] ?? '',
            array_key_exists('project_id', $body),
            $body['project_id'] ?? null,
            $sort,
            array_key_exists('project', $body) ? $body['project'] : null
        );
        if (array_key_exists('project_id', $changes) && $changes['project_id'] !== null) {
            $changes['project'] = $this->svc->projects->nameForAssignment(
                $userId,
                (int) $changes['project_id']
            );
        }

        return ['todo' => $this->svc->todos->applyBoardMove($userId, $todoId, $changes)];
    }

    /**
     * @param callable(int): array<string, mixed> $fn
     */
    private function run(callable $fn, int $status = 200, bool $mutating = false): void
    {
        $this->runner->run($fn, $status, $mutating);
    }

    /**
     * @param array<string, mixed> $body
     */
    private static function confirm(array $body): bool
    {
        return \Dashboard\Project\ProjectInput::confirm($body['confirm'] ?? false);
    }

    /**
     * @param array<string, string> $params
     */
    private static function id(array $params, string $noun): int
    {
        $id = filter_var($params['id'] ?? null, FILTER_VALIDATE_INT);
        if ($id === false || $id < 1) {
            throw new NotFoundException('That ' . $noun . ' was not found.');
        }

        return $id;
    }

    /**
     * @param array<string, string> $params
     */
    private static function linkId(array $params): int
    {
        $id = filter_var($params['linkId'] ?? null, FILTER_VALIDATE_INT);
        if ($id === false || $id < 1) {
            throw new NotFoundException('That link was not found.');
        }

        return $id;
    }
}
