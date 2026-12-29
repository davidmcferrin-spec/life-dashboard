<?php

declare(strict_types=1);

namespace Dashboard\Ollama;

use Dashboard\DB\Database;
use Dashboard\Settings\SettingsRegistry;

/** The one machine-wide row. An empty chat model means the hardware default. */
final class OllamaSettings
{
    public function __construct(private readonly Database $db) {}

    /**
     * @return array{base_url: string, chat_model: string, embed_model: string}
     */
    public function get(): array
    {
        try {
            $registry = new SettingsRegistry($this->db);
            $base = $registry->getServer('ollama.base_url');
            $row = $base === null ? null : [
                'base_url' => $base,
                'chat_model' => (string) ($registry->getServer('ollama.chat_model') ?? ''),
                'embed_model' => (string) ($registry->getServer('ollama.embed_model') ?? ''),
            ];
        } catch (\Throwable) {
            $row = null;
        }
        if ($row === null) {
            return [
                'base_url'    => OllamaEndpoint::DEFAULT_URL,
                'chat_model'  => '',
                'embed_model' => OllamaEndpoint::DEFAULT_EMBED,
            ];
        }

        return [
            'base_url'    => (string) $row['base_url'],
            'chat_model'  => (string) $row['chat_model'],
            'embed_model' => (string) $row['embed_model'],
        ];
    }

    /**
     * @return array{base_url: string, chat_model: string, embed_model: string}
     */
    public function save(string $baseUrl, string $chatModel, string $embedModel): array
    {
        $base = OllamaEndpoint::baseUrl($baseUrl);
        $chat = OllamaEndpoint::model($chatModel, 'chat_model', false);
        $embed = OllamaEndpoint::model($embedModel, 'embed_model', true);
        $registry = new SettingsRegistry($this->db);
        $registry->setServer('ollama.base_url', $base, 'ollama', 'string');
        $registry->setServer('ollama.chat_model', $chat, 'ollama', 'string');
        $registry->setServer('ollama.embed_model', $embed, 'ollama', 'string');

        return ['base_url' => $base, 'chat_model' => $chat, 'embed_model' => $embed];
    }

    /**
     * @param array{base_url: string, chat_model: string, embed_model: string} $row
     * @param array<string, mixed>|null $plan
     * @return array{base_url: string, chat_model: string, embed_model: string}
     */
    public static function effective(array $row, ?array $plan): array
    {
        $chat = $row['chat_model'];
        if ($chat === '') {
            $fromPlan = is_array($plan) ? (string) ($plan['chat_model'] ?? '') : '';
            $chat = $fromPlan !== '' ? $fromPlan : OllamaEndpoint::DEFAULT_CHAT;
        }
        $embed = $row['embed_model'] !== '' ? $row['embed_model'] : OllamaEndpoint::DEFAULT_EMBED;

        return [
            'base_url'    => $row['base_url'] !== '' ? $row['base_url'] : OllamaEndpoint::DEFAULT_URL,
            'chat_model'  => $chat,
            'embed_model' => $embed,
        ];
    }
}
