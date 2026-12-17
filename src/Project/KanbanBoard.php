<?php

declare(strict_types=1);

namespace Dashboard\Project;

use Dashboard\Support\ValidationException;

/** Groups existing todos into status columns. The rows stay on the todo lists. */
final class KanbanBoard
{
    public const STATUSES = ['open', 'completed', 'archived'];

    /** @var array<string, string> */
    public const LABELS = [
        'open'      => 'Open',
        'completed' => 'Done',
        'archived'  => 'Archived',
    ];

    public static function status(mixed $raw): string
    {
        $status = strtolower(trim((string) $raw));
        if ($status === 'done') {
            $status = 'completed';
        }
        if ($status === 'active') {
            $status = 'open';
        }
        if (!in_array($status, self::STATUSES, true)) {
            throw ValidationException::withFields(['status' => 'Status must be open, completed, or archived.']);
        }

        return $status;
    }

    public static function sortOrder(mixed $raw): ?int
    {
        if ($raw === null || $raw === '') {
            return null;
        }
        if (is_bool($raw) || !is_numeric($raw) || (int) $raw != (float) $raw) {
            throw ValidationException::withFields(['sort_order' => 'Sort order must be a whole number.']);
        }
        $sort = (int) $raw;
        if ($sort < 0 || $sort > 100000) {
            throw ValidationException::withFields(['sort_order' => 'Sort order is out of range.']);
        }

        return $sort;
    }

    /**
     * Field map for TodoService::updateItem.
     * A real project id replaces the project text with the hub name later.
     * Null project_id clears the text unless a legacy name was sent with it.
     * A legacy name on its own leaves project_id alone.
     *
     * @return array<string, mixed>
     */
    public static function changes(mixed $status, bool $projectTouched, mixed $projectId, mixed $sort, mixed $project = null): array
    {
        $out = ['status' => self::status($status)];
        $order = self::sortOrder($sort);
        if ($order !== null) {
            $out['sort_order'] = $order;
        }
        if ($projectTouched) {
            $out['project_id'] = self::projectId($projectId);
        }
        $name = self::legacyName($project);
        if ($name !== null && (!array_key_exists('project_id', $out) || $out['project_id'] === null)) {
            $out['project'] = $name;
        } elseif (array_key_exists('project_id', $out) && $out['project_id'] === null) {
            $out['project'] = null;
        }

        return $out;
    }

    /**
     * @param list<array<string, mixed>> $items
     * @return list<array{status: string, label: string, items: list<array<string, mixed>>}>
     */
    public static function columns(array $items): array
    {
        $columns = [];
        foreach (self::STATUSES as $status) {
            $rows = [];
            foreach ($items as $item) {
                if ((string) ($item['status'] ?? '') === $status) {
                    $rows[] = $item;
                }
            }
            usort($rows, [self::class, 'bySort']);
            $columns[] = [
                'status' => $status,
                'label'  => self::LABELS[$status],
                'items'  => $rows,
            ];
        }

        return $columns;
    }

    /**
     * @param list<array<string, mixed>> $items
     * @return list<array{key: string, label: string, project_id: int|null, columns: list<array{status: string, label: string, items: list<array<string, mixed>>}>}>
     */
    public static function lanes(array $items): array
    {
        $groups = [];
        foreach ($items as $item) {
            $key = self::laneKey($item);
            if (!isset($groups[$key])) {
                $groups[$key] = [
                    'key'        => $key,
                    'label'      => self::laneLabel($item),
                    'project_id' => isset($item['project_id']) && $item['project_id'] !== null && $item['project_id'] !== ''
                        ? (int) $item['project_id']
                        : null,
                    'items'      => [],
                ];
            }
            $groups[$key]['items'][] = $item;
        }
        $lanes = array_values($groups);
        usort($lanes, static function (array $a, array $b): int {
            if ($a['key'] === 'none') {
                return 1;
            }
            if ($b['key'] === 'none') {
                return -1;
            }

            return strcasecmp((string) $a['label'], (string) $b['label']);
        });
        foreach ($lanes as $i => $lane) {
            $lanes[$i]['columns'] = self::columns($lane['items']);
            unset($lanes[$i]['items']);
        }

        return $lanes;
    }

    /**
     * @param array<string, mixed> $item
     */
    private static function laneKey(array $item): string
    {
        if (isset($item['project_id']) && $item['project_id'] !== null && $item['project_id'] !== '' && (int) $item['project_id'] > 0) {
            return 'id:' . (int) $item['project_id'];
        }
        $name = trim((string) ($item['project'] ?? ''));
        if ($name === '') {
            return 'none';
        }

        return 'name:' . mb_strtolower($name);
    }

    /**
     * @param array<string, mixed> $item
     */
    private static function laneLabel(array $item): string
    {
        $name = trim((string) ($item['project'] ?? ''));

        return $name !== '' ? $name : 'Unassigned';
    }

    private static function legacyName(mixed $raw): ?string
    {
        if ($raw === null || $raw === '') {
            return null;
        }
        if (!is_string($raw) && !is_numeric($raw)) {
            throw ValidationException::withFields(['project' => 'Project name must be text.']);
        }
        $name = trim((string) $raw);
        if ($name === '') {
            return null;
        }
        if (mb_strlen($name) > 120) {
            throw ValidationException::withFields(['project' => 'Project must be at most 120 characters.']);
        }

        return $name;
    }

    public static function projectId(mixed $raw): ?int
    {
        if ($raw === null || $raw === '' || $raw === 0 || $raw === '0') {
            return null;
        }
        $id = ProjectInput::pageRef($raw);
        if ($id === null) {
            throw ValidationException::withFields(['project_id' => 'Project id must be a positive number.']);
        }

        return $id;
    }

    /**
     * @param array<string, mixed> $a
     * @param array<string, mixed> $b
     */
    private static function bySort(array $a, array $b): int
    {
        $sort = ((int) ($a['sort_order'] ?? 0)) <=> ((int) ($b['sort_order'] ?? 0));
        if ($sort !== 0) {
            return $sort;
        }

        return ((int) ($a['id'] ?? 0)) <=> ((int) ($b['id'] ?? 0));
    }
}
