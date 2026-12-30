<?php

declare(strict_types=1);

namespace Dashboard\Api\V1;

use Dashboard\Home\HomeAssistant;
use Dashboard\Router\Router;
use Dashboard\Tracking\Services;

/** Home Assistant's API (homeassistant:read, homeassistant:write), for an admin. An id is always an argument, never part of the address. */
final class HomeAssistantApi
{
    public function __construct(
        private readonly ApiRunner $runner,
        private readonly Services $svc,
    ) {}

    public function register(Router $r): void
    {
        $r->get('/api/v1/homeassistant/config', $this->read(static fn (HomeAssistant $home): array => $home->config()));
        $r->get('/api/v1/homeassistant/summary', $this->read(static fn (HomeAssistant $home): array => $home->summary()));
        $r->get('/api/v1/homeassistant/components', $this->read(static fn (HomeAssistant $home): array => $home->components()));
        $r->get('/api/v1/homeassistant/areas', $this->read(static fn (HomeAssistant $home): array => $home->areas()));
        $r->get('/api/v1/homeassistant/states', $this->read(static fn (HomeAssistant $home): array => $home->states($_GET)));
        $r->get('/api/v1/homeassistant/state', $this->read(static fn (HomeAssistant $home): array => $home->state($_GET)));
        $r->get('/api/v1/homeassistant/history', $this->read(static fn (HomeAssistant $home): array => $home->history($_GET)));
        $r->get('/api/v1/homeassistant/logbook', $this->read(static fn (HomeAssistant $home): array => $home->logbook($_GET)));
        $r->get('/api/v1/homeassistant/error-log', $this->read(static fn (HomeAssistant $home): array => $home->errorLog($_GET)));
        $r->get('/api/v1/homeassistant/services', $this->read(static fn (HomeAssistant $home): array => $home->services($_GET)));
        $r->get('/api/v1/homeassistant/events', $this->read(static fn (HomeAssistant $home): array => $home->events()));
        $r->get('/api/v1/homeassistant/calendars', $this->read(static fn (HomeAssistant $home): array => $home->calendars()));
        $r->get('/api/v1/homeassistant/calendar-events', $this->read(static fn (HomeAssistant $home): array => $home->calendarEvents($_GET)));
        $r->get('/api/v1/homeassistant/camera', $this->read(static fn (HomeAssistant $home): array => $home->camera($_GET)));

        $r->post('/api/v1/homeassistant/call', $this->write(static fn (HomeAssistant $home, array $body): array => $home->call($body)));
        $r->post('/api/v1/homeassistant/state', $this->write(static fn (HomeAssistant $home, array $body): array => $home->setState($body)));
        $r->post('/api/v1/homeassistant/state/delete', $this->write(static fn (HomeAssistant $home, array $body): array => $home->deleteState($body)));
        $r->post('/api/v1/homeassistant/event', $this->write(static fn (HomeAssistant $home, array $body): array => $home->fire($body)));
        $r->post('/api/v1/homeassistant/template', $this->write(static fn (HomeAssistant $home, array $body): array => $home->template($body)));
        $r->post('/api/v1/homeassistant/check-config', $this->write(static fn (HomeAssistant $home): array => $home->checkConfig()));
        $r->post('/api/v1/homeassistant/intent', $this->write(static fn (HomeAssistant $home, array $body): array => $home->intent($body)));
        $r->post('/api/v1/homeassistant/request', $this->write(static fn (HomeAssistant $home, array $body): array => $home->request($body)));
        $r->post('/api/v1/homeassistant/command', $this->write(static fn (HomeAssistant $home, array $body): array => $home->command($body)));
    }

    /** @param callable(HomeAssistant): array<string, mixed> $do */
    private function read(callable $do): callable
    {
        return fn () => $this->runner->run(fn (int $userId): array => $do($this->home($userId)));
    }

    /** @param callable(HomeAssistant, array<string, mixed>): array<string, mixed> $do */
    private function write(callable $do): callable
    {
        return fn () => $this->runner->run(fn (int $userId): array => $do($this->home($userId), $this->runner->body()), 200, true);
    }

    private function home(int $userId): HomeAssistant
    {
        $home = new HomeAssistant($this->svc->db, $this->svc->clock);
        $home->check($userId);

        return $home;
    }
}
