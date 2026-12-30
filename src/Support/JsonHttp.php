<?php

declare(strict_types=1);

namespace Dashboard\Support;

/**
 * One request with a timeout. Redirects are not followed.
 * The secret, when passed, is stripped from any error text.
 */
final class JsonHttp
{
    /**
     * @param array<string, string> $headers
     * @return array{status: int, json: array<string, mixed>|null, error: string}
     */
    public static function get(string $url, array $headers, int $timeout, string $secret = '', int $maxBytes = 500_000): array
    {
        $reply = self::send('GET', $url, $headers, null, $timeout, $maxBytes);
        if ($reply['status'] === 0) {
            return ['status' => 0, 'json' => null, 'error' => $reply['error']];
        }
        ['status' => $status, 'body' => $raw] = $reply;
        $decoded = json_decode($raw, true);
        $json = is_array($decoded) ? $decoded : null;
        if ($status < 200 || $status >= 300) {
            $detail = is_array($json) && isset($json['detail']) && is_string($json['detail']) ? $json['detail'] : '';

            return [
                'status' => $status,
                'json'   => null,
                'error'  => self::redact(trim('HTTP ' . $status . ' ' . $detail), $secret),
            ];
        }

        return ['status' => $status, 'json' => $json, 'error' => ''];
    }

    /**
     * One request, with the body as it came. status is 0 when nothing came back, and error says why.
     * cut is true when the body was longer than maxBytes.
     *
     * @param array<string, string> $headers
     * @return array{status: int, body: string, type: string, cut: bool, error: string}
     */
    public static function send(string $method, string $url, array $headers, ?string $body, int $timeout, int $maxBytes): array
    {
        $none = static fn (string $error): array => ['status' => 0, 'body' => '', 'type' => '', 'cut' => false, 'error' => $error];
        if (!self::allowed($url)) {
            return $none('URL must be http or https.');
        }
        $header = "Accept: application/json\r\n";
        foreach ($headers as $name => $value) {
            if (preg_match('/[\r\n]/', $name . $value) === 1) {
                return $none('A header was rejected.');
            }
            $header .= $name . ': ' . $value . "\r\n";
        }
        $context = stream_context_create(['http' => [
            'method'          => $method,
            'header'          => $header,
            'timeout'         => max(1, $timeout),
            'follow_location' => 0,
            'ignore_errors'   => true,
        ] + ($body === null ? [] : ['content' => $body])]);
        // PHP reports a failed connection in several warnings, and the first ones hold the reason.
        $warnings = '';
        set_error_handler(static function (int $level, string $text) use (&$warnings): bool {
            $warnings .= $text . "\n";

            return true;
        });
        try {
            $raw = file_get_contents($url, false, $context, 0, $maxBytes + 1);
        } finally {
            restore_error_handler();
        }
        if ($raw === false) {
            return $none(self::reason($warnings));
        }
        $status = 0;
        $type = '';
        foreach ($http_response_header ?? [] as $line) {
            if (preg_match('#^HTTP/\S+ (\d{3})#', $line, $match) === 1) {
                $status = (int) $match[1];
            } elseif (stripos($line, 'content-type:') === 0) {
                $type = trim(substr($line, 13));
            }
        }

        return ['status' => $status, 'body' => substr($raw, 0, $maxBytes), 'type' => $type, 'cut' => strlen($raw) > $maxBytes, 'error' => $status === 0 ? 'The service did not answer.' : ''];
    }

    /** Why nothing came back, in words. The warning itself is not shown, since it holds the address. */
    public static function reason(string $warnings): string
    {
        return match (true) {
            preg_match('/wrong version number|packet length too long|http request(?! failed)/i', $warnings) === 1 => 'The service did not answer over https. It may use plain http, so try http:// in the address.',
            preg_match('/certificate verify failed|did not match expected CN|peer certificate/i', $warnings) === 1 => 'The certificate does not match this address or is not trusted. Use the name on the certificate.',
            stripos($warnings, 'Connection refused') !== false => 'The connection was refused. Check the port, and that the service is running.',
            preg_match('/getaddrinfo|name or service not known/i', $warnings) === 1 => 'That name was not found. Check the address.',
            preg_match('/timed out|timeout/i', $warnings) === 1 => 'The service did not answer in time.',
            // PHP says this when the service took the connection and then dropped it.
            stripos($warnings, 'HTTP request failed') !== false => 'The service dropped the connection. It may be restarting.',
            default => 'The service did not answer.',
        };
    }

    public static function allowed(string $url): bool
    {
        $parts = parse_url($url);
        if (!is_array($parts)) {
            return false;
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = (string) ($parts['host'] ?? '');

        return in_array($scheme, ['http', 'https'], true) && $host !== '' && !isset($parts['user']) && !isset($parts['pass']);
    }

    public static function redact(string $text, string $secret): string
    {
        if ($secret !== '') {
            $text = str_replace($secret, '[redacted]', $text);
        }
        $text = (string) preg_replace('/(api[_-]?key|token|authorization)\s*[:=]\s*\S+/i', '$1 [redacted]', $text);

        return mb_substr(trim($text), 0, 180);
    }
}
