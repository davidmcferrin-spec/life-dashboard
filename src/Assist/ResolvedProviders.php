<?php

declare(strict_types=1);

namespace Dashboard\Assist;

/** Endpoints the chain can call. Tokens stay on this object and are not returned. */
final class ResolvedProviders
{
    public function __construct(
        public readonly int $concurrency,
        public readonly string $ollamaUrl,
        public readonly string $ollamaModel,
        public readonly string $grokUrl,
        public readonly string $grokModel,
        public readonly string $grokToken,
        public readonly string $openaiUrl,
        public readonly string $openaiModel,
        public readonly string $openaiToken,
    ) {}
}
