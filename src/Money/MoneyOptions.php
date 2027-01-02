<?php

declare(strict_types=1);

namespace Dashboard\Money;

use Dashboard\DB\Database;
use Dashboard\Settings\SettingsRegistry;
use Dashboard\Support\ValidationException;

/**
 * Per-user money numbers. They live in the database so they are not
 * environment variables. They are not secrets, so the settings form shows them.
 */
final class MoneyOptions
{
    public const DEFAULT_STALE_HOURS = 24;

    public const DEFAULT_GROCERIES = 150.0;

    public const DEFAULT_EATING_OUT = 125.0;

    /** The option that holds this category's weekly limit, or null when a dated category cap does. */
    public static function weeklyKey(string $category): ?string
    {
        return match (strtolower(trim($category))) {
            'groceries' => 'groceries_weekly',
            'eating out' => 'eating_out_weekly',
            default => null,
        };
    }

    /**
     * @return array{stale_hours: int, groceries_weekly: float, eating_out_weekly: float, floor_amount: ?float, floor_account_id: ?int, floor_saved: bool}
     */
    public static function read(Database $db, int $userId): array
    {
        $row = (new SettingsRegistry($db))->getUserJson($userId, 'money.options');
        if ($row === null) {
            return self::defaults();
        }

        $floorSaved = array_key_exists('floor_amount', $row) || array_key_exists('floor_account_id', $row);
        $floorAmount = null;
        if (array_key_exists('floor_amount', $row) && $row['floor_amount'] !== null && $row['floor_amount'] !== '') {
            $floorAmount = (float) $row['floor_amount'];
        }
        $floorAccount = null;
        if (array_key_exists('floor_account_id', $row) && is_numeric($row['floor_account_id']) && (int) $row['floor_account_id'] > 0) {
            $floorAccount = (int) $row['floor_account_id'];
        }

        return [
            'stale_hours'        => (int) ($row['stale_hours'] ?? self::DEFAULT_STALE_HOURS),
            'groceries_weekly'   => (float) ($row['groceries_weekly'] ?? self::DEFAULT_GROCERIES),
            'eating_out_weekly'  => (float) ($row['eating_out_weekly'] ?? self::DEFAULT_EATING_OUT),
            'floor_amount'       => $floorAmount,
            'floor_account_id'   => $floorAccount,
            'floor_saved'        => $floorSaved,
        ];
    }

    /**
     * @return array{stale_hours: int, groceries_weekly: float, eating_out_weekly: float, floor_amount: ?float, floor_account_id: ?int, floor_saved: bool}
     */
    public static function defaults(): array
    {
        return [
            'stale_hours'       => self::DEFAULT_STALE_HOURS,
            'groceries_weekly'  => self::DEFAULT_GROCERIES,
            'eating_out_weekly' => self::DEFAULT_EATING_OUT,
            'floor_amount'      => null,
            'floor_account_id'  => null,
            'floor_saved'       => false,
        ];
    }

    /**
     * The floor in force. Until it is saved, $250 on a Citi checking account
     * when one matches, otherwise unset.
     *
     * @param list<array<string, mixed>> $accounts
     * @return array{amount: ?float, account_id: ?int}
     */
    public static function floor(Database $db, int $userId, array $accounts): array
    {
        $options = self::read($db, $userId);
        if ($options['floor_saved']) {
            $accountId = $options['floor_account_id'];
            if ($accountId !== null) {
                $found = false;
                foreach ($accounts as $account) {
                    if ((int) $account['id'] === $accountId && empty($account['archived'])) {
                        $found = true;
                        break;
                    }
                }
                if (!$found) {
                    $accountId = null;
                }
            }

            return ['amount' => $options['floor_amount'], 'account_id' => $accountId];
        }
        $citi = self::citiChecking($accounts);
        if ($citi === null) {
            return ['amount' => null, 'account_id' => null];
        }

        return ['amount' => SafeToSpend::DEFAULT_FLOOR, 'account_id' => $citi];
    }

    /**
     * @param list<array<string, mixed>> $accounts
     */
    public static function citiChecking(array $accounts): ?int
    {
        $matches = [];
        foreach ($accounts as $account) {
            if (!empty($account['archived']) || (string) ($account['kind'] ?? '') !== 'checking') {
                continue;
            }
            $hay = (string) ($account['name'] ?? '') . ' ' . (string) ($account['institution'] ?? '');
            if (preg_match('/\bciti(?:bank)?\b/i', $hay) === 1) {
                $matches[] = (int) $account['id'];
            }
        }

        return count($matches) === 1 ? $matches[0] : null;
    }

    /**
     * @param array<string, mixed> $input
     * @return array{stale_hours: int, groceries_weekly: float, eating_out_weekly: float, floor_amount: ?float, floor_account_id: ?int, floor_saved: bool}
     */
    public static function save(Database $db, int $userId, array $input): array
    {
        $current = self::read($db, $userId);
        $hours = array_key_exists('stale_hours', $input) ? self::hours($input['stale_hours']) : $current['stale_hours'];
        $groceries = array_key_exists('groceries_weekly', $input)
            ? self::money($input['groceries_weekly'], 'groceries_weekly')
            : $current['groceries_weekly'];
        $eating = array_key_exists('eating_out_weekly', $input)
            ? self::money($input['eating_out_weekly'], 'eating_out_weekly')
            : $current['eating_out_weekly'];
        $floorAmount = $current['floor_amount'];
        $floorAccount = $current['floor_account_id'];
        $floorSaved = $current['floor_saved'];
        if (array_key_exists('floor_amount', $input) || array_key_exists('floor_account_id', $input)) {
            $floorSaved = true;
            if (array_key_exists('floor_amount', $input)) {
                $floorAmount = $input['floor_amount'] === null || $input['floor_amount'] === ''
                    ? null
                    : self::money($input['floor_amount'], 'floor_amount');
            }
            if (array_key_exists('floor_account_id', $input)) {
                $floorAccount = self::accountId($db, $userId, $input['floor_account_id']);
            }
        }
        $stored = [
            'stale_hours' => $hours,
            'groceries_weekly' => $groceries,
            'eating_out_weekly' => $eating,
        ];
        if ($floorSaved) {
            $stored['floor_amount'] = $floorAmount;
            $stored['floor_account_id'] = $floorAccount;
        }
        (new SettingsRegistry($db))->setUserJson($userId, 'money.options', $stored, 'money');

        return self::read($db, $userId);
    }

    private static function hours(mixed $value): int
    {
        if (!is_numeric($value) || (int) $value != (float) $value) {
            throw ValidationException::withFields(['stale_hours' => 'Stale hours must be a whole number.']);
        }
        $hours = (int) $value;
        if ($hours < 1 || $hours > 8760) {
            throw ValidationException::withFields(['stale_hours' => 'Stale hours must be between 1 and 8760.']);
        }

        return $hours;
    }

    private static function money(mixed $value, string $field): float
    {
        if (!is_numeric($value)) {
            throw ValidationException::withFields([$field => 'Enter a number.']);
        }
        $amount = round((float) $value, 2);
        if ($amount < 0 || $amount > 1000000) {
            throw ValidationException::withFields([$field => 'Use an amount from 0 to 1000000.']);
        }

        return $amount;
    }

    private static function accountId(Database $db, int $userId, mixed $value): ?int
    {
        if ($value === null || $value === '' || $value === 0 || $value === '0') {
            return null;
        }
        if (!is_numeric($value) || (int) $value < 1) {
            throw ValidationException::withFields(['floor_account_id' => 'Pick an account.']);
        }
        $id = (int) $value;
        $found = $db->fetchOne(
            'SELECT id FROM money_accounts WHERE id = ? AND user_id = ? AND archived_at IS NULL',
            [$id, $userId]
        );
        if ($found === null) {
            throw ValidationException::withFields(['floor_account_id' => 'Unknown account.']);
        }

        return $id;
    }
}
