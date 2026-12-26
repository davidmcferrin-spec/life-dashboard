<?php

declare(strict_types=1);

namespace Dashboard\Tests\Integration;

use Dashboard\Api\V1\ApiRunner;
use Dashboard\Auth\Auth;
use Dashboard\Support\CapturedResponse;
use Dashboard\Support\Clock;
use Dashboard\Tracking\Services;

final class FitnessHttpTest extends PgsqlTestCase
{
    private int $user;
    private Services $svc;

    protected function setUp(): void
    {
        parent::setUp();
        $this->migrate();
        $this->db->execute(
            'INSERT INTO users (username, email, password_hash) VALUES (?, ?, ?)',
            ['ada', 'ada@x', 'h']
        );
        $this->user = (int) $this->db->lastInsertId();
        $this->svc = new Services(
            $this->db,
            new Clock('America/Chicago', new \DateTimeImmutable('2026-12-08 18:00:00', new \DateTimeZone('UTC')))
        );
    }

    protected function tearDown(): void
    {
        putenv('LIFEDASH_TEST_CAPTURE');
        unset($_SERVER['HTTP_AUTHORIZATION'], $_SERVER['HTTP_X_LIFEDASH_TOOL'], $_SERVER['REQUEST_URI'], $_SERVER['REQUEST_METHOD']);
        parent::tearDown();
    }

    public function testFitnessWritesAreDeniedWithoutFitnessWrite(): void
    {
        $read = $this->svc->tokens->create($this->user, 'reader', ['fitness:read']);
        $denied = $this->call((string) $read['token'], 'POST', '/api/v1/fitness/log', true, function (): array {
            return ['ok' => true];
        });
        self::assertSame(403, $denied->status);

        $star = $this->svc->tokens->create($this->user, 'star', ['*']);
        $blocked = $this->call((string) $star['token'], 'POST', '/api/v1/fitness/profile', true, function (): array {
            return ['ok' => true];
        });
        self::assertSame(403, $blocked->status);

        $write = $this->svc->tokens->create($this->user, 'writer', ['fitness:write']);
        $ok = $this->call((string) $write['token'], 'POST', '/api/v1/fitness/log', true, function (int $userId): array {
            return $this->svc->fitness->logDay($userId, ['date' => '2026-12-08', 'move' => 'yes']);
        });
        self::assertSame(200, $ok->status);
        self::assertSame('yes', $ok->payload['day']['move']);
    }

    /**
     * @param callable(int): array<string, mixed> $fn
     */
    private function call(string $token, string $method, string $path, bool $mutating, callable $fn): CapturedResponse
    {
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $token;
        $_SERVER['HTTP_X_LIFEDASH_TOOL'] = 'fitness_log_day';
        $_SERVER['REQUEST_URI'] = $path;
        $_SERVER['REQUEST_METHOD'] = $method;
        putenv('LIFEDASH_TEST_CAPTURE=1');
        $runner = new ApiRunner(new Auth($this->db), $this->svc->tokens, $this->svc->audit);
        try {
            $runner->run($fn, 200, $mutating);
        } catch (CapturedResponse $response) {
            return $response;
        }
        self::fail('expected a captured response');
    }
}
