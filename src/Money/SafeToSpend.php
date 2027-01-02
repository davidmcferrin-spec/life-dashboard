<?php

declare(strict_types=1);

namespace Dashboard\Money;

use Dashboard\DB\Database;

/**
 * Cash left after bills due before the next payday, keeping the floor.
 * Nothing is moved.
 */
final class SafeToSpend
{
    public const DEFAULT_FLOOR = 250.0;

    /**
     * @param list<array<string, mixed>> $accounts
     * @param array<string, mixed> $pressure
     * @return array<string, mixed>
     */
    public static function describe(Database $db, int $userId, array $accounts, array $pressure): array
    {
        $floor = MoneyOptions::floor($db, $userId, $accounts);
        $accountId = $floor['account_id'];
        $balance = 0.0;
        $balanceName = null;
        if ($accountId !== null) {
            foreach ($accounts as $account) {
                if ((int) $account['id'] === $accountId && empty($account['archived'])) {
                    $balance = (float) $account['balance'];
                    $balanceName = (string) $account['name'];
                    break;
                }
            }
        } else {
            foreach ($accounts as $account) {
                if (!empty($account['archived'])) {
                    continue;
                }
                if (in_array($account['kind'], ['checking', 'savings', 'cash'], true)) {
                    $balance += (float) $account['balance'];
                }
            }
        }
        $bills = round((float) ($pressure['pulls_total'] ?? 0) + (float) ($pressure['debt_total'] ?? 0), 2);
        $floorAmount = $floor['amount'] ?? 0.0;
        $result = round($balance - $bills - (float) $floorAmount, 2);

        return [
            'balance' => round($balance, 2),
            'balance_account_id' => $accountId,
            'balance_account' => $balanceName,
            'bills_before_payday' => $bills,
            'floor' => $floor['amount'],
            'floor_account_id' => $accountId,
            'result' => $result,
            'next_payday' => $pressure['next_payday'] ?? null,
        ];
    }
}
