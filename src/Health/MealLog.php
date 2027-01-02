<?php

declare(strict_types=1);

namespace Dashboard\Health;

use Dashboard\DB\Database;
use Dashboard\Fitness\FitnessService;
use Dashboard\Support\Clock;
use Dashboard\Support\NotFoundException;
use Dashboard\Support\ValidationException;
use Dashboard\Tracking\HabitService;
use DateTimeImmutable;
use DateTimeZone;

/**
 * What was eaten, when, and what was in it. A meal is a health_samples row of kind meal.
 *
 * Nutrition is an estimate until the person says it is right. Only then does HealthIngest::dayPoints add it to the day,
 * where Fitness reads the protein from.
 */
final class MealLog
{
    public const TYPES = ['breakfast', 'lunch', 'dinner', 'snack', 'other'];

    public const NUTRIENTS = ['kcal' => 'Calories', 'protein_g' => 'Protein', 'carb_g' => 'Carbs', 'fat_g' => 'Fat', 'fiber_g' => 'Fiber'];

    /** The most one meal can hold, to catch a slipped digit. */
    private const MOST = ['kcal' => 10000, 'protein_g' => 1000, 'carb_g' => 2000, 'fat_g' => 1000, 'fiber_g' => 300];

    private const ORIGINS = ['typed', 'recipe', 'ai'];

    /** A glucose reading belongs to the meal before it for this long. */
    private const GLUCOSE_HOURS = 4;

    private const RECENT_DAYS = 90;

    public function __construct(
        private readonly Database $db,
        private readonly Clock $clock,
        private readonly HabitService $habits,
        private readonly HealthService $health,
    ) {}

    /**
     * eaten_at is the moment. With a date alone, the time stays unknown. With neither, it is now.
     * repeat_id copies an earlier meal, and recipe_id takes the name and the protein of a Pantry recipe.
     *
     * @param array<string, mixed> $input
     * @return array{meal: array<string, mixed>, habits: list<array<string, mixed>>, repeated: bool}
     */
    public function add(int $userId, array $input, string $source = 'api'): array
    {
        $client = DrinkLog::clientId($input['client_id'] ?? null);
        $key = 'manual:meal-log:' . ($client === null ? $userId . ':' . bin2hex(random_bytes(12)) : 'client:' . $client);
        if ($client !== null) {
            $have = $this->db->fetchScalar('SELECT id FROM health_samples WHERE user_id = ? AND dedupe_key = ?', [$userId, $key]);
            if (is_numeric($have)) {
                return ['meal' => $this->get($userId, (int) $have), 'habits' => [], 'repeated' => true];
            }
        }
        $input = $this->filled($userId, $input);
        [$at, $timed] = $this->when($input);
        $local = $at->setTimezone($this->clock->timezone());
        $detail = [
            'eaten_on' => $local->format('Y-m-d'),
            'timed' => $timed,
            'meal_type' => ($input['meal_type'] ?? '') === '' ? self::guessType((int) $local->format('G') * 60 + (int) $local->format('i')) : self::type($input['meal_type']),
            'description' => self::text($input['description'] ?? $input['note'] ?? null, 500, 'description', true),
            'items' => HealthLogService::normalizeItems($input['items'] ?? []),
            'eaten_out' => HealthLogService::flag($input['eaten_out'] ?? false, 'eaten_out'),
            'place' => self::text($input['place'] ?? null, 160, 'place'),
            'cost' => self::amount($input['cost'] ?? null, 100000, 'cost'),
            'nutrition' => self::nutrition($input['nutrition'] ?? null, $source),
            'created_at' => $this->clock->utcString($this->clock->now()),
        ];
        $id = $this->db->transaction(function () use ($userId, $at, $detail, $key): ?int {
            $id = $this->db->fetchScalar(
                "INSERT INTO health_samples (user_id, kind, source, started_at, zone_offset_minutes, detail, dedupe_key)
                 VALUES (?, 'meal', 'manual', ?, ?, ?::jsonb, ?) ON CONFLICT (user_id, dedupe_key) DO NOTHING RETURNING id",
                [$userId, $this->clock->utcString($at), $this->offset($at), json_encode($detail, JSON_THROW_ON_ERROR), $key]
            );
            if (is_numeric($id)) {
                $this->note($userId, (int) $id, $detail);
            }

            return is_numeric($id) ? (int) $id : null;
        });
        if ($id === null) {
            // The same tap came in twice at once.
            return ['meal' => $this->get($userId, (int) $this->db->fetchScalar('SELECT id FROM health_samples WHERE user_id = ? AND dedupe_key = ?', [$userId, $key])), 'habits' => [], 'repeated' => true];
        }
        $this->roll($userId, [$detail['eaten_on']], $detail);

        return [
            'meal' => $this->get($userId, $id),
            'habits' => $this->habits->markForMeal($userId, $detail['eaten_on'], $detail['meal_type'], $detail['eaten_out'], $source),
            'repeated' => false,
        ];
    }

    /**
     * Fields that are left out stay as they are. confirmed true says that the estimate is right.
     *
     * @param array<string, mixed> $input
     * @return array{meal: array<string, mixed>}
     */
    public function update(int $userId, int $id, array $input, string $source = 'api'): array
    {
        $row = $this->row($userId, $id);
        $detail = self::detail($row);
        $before = self::dayOf($row, $detail);
        $at = new DateTimeImmutable((string) $row['started_at'], new DateTimeZone('UTC'));
        if (array_key_exists('eaten_at', $input) || array_key_exists('date', $input)) {
            [$at, $detail['timed']] = $this->when($input);
            $detail['eaten_on'] = $this->clock->localDateOf($at);
        }
        foreach (['meal_type', 'description', 'items', 'eaten_out', 'place', 'cost', 'nutrition'] as $field) {
            if (!array_key_exists($field, $input)) {
                continue;
            }
            $value = $input[$field];
            $detail[$field] = match ($field) {
                'meal_type' => self::type($value),
                'description' => self::text($value, 500, $field, true),
                'items' => HealthLogService::normalizeItems($value),
                'eaten_out' => HealthLogService::flag($value, $field),
                'place' => self::text($value, 160, $field),
                'cost' => self::amount($value, 100000, $field),
                'nutrition' => self::nutrition($value, $source),
            };
        }
        if (HealthLogService::flag($input['confirmed'] ?? false, 'confirmed')) {
            if (!is_array($detail['nutrition'] ?? null)) {
                throw ValidationException::withFields(['confirmed' => 'This meal has no nutrition to confirm.']);
            }
            $detail['nutrition']['estimated'] = false;
        }
        $this->db->transaction(function () use ($userId, $id, $at, $detail, $row): void {
            $this->db->execute(
                "UPDATE health_samples SET started_at = ?, zone_offset_minutes = ?, detail = ?::jsonb, updated_at = now() AT TIME ZONE 'UTC' WHERE id = ? AND user_id = ?",
                [$this->clock->utcString($at), $this->offset($at), json_encode($detail, JSON_THROW_ON_ERROR), $id, $userId]
            );
            $this->db->execute("DELETE FROM health_points WHERE user_id = ? AND metric = 'meal' AND dedupe_key = ?", [$userId, $row['dedupe_key']]);
            $this->note($userId, $id, $detail);
        });
        $this->roll($userId, array_values(array_unique([$before, self::dayOf($row, $detail)])), $detail, self::detail($row));

        return ['meal' => $this->get($userId, $id)];
    }

    /** @return array{removed: bool} */
    public function delete(int $userId, int $id): array
    {
        $row = $this->row($userId, $id);
        $this->db->transaction(function () use ($userId, $id, $row): void {
            // A meal from the old meal_logs table has its point under its own key.
            $this->db->execute('DELETE FROM health_points WHERE user_id = ? AND dedupe_key IN (?, ?)', [$userId, 'manual:meal-sample:' . $id, $row['dedupe_key']]);
            $this->db->execute("DELETE FROM health_samples WHERE id = ? AND user_id = ? AND kind = 'meal'", [$id, $userId]);
        });
        $this->roll($userId, [self::dayOf($row, self::detail($row))], self::detail($row));

        return ['removed' => true];
    }

    /**
     * Take back a phone tap by the id the phone gave it.
     *
     * @return array{removed: bool}
     */
    public function undo(int $userId, string $client): array
    {
        $id = $this->db->fetchScalar('SELECT id FROM health_samples WHERE user_id = ? AND dedupe_key = ?', [$userId, 'manual:meal-log:client:' . $client]);

        return is_numeric($id) ? $this->delete($userId, (int) $id) : ['removed' => false];
    }

    /**
     * Meals from one local day to another, newest first, and what each day adds up to.
     *
     * @return array<string, mixed>
     */
    public function list(int $userId, ?string $from, ?string $to, mixed $limit = null, mixed $offset = null, mixed $cursor = null): array
    {
        $to = self::day($to, 'to') ?? $this->clock->today();
        $from = self::day($from, 'from') ?? Clock::shiftDate($to, 13);
        if ($from > $to) {
            throw ValidationException::withFields(['from' => 'The start day is after the end day.']);
        }
        $page = HealthPage::parse($limit, $offset, $cursor, 100, 500);
        $rows = $this->db->fetchAll(
            "SELECT id, detail, started_at FROM health_samples
             WHERE user_id = ? AND kind = 'meal' AND hidden_at IS NULL
               AND COALESCE(detail->>'eaten_on', started_at::date::text) >= ? AND COALESCE(detail->>'eaten_on', started_at::date::text) <= ?
             ORDER BY COALESCE(detail->>'eaten_on', started_at::date::text) DESC, started_at DESC, id DESC
             LIMIT ? OFFSET ?",
            [$userId, $from, $to, $page['limit'] + 1, $page['offset']]
        );
        $cut = HealthPage::slice($rows, $page['limit'], $page['offset']);
        $meals = $this->withGlucose($userId, array_map($this->meal(...), $cut['rows']));

        return [
            'from' => $from, 'to' => $to, 'meals' => $meals, 'days' => $this->days($userId, $from, $to, $meals),
            'limit' => $cut['limit'], 'offset' => $cut['offset'], 'next_cursor' => $cut['next_cursor'],
        ];
    }

    /**
     * Meals to log again with one tap: what was eaten most, and then most lately. The nutrition is that of the newest one.
     *
     * @return array{meals: list<array<string, mixed>>}
     */
    public function recent(int $userId, int $limit = 8): array
    {
        $rows = $this->db->fetchAll(
            "SELECT id, detail, started_at, n FROM (
                 SELECT id, detail, started_at, COUNT(*) OVER (PARTITION BY lower(detail->>'description')) AS n,
                        ROW_NUMBER() OVER (PARTITION BY lower(detail->>'description') ORDER BY started_at DESC, id DESC) AS newest
                 FROM health_samples
                 WHERE user_id = ? AND kind = 'meal' AND hidden_at IS NULL AND started_at >= ?
             ) again WHERE newest = 1 ORDER BY n DESC, started_at DESC LIMIT ?",
            [$userId, $this->clock->utcString($this->clock->now()->modify('-' . self::RECENT_DAYS . ' days')), max(1, min(30, $limit))]
        );

        return ['meals' => array_map(function (array $row): array {
            $meal = $this->meal($row);

            return ['id' => $meal['id'], 'description' => $meal['description'], 'meal_type' => $meal['meal_type'], 'nutrition' => $meal['nutrition'], 'times' => (int) $row['n']];
        }, $rows)];
    }

    public static function guessType(int $minutes): string
    {
        return match (true) {
            $minutes < 4 * 60 => 'snack',
            $minutes < 10 * 60 + 30 => 'breakfast',
            $minutes < 15 * 60 => 'lunch',
            $minutes < 17 * 60 => 'snack',
            $minutes < 22 * 60 => 'dinner',
            default => 'snack',
        };
    }

    /**
     * What a stored meal adds to its day. Nothing when it is still an estimate, or when an app sent the same meal.
     *
     * @param array<string, mixed> $row the meal's sample
     * @param list<array<string, mixed>> $rows the day's samples
     * @return array<string, float>
     */
    public static function counted(array $row, array $rows): array
    {
        $detail = self::detail($row);
        $nutrition = $detail['nutrition'] ?? null;
        if (!is_array($nutrition) || ($nutrition['estimated'] ?? true)) {
            return [];
        }
        foreach ($rows as $other) {
            if ($other['kind'] !== 'nutrition') {
                continue;
            }
            $near = ($detail['timed'] ?? false) && abs(strtotime($other['started_at'] . ' UTC') - strtotime($row['started_at'] . ' UTC')) <= 90 * 60;
            if ($near || (self::detail($other)['meal_type'] ?? '') === ($detail['meal_type'] ?? null)) {
                return [];
            }
        }
        $out = [];
        foreach (array_keys(self::NUTRIENTS) as $key) {
            if (is_numeric($nutrition[$key] ?? null)) {
                $out[$key === 'kcal' ? 'nutrition_kcal' : $key] = (float) $nutrition[$key];
            }
        }

        return $out;
    }

    /**
     * What a repeat or a recipe fills in. A field that was sent is kept.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function filled(int $userId, array $input): array
    {
        $input = array_filter($input, static fn (mixed $value): bool => $value !== null && $value !== '');
        if (isset($input['repeat_id'])) {
            $detail = self::detail($this->row($userId, (int) $input['repeat_id']));

            // Not its type: the same bowl can be lunch today. Not its price or place either.
            return $input + array_intersect_key($detail, array_flip(['description', 'items', 'nutrition']));
        }
        if (isset($input['recipe_id'])) {
            $recipe = $this->db->fetchOne('SELECT name, protein_g FROM pantry_recipes WHERE id = ? AND user_id = ?', [(int) $input['recipe_id'], $userId]);
            if ($recipe === null) {
                throw new NotFoundException('Recipe not found.');
            }
            $servings = self::amount($input['servings'] ?? 1, 20, 'servings') ?? 1.0;
            $input += ['description' => (string) $recipe['name']];
            if ($recipe['protein_g'] !== null) {
                $input += ['nutrition' => ['protein_g' => round((float) $recipe['protein_g'] * $servings, 1), 'from' => 'recipe', 'estimated' => false]];
            }
        }

        return $input;
    }

    /**
     * @param array<string, mixed> $input
     * @return array{0: DateTimeImmutable, 1: bool} the moment, and whether the time of day is known
     */
    private function when(array $input): array
    {
        $at = $input['eaten_at'] ?? null;
        $date = self::day($input['date'] ?? $input['day'] ?? null, 'date');
        if (($at === null || $at === '') && $date !== null) {
            if ($date > $this->clock->today()) {
                throw ValidationException::withFields(['date' => 'Date cannot be in the future.']);
            }

            return [$this->clock->noonOf($date), false];
        }

        return [new DateTimeImmutable(BodyLog::moment($this->clock, $at), new DateTimeZone('UTC')), true];
    }

    /** Minutes the local clock is ahead of UTC at that moment. */
    private function offset(DateTimeImmutable $at): int
    {
        return intdiv($this->clock->timezone()->getOffset($at), 60);
    }

    /**
     * The same meal in the list of daily points, where it has no number.
     *
     * @param array<string, mixed> $detail
     */
    private function note(int $userId, int $id, array $detail): void
    {
        $this->db->execute(
            "INSERT INTO health_points (user_id, metric, day, value, unit, authority, provenance, note, dedupe_key)
             VALUES (?, 'meal', ?, NULL, 'note', 'manual', ?::jsonb, ?, ?)
             ON CONFLICT (user_id, dedupe_key) DO UPDATE SET day = EXCLUDED.day, provenance = EXCLUDED.provenance, note = EXCLUDED.note",
            [
                $userId, $detail['eaten_on'],
                json_encode(['provider' => 'manual', 'source' => 'health_samples', 'sample_id' => $id, 'meal_type' => $detail['meal_type']], JSON_THROW_ON_ERROR),
                $detail['description'], 'manual:meal-sample:' . $id,
            ]
        );
    }

    /**
     * @param list<string> $days
     * @param array<string, mixed> ...$details the meal before and after. One with no nutrition changes no total.
     */
    private function roll(int $userId, array $days, array ...$details): void
    {
        if (array_filter(array_column($details, 'nutrition')) === []) {
            return;
        }
        (new HealthIngest($this->db, $this->clock, $this->health))->reroll($userId, $days);
    }

    /** @return array<string, mixed> */
    private function row(int $userId, int $id): array
    {
        return $this->db->fetchOne("SELECT id, detail, started_at, dedupe_key FROM health_samples WHERE id = ? AND user_id = ? AND kind = 'meal'", [$id, $userId])
            ?? throw new NotFoundException('Meal not found.');
    }

    /** @return array<string, mixed> */
    private function get(int $userId, int $id): array
    {
        return $this->meal($this->row($userId, $id));
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function meal(array $row): array
    {
        $detail = self::detail($row);
        $local = (new DateTimeImmutable((string) $row['started_at'], new DateTimeZone('UTC')))->setTimezone($this->clock->timezone());
        // A meal from before times were kept was saved at noon.
        $timed = ($detail['timed'] ?? false) === true;

        return [
            'id' => (int) $row['id'],
            'date' => self::dayOf($row, $detail),
            'eaten_at' => $timed ? $local->format('Y-m-d\TH:i:sP') : null,
            'time' => $timed ? $local->format('g:i A') : null,
            'meal_type' => (string) ($detail['meal_type'] ?? 'other'),
            'description' => (string) ($detail['description'] ?? ''),
            'items' => is_array($detail['items'] ?? null) ? $detail['items'] : [],
            'eaten_out' => HealthLogService::flag($detail['eaten_out'] ?? false, 'eaten_out'),
            'place' => isset($detail['place']) ? (string) $detail['place'] : null,
            'cost' => isset($detail['cost']) ? round((float) $detail['cost'], 2) : null,
            'nutrition' => is_array($detail['nutrition'] ?? null) ? $detail['nutrition'] : null,
            'created_at' => (string) ($detail['created_at'] ?? $row['started_at']),
        ];
    }

    /**
     * Each glucose reading goes to the last meal before it.
     *
     * @param list<array<string, mixed>> $meals newest first
     * @return list<array<string, mixed>>
     */
    private function withGlucose(int $userId, array $meals): array
    {
        $at = [];
        foreach ($meals as $i => $meal) {
            $meals[$i]['glucose'] = [];
            if ($meal['eaten_at'] !== null) {
                $at[$i] = strtotime($meal['eaten_at']);
            }
        }
        if ($at === []) {
            return $meals;
        }
        $rows = $this->db->fetchAll(
            "SELECT started_at, value, source, origin_pkg FROM health_samples
             WHERE user_id = ? AND kind = 'glucose' AND hidden_at IS NULL AND value IS NOT NULL AND started_at >= ? AND started_at <= ? ORDER BY started_at, id",
            [$userId, gmdate('Y-m-d H:i:s', min($at)), gmdate('Y-m-d H:i:s', max($at) + self::GLUCOSE_HOURS * 3600)]
        );
        foreach ($rows as $row) {
            $when = strtotime($row['started_at'] . ' UTC');
            $before = array_filter($at, static fn (int $meal): bool => $meal <= $when && $when - $meal <= self::GLUCOSE_HOURS * 3600);
            if ($before !== []) {
                $meals[array_search(max($before), $before, true)]['glucose'][] = [
                    'mg_dl' => round((float) $row['value'], 1), 'minutes_after' => intdiv($when - max($before), 60),
                    'from' => HealthSources::name($row['source'], $row['origin_pkg']),
                ];
            }
        }

        return $meals;
    }

    /**
     * The day's totals are the ones Health and Fitness show, so an app's nutrition is in them too. Estimates stand beside them.
     *
     * @param list<array<string, mixed>> $meals
     * @return list<array<string, mixed>>
     */
    private function days(int $userId, string $from, string $to, array $meals): array
    {
        $canonical = new HealthCanonical($this->db, $this->clock, $this->health);
        $totals = [];
        foreach (array_keys(self::NUTRIENTS) as $key) {
            $totals[$key] = $canonical->valuesByDate($userId, $key === 'kcal' ? 'nutrition_kcal' : $key, $from, $to);
        }
        $waiting = [];
        $seen = [];
        foreach ($meals as $meal) {
            $seen[$meal['date']] = true;
            if (($meal['nutrition']['estimated'] ?? false) === true) {
                foreach (array_intersect_key($meal['nutrition'], self::NUTRIENTS) as $key => $amount) {
                    $waiting[$meal['date']][$key] = round(($waiting[$meal['date']][$key] ?? 0) + (float) $amount, 1);
                }
            }
        }
        foreach ($totals as $byDay) {
            $seen += array_fill_keys(array_keys($byDay), true);
        }
        krsort($seen);
        $target = (new FitnessService($this->db, $this->clock))->profile($userId)['profile']['food']['protein_target_g'] ?? null;

        return array_map(static fn (string $day): array => [
            'date' => $day,
            'total' => array_map(static fn (array $byDay): ?float => isset($byDay[$day]) ? round($byDay[$day], 1) : null, $totals),
            'estimated' => $waiting[$day] ?? null,
            'protein_target_g' => is_numeric($target) ? (float) $target : null,
        ], array_map(strval(...), array_keys($seen)));
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function detail(array $row): array
    {
        $detail = is_string($row['detail'] ?? null) ? json_decode($row['detail'], true) : ($row['detail'] ?? []);

        return is_array($detail) ? $detail : [];
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed> $detail
     */
    private static function dayOf(array $row, array $detail): string
    {
        return (string) ($detail['eaten_on'] ?? substr((string) $row['started_at'], 0, 10));
    }

    /**
     * Numbers from an assistant are an estimate unless it says that they are not.
     *
     * @return array<string, mixed>|null
     */
    private static function nutrition(mixed $value, string $source): ?array
    {
        if ($value === null || $value === '' || $value === []) {
            return null;
        }
        if (!is_array($value)) {
            throw ValidationException::withFields(['nutrition' => 'nutrition is an object with kcal, protein_g, carb_g, fat_g, and fiber_g.']);
        }
        $out = [];
        foreach (self::MOST as $key => $most) {
            $number = self::amount($value[$key] ?? null, $most, $key);
            if ($number !== null) {
                $out[$key] = round($number, 1);
            }
        }
        if ($out === []) {
            return null;
        }
        $from = $value['from'] ?? (in_array($source, ['ai', 'mcp'], true) ? 'ai' : 'typed');
        $out['from'] = in_array($from, self::ORIGINS, true) ? $from : 'typed';
        $out['estimated'] = array_key_exists('estimated', $value) ? HealthLogService::flag($value['estimated'], 'estimated') : $out['from'] === 'ai';

        return $out;
    }

    private static function amount(mixed $value, float $most, string $field): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_numeric($value) || (float) $value < 0 || (float) $value > $most) {
            throw ValidationException::withFields([$field => $field . ' must be from 0 to ' . number_format($most) . ', or empty.']);
        }

        return round((float) $value, 2);
    }

    private static function type(mixed $value): string
    {
        $type = is_string($value) ? strtolower(trim($value)) : '';
        if (!in_array($type, self::TYPES, true)) {
            throw ValidationException::withFields(['meal_type' => 'Meal type must be breakfast, lunch, dinner, snack, or other.']);
        }

        return $type;
    }

    private static function text(mixed $value, int $max, string $field, bool $required = false): ?string
    {
        $text = is_scalar($value) ? trim((string) $value) : '';
        if (($required && $text === '') || mb_strlen($text) > $max) {
            throw ValidationException::withFields([$field => ucfirst($field) . " must be 1–{$max} characters."]);
        }

        return $text === '' ? null : $text;
    }

    private static function day(mixed $value, string $field): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        try {
            return Clock::normalizeDate(is_string($value) ? trim($value) : '');
        } catch (\InvalidArgumentException $e) {
            throw ValidationException::withFields([$field => $e->getMessage()]);
        }
    }
}
