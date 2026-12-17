<?php

declare(strict_types=1);

namespace Dashboard\Api\V1;

use Dashboard\Assist\AssistService;
use Dashboard\Assist\AssistSettings;
use Dashboard\Assist\FactAccess;
use Dashboard\Assist\PgTurnStore;
use Dashboard\Assist\SpeechBridge;
use Dashboard\Assist\StreamModelTransport;
use Dashboard\Deploy\DeployService;
use Dashboard\Router\Router;
use Dashboard\Speech\SpeechUnavailableException;
use Dashboard\Support\ForbiddenException;
use Dashboard\Tracking\Services;

final class AssistApi
{
    public function __construct(
        private readonly ApiRunner $runner,
        private readonly Services $svc,
    ) {}

    public function register(Router $r): void
    {
        $r->post('/api/v1/assist/commands', fn () => $this->run(function (int $u): array {
            $body = $this->runner->body();

            return $this->service()->command($u, (string) ($body['text'] ?? ''), (string) ($body['channel'] ?? 'command'), $this->access($u));
        }, 200, true, 'assist:read'));
        $r->post('/api/v1/assist/ask', fn () => $this->run(function (int $u): array {
            $body = $this->runner->body();

            return $this->service()->ask($u, (string) ($body['text'] ?? ''), (string) ($body['channel'] ?? 'command'), $this->access($u));
        }, 200, true, 'assist:write'));
        $r->get('/api/v1/assist/settings', fn () => $this->run(function (int $u): array {
            $this->assertSettings($u);

            return ['settings' => (new AssistSettings($this->svc->db))->get()->view()];
        }));
        $r->post('/api/v1/assist/settings', fn () => $this->run(function (int $u): array {
            $this->assertSettings($u);
            $this->assertSettingsWrite();
            $actor = $this->runner->actor();
            $saved = (new AssistSettings($this->svc->db))->save(
                $this->runner->body(),
                $u,
                $actor->kind === 'ai' ? 'ai' : 'user',
                $actor->tool,
            );

            return ['settings' => $saved->view()];
        }, 200, true, 'assist:write'));
        $r->get('/api/v1/assist/voice', fn () => $this->run(function (int $u): array {
            $view = (new AssistSettings($this->svc->db))->get()->view();

            return [
                'stt_prefer'     => $view['stt_prefer'],
                'stt_configured' => $view['stt_configured'],
                'tts_configured' => $view['tts_configured'],
                'concurrency'    => $view['local_concurrency'],
            ];
        }));
        $r->get('/api/v1/assist/turns', fn () => $this->run(function (int $u): array {
            $limit = isset($_GET['limit']) ? (int) $_GET['limit'] : 20;

            return ['turns' => (new PgTurnStore($this->svc->db))->recent($u, $limit)];
        }));
        $r->post('/api/v1/assist/transcribe', fn () => $this->run(function (int $u): array {
            try {
                return $this->speech()->transcribeRequest();
            } catch (SpeechUnavailableException $e) {
                return ['error' => $e->getMessage(), 'http_status' => 503];
            }
        }, 200, true, 'assist:write'));
        $r->post('/api/v1/assist/speak', fn () => $this->run(function (int $u): array {
            $body = $this->runner->body();

            return $this->speech()->speak((string) ($body['text'] ?? ''));
        }, 200, true, 'assist:read'));
    }

    private function service(): AssistService
    {
        return new AssistService($this->svc->db);
    }

    private function speech(): SpeechBridge
    {
        $config = (new AssistSettings($this->svc->db))->get();

        return new SpeechBridge(new StreamModelTransport(), $config);
    }

    private function access(int $userId): FactAccess
    {
        $scopes = $this->runner->grantedScopes();
        if ($scopes !== null) {
            return FactAccess::token($scopes);
        }
        $flag = $this->svc->db->fetchScalar('SELECT is_admin FROM users WHERE id = ?', [$userId]);

        return FactAccess::session((int) $flag === 1);
    }

    private function assertSettingsWrite(): void
    {
        AssistSettings::assertChange($this->runner->tokenId(), (new DeployService($this->svc->db))->mcpUpdatesEnabled());
    }

    private function assertSettings(int $userId): void
    {
        if ($this->runner->grantedScopes() !== null) {
            return;
        }
        $flag = $this->svc->db->fetchScalar('SELECT is_admin FROM users WHERE id = ?', [$userId]);
        if ((int) $flag !== 1) {
            throw new ForbiddenException('Assist settings require an admin session.');
        }
    }

    /**
     * @param callable(int): array<string, mixed> $fn
     * @param list<string>|string|null $scope
     */
    private function run(callable $fn, int $status = 200, bool $mutating = false, array|string|null $scope = null): void
    {
        $this->runner->run($fn, $status, $mutating, $scope);
    }
}
