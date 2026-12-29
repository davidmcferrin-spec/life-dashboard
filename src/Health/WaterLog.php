<?php

declare(strict_types=1);

namespace Dashboard\Health;

use Dashboard\Support\Clock;
use Dashboard\Support\ValidationException;
use Dashboard\Tracking\Services;

/**
 * Today's water, in ml. The total is the water_ml tracker that Home, the goal widget, and the Health page read.
 * Nothing here keeps a second total.
 */
final class WaterLog
{
    public const KEY = 'water_ml';

    public const MAX_ML = 3000;

    public function __construct(private readonly Services $svc) {}

    /** @return array{date: string, total_ml: int, goal_ml: int, water_unit: string} */
    public function today(int $userId): array
    {
        $date = $this->svc->clock->today();
        $metric = $this->svc->metrics->findByKey($userId, self::KEY);
        $total = 0.0;
        if ($metric !== null) {
            $total = (float) ($this->svc->points->valuesByDate($userId, (int) $metric['id'], $date, $date)[$date] ?? 0);
        }

        return [
            'date' => $date,
            'total_ml' => (int) round($total),
            'goal_ml' => $this->goal($userId, $metric),
            'water_unit' => WaterUnit::forUser($this->svc->db, $userId),
        ];
    }

    /**
     * Add water, or take some back with a negative amount. A total never goes below zero.
     *
     * @param array<string, mixed> $input ml, and optional client_id and date
     * @return array{date: string, total_ml: int, goal_ml: int, water_unit: string, added_ml: int, repeated: bool}
     */
    public function add(int $userId, array $input): array
    {
        $ml = filter_var($input['ml'] ?? null, FILTER_VALIDATE_INT);
        if ($ml === false || $ml === 0 || abs($ml) > self::MAX_ML) {
            throw ValidationException::withFields(['ml' => 'Log between 1 and ' . number_format(self::MAX_ML) . ' ml at a time.']);
        }
        $client = trim((string) ($input['client_id'] ?? ''));
        if ($client !== '' && preg_match('/^[A-Za-z0-9_-]{8,64}$/', $client) !== 1) {
            throw ValidationException::withFields(['client_id' => 'Client id is 8 to 64 letters, digits, dashes, or underscores.']);
        }
        $today = $this->svc->clock->today();
        $date = $today;
        if (trim((string) ($input['date'] ?? '')) !== '') {
            try {
                $date = Clock::normalizeDate((string) $input['date']);
            } catch (\InvalidArgumentException $e) {
                throw ValidationException::withFields(['date' => $e->getMessage()]);
            }
            // A tap saved while offline keeps its own day. The phone may also be a time zone ahead.
            if ($date < Clock::shiftDate($today, 7) || $date > Clock::shiftDate($today, -1)) {
                throw ValidationException::withFields(['date' => 'Water can be logged for the last 7 days.']);
            }
            $date = min($date, $today);
        }

        return $this->svc->db->transaction(function () use ($userId, $ml, $client, $date): array {
            if ($client !== '') {
                $new = $this->svc->db->execute(
                    'INSERT INTO water_taps (user_id, client_id, ml, local_date) VALUES (?, ?, ?, ?) ON CONFLICT DO NOTHING',
                    [$userId, $client, $ml, $date]
                );
                if ($new === 0) {
                    return $this->today($userId) + ['added_ml' => 0, 'repeated' => true];
                }
                $this->svc->db->execute("DELETE FROM water_taps WHERE user_id = ? AND created_at < (now() AT TIME ZONE 'UTC') - INTERVAL '30 days'", [$userId]);
            }
            $metric = $this->svc->metrics->findByKey($userId, self::KEY) ?? $this->svc->metrics->create($userId, [
                'key' => self::KEY,
                'name' => 'Water intake',
                'kind' => 'number',
                'unit' => 'ml',
                'config' => ['goal' => $this->goal($userId, null), 'decimals' => 0, 'goal_direction' => 'up'],
            ]);
            $this->svc->habits->incrementDatapoint($userId, (int) $metric['id'], null, (float) $ml, $date, 'api');

            return $this->today($userId) + ['added_ml' => $ml, 'repeated' => false];
        });
    }

    /** @param array<string, mixed>|null $metric */
    private function goal(int $userId, ?array $metric): int
    {
        $goal = $metric['config']['goal'] ?? null;
        if (is_numeric($goal) && (float) $goal > 0) {
            return (int) round((float) $goal);
        }

        return (int) (new HealthDisplay($this->svc->db))->get($userId)['goal_water_ml'];
    }
}
