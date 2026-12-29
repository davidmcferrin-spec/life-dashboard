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
        $goto = $this->goto($q, $access->sessionAdmin());
        $settings = SettingsHub::search($q, $access->sessionAdmin());
        $actions = $this->actions($q);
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
            foreach ($this->svc->todos->agentList($userId, ['status' => 'open', 'overdue' => true, 'today' => Clock::fromConfig()->today(), 'limit' => 50]) as $item) {
                $updated = $this->svc->todos->agentUpdate($userId, (int) $item['id'], ['due_date' => $friday]);
                $moved[] = ['id' => $updated['id'] ?? $item['id'], 'title' => $updated['title'] ?? $item['title'] ?? ''];
            }

            return ['ok' => true, 'href' => '/todos', 'due_date' => $friday, 'moved' => $moved];
        }
        if ($id === 'open_todos') {
            return ['ok' => true, 'href' => '/todos'];
        }

        throw ValidationException::withFields(['id' => 'Unknown palette action.']);
    }

    /**
     * @return list<array{label: string, href: string, hint: string}>
     */
    private function goto(string $q, bool $admin): array
    {
        $q = mb_strtolower($q);
        $out = [];
        $seen = [];
        foreach (NavMap::pages($admin) as $page) {
            if (str_starts_with((string) $page['href'], '/settings') && $page['href'] !== '/settings') {
                continue;
            }
            $href = (string) $page['href'];
            if (isset($seen[$href])) {
                continue;
            }
            $hay = mb_strtolower($page['label'] . ' ' . $href . ' ' . $page['group']);
            if ($this->matches($hay, $q)) {
                $seen[$href] = true;
                $hint = $href === '/todos' ? 'Today' : $page['group'];
                $out[] = ['label' => $page['label'], 'href' => $href, 'hint' => $hint];
            }
        }

        return array_slice($out, 0, 8);
    }

    /**
     * @return list<array{id: string, label: string, hint: string, mcp: string}>
     */
    private function actions(string $q): array
    {
        $all = [
            ['id' => 'add_todo', 'label' => 'Add a todo', 'hint' => $q !== '' ? $q : 'todo', 'mcp' => 'create_todo'],
            ['id' => 'save_note', 'label' => 'Save a note to the vault', 'hint' => $q !== '' ? $q : 'note', 'mcp' => 'write_page'],
            ['id' => 'move_overdue_friday', 'label' => 'Move overdue todos to Friday', 'hint' => 'todos', 'mcp' => 'update_todo'],
            ['id' => 'open_todos', 'label' => 'Open todos', 'hint' => 'todos', 'mcp' => 'list_todos'],
        ];
        if ($q === '') {
            return $all;
        }
        $needle = mb_strtolower($q);
        $hits = [];
        foreach ($all as $action) {
            $hay = mb_strtolower($action['label'] . ' ' . $action['hint'] . ' ' . $action['id']);
            if ($this->matches($hay, $needle) || str_contains($needle, 'todo') || str_contains($needle, 'note') || str_contains($needle, 'vault') || str_contains($needle, 'overdue')) {
                $hits[] = $action;
            }
        }

        return $hits !== [] ? $hits : $all;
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
        if (preg_match('/overdue/i', $q) === 1) {
            $actions[] = ['id' => 'move_overdue_friday', 'label' => 'Move both to Friday'];
            $actions[] = ['id' => 'open_todos', 'label' => 'Open todos'];
        }

        return [
            'text' => $text !== '' ? $text : 'No answer yet.',
            'actions' => $actions,
            'provider' => $result['provider'] ?? ($result['route'] ?? null),
            'ok' => !empty($result['ok']),
        ];
    }

    private function matches(string $hay, string $q): bool
    {
        if ($q === '' || str_contains($hay, $q)) {
            return true;
        }
        foreach (preg_split('/[^a-z0-9]+/', $q) ?: [] as $word) {
            if (strlen($word) >= 4 && str_contains($hay, $word)) {
                return true;
            }
        }

        return false;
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
