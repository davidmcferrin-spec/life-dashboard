<?php

declare(strict_types=1);

namespace Dashboard\Project;

use Dashboard\Knowledge\PageUrl;

/** One hub page. Links are pointers. Todo rows are the same tasks, not copies. */
final class ProjectHub
{
    /**
     * @param array<string, mixed> $project
     * @param list<array<string, mixed>> $links
     * @param list<array<string, mixed>> $todos
     * @return array<string, mixed>
     */
    public static function present(array $project, array $links, array $todos): array
    {
        $sections = [
            'github'  => [],
            'vault'   => [],
            'dropbox' => [],
            'link'    => [],
            'snippet' => [],
        ];
        $flat = [];
        foreach ($links as $link) {
            $row = self::link($link);
            $flat[] = $row;
            $sections[$row['kind']][] = $row;
        }
        $tasks = [];
        $open = 0;
        foreach ($todos as $todo) {
            $status = (string) ($todo['status'] ?? 'open');
            if ($status === 'open') {
                $open++;
            }
            $due = $todo['due_date'] ?? null;
            $tasks[] = [
                'id'         => (int) $todo['id'],
                'title'      => (string) ($todo['title'] ?? ''),
                'status'     => $status,
                'list_id'    => (int) ($todo['list_id'] ?? 0),
                'list_name'  => (string) ($todo['list_name'] ?? ''),
                'due_date'   => is_string($due) && $due !== '' ? $due : null,
                'project_id' => isset($todo['project_id']) && $todo['project_id'] !== null && $todo['project_id'] !== ''
                    ? (int) $todo['project_id']
                    : null,
            ];
        }
        $summary = $project['summary'] ?? null;

        return [
            'id'         => (int) $project['id'],
            'name'       => (string) $project['name'],
            'slug'       => (string) $project['slug'],
            'summary'    => is_string($summary) && $summary !== '' ? $summary : null,
            'href'       => '/projects/' . rawurlencode((string) $project['slug']),
            'links'      => $flat,
            'sections'   => $sections,
            'todos'      => $tasks,
            'open_todos' => $open,
        ];
    }

    /**
     * @param array<string, mixed> $link
     * @return array<string, mixed>
     */
    public static function link(array $link): array
    {
        $kind = (string) $link['kind'];
        $target = isset($link['target']) && $link['target'] !== null && $link['target'] !== ''
            ? (string) $link['target']
            : null;
        $ref = isset($link['ref_id']) && $link['ref_id'] !== null && $link['ref_id'] !== ''
            ? (int) $link['ref_id']
            : null;
        $href = null;
        if (($kind === 'github' || $kind === 'link') && is_string($target)) {
            $href = $target;
        }
        if ($kind === 'vault' && $ref !== null) {
            $href = PageUrl::forId($ref);
        }

        return [
            'id'      => (int) $link['id'],
            'kind'    => $kind,
            'label'   => (string) $link['label'],
            'target'  => $target,
            'ref_id'  => $ref,
            'href'    => $href,
        ];
    }
}
