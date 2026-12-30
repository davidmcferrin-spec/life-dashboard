<?php

declare(strict_types=1);

namespace Dashboard\Home;

use Dashboard\Assist\AssistService;
use Dashboard\Assist\FactAccess;
use Dashboard\Calendar\CalendarService;
use Dashboard\DB\Database;
use Dashboard\Documents\DocumentService;
use Dashboard\Health\HealthDays;
use Dashboard\Health\HealthDisplay;
use Dashboard\Health\DrinkLog;
use Dashboard\Health\WaterLog;
use Dashboard\Health\WaterUnit;
use Dashboard\Homelab\Catalog;
use Dashboard\Homelab\HomelabService;
use Dashboard\Homelab\Reach;
use Dashboard\Host\HostMonitor;
use Dashboard\Ollama\OllamaService;
use Dashboard\Settings\PreferenceService;
use Dashboard\Settings\ToolPrefs;
use Dashboard\Spotify\SpotifyService;
use Dashboard\Support\Clock;
use Dashboard\Tracking\Services;

/**
 * Home briefing from stored services. A missing source is omitted or marked empty.
 */
final class HomeBriefing
{
    /** @var array<string, array<string, mixed>>|null */
    private ?array $labView = null;

    /** @var array<string, bool>|null */
    private ?array $labUp = null;

    private bool $probe = false;

    /** Rows in Coming up. */
    private const COMING = 7;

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
     * $probe asks the homelab services whether they answer. A page render leaves it
     * off and shows the last result. The briefing API turns it on.
     *
     * @return array<string, mixed>
     */
    public function assemble(int $userId, bool $admin = false, ?FactAccess $access = null, bool $probe = false): array
    {
        $this->labView = null;
        $this->labUp = null;
        $this->probe = $probe;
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
            'needs_line' => match (count($needs)) {
                0 => 'Nothing needs you right now.',
                1 => 'One thing needs you.',
                default => count($needs) . ' things need you.',
            },
            'rings' => [
                'habits' => $habits,
                'todos' => $todos['ring'],
                'steps' => $steps,
            ],
            'needs' => $needs,
            'coming' => array_slice($coming, 0, self::COMING),
            // Shown only when privacy mode takes rows out of the first ones.
            'coming_more' => array_slice($coming, self::COMING),
            'trip' => $trip,
            'habits' => $this->tokenAllows($access, 'metrics:read') ? $this->habitRows($userId) : [],
            'log' => $this->tokenAllows($access, 'metrics:read') ? $this->quickLog($userId, $today) : null,
            'shopping' => $this->tokenAllows($access, 'shopping:read') ? $this->shopping($userId) : null,
            'notes' => $this->tokenAllows($access, 'pages:read') ? $this->notes($userId) : [],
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
            $answer = (new AssistService($this->db))->ask($userId, $prompt, 'command', $access, false);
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
                // Home hides a sentence, not the whole text, in privacy mode.
                'parts' => Privacy::sentences($text, array_merge($brief['needs'] ?? [], $brief['coming'] ?? [])),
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
            } elseif ($due === $today) {
                $dueToday[] = $item;
            }
        }
        // The ring is about today: what was finished today against that plus what is still due.
        $doneToday = 0;
        foreach ($done['items'] ?? [] as $item) {
            if ($this->localDay((string) ($item['completed_at'] ?? '')) === $today) {
                $doneToday++;
            }
        }
        $left = count($overdue) + count($dueToday);
        $total = $doneToday + $left;

        return [
            'open' => count($open['items'] ?? []),
            'done' => $doneToday,
            'overdue' => $overdue,
            'today' => $dueToday,
            'ring' => $total === 0 ? null : [
                'done' => $doneToday,
                'total' => $total,
                'left' => $left,
                'label' => $doneToday . '/' . $total,
            ],
        ];
    }

    /** Stored stamps are UTC. The day a person means is the local one. */
    private function localDay(string $stamp): string
    {
        if ($stamp === '') {
            return '';
        }
        try {
            return (new \DateTimeImmutable($stamp, new \DateTimeZone('UTC')))->setTimezone($this->clock->timezone())->format('Y-m-d');
        } catch (\Throwable) {
            return '';
        }
    }

    /**
     * @return list<array{id: int, name: string, emoji: string, done: bool, count: bool, detail: string}>
     */
    private function habitRows(int $userId): array
    {
        try {
            $items = $this->svc->habits->todayStatus($userId)['items'];
        } catch (\Throwable) {
            return [];
        }
        $rows = [];
        foreach ($items as $item) {
            if (($item['kind'] ?? '') === 'goal') {
                continue;
            }
            $target = $item['daily_target'] ?? null;
            $streak = (int) ($item['streak'] ?? 0);
            $detail = $streak > 0 ? $streak . ' day' . ($streak === 1 ? '' : 's') . ' in a row' : '';
            if ($target !== null && (float) $target > 1) {
                $detail = rtrim(rtrim(number_format((float) $item['progress'], 1, '.', ''), '0'), '.') . ' of ' . (int) $target;
            }
            $rows[] = [
                'id' => (int) $item['metric_id'],
                'name' => (string) $item['name'],
                'emoji' => (string) ($item['emoji'] ?? ''),
                'done' => !empty($item['done']),
                'count' => $target !== null && (float) $target > 1,
                'detail' => $detail,
            ];
        }

        return $rows;
    }

    /**
     * Mood and water, the two things worth logging from Home.
     *
     * @return array{mood: array{id: int, min: int, max: int, value: int|null, labels: array<int|string, string>}|null, water: array{key: string, value: float, goal: float, unit: string, text: string, buttons: list<array{amount: int, label: string}>, drinks?: array<string, mixed>}|null}|null
     */
    private function quickLog(int $userId, string $today): ?array
    {
        $mood = null;
        $water = null;
        try {
            $scale = $this->svc->metrics->findByKey($userId, 'mood');
            if ($scale !== null && empty($scale['archived'])) {
                $points = $this->svc->points->list($userId, (int) $scale['id'], $today, $today, 1);
                $mood = [
                    'id' => (int) $scale['id'],
                    'min' => (int) ($scale['config']['min'] ?? 1),
                    'max' => (int) ($scale['config']['max'] ?? 5),
                    'value' => $points === [] ? null : (int) round((float) $points[0]['value']),
                    'labels' => is_array($scale['config']['labels'] ?? null) ? $scale['config']['labels'] : [],
                ];
            }
            foreach ($this->svc->habits->todayStatus($userId)['items'] as $item) {
                if (($item['kind'] ?? '') === 'goal' && str_starts_with((string) $item['key'], 'water')) {
                    // The phone and the Health page read water_ml, so it wins over another water tracker.
                    if ($water === null || $item['key'] === WaterLog::KEY) {
                        $water = $this->water($userId, $item);
                    }
                }
            }
        } catch (\Throwable) {
            return null;
        }

        return $mood === null && $water === null ? null : ['mood' => $mood, 'water' => $water];
    }

    /**
     * Value, goal, and button amounts are in the tracker's own unit. text and label are what to show.
     *
     * @param array<string, mixed> $item
     * @return array{key: string, value: float, goal: float, unit: string, text: string, buttons: list<array{amount: int, label: string}>, drinks?: array<string, mixed>}
     */
    private function water(int $userId, array $item): array
    {
        $value = (float) $item['progress'];
        $goal = (float) $item['target'];
        $unit = (string) ($item['unit'] ?? 'oz');
        if ($item['key'] === WaterLog::KEY) {
            $shown = WaterUnit::forUser($this->svc->db, $userId);
            $text = WaterUnit::number($value, $shown) . ' of ' . WaterUnit::text($goal, $shown);
            $buttons = array_map(static fn (int $ml): array => ['amount' => $ml, 'label' => WaterUnit::text($ml, $shown)], WaterUnit::quick($shown));
        } else {
            $plain = static fn (float $number): string => (string) round($number, 1);
            $text = $plain($value) . ' of ' . $plain($goal) . ' ' . $unit;
            $buttons = array_map(static fn (int $amount): array => ['amount' => $amount, 'label' => $amount . ' ' . $unit], $unit === 'ml' ? [250, 500] : [8, 16]);
        }

        return ['key' => (string) $item['key'], 'value' => $value, 'goal' => $goal, 'unit' => $unit, 'text' => $text, 'buttons' => $buttons]
            + ($item['key'] === WaterLog::KEY ? ['drinks' => (new DrinkLog($this->svc))->today($userId)['drinks']] : []);
    }

    /**
     * @return array{open: int, items: list<array{id: int, text: string, amount: string, list: string}>}|null
     */
    private function shopping(int $userId): ?array
    {
        try {
            $names = [];
            $open = 0;
            foreach ($this->svc->shopping->lists($userId) as $list) {
                $names[(int) $list['id']] = (string) $list['name'];
                $open += (int) $list['open_count'];
            }
            $items = [];
            foreach (array_slice($this->svc->shopping->items($userId, null, false, 24, ['include_deferred' => false]), 0, 5) as $item) {
                $items[] = [
                    'id' => (int) $item['id'],
                    'text' => (string) ($item['text'] ?? $item['name'] ?? ''),
                    'amount' => self::amount((float) $item['quantity'], $item['unit'] ?? null),
                    'list' => $names[(int) ($item['list_id'] ?? 0)] ?? '',
                ];
            }
        } catch (\Throwable) {
            return null;
        }

        return $names === [] ? null : ['open' => $open, 'items' => $items];
    }

    /** "2 lb", or nothing for a plain single item. */
    private static function amount(float $quantity, ?string $unit): string
    {
        $number = rtrim(rtrim(number_format($quantity, 3, '.', ''), '0'), '.');

        return $quantity === 1.0 && ($unit === null || $unit === '') ? '' : trim($number . ' ' . $unit);
    }

    /**
     * @return list<array{title: string, href: string}>
     */
    private function notes(int $userId): array
    {
        try {
            $rows = $this->svc->pages->recent($userId, 3);
        } catch (\Throwable) {
            return [];
        }

        return array_map(static fn (array $row): array => [
            'title' => (string) ($row['title'] ?? 'Untitled'),
            'href' => '/brain?page=' . (int) ($row['id'] ?? 0),
        ], $rows);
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
                foreach ($this->labUp($userId) as $id => $up) {
                    if ($up || ($access->isToken() && !$access->allows($id . ':read'))) {
                        continue;
                    }
                    $rows[] = [
                        'kind' => 'homelab',
                        'icon' => 'server',
                        'title' => Catalog::label($id) . ' is not answering',
                        'detail' => 'No reply at the address saved in Settings',
                        'action' => 'Check',
                        'href' => '/homelab#' . $id,
                        'tone' => 'bad',
                    ];
                }
            } catch (\Throwable) {
            }
        }

        if ($this->tokenAllows($access, 'documents:read')) {
            try {
                foreach ((new DocumentService($this->db, $this->clock))->list($userId, '', -1)['documents'] as $paper) {
                    $rows[] = [
                        'kind' => 'document', 'icon' => 'file-text', 'title' => $paper['name'] . ' has expired', 'detail' => ucfirst($paper['when']),
                        'action' => 'Open', 'href' => '/documents', 'tone' => 'warn',
                    ];
                }
            } catch (\Throwable) {
            }
        }

        if (!$this->tokenAllows($access, 'calls:read') || ToolPrefs::read($this->db, $userId, 'calls')['show_home'] !== true) {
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
                    'title' => 'Call ' . (string) ($call['contact_name'] ?? $call['name'] ?? $call['phone_display'] ?? 'back'),
                    'detail' => trim(implode(', ', array_filter([(string) ($call['reason'] ?? ''), (string) ($call['call_at_display'] ?? '')]))),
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
     * @return list<array{when: string, title: string, href: string}>
     */
    private function coming(int $userId, array $todos, FactAccess $access): array
    {
        $today = $this->clock->today();
        $rows = [];
        foreach ($todos['today'] as $item) {
            $rows[] = ['at' => $today . ' 23:59', 'when' => 'Today', 'title' => (string) ($item['title'] ?? 'Todo'), 'href' => '/todos'];
        }
        if ($this->tokenAllows($access, 'calendar:read')) {
            try {
                $now = $this->clock->now();
                foreach ((new CalendarService($this->db, $this->clock))->events($userId, $today, Clock::shiftDate($today, -7), true)['events'] as $event) {
                    if ($event['ends_at'] !== null && new \DateTimeImmutable($event['ends_at']) < $now) {
                        continue;
                    }
                    $at = $event['all_day'] ? $event['first_day'] : substr((string) $event['starts_at'], 0, 16);
                    $began = $event['all_day'] ? $at < $today : new \DateTimeImmutable((string) $event['starts_at']) <= $now;
                    $rows[] = [
                        'at' => max(str_replace('T', ' ', $at), $today),
                        'when' => $began ? 'Now' : $this->whenLabel($at),
                        'title' => $event['title'],
                        'href' => '/calendar',
                    ];
                }
            } catch (\Throwable) {
            }
        }
        if ($this->tokenAllows($access, 'documents:read')) {
            try {
                foreach ((new DocumentService($this->db, $this->clock))->list($userId, '', 7)['documents'] as $paper) {
                    if ($paper['days_left'] >= 0) {
                        $rows[] = ['at' => $paper['expires_on'], 'when' => $this->whenLabel($paper['expires_on']), 'title' => $paper['name'] . ' expires', 'href' => '/documents'];
                    }
                }
            } catch (\Throwable) {
            }
        }
        if ($this->tokenAllows($access, 'trips:read')) {
            try {
                foreach ($this->svc->trips->list($userId, ['upcoming' => true])['trips'] as $trip) {
                    $start = (string) ($trip['start_date'] ?? '');
                    if ($start === '') {
                        continue;
                    }
                    $rows[] = [
                        'at' => max($start, $today),
                        'when' => $start < $today ? 'Now' : $this->whenLabel($start),
                        'title' => (string) $trip['name'],
                        'href' => '/trips',
                    ];
                }
            } catch (\Throwable) {
            }
        }
        if ($this->tokenAllows($access, 'flights:read')) {
            try {
                foreach (\Dashboard\Flight\FlightWatchService::fromDatabase($this->db)->listForDashboard($userId) as $flight) {
                    $dep = (string) ($flight['departure_at'] ?? '');
                    if ($dep === '' || substr($dep, 0, 10) < $today || $this->exampleFlight($flight)) {
                        continue;
                    }
                    $leaves = $this->leaves($flight);
                    $here = str_contains((string) $flight['departs_text'], '(') ? ' (' . \Dashboard\Flight\FlightTimes::atHome($leaves) . ')' : '';
                    $rows[] = [
                        'at' => $dep,
                        'when' => $this->whenLabel($leaves->format('Y-m-d H:i')) . strrchr(\Dashboard\Flight\FlightTimes::clock($leaves), ' '),
                        'title' => trim('Flight ' . (string) $flight['ident'] . ' ' . (string) ($flight['status_label'] ?? '')) . $here,
                        'href' => '/flights',
                    ];
                }
            } catch (\Throwable) {
            }
        }
        try {
            $bills = $this->tokenAllows($access, 'money:read') ? $this->svc->bills->pressure($userId)['bills'] : [];
            $week = (new \DateTimeImmutable($today))->modify('+7 days')->format('Y-m-d');
            foreach ($bills as $bill) {
                $due = (string) $bill['due_on'];
                if ($due < $today || $due > $week) {
                    continue;
                }
                $rows[] = [
                    'at' => $due . ' 12:00',
                    'when' => $this->whenLabel($due),
                    'title' => $bill['name'] . ', $' . number_format((float) $bill['amount'], 0) . (!empty($bill['autopay']) ? ' autopay' : ''),
                    'href' => '/money',
                ];
            }
        } catch (\Throwable) {
        }
        usort($rows, static fn (array $a, array $b): int => $a['at'] <=> $b['at']);

        return array_map(static function (array $row): array {
            unset($row['at']);

            return $row;
        }, array_slice($rows, 0, self::COMING * 3));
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
                if ($this->exampleFlight($flight) || $dep === '' || !str_starts_with((string) $flight['departs_at'], (string) $card['start_date'])) {
                    continue;
                }
                $when = $this->leaves($flight);
                $card['flight'] = [
                    'ident' => (string) ($flight['ident'] ?? 'Flight'),
                    'when' => (string) $flight['departs_text'],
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
                    $rows[] = ['name' => 'Dashboard', 'detail' => 'Up ' . self::uptime((int) $uptime), 'tone' => 'ok'];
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
            $up = $this->labUp($userId);
            foreach ($this->labView($userId) as $id => $service) {
                if (empty($service['ready']) || ($access->isToken() && !$access->allows($id . ':read'))) {
                    continue;
                }
                if (!$access->isToken() && !$access->sessionAdmin()) {
                    continue;
                }
                $rows[] = [
                    'name' => Catalog::label($id),
                    'detail' => !isset($up[$id]) ? 'Not checked yet' : ($up[$id] ? 'Answering' : 'Not answering'),
                    'tone' => !isset($up[$id]) ? 'idle' : ($up[$id] ? 'ok' : 'bad'),
                ];
            }
        } catch (\Throwable) {
        }

        return $rows;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function labView(int $userId): array
    {
        $view = $this->labView ??= HomelabService::fromDatabase($this->db)->view($userId);
        $out = [];
        foreach (Catalog::ids() as $id) {
            if (is_array($view[$id] ?? null)) {
                $out[$id] = $view[$id];
            }
        }

        return $out;
    }

    /**
     * @return array<string, bool>
     */
    private function labUp(int $userId): array
    {
        return $this->labUp ??= (new Reach($this->db))->read($userId, $this->labView($userId), $this->probe);
    }

    private static function uptime(int $seconds): string
    {
        [$n, $unit] = match (true) {
            $seconds >= 86400 => [intdiv($seconds, 86400), 'day'],
            $seconds >= 3600 => [intdiv($seconds, 3600), 'hour'],
            default => [max(1, intdiv($seconds, 60)), 'minute'],
        };

        return $n . ' ' . $unit . ($n === 1 ? '' : 's');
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
            $spotify = SpotifyService::fromDatabase($this->db);
            $cached = $spotify->library()->withRating($userId, $spotify->playback()->cachedNow($userId, false));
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
            'image_url' => str_starts_with((string) ($cached['image_url'] ?? ''), 'https://') ? (string) $cached['image_url'] : null,
            'rating' => $cached['rating'] ?? null,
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
    private function leaves(array $flight): \DateTimeImmutable
    {
        // Named, so the zone reads PST and not -08:00.
        return (new \DateTimeImmutable((string) $flight['departs_at']))->setTimezone(new \DateTimeZone((string) ($flight['departs_zone'] ?? $flight['timezone'])));
    }

    /** @param array<string, mixed> $flight */
    private function exampleFlight(array $flight): bool
    {
        $ident = strtoupper((string) ($flight['ident'] ?? ''));
        $dep = (string) ($flight['departure_at'] ?? '');

        return in_array($ident, ['AA100', 'UA500', 'DL200'], true) && str_contains($dep, '14:30:00');
    }

    private function whenLabel(string $stamp): string
    {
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
