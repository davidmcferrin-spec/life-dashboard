<?php

declare(strict_types=1);

namespace Dashboard\Assist;

use Dashboard\DB\Database;
use Dashboard\Health\HealthBoard;
use Dashboard\Support\Clock;
use Dashboard\Tracking\Services;
use Dashboard\Trips\TravelBoard;

/**
 * Short sentences about the person's own data, for a direct answer or for a model.
 * Each topic asks for the same scope as the page it comes from.
 */
final class DashboardFacts
{
    /** Topic to the scope area and the name used when a key may not read it. */
    private const AREA = [
        'net_worth' => ['money', 'Money'],
        'cash'      => ['money', 'Money'],
        'debts'     => ['money', 'Money'],
        'bills'     => ['money', 'Money'],
        'food'      => ['money', 'Money'],
        'envelopes' => ['money', 'Money'],
        'trip'      => ['trips', 'Travel'],
        'packing'   => ['trips', 'Travel'],
        'health'    => ['health', 'Health'],
        'habits'    => ['metrics', 'Habits'],
        'shopping'  => ['shopping', 'Shopping'],
        'todos'     => ['todos', 'Todos'],
    ];

    private readonly Services $svc;

    private readonly Clock $clock;

    /** @var array<string, mixed>|null */
    private ?array $money = null;

    /** @var array<string, mixed>|null */
    private ?array $travel = null;

    public function __construct(private readonly Database $db)
    {
        $this->svc = Services::fromDatabase($db);
        $this->clock = $this->svc->clock;
    }

    /**
     * One entry per topic. A source that fails says so and does not stop the others.
     *
     * @param list<string> $topics
     * @return list<string>
     */
    public function lines(int $userId, array $topics, FactAccess $access): array
    {
        $out = [];
        foreach ($topics as $topic) {
            if (!isset(self::AREA[$topic])) {
                continue;
            }
            [$area, $label] = self::AREA[$topic];
            if (!$access->allows($area . ':read')) {
                $out[] = $label . ' requires the ' . $area . ' scope.';
                continue;
            }
            try {
                $out[] = $this->topic($userId, $topic, $access);
            } catch (\Throwable $e) {
                error_log('assist facts ' . $topic . ': ' . $e->getMessage());
                $out[] = $label . ' could not be read just now.';
            }
        }

        return array_values(array_unique($out));
    }

    private function topic(int $userId, string $topic, FactAccess $access): string
    {
        return match ($topic) {
            'net_worth' => $this->netWorth($userId),
            'cash'      => $this->cash($userId),
            'debts'     => $this->debts($userId),
            'bills'     => $this->bills($userId),
            'food'      => $this->food($userId),
            'envelopes' => $this->envelopes($userId),
            'trip'      => $this->trip($userId, $access),
            'packing'   => $this->packing($userId, $access),
            'health'    => $this->health($userId),
            'habits'    => $this->habits($userId),
            'shopping'  => $this->shopping($userId),
            'todos'     => $this->todos($userId),
            default     => '',
        };
    }

    private function netWorth(int $userId): string
    {
        $money = $this->money($userId);
        if ($money['accounts'] === []) {
            return 'Net worth is not known. No accounts are on Money yet.';
        }
        $line = 'Net worth is ' . self::usd($money['net_worth']) . ', from the account balances on Money.';
        $outside = array_values(array_filter(
            $money['debts']['items'],
            static fn (array $debt): bool => $debt['account_id'] === null && (float) $debt['balance'] > 0
        ));
        if ($outside !== []) {
            $total = array_sum(array_map(static fn (array $debt): float => (float) $debt['balance'], $outside));
            $line .= ' It leaves out ' . self::usd($total) . ' of debt that is not linked to an account: '
                . self::join(array_column($outside, 'name')) . '.';
        }

        return $line . $this->staleNote($money);
    }

    private function cash(int $userId): string
    {
        $money = $this->money($userId);
        $rows = array_values(array_filter(
            $money['accounts'],
            static fn (array $row): bool => in_array($row['kind'], ['checking', 'savings', 'cash'], true)
        ));
        if ($rows === []) {
            return 'No checking, savings, or cash account is on Money yet.';
        }
        usort($rows, static fn (array $a, array $b): int => (float) $b['balance'] <=> (float) $a['balance']);

        return 'Cash is ' . self::usd($money['cash']) . ': '
            . self::join(array_map(static fn (array $row): string => $row['name'] . ' ' . self::usd($row['balance']), $rows), 6)
            . '.' . $this->staleNote($money);
    }

    private function debts(int $userId): string
    {
        $debts = $this->money($userId)['debts'];
        if ($debts['items'] === []) {
            return 'No debts are listed on Money.';
        }
        $rows = array_map(static function (array $debt): string {
            $line = $debt['name'] . ' ' . self::usd($debt['balance']);
            if ((float) $debt['apr_percent'] > 0) {
                $line .= ' at ' . rtrim(rtrim(number_format((float) $debt['apr_percent'], 2), '0'), '.') . '%';
            }

            return $line;
        }, $debts['items']);

        return 'Debt totals ' . self::usd($debts['total']) . '. In payoff order: ' . self::join($rows, 8) . '.';
    }

    private function bills(int $userId): string
    {
        $open = array_values(array_filter(
            $this->svc->bills->bills($userId)['bills'],
            static fn (array $bill): bool => !$bill['paid'] && $bill['cycle_due_on'] !== null
        ));
        if ($open === []) {
            return 'No unpaid bills are coming up.';
        }
        $today = $this->clock->today();
        $rows = array_map(fn (array $bill): string => $bill['name'] . ' ' . self::usd($bill['amount'])
            . ($bill['cycle_due_on'] < $today ? ' was due ' : ' due ') . $this->day((string) $bill['cycle_due_on']), $open);

        return 'Next unpaid bills: ' . self::join($rows, 6) . '.';
    }

    private function food(int $userId): string
    {
        $week = $this->money($userId)['food_week'];
        $total = $week['total'];
        $line = 'Food this week is ' . self::usd($total['spent']);
        if ($total['target'] !== null) {
            $left = (float) $total['target'] - (float) $total['spent'];
            $line .= ' of ' . self::usd($total['target']) . ', ' . self::usd(abs($left)) . ($left < 0 ? ' over' : ' left');
        }

        return $line . '. The week ends ' . $this->day((string) $week['week_end']) . '.';
    }

    private function envelopes(int $userId): string
    {
        $rows = array_map(function (array $env): string {
            $line = $env['name'] . ($env['job_type'] === 'sinking' ? ' (sinking fund) ' : ' ')
                . self::usd($env['funded']) . ' of ' . self::usd($env['target_amount']);

            return $env['target_on'] !== null ? $line . ' by ' . $this->day((string) $env['target_on']) : $line;
        }, $this->svc->bills->envelopes($userId));

        return $rows === [] ? 'No envelopes or sinking funds are set up.' : 'Envelopes: ' . self::join($rows, 10) . '.';
    }

    private function trip(int $userId, FactAccess $access): string
    {
        $board = $this->travel($userId, $access);
        $next = $board['next'];
        if ($next === null) {
            return $board['ideas'] === [] ? 'No trip is planned.' : 'No trip has a date yet. Ideas: ' . self::join(array_column($board['ideas'], 'name')) . '.';
        }
        $days = (int) $next['days_until'];
        $line = 'The next trip is ' . $next['name'];
        if ((string) ($next['destination'] ?? '') !== '' && $next['destination'] !== $next['name']) {
            $line .= ' to ' . $next['destination'];
        }
        $line .= ', ' . $this->day((string) $next['start_date']);
        if (!empty($next['end_date']) && $next['end_date'] !== $next['start_date']) {
            $line .= ' to ' . $this->day((string) $next['end_date']);
        }
        $line .= $days > 1 ? ', in ' . $days . ' days.' : ($days === 1 ? ', tomorrow.' : ($days === 0 ? ', today.' : ', under way now.'));
        foreach (array_slice($next['flights'], 0, 2) as $flight) {
            $line .= ' Flight ' . $flight['ident'] . ' leaves ' . (new \DateTimeImmutable($flight['departs_at']))->format('D M j \a\t ') . $flight['departs_text'] . '.';
        }

        return $line;
    }

    private function packing(int $userId, FactAccess $access): string
    {
        $next = $this->travel($userId, $access)['next'];
        if ($next === null) {
            return 'No trip is planned, so there is no packing list.';
        }
        if ($next['packing'] === []) {
            return 'The packing list for ' . $next['name'] . ' is empty.';
        }
        $left = array_values(array_filter($next['packing'], static fn (array $item): bool => !$item['done']));
        if ($left === []) {
            return 'Everything on the packing list for ' . $next['name'] . ' is packed.';
        }

        return count($left) . ' of ' . count($next['packing']) . ' left to pack for ' . $next['name'] . ': '
            . self::join(array_column($left, 'text'), 12) . '.';
    }

    private function health(int $userId): string
    {
        $rows = [];
        foreach ((new HealthBoard($this->db, $this->clock))->statusSummary($userId)['metrics'] as $metric) {
            if ($metric['value'] === null) {
                continue;
            }
            $line = trim($metric['label'] . ' ' . $metric['display'] . ' ' . $metric['unit']);
            $day = substr((string) ($metric['as_of'] ?? ''), 0, 10);
            $rows[] = $day !== '' && $day !== $this->clock->today() ? $line . ' (' . $this->day($day) . ')' : $line;
        }

        return $rows === [] ? 'No health readings are stored yet.' : 'Latest health readings: ' . self::join($rows, 10) . '.';
    }

    private function habits(int $userId): string
    {
        $left = [];
        $total = 0;
        foreach ($this->svc->habits->todayStatus($userId)['items'] as $item) {
            if (($item['kind'] ?? 'habit') === 'goal') {
                continue;
            }
            $total++;
            if (empty($item['done'])) {
                $left[] = (string) $item['name'];
            }
        }
        if ($total === 0) {
            return 'No habits are set up.';
        }

        return $left === []
            ? 'All ' . $total . ' habits are done today.'
            : ($total - count($left)) . ' of ' . $total . ' habits are done today. Left: ' . self::join($left, 10) . '.';
    }

    private function shopping(int $userId): string
    {
        $names = array_column($this->svc->shopping->items($userId, null, false, 24, ['include_deferred' => false]), 'name');

        return $names === [] ? 'The shopping list is empty.' : count($names) . ' to buy: ' . self::join($names, 12) . '.';
    }

    private function todos(int $userId): string
    {
        $rows = $this->svc->todos->agentList($userId, ['status' => 'open', 'limit' => 200]);
        $today = $this->clock->today();
        $due = array_values(array_filter(
            $rows,
            static fn (array $row): bool => ($row['due_date'] ?? null) !== null && substr((string) $row['due_date'], 0, 10) <= $today
        ));
        $line = count($rows) . (count($rows) === 1 ? ' open todo.' : ' open todos.');
        if ($due !== []) {
            $line .= ' Due today or earlier: ' . self::join(array_column($due, 'title'), 8) . '.';
        }

        return $line;
    }

    /**
     * @return array<string, mixed>
     */
    private function money(int $userId): array
    {
        return $this->money ??= $this->svc->ledger->summary($userId);
    }

    /**
     * @return array<string, mixed>
     */
    private function travel(int $userId, FactAccess $access): array
    {
        return $this->travel ??= (new TravelBoard($this->db, $this->clock, $this->svc->trips, $this->svc->pages))
            ->read($userId, $access->allows('flights:read'));
    }

    /**
     * @param array<string, mixed> $money
     */
    private function staleNote(array $money): string
    {
        return !empty($money['freshness']['stale']) ? ' Some balances have not been updated in the last ' . $money['freshness']['threshold_hours'] . ' hours.' : '';
    }

    private function day(string $date): string
    {
        $day = new \DateTimeImmutable(substr($date, 0, 10));

        return $day->format(substr($date, 0, 4) === substr($this->clock->today(), 0, 4) ? 'D M j' : 'D M j, Y');
    }

    private static function usd(mixed $amount): string
    {
        $amount = round((float) $amount, 2);

        return ($amount < 0 ? '-$' : '$') . number_format(abs($amount), 2);
    }

    /**
     * @param array<int, mixed> $names
     */
    private static function join(array $names, int $max = 5): string
    {
        $more = count($names) - $max;

        return implode(', ', array_slice(array_map('strval', $names), 0, $max)) . ($more > 0 ? ', and ' . $more . ' more' : '');
    }
}
