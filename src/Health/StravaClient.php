<?php

declare(strict_types=1);

namespace Dashboard\Health;

use Dashboard\Support\HttpClient;

/**
 * Strava API v3. Tokens stay in the Authorization header or the form body,
 * never in an error string.
 */
class StravaClient
{
    public const AUTHORIZE = 'https://www.strava.com/oauth/authorize';
    public const TOKEN = 'https://www.strava.com/oauth/token';
    public const API = 'https://www.strava.com/api/v3';

    public function __construct(private readonly HttpClient $http = new HttpClient()) {}

    /**
     * @return array<string, mixed>
     */
    public function exchange(string $clientId, string $secret, string $code): array
    {
        return $this->form(self::TOKEN, [
            'client_id'     => $clientId,
            'client_secret' => $secret,
            'code'          => $code,
            'grant_type'    => 'authorization_code',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function refresh(string $clientId, string $secret, string $refresh): array
    {
        return $this->form(self::TOKEN, [
            'client_id'     => $clientId,
            'client_secret' => $secret,
            'grant_type'    => 'refresh_token',
            'refresh_token' => $refresh,
        ]);
    }

    public function deauthorize(string $access): void
    {
        $this->form('https://www.strava.com/oauth/deauthorize', [
            'access_token' => $access,
        ]);
    }

    /**
     * @return array{status: int, json: array<mixed>, headers: array<string, string>}
     */
    public function activities(string $access, int $after, int $page): array
    {
        $url = self::API . '/athlete/activities?per_page=30&page=' . $page . '&after=' . $after;

        return $this->send('GET', $url, null, ['Authorization: Bearer ' . $access]);
    }

    /**
     * The newest ones that started before a time.
     *
     * @return array{status: int, json: array<mixed>, headers: array<string, string>}
     */
    public function activitiesBefore(string $access, int $before): array
    {
        return $this->send('GET', self::API . '/athlete/activities?per_page=200&before=' . $before, null, ['Authorization: Bearer ' . $access]);
    }

    /**
     * @return array<string, mixed>
     */
    public function activity(string $access, int $id): array
    {
        $response = $this->send('GET', self::API . '/activities/' . $id, null, ['Authorization: Bearer ' . $access]);
        if ($response['status'] === 404) {
            return [];
        }

        return self::object($response);
    }

    /**
     * @return array<string, mixed>
     */
    public function subscribe(string $clientId, string $secret, string $callback, string $verify): array
    {
        return $this->form(self::API . '/push_subscriptions', [
            'client_id'     => $clientId,
            'client_secret' => $secret,
            'callback_url'  => $callback,
            'verify_token'  => $verify,
        ]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function subscriptions(string $clientId, string $secret): array
    {
        $url = self::API . '/push_subscriptions?client_id=' . rawurlencode($clientId) . '&client_secret=' . rawurlencode($secret);
        $response = $this->send('GET', $url, null, []);
        $json = $response['json'];
        $out = [];
        foreach ($json as $row) {
            if (is_array($row)) {
                $out[] = $row;
            }
        }

        return $out;
    }

    public function unsubscribe(string $clientId, string $secret, int $id): void
    {
        $url = self::API . '/push_subscriptions/' . $id
            . '?client_id=' . rawurlencode($clientId)
            . '&client_secret=' . rawurlencode($secret);
        $this->send('DELETE', $url, null, []);
    }

    /**
     * @param array<string, string> $fields
     * @return array<string, mixed>
     */
    private function form(string $url, array $fields): array
    {
        $response = $this->send('POST', $url, http_build_query($fields), [
            'Content-Type: application/x-www-form-urlencoded',
        ]);

        return self::object($response);
    }

    /**
     * @param list<string> $headers
     * @return array{status: int, json: array<mixed>, headers: array<string, string>}
     */
    private function send(string $method, string $url, ?string $body, array $headers): array
    {
        try {
            $response = $this->http->request($method, $url, $body, self::headerMap($headers), 20);
        } catch (\RuntimeException) {
            throw new StravaException('Strava did not answer.');
        }
        $decoded = json_decode($response['body'], true);
        $json = is_array($decoded) ? $decoded : [];
        if ($response['status'] === 429) {
            throw new StravaException('Strava rate limit reached. The next poll will try again.', 429);
        }
        if ($response['status'] >= 400) {
            $message = is_string($json['message'] ?? null) ? (string) $json['message'] : 'Strava returned ' . $response['status'] . '.';
            throw new StravaException($message, $response['status']);
        }

        return [
            'status'  => $response['status'],
            'json'    => $json,
            'headers' => $response['headers'],
        ];
    }

    /**
     * @param array{status: int, json: array<mixed>, headers: array<string, string>} $response
     * @return array<string, mixed>
     */
    private static function object(array $response): array
    {
        $json = $response['json'];
        if ($json === [] || array_is_list($json)) {
            return [];
        }
        $out = [];
        foreach ($json as $key => $value) {
            if (is_string($key)) {
                $out[$key] = $value;
            }
        }

        return $out;
    }

    /**
     * @param list<string> $lines
     * @return array<string, string>
     */
    private static function headerMap(array $lines): array
    {
        $out = [];
        foreach ($lines as $line) {
            $parts = explode(':', $line, 2);
            if (count($parts) === 2) {
                $out[trim($parts[0])] = trim($parts[1]);
            }
        }

        return $out;
    }

    /**
     * @param array<string, string> $headers
     */
    public static function rateLimited(array $headers): bool
    {
        $usage = $headers['x-ratelimit-usage'] ?? '';
        if (!is_string($usage) || !str_contains($usage, ',')) {
            return false;
        }
        [$short, $day] = array_map(static fn (string $part): int => (int) trim($part), explode(',', $usage, 2));

        return $short >= 90 || $day >= 900;
    }
}
