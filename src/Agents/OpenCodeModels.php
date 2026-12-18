<?php

declare(strict_types=1);

namespace Dashboard\Agents;

use Dashboard\Support\JsonHttp;

/**
 * Models advertised by the OpenCode server on 127.0.0.1:4096.
 * The password is the web UI basic auth and is not returned.
 */
final class OpenCodeModels
{
    public const URL = 'http://127.0.0.1:4096/provider';

    public const USER = 'opencode';

    /** A down server must not hold the settings page. */
    public const TIMEOUT = 2;

    /**
     * @param null|callable(string, array<string, string>): array{status: int, json: array<mixed>|null, error: string} $fetch
     */
    public function __construct(private readonly mixed $fetch = null) {}

    /**
     * @return array{reachable: bool, providers: list<array{provider: string, models: list<string>}>, detail: string}
     */
    public function list(string $password): array
    {
        $headers = [];
        if ($password !== '') {
            $headers['Authorization'] = 'Basic ' . base64_encode(self::USER . ':' . $password);
        }
        try {
            $res = $this->fetch !== null
                ? ($this->fetch)(self::URL, $headers)
                : JsonHttp::get(self::URL, $headers, self::TIMEOUT, $password);
        } catch (\Throwable) {
            $res = ['status' => 0, 'json' => null, 'error' => 'The service did not answer.'];
        }
        if (!is_array($res)) {
            $res = ['status' => 0, 'json' => null, 'error' => 'The service did not answer.'];
        }
        $status = (int) ($res['status'] ?? 0);
        $json = $res['json'] ?? null;
        if ($status < 200 || $status >= 300 || !is_array($json)) {
            return [
                'reachable' => false,
                'providers' => [],
                'detail'    => self::down($status),
            ];
        }
        $providers = self::parse($json);
        if ($providers === []) {
            return [
                'reachable' => true,
                'providers' => [],
                'detail'    => 'OpenCode answered on 127.0.0.1:4096 and listed no models.',
            ];
        }

        return [
            'reachable' => true,
            'providers' => $providers,
            'detail'    => 'Models from the OpenCode server on 127.0.0.1:4096.',
        ];
    }

    /**
     * @param array<mixed> $json
     * @return list<array{provider: string, models: list<string>}>
     */
    public static function parse(array $json): array
    {
        $rows = $json['all'] ?? $json['providers'] ?? null;
        if ($rows === null && array_is_list($json)) {
            $rows = $json;
        }
        if (!is_array($rows) && isset($json['data']) && is_array($json['data'])) {
            $data = $json['data'];
            $rows = $data['all'] ?? $data['providers'] ?? (array_is_list($data) ? $data : null);
        }
        $ids = [];
        if (is_array($rows)) {
            foreach ($rows as $provider) {
                if (!is_array($provider)) {
                    continue;
                }
                $pid = strtolower(trim((string) ($provider['id'] ?? $provider['provider'] ?? '')));
                $models = $provider['models'] ?? [];
                if (!is_array($models)) {
                    continue;
                }
                foreach ($models as $key => $model) {
                    $mid = '';
                    if (is_string($model)) {
                        $mid = $model;
                    } elseif (is_array($model)) {
                        $mid = (string) ($model['id'] ?? $model['model'] ?? (is_string($key) ? $key : ''));
                    } elseif (is_string($key)) {
                        $mid = $key;
                    }
                    $id = self::qualify($pid, $mid);
                    if (CliWorker::modelOk('opencode', $id)) {
                        $ids[] = $id;
                    }
                    if (count($ids) >= 500) {
                        break 2;
                    }
                }
            }
        }

        return self::group($ids);
    }

    private static function qualify(string $provider, string $model): string
    {
        $model = trim($model);
        if ($model === '') {
            return '';
        }
        if (str_contains($model, '/')) {
            return $model;
        }
        if ($provider === '') {
            return $model;
        }

        return $provider . '/' . $model;
    }

    /**
     * @param list<string> $ids
     * @return list<array{provider: string, models: list<string>}>
     */
    private static function group(array $ids): array
    {
        $grouped = [];
        foreach ($ids as $id) {
            $provider = CliWorker::providerOf('opencode', $id);
            $grouped[$provider][] = $id;
        }
        $out = [];
        foreach ($grouped as $provider => $models) {
            $out[] = ['provider' => $provider, 'models' => array_values(array_unique($models))];
        }

        return $out;
    }

    private static function down(int $status): string
    {
        if ($status === 401 || $status === 403) {
            return 'OpenCode refused the request on 127.0.0.1:4096.';
        }

        return 'OpenCode is not answering on 127.0.0.1:4096.';
    }
}
