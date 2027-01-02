<?php

declare(strict_types=1);

namespace Dashboard\Money;

use Dashboard\DB\Database;
use Dashboard\Knowledge\PageService;
use Dashboard\Support\Clock;
use Dashboard\Support\Csv;
use Dashboard\Support\NotFoundException;
use Dashboard\Support\ValidationException;

/**
 * Accounts, signed transactions, and a weekly review page in the vault.
 * Negative amounts are money out.
 */
final class MoneyService
{
    public const KINDS = ['checking', 'savings', 'credit', 'cash', 'investment', 'other'];

    public function __construct(
        private readonly Database $db,
        private readonly Clock $clock,
        private readonly PageService $pages,
    ) {}

    /**
     * @return list<array<string, mixed>>
     */
    public function accounts(int $userId, bool $includeArchived = false): array
    {
        $sql = 'SELECT * FROM money_accounts WHERE user_id = ?';
        if (!$includeArchived) {
            $sql .= ' AND archived_at IS NULL';
        }
        $sql .= ' ORDER BY name ASC';
        return array_map([$this, 'formatAccount'], $this->db->fetchAll($sql, [$userId]));
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function createAccount(int $userId, array $input): array
    {
        $name = $this->cleanName($input['name'] ?? null);
        $kind = $this->cleanKind($input['kind'] ?? 'checking');
        $balance = $this->cleanAmount($input['balance'] ?? 0, 'balance');
        $institution = $this->optionalInstitution($input['institution'] ?? null);
        $last4 = AccountNumberGuard::last4($input['last4'] ?? null);
        $limit = $this->optionalLimit($input['credit_limit'] ?? null);
        $available = array_key_exists('available_credit', $input) ? $this->optionalAvailable($input['available_credit']) : null;
        if ($this->db->fetchOne('SELECT 1 FROM money_accounts WHERE user_id = ? AND name = ?', [$userId, $name]) !== null) {
            throw ValidationException::withFields(['name' => 'An account with that name already exists.']);
        }
        $synced = $this->clock->utcString($this->clock->now());
        $id = (int) $this->db->fetchScalar(
            'INSERT INTO money_accounts (user_id, name, kind, balance, institution, last4, credit_limit, available_credit, last_synced_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?) RETURNING id',
            [$userId, $name, $kind, $balance, $institution, $last4, $limit, $available, $synced]
        );
        $this->linkCreditDebts($userId, $id, $kind, $last4, $limit);
        $this->touchSnapshot($userId);
        return $this->account($userId, $id);
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function updateAccount(int $userId, int $id, array $input): array
    {
        $account = $this->account($userId, $id);
        $name = array_key_exists('name', $input) ? $this->cleanName($input['name']) : (string) $account['name'];
        $kind = array_key_exists('kind', $input) ? $this->cleanKind($input['kind']) : (string) $account['kind'];
        $balance = array_key_exists('balance', $input) ? $this->cleanAmount($input['balance'], 'balance') : (float) $account['balance'];
        $institution = array_key_exists('institution', $input) ? $this->optionalInstitution($input['institution']) : $account['institution'];
        $last4 = array_key_exists('last4', $input) ? AccountNumberGuard::last4($input['last4']) : $account['last4'];
        $limit = array_key_exists('credit_limit', $input) ? $this->optionalLimit($input['credit_limit']) : $account['credit_limit'];
        $rawAvailable = $this->db->fetchOne(
            'SELECT available_credit FROM money_accounts WHERE id = ? AND user_id = ?',
            [$id, $userId]
        );
        $available = array_key_exists('available_credit', $input)
            ? $this->optionalAvailable($input['available_credit'])
            : $this->storedAvailable($rawAvailable ?? []);
        $synced = array_key_exists('balance', $input)
            ? $this->clock->utcString($this->clock->now())
            : ($account['last_synced_at'] ?? null);
        $this->db->execute(
            "UPDATE money_accounts SET name = ?, kind = ?, balance = ?, institution = ?, last4 = ?, credit_limit = ?, available_credit = ?, last_synced_at = ?, updated_at = (now() AT TIME ZONE 'UTC') WHERE id = ? AND user_id = ?",
            [$name, $kind, $balance, $institution, $last4, $limit, $available, $synced, $id, $userId]
        );
        $this->linkCreditDebts($userId, $id, $kind, $last4, $limit);
        $this->touchSnapshot($userId);
        return $this->account($userId, $id);
    }

    /**
     * Set several balances. dry_run defaults to true. The same account, balance,
     * and as-of is a no-op. An older as-of does not replace a newer confirmation.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function setBalances(int $userId, array $input, string $actor, ?string $tool): array
    {
        $items = $input['items'] ?? $input['accounts'] ?? null;
        if (!is_array($items) || $items === [] || !array_is_list($items)) {
            throw ValidationException::withFields(['items' => 'Give a list of account balances.']);
        }
        if (count($items) > 100) {
            throw ValidationException::withFields(['items' => 'Set at most 100 balances in one call.']);
        }
        $dry = !array_key_exists('dry_run', $input) || $input['dry_run'] !== false && $input['dry_run'] !== 0 && $input['dry_run'] !== '0' && $input['dry_run'] !== 'false';
        $results = [];
        $audit = new \Dashboard\Audit\AuditLog($this->db);
        $touched = false;
        foreach ($items as $index => $item) {
            if (!is_array($item)) {
                $results[] = ['index' => $index, 'ok' => false, 'error' => 'Each item must be an account.'];
                continue;
            }
            try {
                $account = $this->resolveBalanceAccount($userId, $item);
                if (($account['sync_provider'] ?? null) === 'plaid') {
                    throw ValidationException::withFields(['account_id' => 'That account syncs from Plaid.']);
                }
                if (!array_key_exists('balance', $item)) {
                    throw ValidationException::withFields(['balance' => 'Enter a balance.']);
                }
                $balance = $this->cleanAmount($item['balance'], 'balance');
                $asOf = $this->balanceAsOf($item['as_of'] ?? $item['asOf'] ?? null);
                $current = $this->account($userId, (int) $account['id']);
                $storedAt = MoneyFreshness::normalize($current['last_synced_at'] ?? null);
                $sameBalance = abs((float) $current['balance'] - $balance) < 0.001;
                $sameAsOf = $storedAt === $asOf;
                $older = $storedAt !== null && $asOf < $storedAt;
                $unchanged = ($sameBalance && $sameAsOf) || $older;
                if (!$dry && !$unchanged) {
                    $this->db->execute(
                        "UPDATE money_accounts SET balance = ?, last_synced_at = ?, updated_at = (now() AT TIME ZONE 'UTC') WHERE id = ? AND user_id = ?",
                        [$balance, $asOf, (int) $account['id'], $userId]
                    );
                    $touched = true;
                    $audit->record($userId, $actor, $tool, 'POST', '/api/v1/money/accounts/' . (int) $account['id'] . '/update', [
                        'entity' => 'account',
                        'entity_id' => (int) $account['id'],
                        'balance' => $balance,
                        'as_of' => $asOf,
                        'bulk' => true,
                    ]);
                }
                $after = $dry || $unchanged ? $current : $this->account($userId, (int) $account['id']);
                if ($dry && !$unchanged) {
                    $fresh = MoneyFreshness::describe($asOf, MoneyOptions::read($this->db, $userId)['stale_hours'], $this->clock->now());
                    $after['balance'] = $balance;
                    $after['last_synced_at'] = $fresh['last_synced_at'];
                    $after['stale'] = $fresh['stale'];
                }
                $results[] = [
                    'index' => $index,
                    'ok' => true,
                    'account_id' => (int) $account['id'],
                    'name' => (string) $account['name'],
                    'balance' => $balance,
                    'as_of' => $asOf,
                    'unchanged' => $unchanged,
                    'skipped_older' => $older,
                    'applied' => !$dry && !$unchanged,
                    'stale' => (bool) $after['stale'],
                    'last_synced_at' => $after['last_synced_at'],
                ];
            } catch (NotFoundException $e) {
                $results[] = ['index' => $index, 'ok' => false, 'error' => $e->getMessage()];
            } catch (ValidationException $e) {
                $results[] = ['index' => $index, 'ok' => false, 'error' => $e->getMessage(), 'fields' => $e->fields()];
            }
        }
        if ($touched) {
            $this->touchSnapshot($userId);
        }

        return ['dry_run' => $dry, 'results' => $results];
    }

    /**
     * @param array<string, mixed> $item
     * @return array<string, mixed>
     */
    private function resolveBalanceAccount(int $userId, array $item): array
    {
        if (isset($item['account_id']) && is_numeric($item['account_id']) && (int) $item['account_id'] > 0) {
            $account = $this->account($userId, (int) $item['account_id']);
            if (!empty($account['archived'])) {
                throw ValidationException::withFields(['account_id' => 'That account is archived.']);
            }

            return $account;
        }
        $name = trim((string) ($item['name'] ?? $item['account'] ?? ''));
        if ($name === '') {
            throw ValidationException::withFields(['account_id' => 'Give an account id or name.']);
        }
        $account = $this->accountByName($userId, $name);
        if ($account === null || !empty($account['archived'])) {
            throw new NotFoundException('Account not found.');
        }

        return $account;
    }

    private function balanceAsOf(mixed $value): string
    {
        if ($value === null || $value === '') {
            throw ValidationException::withFields(['as_of' => 'Give the as-of time for this balance.']);
        }
        $text = trim((string) $value);
        $normalized = MoneyFreshness::normalize($text);
        if ($normalized === null) {
            try {
                $parsed = new \DateTimeImmutable($text);
                $normalized = $parsed->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
            } catch (\Exception) {
                throw ValidationException::withFields(['as_of' => 'Use a date or a UTC time.']);
            }
        }
        $now = $this->clock->utcString($this->clock->now());
        if ($normalized > $now) {
            throw ValidationException::withFields(['as_of' => 'The as-of time cannot be in the future.']);
        }

        return $normalized;
    }

    public function accountByName(int $userId, string $name): ?array
    {
        $row = $this->db->fetchOne(
            'SELECT * FROM money_accounts WHERE user_id = ? AND lower(name) = lower(?)',
            [$userId, trim($name)]
        );
        return $row === null ? null : $this->formatAccount($row);
    }

    public function recordSnapshot(int $userId): void
    {
        $this->touchSnapshot($userId);
    }

    public function archiveAccount(int $userId, int $id): void
    {
        $this->account($userId, $id);
        $this->db->execute(
            "UPDATE money_accounts SET archived_at = (now() AT TIME ZONE 'UTC'), updated_at = (now() AT TIME ZONE 'UTC') WHERE id = ? AND user_id = ?",
            [$id, $userId]
        );
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function addTransaction(int $userId, array $input, string $source = 'manual'): array
    {
        $account = $this->account($userId, (int) ($input['account_id'] ?? 0));
        $amount = $this->cleanAmount($input['amount'] ?? null, 'amount');
        $date = $this->cleanDate($input['date'] ?? $input['posted_on'] ?? null);
        $payee = $this->optionalText($input['payee'] ?? $input['description'] ?? null, 160);
        $category = $this->optionalText($input['category'] ?? null, 80) ?? 'Uncategorized';
        $note = $this->optionalText($input['note'] ?? null, 2000);
        foreach (['payee' => $payee, 'category' => $category, 'note' => $note] as $field => $text) {
            if ($text !== null) {
                AccountNumberGuard::assertNoFullNumber($text, $field);
            }
        }
        $categoryId = $this->ensureCategory($userId, $category, $amount);
        $dedupe = isset($input['dedupe_key']) && $input['dedupe_key'] !== '' ? mb_substr((string) $input['dedupe_key'], 0, 160) : null;
        if (!in_array($source, ['manual', 'import', 'ai'], true)) {
            $source = 'manual';
        }
        $params = [$userId, (int) $account['id'], $date, $amount, $payee, $category, $categoryId, $note, $dedupe, $source];
        $sql = $dedupe === null
            ? 'INSERT INTO money_transactions (user_id, account_id, posted_on, amount, payee, category, category_id, note, dedupe_key, source)
               VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?) RETURNING id'
            : 'INSERT INTO money_transactions (user_id, account_id, posted_on, amount, payee, category, category_id, note, dedupe_key, source)
               VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
               ON CONFLICT (user_id, dedupe_key) DO UPDATE
                  SET account_id = EXCLUDED.account_id, posted_on = EXCLUDED.posted_on, amount = EXCLUDED.amount,
                      payee = EXCLUDED.payee, category = EXCLUDED.category, category_id = EXCLUDED.category_id,
                      note = EXCLUDED.note, source = EXCLUDED.source
               RETURNING id';
        $id = (int) $this->db->fetchScalar($sql, $params);
        if (array_key_exists('eaten_on', $input)) {
            $eaten = $input['eaten_on'] === null || $input['eaten_on'] === '' ? null : $this->cleanDate($input['eaten_on']);
            $this->db->execute(
                'UPDATE money_transactions SET eaten_on = ? WHERE id = ? AND user_id = ?',
                [$eaten, $id, $userId]
            );
        }
        return $this->applyMerchantRule($userId, $this->transaction($userId, $id), $source);
    }

    /**
     * Monarch-style CSV: Date, Amount, Merchant, Category, Account.
     * Amount is signed (negative = spent).
     *
     * @return array{imported: int, accounts: int}
     */
    public function importCsv(int $userId, string $csv): array
    {
        $rows = Csv::assocRows($csv);
        if ($rows === []) {
            throw ValidationException::withFields(['csv' => 'The file has no rows.']);
        }
        $imported = 0;
        $created = 0;
        foreach ($rows as $row) {
            $date = self::flexDate($row['date'] ?? '');
            $amount = self::flexAmount($row['amount'] ?? '');
            if ($date === null || $amount === null) {
                continue;
            }
            $accountName = mb_substr(trim($row['account'] ?? '') ?: 'Imported', 0, 80);
            $account = $this->findOrCreateAccount($userId, $accountName, $row['account type'] ?? 'checking');
            if ($account['created']) {
                $created++;
            }
            $payee = trim($row['merchant'] ?? $row['payee'] ?? $row['original statement'] ?? '') ?: null;
            $category = trim($row['category'] ?? '') ?: 'Uncategorized';
            $note = trim($row['notes'] ?? $row['note'] ?? '') ?: null;
            $dedupe = 'monarch:' . substr(hash('sha256', json_encode([$date, $amount, $payee, $category, $accountName], JSON_THROW_ON_ERROR)), 0, 40);
            $this->addTransaction($userId, [
                'account_id' => $account['id'],
                'date'       => $date,
                'amount'     => $amount,
                'payee'      => $payee,
                'category'   => $category,
                'note'       => $note,
                'dedupe_key' => $dedupe,
            ], 'import');
            $imported++;
        }
        if ($imported === 0) {
            throw ValidationException::withFields(['csv' => 'No dated amount rows were found. Expected Date and Amount columns.']);
        }
        $this->touchSnapshot($userId);
        return ['imported' => $imported, 'accounts' => $created];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function transactions(
        int $userId,
        ?string $from = null,
        ?string $to = null,
        int $limit = 50,
        ?string $category = null,
        ?string $account = null,
        bool $includeReplaced = false,
    ): array {
        $limit = max(1, min(500, $limit));
        $sql = 'SELECT t.*, a.name AS account_name, o.category AS override_category
                FROM money_transactions t
                JOIN money_accounts a ON a.id = t.account_id
                LEFT JOIN money_category_overrides o ON o.transaction_id = t.id AND o.user_id = t.user_id
                WHERE t.user_id = ?';
        $params = [$userId];
        if ($from !== null && $from !== '') {
            $sql .= ' AND t.posted_on >= ?';
            $params[] = $from;
        }
        if ($to !== null && $to !== '') {
            $sql .= ' AND t.posted_on <= ?';
            $params[] = $to;
        }
        if ($category !== null && $category !== '') {
            $sql .= ' AND lower(COALESCE(o.category, t.category)) = lower(?)';
            $params[] = $category;
        }
        if ($account !== null && $account !== '') {
            $sql .= ' AND lower(a.name) = lower(?)';
            $params[] = $account;
        }
        if (!$includeReplaced) {
            $sql .= ' AND t.replaced_by_id IS NULL AND t.dropped_at IS NULL';
        }
        $sql .= ' ORDER BY t.posted_on DESC, t.id DESC LIMIT 500';
        $rows = $this->db->fetchAll($sql, $params);
        if (count($rows) > $limit) {
            $rows = array_slice($rows, 0, $limit);
        }
        return array_map(fn (array $row): array => $this->formatTransaction($row), $rows);
    }

    /**
     * Bulk upsert. dedupe_key is date + cents + account + description unless the caller passes one.
     *
     * @param list<array<string, mixed>> $items
     * @return array{written: int, transactions: list<array<string, mixed>>}
     */
    public function addTransactions(int $userId, array $items, string $source = 'ai'): array
    {
        if (count($items) > 200) {
            throw ValidationException::withFields(['transactions' => 'Send at most 200 transactions at a time.']);
        }
        if (!in_array($source, ['manual', 'import', 'ai'], true)) {
            $source = 'manual';
        }
        $written = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                throw ValidationException::withFields(['transactions' => 'Each transaction must be an object.']);
            }
            $accountName = trim((string) ($item['account'] ?? ''));
            if (isset($item['account_id']) && (int) $item['account_id'] > 0) {
                $account = $this->account($userId, (int) $item['account_id']);
                $accountId = (int) $account['id'];
                if ($accountName === '') {
                    $accountName = (string) $account['name'];
                }
            } else {
                if ($accountName === '') {
                    throw ValidationException::withFields(['account' => 'Each transaction needs an account name.']);
                }
                $found = $this->findOrCreateAccount($userId, $accountName, (string) ($item['kind'] ?? 'checking'));
                $accountId = $found['id'];
            }
            $amount = $this->cleanAmount($item['amount'] ?? null, 'amount');
            $date = $this->cleanDate($item['date'] ?? $item['posted_on'] ?? null);
            $description = trim((string) ($item['description'] ?? $item['payee'] ?? ''));
            $dedupe = isset($item['dedupe_key']) && $item['dedupe_key'] !== ''
                ? (string) $item['dedupe_key']
                : self::dedupeKey($date, $amount, $accountName, $description);
            $written[] = $this->addTransaction($userId, [
                'account_id' => $accountId,
                'date'       => $date,
                'amount'     => $amount,
                'payee'      => $description !== '' ? $description : null,
                'category'   => $item['category'] ?? null,
                'note'       => $item['note'] ?? null,
                'dedupe_key' => $dedupe,
            ], $source);
        }
        if ($written !== []) {
            $this->touchSnapshot($userId);
        }
        return ['written' => count($written), 'transactions' => $written];
    }

    public static function dedupeKey(string $date, float $amount, string $account, string $description): string
    {
        $cents = number_format(round($amount, 2), 2, '.', '');
        $key = $date . '|' . $cents . '|' . mb_strtolower(trim($account)) . '|' . mb_strtolower(trim($description));
        return mb_substr($key, 0, 160);
    }

    /**
     * @param array<string, float|int>|null $breakdown
     * @return array<string, mixed>
     */
    public function addSnapshot(int $userId, string $date, ?float $netWorth, ?array $breakdown): array
    {
        $date = $this->cleanDate($date);
        if ($netWorth === null) {
            $netWorth = 0.0;
            foreach ($this->accounts($userId) as $account) {
                $netWorth += $account['kind'] === 'credit' ? -(float) $account['balance'] : (float) $account['balance'];
            }
        } else {
            $netWorth = $this->cleanAmount($netWorth, 'net_worth');
        }
        $clean = [];
        if ($breakdown !== null) {
            if (count($breakdown) > 40) {
                throw ValidationException::withFields(['breakdown' => 'Breakdown can have at most 40 labels.']);
            }
            foreach ($breakdown as $label => $amount) {
                $name = trim((string) $label);
                if ($name === '' || mb_strlen($name) > 80) {
                    throw ValidationException::withFields(['breakdown' => 'Each breakdown label must be 1–80 characters.']);
                }
                AccountNumberGuard::assertNoFullNumber($name, 'breakdown');
                if (!is_numeric($amount)) {
                    throw ValidationException::withFields(['breakdown' => 'Breakdown amounts must be numbers.']);
                }
                $clean[$name] = round((float) $amount, 2);
            }
        }
        $json = json_encode($clean, JSON_THROW_ON_ERROR);
        $this->db->execute(
            'INSERT INTO money_snapshots (user_id, as_of, net_worth, breakdown) VALUES (?, ?, ?, ?::jsonb)
             ON CONFLICT (user_id, as_of) DO UPDATE SET net_worth = EXCLUDED.net_worth, breakdown = EXCLUDED.breakdown',
            [$userId, $date, $netWorth, $json]
        );
        return [
            'date'      => $date,
            'net_worth' => $netWorth,
            'breakdown' => $clean,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function summary(int $userId, string $from, string $to): array
    {
        $spent = (float) $this->db->fetchScalar(
            'SELECT COALESCE(SUM(-amount), 0) FROM money_transactions
             WHERE user_id = ? AND posted_on >= ? AND posted_on <= ? AND amount < 0
               AND replaced_by_id IS NULL AND dropped_at IS NULL',
            [$userId, $from, $to]
        );
        $categories = array_map(static fn (array $row): array => [
            'category' => (string) $row['category'],
            'total'    => (float) $row['total'],
        ], $this->db->fetchAll(
            'SELECT COALESCE(o.category, t.category) AS category, SUM(-t.amount) AS total
             FROM money_transactions t
             LEFT JOIN money_category_overrides o ON o.transaction_id = t.id AND o.user_id = t.user_id
             WHERE t.user_id = ? AND t.posted_on >= ? AND t.posted_on <= ? AND t.amount < 0
               AND t.replaced_by_id IS NULL AND t.dropped_at IS NULL
             GROUP BY COALESCE(o.category, t.category) ORDER BY total DESC',
            [$userId, $from, $to]
        ));
        $accounts = $this->accounts($userId);
        $net = 0.0;
        foreach ($accounts as $account) {
            $net += $account['kind'] === 'credit' ? -(float) $account['balance'] : (float) $account['balance'];
        }
        $snapshots = array_map(static fn (array $row): array => [
            'date' => (string) $row['as_of'],
            'net'  => (float) $row['net_worth'],
        ], $this->db->fetchAll(
            'SELECT as_of, net_worth FROM money_snapshots WHERE user_id = ? AND as_of >= ? AND as_of <= ? ORDER BY as_of ASC',
            [$userId, $from, $to]
        ));
        return [
            'from'       => $from,
            'to'         => $to,
            'spent'      => $spent,
            'categories' => $categories,
            'accounts'   => $accounts,
            'net_worth'  => $net,
            'snapshots'  => $snapshots,
        ];
    }

    /**
     * @return array<string, mixed> the vault page when writing, otherwise the review text
     */
    public function weeklyReview(int $userId, bool $writePage = true): array
    {
        $draft = $this->weeklyReviewDraft($userId);
        if (!$writePage) {
            return $draft;
        }
        $page = $this->pages->upsertSlug($userId, 'weekly-review-' . $draft['as_of'], $draft['title'], $draft['body'], 'review');
        $page['written'] = true;
        return $page;
    }

    /**
     * @return array{written: bool, title: string, body: string, as_of: string, from: string, to: string}
     */
    public function weeklyReviewDraft(int $userId): array
    {
        $today = $this->clock->today();
        $from = Clock::shiftDate($today, 6);
        $summary = $this->summary($userId, $from, $today);
        $lines = [
            '# Weekly review ' . $today,
            '',
            'Spent **$' . number_format($summary['spent'], 2) . '** from ' . $from . ' to ' . $today . '.',
            '',
            '## Categories',
        ];
        if ($summary['categories'] === []) {
            $lines[] = '- No outflows this week.';
        }
        foreach ($summary['categories'] as $cat) {
            $lines[] = '- ' . $cat['category'] . ' — $' . number_format($cat['total'], 2);
        }
        $lines[] = '';
        $lines[] = '## Net worth';
        $lines[] = '$' . number_format($summary['net_worth'], 2);
        $lines[] = '';
        return [
            'written' => false,
            'title'   => 'Weekly review ' . $today,
            'body'    => implode("\n", $lines),
            'as_of'   => $today,
            'from'    => $from,
            'to'      => $today,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function account(int $userId, int $id): array
    {
        $row = $this->db->fetchOne('SELECT * FROM money_accounts WHERE id = ? AND user_id = ?', [$id, $userId]);
        if ($row === null) {
            throw new NotFoundException('Account not found.');
        }
        return $this->formatAccount($row);
    }

    /**
     * @return array<string, mixed>
     */
    public function transaction(int $userId, int $id): array
    {
        $one = $this->db->fetchOne(
            'SELECT t.*, a.name AS account_name, o.category AS override_category
             FROM money_transactions t
             JOIN money_accounts a ON a.id = t.account_id
             LEFT JOIN money_category_overrides o ON o.transaction_id = t.id AND o.user_id = t.user_id
             WHERE t.id = ? AND t.user_id = ?',
            [$id, $userId]
        );
        if ($one === null) {
            throw new NotFoundException('Transaction not found.');
        }

        return $this->formatTransaction($one);
    }

    /**
     * @return array{id: int, created: bool}
     */
    private function findOrCreateAccount(int $userId, string $name, string $kindHint): array
    {
        $name = $this->cleanName($name);
        $row = $this->db->fetchOne('SELECT id FROM money_accounts WHERE user_id = ? AND name = ?', [$userId, $name]);
        if ($row !== null) {
            return ['id' => (int) $row['id'], 'created' => false];
        }
        $kind = strtolower(trim($kindHint));
        if (!in_array($kind, self::KINDS, true)) {
            $kind = str_contains($kind, 'credit') ? 'credit' : 'checking';
        }
        $id = (int) $this->db->fetchScalar(
            'INSERT INTO money_accounts (user_id, name, kind) VALUES (?, ?, ?) RETURNING id',
            [$userId, $name, $kind]
        );
        return ['id' => $id, 'created' => true];
    }

    private function touchSnapshot(int $userId, ?float $net = null): void
    {
        if ($net === null) {
            $net = 0.0;
            foreach ($this->accounts($userId) as $account) {
                $net += $account['kind'] === 'credit' ? -(float) $account['balance'] : (float) $account['balance'];
            }
        }
        $this->db->execute(
            'INSERT INTO money_snapshots (user_id, as_of, net_worth) VALUES (?, ?, ?)
             ON CONFLICT (user_id, as_of) DO UPDATE SET net_worth = EXCLUDED.net_worth',
            [$userId, $this->clock->today(), $net]
        );
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function formatAccount(array $row): array
    {
        $last4 = $row['last4'] ?? null;
        $limit = $row['credit_limit'] ?? null;
        $limit = $limit !== null && $limit !== '' ? (float) $limit : null;
        $balance = (float) $row['balance'];
        $stored = $this->storedAvailable($row);
        $fresh = MoneyFreshness::describe(
            $row['last_synced_at'] ?? null,
            $this->staleHours((int) $row['user_id']),
            $this->clock->now()
        );
        return [
            'id'               => (int) $row['id'],
            'name'             => (string) $row['name'],
            'kind'             => (string) $row['kind'],
            'balance'          => $balance,
            'institution'      => isset($row['institution']) && $row['institution'] !== null && $row['institution'] !== '' ? (string) $row['institution'] : null,
            'last4'            => $last4 !== null && trim((string) $last4) !== '' ? trim((string) $last4) : null,
            'credit_limit'     => $limit,
            'available_credit' => $stored ?? ($limit !== null ? round($limit - $balance, 2) : null),
            'available_balance'=> isset($row['available_balance']) && $row['available_balance'] !== null && $row['available_balance'] !== ''
                ? (float) $row['available_balance']
                : null,
            'sync_provider'    => isset($row['sync_provider']) && $row['sync_provider'] !== null && $row['sync_provider'] !== ''
                ? (string) $row['sync_provider']
                : null,
            'archived'         => $row['archived_at'] !== null,
            'last_synced_at'   => $fresh['last_synced_at'],
            'stale'            => $fresh['stale'],
        ];
    }

    /**
     * A merchant rule applies on import. The category column stays the imported value.
     *
     * @param array<string, mixed> $txn
     * @return array<string, mixed>
     */
    private function applyMerchantRule(int $userId, array $txn, string $source): array
    {
        if (!in_array($source, ['import', 'ai'], true) || !empty($txn['category_overridden'])) {
            return $txn;
        }
        $payee = $txn['payee'] ?? null;
        if (!is_string($payee) || trim($payee) === '') {
            return $txn;
        }
        $rule = $this->db->fetchOne(
            'SELECT category, category_id FROM money_merchant_rules WHERE user_id = ? AND lower(merchant) = lower(?)',
            [$userId, trim($payee)]
        );
        if ($rule === null) {
            return $txn;
        }
        $this->db->execute(
            'INSERT INTO money_category_overrides (user_id, transaction_id, category, category_id)
             VALUES (?, ?, ?, ?)
             ON CONFLICT (user_id, transaction_id) DO NOTHING',
            [$userId, (int) $txn['id'], (string) $rule['category'], $rule['category_id']]
        );

        return $this->transaction($userId, (int) $txn['id']);
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function formatTransaction(array $row): array
    {
        $raw = (string) $row['category'];
        $override = isset($row['override_category']) && $row['override_category'] !== null && $row['override_category'] !== ''
            ? (string) $row['override_category']
            : null;
        $eaten = $row['eaten_on'] ?? null;

        return [
            'id'                  => (int) $row['id'],
            'account_id'          => (int) $row['account_id'],
            'account'             => (string) $row['account_name'],
            'date'                => substr((string) $row['posted_on'], 0, 10),
            'eaten_on'            => $eaten !== null && $eaten !== '' ? substr((string) $eaten, 0, 10) : null,
            'amount'              => (float) $row['amount'],
            'payee'               => $row['payee'] !== null ? (string) $row['payee'] : null,
            'category'            => $override ?? $raw,
            'raw_category'        => $raw,
            'category_overridden' => $override !== null,
            'note'                => $row['note'] !== null ? (string) $row['note'] : null,
            'pending'             => (int) ($row['pending'] ?? 0) === 1,
            'replaced_by_id'      => isset($row['replaced_by_id']) && $row['replaced_by_id'] !== null && $row['replaced_by_id'] !== ''
                ? (int) $row['replaced_by_id'] : null,
            'replaced_at'         => isset($row['replaced_at']) && $row['replaced_at'] !== null && $row['replaced_at'] !== ''
                ? substr((string) $row['replaced_at'], 0, 19) : null,
            'dropped_at'          => isset($row['dropped_at']) && $row['dropped_at'] !== null && $row['dropped_at'] !== ''
                ? substr((string) $row['dropped_at'], 0, 19) : null,
        ];
    }

    private function staleHours(int $userId): int
    {
        return MoneyOptions::read($this->db, $userId)['stale_hours'];
    }

    private function cleanName(mixed $name): string
    {
        $name = trim((string) $name);
        if ($name === '' || mb_strlen($name) > 80) {
            throw ValidationException::withFields(['name' => 'Account name must be 1–80 characters.']);
        }
        AccountNumberGuard::assertNoFullNumber($name, 'name');
        return $name;
    }

    private function optionalInstitution(mixed $value): ?string
    {
        $text = $this->optionalText($value, 80);
        if ($text !== null) {
            AccountNumberGuard::assertNoFullNumber($text, 'institution');
        }
        return $text;
    }

    private function optionalLimit(mixed $value): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }
        $limit = $this->cleanAmount($value, 'credit_limit');
        if ($limit < 0) {
            throw ValidationException::withFields(['credit_limit' => 'Credit limit cannot be negative.']);
        }
        return $limit;
    }

    private function optionalAvailable(mixed $value): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }
        return $this->cleanAmount($value, 'available_credit');
    }

    /**
     * The stored column only. A formatted account's available_credit may be computed.
     *
     * @param array<string, mixed> $row
     */
    private function storedAvailable(array $row): ?float
    {
        if (!array_key_exists('available_credit', $row) || $row['available_credit'] === null || $row['available_credit'] === '') {
            return null;
        }
        return (float) $row['available_credit'];
    }

    /**
     * A credit account and a debt with the same last 4 are the same card.
     */
    private function linkCreditDebts(int $userId, int $accountId, string $kind, ?string $last4, ?float $limit): void
    {
        if ($kind !== 'credit' || $last4 === null || $last4 === '') {
            return;
        }
        $debts = $this->db->fetchAll(
            "SELECT id, credit_limit FROM money_debts
             WHERE user_id = ? AND archived_at IS NULL AND btrim(last4) = ?
               AND (account_id IS NULL OR account_id = ?)",
            [$userId, $last4, $accountId]
        );
        foreach ($debts as $debt) {
            $this->db->execute(
                "UPDATE money_debts SET account_id = ?, updated_at = (now() AT TIME ZONE 'UTC') WHERE id = ? AND user_id = ?",
                [$accountId, (int) $debt['id'], $userId]
            );
            $debtLimit = $debt['credit_limit'] !== null && $debt['credit_limit'] !== '' ? (float) $debt['credit_limit'] : null;
            if ($limit !== null && $debtLimit === null) {
                $this->db->execute(
                    'UPDATE money_debts SET credit_limit = ? WHERE id = ? AND user_id = ? AND credit_limit IS NULL',
                    [$limit, (int) $debt['id'], $userId]
                );
            }
            if ($limit === null && $debtLimit !== null) {
                $this->db->execute(
                    'UPDATE money_accounts SET credit_limit = ? WHERE id = ? AND user_id = ? AND credit_limit IS NULL',
                    [$debtLimit, $accountId, $userId]
                );
                $limit = $debtLimit;
            }
        }
    }

    public function ensureCategory(int $userId, string $name, float $amount = -1, ?string $kind = null, ?float $weeklyCap = null): int
    {
        $name = trim($name);
        if ($name === '') {
            $name = 'Uncategorized';
        }
        $name = mb_substr($name, 0, 80);
        AccountNumberGuard::assertNoFullNumber($name, 'category');
        $row = $this->db->fetchOne(
            'SELECT id FROM money_categories WHERE user_id = ? AND lower(name) = lower(?)',
            [$userId, $name]
        );
        if ($row !== null) {
            if ($weeklyCap !== null) {
                $this->db->execute(
                    'UPDATE money_categories SET weekly_cap = ? WHERE id = ? AND user_id = ? AND weekly_cap IS NULL',
                    [$weeklyCap, (int) $row['id'], $userId]
                );
            }
            return (int) $row['id'];
        }
        if ($kind === null || !in_array($kind, ['income', 'expense', 'transfer'], true)) {
            $kind = 'expense';
            if (str_contains(mb_strtolower($name), 'transfer')) {
                $kind = 'transfer';
            } elseif ($amount > 0) {
                $kind = 'income';
            }
        }
        $cap = $weeklyCap;
        if ($cap === null && strcasecmp($name, 'Food') === 0) {
            $cap = 250.0;
        }
        return (int) $this->db->fetchScalar(
            'INSERT INTO money_categories (user_id, name, kind, weekly_cap) VALUES (?, ?, ?, ?) RETURNING id',
            [$userId, $name, $kind, $cap]
        );
    }

    private function cleanKind(mixed $kind): string
    {
        $kind = strtolower(trim((string) $kind));
        if (!in_array($kind, self::KINDS, true)) {
            throw ValidationException::withFields(['kind' => 'Unknown account kind.']);
        }
        return $kind;
    }

    public function cleanAmount(mixed $value, string $field): float
    {
        if (!is_numeric($value)) {
            throw ValidationException::withFields([$field => 'Enter a number.']);
        }
        return round((float) $value, 2);
    }

    public function cleanDate(mixed $value): string
    {
        try {
            return Clock::normalizeDate((string) $value);
        } catch (\InvalidArgumentException $e) {
            throw ValidationException::withFields(['date' => $e->getMessage()]);
        }
    }

    private function optionalText(mixed $value, int $max): ?string
    {
        if ($value === null) {
            return null;
        }
        $text = trim((string) $value);
        if ($text === '') {
            return null;
        }
        return mb_substr($text, 0, $max);
    }

    public static function flexDate(string $raw): ?string
    {
        $raw = trim($raw);
        if ($raw === '') {
            return null;
        }
        foreach (['Y-m-d', 'm/d/Y', 'n/j/Y', 'm/d/y'] as $fmt) {
            $dt = \DateTimeImmutable::createFromFormat('!' . $fmt, $raw);
            if ($dt instanceof \DateTimeImmutable) {
                return $dt->format('Y-m-d');
            }
        }
        return null;
    }

    public static function flexAmount(string $raw): ?float
    {
        $raw = trim(str_replace([',', '$', '('], '', $raw));
        $raw = str_replace(')', '', $raw);
        if ($raw === '' || !is_numeric($raw)) {
            return null;
        }
        return round((float) $raw, 2);
    }
}
