<?php

declare(strict_types=1);

namespace Dashboard\Notification;

use Dashboard\DB\Database;
use Dashboard\Settings\ToolPrefs;
use Dashboard\Support\LocalPath;

final class NotificationService
{
    public const LIST_LIMIT = 30;

    /** The pod reads a small answer, and says only the newest few. */
    public const POD_LIMIT = 10;

    public const KEEP = 100;

    /** A timer rings on the phone by itself, so its notification stays on the dashboard. */
    public const PHONE_KINDS = ['alert', 'reminder', 'document', 'job', 'system', 'message'];

    /** Where a notification can go. Each is a column. */
    public const CHANNELS = ['web', 'phone', 'pod'];

    public function __construct(private readonly Database $db, private readonly ?PushRelay $relay = null) {}

    /**
     * @param string $channel one of CHANNELS: only the ones that go there
     * @return array{notifications: list<array<string, mixed>>, unread: int}
     */
    public function list(int $userId, string $channel = 'web'): array
    {
        $column = self::column($channel);
        $rows = $this->db->fetchAll(
            'SELECT id, title, body, href, kind, urgent, web, phone, pod, pushed, ask_id, read_at, created_at
             FROM notifications
             WHERE user_id = ? AND ' . $column . '
             ORDER BY created_at DESC, id DESC
             LIMIT ?',
            [$userId, $channel === 'pod' ? self::POD_LIMIT : self::LIST_LIMIT]
        );
        $items = [];
        foreach ($rows as $row) {
            $items[] = $this->present($row);
        }

        return [
            'notifications' => $items,
            'unread'        => $this->unreadCount($userId, $channel),
        ];
    }

    public function unreadCount(int $userId, string $channel = 'web'): int
    {
        return (int) $this->db->fetchScalar(
            'SELECT COUNT(*) FROM notifications WHERE user_id = ? AND read_at IS NULL AND ' . self::column($channel),
            [$userId]
        );
    }

    /**
     * @param string $kind one of PHONE_KINDS, or timer
     * @param bool $phone also show it in the phone app, unless that kind is turned off on Alerts
     * @param bool $web show it in the dashboard's own list. An alert says so itself; the other kinds follow Alerts
     * @param bool $pod have the voice pod say it, in the same way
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
        bool $web = true,
        bool $pod = false,
    ): array {
        $prefs = ToolPrefs::read($this->db, $userId, 'alerts');
        $phone = $phone && in_array($kind, self::PHONE_KINDS, true) && $prefs['phone_' . $kind];
        if ($kind !== 'alert' && in_array($kind, self::PHONE_KINDS, true)) {
            $web = (bool) $prefs['web_' . $kind];
            $pod = (bool) $prefs['pod_' . $kind];
        }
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
        // Only what pops up on the phone goes through the relay, so its text leaves this server for nothing less.
        $pushed = $urgent && $phone && ($this->relay ?? new PushRelay($this->db))->send($userId, $title, $body);
        $row = $this->db->fetchOne(
            'INSERT INTO notifications (user_id, title, body, href, kind, urgent, web, phone, pod, pushed)
             VALUES (?, ?, ?, ?, ?, ?::int::boolean, ?::int::boolean, ?::int::boolean, ?::int::boolean, ?::int::boolean)
             RETURNING id, title, body, href, kind, urgent, web, phone, pod, pushed, ask_id, read_at, created_at',
            [$userId, $title, $body, $storedHref, $kind, (int) $urgent, (int) $web, (int) $phone, (int) $pod, (int) $pushed]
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
            'SELECT id, title, body, href, kind, urgent, web, phone, pod, pushed, ask_id, read_at, created_at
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
     * Everything in the dashboard's own list. One that only went elsewhere was never seen here.
     *
     * @return array{unread: int}
     */
    public function markAllRead(int $userId): array
    {
        $this->db->execute(
            "UPDATE notifications
             SET read_at = (now() AT TIME ZONE 'UTC')
             WHERE user_id = ? AND read_at IS NULL AND web",
            [$userId]
        );

        return ['unread' => 0];
    }

    private static function column(string $channel): string
    {
        return in_array($channel, self::CHANNELS, true) ? $channel : throw new \InvalidArgumentException('Unknown channel ' . $channel . '.');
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
            'web'        => in_array($row['web'], [true, 1, '1', 't'], true),
            'phone'      => in_array($row['phone'], [true, 1, '1', 't'], true),
            'pod'        => in_array($row['pod'], [true, 1, '1', 't'], true),
            'pushed'     => in_array($row['pushed'], [true, 1, '1', 't'], true),
            'ask_id'     => $row['ask_id'] === null ? null : (int) $row['ask_id'],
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
