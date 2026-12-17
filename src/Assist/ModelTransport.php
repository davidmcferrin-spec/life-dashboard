<?php

declare(strict_types=1);

namespace Dashboard\Assist;

interface ModelTransport
{
    /**
     * @param array<string, string> $headers
     * @return array{status: int, json: array<string, mixed>|null, error: string, raw: string, content_type: string}
     */
    public function post(string $url, array $headers, string $body, int $timeout, string $secret): array;
}
