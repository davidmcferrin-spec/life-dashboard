<?php

declare(strict_types=1);

namespace Dashboard\Shell;

use Dashboard\Api\V1\Scope;
use Dashboard\Assist\AssistService;
use Dashboard\Assist\FactAccess;
use Dashboard\DB\Database;
use Dashboard\Search\SearchService;
use Dashboard\Settings\SettingsHub;
use Dashboard\Support\Clock;
use Dashboard\Support\ForbiddenException;
use Dashboard\Support\ValidationException;
use Dashboard\Tracking\Services;

/**
 * Command palette: pages, settings, quick actions, stored search, and assist.
 */
final class Palette
{
    public function __construct(
        private readonly Database $db,
        private readonly Services $svc,
    ) {}

    public static function fromDatabase(Database $db): self
    {
        return new self($db, Services::fromDatabase($db));
    }

    /**
     * @return array<string, mixed>
     */
    public function query(int $userId, string $q, bool|FactAccess $access, bool $ask = false): array
    {
        $access = $access instanceof FactAccess ? $access : FactAccess::session($access);
        $q = trim($q);
        $goto = $this->goto($userId, $q, $access->sessionAdmin());
        $settings = SettingsHub::search($q, $access->sessionAdmin());
        $actions = $this->actions($userId, $q, $access);
        $hits = [];
        if ($q !== '') {
            try {
                $found = (new SearchService($this->db))->search($userId, $q);
                foreach (array_slice($found['hits'] ?? [], 0, 8) as $hit) {
                    $title = (string) ($hit['title'] ?? '');
                    if ($title === '' || str_starts_with($title, 'legacy.')) {
                        continue;
                    }
                    $hits[] = [
                        'title' => $title,
                        'url' => (string) ($hit['url'] ?? ''),
                        'dataset' => (string) ($hit['dataset'] ?? ''),
                    ];
                }
            } catch (\Throwable) {
                $hits = [];
            }
        }

        $answer = null;
        if ($ask && $q !== '') {
            $answer = $this->answer($userId, $q, $access);
        }

        return [
            'q' => $q,
            'answer' => $answer,
            'goto' => $goto,
            'settings' => array_slice($settings, 0, 8),
            'actions' => $actions,
            'hits' => $hits,
        ];
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function act(int $userId, array $input, ?array $scopes = null): array
    {
        $id = (string) ($input['id'] ?? '');
        $need = Scope::paletteWrite($id);
        if ($scopes !== null && $need !== null && !Scope::allows($scopes, $need)) {
            throw new ForbiddenException('Token is missing the ' . $need . ' scope.');
        }
        if ($id === 'add_todo') {
            $title = trim((string) ($input['title'] ?? $input['q'] ?? ''));
            if ($title === '') {
                $title = 'New todo';
            }
            $body = ['title' => $title];
            $listId = (new \Dashboard\Settings\PreferenceService($this->db))->get($userId, \Dashboard\Settings\PreferenceService::KEY_TODO_WIDGET_LIST_ID, '');
            if (is_string($listId) && $listId !== '') {
                foreach ($this->svc->todos->listSummaries($userId) as $list) {
                    if ((string) $list['id'] === $listId) {
                        $body['category'] = (string) $list['name'];
                        break;
                    }
                }
            }
            $todo = $this->svc->todos->agentCreate($userId, $body);

            return ['ok' => true, 'href' => '/todos', 'todo' => $todo];
        }
        if ($id === 'save_note') {
            $title = trim((string) ($input['title'] ?? $input['q'] ?? 'Note'));
            if ($title === '') {
                $title = 'Note';
            }
            $page = $this->svc->pages->create($userId, [
                'title' => mb_substr($title, 0, 120),
                'body' => (string) ($input['body'] ?? $title),
            ], 'user', 'palette_act');

            return ['ok' => true, 'href' => '/brain', 'page' => ['id' => $page['id'] ?? null, 'title' => $page['title'] ?? $title]];
        }
        if ($id === 'move_overdue_friday') {
            $friday = $this->nextFriday();
            $moved = [];
            foreach ($this->overdue($userId) as $item) {
                $updated = $this->svc->todos->agentUpdate($userId, (int) $item['id'], ['due_date' => $friday]);
                $moved[] = [
                    'id' => $updated['id'] ?? $item['id'],
                    'title' => $updated['title'] ?? $item['title'] ?? '',
                    'from' => substr((string) ($item['due_date'] ?? ''), 0, 10),
                ];
            }

            return ['ok' => true, 'href' => '/todos', 'due_date' => $friday, 'moved' => $moved];
        }
        if ($id === 'undo_move') {
            return $this->undoMove($userId, $input['moved'] ?? []);
        }
        if ($id === 'open_todos') {
            return ['ok' => true, 'href' => '/todos'];
        }

        throw ValidationException::withFields(['id' => 'Unknown palette action.']);
    }

    /**
     * Pages whose name matches, best match first. The group and the address only
     * count when no name does, so "money" finds Money and not all of Finance.
     *
     * @return list<array{label: string, href: string, hint: string}>
     */
    private function goto(int $userId, string $q, bool $admin): array
    {
        $ranked = [];
        $seen = [];
        $homelab = (new \Dashboard\Homelab\Settings($this->db))->enabledIds($userId);
        foreach (NavMap::pages($admin, $homelab) as $i => $page) {
            $href = (string) $page['href'];
            if (str_starts_with($href, '/settings') && $href !== '/settings') {
                continue;
            }
            if (isset($seen[$href])) {
                continue;
            }
            $score = PaletteRank::score((string) $page['label'], $page['group'] . ' ' . $href, $q);
            if ($score === 0) {
                continue;
            }
            $seen[$href] = true;
            $ranked[] = [
                'score' => $score,
                'at' => $i,
                'row' => ['label' => $page['label'], 'href' => $href, 'hint' => $href === '/todos' ? 'Today' : $page['group']],
            ];
        }
        usort($ranked, static fn (array $a, array $b): int => [$b['score'], $a['at']] <=> [$a['score'], $b['at']]);
        $out = array_column($ranked, 'row');

        return array_slice($out, 0, 8);
    }

    /**
     * Things to do with the typed text. Moving overdue todos is offered only when
     * something is overdue, and the label carries the real count.
     *
     * @return list<array{id: string, label: string, hint: string, mcp: string}>
     */
    private function actions(int $userId, string $q, FactAccess $access): array
    {
        $rows = [
            ['id' => 'add_todo', 'label' => $q === '' ? 'Add a todo' : 'Add todo: ' . $q, 'hint' => 'Ctrl Enter', 'mcp' => 'create_todo'],
            ['id' => 'save_note', 'label' => $q === '' ? 'Save a note to the vault' : 'Save note: ' . $q, 'hint' => 'Vault', 'mcp' => 'write_page'],
        ];
        if (PaletteRank::mentions($q, ['overdue', 'late', 'todo', 'todos', 'friday'])) {
            foreach ($this->todoActions($userId, $access) as $row) {
                $rows[] = $row;
            }
        }

        return $rows;
    }

    /**
     * @return list<array{id: string, label: string, hint: string, mcp: string}>
     */
    private function todoActions(int $userId, FactAccess $access): array
    {
        $rows = [];
        $late = $this->overdueCount($userId, $access);
        if ($late > 0) {
            $rows[] = [
                'id' => 'move_overdue_friday',
                'label' => $late === 1 ? 'Move the overdue todo to Friday' : 'Move ' . $late . ' overdue todos to Friday',
                'hint' => 'Todos',
                'mcp' => 'update_todo',
            ];
        }
        $rows[] = ['id' => 'open_todos', 'label' => 'Open todos', 'hint' => 'Todos', 'mcp' => 'list_todos'];

        return $rows;
    }

    private function overdueCount(int $userId, FactAccess $access): int
    {
        if ($access->isToken() && !$access->allows('todos:read')) {
            return 0;
        }
        try {
            return count($this->overdue($userId));
        } catch (\Throwable) {
            return 0;
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function overdue(int $userId): array
    {
        return $this->svc->todos->agentList($userId, [
            'status' => 'open',
            'overdue' => true,
            'today' => Clock::fromConfig()->today(),
            'limit' => 50,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function answer(int $userId, string $q, FactAccess $access): array
    {
        if ($access->isToken() && !$access->allows('assist:read')) {
            return [
                'text' => 'Asking requires the assist:read scope.',
                'actions' => [],
                'provider' => null,
                'ok' => false,
            ];
        }
        try {
            $result = (new AssistService($this->db))->ask($userId, $q, 'command', $access);
        } catch (\Throwable) {
            return [
                'text' => 'The assistant could not answer that.',
                'actions' => [],
                'provider' => null,
            ];
        }
        $text = trim((string) ($result['text'] ?? ''));
        $actions = [];
        if (PaletteRank::mentions($q, ['overdue', 'late', 'todo', 'todos'])) {
            $actions = $this->todoActions($userId, $access);
        }

        return [
            'text' => $text !== '' ? $text : 'No answer yet.',
            'actions' => $actions,
            'provider' => $result['provider'] ?? ($result['route'] ?? null),
            'ok' => !empty($result['ok']),
        ];
    }

    /**
     * Puts back the due dates that move_overdue_friday reported. An item the
     * person has since moved again keeps its newer date.
     *
     * @return array<string, mixed>
     */
    private function undoMove(int $userId, mixed $moved): array
    {
        if (!is_array($moved) || $moved === [] || count($moved) > 50) {
            throw ValidationException::withFields(['moved' => 'Send the todos that were moved.']);
        }
        $friday = $this->nextFriday();
        $restored = 0;
        $open = [];
        foreach ($this->svc->todos->agentList($userId, ['status' => 'open', 'limit' => 200]) as $item) {
            $open[(int) $item['id']] = substr((string) ($item['due_date'] ?? ''), 0, 10);
        }
        foreach ($moved as $row) {
            $id = is_array($row) ? (int) ($row['id'] ?? 0) : 0;
            $from = is_array($row) ? (string) ($row['from'] ?? '') : '';
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) !== 1 || ($open[$id] ?? '') !== $friday) {
                continue;
            }
            $this->svc->todos->agentUpdate($userId, $id, ['due_date' => $from]);
            $restored++;
        }

        return ['ok' => true, 'restored' => $restored, 'href' => '/todos'];
    }

    private function nextFriday(): string
    {
        $today = new \DateTimeImmutable(Clock::fromConfig()->today());
        $n = (int) $today->format('N');
        $add = $n <= 5 ? 5 - $n : 6;
        if ($add === 0) {
            $add = 7;
        }

        return $today->modify('+' . $add . ' days')->format('Y-m-d');
    }
}
