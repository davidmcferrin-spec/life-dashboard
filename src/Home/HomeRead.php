<?php

declare(strict_types=1);

namespace Dashboard\Home;

use Dashboard\Homelab\HomelabException;
use Dashboard\Support\JsonHttp;

/**
 * One bounded read of Home Assistant. Lists are rendered as compact JSON, and one
 * entity is fetched by id, so a large /api/states body is never the default path.
 */
final class HomeRead
{
    public const MAX_BYTES = 8_000_000;

    /** Id, state, changed, name, unit, and class, without keys. Home Assistant refuses a template that renders more than 256 KB. */
    public const STATES = '{# lifedash-states #}[{% for state in states %}{{ [state.entity_id, state.state, state.last_changed.isoformat() if state.last_changed else none, state.name, state.attributes.unit_of_measurement | default(none), state.attributes.device_class | default(none)] | tojson }}{% if not loop.last %},{% endif %}{% endfor %}]';

    /** The attributes that a compact row carries. Any other one needs entity(). */
    public const CARRIED = ['friendly_name', 'unit_of_measurement', 'device_class'];

    public const SUMMARY = '{# lifedash-summary #}{% macro rows(list) %}[{% for state in list %}{{ {"entity_id": state.entity_id, "name": state.name, "state": state.state} | tojson }}{% if not loop.last %},{% endif %}{% endfor %}]{% endmacro %}{"count": {{ states | count }}, "people": {{ rows(states.person | list) }}, "zones": {{ rows(states.zone | list) }}, "travel": {{ rows(states.input_boolean | selectattr("entity_id", "search", "travel") | list) }}}';

    public function __construct(
        private readonly string $base,
        private readonly string $token,
        private readonly int $timeout,
    ) {}

    public static function fromSettings(HomeSettings $settings): ?self
    {
        $connection = $settings->connection();

        return $connection === null ? null : new self($connection['base'], $connection['token'], $connection['timeout']);
    }

    /**
     * @param array<string, string> $headers
     * @return array{status: int, body: string, type: string, json: mixed, error: string, cut: bool}
     */
    public function send(string $method, string $path, ?string $body = null): array
    {
        $started = microtime(true);
        $reply = JsonHttp::send(
            $method,
            $this->base . $path,
            ['Authorization' => 'Bearer ' . $this->token] + ($body === null ? [] : ['Content-Type' => 'application/json']),
            $body,
            $this->timeout,
            self::MAX_BYTES
        );
        $error = $reply['error'];
        if ($reply['status'] === 0 && (microtime(true) - $started) >= max(1, $this->timeout) - 0.25) {
            $error = 'Home Assistant did not answer in time.';
        }
        $json = $reply['body'] === '' ? null : json_decode($reply['body'], true);

        return [
            'status' => $reply['status'],
            'body'   => $reply['body'],
            'type'   => $reply['type'],
            'json'   => $json,
            'error'  => JsonHttp::redact($error, $this->token),
            'cut'    => $reply['cut'],
        ];
    }

    /** @return array<string, mixed> */
    public function ping(): array
    {
        $reply = $this->send('GET', '/api/');
        if ($reply['status'] === 0) {
            throw new HomelabException($reply['error'] !== '' ? $reply['error'] : 'Home Assistant did not answer.', 'unreachable', 502);
        }
        if ($reply['status'] === 401 || $reply['status'] === 403) {
            throw new HomelabException('Home Assistant refused the token. It needs one from an administrator.', 'refused', 502);
        }
        if ($reply['status'] < 200 || $reply['status'] >= 300) {
            throw new HomelabException('Home Assistant answered ' . $reply['status'] . '.', 'failed', 502);
        }

        return is_array($reply['json']) ? $reply['json'] : [];
    }

    /**
     * Compact entity rows. Falls back to /api/states only when the template is refused.
     *
     * @return list<array<string, mixed>>
     */
    public function states(): array
    {
        try {
            $rows = $this->templateJson(self::STATES);
            if (is_array($rows)) {
                $rows = array_map(self::row(...), array_values(array_filter($rows, static fn (mixed $one): bool => is_array($one) && count($one) === 6)));
            }
        } catch (HomelabException $e) {
            if ($e->codeName !== 'bad_answer' && $e->codeName !== 'failed' && $e->codeName !== 'malformed') {
                throw $e;
            }
            $rows = $this->json('GET', '/api/states');
        }
        if (!is_array($rows) || !array_is_list($rows)) {
            throw new HomelabException('Home Assistant gave a state list that was not JSON.', 'malformed', 502);
        }

        return array_values(array_filter($rows, 'is_array'));
    }

    /**
     * @param list<mixed> $one
     * @return array<string, mixed>
     */
    private static function row(array $one): array
    {
        return [
            'entity_id' => $one[0], 'state' => $one[1], 'last_changed' => $one[2],
            'attributes' => array_filter(['friendly_name' => $one[3], 'unit_of_measurement' => $one[4], 'device_class' => $one[5]], static fn (mixed $value): bool => $value !== null),
        ];
    }

    /** @return array<string, mixed> */
    public function entity(string $id): array
    {
        $row = $this->json('GET', '/api/states/' . $id);
        if (!is_array($row) || ($row['entity_id'] ?? '') === '') {
            throw new HomelabException('Home Assistant gave an answer that was not expected.', 'bad_answer', 502);
        }

        return $row;
    }

    /** @return array<string, mixed> */
    public function summaryBits(): array
    {
        $bits = $this->templateJson(self::SUMMARY);
        if (!is_array($bits)) {
            throw new HomelabException('Home Assistant gave a summary that was not JSON.', 'malformed', 502);
        }

        return $bits;
    }

    public function template(string $template): string
    {
        $reply = $this->send('POST', '/api/template', json_encode(['template' => $template], JSON_THROW_ON_ERROR));
        $this->ok($reply);

        return $reply['body'];
    }

    /** @return mixed */
    public function json(string $method, string $path, ?array $body = null): mixed
    {
        $payload = $body === null ? null : json_encode($body === [] ? new \stdClass() : $body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $reply = $this->send($method, $path, $payload);
        $this->ok($reply);
        if (!is_array($reply['json']) && !is_string($reply['json']) && $reply['json'] !== null) {
            throw new HomelabException('Home Assistant gave an answer that was not expected.', 'malformed', 502);
        }
        if ($reply['json'] === null && trim($reply['body']) !== '' && trim($reply['body']) !== 'null') {
            throw new HomelabException('Home Assistant gave an answer that was not JSON.', 'malformed', 502);
        }

        return $reply['json'];
    }

    /** @return mixed */
    private function templateJson(string $template): mixed
    {
        $text = $this->template($template);
        $json = json_decode($text, true);
        if ($json === null && trim($text) !== 'null') {
            throw new HomelabException('Home Assistant gave an answer that was not JSON.', 'malformed', 502);
        }

        return $json;
    }

    /** @param array{status: int, body: string, type: string, json: mixed, error: string, cut: bool} $reply */
    private function ok(array $reply): void
    {
        if ($reply['status'] === 0) {
            throw new HomelabException($reply['error'] !== '' ? $reply['error'] : 'Home Assistant did not answer.', 'unreachable', 502);
        }
        if ($reply['cut']) {
            throw new HomelabException('Home Assistant sent more than 8 MB. Ask for less at a time.', 'too_large', 502);
        }
        if ($reply['status'] >= 200 && $reply['status'] < 300) {
            return;
        }
        $said = is_array($reply['json']) ? (string) ($reply['json']['message'] ?? $reply['json']['detail'] ?? '') : '';
        $said = JsonHttp::redact($said, $this->token);
        throw match ($reply['status']) {
            401, 403 => new HomelabException('Home Assistant refused the token. It needs one from an administrator.', 'refused', 502),
            404 => new HomelabException('Home Assistant does not have that.' . ($said === '' ? '' : ' It said: ' . $said), 'missing', 404),
            default => new HomelabException('Home Assistant answered ' . $reply['status'] . '.' . ($said === '' ? '' : ' It said: ' . $said), 'failed', 502),
        };
    }
}
