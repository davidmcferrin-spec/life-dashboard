<?php

declare(strict_types=1);

namespace Dashboard\Api\V1;

use Dashboard\Alerts\AlertRules;
use Dashboard\Alerts\PhoneChoices;
use Dashboard\Alerts\WakeAlerts;
use Dashboard\Notification\NotificationService;
use Dashboard\Notification\PushRelay;
use Dashboard\Router\Router;
use Dashboard\Support\ForbiddenException;
use Dashboard\Support\NotFoundException;
use Dashboard\Support\ValidationException;
use Dashboard\Tracking\Services;

/** Alert rules (alerts:read, alerts:write) and notifications (notifications:read, notifications:write). */
final class AlertApi
{
    public function __construct(
        private readonly ApiRunner $runner,
        private readonly Services $svc,
    ) {}

    public function register(Router $r): void
    {
        $r->get('/api/v1/alerts', fn () => $this->runner->run(fn (int $u) => $this->rules()->list($u)));
        $r->get('/api/v1/alerts/readings', fn () => $this->runner->run(fn (int $u) => $this->rules()->catalog($u, $this->host($u))));
        $r->get('/api/v1/alerts/reading', fn () => $this->runner->run(
            fn (int $u) => $this->rules()->readNow($u, (string) ($_GET['key'] ?? ''), $this->host($u))
        ));
        $r->post('/api/v1/alerts', fn () => $this->runner->run(fn (int $u) => $this->rules()->create($u, $this->runner->body(), $this->host($u)), 201, true));
        $r->post('/api/v1/alerts/check', fn () => $this->runner->run(fn (int $u) => $this->rules()->run($u) + [
            'wake_hub' => WakeAlerts::fromDatabase($this->svc->db)->run($u),
        ], 200, true));
        $r->get('/api/v1/alerts/phone', fn () => $this->runner->run(fn (int $u) => PhoneChoices::fromDatabase($this->svc->db)->list($u)));
        $r->post('/api/v1/alerts/phone', fn () => $this->runner->run(
            fn (int $u) => PhoneChoices::fromDatabase($this->svc->db)->set($u, $this->runner->body()),
            200,
            true
        ));
        $r->get('/api/v1/alerts/push', fn () => $this->runner->run(fn (int $u) => $this->relay($u)->view($u)));
        $r->post('/api/v1/alerts/push', fn () => $this->runner->run(fn (int $u) => $this->relay($u)->save($u, $this->runner->body()), 200, true));
        $r->post('/api/v1/alerts/push/test', fn () => $this->runner->run(fn (int $u) => $this->relay($u)->test($u), 200, true));
        $r->post('/api/v1/alerts/{id}', fn (array $p) => $this->runner->run(
            fn (int $u) => $this->rules()->update($u, (int) $p['id'], $this->runner->body(), $this->host($u)),
            200,
            true
        ));
        $r->post('/api/v1/alerts/{id}/delete', fn (array $p) => $this->runner->run(
            fn (int $u) => $this->rules()->delete($u, (int) $p['id'], ($this->runner->body()['confirm'] ?? false) === true),
            200,
            true
        ));

        $r->get('/api/v1/notifications', fn () => $this->runner->run(
            fn (int $u) => $this->notes()->list($u, match ('1') {
                (string) ($_GET['pod'] ?? '') => 'pod',
                (string) ($_GET['phone'] ?? '') => 'phone',
                default => 'web',
            })
        ));
        $r->post('/api/v1/notifications', fn () => $this->runner->run(fn (int $u) => $this->send($u), 201, true));
        $r->post('/api/v1/notifications/read', fn () => $this->runner->run(fn (int $u) => $this->notes()->markAllRead($u), 200, true));
        $r->post('/api/v1/notifications/{id}/read', fn (array $p) => $this->runner->run(fn (int $u) => [
            'notification' => $this->notes()->markRead($u, (int) $p['id']) ?? throw new NotFoundException('That notification is not here.'),
        ], 200, true));
    }

    /** @return array{notification: array<string, mixed>} */
    private function send(int $userId): array
    {
        $body = $this->runner->body();
        foreach (['title', 'body', 'href'] as $key) {
            if (isset($body[$key]) && !is_string($body[$key])) {
                throw ValidationException::withFields([$key => $key . ' must be text.']);
            }
        }
        try {
            return ['notification' => $this->notes()->create(
                $userId,
                $body['title'] ?? '',
                $body['body'] ?? '',
                $body['href'] ?? null,
                'message',
                ($body['urgent'] ?? false) === true,
                ($body['phone'] ?? true) !== false
            )];
        } catch (\InvalidArgumentException $e) {
            throw $e instanceof ValidationException ? $e : ValidationException::withFields(['notification' => $e->getMessage()]);
        }
    }

    /** This server's own readings are for an admin, and for a key that could read them on its own. */
    private function host(int $userId): bool
    {
        $scopes = $this->runner->grantedScopes();

        return (int) $this->svc->db->fetchScalar('SELECT is_admin FROM users WHERE id = ?', [$userId]) === 1
            && ($scopes === null || Scope::allows($scopes, 'system:read'));
    }

    /** The server calls the saved address, which can be on this network, so it is for an admin. */
    private function relay(int $userId): PushRelay
    {
        if ((int) $this->svc->db->fetchScalar('SELECT is_admin FROM users WHERE id = ?', [$userId]) !== 1) {
            throw new ForbiddenException('Only an admin can use a push server.');
        }

        return new PushRelay($this->svc->db);
    }

    private function rules(): AlertRules
    {
        return AlertRules::fromDatabase($this->svc->db);
    }

    private function notes(): NotificationService
    {
        return new NotificationService($this->svc->db);
    }
}
