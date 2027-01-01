<?php

declare(strict_types=1);

namespace Dashboard\Health;

use Dashboard\DB\Database;
use Dashboard\Support\Clock;
use Dashboard\Support\PublicUrl;
use Dashboard\Support\ValidationException;

/**
 * OAuth, activity sync, and the webhook subscription. A poll remains the
 * fallback when the subscription is missing. Reads stop before Strava's
 * 15-minute and daily limits.
 */
final class StravaService
{
    public const SCOPES = 'read,activity:read_all';

    public function __construct(
        private readonly Database $db,
        private readonly Clock $clock,
        private readonly ?StravaClient $client = null,
        private readonly ?HealthService $health = null,
    ) {}

    public function authorizeUrl(string $redirect, string $state): string
    {
        $connection = $this->settings()->connection();
        if ($connection === null) {
            throw new ValidationException('Save the Strava client id and secret first.');
        }
        $query = http_build_query([
            'client_id'       => (string) $connection['client_id'],
            'redirect_uri'    => $redirect,
            'response_type'   => 'code',
            'approval_prompt' => 'auto',
            'scope'           => self::SCOPES,
            'state'           => $state,
        ]);

        return StravaClient::AUTHORIZE . '?' . $query;
    }

    /**
     * @return array<string, mixed>
     */
    public function connect(int $userId, string $code): array
    {
        $connection = $this->requireApp();
        $token = $this->client()->exchange(
            (string) $connection['client_id'],
            (string) $connection['client_secret'],
            $code
        );
        $this->settings()->saveTokens($token, $userId);
        $this->touch($userId, null, false);

        return $this->sync($userId);
    }

    /**
     * @return array<string, mixed>
     */
    public function disconnect(int $userId, bool $confirm): array
    {
        if ($confirm !== true) {
            throw new ValidationException('Disconnecting Strava needs confirm set to true.');
        }
        $connection = $this->settings()->connection();
        $access = is_array($connection) ? (string) ($connection['access_token'] ?? '') : '';
        if ($access !== '') {
            try {
                $this->client()->deauthorize($access);
            } catch (StravaException) {
                // Local tokens are cleared either way. Strava may already have dropped the grant.
            }
        }
        $this->settings()->clearTokens($userId);
        $this->db->execute(
            'UPDATE strava_state SET subscription_id = NULL, updated_at = (now() AT TIME ZONE \'UTC\') WHERE user_id = ?',
            [$userId]
        );

        return ['connected' => false];
    }

    /**
     * @return array<string, mixed>
     */
    public function sync(int $userId): array
    {
        $connection = $this->requireApp();
        if (($connection['access_token'] ?? '') === '' || (int) ($connection['owner_user_id'] ?? 0) !== $userId) {
            return ['connected' => false, 'detail' => 'Strava is not connected.'];
        }
        try {
            $access = $this->access($userId, $connection);
            $state = $this->db->fetchOne('SELECT backfilled, synced_after FROM strava_state WHERE user_id = ?', [$userId]);
            $backfilled = $state !== null && (int) $state['backfilled'] === 1;
            $after = $backfilled && !empty($state['synced_after'])
                ? (int) (new \DateTimeImmutable((string) $state['synced_after'], new \DateTimeZone('UTC')))->getTimestamp() - 2 * 86400
                : time() - 90 * 86400;
            $written = 0;
            $newest = null;
            $held = null;
            for ($page = 1; $page <= 10; $page++) {
                $response = $this->client()->activities($access, $after, $page);
                if (StravaClient::rateLimited($response['headers'])) {
                    $held = 'Strava rate limit reached. The next poll will continue.';
                    break;
                }
                $batch = [];
                foreach ($response['json'] as $row) {
                    if (!is_array($row)) {
                        continue;
                    }
                    $mapped = StravaActivity::fromApi($row);
                    if ($mapped === null) {
                        continue;
                    }
                    $batch[] = $mapped;
                    if ($newest === null || $mapped['started_at'] > $newest) {
                        $newest = $mapped['started_at'];
                    }
                }
                if ($batch !== []) {
                    $this->health()->store($userId, [], $batch);
                    $written += count($batch);
                }
                if (count($response['json']) < 30) {
                    break;
                }
            }
            $this->touch($userId, $held, $held === null, $newest);
        } catch (StravaException $e) {
            $this->touch($userId, $e->getMessage(), false);

            return ['connected' => true, 'ok' => false, 'error' => $e->getMessage(), 'activities' => 0];
        }

        return [
            'connected'  => true,
            'ok'         => $held === null,
            'activities' => $written,
            'error'      => $held,
        ];
    }

    /**
     * One step back through everything on Strava, up to 200 activities. Call it again with the answer's before until
     * done is true. An activity that is stored already is written over, so starting again counts nothing twice.
     *
     * @return array{activities: int, from: ?string, before: int, done: bool, held: bool}
     */
    public function history(int $userId, ?int $before = null): array
    {
        $connection = $this->requireApp();
        if (($connection['access_token'] ?? '') === '' || (int) ($connection['owner_user_id'] ?? 0) !== $userId) {
            throw new ValidationException('Connect Strava first.');
        }
        $before ??= time() + 86400;
        if ($before < 1) {
            throw new ValidationException('before is a time in seconds, from the last answer.');
        }
        try {
            $response = $this->client()->activitiesBefore($this->access($userId, $connection), $before);
        } catch (StravaException $e) {
            if ($e->status !== 429) {
                throw $e;
            }

            return ['activities' => 0, 'from' => null, 'before' => $before, 'done' => false, 'held' => true];
        }
        $batch = [];
        $oldest = null;
        foreach ($response['json'] as $row) {
            $mapped = is_array($row) ? StravaActivity::fromApi($row) : null;
            if ($mapped === null) {
                continue;
            }
            $batch[] = $mapped;
            $oldest = $oldest === null ? $mapped['started_at'] : min($oldest, $mapped['started_at']);
        }
        if ($batch !== []) {
            $this->health()->store($userId, [], $batch);
        }
        // A page can be short before the end, so only one with nothing older is the last. The second is asked for
        // again because two activities can start in it.
        $next = $oldest === null ? $before : min($before, (int) strtotime($oldest . ' UTC') + 1);
        $done = $next >= $before;

        return [
            'activities' => count($batch),
            'from'       => $oldest,
            'before'     => $next,
            'done'       => $done,
            'held'       => !$done && StravaClient::rateLimited($response['headers']),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function syncOwner(): array
    {
        $view = $this->settings()->view();
        $owner = $view['owner_user_id'];
        if (!is_int($owner)) {
            return ['connected' => false, 'users' => 0];
        }
        $result = $this->sync($owner);
        $result['users'] = 1;

        return $result;
    }

    /**
     * @param array<string, mixed> $event
     * @return array<string, mixed>
     */
    public function applyEvent(array $event): array
    {
        $view = $this->settings()->view();
        $owner = $view['owner_user_id'];
        if (!is_int($owner)) {
            return ['ignored' => true];
        }
        $subscription = $view['subscription_id'] ?? null;
        if (!self::sameSubscription(is_int($subscription) ? $subscription : null, $event['subscription_id'] ?? null)) {
            return ['ignored' => true];
        }
        if (($event['object_type'] ?? '') !== 'activity' || !is_numeric($event['object_id'] ?? null)) {
            return ['ignored' => true];
        }
        $id = (int) $event['object_id'];
        $aspect = (string) ($event['aspect_type'] ?? '');
        if ($aspect === 'delete') {
            $this->dropActivity($owner, $id);

            return ['deleted' => $id];
        }
        if ($aspect !== 'create' && $aspect !== 'update') {
            return ['ignored' => true];
        }
        $connection = $this->requireApp();
        $access = $this->access($owner, $connection);
        $row = $this->client()->activity($access, $id);
        if ($row === []) {
            $this->dropActivity($owner, $id);

            return ['deleted' => $id];
        }
        $mapped = StravaActivity::fromApi($row);
        if ($mapped === null) {
            return ['ignored' => true];
        }
        $this->health()->store($owner, [], [$mapped]);

        return ['updated' => $id];
    }

    /**
     * @return array<string, mixed>
     */
    public function createSubscription(int $userId, string $callback): array
    {
        $connection = $this->requireApp();
        if ((int) ($connection['owner_user_id'] ?? 0) !== $userId) {
            throw new ValidationException('Connect Strava before creating the webhook.');
        }
        $verify = (string) ($connection['verify_token'] ?? '');
        if ($verify === '') {
            throw new ValidationException('Save a webhook verify token first.');
        }
        if (!self::publicCallback($callback)) {
            throw new ValidationException('Open Settings on the public dashboard host, then create the webhook. Strava has to reach that URL.');
        }
        $created = $this->client()->subscribe(
            (string) $connection['client_id'],
            (string) $connection['client_secret'],
            $callback,
            $verify
        );
        $id = $created['id'] ?? null;
        if (!is_numeric($id)) {
            throw new StravaException('Strava did not return a subscription id.');
        }
        $this->db->execute(
            'INSERT INTO strava_state (user_id, subscription_id, updated_at)
             VALUES (?, ?, (now() AT TIME ZONE \'UTC\'))
             ON CONFLICT (user_id) DO UPDATE SET subscription_id = EXCLUDED.subscription_id, updated_at = (now() AT TIME ZONE \'UTC\')',
            [$userId, (int) $id]
        );

        return ['subscription_id' => (int) $id];
    }

    /**
     * @return array<string, mixed>
     */
    public function subscription(int $userId): array
    {
        $connection = $this->requireApp();
        $rows = $this->client()->subscriptions((string) $connection['client_id'], (string) $connection['client_secret']);
        $id = null;
        foreach ($rows as $row) {
            if (isset($row['id']) && is_numeric($row['id'])) {
                $id = (int) $row['id'];
                break;
            }
        }
        if ($id !== null) {
            $this->db->execute(
                'INSERT INTO strava_state (user_id, subscription_id, updated_at)
                 VALUES (?, ?, (now() AT TIME ZONE \'UTC\'))
                 ON CONFLICT (user_id) DO UPDATE SET subscription_id = EXCLUDED.subscription_id, updated_at = (now() AT TIME ZONE \'UTC\')',
                [$userId, $id]
            );
        }

        return ['subscription_id' => $id, 'count' => count($rows)];
    }

    /**
     * @return array<string, mixed>
     */
    public function deleteSubscription(int $userId, bool $confirm): array
    {
        if ($confirm !== true) {
            throw new ValidationException('Deleting the Strava webhook needs confirm set to true.');
        }
        $connection = $this->requireApp();
        $view = $this->settings()->view();
        $id = $view['subscription_id'];
        if (is_int($id)) {
            try {
                $this->client()->unsubscribe((string) $connection['client_id'], (string) $connection['client_secret'], $id);
            } catch (StravaException) {
                // Already gone on Strava. Clear the local id.
            }
        }
        $this->db->execute(
            'UPDATE strava_state SET subscription_id = NULL, updated_at = (now() AT TIME ZONE \'UTC\') WHERE user_id = ?',
            [$userId]
        );

        return ['subscription_id' => null];
    }

    public static function sameSubscription(?int $stored, mixed $incoming): bool
    {
        if ($stored === null || $stored < 1) {
            return false;
        }
        if (is_int($incoming)) {
            return $incoming === $stored;
        }
        if (is_string($incoming) && preg_match('/^\d+$/', $incoming) === 1) {
            return (int) $incoming === $stored;
        }

        return false;
    }

    public static function callbackBase(): string
    {
        $configured = PublicUrl::base();
        if ($configured !== '') {
            return rtrim($configured, '/');
        }
        $host = $_SERVER['HTTP_HOST'] ?? '';
        if (!is_string($host) || $host === '' || preg_match('/[\r\n\s]/', $host) === 1) {
            return '';
        }
        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');

        return ($https ? 'https://' : 'http://') . $host;
    }

    public static function publicCallback(string $url): bool
    {
        $parts = parse_url($url);
        if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || ($parts['host'] ?? '') === '') {
            return false;
        }
        $host = strtolower((string) $parts['host']);

        return $host !== 'localhost' && !str_ends_with($host, '.local') && filter_var($host, FILTER_VALIDATE_IP) === false;
    }

    /**
     * @param array<string, mixed> $connection
     */
    private function access(int $userId, array $connection): string
    {
        $expires = (int) ($connection['expires_at'] ?? 0);
        $access = (string) ($connection['access_token'] ?? '');
        if ($access !== '' && $expires > time() + 120) {
            return $access;
        }
        $fresh = $this->client()->refresh(
            (string) $connection['client_id'],
            (string) $connection['client_secret'],
            (string) $connection['refresh_token']
        );
        $this->settings()->saveTokens($fresh, $userId);
        $token = (string) ($fresh['access_token'] ?? '');
        if ($token === '') {
            throw new StravaException('Strava did not refresh the access token.');
        }

        return $token;
    }

    /**
     * @return array<string, mixed>
     */
    private function requireApp(): array
    {
        $connection = $this->settings()->connection();
        if ($connection === null) {
            throw new ValidationException('Save the Strava client id and secret first.');
        }

        return $connection;
    }

    private function touch(int $userId, ?string $error, bool $advance, ?string $newest = null): void
    {
        $okAt = $error === null ? gmdate('Y-m-d H:i:s') : null;
        $this->db->execute(
            'INSERT INTO strava_state (user_id, last_ok_at, last_error, last_at, synced_after, backfilled, updated_at)
             VALUES (?, ?, ?, (now() AT TIME ZONE \'UTC\'), ?, ?, (now() AT TIME ZONE \'UTC\'))
             ON CONFLICT (user_id) DO UPDATE SET
                last_ok_at = COALESCE(EXCLUDED.last_ok_at, strava_state.last_ok_at),
                last_error = EXCLUDED.last_error,
                last_at = (now() AT TIME ZONE \'UTC\'),
                synced_after = COALESCE(EXCLUDED.synced_after, strava_state.synced_after),
                backfilled = GREATEST(strava_state.backfilled, EXCLUDED.backfilled),
                updated_at = (now() AT TIME ZONE \'UTC\')',
            [$userId, $okAt, $error, $newest, $advance ? 1 : 0]
        );
    }

    private function settings(): StravaSettings
    {
        return new StravaSettings($this->db);
    }

    private function client(): StravaClient
    {
        return $this->client ?? new StravaClient();
    }

    private function dropActivity(int $userId, int $id): void
    {
        $this->db->transaction(function () use ($userId, $id): void {
            $row = $this->db->fetchOne(
                'SELECT started_at, zone_offset_minutes FROM health_workouts WHERE user_id = ? AND dedupe_key = ?',
                [$userId, 'strava:' . $id]
            );
            $this->db->execute(
                'DELETE FROM health_workouts WHERE user_id = ? AND dedupe_key = ?',
                [$userId, 'strava:' . $id]
            );
            if ($row === null) {
                return;
            }
            $day = WorkoutOverlap::localDay($row, (int) ($this->clock->now()->getOffset() / 60));
            (new WorkoutDedupe($this->db, $this->clock, $this->health(), new \Dashboard\Audit\AuditLog($this->db)))
                ->afterKeeperGone($userId, $day);
        });
    }

    private function health(): HealthService
    {
        return $this->health ?? new HealthService($this->db, $this->clock);
    }
}
