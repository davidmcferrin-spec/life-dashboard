<?php

declare(strict_types=1);

namespace Dashboard\Phone;

use Dashboard\Audit\AuditLog;
use Dashboard\DB\Database;
use Dashboard\Health\DrinkLog;
use Dashboard\Health\MealLog;
use Dashboard\Health\PeeLog;
use Dashboard\Knowledge\PageImageService;
use Dashboard\Knowledge\PageService;
use Dashboard\Shopping\ShoppingService;
use Dashboard\Support\Clock;
use Dashboard\Support\NotFoundException;
use Dashboard\Support\ValidationException;
use Dashboard\Todo\TodoService;

/**
 * What the phone app may do with todos, shopping, the vault, the pee log, and meals: read a few rows, add one, and check one off.
 * Its token has phone:write for this and nothing wider, so a lost phone cannot rewrite the vault.
 */
final class PhoneService
{
    /** Notes and photos shared from the phone land on this vault page, under the day. */
    public const PAGE = 'Shared from phone';

    private const KINDS = ['todo', 'todo_done', 'shopping', 'shopping_check', 'note', 'pee', 'meal', 'undo'];

    private const SHOW = 40;

    public function __construct(
        private readonly Database $db,
        private readonly Clock $clock,
        private readonly TodoService $todos,
        private readonly ShoppingService $shopping,
        private readonly PageService $pages,
        private readonly MealLog $meals,
    ) {}

    /** @return array{todos: list<array{id: int, title: string, due: ?string}>, shopping: list<array{id: int, title: string, list: string}>, pee: array{today: int, last: ?string}, meals: list<array{id: int, title: string}>, today: string} */
    public function lists(int $userId): array
    {
        $names = array_column($this->shopping->lists($userId), 'name', 'id');

        return [
            'today' => $this->clock->today(),
            'todos' => array_map(static fn (array $one): array => [
                'id' => (int) $one['id'], 'title' => (string) $one['title'], 'due' => ($one['due_date'] ?? null) === null ? null : (string) $one['due_date'],
            ], $this->todos->agentList($userId, ['status' => 'open', 'limit' => self::SHOW])),
            'shopping' => array_map(static fn (array $one): array => [
                'id' => (int) $one['id'], 'title' => (string) $one['name'], 'list' => (string) ($names[(int) $one['list_id']] ?? ''),
            ], array_slice($this->shopping->items($userId, null, false, 24, ['include_deferred' => false]), 0, self::SHOW)),
            'pee' => $this->pee($userId),
            'meals' => array_map(static fn (array $one): array => ['id' => $one['id'], 'title' => $one['description']], $this->meals->recent($userId, 6)['meals']),
        ];
    }

    /**
     * One tap or share. The phone sends it again until it is confirmed, so its client_id counts once.
     *
     * @param array<string, mixed> $input
     * @return array{ok: true, again: bool}
     */
    public function tap(int $userId, array $input, string $actor, ?string $tool): array
    {
        $uid = is_string($input['client_id'] ?? null) ? $input['client_id'] : '';
        if (preg_match('/^[A-Za-z0-9-]{8,64}$/', $uid) !== 1) {
            throw ValidationException::withFields(['client_id' => 'client_id must be 8 to 64 letters, digits, or dashes.']);
        }
        $kind = $input['kind'] ?? '';
        if (!in_array($kind, self::KINDS, true)) {
            throw ValidationException::withFields(['kind' => 'kind must be ' . implode(', ', self::KINDS) . '.']);
        }
        $this->db->execute("DELETE FROM phone_taps WHERE user_id = ? AND at < now() AT TIME ZONE 'UTC' - interval '60 days'", [$userId]);

        return $this->db->transaction(function () use ($userId, $input, $uid, $kind, $actor, $tool): array {
            if ($this->db->execute('INSERT INTO phone_taps (user_id, client_id) VALUES (?, ?) ON CONFLICT DO NOTHING', [$userId, $uid]) === 0) {
                return ['ok' => true, 'again' => true];
            }
            match ($kind) {
                'todo' => $this->todos->agentCreate($userId, ['title' => mb_substr(self::text($input, 'text', 4000), 0, 250), 'notes' => self::notes($input)]),
                'todo_done' => $this->done($userId, self::id($input), ($input['done'] ?? true) !== false),
                'shopping' => $this->buy($userId, mb_substr(self::text($input, 'text', 200), 0, 200)),
                'shopping_check' => $this->check($userId, self::id($input), ($input['done'] ?? true) !== false),
                'note' => $this->note($userId, $input, $actor, $tool),
                'pee' => (new PeeLog($this->db, $this->clock))->add($userId, array_intersect_key($input, array_flip(['client_id', 'logged_at', 'color', 'amount', 'tags', 'notes']))),
                'meal' => $this->meal($userId, $input),
                'undo' => $this->undo($userId, $input),
            };

            return ['ok' => true, 'again' => false];
        });
    }

    /** @return array{today: int, last: ?string} */
    private function pee(int $userId): array
    {
        $latest = (new PeeLog($this->db, $this->clock))->latest($userId);

        return ['today' => $latest['today'], 'last' => $latest['last']['logged_at'] ?? null];
    }

    /**
     * A recent meal again, or a few words about a new one.
     *
     * @param array<string, mixed> $input
     */
    private function meal(int $userId, array $input): void
    {
        $meal = ['client_id' => $input['client_id'], 'eaten_at' => $input['logged_at'] ?? null];
        $meal += isset($input['id']) ? ['repeat_id' => self::id($input)] : ['description' => self::text($input, 'text', 500)];
        try {
            $this->meals->add($userId, $meal);
        } catch (NotFoundException) {
            // Not a 404. The phone takes that for an older dashboard and would keep the tap.
            throw ValidationException::withFields(['id' => 'That meal was deleted on the dashboard. Log it by name.']);
        }
    }

    /** @param array<string, mixed> $input tap is the client_id of the pee or meal to take back */
    private function undo(int $userId, array $input): void
    {
        $tap = (string) DrinkLog::clientId($input['tap'] ?? null, true);
        (new PeeLog($this->db, $this->clock))->undo($userId, ['client_id' => $tap]);
        $this->meals->undo($userId, $tap);
        // A tap that is still on its way here comes too late.
        $this->db->execute('INSERT INTO phone_taps (user_id, client_id) VALUES (?, ?) ON CONFLICT DO NOTHING', [$userId, $tap]);
    }

    /** One that is gone was finished or deleted somewhere else. That is what the tap wanted. */
    private function done(int $userId, int $id, bool $done): void
    {
        try {
            $this->todos->agentComplete($userId, $id, !$done);
        } catch (\InvalidArgumentException | NotFoundException) {
        }
    }

    private function check(int $userId, int $id, bool $bought): void
    {
        try {
            $this->shopping->checkItem($userId, $id, $bought);
        } catch (NotFoundException) {
        }
    }

    private function buy(int $userId, string $text): void
    {
        $list = (int) ($this->shopping->lists($userId)[0]['id'] ?? 0);
        $this->shopping->addItems($userId, $list, [['name' => $text]], 'user', true);
    }

    /** @param array<string, mixed> $input */
    private function note(int $userId, array $input, string $actor, ?string $tool): void
    {
        $text = trim(is_string($input['text'] ?? null) ? $input['text'] : '');
        $lines = [];
        if ($text !== '') {
            $lines[] = self::text($input, 'text', 20000);
        }
        if (is_string($input['content_base64'] ?? null) && $input['content_base64'] !== '') {
            $image = (new PageImageService($this->db, new AuditLog($this->db)))->fromBase64($userId, $input, $actor, $tool);
            $lines[] = $image['markdown'];
        }
        if ($lines === []) {
            throw ValidationException::withFields(['text' => 'There is nothing to save.']);
        }
        $local = $this->clock->now()->setTimezone($this->clock->timezone());
        // Text from another app stays text: a line of it cannot become a heading of this page.
        $body = '**' . $local->format('g:i A') . '** ' . preg_replace('/^(#{1,6}\s|---\s*$)/m', '\\\\$1', implode("\n\n", $lines));
        try {
            $page = (int) $this->pages->find($userId, null, self::PAGE, null)['id'];
        } catch (NotFoundException) {
            $page = (int) $this->pages->create($userId, ['title' => self::PAGE, 'body' => ''], $actor, $tool)['id'];
        }
        $this->pages->append($userId, ['page_id' => $page, 'text' => $body, 'under_heading' => $local->format('Y-m-d'), 'create_heading' => true, 'allow_escaped_newlines' => true, 'return_body' => false], $actor, $tool);
    }

    /** @param array<string, mixed> $input */
    private static function text(array $input, string $key, int $max): string
    {
        $text = is_string($input[$key] ?? null) ? trim(str_replace("\r\n", "\n", $input[$key])) : '';
        if ($text === '') {
            throw ValidationException::withFields([$key => 'There is nothing to save.']);
        }

        return mb_substr($text, 0, $max);
    }

    /** A long share keeps its whole text in the notes, since a title is short. */
    private static function notes(array $input): ?string
    {
        $text = is_string($input['text'] ?? null) ? trim($input['text']) : '';

        return mb_strlen($text) > 250 ? mb_substr($text, 0, 4000) : null;
    }

    /** @param array<string, mixed> $input */
    private static function id(array $input): int
    {
        $id = filter_var($input['id'] ?? null, FILTER_VALIDATE_INT);
        if ($id === false || $id < 1) {
            throw ValidationException::withFields(['id' => 'id must be a positive number.']);
        }

        return $id;
    }
}
