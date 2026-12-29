<?php

declare(strict_types=1);

namespace Dashboard\Assist;

use Dashboard\DB\Database;
use Dashboard\Ollama\OllamaEndpoint;
use Dashboard\Ollama\OllamaSettings;
use Dashboard\Settings\GrokConnection;
use Dashboard\Settings\SystemSettingsRepository;
use Dashboard\Support\ValidationException;

final class AssistService
{
    public function __construct(
        private readonly Database $db,
        private readonly ?FactSource $facts = null,
        private readonly ?ModelTransport $transport = null,
        private readonly ?SlotStore $slots = null,
        private readonly ?TurnStore $turns = null,
        private readonly ?ResolvedProviders $resolved = null,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function command(int $userId, string $text, string $channel = 'command', ?FactAccess $access = null): array
    {
        $match = $this->prepared($text, $channel);
        if ($match === null) {
            return [
                'matched'         => false,
                'route'           => 'shortcut',
                'shortcut'        => null,
                'text'            => '',
                'data'            => [],
                'provider'        => null,
                'fallback_reason' => null,
                'ok'              => true,
            ];
        }

        return $this->shortcut($userId, $this->clip($text), $this->channel($channel), $match, $access ?? FactAccess::session(false));
    }

    /**
     * $ground gives the local model the dashboard facts the question is about. A
     * caller whose prompt already holds its facts turns it off.
     *
     * @return array<string, mixed>
     */
    public function ask(int $userId, string $text, string $channel = 'command', ?FactAccess $access = null, bool $ground = true): array
    {
        $channel = $this->channel($channel);
        $clip = $this->clip($text);
        $access ??= FactAccess::session(false);
        $match = $ground ? CommandRouter::match($clip) : null;
        if ($match !== null) {
            return $this->shortcut($userId, $clip, $channel, $match, $access);
        }
        $facts = $ground ? $this->factsFor($userId, $clip, $access) : [];
        $config = (new AssistSettings($this->db))->get();
        $caller = new ModelCaller($this->transport ?? new StreamModelTransport(), $this->slots ?? new PgSlotStore($this->db), $this->resolved ?? $this->providers($config));
        $result = (new ProviderChain())->run($config->chain(), static fn (array $provider): array => $caller->complete($provider, $clip, $ground ? ModelBrief::system($provider['id'], $facts) : ''));
        $spoken = $result['ok']
            ? $result['text']
            : ($facts !== [] ? 'The assistant did not answer. Here is what the dashboard has: ' . implode(' ', $facts) : 'No configured provider answered.');
        $this->turns()->write($userId, $channel, $clip, 'model', null, $result['provider'], $result['fallback_reason']);

        return [
            'matched'         => false,
            'route'           => 'model',
            'shortcut'        => null,
            'text'            => $spoken,
            'data'            => [],
            'provider'        => $result['provider'],
            'fallback_reason' => $result['fallback_reason'],
            'ok'              => $result['ok'],
        ];
    }

    /**
     * @return list<string>
     */
    private function factsFor(int $userId, string $text, FactAccess $access): array
    {
        $topics = FactTopics::about($text);
        if ($topics === []) {
            return [];
        }
        $data = ($this->facts ?? new LiveFacts($this->db))->load($userId, ['id' => 'facts', 'query' => implode(',', $topics)], $access);

        return array_values(array_filter($data['lines'] ?? [], 'is_string'));
    }

    /**
     * @param array{id: string, query: string} $match
     * @return array<string, mixed>
     */
    private function shortcut(int $userId, string $text, string $channel, array $match, FactAccess $access): array
    {
        $data = ($this->facts ?? new LiveFacts($this->db))->load($userId, $match, $access);
        $spoken = CommandBrief::speak($match['id'], $data);
        $this->turns()->write($userId, $channel, $text, 'shortcut', $match['id'], null, null);

        return [
            'matched'         => true,
            'route'           => 'shortcut',
            'shortcut'        => $match['id'],
            'text'            => $spoken,
            'data'            => $data,
            'provider'        => null,
            'fallback_reason' => null,
            'ok'              => true,
        ];
    }

    /**
     * An unmatched command is recorded with a null shortcut.
     * A blank question is refused before that.
     *
     * @return array{id: string, query: string}|null
     */
    private function prepared(string $text, string $channel): ?array
    {
        $this->channel($channel);

        return CommandRouter::match($this->clip($text));
    }

    private function clip(string $text): string
    {
        $text = trim($text);
        if ($text === '') {
            throw ValidationException::withFields(['text' => 'Enter a question.']);
        }
        if (mb_strlen($text) > 2000) {
            throw ValidationException::withFields(['text' => 'That question is too long.']);
        }

        return $text;
    }

    private function channel(string $channel): string
    {
        $channel = strtolower(trim($channel));
        if (!in_array($channel, ['command', 'voice'], true)) {
            throw ValidationException::withFields(['channel' => 'Channel is command or voice.']);
        }

        return $channel;
    }

    private function providers(AssistConfig $config): ResolvedProviders
    {
        $local = OllamaSettings::effective((new OllamaSettings($this->db))->get(), null);
        $grok = (new SystemSettingsRepository($this->db))->getJson(GrokConnection::KEY);
        $grokUrl = is_array($grok) && is_string($grok['api_url'] ?? null) ? $grok['api_url'] : '';
        $grokToken = is_array($grok) && is_string($grok['api_secret'] ?? null) ? $grok['api_secret'] : '';

        return new ResolvedProviders(
            $config->concurrency,
            $local['base_url'] !== '' ? $local['base_url'] : OllamaEndpoint::DEFAULT_URL,
            $local['chat_model'],
            $grokUrl,
            $config->grokModel,
            $grokToken,
            $config->openaiUrl,
            $config->openaiModel,
            $config->openaiToken,
        );
    }

    private function turns(): TurnStore
    {
        return $this->turns ?? new PgTurnStore($this->db);
    }
}
