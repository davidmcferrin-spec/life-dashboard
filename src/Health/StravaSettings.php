<?php

declare(strict_types=1);

namespace Dashboard\Health;

use Dashboard\DB\Database;
use Dashboard\Settings\SecretMask;
use Dashboard\Settings\SystemSettingsRepository;
use Dashboard\Support\ValidationException;

/**
 * Strava client credentials and OAuth tokens. Secrets stay in the encrypted
 * settings row and are not returned.
 */
final class StravaSettings
{
    public const KEY = 'strava';

    public function __construct(private readonly Database $db) {}

    /**
     * @param array<string, mixed> $input
     */
    public function saveApp(array $input, int $userId): void
    {
        $stored = $this->read();
        $clientId = trim((string) ($input['client_id'] ?? ''));
        if ($clientId === '') {
            unset($stored['client_id']);
        } elseif (preg_match('/^\d{1,12}$/', $clientId) !== 1) {
            throw new ValidationException('Strava client id must be the number from the Strava API settings.');
        } else {
            $stored['client_id'] = $clientId;
        }
        $secret = trim((string) ($input['client_secret'] ?? ''));
        if ($secret !== '') {
            self::assertSecret($secret, 'client secret');
            $stored['client_secret'] = $secret;
        }
        $verify = trim((string) ($input['verify_token'] ?? ''));
        if ($verify !== '') {
            self::assertSecret($verify, 'verify token');
            $stored['verify_token'] = $verify;
        } elseif (($stored['verify_token'] ?? '') === '') {
            $stored['verify_token'] = bin2hex(random_bytes(16));
        }
        (new SystemSettingsRepository($this->db))->setJson(self::KEY, $stored, $userId);
    }

    /**
     * @param array<string, mixed> $token
     */
    public function saveTokens(array $token, int $userId): void
    {
        $stored = $this->read();
        $access = trim((string) ($token['access_token'] ?? ''));
        $refresh = trim((string) ($token['refresh_token'] ?? ''));
        if ($access === '' || $refresh === '') {
            throw new ValidationException('Strava did not return tokens.');
        }
        $stored['access_token'] = $access;
        $stored['refresh_token'] = $refresh;
        $stored['expires_at'] = isset($token['expires_at']) && is_numeric($token['expires_at']) ? (int) $token['expires_at'] : 0;
        $athlete = $token['athlete']['id'] ?? $token['athlete_id'] ?? null;
        if (is_numeric($athlete)) {
            $stored['athlete_id'] = (int) $athlete;
        }
        $stored['owner_user_id'] = $userId;
        (new SystemSettingsRepository($this->db))->setJson(self::KEY, $stored, $userId);
    }

    public function clearTokens(int $userId): void
    {
        $stored = $this->read();
        unset($stored['access_token'], $stored['refresh_token'], $stored['expires_at'], $stored['athlete_id'], $stored['owner_user_id']);
        (new SystemSettingsRepository($this->db))->setJson(self::KEY, $stored, $userId);
    }

    /**
     * @return array<string, mixed>
     */
    public function view(): array
    {
        $stored = $this->read();
        $state = null;
        $owner = isset($stored['owner_user_id']) ? (int) $stored['owner_user_id'] : 0;
        if ($owner > 0) {
            $state = $this->db->fetchOne(
                'SELECT athlete_id, last_ok_at, last_error, last_at, synced_after, backfilled, subscription_id
                 FROM strava_state WHERE user_id = ?',
                [$owner]
            );
        }

        return [
            'client_id'          => (string) ($stored['client_id'] ?? ''),
            'secret_hint'        => SecretMask::hint((string) ($stored['client_secret'] ?? '')),
            'verify_hint'        => SecretMask::hint((string) ($stored['verify_token'] ?? '')),
            'configured'         => ($stored['client_id'] ?? '') !== '' && ($stored['client_secret'] ?? '') !== '',
            'connected'          => ($stored['access_token'] ?? '') !== '' && ($stored['refresh_token'] ?? '') !== '',
            'athlete_id'         => isset($stored['athlete_id']) ? (int) $stored['athlete_id'] : null,
            'owner_user_id'      => $owner > 0 ? $owner : null,
            'expires_at'         => isset($stored['expires_at']) ? (int) $stored['expires_at'] : 0,
            'last_ok_at'         => $state['last_ok_at'] ?? null,
            'last_error'         => $state['last_error'] ?? null,
            'last_at'            => $state['last_at'] ?? null,
            'backfilled'         => isset($state['backfilled']) && (int) $state['backfilled'] === 1,
            'subscription_id'    => isset($state['subscription_id']) && $state['subscription_id'] !== null ? (int) $state['subscription_id'] : null,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function connection(): ?array
    {
        $stored = $this->read();
        if (($stored['client_id'] ?? '') === '' || ($stored['client_secret'] ?? '') === '') {
            return null;
        }

        return $stored;
    }

    public static function assertSecret(string $secret, string $label): void
    {
        if ($secret === '' || strlen($secret) > 200 || preg_match('/[\r\n\0]/', $secret) === 1) {
            throw new ValidationException('That Strava ' . $label . ' cannot be saved.');
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function read(): array
    {
        $raw = (new SystemSettingsRepository($this->db))->getJson(self::KEY);

        return is_array($raw) ? $raw : [];
    }
}
