<?php

declare(strict_types=1);

namespace Dashboard\Assist;

final class ModelCaller
{
    /** A model on the CPU reads the facts first. Web servers often stop a request at 60 seconds. */
    private const OLLAMA_SECONDS = 50;

    public function __construct(
        private readonly ModelTransport $http,
        private readonly SlotStore $slots,
        private readonly ResolvedProviders $providers,
    ) {}

    /**
     * @param array{id: string, label: string} $provider
     * @return array{ok: bool, text: string, reason: string}
     */
    public function complete(array $provider, string $prompt, string $system = ''): array
    {
        $prompt = mb_substr(trim($prompt), 0, 2000);
        if ($prompt === '') {
            return self::fail('empty');
        }
        $id = $provider['id'];
        if ($id === 'ollama') {
            return $this->ollama($prompt, $system);
        }
        if ($id === 'grok') {
            return $this->chat(
                $this->providers->grokUrl,
                $this->providers->grokModel,
                $this->providers->grokToken,
                $prompt,
                $system,
                20,
            );
        }
        if ($id === 'openai') {
            return $this->chat(
                $this->providers->openaiUrl,
                $this->providers->openaiModel,
                $this->providers->openaiToken,
                $prompt,
                $system,
                20,
            );
        }

        return self::fail('not_configured');
    }

    /**
     * @return array{ok: bool, text: string, reason: string}
     */
    private function ollama(string $prompt, string $system): array
    {
        $url = $this->providers->ollamaUrl;
        $model = $this->providers->ollamaModel;
        if ($url === '' || $model === '') {
            return self::fail('not_configured');
        }
        if (!$this->slots->tryAcquire($this->providers->concurrency)) {
            return self::fail('busy');
        }
        try {
            $payload = ['model' => $model, 'prompt' => $prompt, 'stream' => false];
            if ($system !== '') {
                $payload['system'] = $system;
            }
            $body = json_encode($payload, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
            $res = $this->http->post(rtrim($url, '/') . '/api/generate', [
                'Accept'       => 'application/json',
                'Content-Type' => 'application/json',
            ], $body, self::OLLAMA_SECONDS, '');
            $text = is_array($res['json']) && is_string($res['json']['response'] ?? null) ? $res['json']['response'] : '';

            return self::outcome($res['status'], $text);
        } finally {
            $this->slots->release();
        }
    }

    /**
     * @return array{ok: bool, text: string, reason: string}
     */
    private function chat(string $url, string $model, string $token, string $prompt, string $system, int $timeout): array
    {
        if ($url === '' || $model === '') {
            return self::fail('not_configured');
        }
        $endpoint = self::chatUrl($url);
        $messages = [['role' => 'user', 'content' => $prompt]];
        if ($system !== '') {
            array_unshift($messages, ['role' => 'system', 'content' => $system]);
        }
        $body = json_encode([
            'model'    => $model,
            'messages' => $messages,
            'stream'   => false,
        ], JSON_THROW_ON_ERROR);
        $headers = [
            'Accept'       => 'application/json',
            'Content-Type' => 'application/json',
        ];
        if ($token !== '') {
            $headers['Authorization'] = 'Bearer ' . $token;
        }
        $res = $this->http->post($endpoint, $headers, $body, $timeout, $token);
        $text = '';
        $json = $res['json'];
        if (is_array($json) && isset($json['choices'][0]) && is_array($json['choices'][0])) {
            $message = $json['choices'][0]['message'] ?? null;
            if (is_array($message) && is_string($message['content'] ?? null)) {
                $text = $message['content'];
            }
        }

        return self::outcome($res['status'], $text);
    }

    /**
     * @return array{ok: bool, text: string, reason: string}
     */
    public static function outcome(int $status, string $text): array
    {
        $reason = self::reason($status, $text);
        if ($reason !== 'ok') {
            return self::fail($reason);
        }

        return ['ok' => true, 'text' => mb_substr(trim($text), 0, 4000), 'reason' => 'ok'];
    }

    public static function reason(int $status, string $text): string
    {
        if ($status === 429) {
            return 'rate_limited';
        }
        if ($status === 0) {
            return 'offline';
        }
        if ($status < 200 || $status >= 300) {
            return 'error';
        }
        if (trim($text) === '') {
            return 'empty';
        }

        return 'ok';
    }

    public static function chatUrl(string $base): string
    {
        $base = rtrim(trim($base), '/');
        if (str_ends_with($base, '/chat/completions')) {
            return $base;
        }

        return $base . '/chat/completions';
    }

    /**
     * @return array{ok: false, text: string, reason: string}
     */
    private static function fail(string $reason): array
    {
        return ['ok' => false, 'text' => '', 'reason' => $reason];
    }
}
