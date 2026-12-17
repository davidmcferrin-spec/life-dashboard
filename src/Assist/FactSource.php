<?php

declare(strict_types=1);

namespace Dashboard\Assist;

interface FactSource
{
    /**
     * @param array{id: string, query: string} $match
     * @return array<string, mixed>
     */
    public function load(int $userId, array $match, FactAccess $access): array;
}
