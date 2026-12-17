<?php

declare(strict_types=1);

namespace Dashboard\Project;

use Dashboard\DB\Database;
use Dashboard\Support\NotFoundException;
use Dashboard\Support\ValidationException;

/** Per-user project hubs. Linked resources stay where they are. */
final class ProjectService
{
    public function __construct(private readonly Database $db) {}

    /**
     * @return array{projects: list<array<string, mixed>>}
     */
    public function list(int $userId): array
    {
        $rows = $this->db->fetchAll(
            'SELECT p.*,
                    (SELECT COUNT(*) FROM project_links l WHERE l.project_id = p.id) AS link_count,
                    (SELECT COUNT(*)
                       FROM user_todo_items i
                       JOIN user_todo_lists tl ON tl.id = i.list_id
                      WHERE tl.user_id = p.user_id
                        AND i.status = \'open\'
                        AND (
                            i.project_id = p.id
                            OR (
                                i.project_id IS NULL
                                AND (lower(i.project) = lower(p.name) OR lower(i.project) = lower(p.slug))
                            )
                        )
                    ) AS open_todos
               FROM projects p
              WHERE p.user_id = ?
              ORDER BY p.sort_order ASC, p.name ASC',
            [$userId]
        );
        $out = [];
        foreach ($rows as $row) {
            $summary = $row['summary'] ?? null;
            $out[] = [
                'id'         => (int) $row['id'],
                'name'       => (string) $row['name'],
                'slug'       => (string) $row['slug'],
                'summary'    => is_string($summary) && $summary !== '' ? $summary : null,
                'href'       => '/projects/' . rawurlencode((string) $row['slug']),
                'link_count' => (int) $row['link_count'],
                'open_todos' => (int) $row['open_todos'],
            ];
        }

        return ['projects' => $out];
    }

    /**
     * @return list<array{id: int, name: string, slug: string}>
     */
    public function options(int $userId): array
    {
        $rows = $this->db->fetchAll(
            'SELECT id, name, slug FROM projects WHERE user_id = ? ORDER BY sort_order ASC, name ASC',
            [$userId]
        );
        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'id'   => (int) $row['id'],
                'name' => (string) $row['name'],
                'slug' => (string) $row['slug'],
            ];
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function create(int $userId, array $input): array
    {
        $name = ProjectInput::name($input['name'] ?? null);
        $summary = array_key_exists('summary', $input) ? ProjectInput::summary($input['summary']) : null;
        $this->assertUniqueName($userId, $name, null);
        $slug = $this->uniqueSlug($userId, ProjectInput::slug($name), null);
        $now = $this->stamp();
        $sort = (int) $this->db->fetchScalar(
            'SELECT COALESCE(MAX(sort_order), -1) + 1 FROM projects WHERE user_id = ?',
            [$userId]
        );
        $id = (int) $this->db->fetchScalar(
            'INSERT INTO projects (user_id, name, slug, summary, sort_order, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?)
             RETURNING id',
            [$userId, $name, $slug, $summary, $sort, $now, $now]
        );

        return $this->get($userId, $id);
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function update(int $userId, int $id, array $input): array
    {
        $row = $this->row($userId, $id);
        $name = array_key_exists('name', $input) ? ProjectInput::name($input['name']) : (string) $row['name'];
        $summary = array_key_exists('summary', $input) ? ProjectInput::summary($input['summary']) : ($row['summary'] !== null ? (string) $row['summary'] : null);
        if ($name !== (string) $row['name']) {
            $this->assertUniqueName($userId, $name, $id);
        }
        $slug = (string) $row['slug'];
        if ($name !== (string) $row['name']) {
            $slug = $this->uniqueSlug($userId, ProjectInput::slug($name), $id);
        }
        $this->db->execute(
            'UPDATE projects SET name = ?, slug = ?, summary = ?, updated_at = ? WHERE id = ? AND user_id = ?',
            [$name, $slug, $summary, $this->stamp(), $id, $userId]
        );
        if ($name !== (string) $row['name']) {
            $this->db->execute(
                'UPDATE user_todo_items SET project = ?
                  WHERE project_id = ?
                    AND list_id IN (SELECT id FROM user_todo_lists WHERE user_id = ?)',
                [$name, $id, $userId]
            );
        }

        return $this->get($userId, $id);
    }

    public function delete(int $userId, int $id, bool $confirm): void
    {
        if (!$confirm) {
            throw ValidationException::withFields(['confirm' => 'Pass confirm true to delete this project.']);
        }
        $this->row($userId, $id);
        $gone = $this->db->execute('DELETE FROM projects WHERE id = ? AND user_id = ?', [$id, $userId]);
        if ($gone < 1) {
            throw new NotFoundException('That project was not found.');
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function get(int $userId, int $id): array
    {
        return $this->hub($this->row($userId, $id), $userId);
    }

    /**
     * @return array<string, mixed>
     */
    public function getBySlug(int $userId, string $slug): array
    {
        $slug = trim($slug);
        if ($slug === '' || preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $slug) !== 1) {
            throw new NotFoundException('That project was not found.');
        }
        $row = $this->db->fetchOne(
            'SELECT * FROM projects WHERE user_id = ? AND slug = ?',
            [$userId, $slug]
        );
        if ($row === null) {
            throw new NotFoundException('That project was not found.');
        }

        return $this->hub($row, $userId);
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function addLink(int $userId, int $projectId, array $input): array
    {
        $this->row($userId, $projectId);
        $fields = $this->linkFields($userId, $input, null);
        $sort = (int) $this->db->fetchScalar(
            'SELECT COALESCE(MAX(sort_order), -1) + 1 FROM project_links WHERE project_id = ?',
            [$projectId]
        );
        $now = $this->stamp();
        $id = (int) $this->db->fetchScalar(
            'INSERT INTO project_links (project_id, kind, label, target, ref_id, sort_order, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)
             RETURNING id',
            [$projectId, $fields['kind'], $fields['label'], $fields['target'], $fields['ref_id'], $sort, $now, $now]
        );
        $this->touch($userId, $projectId);

        return ['link' => $this->linkRow($userId, $projectId, $id), 'project' => $this->get($userId, $projectId)];
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function updateLink(int $userId, int $projectId, int $linkId, array $input): array
    {
        $current = $this->linkOwned($userId, $projectId, $linkId);
        $merged = [
            'kind'   => $input['kind'] ?? $current['kind'],
            'label'  => array_key_exists('label', $input) ? $input['label'] : $current['label'],
            'target' => array_key_exists('target', $input) ? $input['target'] : $current['target'],
            'ref_id' => array_key_exists('ref_id', $input) ? $input['ref_id'] : $current['ref_id'],
        ];
        $fields = $this->linkFields($userId, $merged, $current);
        $this->db->execute(
            'UPDATE project_links
                SET kind = ?, label = ?, target = ?, ref_id = ?, updated_at = ?
              WHERE id = ? AND project_id = ?',
            [$fields['kind'], $fields['label'], $fields['target'], $fields['ref_id'], $this->stamp(), $linkId, $projectId]
        );
        $this->touch($userId, $projectId);

        return ['link' => $this->linkRow($userId, $projectId, $linkId), 'project' => $this->get($userId, $projectId)];
    }

    /**
     * @return array<string, mixed>
     */
    public function removeLink(int $userId, int $projectId, int $linkId, bool $confirm): array
    {
        if (!$confirm) {
            throw ValidationException::withFields(['confirm' => 'Pass confirm true to remove this link.']);
        }
        $this->linkOwned($userId, $projectId, $linkId);
        $this->db->execute(
            'DELETE FROM project_links WHERE id = ? AND project_id = ?',
            [$linkId, $projectId]
        );
        $this->touch($userId, $projectId);

        return $this->get($userId, $projectId);
    }

    public function nameForAssignment(int $userId, ?int $projectId): ?string
    {
        if ($projectId === null) {
            return null;
        }

        return $this->match($userId, $projectId)['name'];
    }

    /**
     * @return array{name: string, slug: string}
     */
    public function match(int $userId, int $projectId): array
    {
        $row = $this->db->fetchOne(
            'SELECT name, slug FROM projects WHERE id = ? AND user_id = ?',
            [$projectId, $userId]
        );
        if ($row === null) {
            throw new NotFoundException('That project was not found.');
        }

        return ['name' => (string) $row['name'], 'slug' => (string) $row['slug']];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function hub(array $row, int $userId): array
    {
        $links = $this->db->fetchAll(
            'SELECT * FROM project_links WHERE project_id = ? ORDER BY sort_order ASC, id ASC',
            [(int) $row['id']]
        );
        $todos = $this->db->fetchAll(
            'SELECT i.id, i.title, i.status, i.list_id, i.due_date, i.project_id, i.project, l.name AS list_name
               FROM user_todo_items i
               JOIN user_todo_lists l ON l.id = i.list_id
              WHERE l.user_id = ?
                AND (
                    i.project_id = ?
                    OR (
                        i.project_id IS NULL
                        AND (lower(i.project) = lower(?) OR lower(i.project) = lower(?))
                    )
                )
              ORDER BY i.status ASC, i.sort_order ASC, i.id ASC
              LIMIT 200',
            [$userId, (int) $row['id'], (string) $row['name'], (string) $row['slug']]
        );

        return ['project' => ProjectHub::present($row, $links, $todos)];
    }

    /**
     * @return array<string, mixed>
     */
    private function row(int $userId, int $id): array
    {
        if ($id < 1) {
            throw new NotFoundException('That project was not found.');
        }
        $row = $this->db->fetchOne('SELECT * FROM projects WHERE id = ? AND user_id = ?', [$id, $userId]);
        if ($row === null) {
            throw new NotFoundException('That project was not found.');
        }

        return $row;
    }

    /**
     * @param array<string, mixed> $input
     * @param array<string, mixed>|null $current
     * @return array{kind: string, label: string, target: ?string, ref_id: ?int}
     */
    private function linkFields(int $userId, array $input, ?array $current): array
    {
        $kind = ProjectInput::kind($input['kind'] ?? ($current['kind'] ?? ''));
        $label = ProjectInput::label($input['label'] ?? null, false);
        $ref = ProjectInput::pageRef($input['ref_id'] ?? null);
        $target = null;
        if ($kind === 'github') {
            $target = ProjectInput::github($input['target'] ?? '');
            $label ??= $this->githubLabel($target);
        } elseif ($kind === 'dropbox') {
            $target = ProjectInput::dropboxPath($input['target'] ?? '');
            $label ??= $target;
        } elseif ($kind === 'link') {
            $target = ProjectInput::url($input['target'] ?? '');
            $label ??= (parse_url($target, PHP_URL_HOST) ?: $target);
        } elseif ($kind === 'snippet') {
            $target = ProjectInput::snippet($input['target'] ?? '');
            if ($label === null) {
                throw ValidationException::withFields(['label' => 'Label is required.']);
            }
        } else {
            $page = $this->page($userId, $ref, trim((string) ($input['target'] ?? '')));
            $ref = (int) $page['id'];
            $target = null;
            $label ??= (string) $page['title'];
        }
        if ($label === null || $label === '') {
            throw ValidationException::withFields(['label' => 'Label is required.']);
        }

        return [
            'kind'   => $kind,
            'label'  => $label,
            'target' => $target,
            'ref_id' => $kind === 'vault' ? $ref : null,
        ];
    }

    /**
     * @return array{id: int, title: string}
     */
    private function page(int $userId, ?int $refId, string $title): array
    {
        if ($refId !== null) {
            $row = $this->db->fetchOne(
                'SELECT id, title FROM pages WHERE id = ? AND user_id = ? AND archived_at IS NULL',
                [$refId, $userId]
            );
            if ($row === null) {
                throw ValidationException::withFields(['ref_id' => 'That vault page was not found.']);
            }

            return ['id' => (int) $row['id'], 'title' => (string) $row['title']];
        }
        if ($title === '') {
            throw ValidationException::withFields(['target' => 'Name the vault page.']);
        }
        $rows = $this->db->fetchAll(
            'SELECT id, title FROM pages
              WHERE user_id = ? AND archived_at IS NULL AND lower(title) = lower(?)
              LIMIT 2',
            [$userId, $title]
        );
        if ($rows === []) {
            throw ValidationException::withFields(['target' => 'That vault page was not found.']);
        }
        if (count($rows) > 1) {
            throw ValidationException::withFields(['target' => 'More than one vault page has that title. Pass ref_id.']);
        }

        return ['id' => (int) $rows[0]['id'], 'title' => (string) $rows[0]['title']];
    }

    /**
     * @return array<string, mixed>
     */
    private function linkOwned(int $userId, int $projectId, int $linkId): array
    {
        $this->row($userId, $projectId);
        $row = $this->db->fetchOne(
            'SELECT l.*
               FROM project_links l
               JOIN projects p ON p.id = l.project_id
              WHERE l.id = ? AND l.project_id = ? AND p.user_id = ?',
            [$linkId, $projectId, $userId]
        );
        if ($row === null) {
            throw new NotFoundException('That link was not found.');
        }

        return $row;
    }

    /**
     * @return array<string, mixed>
     */
    private function linkRow(int $userId, int $projectId, int $linkId): array
    {
        return ProjectHub::link($this->linkOwned($userId, $projectId, $linkId));
    }

    private function githubLabel(string $url): string
    {
        $path = trim((string) (parse_url($url, PHP_URL_PATH) ?? ''), '/');
        $parts = explode('/', $path);

        return count($parts) >= 2 ? $parts[0] . '/' . $parts[1] : $url;
    }

    private function assertUniqueName(int $userId, string $name, ?int $excludeId): void
    {
        $sql = 'SELECT id FROM projects WHERE user_id = ? AND lower(name) = lower(?)';
        $params = [$userId, $name];
        if ($excludeId !== null) {
            $sql .= ' AND id <> ?';
            $params[] = $excludeId;
        }
        if ($this->db->fetchOne($sql, $params) !== null) {
            throw ValidationException::withFields(['name' => 'A project with that name already exists.']);
        }
    }

    private function uniqueSlug(int $userId, string $base, ?int $excludeId): string
    {
        $slug = $base;
        $n = 2;
        while ($this->slugTaken($userId, $slug, $excludeId)) {
            $suffix = '-' . $n;
            $slug = mb_substr($base, 0, 80 - strlen($suffix)) . $suffix;
            $n++;
            if ($n > 50) {
                throw ValidationException::withFields(['name' => 'Could not make a unique address for that name.']);
            }
        }

        return $slug;
    }

    private function slugTaken(int $userId, string $slug, ?int $excludeId): bool
    {
        $sql = 'SELECT id FROM projects WHERE user_id = ? AND slug = ?';
        $params = [$userId, $slug];
        if ($excludeId !== null) {
            $sql .= ' AND id <> ?';
            $params[] = $excludeId;
        }

        return $this->db->fetchOne($sql, $params) !== null;
    }

    private function touch(int $userId, int $projectId): void
    {
        $this->db->execute(
            'UPDATE projects SET updated_at = ? WHERE id = ? AND user_id = ?',
            [$this->stamp(), $projectId, $userId]
        );
    }

    private function stamp(): string
    {
        return gmdate('Y-m-d H:i:s');
    }
}
