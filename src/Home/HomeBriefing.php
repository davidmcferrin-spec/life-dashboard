<?php

declare(strict_types=1);

namespace Dashboard\Home;

use Dashboard\Assist\AssistService;
use Dashboard\Assist\FactAccess;
use Dashboard\DB\Database;
use Dashboard\Health\HealthDays;
use Dashboard\Health\HealthDisplay;
use Dashboard\Homelab\Catalog;
use Dashboard\Homelab\HomelabService;
use Dashboard\Host\HostMonitor;
use Dashboard\Ollama\OllamaService;
use Dashboard\Settings\PreferenceService;
use Dashboard\Spotify\SpotifyService;
use Dashboard\Support\Clock;
use Dashboard\Tracking\Services;

/**
 * Home briefing from stored services. A missing source is omitted or marked empty.
 */
final class HomeBriefing
{
    public function __construct(
        private readonly Database $db,
        private readonly Clock $clock,
        private readonly Services $svc,
    ) {}

    public static function fromDatabase(Database $db): self
    {
        return new self($db, Clock::fromConfig(), Services::fromDatabase($db));
    }

    /**
     * @return array<string, mixed>
     */
    public function assemble(int $userId, bool $admin = false, ?FactAccess $access = null): array
    {
        $access ??= FactAccess::session($admin);
        $now = $this->clock->now()->setTimezone($this->clock->timezone());
        $hour = (int) $now->format('G');
        $greeting = $hour < 12 ? 'Good morning' : ($hour < 17 ? 'Good afternoon' : 'Good evening');
        $today = $this->clock->today();

        $habits = $this->tokenAllows($access, 'metrics:read') ? $this->habits($userId) : null;
        $todos = $this->tokenAllows($access, 'todos:read') ? $this->todos($userId) : ['open' => 0, 'done' => 0, 'overdue' => [], 'today' => [], 'ring' => null];
        $steps = $this->tokenAllows($access, 'health:read') ? $this->steps($userId) : null;
        $needs = $this->needs($userId, $todos, $access);
        $coming = $this->coming($userId, $todos, $access);
        $trip = $this->tokenAllows($access, 'trips:read') ? $this->trip($userId, $today) : null;
        $money = $this->tokenAllows($access, 'money:read') ? $this->money($userId) : null;
        $servers = $this->servers($userId, $access);
        $playing = $this->tokenAllows($access, 'spotify:read') ? $this->playing($userId) : null;
        $showOverdue = ((new PreferenceService($this->db))->get($userId, 'todo_show_overdue_home', '1') ?? '1') !== '0';
        if (!$showOverdue) {
            $needs = array_values(array_filter($needs, static fn (array $row): bool => ($row['kind'] ?? '') !== 'todos'));
        }

        return [
            'today' => $today,
            'greeting' => $greeting,
            'needs_count' => count($needs),
            'needs_line' => count($needs) === 0
                ? 'Nothing needs you. The rest can wait.'
                : count($needs) . ' thing' . (count($needs) === 1 ? '' : 's') . ' need you. The rest can wait.',
            'rings' => [
                'habits' => $habits,
                'todos' => $todos['ring'],
                'steps' => $steps,
            ],
            'needs' => $needs,
            'coming' => $coming,
            'trip' => $trip,
            'money' => $money,
            'servers' => $servers,
            'playing' => $playing,
            'sources' => $this->sourceNames($habits, $todos, $steps, $needs, $coming, $trip, $money, $servers, $playing),
        ];
    }

    /**
     * @param array<string, mixed> $brief
     * @return array<string, mixed>
     */
    public function take(int $userId, array $brief, bool|FactAccess $access = false): array
    {
        $access = $access instanceof FactAccess ? $access : FactAccess::session($access);
        $sources = is_array($brief['sources'] ?? null) ? $brief['sources'] : [];
        if ($access->isToken() && !$access->allows('assist:read')) {
            return [
                'text' => '',
                'sources' => $sources,
                'empty' => 'Asking requires the assist:read scope.',
                'provider' => null,
            ];
        }
        if ($sources === []) {
            return [
                'text' => '',
                'sources' => [],
                'empty' => 'No sources have data for a summary yet.',
                'provider' => null,
            ];
        }
        $facts = $this->factLines($brief);
        $prompt = "Write two short sentences for a home briefing. Use only these facts. Do not invent numbers.\n" . implode("\n", $facts);
        try {
            $answer = (new AssistService($this->db))->ask($userId, $prompt, 'command', $access);
            $text = trim((string) ($answer['text'] ?? ''));
            if ($text === '' || empty($answer['ok'])) {
                return [
                    'text' => '',
                    'sources' => $sources,
                    'empty' => 'The assistant could not write a summary from the current sources.',
                    'provider' => $answer['provider'] ?? null,
                ];
            }

            return [
                'text' => $text,
                'sources' => $sources,
                'empty' => null,
                'provider' => $answer['provider'] ?? ($answer['route'] ?? null),
            ];
        } catch (\Throwable) {
            return [
                'text' => '',
                'sources' => $sources,
                'empty' => 'The assistant could not write a summary from the current sources.',
                'provider' => null,
            ];
        }
    }

    /**
     * @return array{done: int, total: int, left: int, label: string}|null
     */
    private function habits(int $userId): ?array
    {
        try {
            $status = $this->svc->habits->todayStatus($userId);
        } catch (\Throwable) {
            return null;
        }
        $items = [];
        foreach ($status['items'] ?? [] as $item) {
            if (($item['kind'] ?? 'habit') === 'goal') {
                continue;
            }
            $items[] = $item;
        }
        if ($items === []) {
            return null;
        }
        $done = 0;
        foreach ($items as $item) {
            if (!empty($item['done']) || !empty($item['done_today'])) {
                $done++;
            }
        }
        $total = count($items);

        return [
            'done' => $done,
            'total' => $total,
            'left' => max(0, $total - $done),
            'label' => $done . '/' . $total,
        ];
    }

    /**
     * @return array{open: int, done: int, overdue: list<array<string, mixed>>, today: list<array<string, mixed>>, ring: array{done: int, total: int, label: string}|null}
     */
    private function todos(int $userId): array
    {
        $empty = ['open' => 0, 'done' => 0, 'overdue' => [], 'today' => [], 'ring' => null];
        try {
            $open = $this->svc->todos->listItemsAll($userId, 'open');
            $done = $this->svc->todos->listItemsAll($userId, 'completed');
        } catch (\Throwable) {
            return $empty;
        }
        $today = $this->clock->today();
        $overdue = [];
        $dueToday = [];
        foreach ($open['items'] ?? [] as $item) {
            $due = (string) ($item['due_date'] ?? '');
            if ($due !== '' && $due < $today) {
                $overdue[] = $item;
            } elseif ($due === $today || $due === '') {
                $dueToday[] = $item;
            }
        }
        $openCount = count($open['items'] ?? []);
        $doneCount = count($done['items'] ?? []);
        $total = $openCount + $doneCount;

        return [
            'open' => $openCount,
            'done' => $doneCount,
            'overdue' => $overdue,
            'today' => $dueToday,
            'ring' => $total === 0 ? null : [
                'done' => $doneCount,
                'total' => $total,
                'label' => $doneCount . '/' . $total,
            ],
        ];
    }

    /**
     * @return array{value: int, goal: int, label: string}|null
     */
    private function steps(int $userId): ?array
    {
        try {
            $latest = (new HealthDays($this->db, $this->clock))->latest($userId);
            $display = (new HealthDisplay($this->db))->get($userId);
        } catch (\Throwable) {
            return null;
        }
        $value = null;
        $today = $this->clock->today();
        foreach ($latest['metrics'] ?? [] as $row) {
            if (($row['metric'] ?? '') === 'steps' && (string) ($row['day'] ?? '') === $today) {
                $value = (int) round((float) $row['value']);
                break;
            }
        }
        if ($value === null) {
            return null;
        }
        $goal = (int) ($display['goal_steps'] ?? 10000);

        return [
            'value' => $value,
            'goal' => $goal,
            'label' => $value >= 1000 ? round($value / 1000, 1) . 'k' : (string) $value,
        ];
    }

    /**
     * @param array{overdue: list<array<string, mixed>>} $todos
     * @return list<array<string, mixed>>
     */
    private function needs(int $userId, array $todos, FactAccess $access): array
    {
        $rows = [];
        $overdue = $todos['overdue'];
        if ($overdue !== []) {
            $oldest = 0;
            $today = $this->clock->today();
            foreach ($overdue as $item) {
                $due = (string) ($item['due_date'] ?? '');
                if ($due === '') {
                    continue;
                }
                $days = (int) ((new \DateTimeImmutable($today))->diff(new \DateTimeImmutable($due))->days);
                $oldest = max($oldest, $days);
            }
            $n = count($overdue);
            $rows[] = [
                'kind' => 'todos',
                'icon' => 'list-checks',
                'title' => $n . ' todo' . ($n === 1 ? ' is' : 's are') . ' overdue',
                'detail' => $oldest > 0 ? 'Oldest is ' . $oldest . ' day' . ($oldest === 1 ? '' : 's') . ' late' : 'Due dates have passed',
                'action' => 'Open',
                'href' => '/todos',
                'tone' => 'bad',
            ];
        }

        if ($this->homelabVisible($access)) {
            try {
                $view = HomelabService::fromDatabase($this->db)->view($userId);
                foreach (Catalog::ids() as $id) {
                    if ($access->isToken() && !$access->allows($id . ':read')) {
                        continue;
                    }
                    if (!empty($view[$id]['configured']) && empty($view[$id]['ready'])) {
                        $rows[] = [
                            'kind' => 'homelab',
                            'icon' => 'triangle-alert',
                            'title' => Catalog::label($id) . ' is down',
                            'detail' => 'Saved, but not enabled or not reachable from settings',
                            'action' => 'Check',
                            'href' => '/homelab#' . $id,
                            'tone' => 'bad',
                        ];
                    }
                }
            } catch (\Throwable) {
            }
        }

        if (!$this->tokenAllows($access, 'calls:read')) {
            return $rows;
        }
        try {
            $calls = $this->svc->calls->listCalls($userId, ['status' => 'needs_return'], false);
            foreach (array_slice($calls['calls'] ?? $calls, 0, 3) as $call) {
                if (!is_array($call)) {
                    continue;
                }
                $rows[] = [
                    'kind' => 'call',
                    'icon' => 'phone',
                    'id' => (int) ($call['id'] ?? 0),
                    'title' => (string) ($call['contact_name'] ?? $call['name'] ?? 'Call back'),
                    'detail' => (string) ($call['call_at_display'] ?? $call['started_at'] ?? $call['call_at'] ?? 'Needs a return'),
                    'action' => 'Mark returned',
                    'href' => '/calls',
                    'tone' => 'warn',
                ];
            }
        } catch (\Throwable) {
        }

        return $rows;
    }

    /**
     * @param array{today: list<array<string, mixed>>} $todos
     * @return list<array{when: string, title: string}>
     */
    private function coming(int $userId, array $todos, FactAccess $access): array
    {
        $rows = [];
        foreach ($todos['today'] as $item) {
            $due = (string) ($item['due_date'] ?? '');
            $rows[] = [
                'when' => $this->whenLabel((string) ($item['due_time'] ?? ''), $due),
                'title' => (string) ($item['title'] ?? $item['text'] ?? 'Todo'),
            ];
        }
        if ($this->tokenAllows($access, 'trips:read')) {
        try {
            foreach ($this->svc->trips->list($userId, ['upcoming' => true])['trips'] ?? [] as $trip) {
                $start = (string) ($trip['start_date'] ?? '');
                if ($start === '') {
                    continue;
                }
                $rows[] = [
                    'when' => $this->whenLabel('', $start),
                    'title' => (string) ($trip['name'] ?? 'Trip'),
                ];
            }
        } catch (\Throwable) {
        }
        }
        if ($this->tokenAllows($access, 'flights:read')) {
        try {
            $flights = \Dashboard\Flight\FlightWatchService::fromDatabase($this->db)->listForDashboard($userId);
            foreach ($flights as $flight) {
                if ($this->exampleFlight($flight)) {
                    continue;
                }
                $dep = (string) ($flight['departure_at'] ?? '');
                $rows[] = [
                    'when' => $this->whenLabel('', $dep),
                    'title' => trim((string) ($flight['ident'] ?? 'Flight') . ' ' . (string) ($flight['status_label'] ?? '')),
                ];
            }
        } catch (\Throwable) {
        }
        }

        return array_slice($rows, 0, 8);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function trip(int $userId, string $today): ?array
    {
        try {
            $trips = $this->svc->trips->list($userId, ['upcoming' => true])['trips'] ?? [];
        } catch (\Throwable) {
            return null;
        }
        $soon = null;
        foreach ($trips as $trip) {
            $start = (string) ($trip['start_date'] ?? '');
            if ($start === '') {
                continue;
            }
            $days = (int) ((new \DateTimeImmutable($today))->diff(new \DateTimeImmutable($start))->format('%r%a'));
            if ($days < 0 || $days > 2) {
                continue;
            }
            $soon = $trip + ['days' => $days];
            break;
        }
        if ($soon === null) {
            return null;
        }

        $card = [
            'name' => (string) ($soon['name'] ?? 'Trip'),
            'destination' => (string) ($soon['destination'] ?? ''),
            'start_date' => (string) ($soon['start_date'] ?? ''),
            'days' => (int) $soon['days'],
            'notes' => (string) ($soon['notes'] ?? ''),
            'flight' => null,
            'leave_label' => null,
        ];
        try {
            $flights = \Dashboard\Flight\FlightWatchService::fromDatabase($this->db)->listForDashboard($userId);
            foreach ($flights as $flight) {
                $dep = (string) ($flight['departure_at'] ?? '');
                if ($this->exampleFlight($flight) || $dep === '' || !str_starts_with($dep, (string) $card['start_date'])) {
                    continue;
                }
                $when = new \DateTimeImmutable($dep, $this->clock->timezone());
                $card['flight'] = [
                    'ident' => (string) ($flight['ident'] ?? 'Flight'),
                    'when' => $when->format('g:i A'),
                    'status' => (string) ($flight['status_label'] ?? ''),
                    'gate' => (string) ($flight['gate'] ?? ''),
                ];
                $mins = (int) floor(($when->getTimestamp() - $this->clock->now()->getTimestamp()) / 60);
                if ($mins > 0) {
                    $card['leave_label'] = intdiv($mins, 60) . ' h ' . ($mins % 60) . ' min';
                }
                break;
            }
        } catch (\Throwable) {
        }

        return $card;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function money(int $userId): ?array
    {
        try {
            $pressure = $this->svc->bills->pressure($userId);
            $budget = $this->svc->plan->budget($userId, (int) substr($this->clock->today(), 0, 4), (int) substr($this->clock->today(), 5, 2));
        } catch (\Throwable) {
            return null;
        }
        if (empty($pressure['configured']) && ($budget['lines'] ?? $budget) === []) {
            return null;
        }
        $left = $pressure['unassigned'] ?? null;
        $payday = (string) ($pressure['next_payday'] ?? '');
        $days = null;
        if ($payday !== '') {
            $days = (int) ((new \DateTimeImmutable($this->clock->today()))->diff(new \DateTimeImmutable($payday))->format('%r%a'));
        }
        $bars = [];
        $lines = is_array($budget['lines'] ?? null) ? $budget['lines'] : (is_array($budget) ? $budget : []);
        foreach (array_slice($lines, 0, 3) as $line) {
            if (!is_array($line) || !isset($line['category'])) {
                continue;
            }
            $bars[] = [
                'label' => (string) $line['category'],
                'actual' => (float) ($line['actual'] ?? 0),
                'planned' => (float) ($line['planned'] ?? 0),
            ];
        }
        if ($left === null && $bars === []) {
            return null;
        }

        return [
            'left' => $left,
            'payday' => $payday,
            'days' => $days,
            'bars' => $bars,
        ];
    }

    /**
     * @return list<array{name: string, detail: string, tone: string}>
     */
    private function servers(int $userId, FactAccess $access): array
    {
        $rows = [];
        $hostOk = $access->isToken() ? $access->allows('system:read') : $access->sessionAdmin();
        $ollamaOk = $access->isToken() ? $access->allows('ollama:read') : $access->sessionAdmin();
        if ($hostOk) {
            try {
                $live = (new HostMonitor($this->db))->live(false);
                $uptime = $live['host']['uptime_seconds'] ?? $live['uptime_seconds'] ?? null;
                if (is_numeric($uptime) && (float) $uptime > 0) {
                    $rows[] = ['name' => 'Dashboard', 'detail' => 'Up ' . (int) floor(((float) $uptime) / 86400) . ' days', 'tone' => 'ok'];
                }
                $disk = $live['disk']['used_pct'] ?? $live['storage']['used_pct'] ?? null;
                if (is_numeric($disk)) {
                    $rows[] = ['name' => 'Storage array', 'detail' => (int) $disk . '% full', 'tone' => ((int) $disk) >= 90 ? 'bad' : 'ok'];
                }
            } catch (\Throwable) {
            }
        }
        if ($ollamaOk) {
            try {
                $ollama = (new OllamaService($this->db))->view();
                $rows[] = [
                    'name' => 'Local AI',
                    'detail' => !empty($ollama['api_ok']) ? 'Ready' : 'Not reachable',
                    'tone' => !empty($ollama['api_ok']) ? 'ok' : 'warn',
                ];
            } catch (\Throwable) {
            }
        }
        try {
            $view = HomelabService::fromDatabase($this->db)->view($userId);
            foreach (['jellyfin' => 'Media server', 'plex' => 'Plex', 'unraid' => 'Unraid'] as $id => $label) {
                if ($access->isToken() && !$access->allows($id . ':read')) {
                    continue;
                }
                if (empty($view[$id]['configured'])) {
                    continue;
                }
                $ready = !empty($view[$id]['ready']);
                $rows[] = [
                    'name' => $label,
                    'detail' => $ready ? 'Ready' : 'Down',
                    'tone' => $ready ? 'ok' : 'bad',
                ];
            }
        } catch (\Throwable) {
        }

        return $rows;
    }

    private function tokenAllows(FactAccess $access, string $scope): bool
    {
        return !$access->isToken() || $access->allows($scope);
    }

    private function homelabVisible(FactAccess $access): bool
    {
        if (!$access->isToken()) {
            return $access->sessionAdmin();
        }
        foreach (Catalog::ids() as $id) {
            if ($access->allows($id . ':read')) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function playing(int $userId): ?array
    {
        try {
            $cached = SpotifyService::fromDatabase($this->db)->playback()->cachedNow($userId, false);
        } catch (\Throwable) {
            return null;
        }
        if (!is_array($cached) || empty($cached['is_playing']) && empty($cached['name'])) {
            if (!is_array($cached) || (empty($cached['name']) && empty($cached['title']))) {
                return null;
            }
        }
        $name = (string) ($cached['name'] ?? $cached['title'] ?? '');
        if ($name === '') {
            return null;
        }

        return [
            'title' => $name,
            'artist' => is_array($cached['artists'] ?? null) ? implode(', ', $cached['artists']) : (string) ($cached['artist'] ?? ''),
            'playing' => !empty($cached['is_playing']),
        ];
    }

    /**
     * @param array<string, mixed>|null $habits
     * @param array<string, mixed> $todos
     * @param array<string, mixed>|null $steps
     * @param list<array<string, mixed>> $needs
     * @param list<array<string, mixed>> $coming
     * @param array<string, mixed>|null $trip
     * @param array<string, mixed>|null $money
     * @param list<array<string, mixed>> $servers
     * @param array<string, mixed>|null $playing
     * @return list<string>
     */
    private function sourceNames(?array $habits, array $todos, ?array $steps, array $needs, array $coming, ?array $trip, ?array $money, array $servers, ?array $playing): array
    {
        $sources = [];
        if ($habits !== null) {
            $sources[] = 'habits';
        }
        if (($todos['ring'] ?? null) !== null || ($todos['overdue'] ?? []) !== []) {
            $sources[] = 'todos';
        }
        if ($steps !== null) {
            $sources[] = 'health';
        }
        if ($money !== null) {
            $sources[] = 'money';
        }
        if ($trip !== null) {
            $sources[] = 'trips';
        }
        if ($servers !== []) {
            $sources[] = 'servers';
        }
        if ($playing !== null) {
            $sources[] = 'spotify';
        }
        if ($coming !== [] && !in_array('todos', $sources, true)) {
            $sources[] = 'calendar';
        }
        if ($needs !== [] && !in_array('todos', $sources, true) && !in_array('servers', $sources, true)) {
            $sources[] = 'alerts';
        }

        return $sources;
    }

    /**
     * @param array<string, mixed> $brief
     * @return list<string>
     */
    private function factLines(array $brief): array
    {
        $lines = [];
        $lines[] = (string) ($brief['needs_line'] ?? '');
        foreach ($brief['needs'] ?? [] as $row) {
            $lines[] = (string) ($row['title'] ?? '') . '. ' . (string) ($row['detail'] ?? '');
        }
        if (is_array($brief['money'] ?? null) && ($brief['money']['left'] ?? null) !== null) {
            $lines[] = 'Money left until payday: ' . $brief['money']['left'];
        }
        if (is_array($brief['trip'] ?? null)) {
            $lines[] = 'Trip: ' . ($brief['trip']['name'] ?? '');
        }

        return array_values(array_filter($lines, static fn (string $line): bool => trim($line) !== ''));
    }

    /** @param array<string, mixed> $flight */
    private function exampleFlight(array $flight): bool
    {
        $ident = strtoupper((string) ($flight['ident'] ?? ''));
        $dep = (string) ($flight['departure_at'] ?? '');

        return in_array($ident, ['AA100', 'UA500', 'DL200'], true) && str_contains($dep, '14:30:00');
    }

    private function whenLabel(string $time, string $stamp): string
    {
        if ($time !== '') {
            return $time;
        }
        if ($stamp === '') {
            return 'Today';
        }
        try {
            $when = new \DateTimeImmutable($stamp, $this->clock->timezone());
        } catch (\Throwable) {
            return $stamp;
        }
        $day = $when->format('Y-m-d');
        $today = $this->clock->today();
        $clock = str_contains($stamp, ':') ? $when->format('g:i A') : '';
        if ($day === $today) {
            return $clock !== '' ? $clock : 'Today';
        }
        $tomorrow = (new \DateTimeImmutable($today, $this->clock->timezone()))->modify('+1 day')->format('Y-m-d');
        if ($day === $tomorrow) {
            return $clock !== '' ? 'Tomorrow ' . $clock : 'Tomorrow';
        }

        return $clock !== '' ? $when->format('D g:i A') : $when->format('D, M j');
    }
}
