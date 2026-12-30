<?php

declare(strict_types=1);

namespace Dashboard\Phone;

use Dashboard\DB\Database;

/**
 * Holds the phone's question open until there is something new for it, so an alert arrives in seconds with no push
 * service. The phone sends the mark it last heard. The answer says only that something changed, and the phone then
 * reads it the way it always does.
 */
final class PhoneLive
{
    /** Cloudflare gives up on an answer after 100 seconds. */
    public const HOLD = 80;

    private const EVENTS = 'lifedash_events';

    private const TURN = 'lifedash_phone_live';

    public function __construct(private readonly Database $db) {}

    /**
     * @param string $who the key that asks. A newer question from it ends an older one, so a phone that lost its
     *                    connection never holds two workers.
     * @return array{mark: string, changed: bool}
     */
    public function wait(int $userId, string $who, string $mark, float $seconds = self::HOLD): array
    {
        $this->db->fetchOne('SELECT pg_notify(?, ?)', [self::TURN, $who]);
        // Listening starts before the first look, so nothing falls in between.
        $this->db->pdo()->exec('LISTEN ' . self::EVENTS);
        $this->db->pdo()->exec('LISTEN ' . self::TURN);
        try {
            $end = microtime(true) + $seconds;
            $now = $this->mark($userId);
            while (hash_equals($now, $mark) && ($left = $end - microtime(true)) > 0) {
                $heard = $this->db->pdo()->pgsqlGetNotify(\PDO::FETCH_ASSOC, max(1, (int) ceil($left * 1000)));
                if ($heard === false) {
                    continue;
                }
                if ($heard['message'] === self::TURN) {
                    if ($heard['payload'] === $who) {
                        break;
                    }
                    continue;
                }
                $event = json_decode((string) $heard['payload'], true);
                if (is_array($event) && ($event['user_id'] ?? null) === $userId && in_array($event['table'] ?? '', ['notifications', 'timers'], true)) {
                    $now = $this->mark($userId);
                }
            }

            return ['mark' => $now, 'changed' => !hash_equals($now, $mark)];
        } finally {
            $this->db->pdo()->exec('UNLISTEN *');
        }
    }

    /** Differs when the phone would show something else: a notification came or was read, or a timer changed. */
    private function mark(int $userId): string
    {
        return (string) $this->db->fetchScalar(
            "SELECT md5(concat_ws('|',
                (SELECT max(id) FROM notifications WHERE user_id = ? AND phone),
                (SELECT string_agg(id || ':' || coalesce(ask_id, 0), ',' ORDER BY id) FROM notifications WHERE user_id = ? AND phone AND read_at IS NULL),
                (SELECT string_agg(t::text, ',' ORDER BY t.id) FROM timers t WHERE t.user_id = ?)))",
            [$userId, $userId, $userId]
        );
    }
}
