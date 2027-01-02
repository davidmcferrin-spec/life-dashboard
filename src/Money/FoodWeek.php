<?php

declare(strict_types=1);

namespace Dashboard\Money;

/**
 * Food weeks run Sunday through Saturday. Groceries and eating out are
 * separate from Food and from Plaid's Food And Drink. All of them count.
 */
final class FoodWeek
{
    /** @var list<string> */
    private const GROCERIES = ['grocery', 'groceries'];

    /** @var list<string> */
    private const EATING_OUT = [
        'eating out', 'dining', 'dining out', 'restaurant', 'restaurants',
        'fast food', 'takeout', 'take-out',
    ];

    public static function bucket(string $category): ?string
    {
        $name = strtolower(trim($category));
        $name = str_replace(['&', '_'], [' and ', ' '], $name);
        $name = trim(preg_replace('/\s+/', ' ', $name) ?? $name);
        if ($name === '') {
            return null;
        }
        if (in_array($name, self::GROCERIES, true) || str_contains($name, 'grocer')) {
            return 'groceries';
        }
        if (
            in_array($name, self::EATING_OUT, true)
            || str_contains($name, 'eating out')
            || str_contains($name, 'restaurant')
            || str_contains($name, 'dining')
            || str_contains($name, 'fast food')
            || str_contains($name, 'takeout')
            || str_contains($name, 'take-out')
            || str_contains($name, 'take out')
            || str_contains($name, 'coffee')
        ) {
            return 'eating_out';
        }
        // Plaid stores the primary category as "Food And Drink". The rest of
        // the money plan uses "Food". Neither is groceries or eating out.
        if ($name === 'food' || $name === 'food and drink' || str_ends_with($name, 'other food and drink')) {
            return 'food';
        }

        return null;
    }

    /**
     * Prefer a groceries or eating-out name. The category id is the split
     * the rest of money uses when the stored text is a parent or blank.
     */
    public static function bucketFromNames(string $category, ?string $named): ?string
    {
        $fromText = self::bucket($category);
        $fromName = $named !== null && $named !== '' ? self::bucket($named) : null;
        if ($fromText === 'groceries' || $fromText === 'eating_out') {
            return $fromText;
        }
        if ($fromName === 'groceries' || $fromName === 'eating_out') {
            return $fromName;
        }

        return $fromText ?? $fromName;
    }

    /**
     * Sunday and Saturday of the week that contains this date.
     *
     * @return array{0: string, 1: string}
     */
    public static function weekContaining(string $date): array
    {
        $day = new \DateTimeImmutable($date);
        $start = $day->modify('-' . (int) $day->format('w') . ' days');

        return [$start->format('Y-m-d'), $start->modify('+6 days')->format('Y-m-d')];
    }

    /**
     * @param array{groceries: float, eating_out: float, food?: float} $current
     * @param array{groceries: float, eating_out: float, food?: float} $previous
     * @return array<string, mixed>
     */
    public static function report(
        string $start,
        string $end,
        string $previousStart,
        array $current,
        array $previous,
        float $groceryTarget,
        float $eatingTarget,
    ): array {
        $groceries = round($current['groceries'], 2);
        $eating = round($current['eating_out'], 2);
        $food = round((float) ($current['food'] ?? 0), 2);
        $prevGroceries = round($previous['groceries'], 2);
        $prevEating = round($previous['eating_out'], 2);
        $prevFood = round((float) ($previous['food'] ?? 0), 2);
        $total = round($groceries + $eating + $food, 2);
        $prevTotal = round($prevGroceries + $prevEating + $prevFood, 2);
        $groceryTarget = round($groceryTarget, 2);
        $eatingTarget = round($eatingTarget, 2);
        $totalTarget = round($groceryTarget + $eatingTarget, 2);

        return [
            'week_start' => $start,
            'week_end'   => $end,
            'groceries'  => ['spent' => $groceries, 'target' => $groceryTarget, 'over' => $groceries > $groceryTarget],
            'eating_out' => ['spent' => $eating, 'target' => $eatingTarget, 'over' => $eating > $eatingTarget],
            'food'       => ['spent' => $food],
            'total'      => ['spent' => $total, 'target' => $totalTarget, 'over' => $total > $totalTarget],
            'two_week_average' => [
                'groceries'  => round(($groceries + $prevGroceries) / 2, 2),
                'eating_out' => round(($eating + $prevEating) / 2, 2),
                'food'       => round(($food + $prevFood) / 2, 2),
                'total'      => round(($total + $prevTotal) / 2, 2),
            ],
            'previous_week' => [
                'week_start' => $previousStart,
                'groceries'  => $prevGroceries,
                'eating_out' => $prevEating,
                'food'       => $prevFood,
                'total'      => $prevTotal,
            ],
        ];
    }
}
