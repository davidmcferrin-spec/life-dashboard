<?php

declare(strict_types=1);

namespace Dashboard\Health;

final class StravaException extends \RuntimeException
{
    public function __construct(string $message, public readonly int $status = 502)
    {
        parent::__construct($message);
    }
}
