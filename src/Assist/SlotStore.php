<?php

declare(strict_types=1);

namespace Dashboard\Assist;

interface SlotStore
{
    public function tryAcquire(int $cap): bool;

    public function release(): void;
}
