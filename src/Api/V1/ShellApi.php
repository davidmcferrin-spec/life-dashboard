<?php

declare(strict_types=1);

namespace Dashboard\Api\V1;

use Dashboard\Assist\FactAccess;
use Dashboard\Clock\AlarmSoundService;
use Dashboard\Home\HomeBriefing;
use Dashboard\Home\HomeView;
use Dashboard\Router\Router;
use Dashboard\Settings\PreferenceService;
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
            $brief = HomeBriefing::fromDatabase($this->svc->db)->assemble($u, $access->sessionAdmin(), $access, true);
            if (isset($_GET['take']) && (string) $_GET['take'] === '1') {
                $brief['take'] = HomeBriefing::fromDatabase($this->svc->db)->take($u, $brief, $access);
            }
            // The Home page asks for its own panels. A bearer client reads the fields instead.
            if (isset($_GET['view']) && (string) $_GET['view'] === '1' && !$access->isToken()) {
                return ['html' => HomeView::html($brief)];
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
            return (new ToolSettings($this->svc->db))->get($u, (string) ($p['tool'] ?? ''), $this->runner->grantedScopes(), (string) ($_GET['part'] ?? ''));
        }));
        $r->post('/api/v1/settings/tool/{tool}', fn (array $p) => $this->run(function (int $u) use ($p): array {
            return (new ToolSettings($this->svc->db))->save($u, (string) ($p['tool'] ?? ''), $this->runner->body(), $this->runner->grantedScopes(), (string) ($_GET['part'] ?? ''));
        }, 200, true));
        $r->get('/api/v1/clock', fn () => $this->run(fn (int $u) => [
            'clock' => (new PreferenceService($this->svc->db))->getFocusClock($u),
        ]));
        $r->post('/api/v1/clock', fn () => $this->run(function (int $u): array {
            $prefs = new PreferenceService($this->svc->db);
            $clock = $prefs->getFocusClock($u);
            $body = $this->runner->body();
            foreach (['timezone', 'format', 'font', 'date_position', 'background', 'time_color', 'date_color'] as $key) {
                if (isset($body[$key])) {
                    $clock[$key] = (string) $body[$key];
                }
            }
            foreach (['timezone_auto', 'show_seconds', 'colon_blink', 'show_broadcast_week'] as $key) {
                if (array_key_exists($key, $body)) {
                    $clock[$key] = (bool) $body[$key];
                }
            }
            if (isset($body['scale_percent'])) {
                $clock['scale_percent'] = (int) $body['scale_percent'];
            }
            if (isset($body['alarm']) && is_array($body['alarm'])) {
                $alarm = is_array($clock['alarm'] ?? null) ? $clock['alarm'] : [];
                $clock['alarm'] = array_merge($alarm, $body['alarm']);
            }
            $prefs->setFocusClock($u, $clock);

            return ['clock' => $prefs->getFocusClock($u)];
        }, 200, true));
        $r->get('/api/v1/clock/alarm-sounds', fn () => $this->run(fn (int $u) => [
            'sounds' => (new AlarmSoundService($this->svc->db))->listOptions($u),
            'has_mine' => (new AlarmSoundService($this->svc->db))->hasPersonal($u),
        ]));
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
