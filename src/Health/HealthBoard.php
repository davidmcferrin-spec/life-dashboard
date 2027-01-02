<?php

declare(strict_types=1);

namespace Dashboard\Health;

use Dashboard\DB\Database;
use Dashboard\Support\Clock;

/**
 * Assembles the Health page, day modal, and MCP status summary from stored rows.
 */
final class HealthBoard
{
    /** @var list<string> */
    public const LATEST = [
        'bp', 'glucose', 'resting_hr', 'sleep', 'body', 'body_fat', 'bmr',
        'steps', 'exercise_min', 'distance', 'active_kcal', 'total_kcal', 'speed', 'hydration',
    ];

    /** @var list<string> */
    private const DAY_ORDER = [
        'steps', 'exercise_min', 'distance', 'active_kcal', 'total_kcal', 'speed',
        'body', 'bmr', 'sleep', 'resting_hr', 'hydration', 'bp', 'glucose', 'body_fat',
        'snore_min', 'apnea_ahi',
    ];

    public function __construct(
        private readonly Database $db,
        private readonly Clock $clock,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function board(int $userId, int $days = 30): array
    {
        $days = in_array($days, [1, 7, 30, 90, 365, 0], true) ? $days : 30;
        $long = $days === 365 || $days === 0;
        $today = $this->clock->today();
        $display = $this->display($userId);
        $units = HealthUnits::pack($display['units'], $display['water_unit']);
        $latest = $this->latestMap($userId);
        $summaryDays = $long ? 90 : ($days === 1 ? 7 : $days);
        $summary = (new HealthSummary($this->db, $this->clock))->summary($userId, $summaryDays);
        $sleepSummary = $summaryDays === 30
            ? $summary
            : (new HealthSummary($this->db, $this->clock))->summary($userId, 30);
        $series = $this->seriesFromSummary($summary, $display);
        $allCards = [];
        foreach (self::LATEST as $metric) {
            $card = $this->card($metric, $latest, $series, $display, $units, $today, false);
            if ($card === null) {
                continue;
            }
            if ($long && isset(HealthHistory::METRICS[$metric])) {
                $card['series'] = (new HealthHistory($this->db, $this->clock))->line($userId, $metric, $days);
            }
            $allCards[] = $card;
        }
        $cards = [];
        foreach ($allCards as $card) {
            if (!$display['show_stale'] && !empty($card['stale'])) {
                continue;
            }
            $cards[] = $card;
        }
        $readiness = (new HealthService($this->db, $this->clock))->readiness($userId);
        $setup = (new HealthSummary($this->db, $this->clock))->setup($userId);
        $ingest = (new HealthIngest($this->db, $this->clock))->status($userId);
        $dayList = $this->days($userId, 12, null);
        $week = $this->week($userId, $today, $display, $units);
        $sleepChart = $this->sleepChart($sleepSummary, $today);
        $bp = $this->bpPanel($userId, $latest, $display, $today);

        return [
            'today' => $today,
            'days' => $days,
            'display' => $display,
            'units' => $units,
            'verdict' => $this->verdict($allCards, $readiness, $today),
            'rings' => $this->rings($latest, $readiness, $display, $today),
            'readings' => $this->readings($cards),
            'cards' => $cards,
            'all_cards' => $allCards,
            'reminders' => $this->reminders($latest, $display, $today),
            'sleep' => $sleepChart,
            'bp' => $bp,
            'week' => $week,
            'day_list' => $dayList,
            'sources' => HealthRanges::sourceNote(),
            'bridge' => [
                'connected' => !empty($setup['ready']),
                'last_sync' => $setup['last_sync'],
                'last_sync_label' => $this->syncLabel($setup['last_sync'] ?? null),
                'empty_reason' => $setup['empty_reason'],
                'last_error' => $ingest['last_error'] ?? null,
            ],
            'readiness' => $readiness['row']['readiness_score'] ?? null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function statusSummary(int $userId): array
    {
        $board = $this->board($userId, 30);
        $metrics = [];
        foreach ($board['all_cards'] as $card) {
            $metrics[] = [
                'metric' => $card['metric'],
                'label' => $card['label'],
                'value' => $card['value'],
                'unit' => $card['unit'],
                'display' => $card['display'],
                'status' => $card['status'],
                'status_label' => $card['status_label'],
                'range_status' => $card['range_status'],
                'range_source' => $card['range_source'],
                'as_of' => $card['as_of'],
                'from' => $card['from'],
                'stale' => $card['stale'],
            ];
        }

        return [
            'today' => $board['today'],
            'display' => $board['display'],
            'units' => $board['units'],
            'metrics' => $metrics,
            'sources' => $board['sources'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function days(int $userId, int $limit = 12, ?string $before = null): array
    {
        $today = $this->clock->today();
        $display = $this->display($userId);
        $units = HealthUnits::pack($display['units'], $display['water_unit']);
        $healthDays = new HealthDays($this->db, $this->clock);
        $listed = $healthDays->listDays($userId, $limit, $before);
        $dayKeys = [];
        foreach ($listed['days'] as $row) {
            $dayKeys[] = (string) $row['day'];
        }
        $recordedByDay = $healthDays->recordedForDays($userId, $dayKeys);
        $days = [];
        foreach ($dayKeys as $day) {
            $map = $this->index($recordedByDay[$day] ?? []);
            $days[] = $this->dayRow($day, $today, $map, $display, $units);
        }

        return [
            'today' => $today,
            'days' => $days,
            'has_more' => $listed['has_more'],
            'next_before' => $listed['next_before'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function day(int $userId, string $day, bool $asOf, bool $includeHidden = false): array
    {
        $today = $this->clock->today();
        $display = $this->display($userId);
        $units = HealthUnits::pack($display['units'], $display['water_unit']);
        $payload = (new HealthDays($this->db, $this->clock))->oneDay($userId, $day, true, false, $includeHidden);
        $recorded = $this->index($payload['recorded']);
        $asOfMap = $recorded;
        foreach ($payload['as_of'] as $row) {
            $metric = (string) $row['metric'];
            if (!isset($asOfMap[$metric])) {
                $asOfMap[$metric] = $row;
            }
        }
        $source = $asOf ? $asOfMap : $recorded;
        $source = $this->pairBloodPressure($userId, $source, $asOf, $day);
        $cards = [];
        foreach (self::DAY_ORDER as $metric) {
            $card = $this->card($metric, $source, [], $display, $units, $day, true);
            if ($card === null) {
                continue;
            }
            if (($card['note'] ?? '') === 'Today so far' && $day !== $today) {
                $card['note'] = 'Recorded this day';
            }
            $from = $source[$metric === 'bp' ? 'bp_sys' : ($metric === 'body' ? 'body' : $metric)] ?? null;
            $card['recorded'] = $from !== null && empty($from['as_of']);
            $card['last_known'] = $from !== null && !empty($from['as_of']);
            if (!$asOf && $card['last_known']) {
                continue;
            }
            if ($card['last_known'] && empty($card['stale'])) {
                $card['status_label'] = 'Last known';
                $card['tone'] = 'neutral';
            }
            if ($card['recorded']) {
                $card['delta'] = 'Recorded this day';
            } elseif ($card['last_known']) {
                $card['delta'] = 'From ' . $this->shortDay((string) $card['as_of']);
            }
            $card['as_of_label'] = $this->asOfLabel((string) $card['as_of'], $today);
            $cards[] = $card;
        }

        $when = new \DateTimeImmutable($day);
        $workouts = $payload['workouts'];
        $exercise = $payload['exercise'];
        if ($workouts === [] && $exercise === [] && isset($recorded['exercise_min'])) {
            $exercise = [[
                'title' => 'Exercise',
                'exercise_type' => 'Exercise',
                'duration_min' => (float) $recorded['exercise_min']['value'],
                'started_at' => null,
            ]];
        }
        $activity = $workouts[0]['title'] ?? ($payload['exercise'][0]['exercise_type'] ?? ($payload['exercise'][0]['title'] ?? null));
        $glucoseContext = null;
        foreach ($payload['readings'] ?? [] as $reading) {
            if (($reading['kind'] ?? '') === 'glucose' && empty($reading['hidden']) && !empty($reading['context'])) {
                $glucoseContext = (string) $reading['context'];
            }
        }
        foreach ($cards as &$card) {
            if (($card['metric'] ?? '') === 'glucose' && is_string($glucoseContext) && $glucoseContext !== '') {
                $card['note'] = trim(($card['note'] ?? '') . ' · ' . str_replace('_', ' ', $glucoseContext));
            }
            if (($card['metric'] ?? '') !== 'exercise_min' || ($card['note'] ?? '') !== 'Recorded this day') {
                continue;
            }
            if (is_string($activity) && $activity !== '' && $activity !== 'Exercise') {
                $card['note'] = $activity;
            } else {
                $card['note'] = 'No standard range is applied';
            }
        }
        unset($card);

        return [
            'today' => $today,
            'day' => $payload['day'],
            'weekday' => strtoupper($when->format('l')),
            'date_label' => $when->format('M j, Y'),
            'as_of' => $asOf,
            'units' => $units,
            'cards' => $cards,
            'workouts' => $workouts,
            'exercise' => $exercise,
            'mindfulness' => $payload['mindfulness'],
            'readings' => array_map(static fn (array $row): array => $row + ['text' => self::readingText($row, $display)], $payload['readings'] ?? []),
            'recorded_metrics' => array_keys($recorded),
            'last_known_metrics' => array_values(array_map(
                static fn (array $row): string => (string) $row['metric'],
                $payload['as_of']
            )),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function display(int $userId): array
    {
        return (new HealthDisplay($this->db))->get($userId);
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function latestMap(int $userId): array
    {
        $latest = (new HealthDays($this->db, $this->clock))->latest($userId);

        return $this->pairBloodPressure($userId, $this->index($latest['metrics']));
    }

    /**
     * Keep systolic and diastolic from the same stored day.
     *
     * @param array<string, array<string, mixed>> $map
     * @return array<string, array<string, mixed>>
     */
    private function pairBloodPressure(int $userId, array $map, bool $allowEarlier = true, ?string $onDay = null): array
    {
        $sys = $map['bp_sys'] ?? null;
        $dia = $map['bp_dia'] ?? null;
        if ($sys !== null && $dia !== null && (string) $sys['day'] === (string) $dia['day']) {
            return $map;
        }
        if ($sys === null && $dia === null) {
            return $map;
        }
        if (!$allowEarlier) {
            unset($map['bp_sys'], $map['bp_dia']);

            return $map;
        }
        $bound = $onDay ?? (string) (($sys['day'] ?? '') > ($dia['day'] ?? '') ? $sys['day'] : ($dia['day'] ?? $sys['day']));
        $row = $this->db->fetchOne(
            "SELECT day FROM health_points
             WHERE user_id = ? AND day <= ? AND value IS NOT NULL AND hidden_at IS NULL AND metric IN ('bp_sys', 'bp_dia')
             GROUP BY day
             HAVING COUNT(DISTINCT metric) = 2
             ORDER BY day DESC
             LIMIT 1",
            [$userId, $bound]
        );
        if ($row === null) {
            unset($map['bp_sys'], $map['bp_dia']);

            return $map;
        }
        $pairedDay = (string) $row['day'];
        $paired = $this->index((new HealthDays($this->db, $this->clock))->recordedForDays($userId, [$pairedDay])[$pairedDay] ?? []);
        if (isset($paired['bp_sys'], $paired['bp_dia'])) {
            if ($onDay !== null && $pairedDay !== $onDay) {
                $paired['bp_sys']['as_of'] = true;
                $paired['bp_dia']['as_of'] = true;
            }
            $map['bp_sys'] = $paired['bp_sys'];
            $map['bp_dia'] = $paired['bp_dia'];
        } else {
            unset($map['bp_sys'], $map['bp_dia']);
        }

        return $map;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return array<string, array<string, mixed>>
     */
    private function index(array $rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            $out[(string) $row['metric']] = $row;
        }

        return $out;
    }

    /**
     * @param array<string, array<string, mixed>> $latest
     * @param array<string, list<array{day: string, value: float}>> $series
     * @param array<string, mixed> $display
     * @param array<string, string> $units
     * @return array<string, mixed>|null
     */
    private function card(
        string $metric,
        array $latest,
        array $series,
        array $display,
        array $units,
        string $today,
        bool $dayModal,
    ): ?array {
        if ($metric === 'bp') {
            $sys = $latest['bp_sys'] ?? null;
            $dia = $latest['bp_dia'] ?? null;
            if ($sys === null || $dia === null) {
                return null;
            }
            $asOf = (string) $sys['day'];
            $range = HealthRanges::forMetric('bp', (float) $sys['value'], (float) $dia['value'], (string) $display['ranges_source']);
            $stale = HealthRanges::isStale($asOf, $today);
            $tone = $stale ? 'stale' : $range['tone'];

            return [
                'metric' => 'bp',
                'label' => 'Blood pressure',
                'icon' => 'heart-pulse',
                'value' => (float) $sys['value'],
                'paired' => (float) $dia['value'],
                'unit' => 'mmHg',
                'display' => ((int) round((float) $sys['value'])) . '/' . ((int) round((float) $dia['value'])),
                'status' => $range['status'],
                'range_status' => $range['status'],
                'range_label' => $range['label'],
                'status_label' => $stale ? 'Stale' : $range['label'],
                'tone' => $tone,
                'range_source' => $range['source'],
                'note' => $range['note'],
                'as_of' => $asOf,
                'as_of_label' => $this->asOfLabel($asOf, $today),
                'stale' => $stale,
                'delta' => $dayModal ? ($asOf === $today ? 'Recorded this day' : 'Last known') : 'Only reading stored',
                'series' => $series['bp_sys'] ?? [],
                'from' => HealthSources::name($sys['authority'] ?? null, $sys['origin_pkg'] ?? null),
                'bar' => [
                    'kind' => 'range',
                    'min' => 80,
                    'max' => 180,
                    'value' => (float) $sys['value'],
                    'segments' => [
                        ['from' => 80, 'to' => 120, 'tone' => 'ok'],
                        ['from' => 120, 'to' => 130, 'tone' => 'warn'],
                        ['from' => 130, 'to' => 140, 'tone' => 'mid'],
                        ['from' => 140, 'to' => 180, 'tone' => 'bad'],
                    ],
                ],
            ];
        }

        $row = $latest[$metric] ?? null;
        if ($row === null) {
            return null;
        }
        $raw = (float) $row['value'];
        $asOf = (string) $row['day'];
        $converted = $this->convert($metric, $raw, (string) ($row['unit'] ?? ''), $display);
        $rangeMetric = $metric === 'body' ? 'weight' : $metric;
        $rangeValue = $metric === 'sleep' ? $raw : $converted['value'];
        if ($metric === 'sleep') {
            $rangeValue = $raw;
        }
        $range = HealthRanges::forMetric(
            $rangeMetric === 'weight' ? 'weight' : $metric,
            $metric === 'sleep' || $metric === 'steps' || $metric === 'resting_hr' || $metric === 'glucose' || $metric === 'body_fat'
                ? $raw
                : $converted['value'],
            null,
            (string) $display['ranges_source']
        );
        $stale = HealthRanges::isStale($asOf, $today);
        $tone = $stale ? 'stale' : $range['tone'];
        $statusLabel = $stale ? 'Stale' : $range['label'];
        $note = $range['note'];
        $bar = null;
        if ($metric === 'glucose') {
            $bar = [
                'kind' => 'range', 'min' => 60, 'max' => 180, 'value' => $raw,
                'segments' => [
                    ['from' => 60, 'to' => 70, 'tone' => 'bad'],
                    ['from' => 70, 'to' => 100, 'tone' => 'ok'],
                    ['from' => 100, 'to' => 126, 'tone' => 'warn'],
                    ['from' => 126, 'to' => 180, 'tone' => 'bad'],
                ],
            ];
        } elseif ($metric === 'resting_hr') {
            $bar = [
                'kind' => 'range', 'min' => 40, 'max' => 120, 'value' => $raw,
                'segments' => [
                    ['from' => 40, 'to' => 60, 'tone' => 'neutral'],
                    ['from' => 60, 'to' => 100, 'tone' => 'ok'],
                    ['from' => 100, 'to' => 120, 'tone' => 'warn'],
                ],
            ];
        } elseif ($metric === 'sleep') {
            $goal = (float) $display['goal_sleep_hours'] * 60;
            $pct = $goal > 0 ? (int) round(($raw / $goal) * 100) : 0;
            $note = $pct . '% of ' . rtrim(rtrim(number_format((float) $display['goal_sleep_hours'], 1), '0'), '.') . ' h minimum (CDC/AASM 7 to 9 h)';
            $bar = ['kind' => 'goal', 'value' => $raw, 'goal' => $goal];
        } elseif ($metric === 'body_fat') {
            $bar = [
                'kind' => 'range', 'min' => 2, 'max' => 60, 'value' => $raw,
                'segments' => [
                    ['from' => 2, 'to' => 6, 'tone' => 'neutral'],
                    ['from' => 6, 'to' => 14, 'tone' => 'neutral'],
                    ['from' => 14, 'to' => 18, 'tone' => 'ok'],
                    ['from' => 18, 'to' => 25, 'tone' => 'warn'],
                    ['from' => 25, 'to' => 60, 'tone' => 'bad'],
                ],
            ];
        } elseif ($metric === 'steps') {
            $goal = (int) $display['goal_steps'];
            $pct = $goal > 0 ? (int) round(($raw / $goal) * 100) : 0;
            $note = $pct . '% of ' . number_format($goal) . ' step goal';
            $bar = ['kind' => 'goal', 'value' => $raw, 'goal' => $goal];
        } elseif ($metric === 'hydration') {
            $goalMl = (int) $display['goal_water_ml'];
            $pct = $goalMl > 0 ? (int) round(($raw / $goalMl) * 100) : 0;
            $note = $pct . '% of ' . WaterUnit::text((float) $goalMl, $display['water_unit']) . ' goal when logged';
            $bar = ['kind' => 'goal', 'value' => $raw, 'goal' => $goalMl];
        } elseif ($metric === 'body') {
            $note = 'No goal set';
        } elseif ($metric === 'speed') {
            $note = 'Average speed in ' . $units['speed'];
        } elseif ($metric === 'bmr') {
            $note = 'Basal metabolic rate';
        } elseif ($asOf === $today) {
            $note = 'Today so far';
        }

        $points = $series[$metric] ?? [];
        $delta = $this->delta($metric, $converted['value'], $points, $asOf, $units);

        return [
            'metric' => $metric,
            'label' => $this->label($metric),
            'icon' => $this->icon($metric),
            'value' => $converted['value'],
            'unit' => $converted['unit'],
            'display' => $converted['display'],
            'status' => $range['status'],
            'range_status' => $range['status'],
            'range_label' => $range['label'],
            'status_label' => $statusLabel,
            'tone' => $tone,
            'range_source' => $range['source'],
            'note' => $note,
            'as_of' => $asOf,
            'as_of_label' => $this->asOfLabel($asOf, $today),
            'stale' => $stale,
            'delta' => $stale ? 'No newer reading' : $delta,
            'series' => $points,
            'bar' => $bar,
            'authority' => (string) ($row['authority'] ?? ''),
            'from' => HealthSources::name($row['authority'] ?? null, $row['origin_pkg'] ?? null),
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed> $display
     */
    private static function readingText(array $row, array $display): ?string
    {
        if ($row['value'] === null) {
            return null;
        }
        if ($row['kind'] === 'weight') {
            $shown = self::convert('body', (float) $row['value'], 'kg', $display);

            return $shown['display'] . ' ' . $shown['unit'];
        }

        return $row['kind'] === 'blood_pressure' && $row['value_min'] !== null
            ? (int) round((float) $row['value']) . '/' . (int) round((float) $row['value_min']) . ' mmHg'
            : null;
    }

    /**
     * @param array<string, mixed> $display
     * @return array{value: float, unit: string, display: string}
     */
    public static function convert(string $metric, float $raw, string $unit, array $display): array
    {
        $system = $display['units'];
        if ($metric === 'steps') {
            return ['value' => $raw, 'unit' => '', 'display' => number_format((int) round($raw))];
        }
        if ($metric === 'sleep' || $metric === 'exercise_min') {
            return ['value' => $raw, 'unit' => '', 'display' => HealthUnits::sleepLabel($raw)];
        }
        if ($metric === 'body') {
            $lb = $unit === 'kg' ? $raw * HealthUnits::LB_PER_KG : $raw;
            $shown = HealthUnits::weightFromLb($lb, $system);
            $u = $system === 'metric' ? 'kg' : 'lb';

            return ['value' => $shown, 'unit' => $u, 'display' => number_format($shown, 1)];
        }
        if ($metric === 'distance') {
            $shown = HealthUnits::distanceFromM($raw, $system);
            $u = $system === 'metric' ? 'km' : 'mi';

            return ['value' => $shown, 'unit' => $u, 'display' => number_format($shown, 2)];
        }
        if ($metric === 'speed') {
            $shown = HealthUnits::speedFromMs($raw, $system);
            $u = $system === 'metric' ? 'km/h' : 'mph';

            return ['value' => $shown, 'unit' => $u, 'display' => number_format($shown, 1)];
        }
        if ($metric === 'hydration') {
            $water = $display['water_unit'];

            return ['value' => WaterUnit::value($raw, $water), 'unit' => WaterUnit::label($water), 'display' => WaterUnit::number($raw, $water)];
        }
        if ($metric === 'resting_hr') {
            return ['value' => $raw, 'unit' => 'bpm', 'display' => (string) (int) round($raw)];
        }
        if ($metric === 'glucose') {
            return ['value' => $raw, 'unit' => 'mg/dL', 'display' => (string) (int) round($raw)];
        }
        if ($metric === 'body_fat') {
            return ['value' => $raw, 'unit' => '%', 'display' => number_format($raw, 1)];
        }
        if (in_array($metric, ['bmr', 'active_kcal', 'total_kcal'], true)) {
            $digits = abs($raw - round($raw)) < 0.05 ? 0 : 1;

            return ['value' => $raw, 'unit' => 'kcal', 'display' => number_format($raw, $digits)];
        }

        return ['value' => $raw, 'unit' => $unit, 'display' => rtrim(rtrim(number_format($raw, 1), '0'), '.')];
    }

    /**
     * @param array<string, mixed> $summary
     * @param array<string, mixed> $display
     * @return array<string, list<array{day: string, value: float}>>
     */
    private function seriesFromSummary(array $summary, array $display): array
    {
        $system = $display['units'];
        $out = [];
        foreach ($summary['steps'] ?? [] as $row) {
            $out['steps'][] = ['day' => (string) $row['day'], 'value' => (float) $row['value']];
        }
        foreach ($summary['sleep'] ?? [] as $row) {
            $out['sleep'][] = ['day' => (string) $row['day'], 'value' => (float) $row['minutes']];
        }
        foreach ($summary['resting_hr'] ?? [] as $row) {
            $out['resting_hr'][] = ['day' => (string) $row['day'], 'value' => (float) $row['value']];
        }
        foreach ($summary['weight'] ?? [] as $row) {
            $lb = (float) ($row['lb'] ?? 0);
            $out['body'][] = ['day' => (string) $row['day'], 'value' => HealthUnits::weightFromLb($lb, $system)];
        }
        foreach ($summary['metrics'] ?? [] as $metric => $rows) {
            if (!is_array($rows)) {
                continue;
            }
            foreach ($rows as $row) {
                $raw = (float) $row['value'];
                $converted = $this->convert((string) $metric, $raw, (string) ($row['unit'] ?? ''), $display);
                $out[(string) $metric][] = ['day' => (string) $row['day'], 'value' => $converted['value']];
            }
        }

        return $out;
    }

    /**
     * @param list<array<string, mixed>> $cards
     * @param array<string, mixed> $readiness
     * @return array<string, mixed>
     */
    private function verdict(array $cards, array $readiness, string $today): array
    {
        $by = [];
        foreach ($cards as $card) {
            $by[$card['metric']] = $card;
        }
        $bits = [];
        $chips = [];
        $easy = false;
        if (isset($by['bp']) && in_array($by['bp']['range_status'] ?? $by['bp']['status'], ['stage1', 'stage2', 'crisis'], true)) {
            $easy = true;
            $label = (string) ($by['bp']['range_label'] ?? $by['bp']['status_label']);
            if (!empty($by['bp']['stale'])) {
                $bits[] = 'Blood pressure was ' . $by['bp']['display'] . ' (' . $label . ') on ' . $this->shortDay((string) $by['bp']['as_of']);
                $chips[] = ['text' => 'BP ' . $label . ' · stale', 'tone' => 'stale'];
            } else {
                $bits[] = 'Blood pressure is ' . $by['bp']['display'] . ' (' . $label . ')';
                $chips[] = ['text' => 'BP ' . $label, 'tone' => $by['bp']['tone']];
            }
        }
        if (isset($by['sleep']) && ($by['sleep']['range_status'] ?? $by['sleep']['status']) === 'short') {
            $easy = true;
            $age = !empty($by['sleep']['stale']) ? ' on ' . $this->shortDay((string) $by['sleep']['as_of']) : '';
            $bits[] = 'sleep was ' . $by['sleep']['display'] . ' (under 7 h)' . $age;
            $chips[] = ['text' => 'Sleep below 7 h' . (!empty($by['sleep']['stale']) ? ' · stale' : ''), 'tone' => !empty($by['sleep']['stale']) ? 'stale' : 'warn'];
        }
        if (isset($by['steps']) && ($by['steps']['range_status'] ?? $by['steps']['status']) === 'low') {
            $age = !empty($by['steps']['stale']) ? ' on ' . $this->shortDay((string) $by['steps']['as_of']) : ' so far';
            $bits[] = 'steps are ' . $by['steps']['display'] . $age . ' (low)';
            $chips[] = ['text' => 'Steps low' . (!empty($by['steps']['stale']) ? ' · stale' : ''), 'tone' => !empty($by['steps']['stale']) ? 'stale' : 'warn'];
        }
        if (isset($by['glucose']) && ($by['glucose']['range_status'] ?? $by['glucose']['status']) === 'low') {
            $chips[] = ['text' => 'Glucose: low' . (!empty($by['glucose']['stale']) ? ' · stale' : ''), 'tone' => !empty($by['glucose']['stale']) ? 'stale' : 'bad'];
        }
        if (isset($by['glucose']) && ($by['glucose']['range_status'] ?? $by['glucose']['status']) === 'prediabetes') {
            $chips[] = ['text' => 'Glucose: prediabetes range' . (!empty($by['glucose']['stale']) ? ' · stale' : ''), 'tone' => !empty($by['glucose']['stale']) ? 'stale' : 'warn'];
        }
        if (isset($by['resting_hr']) && ($by['resting_hr']['range_status'] ?? $by['resting_hr']['status']) === 'in_range') {
            $chips[] = ['text' => 'Resting HR in range' . (!empty($by['resting_hr']['stale']) ? ' · stale' : ''), 'tone' => !empty($by['resting_hr']['stale']) ? 'stale' : 'ok'];
        }
        if (isset($by['hydration']) && !empty($by['hydration']['stale'])) {
            $chips[] = ['text' => 'Hydration stale since ' . $this->shortDay((string) $by['hydration']['as_of']), 'tone' => 'stale'];
        }
        $score = $readiness['row']['readiness_score'] ?? null;
        $lead = $easy ? 'Take it easy today.' : 'Here is today.';
        $sentence = $lead;
        if ($bits !== []) {
            $joined = $bits[0];
            if (count($bits) === 2) {
                $joined = $bits[0] . ', and ' . $bits[1];
            } elseif (count($bits) > 2) {
                $joined = implode(', ', array_slice($bits, 0, -1)) . ', and ' . $bits[count($bits) - 1];
            }
            $sentence .= ' ' . ucfirst($joined) . '.';
        }
        if ($score !== null) {
            $sentence .= ' Readiness is ' . (int) $score . '.';
        }
        $when = (new \DateTimeImmutable($today))->format('l, F j, Y');

        return [
            'when' => $when,
            'title' => 'Health today.',
            'sentence' => $sentence,
            'chips' => $chips,
        ];
    }

    /**
     * @param array<string, array<string, mixed>> $latest
     * @param array<string, mixed> $readiness
     * @param array<string, mixed> $display
     * @return list<array<string, mixed>>
     */
    private function rings(array $latest, array $readiness, array $display, string $today): array
    {
        $score = $readiness['row']['readiness_score'] ?? null;
        $readyDay = isset($readiness['row']['day']) ? (string) $readiness['row']['day'] : (string) ($readiness['day'] ?? '');
        $confidence = isset($readiness['row']['readiness_confidence'])
            ? (int) round(((float) $readiness['row']['readiness_confidence']) * 100)
            : null;
        $readyDelta = $confidence === null ? 'No score stored' : 'Confidence ' . $confidence . '%';
        if ($score !== null && $readyDay !== '' && $readyDay !== $today) {
            $readyDelta .= ' · ' . $this->shortDay($readyDay);
        }
        $sleep = isset($latest['sleep']) && (string) $latest['sleep']['day'] === $today ? (float) $latest['sleep']['value'] : null;
        $steps = isset($latest['steps']) && (string) $latest['steps']['day'] === $today ? (float) $latest['steps']['value'] : null;
        $sleepGoal = (float) $display['goal_sleep_hours'] * 60;
        $stepGoal = (int) $display['goal_steps'];
        $sleepShort = $sleep !== null && $sleep < $sleepGoal ? (int) round($sleepGoal - $sleep) : 0;
        $stepsLeft = $steps !== null && $steps < $stepGoal ? (int) round($stepGoal - $steps) : 0;

        return [
            [
                'key' => 'readiness',
                'value' => $score === null ? '—' : (string) (int) $score,
                'sub' => 'of 100',
                'pct' => $score === null ? 0 : ((int) $score) / 100,
                'label' => 'Readiness',
                'delta' => $readyDelta,
                'delta_tone' => 'neutral',
            ],
            [
                'key' => 'sleep',
                'value' => $sleep === null ? '—' : ((string) (int) round(($sleepGoal > 0 ? $sleep / $sleepGoal : 0) * 100)) . '%',
                'sub' => $sleep === null ? '' : HealthUnits::sleepLabel($sleep),
                'pct' => $sleep === null || $sleepGoal <= 0 ? 0 : min(1, $sleep / $sleepGoal),
                'label' => 'Sleep vs ' . rtrim(rtrim(number_format((float) $display['goal_sleep_hours'], 1), '0'), '.') . ' h',
                'delta' => $sleep === null ? 'No sleep today' : ($sleepShort > 0 ? $sleepShort . ' min short' : 'Goal met'),
                'delta_tone' => $sleepShort > 0 ? 'warn' : 'ok',
            ],
            [
                'key' => 'steps',
                'value' => $steps === null ? '—' : ((string) (int) round(($stepGoal > 0 ? $steps / $stepGoal : 0) * 100)) . '%',
                'sub' => $steps === null ? '' : number_format((int) round($steps)),
                'pct' => $steps === null || $stepGoal <= 0 ? 0 : min(1, $steps / $stepGoal),
                'label' => 'Steps vs ' . number_format($stepGoal),
                'delta' => $steps === null ? 'No steps today' : ($stepsLeft > 0 ? number_format($stepsLeft) . ' to go' : 'Goal met'),
                'delta_tone' => $stepsLeft > 0 ? 'warn' : 'ok',
            ],
        ];
    }

    /**
     * @param list<array<string, mixed>> $cards
     * @return list<array<string, mixed>>
     */
    private function readings(array $cards): array
    {
        $want = ['bp', 'glucose', 'resting_hr', 'sleep', 'steps'];
        $out = [];
        foreach ($cards as $card) {
            if (in_array($card['metric'], $want, true)) {
                $out[] = $card;
            }
        }

        return $out;
    }

    /**
     * @param array<string, array<string, mixed>> $latest
     * @param array<string, mixed> $display
     * @return list<array<string, mixed>>
     */
    private function reminders(array $latest, array $display, string $today): array
    {
        $steps = isset($latest['steps']) && (string) $latest['steps']['day'] === $today ? (float) $latest['steps']['value'] : 0.0;
        $sleep = isset($latest['sleep']) ? (float) $latest['sleep']['value'] : 0.0;
        $sleepDay = isset($latest['sleep']) ? (string) $latest['sleep']['day'] : '';
        $yesterday = (new \DateTimeImmutable($today))->modify('-1 day')->format('Y-m-d');
        $sleepLastNight = $sleepDay === $today || $sleepDay === $yesterday;
        $water = isset($latest['hydration']) && (string) $latest['hydration']['day'] === $today ? (float) $latest['hydration']['value'] : 0.0;
        $waterStale = isset($latest['hydration']) && $water <= 0 && HealthRanges::isStale((string) $latest['hydration']['day'], $today);
        $bpToday = isset($latest['bp_sys']) && (string) $latest['bp_sys']['day'] === $today;
        $stepGoal = (int) $display['goal_steps'];
        $sleepGoal = (float) $display['goal_sleep_hours'];
        $waterGoal = (int) $display['goal_water_ml'];
        $waterPct = $waterGoal > 0 ? ((int) round(($water / $waterGoal) * 100)) . '%' : '';

        return [
            [
                'key' => 'steps',
                'title' => 'Walk ' . number_format($stepGoal) . ' steps',
                'detail' => number_format((int) round($steps)) . ' so far today',
                'done' => $steps >= $stepGoal,
                'tone' => $steps >= $stepGoal ? 'ok' : 'warn',
                'pill' => $stepGoal > 0 ? ((int) round(($steps / $stepGoal) * 100)) . '%' : '',
            ],
            [
                'key' => 'sleep',
                'title' => 'Sleep ' . rtrim(rtrim(number_format($sleepGoal, 1), '0'), '.') . ' h',
                'detail' => $sleepDay === ''
                    ? 'No sleep stored'
                    : ($sleepLastNight
                        ? HealthUnits::sleepLabel($sleep) . ' last night'
                        : HealthUnits::sleepLabel($sleep) . ' on ' . $this->shortDay($sleepDay)),
                'done' => $sleep >= $sleepGoal * 60,
                'tone' => $sleep >= $sleepGoal * 60 ? 'ok' : 'warn',
                'pill' => $sleep >= $sleepGoal * 60 ? 'Done' : 'Short',
            ],
            [
                'key' => 'water',
                'title' => 'Drink ' . WaterUnit::text((float) $waterGoal, $display['water_unit']) . ' of water',
                'detail' => $water > 0
                    ? WaterUnit::text($water, $display['water_unit']) . ' logged today'
                    : (isset($latest['hydration'])
                        ? 'Last logged ' . WaterUnit::text((float) $latest['hydration']['value'], $display['water_unit']) . ' on ' . $this->shortDay((string) $latest['hydration']['day'])
                        : 'No water logged'),
                'done' => $water >= $waterGoal,
                'tone' => $water >= $waterGoal ? 'ok' : ($waterStale ? 'stale' : 'warn'),
                'pill' => $water >= $waterGoal ? 'Done' : ($waterStale ? 'Stale' : ($water > 0 ? $waterPct : 'Short')),
            ],
            [
                'key' => 'bp',
                'title' => 'Log blood pressure',
                'detail' => $bpToday
                    ? ((int) round((float) $latest['bp_sys']['value'])) . '/' . ((int) round((float) $latest['bp_dia']['value'])) . ' logged today'
                    : 'No reading logged today',
                'done' => $bpToday,
                'tone' => $bpToday ? 'ok' : 'warn',
                'pill' => $bpToday ? 'Done' : 'Due',
            ],
        ];
    }

    /**
     * @param array<string, mixed> $summary
     * @return array<string, mixed>
     */
    private function sleepChart(array $summary, string $today): array
    {
        $nights = [];
        $total = 0.0;
        $deep = 0.0;
        $count = 0;
        foreach ($summary['sleep'] ?? [] as $row) {
            $minutes = (float) $row['minutes'];
            $nights[] = [
                'day' => (string) $row['day'],
                'minutes' => $minutes,
                'deep' => $row['deep'],
                'light' => $row['light'],
                'rem' => $row['rem'],
                'awake' => $row['awake'],
            ];
            $total += $minutes;
            $deep += (float) ($row['deep'] ?? 0);
            $count++;
        }
        $avg = $count > 0 ? $total / $count : null;
        $last = $nights !== [] ? $nights[count($nights) - 1] : null;

        return [
            'nights' => $nights,
            'average' => $avg,
            'average_label' => $avg === null ? '—' : HealthUnits::sleepLabel($avg),
            'deep_average' => $count > 0 ? $deep / $count : null,
            'deep_label' => $count > 0 ? HealthUnits::sleepLabel($deep / $count) : '—',
            'last' => $last,
            'last_label' => $last === null ? '—' : HealthUnits::sleepLabel((float) $last['minutes']),
            'today' => $today,
        ];
    }

    /**
     * @param array<string, array<string, mixed>> $latest
     * @param array<string, mixed> $display
     * @return array<string, mixed>|null
     */
    private function bpPanel(int $userId, array $latest, array $display, string $today): ?array
    {
        if (!isset($latest['bp_sys'], $latest['bp_dia'])) {
            return null;
        }
        $sys = (float) $latest['bp_sys']['value'];
        $dia = (float) $latest['bp_dia']['value'];
        $range = HealthRanges::forMetric('bp', $sys, $dia, (string) $display['ranges_source']);
        $count = (int) $this->db->fetchScalar(
            "SELECT COUNT(*) FROM (
                SELECT day FROM health_points
                WHERE user_id = ? AND value IS NOT NULL AND hidden_at IS NULL AND metric IN ('bp_sys', 'bp_dia')
                GROUP BY day
                HAVING COUNT(DISTINCT metric) = 2
             ) paired",
            [$userId]
        );
        $note = $count <= 1
            ? 'One reading stored, so there is no trend yet'
            : $count . ' readings stored';

        return [
            'systolic' => $sys,
            'diastolic' => $dia,
            'display' => ((int) round($sys)) . '/' . ((int) round($dia)),
            'status' => $range['status'],
            'status_label' => $range['label'],
            'tone' => $range['tone'],
            'as_of' => (string) $latest['bp_sys']['day'],
            'as_of_label' => $this->asOfLabel((string) $latest['bp_sys']['day'], $today),
            'note' => $note,
            'count' => $count,
            'source' => (string) ($latest['bp_sys']['authority'] ?? ''),
            'origin_pkg' => isset($latest['bp_sys']['origin_pkg']) && $latest['bp_sys']['origin_pkg'] !== null ? (string) $latest['bp_sys']['origin_pkg'] : null,
            'from' => HealthSources::name($latest['bp_sys']['authority'] ?? null, $latest['bp_sys']['origin_pkg'] ?? null),
            'sys_bar' => ['min' => 80, 'max' => 180, 'value' => $sys],
            'dia_bar' => ['min' => 50, 'max' => 120, 'value' => $dia],
        ];
    }

    /**
     * @param array<string, mixed> $display
     * @param array<string, string> $units
     * @return array<string, mixed>
     */
    private function week(int $userId, string $today, array $display, array $units): array
    {
        $from = (new \DateTimeImmutable($today))->modify('-6 days')->format('Y-m-d');
        $days = [];
        $cursor = new \DateTimeImmutable($from);
        $end = new \DateTimeImmutable($today);
        $dayKeys = [];
        while ($cursor <= $end) {
            $dayKeys[] = $cursor->format('Y-m-d');
            $cursor = $cursor->modify('+1 day');
        }
        $healthDays = new HealthDays($this->db, $this->clock);
        $recordedByDay = $healthDays->recordedForDays($userId, $dayKeys);
        $activity = $healthDays->activityOnDays($userId, $dayKeys);
        foreach ($dayKeys as $day) {
            $map = $this->index($recordedByDay[$day] ?? []);
            $steps = isset($map['steps']) ? (float) $map['steps']['value'] : null;
            $sleep = isset($map['sleep']) ? (float) $map['sleep']['value'] : null;
            $water = isset($map['hydration']) ? (float) $map['hydration']['value'] : null;
            $workout = isset($activity[$day]) || isset($map['exercise_min']);
            $bp = isset($map['bp_sys']);
            $days[] = [
                'day' => $day,
                'label' => (new \DateTimeImmutable($day))->format('D'),
                'steps' => $steps === null ? 'none' : ($steps >= (int) $display['goal_steps'] ? 'met' : 'miss'),
                'sleep' => $sleep === null ? 'none' : ($sleep >= ((float) $display['goal_sleep_hours'] * 60) ? 'met' : 'miss'),
                'water' => $water !== null && $water > 0 ? 'logged' : 'none',
                'workout' => $workout ? 'logged' : 'none',
                'bp' => $bp ? 'logged' : 'none',
            ];
        }

        return [
            'from' => $from,
            'to' => $today,
            'days' => $days,
            'units' => $units,
        ];
    }

    /**
     * @param array<string, array<string, mixed>> $map
     * @param array<string, mixed> $display
     * @param array<string, string> $units
     * @return array<string, mixed>
     */
    private function dayRow(string $day, string $today, array $map, array $display, array $units): array
    {
        $steps = isset($map['steps']) ? $this->convert('steps', (float) $map['steps']['value'], '', $display) : null;
        $sleep = isset($map['sleep']) ? $this->convert('sleep', (float) $map['sleep']['value'], 'min', $display) : null;
        $body = isset($map['body']) ? $this->convert('body', (float) $map['body']['value'], (string) $map['body']['unit'], $display) : null;
        $glucose = isset($map['glucose']) ? $this->convert('glucose', (float) $map['glucose']['value'], 'mg/dL', $display) : null;
        $bp = null;
        if (isset($map['bp_sys'], $map['bp_dia'])) {
            $bp = ((int) round((float) $map['bp_sys']['value'])) . '/' . ((int) round((float) $map['bp_dia']['value']));
        }
        $dots = [];
        if (isset($map['steps'])) {
            $dots[] = HealthRanges::forMetric('steps', (float) $map['steps']['value'], null, (string) $display['ranges_source'])['tone'];
        }
        if (isset($map['sleep'])) {
            $dots[] = HealthRanges::forMetric('sleep', (float) $map['sleep']['value'], null, (string) $display['ranges_source'])['tone'];
        }
        if (isset($map['bp_sys'], $map['bp_dia'])) {
            $dots[] = HealthRanges::forMetric('bp', (float) $map['bp_sys']['value'], (float) $map['bp_dia']['value'], (string) $display['ranges_source'])['tone'];
        }
        if (isset($map['glucose'])) {
            $dots[] = HealthRanges::forMetric('glucose', (float) $map['glucose']['value'], null, (string) $display['ranges_source'])['tone'];
        }

        return [
            'day' => $day,
            'label' => (new \DateTimeImmutable($day))->format('D, M j'),
            'today' => $day === $today,
            'steps' => $steps['display'] ?? null,
            'sleep' => $sleep['display'] ?? null,
            'weight' => $body === null ? null : $body['display'] . ' ' . $body['unit'],
            'bp' => $bp,
            'glucose' => $glucose['display'] ?? null,
            'dots' => $dots,
            'units' => $units,
        ];
    }

    /**
     * @param list<array{day: string, value: float}> $series
     * @param array<string, string> $units
     */
    private function delta(string $metric, float $current, array $series, string $asOf, array $units): string
    {
        $prev = null;
        foreach ($series as $point) {
            if ($point['day'] < $asOf) {
                $prev = $point;
            }
        }
        if ($prev === null) {
            return 'Only reading stored';
        }
        $diff = $current - $prev['value'];
        $sign = $diff > 0 ? '+' : '';
        $when = $this->shortDay($prev['day']);
        if ($metric === 'sleep' || $metric === 'exercise_min') {
            $mins = (int) round($diff);
            $prefix = $mins > 0 ? '+' : ($mins < 0 ? '-' : '');

            return $prefix . HealthUnits::sleepLabel((float) abs($mins)) . ' vs ' . $when;
        }
        if ($metric === 'steps') {
            return $sign . number_format((int) round($diff)) . ' vs ' . $when;
        }
        $unit = match ($metric) {
            'body' => ' ' . ($units['weight'] ?? ''),
            'distance' => ' ' . ($units['distance'] ?? ''),
            'speed' => ' ' . ($units['speed'] ?? ''),
            'hydration' => ' ' . ($units['water'] ?? ''),
            'resting_hr' => '',
            default => '',
        };
        $digits = in_array($metric, ['body', 'distance', 'speed', 'body_fat'], true) ? 1 : 0;
        if ($metric === 'distance' || $metric === 'speed') {
            $digits = $metric === 'distance' ? 2 : 1;
        }
        if ($metric === 'hydration') {
            $digits = ($units['water'] ?? '') === 'L' ? 2 : 0;
        }

        return $sign . number_format($diff, $digits) . $unit . ' vs ' . $when;
    }

    private function asOfLabel(string $day, string $today): string
    {
        if ($day === $today) {
            return 'Today';
        }

        return (new \DateTimeImmutable($day))->format('D, M j');
    }

    private function syncLabel(?string $utc): ?string
    {
        if ($utc === null || $utc === '') {
            return null;
        }
        $when = new \DateTimeImmutable($utc, new \DateTimeZone('UTC'));
        $local = $when->setTimezone($this->clock->timezone());
        $zone = $this->clock->timezone()->getName() === 'America/Chicago' ? 'CT' : $local->format('T');

        return 'Last sync ' . $local->format('g:i A') . ' ' . $zone;
    }

    private function shortDay(string $day): string
    {
        return (new \DateTimeImmutable($day))->format('M j');
    }

    public static function label(string $metric): string
    {
        return match ($metric) {
            'glucose' => 'Glucose',
            'resting_hr' => 'Resting heart rate',
            'sleep' => 'Sleep',
            'body' => 'Weight',
            'body_fat' => 'Body fat',
            'bmr' => 'BMR',
            'steps' => 'Steps',
            'exercise_min' => 'Exercise',
            'distance' => 'Distance',
            'active_kcal' => 'Active calories',
            'total_kcal' => 'Total calories',
            'speed' => 'Speed',
            'hydration' => 'Hydration',
            'snore_min' => 'Snoring',
            'apnea_ahi' => 'Apnea',
            default => $metric,
        };
    }

    private function icon(string $metric): string
    {
        return match ($metric) {
            'glucose' => 'droplet',
            'resting_hr' => 'activity',
            'sleep' => 'moon',
            'body' => 'scale',
            'body_fat' => 'percent',
            'bmr' => 'flame',
            'steps' => 'footprints',
            'exercise_min' => 'timer',
            'distance' => 'map-pin',
            'active_kcal' => 'zap',
            'total_kcal' => 'flame',
            'speed' => 'gauge',
            'hydration' => 'glass-water',
            'snore_min' => 'moon',
            'apnea_ahi' => 'wind',
            default => 'activity',
        };
    }
}
