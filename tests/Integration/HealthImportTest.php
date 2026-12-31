<?php

declare(strict_types=1);

namespace Dashboard\Tests\Integration;

use Dashboard\Api\V1\ApiRunner;
use Dashboard\Api\V1\PlatformApi;
use Dashboard\Audit\AuditLog;
use Dashboard\Auth\ApiTokenService;
use Dashboard\Auth\Auth;
use Dashboard\Health\HealthImport;
use Dashboard\Health\HealthService;
use Dashboard\Router\Router;
use Dashboard\Support\CapturedResponse;
use Dashboard\Support\Clock;
use Dashboard\Tracking\Services;

final class HealthImportTest extends PgsqlTestCase
{
    private int $admin;
    private int $member;

    protected function setUp(): void
    {
        parent::setUp();
        $this->migrate();
        $this->db->execute(
            'INSERT INTO users (username, email, password_hash, is_admin) VALUES (?, ?, ?, 1)',
            ['ada', 'ada@x', 'h']
        );
        $this->admin = (int) $this->db->lastInsertId();
        $this->db->execute(
            'INSERT INTO users (username, email, password_hash, is_admin) VALUES (?, ?, ?, 0)',
            ['bev', 'bev@x', 'h']
        );
        $this->member = (int) $this->db->lastInsertId();
    }

    public function testHealthConnectAndManualPointsBeatSamsungOnTheSameDay(): void
    {
        $clock = new Clock('America/Chicago', new \DateTimeImmutable('2026-12-08 18:00:00', new \DateTimeZone('UTC')));
        $health = new HealthService($this->db, $clock);
        $health->store($this->admin, [[
            'metric' => 'steps',
            'day' => '2024-05-01',
            'value' => 9000,
            'unit' => 'count',
            'authority' => 'health_connect',
            'dedupe_key' => 'hc:health_connect:steps:2024-05-01',
            'provenance' => ['source' => 'health_connect'],
        ]], []);
        $health->store($this->admin, [[
            'metric' => 'body',
            'day' => '2024-05-02',
            'value' => 180,
            'unit' => 'lb',
            'authority' => 'manual',
            'dedupe_key' => 'manual:body:2024-05-02',
            'provenance' => ['source' => 'life-dashboard'],
        ]], []);

        $import = new HealthImport($this->db, $clock, $health);
        $result = $import->import($this->admin, [
            'source' => 'samsung_health_export',
            'authority' => 'samsung',
            'points' => [
                ['metric' => 'steps', 'day' => '2024-05-01', 'value' => 1000, 'unit' => 'count', 'external_id' => 'steps:2024-05-01'],
                ['metric' => 'body', 'day' => '2024-05-02', 'value' => 200, 'unit' => 'lb', 'external_id' => 'body:2024-05-02'],
                ['metric' => 'steps', 'day' => '2024-05-03', 'value' => 4000, 'unit' => 'count', 'external_id' => 'steps:2024-05-03'],
            ],
        ]);

        self::assertSame(1, $result['metrics']['steps']['skipped_hc_or_manual']);
        self::assertSame(1, $result['metrics']['steps']['inserted']);
        self::assertSame(1, $result['metrics']['body']['skipped_hc_or_manual']);
        self::assertSame(9000.0, (float) $this->db->fetchScalar(
            'SELECT value FROM health_points WHERE user_id = ? AND dedupe_key = ?',
            [$this->admin, 'hc:health_connect:steps:2024-05-01']
        ));
        self::assertSame(180.0, (float) $this->db->fetchScalar(
            'SELECT value FROM health_points WHERE user_id = ? AND dedupe_key = ?',
            [$this->admin, 'manual:body:2024-05-02']
        ));
        self::assertNull($this->db->fetchScalar(
            'SELECT value FROM health_points WHERE user_id = ? AND dedupe_key = ?',
            [$this->admin, 'samsung_health_export:steps:steps:2024-05-01']
        ));
    }

    public function testARerunInsertsNothingNewAndUpdatesOnlyWhenTheValueChanged(): void
    {
        $clock = new Clock('America/Chicago', new \DateTimeImmutable('2026-12-08 18:00:00', new \DateTimeZone('UTC')));
        $import = new HealthImport($this->db, $clock);
        $body = [
            'source' => 'samsung_health_export',
            'authority' => 'samsung',
            'points' => [
                ['metric' => 'steps', 'day' => '2024-05-01', 'value' => 8000, 'unit' => 'count', 'external_id' => 'steps:2024-05-01'],
            ],
        ];
        $first = $import->import($this->admin, $body);
        self::assertSame(1, $first['metrics']['steps']['inserted']);
        $second = $import->import($this->admin, $body);
        self::assertSame(0, $second['metrics']['steps']['inserted']);
        self::assertSame(1, $second['metrics']['steps']['skipped_duplicate']);
        $body['points'][0]['value'] = 8100;
        $third = $import->import($this->admin, $body);
        self::assertSame(1, $third['metrics']['steps']['updated']);
        self::assertSame(8100.0, (float) $this->db->fetchScalar(
            'SELECT value FROM health_points WHERE user_id = ? AND metric = ? AND day = ? AND authority = ?',
            [$this->admin, 'steps', '2024-05-01', 'samsung']
        ));
        self::assertSame(1, (int) $this->db->fetchScalar(
            'SELECT COUNT(*) FROM health_points WHERE user_id = ? AND metric = ? AND day = ?',
            [$this->admin, 'steps', '2024-05-01']
        ));
    }

    public function testDryRunWritesNothing(): void
    {
        $clock = new Clock('America/Chicago', new \DateTimeImmutable('2026-12-08 18:00:00', new \DateTimeZone('UTC')));
        $import = new HealthImport($this->db, $clock);
        $result = $import->import($this->admin, [
            'source' => 'samsung_health_export',
            'authority' => 'samsung',
            'dry_run' => true,
            'points' => [
                ['metric' => 'steps', 'day' => '2024-05-01', 'value' => 8000, 'unit' => 'count', 'external_id' => 'steps:2024-05-01'],
            ],
        ]);
        self::assertTrue($result['dry_run']);
        self::assertSame(1, $result['metrics']['steps']['inserted']);
        self::assertSame(0, (int) $this->db->fetchScalar('SELECT COUNT(*) FROM health_points WHERE user_id = ?', [$this->admin]));
        self::assertSame(0, (int) $this->db->fetchScalar('SELECT COUNT(*) FROM health_daily WHERE user_id = ?', [$this->admin]));
    }

    public function testNonAdminAndHealthReadAreRefused(): void
    {
        $tokens = new ApiTokenService($this->db);
        $memberToken = $tokens->create($this->member, 'member', ['health:write'], null, false);
        $readToken = $tokens->create($this->admin, 'reader', ['health:read'], null, true);

        $this->assertImportStatus($memberToken['token'], 403);
        $this->assertImportStatus($readToken['token'], 403);
    }

    private function assertImportStatus(string $token, int $status): void
    {
        $services = Services::fromDatabase($this->db);
        $runner = new ApiRunner(new Auth($this->db), new ApiTokenService($this->db), new AuditLog($this->db));
        $api = new PlatformApi($runner, $services);
        $router = new Router();
        $api->register($router);
        $saved = [
            'REQUEST_METHOD' => $_SERVER['REQUEST_METHOD'] ?? null,
            'REQUEST_URI' => $_SERVER['REQUEST_URI'] ?? null,
            'HTTP_AUTHORIZATION' => $_SERVER['HTTP_AUTHORIZATION'] ?? null,
        ];
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['REQUEST_URI'] = '/api/v1/health/import';
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $token;
        $capture = getenv('LIFEDASH_TEST_CAPTURE');
        putenv('LIFEDASH_TEST_CAPTURE=1');
        try {
            $router->dispatch();
            self::fail('The import route accepted a refused caller.');
        } catch (CapturedResponse $response) {
            self::assertSame($status, $response->status);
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
