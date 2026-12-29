<?php

declare(strict_types=1);

namespace Dashboard\Api\V1;

use Dashboard\Assist\FactAccess;
use Dashboard\Home\HomeBriefing;
use Dashboard\Router\Router;
use Dashboard\Settings\ToolSettings;
use Dashboard\Shell\Palette;
use Dashboard\Tracking\Services;

final class ShellApi
{
    public function __construct(
        private readonly ApiRunner $runner,
        private readonly Services $svc,
    ) {}

    public function register(Router $r): void
    {
        $r->get('/api/v1/home/briefing', fn () => $this->run(function (int $u): array {
            $access = $this->access($u);
            $brief = HomeBriefing::fromDatabase($this->svc->db)->assemble($u, $access->sessionAdmin(), $access);
            if (isset($_GET['take']) && (string) $_GET['take'] === '1') {
                $brief['take'] = HomeBriefing::fromDatabase($this->svc->db)->take($u, $brief, $access);
            }

            return $brief;
        }));
        $r->get('/api/v1/search/palette', fn () => $this->run(function (int $u): array {
            $ask = isset($_GET['ask']) && (string) $_GET['ask'] === '1';

            return Palette::fromDatabase($this->svc->db)->query($u, (string) ($_GET['q'] ?? ''), $this->access($u), $ask);
        }));
        $r->post('/api/v1/search/palette', fn () => $this->run(function (int $u): array {
            return Palette::fromDatabase($this->svc->db)->act($u, $this->runner->body(), $this->runner->grantedScopes());
        }, 200, true));
        $r->get('/api/v1/settings/tool/{tool}', fn (array $p) => $this->run(function (int $u) use ($p): array {
            return (new ToolSettings($this->svc->db))->get($u, (string) ($p['tool'] ?? ''), $this->runner->grantedScopes());
        }));
        $r->post('/api/v1/settings/tool/{tool}', fn (array $p) => $this->run(function (int $u) use ($p): array {
            return (new ToolSettings($this->svc->db))->save($u, (string) ($p['tool'] ?? ''), $this->runner->body(), $this->runner->grantedScopes());
        }, 200, true));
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

    /**
     * @param callable(int): array<string, mixed> $fn
     */
    private function run(callable $fn, int $status = 200, bool $mutating = false): void
    {
        $this->runner->run($fn, $status, $mutating);
    }
}
