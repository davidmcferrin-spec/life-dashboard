<?php

declare(strict_types=1);

namespace Dashboard\Money;

use Dashboard\Audit\AuditLog;
use Dashboard\DB\Database;
use Dashboard\Support\NotFoundException;
use Dashboard\Support\ValidationException;

/**
 * A pending bank row stays after the posted charge arrives.
 * Totals skip the pending row once it points at the posted one.
 */
final class TransactionReplacement
{
    public function __construct(
        private readonly Database $db,
        private readonly ?AuditLog $audit = null,
    ) {}

    /**
     * Link a posted import to its pending row. A bank id wins.
     * Without one, only a single close match on the same account is linked.
     */
    public function attachPosted(int $userId, int $postedId, ?string $bankPendingPlaidId, bool $allowCareful): void
    {
        if ($this->replacementOf($userId, $postedId) !== null) {
            return;
        }
        $posted = $this->row($userId, $postedId);
        if ((int) $posted['pending'] === 1) {
            return;
        }
        $bankPendingPlaidId = trim((string) $bankPendingPlaidId);
        if ($bankPendingPlaidId !== '') {
            $pending = $this->db->fetchOne(
                'SELECT * FROM money_transactions WHERE user_id = ? AND plaid_transaction_id = ?',
                [$userId, $bankPendingPlaidId]
            );
            if ($pending !== null) {
                $this->linkBank($userId, $pending, $posted);
                return;
            }
        }
        if ($allowCareful) {
            $this->linkCareful($userId, $posted);
        }
    }

    /**
     * @return array{pending_id: int, posted_id: int, method: string}
     */
    public function replace(int $userId, int $pendingId, int $postedId, string $actor, ?string $tool): array
    {
        $pending = $this->row($userId, $pendingId);
        $posted = $this->row($userId, $postedId);
        $this->assertPair($pending, $posted);
        $current = $pending['replaced_by_id'];
        if ($current !== null && $current !== '' && (int) $current === $postedId) {
            return ['pending_id' => $pendingId, 'posted_id' => $postedId, 'method' => 'already'];
        }
        $bank = $this->bankIdsMatch($pending, $posted);
        if (!$bank && !self::samePurchase(
            (float) $pending['amount'],
            (float) $posted['amount'],
            (string) $pending['posted_on'],
            (string) $posted['posted_on'],
            $pending['payee'] !== null ? (string) $pending['payee'] : null,
            $posted['payee'] !== null ? (string) $posted['payee'] : null,
        )) {
            throw ValidationException::withFields(['posted_id' => 'Those two rows do not look like the same purchase.']);
        }
        if ($bank && !self::datesWithin((string) $pending['posted_on'], (string) $posted['posted_on'], 14)) {
            throw ValidationException::withFields(['posted_id' => 'The bank link is too far from the pending date.']);
        }
        $method = $bank ? 'bank_link' : 'amount_date';
        $this->markReplaced($userId, $pending, $posted, $method, $actor, $tool);

        return ['pending_id' => $pendingId, 'posted_id' => $postedId, 'method' => $method];
    }

    /**
     * @return array{pending_id: int, posted_id: int}
     */
    public function restore(int $userId, int $pendingId, string $actor, ?string $tool): array
    {
        $pending = $this->row($userId, $pendingId);
        if ((int) $pending['pending'] !== 1) {
            throw ValidationException::withFields(['transaction_id' => 'Only a pending row can be restored.']);
        }
        $postedId = $pending['replaced_by_id'];
        if ($postedId === null || $postedId === '') {
            throw ValidationException::withFields(['transaction_id' => 'This pending row is not replaced.']);
        }
        $updated = $this->db->execute(
            'UPDATE money_transactions
             SET replaced_by_id = NULL, replaced_at = NULL
             WHERE id = ? AND user_id = ? AND pending = 1 AND replaced_by_id = ?',
            [$pendingId, $userId, (int) $postedId]
        );
        if ($updated < 1) {
            throw ValidationException::withFields(['transaction_id' => 'This pending row is not replaced.']);
        }
        $this->record($userId, $actor, $tool, 'restore_pending', $pendingId, [
            'pending_id' => $pendingId,
            'posted_id'  => (int) $postedId,
        ]);

        return ['pending_id' => $pendingId, 'posted_id' => (int) $postedId];
    }

    public function dropPending(int $userId, string $plaidId): void
    {
        if ($plaidId === '') {
            return;
        }
        $pending = $this->db->fetchOne(
            'SELECT id, pending, replaced_by_id, dropped_at
             FROM money_transactions WHERE user_id = ? AND plaid_transaction_id = ?',
            [$userId, $plaidId]
        );
        if ($pending === null || (int) $pending['pending'] !== 1) {
            return;
        }
        if (($pending['replaced_by_id'] !== null && $pending['replaced_by_id'] !== '') || ($pending['dropped_at'] !== null && $pending['dropped_at'] !== '')) {
            return;
        }
        $updated = $this->db->execute(
            "UPDATE money_transactions
             SET dropped_at = (now() AT TIME ZONE 'UTC')
             WHERE id = ? AND user_id = ? AND pending = 1 AND replaced_by_id IS NULL AND dropped_at IS NULL",
            [(int) $pending['id'], $userId]
        );
        if ($updated < 1) {
            return;
        }
        $this->record($userId, 'integration', 'plaid_sync', 'drop_pending', (int) $pending['id'], [
            'pending_id' => (int) $pending['id'],
        ]);
    }

    /**
     * A one-dollar hold and the later real charge are not the same purchase.
     */
    public static function amountsClose(float $left, float $right): bool
    {
        $left = round($left, 2);
        $right = round($right, 2);
        if (abs($left) < 0.009 || abs($right) < 0.009) {
            return abs($left - $right) <= 0.009;
        }
        if (($left < 0) !== ($right < 0)) {
            return false;
        }
        $diff = abs($left - $right);
        if ($diff <= 0.009) {
            return true;
        }
        $larger = max(abs($left), abs($right));
        $smaller = min(abs($left), abs($right));
        if ($smaller < 2.0 && $larger >= 10.0) {
            return false;
        }

        return $diff <= 1.0 && ($diff / $larger) <= 0.10;
    }

    public static function samePurchase(
        float $pendingAmount,
        float $postedAmount,
        string $pendingOn,
        string $postedOn,
        ?string $pendingPayee,
        ?string $postedPayee,
    ): bool {
        if (!self::datesWithin($pendingOn, $postedOn, 5)) {
            return false;
        }
        $pendingName = self::normPayee($pendingPayee);
        $postedName = self::normPayee($postedPayee);
        if ($pendingName !== '' && $postedName !== '' && !self::payeeSimilar($pendingName, $postedName)) {
            return false;
        }
        if ($pendingName === '' || $postedName === '') {
            return abs(round($pendingAmount, 2) - round($postedAmount, 2)) <= 0.009;
        }

        return self::amountsClose($pendingAmount, $postedAmount);
    }

    public static function datesWithin(string $pendingOn, string $postedOn, int $days): bool
    {
        $pending = new \DateTimeImmutable(substr($pendingOn, 0, 10));
        $posted = new \DateTimeImmutable(substr($postedOn, 0, 10));
        $apart = (int) $pending->diff($posted)->format('%r%a');

        return $apart >= -1 && $apart <= $days;
    }

    /**
     * @param array<string, mixed> $pending
     * @param array<string, mixed> $posted
     */
    private function linkBank(int $userId, array $pending, array $posted): void
    {
        if ((int) $pending['id'] === (int) $posted['id']) {
            return;
        }
        if ((int) $pending['pending'] !== 1) {
            $this->record($userId, 'integration', 'plaid_sync', 'skip_pending_merge', (int) $pending['id'], [
                'pending_id' => (int) $pending['id'],
                'posted_id'  => (int) $posted['id'],
                'reason'     => 'bank id is not a pending row',
            ]);
            return;
        }
        if ((int) $pending['account_id'] !== (int) $posted['account_id']) {
            $this->record($userId, 'integration', 'plaid_sync', 'skip_pending_merge', (int) $pending['id'], [
                'pending_id' => (int) $pending['id'],
                'posted_id'  => (int) $posted['id'],
                'reason'     => 'different account',
            ]);
            return;
        }
        if (!self::datesWithin((string) $pending['posted_on'], (string) $posted['posted_on'], 14)) {
            $this->record($userId, 'integration', 'plaid_sync', 'skip_pending_merge', (int) $pending['id'], [
                'pending_id' => (int) $pending['id'],
                'posted_id'  => (int) $posted['id'],
                'reason'     => 'dates too far apart',
            ]);
            return;
        }
        $current = $pending['replaced_by_id'];
        if ($current !== null && $current !== '' && (int) $current !== (int) $posted['id']) {
            $this->record($userId, 'integration', 'plaid_sync', 'skip_pending_merge', (int) $pending['id'], [
                'pending_id' => (int) $pending['id'],
                'posted_id'  => (int) $posted['id'],
                'reason'     => 'already replaced',
            ]);
            return;
        }
        if ($current !== null && $current !== '' && (int) $current === (int) $posted['id']) {
            return;
        }
        $this->markReplaced($userId, $pending, $posted, 'bank_link', 'integration', 'plaid_sync');
    }

    /**
     * @param array<string, mixed> $posted
     */
    private function linkCareful(int $userId, array $posted): void
    {
        $postedOn = substr((string) $posted['posted_on'], 0, 10);
        $from = (new \DateTimeImmutable($postedOn))->modify('-5 days')->format('Y-m-d');
        $to = (new \DateTimeImmutable($postedOn))->modify('+1 day')->format('Y-m-d');
        $rows = $this->db->fetchAll(
            'SELECT * FROM money_transactions
             WHERE user_id = ? AND account_id = ? AND pending = 1
               AND replaced_by_id IS NULL AND dropped_at IS NULL
               AND id <> ? AND posted_on >= ? AND posted_on <= ?',
            [$userId, (int) $posted['account_id'], (int) $posted['id'], $from, $to]
        );
        $matches = [];
        foreach ($rows as $pending) {
            if (self::samePurchase(
                (float) $pending['amount'],
                (float) $posted['amount'],
                (string) $pending['posted_on'],
                (string) $posted['posted_on'],
                $pending['payee'] !== null ? (string) $pending['payee'] : null,
                $posted['payee'] !== null ? (string) $posted['payee'] : null,
            )) {
                $matches[] = $pending;
            }
        }
        if (count($matches) !== 1) {
            if (count($matches) > 1) {
                $this->record($userId, 'integration', 'plaid_sync', 'skip_pending_merge', (int) $posted['id'], [
                    'posted_id' => (int) $posted['id'],
                    'reason'    => 'more than one pending row fits',
                    'candidates'=> count($matches),
                ]);
            }
            return;
        }
        $this->markReplaced($userId, $matches[0], $posted, 'amount_date', 'integration', 'plaid_sync');
    }

    /**
     * @param array<string, mixed> $pending
     * @param array<string, mixed> $posted
     */
    private function assertPair(array $pending, array $posted): void
    {
        if ((int) $pending['id'] === (int) $posted['id']) {
            throw ValidationException::withFields(['posted_id' => 'A transaction cannot replace itself.']);
        }
        if ((int) $pending['pending'] !== 1) {
            throw ValidationException::withFields(['transaction_id' => 'The first row is not pending.']);
        }
        if ((int) $posted['pending'] === 1) {
            throw ValidationException::withFields(['posted_id' => 'The posted row is still pending.']);
        }
        if ((int) $pending['account_id'] !== (int) $posted['account_id']) {
            throw ValidationException::withFields(['posted_id' => 'The rows are on different accounts.']);
        }
        $taken = $this->replacementOf((int) $pending['user_id'], (int) $posted['id']);
        if ($taken !== null && (int) $taken['id'] !== (int) $pending['id']) {
            throw ValidationException::withFields(['posted_id' => 'That posted row already replaced a pending row.']);
        }
    }

    /**
     * @param array<string, mixed> $pending
     * @param array<string, mixed> $posted
     */
    private function bankIdsMatch(array $pending, array $posted): bool
    {
        $pendingPlaid = trim((string) ($pending['plaid_transaction_id'] ?? ''));
        $postedLink = trim((string) ($posted['plaid_pending_transaction_id'] ?? ''));

        return $pendingPlaid !== '' && $postedLink !== '' && $pendingPlaid === $postedLink;
    }

    /**
     * @param array<string, mixed> $pending
     * @param array<string, mixed> $posted
     */
    private function markReplaced(int $userId, array $pending, array $posted, string $method, string $actor, ?string $tool): void
    {
        $updated = $this->db->execute(
            "UPDATE money_transactions
             SET replaced_by_id = ?, replaced_at = (now() AT TIME ZONE 'UTC'), dropped_at = NULL
             WHERE id = ? AND user_id = ? AND pending = 1
               AND (replaced_by_id IS NULL OR replaced_by_id = ?)",
            [(int) $posted['id'], (int) $pending['id'], $userId, (int) $posted['id']]
        );
        if ($updated < 1) {
            throw ValidationException::withFields(['posted_id' => 'That pending row was already replaced.']);
        }
        $this->record($userId, $actor, $tool, 'replace_pending', (int) $pending['id'], [
            'pending_id'     => (int) $pending['id'],
            'posted_id'      => (int) $posted['id'],
            'method'         => $method,
            'pending_amount' => round((float) $pending['amount'], 2),
            'posted_amount'  => round((float) $posted['amount'], 2),
        ]);
    }

    /** @return array<string, mixed>|null */
    private function replacementOf(int $userId, int $postedId): ?array
    {
        return $this->db->fetchOne(
            'SELECT id FROM money_transactions WHERE user_id = ? AND replaced_by_id = ?',
            [$userId, $postedId]
        );
    }

    /** @return array<string, mixed> */
    private function row(int $userId, int $id): array
    {
        $row = $this->db->fetchOne('SELECT * FROM money_transactions WHERE id = ? AND user_id = ?', [$id, $userId]);
        if ($row === null) {
            throw new NotFoundException('Transaction not found.');
        }

        return $row;
    }

    /** @param array<string, mixed> $detail */
    private function record(int $userId, string $actor, ?string $tool, string $action, int $id, array $detail): void
    {
        $audit = $this->audit ?? new AuditLog($this->db);
        if (!in_array($actor, AuditLog::ACTORS, true)) {
            $actor = 'user';
        }
        $audit->record($userId, $actor, $tool, $action, 'transaction:' . $id, $detail);
    }

    private static function normPayee(?string $payee): string
    {
        $text = strtolower(trim((string) $payee));
        $text = preg_replace('/[^a-z0-9]+/', '', $text) ?? '';

        return $text;
    }

    private static function payeeSimilar(string $left, string $right): bool
    {
        if ($left === $right || str_contains($left, $right) || str_contains($right, $left)) {
            return true;
        }
        $shared = 0;
        $length = min(strlen($left), strlen($right));
        for ($i = 0; $i < $length; $i++) {
            if ($left[$i] !== $right[$i]) {
                break;
            }
            $shared++;
        }

        return $shared >= 6;
    }
}
