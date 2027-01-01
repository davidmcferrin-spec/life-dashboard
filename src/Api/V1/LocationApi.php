<?php

declare(strict_types=1);

namespace Dashboard\Api\V1;

use Dashboard\Automation\AutomationRules;
use Dashboard\Automation\AutomationRunner;
use Dashboard\Automation\Facts;
use Dashboard\Home\HomeStates;
use Dashboard\Location\Airports;
use Dashboard\Location\Cities;
use Dashboard\Location\LocationService;
use Dashboard\Location\TravelMap;
use Dashboard\Phone\PhoneLive;
use Dashboard\Phone\PhoneService;
use Dashboard\Router\Router;
use Dashboard\Settings\ToolPrefs;
use Dashboard\Support\ForbiddenException;
use Dashboard\Support\ValidationException;
use Dashboard\Tracking\Services;

/** The phone app (phone:write), places, location, and the travel map (location:read, location:write), and automations (automations:read, automations:write). */
final class LocationApi
{
    private ?Facts $facts = null;

    public function __construct(
        private readonly ApiRunner $runner,
        private readonly Services $svc,
    ) {}

    public function register(Router $r): void
    {
        $run = $this->runner;
        $read = static fn (callable $fn): callable => static fn (array $p = []) => $run->run(static fn (int $u) => $fn($u, $p));
        $write = static fn (callable $fn, int $status = 200): callable => static fn (array $p = []) => $run->run(static fn (int $u) => $fn($u, $p), $status, true);
        $confirm = fn (): bool => ($run->body()['confirm'] ?? false) === true;

        // The phone app. One path and one scope, so Cloudflare Access and the token need one entry each.
        $r->get('/api/v1/phone', $read(fn (int $u): array => $this->phone()->lists($u) + ['automations' => (new AutomationRules($this->svc->db, $this->facts()))->onPhone($u)]));
        $r->get('/api/v1/phone/live', $read(function (int $u) use ($run): array {
            // A browser's session is locked while it waits, and pages have their own live connection.
            $key = $run->tokenId() ?? throw new ForbiddenException('Only the phone app waits here.');
            $mark = is_string($_GET['mark'] ?? null) ? substr($_GET['mark'], 0, 64) : '';

            return (new PhoneLive($this->svc->db))->wait($u, $run->principalKind() . ':' . $key, $mark);
        }));
        $r->post('/api/v1/phone/tap', $write(function (int $u) use ($run): array {
            $actor = $run->actor();

            return $this->phone()->tap($u, $run->body(), $actor->kind, $actor->tool);
        }));
        $r->post('/api/v1/phone/location', $write(function (int $u) use ($run): array {
            $added = $this->location()->add($u, $run->body());
            $this->runner()->moved($u, $added['events']);

            return ['stored' => $added['stored'], 'place' => $this->location()->now($u)['people'][0]['place']];
        }));

        // The phone's Yes and No. The person is holding it, so its key needs no other scope.
        $r->post('/api/v1/phone/ask/{id}', $write(function (int $u, array $p) use ($run): array {
            $yes = $run->body()['yes'] ?? null;

            return $this->runner()->answer($u, (int) $p['id'], is_bool($yes) ? $yes : throw ValidationException::withFields(['yes' => 'yes must be true or false.']));
        }));

        $r->post('/api/v1/phone/run', $write(function (int $u) use ($run): array {
            $body = $run->body();
            $uid = $body['client_id'] ?? '';

            return $this->runner()->fromPhone($u, is_int($body['id'] ?? null) ? $body['id'] : 0, is_string($uid) ? $uid : '', ($body['sure'] ?? false) === true);
        }));

        $r->get('/api/v1/location/now', $read(fn (int $u): array => $this->location()->now($u) + ['can_control' => $this->admin($u)]));
        $r->post('/api/v1/location/settings', $write(function (int $u) use ($run): array {
            $body = $run->body();
            foreach (['person_entity', 'car_entity', 'partner_entity'] as $key) {
                if (($body[$key] ?? '') === '') {
                    continue;
                }
                if (!is_string($body[$key]) || preg_match('/^(person|device_tracker)\.[a-z0-9_]{1,200}$/', $body[$key]) !== 1) {
                    throw ValidationException::withFields([$key => 'Pick a person or a device tracker.']);
                }
                if (!$this->admin($u)) {
                    throw new ForbiddenException('Only an admin can read location from Home Assistant.');
                }
            }
            ToolPrefs::save($this->svc->db, $u, 'location', $body);

            return $this->location()->now($u);
        }));
        $r->post('/api/v1/location/forget', $write(fn (int $u): array => $this->location()->forget($u, is_string($run->body()['before'] ?? null) ? $run->body()['before'] : null, $confirm())));
        $r->get('/api/v1/location/entities', $read(fn (int $u): array => $this->admin($u) ? $this->location()->entities() : throw new ForbiddenException('Only an admin can read location from Home Assistant.')));
        $r->get('/api/v1/location/airports', $read(static fn (): array => ['airports' => Airports::search(is_string($_GET['q'] ?? null) ? $_GET['q'] : '')]));
        $r->get('/api/v1/location/cities', $read(static fn (): array => ['cities' => Cities::search(is_string($_GET['q'] ?? null) ? $_GET['q'] : '')]));
        $r->get('/api/v1/location/places', $read(fn (int $u): array => ['places' => $this->location()->places($u)]));
        $r->post('/api/v1/location/places', $write(fn (int $u): array => $this->location()->savePlace($u, null, $run->body()), 201));
        $r->post('/api/v1/location/places/{id}', $write(fn (int $u, array $p): array => $this->location()->savePlace($u, (int) $p['id'], $run->body())));
        $r->post('/api/v1/location/places/{id}/delete', $write(fn (int $u, array $p): array => $this->location()->deletePlace($u, (int) $p['id'], $confirm())));

        $r->get('/api/v1/location/map', $read(function (int $u): array {
            $year = $_GET['year'] ?? '';
            if ($year !== '' && (!is_string($year) || preg_match('/^(19|20)\d\d$/', $year) !== 1)) {
                throw ValidationException::withFields(['year' => 'year must be four digits.']);
            }

            return $this->map()->read($u, $year === '' ? null : (int) $year);
        }));
        $r->post('/api/v1/location/flown', $write(fn (int $u): array => $this->map()->addFlight($u, $run->body()), 201));
        $r->post('/api/v1/location/flown/{id}/delete', $write(fn (int $u, array $p): array => $this->map()->deleteFlight($u, (int) $p['id'], $confirm())));
        $r->get('/api/v1/location/stays', $read(fn (int $u): array => $this->map()->listStays($u, [
            'trip_id' => $_GET['trip_id'] ?? null,
            'chain' => $_GET['chain'] ?? null,
        ])));
        $r->get('/api/v1/location/stays/loyalty', $read(function (int $u): array {
            $year = $_GET['year'] ?? '';
            if ($year !== '' && (!is_string($year) || preg_match('/^(19|20)\d\d$/', $year) !== 1)) {
                throw ValidationException::withFields(['year' => 'year must be four digits.']);
            }

            return $this->map()->loyalty($u, $year === '' ? null : (int) $year);
        }));
        $r->post('/api/v1/location/stays', $write(fn (int $u): array => $this->map()->saveStay($u, null, $run->body()), 201));
        $r->post('/api/v1/location/stays/{id}', $write(fn (int $u, array $p): array => $this->map()->saveStay($u, (int) $p['id'], $run->body())));
        $r->post('/api/v1/location/stays/{id}/delete', $write(fn (int $u, array $p): array => $this->map()->deleteStay($u, (int) $p['id'], $confirm())));

        $rules = fn (): AutomationRules => new AutomationRules($this->svc->db, $this->facts());
        $r->get('/api/v1/automations', $read(static fn (int $u): array => $rules()->list($u)));
        $r->get('/api/v1/automations/runs', $read(static fn (int $u): array => $rules()->runs($u, is_numeric($_GET['limit'] ?? null) ? (int) $_GET['limit'] : 30, is_numeric($_GET['id'] ?? null) ? (int) $_GET['id'] : null)));
        $r->get('/api/v1/automations/options', $read(fn (int $u): array => $rules()->options($u, $this->can(...), is_string($_GET['q'] ?? null) ? trim($_GET['q']) : '', $run->actor()->kind === 'user' ? PHP_INT_MAX : 100)));
        $r->get('/api/v1/automations/asks', $read(static fn (int $u): array => ['asks' => $rules()->asks($u)]));
        $r->get('/api/v1/automations/blocks', $read(static fn (int $u): array => ['blocks' => $rules()->blocks($u)]));
        $r->post('/api/v1/automations', $write(fn (int $u): array => $rules()->save($u, null, $run->body(), $this->can(...)), 201));
        $r->post('/api/v1/automations/test', $write(function (int $u) use ($run, $rules): array {
            $body = $run->body();
            $id = filter_var($body['id'] ?? null, FILTER_VALIDATE_INT);
            $old = $id === false ? null : $rules()->find($u, $id);

            $parts = $rules()->clean($u, $body, $old, $this->can(...));
            $dry = $this->runner()->rehearse($u, $parts);
            if (($body['fire'] ?? false) === true) {
                if (($body['confirm'] ?? false) !== true) {
                    throw ValidationException::withFields(['confirm' => 'Firing the actions needs confirm set to true.']);
                }
                if ($id === false) {
                    throw ValidationException::withFields(['id' => 'Firing needs a saved automation.']);
                }
                $rules()->allowed($u, $id, $this->can(...));
                if ($dry['would_run'] !== true) {
                    $dry['fired'] = false;

                    return $dry;
                }
                $dry['fired'] = true;
                $dry['run'] = $this->runner()->runNow($u, $id, $run->actor()->kind === 'user');
            }

            return $dry;
        }));
        $r->post('/api/v1/automations/blocks', $write(fn (int $u): array => $rules()->saveBlock($u, null, $run->body(), $this->can(...)), 201));
        $r->post('/api/v1/automations/blocks/{id}', $write(fn (int $u, array $p): array => $rules()->saveBlock($u, (int) $p['id'], $run->body(), $this->can(...))));
        $r->post('/api/v1/automations/blocks/{id}/delete', $write(static fn (int $u, array $p): array => $rules()->deleteBlock($u, (int) $p['id'], $confirm())));
        $r->post('/api/v1/automations/runs/{id}/stop', $write(fn (int $u, array $p): array => $this->runner()->stop($u, (int) $p['id'])));
        $r->post('/api/v1/automations/asks/{id}', $write(function (int $u, array $p) use ($run, $rules): array {
            $yes = $run->body()['yes'] ?? null;
            if (!is_bool($yes)) {
                throw ValidationException::withFields(['yes' => 'yes must be true or false.']);
            }
            foreach ($yes ? $rules()->asks($u) : [] as $ask) {
                if ($ask['id'] === (int) $p['id']) {
                    $rules()->allowed($u, (int) $this->svc->db->fetchScalar('SELECT automation_id FROM automation_runs WHERE id = ?', [$ask['run_id']]), $this->can(...));
                }
            }

            return $this->runner()->answer($u, (int) $p['id'], $yes);
        }));
        $r->get('/api/v1/automations/{id}', $read(static fn (int $u, array $p): array => $rules()->get($u, (int) $p['id'])));
        $r->post('/api/v1/automations/{id}', $write(fn (int $u, array $p): array => $rules()->save($u, (int) $p['id'], $run->body(), $this->can(...))));
        $r->post('/api/v1/automations/{id}/delete', $write(static fn (int $u, array $p): array => $rules()->delete($u, (int) $p['id'], $confirm())));
        $r->post('/api/v1/automations/{id}/run', $write(function (int $u, array $p) use ($run, $rules, $confirm): array {
            $rules()->allowed($u, (int) $p['id'], $this->can(...));
            if (!$confirm()) {
                throw ValidationException::withFields(['confirm' => 'Running it by hand needs confirm set to true.']);
            }

            // The person who pressed Run has said yes. An assistant's run still asks them.
            return ['run' => $this->runner()->runNow($u, (int) $p['id'], $run->actor()->kind === 'user')];
        }));
    }

    /** A signed-in browser can do what the person can. A key needs the scope. */
    private function can(string $scope): bool
    {
        $granted = $this->runner->grantedScopes();

        return $granted === null || Scope::allows($granted, $scope);
    }

    private function admin(int $userId): bool
    {
        return $this->facts()->admin($userId);
    }

    private function phone(): PhoneService
    {
        return new PhoneService($this->svc->db, $this->svc->clock, $this->svc->todos, $this->svc->shopping, $this->svc->pages);
    }

    private function location(): LocationService
    {
        return new LocationService($this->svc->db, $this->svc->clock, new HomeStates($this->svc->db));
    }

    private function map(): TravelMap
    {
        return new TravelMap($this->svc->db, $this->svc->clock);
    }

    private function facts(): Facts
    {
        return $this->facts ??= Facts::fromDatabase($this->svc->db, $this->svc->clock);
    }

    private function runner(): AutomationRunner
    {
        return new AutomationRunner($this->svc->db, $this->facts());
    }
}
