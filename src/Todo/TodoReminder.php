<?php

declare(strict_types=1);

namespace Dashboard\Todo;

use Dashboard\DB\Database;
use Dashboard\Notification\NotificationService;
use Dashboard\Settings\PreferenceService;
use Dashboard\Support\Clock;

/**
 * The 8:00 AM reminder: one notification a day naming what is due today and overdue.
 * A late cron run still sends it until noon. Nothing due sends nothing.
 */
final class TodoReminder
{
    public const PREF = 'todo_remind_morning';

    private const SENT = 'todo_reminded_on';

    private const FROM_HOUR = 8;

    private const UNTIL_HOUR = 12;

    public function __construct(
        private readonly Database $db,
        private readonly Clock $clock,
    ) {}

    /** @return int how many people were reminded */
    public function run(?int $onlyUserId = null): int
    {
        $hour = (int) $this->clock->now()->setTimezone($this->clock->timezone())->format('G');
        if ($hour < self::FROM_HOUR || $hour >= self::UNTIL_HOUR) {
            return 0;
        }
        $today = $this->clock->today();
        $rows = $this->db->fetchAll(
            "SELECT l.user_id, COUNT(*) FILTER (WHERE i.due_date = ?) AS today, COUNT(*) FILTER (WHERE i.due_date < ?) AS late
             FROM user_todo_items i
             JOIN user_todo_lists l ON l.id = i.list_id
             WHERE i.status = 'open' AND i.due_date <= ? AND (? = 0 OR l.user_id = ?)
             GROUP BY l.user_id",
            [$today, $today, $today, $onlyUserId ?? 0, $onlyUserId ?? 0]
        );
        $prefs = new PreferenceService($this->db);
        $sent = 0;
        foreach ($rows as $row) {
            $userId = (int) $row['user_id'];
            if (($prefs->get($userId, self::PREF, '1') ?? '1') === '0' || $prefs->get($userId, self::SENT, '') === $today) {
                continue;
            }
            $title = self::title((int) $row['today'], (int) $row['late']);
            if ($title === '') {
                continue;
            }
            // Marked first, so a crash skips one reminder and never repeats it all morning.
            $prefs->set($userId, self::SENT, $today);
            (new NotificationService($this->db))->create($userId, $title, '', '/todos', 'reminder');
            $sent++;
        }

        return $sent;
    }

    public static function title(int $today, int $late): string
    {
        $parts = [];
        if ($today > 0) {
            $parts[] = $today . ($today === 1 ? ' todo' : ' todos') . ' due today';
        }
        if ($late > 0) {
            $parts[] = $late . ($today > 0 ? '' : ($late === 1 ? ' todo' : ' todos')) . ' overdue';
        }

        return implode(', ', $parts);
    }
}
