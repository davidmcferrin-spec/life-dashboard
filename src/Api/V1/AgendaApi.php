<?php

declare(strict_types=1);

namespace Dashboard\Api\V1;

use Dashboard\Calendar\CalendarService;
use Dashboard\Documents\DocumentService;
use Dashboard\Router\Router;
use Dashboard\Tracking\Services;

/** Calendar feeds (calendar:read, calendar:write) and the document log (documents:read, documents:write). */
final class AgendaApi
{
    public function __construct(
        private readonly ApiRunner $runner,
        private readonly Services $svc,
    ) {}

    public function register(Router $r): void
    {
        $run = $this->runner;
        $r->get('/api/v1/calendar/events', fn () => $run->run(fn (int $u) => $this->calendar()->events($u, self::query('from'), self::query('to'))));
        $r->get('/api/v1/calendar/sources', fn () => $run->run(fn (int $u) => $this->calendar()->sources($u)));
        $r->post('/api/v1/calendar/sources', fn () => $run->run(fn (int $u) => $this->calendar()->add($u, $run->body()), 201, true));
        $r->post('/api/v1/calendar/sync', fn () => $run->run(fn (int $u) => $this->calendar()->syncAll($u) + $this->calendar()->sources($u), 200, true));
        $r->post('/api/v1/calendar/sources/{id}', fn (array $p) => $run->run(fn (int $u) => $this->calendar()->update($u, (int) $p['id'], $run->body()), 200, true));
        $r->post('/api/v1/calendar/sources/{id}/delete', fn (array $p) => $run->run(
            fn (int $u) => $this->calendar()->delete($u, (int) $p['id'], ($run->body()['confirm'] ?? false) === true),
            200,
            true
        ));

        $r->get('/api/v1/documents', fn () => $run->run(fn (int $u) => $this->documents()->list(
            $u,
            self::query('kind') ?? '',
            is_numeric(self::query('within_days')) ? (int) self::query('within_days') : null
        )));
        $r->post('/api/v1/documents', fn () => $run->run(fn (int $u) => $this->documents()->add($u, $run->body()), 201, true));
        $r->post('/api/v1/documents/{id}', fn (array $p) => $run->run(fn (int $u) => $this->documents()->update($u, (int) $p['id'], $run->body()), 200, true));
        $r->post('/api/v1/documents/{id}/delete', fn (array $p) => $run->run(
            fn (int $u) => $this->documents()->delete($u, (int) $p['id'], ($run->body()['confirm'] ?? false) === true),
            200,
            true
        ));
    }

    private static function query(string $key): ?string
    {
        return is_string($_GET[$key] ?? null) ? $_GET[$key] : null;
    }

    private function calendar(): CalendarService
    {
        return new CalendarService($this->svc->db, $this->svc->clock);
    }

    private function documents(): DocumentService
    {
        return new DocumentService($this->svc->db, $this->svc->clock);
    }
}
