<?php

declare(strict_types=1);

namespace Dashboard\Assist;

use Dashboard\Support\JsonHttp;

/** One POST. Redirects are not followed, and the secret is stripped from errors. */
final class StreamModelTransport implements ModelTransport
{
    public function post(string $url, array $headers, string $body, int $timeout, string $secret): array
    {
        if (!JsonHttp::allowed($url)) {
            return $this->fail('URL must be http or https.', $secret);
        }
        $header = '';
        foreach ($headers as $name => $value) {
            if (preg_match('/[\r\n]/', $name . $value) === 1) {
                return $this->fail('A header was rejected.', $secret);
            }
            $header .= $name . ': ' . $value . "\r\n";
        }
        $context = stream_context_create([
            'http' => [
                'method'          => 'POST',
                'header'          => $header,
                'content'         => $body,
                'timeout'         => max(1, $timeout),
                'follow_location' => 0,
                'ignore_errors'   => true,
            ],
        ]);
        $raw = @file_get_contents($url, false, $context, 0, 2000000);
        if ($raw === false) {
            return $this->fail('The service did not answer.', $secret);
        }
        $status = 0;
        $type = '';
        if (isset($http_response_header) && is_array($http_response_header)) {
            if (isset($http_response_header[0]) && preg_match('/\d{3}/', (string) $http_response_header[0], $match) === 1) {
                $status = (int) $match[0];
            }
            foreach ($http_response_header as $line) {
                if (is_string($line) && preg_match('/^Content-Type:\s*(.+)$/i', $line, $typeMatch) === 1) {
                    $type = trim($typeMatch[1]);
                }
            }
        }
        $decoded = json_decode($raw, true);
        $json = is_array($decoded) ? $decoded : null;
        $error = '';
        if ($status < 200 || $status >= 300) {
            $detail = '';
            if (is_array($json)) {
                $detail = is_string($json['error'] ?? null) ? $json['error'] : (is_string($json['detail'] ?? null) ? $json['detail'] : '');
            }
            $error = JsonHttp::redact(trim('HTTP ' . $status . ' ' . $detail), $secret);
        }

        return [
            'status'       => $status,
            'json'         => $json,
            'error'        => $error,
            'raw'          => $raw,
            'content_type' => $type,
        ];
    }

    /**
     * @return array{status: int, json: null, error: string, raw: string, content_type: string}
     */
    private function fail(string $error, string $secret): array
    {
        return [
            'status'       => 0,
            'json'         => null,
            'error'        => JsonHttp::redact($error, $secret),
            'raw'          => '',
            'content_type' => '',
        ];
    }
}
