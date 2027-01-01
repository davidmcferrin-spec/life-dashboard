<?php

declare(strict_types=1);

namespace Dashboard\Tests\Integration;

use Dashboard\Api\V1\ApiV1;
use Dashboard\Auth\Auth;
use Dashboard\Location\LocationService;
use Dashboard\Router\Router;
use Dashboard\Support\CapturedResponse;
use Dashboard\Support\Clock;
use Dashboard\Tracking\Services;
use DateTimeImmutable;
use DateTimeZone;

final class BotBatchHomeTest extends PgsqlTestCase
{
    private Services $svc;

    private int $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->migrate();
        $this->db->execute(
            'INSERT INTO users (username, email, password_hash, is_admin) VALUES (?, ?, ?, 1)',
            ['ada', 'ada@x', 'h']
        );
        $this->user = (int) $this->db->lastInsertId();
        $this->svc = new Services(
            $this->db,
            new Clock('America/Chicago', new DateTimeImmutable('2026-11-22 18:00:00', new DateTimeZone('UTC')))
        );
    }

    protected function tearDown(): void
    {
        putenv('LIFEDASH_TEST_CAPTURE');
        unset($_SERVER['HTTP_AUTHORIZATION'], $_SERVER['HTTP_X_LIFEDASH_TOOL'], $_SERVER['REQUEST_URI'], $_SERVER['REQUEST_METHOD'], $_GET);
        parent::tearDown();
    }

    public function testTodayBundleHonorsTheCallersScopes(): void
    {
        $this->svc->habits->create($this->user, ['name' => 'Read', 'key' => 'read']);
        $this->svc->todos->agentCreate($this->user, [
            'title' => 'Due soon',
            'due_date' => '2026-11-24',
        ]);
        $this->svc->todos->agentCreate($this->user, [
            'title' => 'Late',
            'due_date' => '2026-11-20',
        ]);
        $location = new LocationService($this->db, $this->svc->clock);
        $location->savePlace($this->user, null, ['name' => 'Home', 'kind' => 'home', 'where' => '40.0, -100.0']);
        $location->add($this->user, ['points' => [[
            'latitude' => 40.0,
            'longitude' => -100.0,
            'accuracy_m' => 10,
            'at' => '2026-11-22T12:00:00-06:00',
        ]]]);

        $metrics = $this->svc->tokens->create($this->user, 'Habits', ['metrics:read'], null, true);
        $only = $this->dispatch('GET', '/api/v1/habits/today-bundle', (string) $metrics['token']);
        self::assertSame(200, $only->status);
        self::assertSame('2026-11-22', $only->payload['today']);
        self::assertNull($only->payload['life']);
        self::assertArrayHasKey('habits', $only->payload);
        self::assertArrayHasKey('context', $only->payload);
        self::assertArrayNotHasKey('todos', $only->payload);
        self::assertArrayNotHasKey('place', $only->payload);

        $wide = $this->svc->tokens->create($this->user, 'Today', ['metrics:read', 'life:read', 'todos:read', 'location:read'], null, true);
        $all = $this->dispatch('GET', '/api/v1/habits/today-bundle', (string) $wide['token']);
        self::assertSame(200, $all->status);
        self::assertIsArray($all->payload['life']);
        self::assertSame(['Due soon'], array_column($all->payload['todos'], 'title'));
        self::assertSame(['Late'], array_column($all->payload['overdue'], 'title'));
        self::assertSame('Home', $all->payload['place']['people'][0]['place']);
        self::assertArrayHasKey('arrived_at', $all->payload['place']['people'][0]);
        self::assertArrayHasKey('tracking_started_at', $all->payload['place']['people'][0]);
    }

    public function testSetHabitRouteSetsTheDayWithoutToggling(): void
    {
        $habit = $this->svc->habits->create($this->user, ['name' => 'Read', 'key' => 'read']);
        $token = $this->svc->tokens->create($this->user, 'Habits', ['metrics:write'], null, true);
        $first = $this->svc->habits->set($this->user, (int) $habit['id'], true, '2026-11-22', 'ai');
        self::assertTrue($first['done']);
        $again = $this->svc->habits->set($this->user, (int) $habit['id'], true, '2026-11-22', 'ai');
        self::assertTrue($again['unchanged']);
        $read = $this->dispatch('GET', '/api/v1/habits/today', (string) $token['token']);
        self::assertSame(200, $read->status);
    }

    /**
     * @return CapturedResponse
     */
    private function dispatch(string $method, string $uri, string $token): CapturedResponse
    {
        $saved = [
            'REQUEST_METHOD' => $_SERVER['REQUEST_METHOD'] ?? null,
            'REQUEST_URI' => $_SERVER['REQUEST_URI'] ?? null,
            'HTTP_AUTHORIZATION' => $_SERVER['HTTP_AUTHORIZATION'] ?? null,
            'HTTP_X_LIFEDASH_TOOL' => $_SERVER['HTTP_X_LIFEDASH_TOOL'] ?? null,
        ];
        $capture = getenv('LIFEDASH_TEST_CAPTURE');
        putenv('LIFEDASH_TEST_CAPTURE=1');
        $_SERVER['REQUEST_METHOD'] = $method;
        $_SERVER['REQUEST_URI'] = $uri;
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $token;
        $_SERVER['HTTP_X_LIFEDASH_TOOL'] = 'today_bundle';
        try {
            $router = new Router();
            (new ApiV1(new Auth($this->db), $this->svc))->register($router);
            $router->dispatch();
            self::fail('The route did not return JSON for ' . $uri);
        } catch (CapturedResponse $response) {
            return $response;
        } finally {
            foreach ($saved as $key => $value) {
                if ($value === null) {
                    unset($_SERVER[$key]);
                } else {
                    $_SERVER[$key] = $value;
                }
            }
            if ($capture === false) {
                putenv('LIFEDASH_TEST_CAPTURE');
            } else {
                putenv('LIFEDASH_TEST_CAPTURE=' . $capture);
            }
        }
    }
}
