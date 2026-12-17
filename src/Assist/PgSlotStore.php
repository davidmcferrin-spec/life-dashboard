<?php

declare(strict_types=1);

namespace Dashboard\Assist;

use Dashboard\DB\Database;

/** One row. A slot older than 90 seconds is treated as free. */
final class PgSlotStore implements SlotStore
{
    public function __construct(private readonly Database $db) {}

    public function tryAcquire(int $cap): bool
    {
        $cap = max(1, min(4, $cap));
        $rows = $this->db->execute(
            "UPDATE ai_local_gate
             SET in_use = CASE
                    WHEN touched_at < (now() AT TIME ZONE 'UTC') - interval '90 seconds' THEN 1
                    ELSE in_use + 1
                 END,
                 touched_at = (now() AT TIME ZONE 'UTC')
             WHERE id = 1
               AND (in_use < ? OR touched_at < (now() AT TIME ZONE 'UTC') - interval '90 seconds')",
            [$cap]
        );

        return $rows === 1;
    }

    public function release(): void
    {
        $this->db->execute(
            "UPDATE ai_local_gate
             SET in_use = GREATEST(in_use - 1, 0),
                 touched_at = (now() AT TIME ZONE 'UTC')
             WHERE id = 1"
        );
    }
}
