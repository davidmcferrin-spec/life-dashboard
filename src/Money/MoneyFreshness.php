<?php

declare(strict_types=1);

namespace Dashboard\Money;

use DateTimeImmutable;
use DateTimeZone;

/**
 * A balance is stale when it was never confirmed, or the confirmation is
 * older than the user's threshold. The comparison uses UTC timestamps.
 */
final class MoneyFreshness
{
    /**
     * @return array{last_synced_at: ?string, stale: bool}
     */
    public static function describe(mixed $syncedAt, int $thresholdHours, DateTimeImmutable $nowUtc): array
    {
        $text = self::normalize($syncedAt);
        if ($text === null) {
            return ['last_synced_at' => null, 'stale' => true];
        }
        $synced = new DateTimeImmutable($text, new DateTimeZone('UTC'));
        $age = $nowUtc->setTimezone(new DateTimeZone('UTC'))->getTimestamp() - $synced->getTimestamp();
        $limit = max(1, $thresholdHours) * 3600;

        return [
            'last_synced_at' => $synced->format('Y-m-d H:i:s'),
            'stale'          => $age >= $limit,
        ];
    }

    /**
     * The combined read: whether anything is stale, the newest balance time,
     * and which accounts are stale.
     *
     * @param list<array<string, mixed>> $accounts
     * @param list<array<string, mixed>> $debts
     * @param list<array<string, mixed>> $pots
     * @param list<array<string, mixed>> $syncErrors
     * @return array<string, mixed>
     */
    public static function summary(array $accounts, array $debts, array $pots, array $syncErrors, int $thresholdHours): array
    {
        $staleAccounts = [];
        $lastBalance = null;
        $stale = $syncErrors !== [];
        foreach ($accounts as $account) {
            $at = isset($account['last_synced_at']) && is_string($account['last_synced_at']) ? $account['last_synced_at'] : null;
            if ($at !== null && ($lastBalance === null || $at > $lastBalance)) {
                $lastBalance = $at;
            }
            if (!empty($account['stale'])) {
                $stale = true;
                $staleAccounts[] = [
                    'id' => (int) $account['id'],
                    'name' => (string) $account['name'],
                    'last_synced_at' => $at,
                ];
            }
        }
        foreach ([$debts, $pots] as $rows) {
            foreach ($rows as $row) {
                if (!empty($row['stale'])) {
                    $stale = true;
                }
            }
        }

        return [
            'threshold_hours' => $thresholdHours,
            'stale' => $stale,
            'last_balance_at' => $lastBalance,
            'stale_accounts' => $staleAccounts,
            'sync_errors' => $syncErrors,
        ];
    }

    public static function normalize(mixed $syncedAt): ?string
    {
        if ($syncedAt === null) {
            return null;
        }
        $text = trim((string) $syncedAt);
        if ($text === '') {
            return null;
        }
        // Bare UTC only. An offset such as -06:00 must stay for the caller to convert.
        if (preg_match('/^(\d{4}-\d{2}-\d{2})[ T](\d{2}:\d{2}:\d{2})(?:\.\d+)?(?:Z|\+00:00)?$/', $text, $m) === 1) {
            return $m[1] . ' ' . $m[2];
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $text) === 1) {
            return $text . ' 00:00:00';
        }

        return null;
    }
}
