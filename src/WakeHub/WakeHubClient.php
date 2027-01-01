<?php

declare(strict_types=1);

namespace Dashboard\WakeHub;

/**
 * Server-side caller for Wake Hub's versioned REST API.
 * The bearer token is a header only. It is not written into errors.
 */
final class WakeHubClient
{
    public const TIMEOUT_READ = 8;

    public const TIMEOUT_POWER = 45;

    public const TIMEOUT_CONNECT = 5;

    // A device may wait up to 300 seconds for the host. The client has to outlast that.
    public const TIMEOUT_WAKE = 330;

    /** JSON around a 256 KiB icon is larger than the image. This is the most an icon response may be. */
    public const ICON_HTTP_MAX = 360000;

    /**
     * @param callable|null $transport function(string $method, string $url, ?string $body, array $headers, int $timeout): array{status: int, body: string, sent?: bool}
     * @param array{attempts?: int, backoff_ms?: int, budget_ms?: int} $retry power-on retries. attempts 1 is one try.
     */
    public function __construct(
        private readonly string $baseUrl,
        private readonly string $token,
        private readonly mixed $transport = null,
        private readonly array $retry = [],
    ) {
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function list(string $path): array
    {
        $payload = $this->call('GET', $path, null, self::TIMEOUT_READ);
        if (!array_is_list($payload)) {
            throw new WakeHubException('Wake Hub returned an unexpected list for ' . $path . '.', 'wakehub_invalid', 502);
        }
        $rows = [];
        foreach ($payload as $row) {
            if (is_array($row)) {
                $rows[] = $row;
            }
        }

        return $rows;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function salvos(): array
    {
        return $this->list('/api/v1/salvos');
    }

    /**
     * A salvo can wake a host, so the wait matches a single wake.
     *
     * @return array<string, mixed>
     */
    public function runSalvo(string $slug): array
    {
        return $this->object($this->call('POST', '/api/v1/salvos/' . rawurlencode($slug) . '/run', [
            'confirm' => true,
            'dry_run' => false,
        ], self::TIMEOUT_WAKE), 'salvo');
    }

    /**
     * @param array{since?: string, until?: string, limit: int, offset: int} $query
     * @return array<string, mixed>
     */
    public function powerLog(int $plugId, array $query): array
    {
        if ($plugId < 1) {
            throw new WakeHubException('That Wake Hub plug was not found.', 'not_found', 404);
        }
        $params = [];
        foreach (['since', 'until'] as $key) {
            if (isset($query[$key]) && $query[$key] !== '') {
                $params[$key] = $query[$key];
            }
        }
        $params['limit'] = $query['limit'];
        $params['offset'] = $query['offset'];
        if (!empty($query['newest'])) {
            // FastAPI reads the word true. A PHP boolean would be sent as 1.
            $params['newest'] = 'true';
        }
        $path = '/api/v1/plugs/' . $plugId . '/power-log?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);

        return $this->object($this->call('GET', $path, null, self::TIMEOUT_READ), 'power log');
    }

    /** @return array<string, mixed> */
    public function health(): array
    {
        return $this->object($this->call('GET', '/healthz', null, self::TIMEOUT_READ), 'health');
    }

    /**
     * @return array<string, mixed>
     */
    public function statusOf(WakeHubTarget $target): array
    {
        $path = match ($target->kind) {
            'device' => '/api/v1/devices/' . $target->id . '/status',
            'amt' => '/api/v1/amt/' . $target->id . '/power',
            'pdu', 'outlet' => '/api/v1/pdus/' . $target->id . '/outlets',
            'plug' => '/api/v1/plugs/' . $target->id . '/status',
            'jetkvm' => '/api/v1/jetkvm/' . $target->id . '/status',
            'ups' => '/api/v1/ups/' . $target->id . '/status',
            'roku' => '/api/v1/rokus/' . $target->id . '/status',
            'samsung' => '/api/v1/samsung/' . $target->id . '/status',
            'android_tv' => '/api/v1/android-tvs/' . $target->id . '/status',
            default => '',
        };
        if ($path === '') {
            throw new WakeHubException('That Wake Hub target has no status.', 'wakehub_invalid', 422);
        }
        $payload = $this->object($this->call('GET', $path, null, self::TIMEOUT_READ), 'status');
        if ($target->kind !== 'outlet' || $target->outlet === null) {
            return $payload;
        }
        foreach (is_array($payload['outlets'] ?? null) ? $payload['outlets'] : [] as $outlet) {
            if (is_array($outlet) && (int) ($outlet['number'] ?? 0) === $target->outlet) {
                $outlet['pdu_id'] = $target->id;

                return $outlet;
            }
        }

        throw new WakeHubException('PDU outlet ' . $target->ref . ' was not found.', 'not_found', 404, ['hub_status' => 404]);
    }

    /**
     * @return array<string, mixed>
     */
    public function wake(WakeHubTarget $target): array
    {
        if ($target->kind !== 'device') {
            throw new WakeHubException(
                'Wake-on-LAN applies to a device. Use power on for ' . $target->ref . '.',
                'wakehub_invalid',
                422
            );
        }

        return $this->object(
            $this->callRetry('POST', '/api/v1/devices/' . $target->id . '/wake', [], self::TIMEOUT_WAKE),
            'wake'
        );
    }

    /**
     * @param array<string, mixed> $light checked by WakeHubActions::light()
     * @return array<string, mixed>
     */
    public function power(WakeHubTarget $target, string $action, bool $confirm, string $method = 'auto', array $light = []): array
    {
        $wire = $action === 'set' ? 'set' : WakeHubActions::forKind($target->kind, $action);
        if ($target->kind === 'device') {
            $body = [
                'action'  => $wire,
                'method'  => $method,
                'confirm' => $confirm,
            ];
            $payload = $action === 'on'
                ? $this->callRetry('POST', '/api/v1/devices/' . $target->id . '/power', $body, self::TIMEOUT_WAKE)
                : $this->call('POST', '/api/v1/devices/' . $target->id . '/power', $body, self::TIMEOUT_WAKE);

            return $this->object($payload, 'power');
        }
        if ($target->kind === 'amt') {
            $path = '/api/v1/amt/' . $target->id . '/power';
            $body = ['action' => $wire, 'confirm' => $confirm];
        } elseif ($target->kind === 'outlet') {
            $path = '/api/v1/pdus/' . $target->id . '/outlets/' . $target->outlet;
            $body = ['action' => $wire, 'confirm' => $confirm];
        } elseif ($target->kind === 'plug') {
            $path = '/api/v1/plugs/' . $target->id . '/power';
            $body = ['action' => $wire, 'confirm' => $confirm] + $light;
        } elseif ($target->kind === 'jetkvm') {
            $path = '/api/v1/jetkvm/' . $target->id . '/power';
            $body = ['action' => $wire, 'confirm' => $confirm];
        } elseif ($target->kind === 'ups') {
            $path = '/api/v1/ups/' . $target->id . '/action';
            $body = ['action' => $wire, 'confirm' => $confirm];
        } elseif ($target->kind === 'roku') {
            $path = '/api/v1/rokus/' . $target->id . '/power';
            $body = ['action' => $wire, 'confirm' => $confirm];
        } elseif ($target->kind === 'samsung') {
            $path = '/api/v1/samsung/' . $target->id . '/power';
            $body = ['action' => $wire, 'confirm' => $confirm];
        } elseif ($target->kind === 'android_tv') {
            $path = '/api/v1/android-tvs/' . $target->id . '/power';
            $body = ['action' => $wire, 'confirm' => $confirm];
        } else {
            throw new WakeHubException('That Wake Hub target cannot take a power action.', 'wakehub_invalid', 422);
        }

        $payload = $action === 'on'
            ? $this->callRetry('POST', $path, $body, self::TIMEOUT_POWER)
            : $this->call('POST', $path, $body, self::TIMEOUT_POWER);

        return $this->object($payload, 'power');
    }

    /**
     * Tags Wake Hub knows. An older hub with no tags route answers an empty list.
     *
     * @return list<string>
     */
    public function tags(): array
    {
        try {
            $payload = $this->call('GET', '/api/v1/tags', null, self::TIMEOUT_READ);
        } catch (WakeHubException $e) {
            $hub = (int) ($e->extra['hub_status'] ?? 0);
            if ($e->status === 404 || $hub === 404) {
                return [];
            }
            throw $e;
        }
        if (!array_is_list($payload)) {
            throw new WakeHubException('Wake Hub returned an unexpected list for /api/v1/tags.', 'wakehub_invalid', 502);
        }
        $tags = [];
        foreach ($payload as $tag) {
            if (is_string($tag) && trim($tag) !== '') {
                $tags[] = trim($tag);
            }
        }

        return $tags;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function metrics(int $deviceId): array
    {
        $payload = $this->call('GET', '/api/v1/devices/' . $deviceId . '/metrics', null, self::TIMEOUT_READ);
        if (!array_is_list($payload)) {
            throw new WakeHubException('Wake Hub returned an unexpected metrics list.', 'wakehub_invalid', 502);
        }
        $rows = [];
        foreach ($payload as $row) {
            if (is_array($row)) {
                $rows[] = $row;
            }
        }

        return $rows;
    }

    /**
     * @param array<string, mixed>|null $body
     * @return array<string, mixed>
     */
    public function get(string $path, ?int $maxBody = null): array
    {
        return $this->object($this->call('GET', $path, null, self::TIMEOUT_READ, $maxBody), 'read');
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    public function post(string $path, array $body, int $timeout = self::TIMEOUT_POWER): array
    {
        return $this->object($this->call('POST', $path, $body, $timeout), 'write');
    }

    /**
     * Power-on can fail with "No route to host" while the LAN is still coming up. Retry only that kind of miss.
     *
     * @param array<string, mixed>|null $body
     * @return array<string, mixed>|list<mixed>
     */
    private function callRetry(string $method, string $path, ?array $body, int $timeout): array
    {
        $attempts = max(1, min(8, (int) ($this->retry['attempts'] ?? 3)));
        $backoff = max(0, min(10000, (int) ($this->retry['backoff_ms'] ?? 400)));
        $budget = max(0, min(120000, (int) ($this->retry['budget_ms'] ?? 20000)));
        $started = (int) (microtime(true) * 1000);
        $last = null;
        for ($n = 1; $n <= $attempts; $n++) {
            $spent = (int) (microtime(true) * 1000) - $started;
            if ($budget > 0 && $spent >= $budget) {
                $done = max(1, $n - 1);
                $why = $last ?? $this->unreachable();
                throw new WakeHubException(
                    $why->getMessage() . ' Tried ' . $done . ' time' . ($done === 1 ? '' : 's') . '.',
                    $why->codeName,
                    $why->status,
                    $why->extra + ['attempts' => $done, 'final_error' => $why->getMessage()]
                );
            }
            try {
                $payload = $this->call($method, $path, $body, $timeout);
                if (is_array($payload) && !array_is_list($payload)) {
                    $payload['attempts'] = $n;
                }

                return $payload;
            } catch (WakeHubException $e) {
                $last = $e;
                $spent = (int) (microtime(true) * 1000) - $started;
                $wait = $backoff * (2 ** ($n - 1));
                if ($e->codeName !== 'wakehub_unreachable' || $n === $attempts || ($budget > 0 && ($spent >= $budget || $spent + $wait >= $budget))) {
                    throw new WakeHubException(
                        $e->getMessage() . ' Tried ' . $n . ' time' . ($n === 1 ? '' : 's') . '.',
                        $e->codeName,
                        $e->status,
                        $e->extra + ['attempts' => $n, 'final_error' => $e->getMessage()]
                    );
                }
                if ($wait > 0) {
                    usleep($wait * 1000);
                }
            }
        }

        throw $last ?? $this->unreachable();
    }

    /**
     * @param array<string, mixed>|null $body
     * @return array<string, mixed>|list<mixed>
     */
    private function call(string $method, string $path, ?array $body, int $timeout, ?int $maxBody = null): array
    {
        if ($timeout > 30) {
            set_time_limit($timeout + self::TIMEOUT_CONNECT + 5);
        }
        $url = $this->baseUrl . $path;
        // An empty PHP list encodes as []. FastAPI rejects that where it expects {}.
        if ($body === null) {
            $encoded = null;
        } elseif ($body === []) {
            $encoded = '{}';
        } else {
            $encoded = json_encode($body, JSON_THROW_ON_ERROR);
        }
        $headers = [
            'Authorization' => 'Bearer ' . $this->token,
            'Accept'        => 'application/json',
        ];
        if ($encoded !== null) {
            $headers['Content-Type'] = 'application/json';
        }
        $response = $this->exchange($method, $url, $encoded, $headers, $timeout, $maxBody);
        $status = (int) ($response['status'] ?? 0);
        $raw = $this->redact((string) ($response['body'] ?? ''));
        if ($maxBody !== null && strlen($raw) > $maxBody) {
            throw new WakeHubException('The app icon was larger than the size cap.', 'wakehub_invalid', 502);
        }
        if ($status === 0) {
            if (!empty($response['sent'])) {
                throw $this->sentTimeout();
            }
            throw $this->unreachable();
        }
        $decoded = $raw === '' ? [] : json_decode($raw, true);
        if ($status >= 400) {
            throw $this->hubError($status, $raw, is_array($decoded) ? $decoded : null);
        }
        if (!is_array($decoded)) {
            throw new WakeHubException('Wake Hub returned a response that was not JSON.', 'wakehub_invalid', 502, ['hub_status' => $status]);
        }

        return $decoded;
    }

    /**
     * @param array<string, string> $headers
     * @return array{status: int, body: string, sent?: bool}
     */
    private function exchange(string $method, string $url, ?string $body, array $headers, int $timeout, ?int $maxBody = null): array
    {
        if (is_callable($this->transport)) {
            try {
                $response = ($this->transport)($method, $url, $body, $headers, $timeout);
            } catch (\RuntimeException $e) {
                throw $this->unreachable($e->getMessage());
            }
            if (!is_array($response)) {
                throw $this->unreachable();
            }
            if ($maxBody !== null && strlen((string) ($response['body'] ?? '')) > $maxBody) {
                throw new WakeHubException('The app icon was larger than the size cap.', 'wakehub_invalid', 502);
            }

            return $response;
        }

        return $this->stream($method, $url, $body, $headers, $timeout, $maxBody);
    }

    /**
     * @param array<string, string> $headers
     * @return array{status: int, body: string}
     */
    private function stream(string $method, string $url, ?string $body, array $headers, int $timeout, ?int $maxBody = null): array
    {
        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? 'http'));
        $host = (string) ($parts['host'] ?? '');
        $port = (int) ($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
        $path = (string) ($parts['path'] ?? '/');
        if ($path === '') {
            $path = '/';
        }
        $query = (string) ($parts['query'] ?? '');
        if ($query !== '') {
            $path .= '?' . $query;
        }
        $remote = ($scheme === 'https' ? 'ssl://' : 'tcp://') . $host . ':' . $port;
        $context = stream_context_create([
            'ssl' => [
                'verify_peer'      => true,
                'verify_peer_name' => true,
            ],
        ]);
        $errno = 0;
        $errstr = '';
        $socket = @stream_socket_client($remote, $errno, $errstr, self::TIMEOUT_CONNECT, STREAM_CLIENT_CONNECT, $context);
        if ($socket === false) {
            throw $this->unreachable($errstr !== '' ? $errstr : ('connect failed (' . $errno . ')'));
        }
        $lines = [];
        foreach ($headers as $name => $value) {
            $lines[] = $name . ': ' . $value;
        }
        if ($body !== null) {
            $lines[] = 'Content-Length: ' . strlen($body);
        }
        $lines[] = 'Connection: close';
        $hostHeader = $host;
        $defaultPort = $scheme === 'https' ? 443 : 80;
        if ($port !== $defaultPort) {
            $hostHeader .= ':' . $port;
        }
        $request = $method . ' ' . $path . " HTTP/1.1\r\nHost: " . $hostHeader . "\r\n" . implode("\r\n", $lines) . "\r\n\r\n" . ($body ?? '');
        $written = @fwrite($socket, $request);
        if ($written === false || $written < strlen($request)) {
            fclose($socket);
            throw $this->unreachable('the request could not be written');
        }
        stream_set_timeout($socket, $timeout);
        try {
            $raw = $this->readSocket($socket, $maxBody);
            $meta = stream_get_meta_data($socket);
        } finally {
            fclose($socket);
        }
        if (!empty($meta['timed_out'])) {
            throw $this->sentTimeout();
        }
        if (!is_string($raw) || $raw === '') {
            throw $this->unreachable('Wake Hub closed the connection');
        }
        [$status, $payload] = $this->splitHttp($raw);

        return ['status' => $status, 'body' => $payload];
    }

    /**
     * @param resource $socket
     */
    private function readSocket($socket, ?int $maxBody): string
    {
        if ($maxBody === null) {
            $raw = stream_get_contents($socket);

            return is_string($raw) ? $raw : '';
        }
        $raw = '';
        $limit = $maxBody + 8192;
        while (!feof($socket)) {
            $chunk = fread($socket, 8192);
            if ($chunk === false || $chunk === '') {
                break;
            }
            $raw .= $chunk;
            if (strlen($raw) > $limit) {
                throw new WakeHubException('The app icon was larger than the size cap.', 'wakehub_invalid', 502);
            }
        }

        return $raw;
    }

    /**
     * @return array{0: int, 1: string}
     */
    private function splitHttp(string $raw): array
    {
        $cut = strpos($raw, "\r\n\r\n");
        if ($cut === false) {
            return [0, ''];
        }
        $head = substr($raw, 0, $cut);
        $body = substr($raw, $cut + 4);
        $status = 0;
        if (preg_match('#^HTTP/\d(?:\.\d)?\s+(\d{3})#', $head, $match) === 1) {
            $status = (int) $match[1];
        }
        if (stripos($head, 'transfer-encoding: chunked') !== false) {
            $body = $this->unchunk($body);
        }

        return [$status, $body];
    }

    private function unchunk(string $body): string
    {
        $out = '';
        $rest = $body;
        while ($rest !== '') {
            $cut = strpos($rest, "\r\n");
            if ($cut === false) {
                break;
            }
            $size = hexdec(trim(substr($rest, 0, $cut)));
            if ($size === 0) {
                break;
            }
            $out .= substr($rest, $cut + 2, $size);
            $rest = substr($rest, $cut + 2 + $size + 2);
        }

        return $out;
    }

    /**
     * @param array<string, mixed>|null $decoded
     */
    private function hubError(int $status, string $raw, ?array $decoded): WakeHubException
    {
        $message = '';
        $code = 'wakehub_error';
        if (is_array($decoded)) {
            $error = $decoded['error'] ?? null;
            if (is_array($error)) {
                $message = trim((string) ($error['message'] ?? ''));
                $named = trim((string) ($error['code'] ?? ''));
                if ($named !== '') {
                    $code = $named;
                }
            } elseif (is_string($error) && trim($error) !== '') {
                $message = trim($error);
            } elseif (isset($decoded['message']) && is_string($decoded['message'])) {
                $message = trim($decoded['message']);
            }
        }
        if ($message === '') {
            $snippet = trim((string) (preg_replace('/\s+/', ' ', $raw) ?? ''));
            $message = $snippet !== '' ? mb_substr($snippet, 0, 300) : 'Wake Hub returned HTTP ' . $status . '.';
        }
        $message = $this->redact($message);
        $http = $status;
        if ($status === 401) {
            // A 401 on this dashboard means the caller's own key was rejected.
            $http = 502;
            $code = 'wakehub_unauthorized';
        }

        return new WakeHubException($message, $code, $http, ['hub_status' => $status]);
    }

    private function unreachable(string $detail = ''): WakeHubException
    {
        $detail = trim($this->redact($detail));
        $why = $detail !== '' ? ' (' . $detail . ')' : '';

        return new WakeHubException(
            'Wake Hub is unreachable at ' . $this->baseUrl . $why . '.',
            'wakehub_unreachable',
            502,
            $detail !== '' ? ['detail' => $detail] : []
        );
    }

    private function sentTimeout(): WakeHubException
    {
        return new WakeHubException(
            'The request was sent to ' . $this->baseUrl . '. Wake Hub did not answer before the wait ended, so a wake packet may already have been sent.',
            'wakehub_timeout',
            504,
            ['sent' => null, 'reachable' => null, 'elapsed_s' => null]
        );
    }

    /**
     * @param array<string, mixed>|list<mixed> $payload
     * @return array<string, mixed>
     */
    private function object(array $payload, string $what): array
    {
        if (array_is_list($payload)) {
            throw new WakeHubException('Wake Hub returned an unexpected ' . $what . ' response.', 'wakehub_invalid', 502);
        }

        return $payload;
    }

    private function redact(string $text): string
    {
        if ($this->token !== '' && str_contains($text, $this->token)) {
            $text = str_replace($this->token, '[redacted]', $text);
        }
        $text = (string) (preg_replace('/("(?:password|community|token|private_key)"\s*:\s*")[^"]*"/i', '$1[redacted]"', $text) ?? $text);

        return $text;
    }
}
