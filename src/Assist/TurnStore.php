<?php

declare(strict_types=1);

namespace Dashboard\Assist;

interface TurnStore
{
    public function write(
        int $userId,
        string $channel,
        string $query,
        string $route,
        ?string $shortcut,
        ?string $provider,
        ?string $fallbackReason,
    ): void;

    /**
     * @return list<array<string, mixed>>
     */
    public function recent(int $userId, int $limit): array;
}
