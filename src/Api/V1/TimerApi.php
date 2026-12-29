<?php

declare(strict_types=1);

namespace Dashboard\Api\V1;

use Dashboard\Clock\AlarmSoundService;
use Dashboard\Clock\TimerService;
use Dashboard\Router\Router;
use Dashboard\Tracking\Services;

/** Timers for the Clock page, the voice pod, and the phone. Scopes are timers:read and timers:write. */
final class TimerApi
{
    public function __construct(
        private readonly ApiRunner $runner,
        private readonly Services $svc,
    ) {}

    public function register(Router $r): void
    {
        $r->get('/api/v1/timers', fn () => $this->runner->run(fn (int $u) => $this->timers()->list($u)));
        $r->get('/api/v1/timers/sounds', fn () => $this->runner->run(fn (int $u) => [
            'tones' => TimerService::TONES,
            'uploads' => array_values(array_filter(
                (new AlarmSoundService($this->svc->db))->listOptions($u),
                static fn (array $sound): bool => !isset(TimerService::TONES[(string) $sound['id']])
            )),
        ]));
        $r->post('/api/v1/timers', fn () => $this->runner->run(fn (int $u) => $this->timers()->create($u, $this->runner->body()), 201, true));
        $r->post('/api/v1/timers/{id}', fn (array $p) => $this->runner->run(fn (int $u) => $this->timers()->update($u, self::id($p), $this->runner->body()), 200, true));
        $r->post('/api/v1/timers/{id}/start', fn (array $p) => $this->runner->run(fn (int $u) => $this->timers()->start($u, self::id($p)), 200, true));
        $r->post('/api/v1/timers/{id}/pause', fn (array $p) => $this->runner->run(fn (int $u) => $this->timers()->pause($u, self::id($p)), 200, true));
        $r->post('/api/v1/timers/{id}/stop', fn (array $p) => $this->runner->run(fn (int $u) => $this->timers()->stop($u, self::id($p)), 200, true));
        $r->post('/api/v1/timers/{id}/snooze', fn (array $p) => $this->runner->run(fn (int $u) => $this->timers()->snooze($u, self::id($p)), 200, true));
        $r->post('/api/v1/timers/{id}/extend', fn (array $p) => $this->runner->run(
            fn (int $u) => $this->timers()->extend($u, self::id($p), (int) ($this->runner->body()['seconds'] ?? 0)),
            200,
            true
        ));
        $r->post('/api/v1/timers/{id}/delete', fn (array $p) => $this->runner->run(fn (int $u) => $this->timers()->delete($u, self::id($p)), 200, true));
    }

    private function timers(): TimerService
    {
        return new TimerService($this->svc->db, $this->svc->clock);
    }

    /** @param array<string, string> $params */
    private static function id(array $params): int
    {
        return (int) ($params['id'] ?? 0);
    }
}
