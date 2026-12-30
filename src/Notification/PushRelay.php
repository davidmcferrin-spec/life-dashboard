<?php

declare(strict_types=1);

namespace Dashboard\Notification;

use Dashboard\DB\Database;
use Dashboard\Health\HealthSettings;
use Dashboard\Settings\SecretMask;
use Dashboard\Settings\SystemSettingsRepository;
use Dashboard\Support\HttpClient;
use Dashboard\Support\ValidationException;

/**
 * Sends an urgent phone notification at once through the person's own ntfy server, because the phone app looks
 * only about every 10 minutes unless its own open connection is on. The app still gets the same notification, and shows it quietly. Off until it is set.
 */
final class PushRelay
{
    private const TIMEOUT = 4;

    /** @param (\Closure(string, string, array<string, string>): int)|null $post answers the HTTP status, or 0 */
    public function __construct(private readonly Database $db, private readonly ?\Closure $post = null) {}

    /** @return array{enabled: bool, url: string, topic: string, token_hint: string, details: bool} */
    public function view(int $userId): array
    {
        $saved = $this->read($userId);

        return ['enabled' => $saved['enabled'], 'url' => $saved['url'], 'topic' => $saved['topic'], 'token_hint' => SecretMask::hint($saved['token']), 'details' => $saved['details']];
    }

    /**
     * @param array<string, mixed> $input
     * @return array{enabled: bool, url: string, topic: string, token_hint: string, details: bool}
     */
    public function save(int $userId, array $input): array
    {
        $saved = $this->read($userId);
        $errors = [];
        foreach (['url', 'topic', 'token'] as $key) {
            if (array_key_exists($key, $input) && !is_string($input[$key])) {
                throw ValidationException::withFields([$key => $key . ' must be text.']);
            }
        }
        if (isset($input['url'])) {
            try {
                $url = HealthSettings::url($input['url']);
            } catch (\InvalidArgumentException) {
                $url = '';
                $errors['url'] = 'Enter the server\'s address, starting with http:// or https://.';
            }
            // The token belongs to the server it was typed for.
            if ($url !== $saved['url'] && ($input['token'] ?? '') === '') {
                $saved['token'] = '';
            }
            $saved['url'] = $url;
        }
        if (isset($input['topic'])) {
            $saved['topic'] = trim($input['topic']);
            if ($saved['topic'] !== '' && preg_match('/^[-_A-Za-z0-9]{1,64}$/', $saved['topic']) !== 1) {
                $errors['topic'] = 'A topic has letters, digits, dashes, and underscores.';
            }
        }
        if (($input['token'] ?? '') !== '') {
            $saved['token'] = trim($input['token']);
            if (preg_match('/^[\x21-\x7e]{1,200}$/', $saved['token']) !== 1) {
                $errors['token'] = 'That token has a space or a character it cannot have.';
            }
        }
        foreach (['enabled', 'details'] as $key) {
            if (array_key_exists($key, $input)) {
                $saved[$key] = $input[$key] === true;
            }
        }
        if ($saved['enabled'] && ($saved['url'] === '' || $saved['topic'] === '')) {
            $errors['enabled'] = 'Enter the server and the topic first.';
        }
        if ($errors !== []) {
            throw ValidationException::withFields($errors);
        }
        (new SystemSettingsRepository($this->db))->setJson(self::key($userId), $saved, $userId);

        return $this->view($userId);
    }

    /** @return array{sent: true} */
    public function test(int $userId): array
    {
        $saved = $this->read($userId);
        if ($saved['url'] === '' || $saved['topic'] === '') {
            throw ValidationException::withFields(['url' => 'Enter the server and the topic, then save.']);
        }
        $status = $this->post($saved, 'Test from the dashboard', 'Urgent alerts arrive like this.');
        if ($status < 200 || $status >= 300) {
            throw ValidationException::withFields(['url' => match (true) {
                $status === 0 => 'That server did not answer.',
                $status === 401 || $status === 403 => 'That server refused the token, or the topic needs one.',
                default => 'That server answered ' . $status . '.',
            }]);
        }

        return ['sent' => true];
    }

    /** Whether it went out. A relay that is down never stops the notification itself. */
    public function send(int $userId, string $title, string $body): bool
    {
        try {
            $saved = $this->read($userId);
            if (!$saved['enabled']) {
                return false;
            }
            $status = $saved['details'] ? $this->post($saved, $title, $body) : $this->post($saved, 'Urgent alert', 'Open the dashboard to see it.');
            $ok = $status >= 200 && $status < 300;
            if (!$ok) {
                error_log('PushRelay: the ntfy server answered ' . $status);
            }

            return $ok;
        } catch (\Throwable $e) {
            error_log('PushRelay: ' . $e::class);

            return false;
        }
    }

    /** @param array{url: string, topic: string, token: string, enabled: bool, details: bool} $saved */
    private function post(array $saved, string $title, string $body): int
    {
        $headers = ['Content-Type' => 'application/json'] + ($saved['token'] === '' ? [] : ['Authorization' => 'Bearer ' . $saved['token']]);
        $json = json_encode(['topic' => $saved['topic'], 'title' => $title, 'message' => $body === '' ? $title : $body, 'priority' => 5], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        if ($this->post !== null) {
            return ($this->post)($saved['url'], $json, $headers);
        }
        try {
            return (new HttpClient())->request('POST', $saved['url'], $json, $headers, self::TIMEOUT)['status'];
        } catch (\RuntimeException) {
            return 0;
        }
    }

    /** @return array{url: string, topic: string, token: string, enabled: bool, details: bool} */
    private function read(int $userId): array
    {
        $raw = (new SystemSettingsRepository($this->db))->getJson(self::key($userId)) ?? [];
        $text = static fn (string $key): string => is_string($raw[$key] ?? null) ? $raw[$key] : '';

        return ['url' => $text('url'), 'topic' => $text('topic'), 'token' => $text('token'), 'enabled' => ($raw['enabled'] ?? false) === true, 'details' => ($raw['details'] ?? true) === true];
    }

    private static function key(int $userId): string
    {
        return 'push_relay_' . $userId;
    }
}
