<?php

declare(strict_types=1);

namespace Dashboard\Documents;

use Dashboard\DB\Database;
use Dashboard\Notification\NotificationService;
use Dashboard\Support\Clock;
use Dashboard\Support\NotFoundException;
use Dashboard\Support\ValidationException;

/**
 * A log of papers and when they run out: what it is, where it is kept, and when to say so.
 * It holds no file and no document number.
 */
final class DocumentService
{
    public const KINDS = [
        'id' => 'Passport or ID', 'license' => 'License or certificate', 'insurance' => 'Insurance', 'vehicle' => 'Vehicle', 'warranty' => 'Warranty',
        'receipt' => 'Receipt', 'contract' => 'Contract', 'medical' => 'Medical', 'membership' => 'Membership', 'other' => 'Other',
    ];

    /** Said again this many days before, whatever the first reminder is set to. */
    private const AGAIN = [7, 0];

    private const FROM_HOUR = 8;

    public function __construct(private readonly Database $db, private readonly Clock $clock) {}

    /** @return array{documents: list<array<string, mixed>>, kinds: array<string, string>, expired: int, soon: int} */
    public function list(int $userId, string $kind = '', ?int $withinDays = null): array
    {
        if ($kind !== '' && !isset(self::KINDS[$kind])) {
            throw ValidationException::withFields(['kind' => 'kind must be ' . implode(', ', array_keys(self::KINDS)) . '.']);
        }
        $rows = $this->db->fetchAll("SELECT * FROM documents WHERE user_id = ? AND (? = '' OR kind = ?) ORDER BY expires_on NULLS LAST, lower(name), id", [$userId, $kind, $kind]);
        $all = array_map($this->present(...), $rows);
        if ($withinDays !== null) {
            $all = array_values(array_filter($all, static fn (array $one): bool => $one['days_left'] !== null && $one['days_left'] <= $withinDays));
        }
        $count = static fn (string $state): int => count(array_filter($all, static fn (array $one): bool => $one['state'] === $state));

        return ['documents' => $all, 'kinds' => self::KINDS, 'expired' => $count('expired'), 'soon' => $count('soon')];
    }

    /**
     * @param array<string, mixed> $input
     * @return array{document: array<string, mixed>}
     */
    public function add(int $userId, array $input): array
    {
        $set = $this->clean($input, null);
        $columns = array_keys($set);
        $row = $this->db->fetchOne(
            'INSERT INTO documents (user_id, ' . implode(', ', $columns) . ') VALUES (?' . str_repeat(', ?', count($columns)) . ') RETURNING *',
            [$userId, ...array_values($set)]
        );

        return ['document' => $this->present($row ?? [])];
    }

    /**
     * @param array<string, mixed> $input
     * @return array{document: array<string, mixed>}
     */
    public function update(int $userId, int $id, array $input): array
    {
        $old = $this->find($userId, $id);
        $set = $this->clean($input, $old);
        $again = $set['expires_on'] !== $old['expires_on'] || $set['remind_days'] !== (int) $old['remind_days'];
        $row = $this->db->fetchOne(
            'UPDATE documents SET ' . implode(', ', array_map(static fn (string $column): string => $column . ' = ?', array_keys($set)))
                . ($again ? ', told_days = NULL' : '') . ", updated_at = (now() AT TIME ZONE 'UTC') WHERE id = ? AND user_id = ? RETURNING *",
            [...array_values($set), $id, $userId]
        );

        return ['document' => $this->present($row ?? [])];
    }

    /** @return array{ok: true, id: int} */
    public function delete(int $userId, int $id, bool $confirm): array
    {
        $this->find($userId, $id);
        if (!$confirm) {
            throw ValidationException::withFields(['confirm' => 'Deleting a document needs confirm set to true.']);
        }
        $this->db->execute('DELETE FROM documents WHERE id = ? AND user_id = ?', [$id, $userId]);

        return ['ok' => true, 'id' => $id];
    }

    /**
     * Send what is due, from 8:00 AM on. Each step is said once.
     *
     * @return int how many reminders were sent
     */
    public function remind(): int
    {
        if ((int) $this->clock->now()->setTimezone($this->clock->timezone())->format('G') < self::FROM_HOUR) {
            return 0;
        }
        $sent = 0;
        $notes = new NotificationService($this->db);
        foreach ($this->db->fetchAll('SELECT * FROM documents WHERE expires_on IS NOT NULL AND expires_on <= ?::date + remind_days ORDER BY expires_on, id', [$this->clock->today()]) as $row) {
            $left = $this->left((string) $row['expires_on']);
            $step = self::step($left, (int) $row['remind_days']);
            // Marked first, and only once, so a crash or a second run never repeats it.
            if ($step === null || $this->db->execute('UPDATE documents SET told_days = ? WHERE id = ? AND expires_on = ? AND (told_days IS NULL OR told_days > ?)', [$step, (int) $row['id'], $row['expires_on'], $step]) === 0) {
                continue;
            }
            $place = (string) $row['place'];
            $notes->create((int) $row['user_id'], mb_substr($row['name'] . ' ' . self::when($left), 0, 160), $place === '' ? '' : 'Kept in: ' . $place . '.', '/documents', 'document');
            $sent++;
        }

        return $sent;
    }

    /** The reminder that stands for this many days left, or null when it is too early. */
    public static function step(int $left, int $first): ?int
    {
        $due = array_filter([$first, ...self::AGAIN], static fn (int $step): bool => $step <= $first && $left <= $step);

        return $due === [] ? null : min($due);
    }

    public static function when(int $left): string
    {
        return match (true) {
            $left < -1 => 'expired ' . -$left . ' days ago',
            $left === -1 => 'expired yesterday',
            $left === 0 => 'expires today',
            $left === 1 => 'expires tomorrow',
            default => 'expires in ' . $left . ' days',
        };
    }

    private function left(string $date): int
    {
        return (int) (new \DateTimeImmutable($this->clock->today()))->diff(new \DateTimeImmutable($date))->format('%r%a');
    }

    /**
     * @param array<string, mixed> $input
     * @param array<string, mixed>|null $old
     * @return array<string, mixed>
     */
    private function clean(array $input, ?array $old): array
    {
        $errors = [];
        $set = [];
        foreach (['name' => 160, 'owner' => 80, 'place' => 200, 'link' => 500, 'notes' => 4000] as $key => $max) {
            $value = $input[$key] ?? $old[$key] ?? '';
            $set[$key] = is_scalar($value) ? trim((string) $value) : '';
            if (!is_scalar($value) || mb_strlen($set[$key]) > $max) {
                $errors[$key] = 'Keep this to ' . $max . ' characters.';
            }
        }
        if ($set['name'] === '') {
            $errors['name'] = 'Enter a name, such as Passport.';
        }
        if ($set['link'] !== '' && preg_match('#^(https?://[^\s<>"]+|/(?!/)[^\s<>"\\\\]*)$#i', $set['link']) !== 1) {
            $errors['link'] = 'A link starts with https:// or is a page here, such as /brain.';
        }
        $set['kind'] = $input['kind'] ?? $old['kind'] ?? 'other';
        if (!is_string($set['kind']) || !isset(self::KINDS[$set['kind']])) {
            $errors['kind'] = 'kind must be ' . implode(', ', array_keys(self::KINDS)) . '.';
        }
        foreach (['issued_on', 'expires_on'] as $key) {
            $value = array_key_exists($key, $input) ? $input[$key] : ($old[$key] ?? null);
            $set[$key] = null;
            if ($value !== null && $value !== '') {
                try {
                    $set[$key] = Clock::normalizeDate(is_string($value) ? $value : '');
                } catch (\InvalidArgumentException $e) {
                    $errors[$key] = $e->getMessage();
                }
            }
        }
        if ($set['issued_on'] !== null && $set['expires_on'] !== null && $set['expires_on'] < $set['issued_on']) {
            $errors['expires_on'] = 'It cannot expire before it was issued.';
        }
        $days = $input['remind_days'] ?? $old['remind_days'] ?? 30;
        if (filter_var($days, FILTER_VALIDATE_INT) === false || (int) $days < 0 || (int) $days > 365) {
            $errors['remind_days'] = 'Remind 0 to 365 days before.';
        }
        $set['remind_days'] = (int) $days;
        if ($errors !== []) {
            throw ValidationException::withFields($errors);
        }

        return $set;
    }

    /** @return array<string, mixed> */
    private function find(int $userId, int $id): array
    {
        return $this->db->fetchOne('SELECT * FROM documents WHERE id = ? AND user_id = ?', [$id, $userId]) ?? throw new NotFoundException('That document is not here.');
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function present(array $row): array
    {
        $left = $row['expires_on'] === null ? null : $this->left((string) $row['expires_on']);

        return [
            'id' => (int) $row['id'],
            'name' => (string) $row['name'],
            'kind' => (string) $row['kind'],
            'kind_label' => self::KINDS[$row['kind']] ?? 'Other',
            'owner' => (string) $row['owner'],
            'issued_on' => $row['issued_on'],
            'expires_on' => $row['expires_on'],
            'remind_days' => (int) $row['remind_days'],
            'days_left' => $left,
            'when' => $left === null ? '' : self::when($left),
            'state' => match (true) {
                $left === null => 'none',
                $left < 0 => 'expired',
                $left <= (int) $row['remind_days'] => 'soon',
                default => 'ok',
            },
            'place' => (string) $row['place'],
            'link' => (string) $row['link'],
            'notes' => (string) $row['notes'],
        ];
    }
}
