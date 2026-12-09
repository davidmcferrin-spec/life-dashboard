<?php

declare(strict_types=1);

namespace Dashboard\Health;

/**
 * Strava's hub.challenge check. PHP turns dots in query names into underscores,
 * so the raw query string is parsed here.
 */
final class StravaWebhook
{
    public static function challenge(string $query, string $expected): ?string
    {
        $params = [];
        parse_str($query, $params);
        $mode = (string) ($params['hub.mode'] ?? $params['hub_mode'] ?? '');
        $token = (string) ($params['hub.verify_token'] ?? $params['hub_verify_token'] ?? '');
        $challenge = (string) ($params['hub.challenge'] ?? $params['hub_challenge'] ?? '');
        if ($mode !== 'subscribe' || $expected === '' || !hash_equals($expected, $token)) {
            return null;
        }
        if ($challenge === '' || strlen($challenge) > 200 || preg_match('/^[A-Za-z0-9_-]+$/', $challenge) !== 1) {
            return null;
        }

        return $challenge;
    }
}
