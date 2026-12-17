<?php

declare(strict_types=1);

namespace Dashboard\Assist;

use Dashboard\Audit\AuditLog;
use Dashboard\DB\Database;
use Dashboard\Deploy\DeployService;
use Dashboard\Settings\SystemSettingsRepository;
use Dashboard\Support\ForbiddenException;

final class AssistSettings
{
    public function __construct(private readonly Database $db) {}

    public static function assertChange(?int $tokenId, bool $mcpUpdatesEnabled): void
    {
        if (!DeployService::mcpRequestAllowed($mcpUpdatesEnabled, $tokenId)) {
            throw new ForbiddenException(DeployService::MCP_DISABLED);
        }
    }

    public function get(): AssistConfig
    {
        return AssistConfig::fromStored((new SystemSettingsRepository($this->db))->getJson(AssistConfig::KEY));
    }

    /**
     * @param array<string, mixed> $input
     */
    public function save(array $input, int $userId, string $actor = 'user', ?string $tool = null): AssistConfig
    {
        $repo = new SystemSettingsRepository($this->db);
        $stored = $repo->getJson(AssistConfig::KEY) ?? [];
        $next = AssistConfig::fromInput($stored, $input);
        $repo->setJson(AssistConfig::KEY, $next->stored(), $userId);
        (new AuditLog($this->db))->record($userId, $actor, $tool, 'POST', '/settings/assist', [
            'entity'             => 'assist',
            'local_concurrency'  => $next->concurrency,
            'order'              => implode(',', $next->order),
            'ollama'             => $next->enabled['ollama'],
            'grok'               => $next->enabled['grok'],
            'openai'             => $next->enabled['openai'],
            'stt'                => $next->sttUrl !== '',
            'tts'                => $next->ttsUrl !== '',
            'openai_token_set'   => $next->openaiToken !== '',
            'stt_token_set'      => $next->sttToken !== '',
            'tts_token_set'      => $next->ttsToken !== '',
        ]);

        return $next;
    }
}
