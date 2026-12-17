<?php

declare(strict_types=1);

namespace Dashboard\Assist;

use Dashboard\Settings\GrokConnection;
use Dashboard\Settings\SecretMask;
use Dashboard\Support\ValidationException;

/**
 * Server-wide assist settings. Secrets stay in the encrypted system_settings row.
 */
final class AssistConfig
{
    public const KEY = 'assist';

    public const IDS = ['ollama', 'grok', 'openai'];

    public const LABELS = [
        'ollama' => 'Ollama',
        'grok'   => 'Grok',
        'openai' => 'OpenAI-compatible',
    ];

    /**
     * @param list<string> $order
     * @param array<string, bool> $enabled
     */
    public function __construct(
        public readonly int $concurrency,
        public readonly array $order,
        public readonly array $enabled,
        public readonly string $grokModel,
        public readonly string $openaiUrl,
        public readonly string $openaiModel,
        public readonly string $openaiToken,
        public readonly string $sttUrl,
        public readonly string $sttToken,
        public readonly string $ttsUrl,
        public readonly string $ttsToken,
        public readonly string $sttPrefer,
    ) {}

    public static function defaults(): self
    {
        return new self(1, self::IDS, ['ollama' => true, 'grok' => false, 'openai' => false], '', '', '', '', '', '', '', '', 'browser');
    }

    /**
     * @param array<string, mixed> $stored
     * @param array<string, mixed> $input
     */
    public static function fromInput(array $stored, array $input): self
    {
        $concurrency = $input['local_concurrency'] ?? $stored['local_concurrency'] ?? 1;
        if (is_string($concurrency) && preg_match('/^\d+$/', $concurrency) === 1) {
            $concurrency = (int) $concurrency;
        }
        if (!is_int($concurrency) || $concurrency < 1 || $concurrency > 4) {
            throw ValidationException::withFields(['local_concurrency' => 'Local concurrency is 1 to 4.']);
        }

        $order = self::order($input['order'] ?? $input['position'] ?? $stored['order'] ?? self::IDS);
        $enabled = self::enabled($input, $stored);
        $grokModel = self::model($input['grok_model'] ?? $stored['grok_model'] ?? '', 'grok_model');
        $openaiUrl = self::url($input['openai_url'] ?? $stored['openai_url'] ?? '', 'openai_url');
        $openaiModel = self::model($input['openai_model'] ?? $stored['openai_model'] ?? '', 'openai_model');
        $openaiToken = self::secret($input['openai_token'] ?? '', $stored['openai_token'] ?? '', self::urlMoved($stored, 'openai_url', $openaiUrl));
        $sttUrl = self::url($input['stt_url'] ?? $stored['stt_url'] ?? '', 'stt_url');
        $sttToken = self::secret($input['stt_token'] ?? '', $stored['stt_token'] ?? '', self::urlMoved($stored, 'stt_url', $sttUrl));
        $ttsUrl = self::url($input['tts_url'] ?? $stored['tts_url'] ?? '', 'tts_url');
        $ttsToken = self::secret($input['tts_token'] ?? '', $stored['tts_token'] ?? '', self::urlMoved($stored, 'tts_url', $ttsUrl));
        $prefer = strtolower(trim((string) ($input['stt_prefer'] ?? $stored['stt_prefer'] ?? 'browser')));
        if (!in_array($prefer, ['browser', 'server'], true)) {
            throw ValidationException::withFields(['stt_prefer' => 'Speech input is browser or server.']);
        }

        return new self(
            $concurrency,
            $order,
            $enabled,
            $grokModel,
            $openaiUrl,
            $openaiModel,
            $openaiToken,
            $sttUrl,
            $sttToken,
            $ttsUrl,
            $ttsToken,
            $prefer,
        );
    }

    /**
     * @param array<string, mixed>|null $stored
     */
    public static function fromStored(?array $stored): self
    {
        if ($stored === null || $stored === []) {
            return self::defaults();
        }

        return self::fromInput($stored, []);
    }

    /**
     * @return array<string, mixed>
     */
    public function stored(): array
    {
        return [
            'local_concurrency' => $this->concurrency,
            'order'             => $this->order,
            'enabled'           => $this->enabled,
            'grok_model'        => $this->grokModel,
            'openai_url'        => $this->openaiUrl,
            'openai_model'      => $this->openaiModel,
            'openai_token'      => $this->openaiToken,
            'stt_url'           => $this->sttUrl,
            'stt_token'         => $this->sttToken,
            'tts_url'           => $this->ttsUrl,
            'tts_token'         => $this->ttsToken,
            'stt_prefer'        => $this->sttPrefer,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function view(): array
    {
        $providers = [];
        foreach ($this->order as $id) {
            $providers[] = [
                'id'      => $id,
                'label'   => self::LABELS[$id],
                'enabled' => $this->enabled[$id] ?? false,
            ];
        }

        return [
            'local_concurrency' => $this->concurrency,
            'stt_prefer'        => $this->sttPrefer,
            'providers'         => $providers,
            'grok_model'        => $this->grokModel,
            'openai_url'        => $this->openaiUrl,
            'openai_model'      => $this->openaiModel,
            'openai_token_hint' => SecretMask::hint($this->openaiToken),
            'stt_url'           => $this->sttUrl,
            'stt_token_hint'    => SecretMask::hint($this->sttToken),
            'tts_url'           => $this->ttsUrl,
            'tts_token_hint'    => SecretMask::hint($this->ttsToken),
            'tts_configured'    => $this->ttsUrl !== '',
            'stt_configured'    => $this->sttUrl !== '',
        ];
    }

    /**
     * @return list<array{id: string, label: string}>
     */
    public function chain(): array
    {
        $out = [];
        foreach ($this->order as $id) {
            if (!empty($this->enabled[$id])) {
                $out[] = ['id' => $id, 'label' => self::LABELS[$id]];
            }
        }

        return $out;
    }

    public static function url(mixed $raw, string $field): string
    {
        $text = trim((string) $raw);
        if ($text === '') {
            return '';
        }
        try {
            GrokConnection::url($text);
        } catch (\InvalidArgumentException $e) {
            throw ValidationException::withFields([$field => $e->getMessage()]);
        }

        return $text;
    }

    public static function model(mixed $raw, string $field): string
    {
        $text = trim((string) $raw);
        if ($text === '') {
            return '';
        }
        if (preg_match('/^[A-Za-z0-9_.:-]{1,80}$/', $text) !== 1) {
            throw ValidationException::withFields([$field => 'Model name is not valid.']);
        }

        return $text;
    }

    /**
     * @param mixed $order
     * @return list<string>
     */
    private static function order(mixed $order): array
    {
        if (is_array($order) && self::isPositionMap($order)) {
            $ranked = [];
            foreach (self::IDS as $id) {
                $rank = $order[$id] ?? null;
                if (is_string($rank) && preg_match('/^\d+$/', $rank) === 1) {
                    $rank = (int) $rank;
                }
                if (!is_int($rank)) {
                    throw ValidationException::withFields(['order' => 'Each provider needs a position from 1 to 3.']);
                }
                $ranked[$id] = $rank;
            }
            $ids = self::IDS;
            usort($ids, static function (string $a, string $b) use ($ranked): int {
                return $ranked[$a] <=> $ranked[$b] ?: array_search($a, self::IDS, true) <=> array_search($b, self::IDS, true);
            });
            $order = $ids;
        }
        if (!is_array($order)) {
            throw ValidationException::withFields(['order' => 'Provider order must list ollama, grok, and openai.']);
        }
        $ids = [];
        foreach ($order as $id) {
            $id = strtolower(trim((string) $id));
            if (!in_array($id, self::IDS, true) || in_array($id, $ids, true)) {
                throw ValidationException::withFields(['order' => 'Provider order must list ollama, grok, and openai once each.']);
            }
            $ids[] = $id;
        }
        if (count($ids) !== count(self::IDS)) {
            throw ValidationException::withFields(['order' => 'Provider order must list ollama, grok, and openai once each.']);
        }

        return $ids;
    }

    /**
     * @param array<mixed> $order
     */
    private static function isPositionMap(array $order): bool
    {
        foreach (self::IDS as $id) {
            if (!array_key_exists($id, $order)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<string, mixed> $input
     * @param array<string, mixed> $stored
     * @return array<string, bool>
     */
    private static function enabled(array $input, array $stored): array
    {
        $previous = is_array($stored['enabled'] ?? null) ? $stored['enabled'] : ['ollama' => true, 'grok' => false, 'openai' => false];
        $raw = $input['enabled'] ?? null;
        if ($raw === null && !empty($input['enabled_present'])) {
            $raw = [];
        }
        if ($raw === null) {
            $out = [];
            foreach (self::IDS as $id) {
                $out[$id] = !empty($previous[$id]);
            }

            return $out;
        }
        if (!is_array($raw)) {
            throw ValidationException::withFields(['enabled' => 'Enabled providers must be a list.']);
        }
        $flags = [];
        $list = array_is_list($raw);
        foreach (self::IDS as $id) {
            if ($list) {
                $flags[$id] = in_array($id, $raw, true) || in_array($id, array_map('strval', $raw), true);
                continue;
            }
            if (!array_key_exists($id, $raw)) {
                $flags[$id] = false;
                continue;
            }
            $value = $raw[$id];
            $flags[$id] = $value === true || $value === 1 || $value === '1' || $value === 'on';
        }

        return $flags;
    }

    /**
     * @param array<string, mixed> $stored
     */
    private static function urlMoved(array $stored, string $field, string $next): bool
    {
        return self::url($stored[$field] ?? '', $field) !== $next;
    }

    private static function secret(mixed $incoming, mixed $previous, bool $urlMoved): string
    {
        $text = trim((string) $incoming);
        if ($text === '') {
            if ($urlMoved) {
                return '';
            }

            return is_string($previous) ? $previous : '';
        }
        if (strlen($text) > 500 || preg_match('/[\r\n\0]/', $text) === 1) {
            throw ValidationException::withFields(['token' => 'That token cannot be saved.']);
        }

        return $text;
    }
}
