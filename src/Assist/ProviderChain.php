<?php

declare(strict_types=1);

namespace Dashboard\Assist;

/**
 * Walks enabled providers in order.
 * The first reply wins. Earlier failures are the fallback reason.
 */
final class ProviderChain
{
    /**
     * @param list<array{id: string, label: string}> $providers
     * @param callable(array{id: string, label: string}): array{ok: bool, text: string, reason: string} $call
     * @return array{ok: bool, text: string, provider: ?string, fallback_reason: ?string}
     */
    public function run(array $providers, callable $call): array
    {
        $skipped = [];
        foreach ($providers as $provider) {
            $attempt = $call($provider);
            if (!empty($attempt['ok'])) {
                return [
                    'ok'              => true,
                    'text'            => (string) ($attempt['text'] ?? ''),
                    'provider'        => $provider['label'],
                    'fallback_reason' => $skipped === [] ? null : implode('; ', $skipped),
                ];
            }
            $reason = trim((string) ($attempt['reason'] ?? 'error'));
            if ($reason === '') {
                $reason = 'error';
            }
            $skipped[] = $provider['label'] . ': ' . $reason;
        }

        return [
            'ok'              => false,
            'text'            => '',
            'provider'        => null,
            'fallback_reason' => $skipped === [] ? 'No provider is enabled.' : implode('; ', $skipped),
        ];
    }
}
