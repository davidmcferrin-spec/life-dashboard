<?php

declare(strict_types=1);

namespace Dashboard\Notification;

use Dashboard\DB\Database;
use Dashboard\Settings\ToolPrefs;
use Dashboard\Support\LocalPath;

final class NotificationService
{
    public const LIST_LIMIT = 30;

    public const KEEP = 100;

    /** A timer rings on the phone by itself, so its notification stays on the dashboard. */
    public const PHONE_KINDS = ['alert', 'reminder', 'system', 'message'];

    public function __construct(private readonly Database $db) {}

    /**
     * @param bool $phone only the ones meant for the phone app
     * @return array{notifications: list<array<string, mixed>>, unread: int}
     */
    public function list(int $userId, bool $phone = false): array
    {
        $rows = $this->db->fetchAll(
            'SELECT id, title, body, href, kind, urgent, phone, read_at, created_at
             FROM notifications
             WHERE user_id = ? AND (phone OR ?::int = 0)
             ORDER BY created_at DESC, id DESC
             LIMIT ?',
            [$userId, (int) $phone, self::LIST_LIMIT]
        );
        $items = [];
        foreach ($rows as $row) {
            $items[] = $this->present($row);
        }

        return [
            'notifications' => $items,
            'unread'        => $this->unreadCount($userId),
        ];
    }

    public function unreadCount(int $userId): int
    {
        return (int) $this->db->fetchScalar(
            'SELECT COUNT(*) FROM notifications WHERE user_id = ? AND read_at IS NULL',
            [$userId]
        );
    }

    /**
     * @param string $kind one of PHONE_KINDS, or timer
     * @param bool $phone also show it in the phone app, unless that kind is turned off on Alerts
     * @return array<string, mixed>
     */
    public function create(
        int $userId,
        string $title,
        string $body = '',
        ?string $href = null,
        string $kind = 'message',
        bool $urgent = false,
        bool $phone = true,
    ): array {
        $phone = $phone && in_array($kind, self::PHONE_KINDS, true) && ToolPrefs::read($this->db, $userId, 'alerts')['phone_' . $kind];
        $title = trim($title);
        $length = function_exists('mb_strlen') ? mb_strlen($title) : strlen($title);
        if ($title === '' || $length > 160) {
            throw new \InvalidArgumentException('Title must be 1 to 160 characters.');
        }
        $body = trim($body);
        $bodyLength = function_exists('mb_strlen') ? mb_strlen($body) : strlen($body);
        if ($bodyLength > 2000) {
            throw new \InvalidArgumentException('Body must be 2000 characters or fewer.');
        }
        $storedHref = $this->href($href);
        $row = $this->db->fetchOne(
            'INSERT INTO notifications (user_id, title, body, href, kind, urgent, phone)
             VALUES (?, ?, ?, ?, ?, ?::int::boolean, ?::int::boolean)
             RETURNING id, title, body, href, kind, urgent, phone, read_at, created_at',
            [$userId, $title, $body, $storedHref, $kind, $urgent, $phone]
        );
        if ($row === null) {
            throw new \RuntimeException('Failed to save notification.');
        }
        $this->trim($userId);

        return $this->present($row);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function markRead(int $userId, int $id): ?array
    {
        if ($id <= 0) {
            return null;
        }
        $this->db->execute(
            "UPDATE notifications
             SET read_at = (now() AT TIME ZONE 'UTC')
             WHERE user_id = ? AND id = ? AND read_at IS NULL",
            [$userId, $id]
        );
        $row = $this->db->fetchOne(
            'SELECT id, title, body, href, kind, urgent, phone, read_at, created_at
             FROM notifications WHERE user_id = ? AND id = ?',
            [$userId, $id]
        );

        return $row === null ? null : $this->present($row);
    }

    /** Mark one read and add what became of it, such as "Dismissed at 9:05 AM." */
    public function close(int $userId, int $id, string $outcome): void
    {
        $this->db->execute(
            "UPDATE notifications
             SET read_at = COALESCE(read_at, now() AT TIME ZONE 'UTC'), body = btrim(body || ' ' || ?)
             WHERE user_id = ? AND id = ?",
            [$outcome, $userId, $id]
        );
    }

    /**
     * @return array{unread: int}
     */
    public function markAllRead(int $userId): array
    {
        $this->db->execute(
            "UPDATE notifications
             SET read_at = (now() AT TIME ZONE 'UTC')
             WHERE user_id = ? AND read_at IS NULL",
            [$userId]
        );

        return ['unread' => 0];
    }

    private function href(?string $href): ?string
    {
        if ($href === null || trim($href) === '') {
            return null;
        }
        $path = LocalPath::next(trim($href));
        if ($path === null) {
            throw new \InvalidArgumentException('Link must be a path on this dashboard.');
        }

        return $path;
    }

    private function trim(int $userId): void
    {
        // LIMIT is the KEEP constant, inlined so sql-lint can prepare the statement.
        $this->db->execute(
            'DELETE FROM notifications
             WHERE user_id = ?
               AND id NOT IN (
                   SELECT id FROM notifications
                   WHERE user_id = ?
                   ORDER BY created_at DESC, id DESC
                   LIMIT 100
               )',
            [$userId, $userId]
        );
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function present(array $row): array
    {
        $href = $row['href'] !== null && (string) $row['href'] !== '' ? (string) $row['href'] : null;

        return [
            'id'         => (int) $row['id'],
            'title'      => (string) $row['title'],
            'body'       => (string) $row['body'],
            'href'       => $href,
            'kind'       => (string) $row['kind'],
            'urgent'     => in_array($row['urgent'], [true, 1, '1', 't'], true),
            'phone'      => in_array($row['phone'], [true, 1, '1', 't'], true),
            'read'       => $row['read_at'] !== null && (string) $row['read_at'] !== '',
            'created_at' => $this->stamp((string) $row['created_at']),
        ];
    }

    private function stamp(string $value): string
    {
        $value = str_replace(' ', 'T', $value);

        return str_ends_with($value, 'Z') ? $value : $value . 'Z';
    }
}
