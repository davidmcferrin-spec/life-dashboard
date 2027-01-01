<?php

declare(strict_types=1);

namespace Dashboard\Tests\Unit;

use Dashboard\Api\V1\ApiRunner;
use Dashboard\Api\V1\Scope;
use Dashboard\Audit\AgentPresence;
use Dashboard\Audit\AuditLog;
use Dashboard\Config;
use Dashboard\DB\Database;
use Dashboard\Router\Router;
use Dashboard\Support\ApiFault;
use Dashboard\Support\CapturedResponse;
use Dashboard\Support\ValidationException;
use Dashboard\WakeHub\WakeHubActions;
use Dashboard\WakeHub\WakeHubClient;
use Dashboard\WakeHub\WakeHubException;
use Dashboard\WakeHub\WakeHubService;
use Dashboard\WakeHub\WakeHubSettings;
use Dashboard\WakeHub\WakeHubTarget;
use Dashboard\WakeHub\WakeHubVolume;
use PHPUnit\Framework\TestCase;

final class WakeHubTest extends TestCase
{
    protected function tearDown(): void
    {
        Config::overlay('APP_SECRET', null);
    }

    public function testBaseUrlKeepsThePortItWasGiven(): void
    {
        self::assertSame('http://hub.lan:9000', WakeHubSettings::baseUrl('http://hub.lan:9000/'));
        self::assertSame('https://hub.lan', WakeHubSettings::baseUrl('https://hub.lan'));
        self::assertSame('http://192.168.1.20:8766', WakeHubSettings::baseUrl('http://192.168.1.20:8766'));
        foreach ([
            '' => 'base_url',
            'hub.lan:8765' => 'base_url',
            'http://user:secret@hub.lan:9000' => 'base_url',
            'http://hub.lan:9000/api' => 'base_url',
            'ftp://hub.lan' => 'base_url',
        ] as $raw => $field) {
            try {
                WakeHubSettings::baseUrl($raw);
                self::fail('expected a rejection for ' . $raw);
            } catch (ValidationException $e) {
                self::assertArrayHasKey($field, $e->fields());
            }
        }
    }

    public function testTokenStaysEncryptedAndMasked(): void
    {
        Config::overlay('APP_SECRET', 'unit-test-app-secret-value');
        $db = new WakePrefMemory();
        $settings = new WakeHubSettings($db);
        $token = 'wake-token-not-in-the-clear-99';
        $view = $settings->save(1, [
            'base_url' => 'http://hub.lan:9000',
            'token'    => $token,
        ]);
        self::assertTrue($view['configured']);
        self::assertSame('r-99', $view['token_hint']);
        self::assertSame('http://hub.lan:9000', $view['base_url']);
        self::assertStringNotContainsString($token, (string) json_encode($view));
        self::assertStringNotContainsString($token, (string) json_encode($db->rows));
        $kept = $settings->save(1, ['base_url' => 'http://hub.lan:9001', 'token' => '']);
        self::assertSame('http://hub.lan:9001', $kept['base_url']);
        self::assertSame($token, $settings->credentials(1)['token']);
        self::assertNull($settings->credentials(9));
    }

    public function testClientMapsHubErrorsWithoutTheToken(): void
    {
        $token = 'sekret-token-value';
        $calls = [];
        $client = new WakeHubClient('http://hub.lan:9000', $token,  function (string $method, string $url, ?string $body, array $headers, int $timeout) use (&$calls, $token): array {
            $calls[] = [$method, $url, $body, $headers, $timeout];
            return [
                'status' => 400,
                'body'   => '{"error":{"code":"invalid","message":"bad ' . $token . '"}}',
            ];
        });
        try {
            $client->list('/api/v1/devices');
            self::fail('expected a hub error');
        } catch (WakeHubException $e) {
            self::assertSame(400, $e->status);
            self::assertSame(400, $e->extra['hub_status']);
            self::assertStringStartsWith('bad ', $e->getMessage());
            self::assertStringNotContainsString($token, $e->getMessage());
            self::assertStringContainsString('[redacted]', $e->getMessage());
        }
        self::assertSame('Bearer ' . $token, $calls[0][3]['Authorization']);
        self::assertStringNotContainsString($token, $calls[0][1]);

        $denied = new WakeHubClient('http://hub.lan:9000', $token,  static fn (): array => [
            'status' => 401,
            'body'   => '{"error":{"code":"unauthorized","message":"Bearer token required"}}',
        ]);
        try {
            $denied->list('/api/v1/devices');
            self::fail('expected a token rejection');
        } catch (WakeHubException $e) {
            self::assertSame(502, $e->status);
            self::assertSame('wakehub_unauthorized', $e->codeName);
            self::assertSame(401, $e->extra['hub_status']);
            self::assertSame('Bearer token required', $e->getMessage());
            self::assertStringNotContainsString($token, $e->getMessage());
        }

        $down = new WakeHubClient('http://hub.lan:9000', $token,  static function (): never {
            throw new \RuntimeException('HTTP request failed: GET http://hub.lan:9000/api/v1/devices');
        }, ['attempts' => 1, 'backoff_ms' => 0, 'budget_ms' => 1000]);
        try {
            $down->wake(\Dashboard\WakeHub\WakeHubTarget::parse(4));
            self::fail('expected an unreachable hub');
        } catch (WakeHubException $e) {
            self::assertSame('wakehub_unreachable', $e->codeName);
            self::assertSame(502, $e->status);
            self::assertStringContainsString('http://hub.lan:9000', $e->getMessage());
            self::assertStringNotContainsString($token, $e->getMessage());
        }
    }

    public function testDestructivePowerIsRefusedBeforeTheHubIsCalled(): void
    {
        Config::overlay('APP_SECRET', 'unit-test-app-secret-value');
        $db = new WakePrefMemory();
        $settings = new WakeHubSettings($db);
        $settings->save(1, ['base_url' => 'http://hub.lan:9000', 'token' => 'wake-token-not-in-the-clear-99']);
        $calls = 0;
        $hub = new WakeHubService($db, new AuditLog($db), $settings, function () use (&$calls): array {
            $calls++;
            return ['status' => 200, 'body' => '{"ok":true}'];
        });
        try {
            $hub->power(1, 7, 'off', false, 'auto', 'ai', 'wake_hub_power_action', [
                'token_id'   => 4,
                'token_name' => 'Ada',
                'verb'       => 'write',
            ]);
            self::fail('off without confirm must be refused');
        } catch (WakeHubException $e) {
            self::assertSame('confirmation_required', $e->codeName);
            self::assertSame(409, $e->status);
            self::assertSame('device:7', $e->extra['device_id']);
        }
        self::assertSame(0, $calls);
        self::assertSame('wakehub.off', $db->audits[0]['action']);
        $detail = json_decode($db->audits[0]['detail'], true);
        self::assertSame('device:7', $detail['device_id']);
        self::assertSame('off', $detail['action']);
        self::assertSame('Ada', $detail['token_name']);
        self::assertFalse($detail['ok']);
        self::assertStringNotContainsString('wake-token-not-in-the-clear-99', $db->audits[0]['detail']);

        foreach (['cycle', 'reboot', 'shutdown'] as $action) {
            try {
                $hub->power(1, 7, $action, false, 'pdu', 'ai', 'wake_hub_power_action', []);
                self::fail($action . ' without confirm must be refused');
            } catch (WakeHubException $e) {
                self::assertSame('confirmation_required', $e->codeName);
            }
        }
        self::assertSame(0, $calls);
        self::assertTrue(WakeHubActions::destructive('off'));
        self::assertFalse(WakeHubActions::destructive('on'));

        try {
            $hub->devices(2);
            self::fail('another user is not configured');
        } catch (WakeHubException $e) {
            self::assertSame('wakehub_unconfigured', $e->codeName);
        }
    }

    public function testInventoryCoversEveryCollectionAndKeepsNumericDeviceIds(): void
    {
        Config::overlay('APP_SECRET', 'unit-test-app-secret-value');
        $db = new WakePrefMemory();
        $settings = new WakeHubSettings($db);
        $settings->save(1, ['base_url' => 'http://hub.lan:9000', 'token' => 'wake-token-not-in-the-clear-99']);
        $calls = [];
        $hub = new WakeHubService($db, new AuditLog($db), $settings, function (string $method, string $url, ?string $body, array $headers, int $timeout) use (&$calls): array {
            $calls[] = [$method, parse_url($url, PHP_URL_PATH), $timeout];
            $path = (string) parse_url($url, PHP_URL_PATH);
            $lists = [
                '/api/v1/devices' => [['id' => 2, 'name' => 'Home Desktop', 'host' => '10.0.0.4', 'enabled' => true, 'methods' => [['kind' => 'wol']]], ['id' => 3, 'name' => 'UNRAID', 'host' => '10.0.0.8', 'enabled' => true]],
                '/api/v1/amt' => [['id' => 4, 'name' => 'Dev Workstation', 'host' => '192.168.0.243']],
                '/api/v1/plugs' => [],
                '/api/v1/jetkvm' => [],
                '/api/v1/ups' => [],
                '/api/v1/rokus' => [['id' => 6, 'name' => 'Bedroom TV', 'host' => '192.168.0.50'], ['id' => 7, 'name' => 'Office TV', 'host' => '192.168.0.51']],
                '/api/v1/samsung' => [['id' => 2, 'name' => 'Living room', 'host' => '192.168.0.60']],
                '/api/v1/android-tvs' => [['id' => 3, 'name' => 'Den', 'host' => '192.168.0.61']],
                '/api/v1/pdus' => [['id' => 1, 'name' => 'PDU 192.168.0.8', 'host' => '192.168.0.8', 'outlets' => [['number' => 1, 'name' => 'Tower']]]],
            ];
            if ($path === '/api/v1/amt/4/power' && $method === 'GET') {
                return ['status' => 200, 'body' => '{"power_state":"on","name":"Dev Workstation"}'];
            }
            if ($path === '/api/v1/devices/2/status') {
                return ['status' => 200, 'body' => '{"device_id":2,"reachable":false,"elapsed_s":30}'];
            }
            if ($path === '/api/v1/devices/2/power') {
                return ['status' => 200, 'body' => '{"sent":true,"reachable":false,"elapsed_s":30.5,"name":"Home Desktop"}'];
            }
            if ($path === '/api/v1/rokus/6/power') {
                return ['status' => 200, 'body' => '{"roku_id":6,"action":"on","ok":true,"name":"Bedroom TV"}'];
            }
            if (isset($lists[$path])) {
                return ['status' => 200, 'body' => json_encode($lists[$path], JSON_THROW_ON_ERROR)];
            }

            return ['status' => 404, 'body' => '{"error":{"code":"not_found","message":"device 9 was not found"}}'];
        });
        $ids = array_column($hub->devices(1)['devices'], 'id');
        self::assertContains('device:2', $ids);
        self::assertContains('device:3', $ids);
        self::assertContains('amt:4', $ids);
        self::assertContains('pdu:1', $ids);
        self::assertContains('pdu:1:1', $ids);
        self::assertContains('roku:6', $ids);
        self::assertContains('roku:7', $ids);
        self::assertContains('samsung:2', $ids);
        self::assertContains('android_tv:3', $ids);

        $missing = new WakeHubClient('http://hub.lan:9000', 'wake-token-not-in-the-clear-99',  static fn (): array => [
            'status' => 404,
            'body'   => '{"error":{"code":"not_found","message":"device 9 was not found"}}',
        ]);
        try {
            $missing->statusOf(WakeHubTarget::parse(9));
            self::fail('expected the hub message');
        } catch (WakeHubException $e) {
            self::assertSame(404, $e->status);
            self::assertSame('not_found', $e->codeName);
            self::assertSame('device 9 was not found', $e->getMessage());
        }

        $status = $hub->status(1, 'amt:4');
        self::assertSame('amt:4', $status['device_id']);
        self::assertSame('amt', $status['type']);
        $numeric = $hub->status(1, 2);
        self::assertSame('device:2', $numeric['device_id']);
        self::assertFalse($numeric['reachable']);
        self::assertSame(30, $numeric['elapsed_s']);

        $powered = $hub->power(1, 2, 'on', false, 'wol', 'ai', 'wake_hub_power_action', []);
        self::assertTrue($powered['sent']);
        self::assertFalse($powered['reachable']);
        self::assertSame(30.5, $powered['elapsed_s']);
        $wakeTimeout = 0;
        foreach ($calls as $call) {
            if ($call[1] === '/api/v1/devices/2/power') {
                $wakeTimeout = $call[2];
            }
        }
        self::assertGreaterThan(300, $wakeTimeout);

        $roku = $hub->power(1, 'roku:6', 'on', false, 'auto', 'ai', 'wake_hub_power_action', []);
        self::assertSame('roku:6', $roku['device_id']);
        try {
            $hub->power(1, 'roku:6', 'reboot', true, 'auto', 'ai', 'wake_hub_power_action', []);
            self::fail('a roku cannot reboot');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('action', $e->fields());
        }

        $late = new WakeHubClient('http://hub.lan:9000', 'wake-token-not-in-the-clear-99',  static fn (): array => [
            'status' => 0,
            'sent'   => true,
            'body'   => '',
        ]);
        try {
            $late->wake(WakeHubTarget::parse(2));
            self::fail('expected a timeout after the packet was sent');
        } catch (WakeHubException $e) {
            self::assertSame('wakehub_timeout', $e->codeName);
            self::assertSame(504, $e->status);
            self::assertStringContainsString('may already have been sent', $e->getMessage());
            self::assertStringNotContainsString('unreachable', $e->getMessage());
            self::assertArrayHasKey('sent', $e->extra);
            self::assertArrayHasKey('reachable', $e->extra);
            self::assertArrayHasKey('elapsed_s', $e->extra);
        }
    }

    public function testWakeSendsAnEmptyObject(): void
    {
        $body = null;
        $client = new WakeHubClient('http://hub.lan:9000', 'wake-token-not-in-the-clear-99', function (string $method, string $url, ?string $sent) use (&$body): array {
            $body = $sent;
            return ['status' => 200, 'body' => '{"sent":true,"reachable":false,"elapsed_s":1,"name":"Home Desktop"}'];
        });
        $result = $client->wake(WakeHubTarget::parse('device:4'));
        self::assertSame('{}', $body);
        self::assertTrue($result['sent']);
        self::assertFalse($result['reachable']);
        self::assertSame(1, $result['elapsed_s']);
    }

    public function testRouterAcceptsCompositeTargets(): void
    {
        $saved = [
            'REQUEST_METHOD' => $_SERVER['REQUEST_METHOD'] ?? null,
            'REQUEST_URI' => $_SERVER['REQUEST_URI'] ?? null,
        ];
        $cases = [
            ['GET', '/api/v1/wakehub/devices/amt:2/status', 'amt:2'],
            ['GET', '/api/v1/wakehub/devices/amt%3A2/status', 'amt%3A2'],
            ['POST', '/api/v1/wakehub/devices/pdu:1:3/power', 'pdu:1:3'],
            ['POST', '/api/v1/wakehub/devices/device:4/wake', 'device:4'],
            ['GET', '/api/v1/wakehub/devices/2/status', '2'],
            ['GET', '/api/v1/wakehub/devices/plug:2/power-log', 'plug:2'],
        ];
        try {
            foreach ($cases as [$method, $uri, $id]) {
                $_SERVER['REQUEST_METHOD'] = $method;
                $_SERVER['REQUEST_URI'] = $uri;
                $seen = null;
                $router = new Router();
                $router->get('/api/v1/wakehub/devices/{id}/status', function (array $params) use (&$seen): void {
                    $seen = $params['id'];
                });
                $router->get('/api/v1/wakehub/devices/{id}/power-log', function (array $params) use (&$seen): void {
                    $seen = $params['id'];
                });
                $router->post('/api/v1/wakehub/devices/{id}/power', function (array $params) use (&$seen): void {
                    $seen = $params['id'];
                });
                $router->post('/api/v1/wakehub/devices/{id}/wake', function (array $params) use (&$seen): void {
                    $seen = $params['id'];
                });
                $router->dispatch();
                self::assertSame($id, $seen, $uri);
            }
        } finally {
            foreach ($saved as $key => $value) {
                if ($value === null) {
                    unset($_SERVER[$key]);
                } else {
                    $_SERVER[$key] = $value;
                }
            }
        }
    }

    public function testApiFailuresAreJson(): void
    {
        $saved = $_SERVER['REQUEST_URI'] ?? null;
        $_SERVER['REQUEST_URI'] = '/api/v1/wakehub/devices/amt:2/status';
        $capture = getenv('LIFEDASH_TEST_CAPTURE');
        putenv('LIFEDASH_TEST_CAPTURE=1');
        try {
            self::assertTrue(ApiFault::isApi());
            ApiFault::json(500, 'Server error.');
            self::fail('expected a JSON error');
        } catch (CapturedResponse $response) {
            self::assertSame(500, $response->status);
            self::assertSame(['error' => 'Server error.'], $response->payload);
        } finally {
            if ($saved === null) {
                unset($_SERVER['REQUEST_URI']);
            } else {
                $_SERVER['REQUEST_URI'] = $saved;
            }
            if ($capture === false) {
                putenv('LIFEDASH_TEST_CAPTURE');
            } else {
                putenv('LIFEDASH_TEST_CAPTURE=' . $capture);
            }
        }
    }

    public function testScopesAndAuditPath(): void
    {
        self::assertContains('wakehub', Scope::AREAS);
        self::assertSame('wakehub:read', Scope::forPath('/api/v1/wakehub/devices', false));
        self::assertSame('wakehub:write', Scope::forPath('/api/v1/wakehub/devices/3/power', true));
        self::assertTrue(Scope::allows(['wakehub:write'], 'wakehub:read'));
        self::assertFalse(Scope::allows(['pages:write'], 'wakehub:read'));
        self::assertSame(['wake_hub'], Scope::auditEntityAllow(['wakehub:read'], 'wake_hub'));
        self::assertSame('wake_hub', ApiRunner::entityFromPath('/api/v1/wakehub/devices/3/wake'));
        self::assertSame(3, ApiRunner::entityIdFromPath('/api/v1/wakehub/devices/3/wake'));
        $row = AgentPresence::describe([
            'id' => 1,
            'actor' => 'ai',
            'tool' => 'wake_hub_wake',
            'action' => 'wakehub.wake',
            'resource' => 'wakehub:3',
            'detail' => ['token_name' => 'Ada'],
            'created_at' => '2026-11-27 04:00:00',
        ]);
        self::assertNotNull($row);
        self::assertSame('Wake Hub', $row['area']);
        self::assertSame('wakehub:read', Scope::forPath('/api/v1/wakehub/devices/plug:2/power-log', false));
        self::assertSame(['metrics:read', 'wakehub:read'], Scope::forPath('/api/v1/wakehub/devices/1/metrics', false));
        self::assertSame('wakehub:read', Scope::forPath('/api/v1/wakehub/devices/roku:6/apps', false));
        self::assertSame('wakehub:write', Scope::forPath('/api/v1/wakehub/devices/roku:6/key', true));
    }

    public function testPlugPowerLogReadsTheHubSeries(): void
    {
        $token = 'wake-token-not-in-the-clear-99';
        $calls = [];
        $body = json_encode([
            'source_kind' => 'plug',
            'source_id' => 2,
            'timezone' => 'UTC',
            'since' => '2026-11-29T00:00:00Z',
            'until' => '2026-11-30T00:00:00Z',
            'minutes' => 5,
            'days' => 90,
            'hours' => 3,
            'points' => [['at' => '2026-11-29T00:00:00+00:00', 'mean_w' => 12.5, 'high_w' => 18]],
            'rollups' => [['at' => '2020-01-01T00:00:00+00:00', 'mean_w' => 40, 'high_w' => 40, 'hours' => 3]],
            'points_total' => 1,
            'rollups_total' => 1,
            'has_more' => false,
        ], JSON_THROW_ON_ERROR);
        $client = new WakeHubClient('http://hub.lan:9000', $token, function (string $method, string $url) use (&$calls, $body): array {
            $calls[] = [$method, $url];
            $path = (string) parse_url($url, PHP_URL_PATH);
            if ($path === '/api/v1/plugs/2/status') {
                return ['status' => 200, 'body' => '{"on":true,"power_w":12.5,"firmware":"1.2.3","firmware_id":"build-1","firmware_status":"reported","name":"Lamp"}'];
            }
            if ($path === '/api/v1/plugs/2/power-log') {
                return ['status' => 200, 'body' => $body];
            }

            return ['status' => 404, 'body' => '{"error":{"message":"missing"}}'];
        });
        $status = $client->statusOf(WakeHubTarget::parse('plug:2'));
        self::assertSame(12.5, $status['power_w']);
        self::assertSame('reported', $status['firmware_status']);
        $log = $client->powerLog(2, [
            'since' => '2026-11-29T00:00:00Z',
            'until' => '2026-11-30T00:00:00Z',
            'limit' => 500,
            'offset' => 0,
            'newest' => true,
        ]);
        self::assertSame(12.5, $log['points'][0]['mean_w']);
        self::assertSame(3, $log['rollups'][0]['hours']);
        self::assertFalse($log['has_more']);
        self::assertSame(1, $log['points_total']);
        self::assertSame(1, $log['rollups_total']);
        $query = (string) parse_url($calls[1][1], PHP_URL_QUERY);
        self::assertStringContainsString('since=2026-11-29T00%3A00%3A00Z', $query);
        self::assertStringContainsString('until=2026-11-30T00%3A00%3A00Z', $query);
        self::assertStringContainsString('limit=500', $query);
        self::assertStringContainsString('offset=0', $query);
        self::assertStringContainsString('newest=true', $query);
        self::assertStringNotContainsString('newest=1', $query);
        self::assertStringNotContainsString($token, $query);

        Config::overlay('APP_SECRET', 'unit-test-app-secret-value');
        $db = new WakePrefMemory();
        $settings = new WakeHubSettings($db);
        $settings->save(1, ['base_url' => 'http://hub.lan:9000', 'token' => $token]);
        $hub = new WakeHubService($db, new AuditLog($db), $settings, function (string $method, string $url) use ($body): array {
            $path = (string) parse_url($url, PHP_URL_PATH);
            if ($path === '/api/v1/plugs') {
                return ['status' => 200, 'body' => json_encode([[
                    'id' => 2,
                    'name' => 'Lamp',
                    'host' => '10.0.0.20',
                    'kind' => 'shelly',
                    'firmware' => '1.2.3',
                    'firmware_id' => 'build-1',
                    'firmware_status' => 'reported',
                    'power_w' => 12.5,
                    'power_w_at' => '2026-11-30T03:00:00Z',
                    'username' => 'secret-user',
                    'power_log' => ['points' => [['mean_w' => 1]]],
                ]], JSON_THROW_ON_ERROR)];
            }
            if (str_starts_with($path, '/api/v1/plugs/2/power-log')) {
                return ['status' => 200, 'body' => $body];
            }

            return ['status' => 200, 'body' => '[]'];
        });
        $plug = null;
        foreach ($hub->devices(1)['devices'] as $row) {
            if ($row['id'] === 'plug:2') {
                $plug = $row;
            }
        }
        self::assertIsArray($plug);
        self::assertSame('shelly', $plug['plug_kind']);
        self::assertSame('1.2.3', $plug['firmware']);
        self::assertSame(12.5, $plug['power_w']);
        self::assertSame('2026-11-30T03:00:00Z', $plug['power_w_at']);
        self::assertArrayNotHasKey('power_log', $plug);
        self::assertArrayNotHasKey('username', $plug);
        $page = $hub->powerLog(1, 'plug:2', [
            'since' => '2026-11-29T18:00:00-06:00',
            'until' => '2026-11-30T00:00:00Z',
            'limit' => '500',
            'offset' => '0',
            'newest' => 'true',
        ]);
        self::assertSame('plug:2', $page['device_id']);
        self::assertSame(2, $page['hub_id']);
        self::assertSame('UTC', $page['timezone']);
        self::assertSame(40, $page['rollups'][0]['high_w']);
        self::assertArrayNotHasKey(0, $db->audits);

        try {
            $hub->powerLog(1, 'device:2', []);
            self::fail('a computer has no plug power log');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('device_id', $e->fields());
        }
        try {
            $hub->powerLog(1, 'plug:2', ['limit' => 30001]);
            self::fail('limit stops at 30000');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('limit', $e->fields());
        }
        try {
            $hub->powerLog(1, 'plug:2', ['since' => 'tomorrow']);
            self::fail('since must be a timestamp');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('since', $e->fields());
        }
    }

    public function testPowerLogQueryIsOnTheRequestLine(): void
    {
        $script = <<<'PHP'
$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
fwrite(STDOUT, stream_socket_get_name($server, false) . "\n");
fflush(STDOUT);
$conn = stream_socket_accept($server, 5);
$raw = '';
$deadline = microtime(true) + 3;
while (microtime(true) < $deadline && !str_contains($raw, "\r\n\r\n")) {
    $chunk = fread($conn, 8192);
    if ($chunk === false || $chunk === '') {
        break;
    }
    $raw .= $chunk;
}
fwrite(STDOUT, "REQUEST\n" . $raw);
fflush(STDOUT);
$body = '{"timezone":"UTC","points":[],"rollups":[]}';
fwrite($conn, "HTTP/1.1 200 OK\r\nContent-Length: " . strlen($body) . "\r\nConnection: close\r\n\r\n" . $body);
fclose($conn);
PHP;
        $proc = proc_open([PHP_BINARY, '-r', $script], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($proc);
        $name = trim((string) fgets($pipes[1]));
        $client = new WakeHubClient('http://' . $name, 'wake-token-not-in-the-clear-99');
        $client->powerLog(2, [
            'since' => '2026-11-29T00:00:00Z',
            'until' => '2026-11-30T00:00:00Z',
            'limit' => 50,
            'offset' => 4,
            'newest' => true,
        ]);
        $rest = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        proc_close($proc);
        self::assertSame('', trim($error));
        self::assertStringContainsString('GET /api/v1/plugs/2/power-log?since=2026-11-29T00%3A00%3A00Z', $rest);
        self::assertStringContainsString('offset=4', $rest);
        self::assertStringContainsString('newest=true', $rest);
        self::assertStringNotContainsString('newest=1', $rest);
        $line = strstr($rest, 'GET ', false);
        self::assertIsString($line);
        self::assertStringNotContainsString('wake-token-not-in-the-clear-99', strtok($line, "\r"));
    }

    public function testSalvosListAndRunUseTheHubContract(): void
    {
        Config::overlay('APP_SECRET', 'unit-test-app-secret-value');
        $db = new WakePrefMemory();
        $settings = new WakeHubSettings($db);
        $settings->save(1, ['base_url' => 'http://hub.lan:9000', 'token' => 'wake-token-not-in-the-clear-99']);
        $calls = [];
        $hub = new WakeHubService($db, new AuditLog($db), $settings, function (string $method, string $url, ?string $body, array $headers, int $timeout) use (&$calls): array {
            $calls[] = [$method, $url, $body, $timeout];
            $path = (string) parse_url($url, PHP_URL_PATH);
            if ($method === 'GET' && $path === '/api/v1/salvos') {
                return ['status' => 200, 'body' => json_encode([
                    [
                        'id' => 1,
                        'name' => 'Evening',
                        'slug' => 'evening',
                        'on_error' => 'stop',
                        'steps' => [
                            ['target_kind' => 'plug', 'target_id' => 2, 'action' => 'off', 'delay_seconds' => 0, 'method' => 'auto'],
                            ['target_kind' => 'device', 'target_id' => 4, 'action' => 'wake', 'delay_seconds' => 0, 'method' => 'auto'],
                        ],
                    ],
                    ['id' => 2, 'name' => 'Broken', 'slug' => '../nope', 'steps' => []],
                ], JSON_THROW_ON_ERROR)];
            }
            if ($method === 'POST' && $path === '/api/v1/salvos/morning/run') {
                return ['status' => 400, 'body' => '{"error":{"code":"invalid","message":"step failed"}}'];
            }
            if ($method === 'POST' && $path === '/api/v1/salvos/evening/run') {
                return ['status' => 200, 'body' => json_encode([
                    'salvo_id' => 1,
                    'name' => 'Evening',
                    'slug' => 'evening',
                    'dry_run' => false,
                    'on_error' => 'stop',
                    'stopped' => false,
                    'results' => [
                        ['action' => 'off', 'kind' => 'plug', 'id' => 2, 'name' => 'Lamp', 'ok' => false, 'detail' => 'plug refused'],
                    ],
                    'steps' => [],
                ], JSON_THROW_ON_ERROR)];
            }

            return ['status' => 404, 'body' => '{"error":{"code":"not_found","message":"no salvos"}}'];
        });

        $listed = $hub->salvos(1);
        self::assertSame('http://hub.lan:9000', $listed['hub_url']);
        self::assertCount(1, $listed['salvos']);
        self::assertSame('evening', $listed['salvos'][0]['slug']);
        self::assertSame('Evening', $listed['salvos'][0]['name']);
        self::assertSame('off', $listed['salvos'][0]['steps'][0]['action']);
        self::assertSame(2, $listed['salvos'][0]['steps'][0]['target_id']);
        self::assertSame('wake', $listed['salvos'][0]['steps'][1]['action']);
        self::assertStringNotContainsString('wake-token-not-in-the-clear-99', json_encode($listed, JSON_THROW_ON_ERROR));

        try {
            $hub->runSalvo(1, 'evening', false, 'user', null, ['verb' => 'write']);
            self::fail('a run without confirm must be refused');
        } catch (WakeHubException $e) {
            self::assertSame('confirmation_required', $e->codeName);
            self::assertSame(409, $e->status);
        }
        self::assertCount(1, $calls);
        self::assertSame('wakehub.run', $db->audits[0]['action']);
        $refused = json_decode($db->audits[0]['detail'], true);
        self::assertSame('evening', $refused['salvo']);
        self::assertFalse($refused['ok']);

        $ran = $hub->runSalvo(1, 'evening', true, 'user', null, ['verb' => 'write']);
        self::assertSame('POST', $calls[1][0]);
        self::assertSame('http://hub.lan:9000/api/v1/salvos/evening/run', $calls[1][1]);
        self::assertSame('{"confirm":true,"dry_run":false}', $calls[1][2]);
        self::assertSame(WakeHubClient::TIMEOUT_WAKE, $calls[1][3]);
        self::assertFalse($ran['results'][0]['ok']);
        self::assertSame('plug refused', $ran['results'][0]['detail']);
        $saved = json_decode($db->audits[1]['detail'], true);
        self::assertTrue($saved['ok']);
        self::assertSame('wakehub.run', $db->audits[1]['action']);
        self::assertSame('wakehub:salvo:evening', $db->audits[1]['resource']);
        self::assertStringNotContainsString('wake-token-not-in-the-clear-99', $db->audits[1]['detail']);

        try {
            $hub->runSalvo(1, 'morning', true, 'user', null, ['verb' => 'write']);
            self::fail('a hub error must surface');
        } catch (WakeHubException $e) {
            self::assertSame('step failed', $e->getMessage());
        }
        $failed = json_decode($db->audits[2]['detail'], true);
        self::assertFalse($failed['ok']);
        self::assertSame('step failed', $failed['detail']);

        self::assertSame('wakehub:read', Scope::forPath('/api/v1/wakehub/salvos', false));
        self::assertSame('wakehub:write', Scope::forPath('/api/v1/wakehub/salvos/evening/run', true));

        $savedServer = [
            'REQUEST_METHOD' => $_SERVER['REQUEST_METHOD'] ?? null,
            'REQUEST_URI' => $_SERVER['REQUEST_URI'] ?? null,
        ];
        try {
            $_SERVER['REQUEST_METHOD'] = 'POST';
            $_SERVER['REQUEST_URI'] = '/api/v1/wakehub/salvos/evening/run';
            $seen = null;
            $router = new Router();
            $router->post('/api/v1/wakehub/salvos/{slug}/run', function (array $params) use (&$seen): void {
                $seen = $params['slug'];
            });
            $router->dispatch();
            self::assertSame('evening', $seen);
        } finally {
            foreach ($savedServer as $key => $value) {
                if ($value === null) {
                    unset($_SERVER[$key]);
                } else {
                    $_SERVER[$key] = $value;
                }
            }
        }
    }

    public function testEveryKindOfTargetHasAReadableState(): void
    {
        $of = static fn (string $kind, array $result): array => array_values(array_slice(\Dashboard\WakeHub\WakeHubState::of($kind, $result), 0, 2));
        self::assertSame(['up', 'Up'], $of('device', ['reachable' => true]));
        self::assertSame(['unknown', 'Not checked'], $of('device', ['reachable' => null]));
        self::assertSame(['down', 'Off'], $of('plug', ['on' => false]));
        self::assertSame(['unknown', 'Unknown'], $of('plug', []));
        self::assertSame(['down', 'Standby'], $of('roku', ['on' => true, 'power_state' => 'Standby']));
        self::assertSame(['up', 'On'], $of('samsung', ['on' => true, 'model' => 'Q80']));
        self::assertSame(['down', 'Standby'], $of('android_tv', ['on' => true, 'power_state' => 'Standby']));
        self::assertSame(['down', 'Off'], $of('amt', ['power_name' => 'off_soft']));
        self::assertSame(['up', 'On'], $of('jetkvm', ['reachable' => true, 'atx' => ['power_led' => true]]));
        self::assertSame(['warn', 'On battery'], $of('ups', ['output_status' => 'on_battery']));
        $pdu = \Dashboard\WakeHub\WakeHubState::of('pdu', ['outlets' => [['on' => true], ['on' => false]], 'bank_amps' => [1.25, 0.5]]);
        self::assertSame('1 of 2 outlets on · 1.8 A', $pdu['detail']);
    }

    public function testAPillWithoutAnOutputReportsInsteadOfSayingOff(): void
    {
        $probe = ['component' => 'temperature', 'id' => 100, 'name' => 'Freezer', 'temperature_c' => -18.0, 'temperature_unit' => 'F', 'stale' => false];
        $pill = ['on' => false, 'controllable' => false, 'sensors' => [$probe, ['component' => 'humidity', 'id' => 1, 'humidity' => 41.0, 'stale' => true]]];
        self::assertSame(['level' => 'up', 'label' => 'Reporting', 'detail' => 'Freezer -0.4 °F · Humidity 2 no reading'], \Dashboard\WakeHub\WakeHubState::of('plug', $pill));
        $pill['sensors'] = [['stale' => true] + $probe];
        self::assertSame(['warn', 'No reading'], array_values(array_slice(\Dashboard\WakeHub\WakeHubState::of('plug', $pill), 0, 2)));
        self::assertSame('Off', \Dashboard\WakeHub\WakeHubState::of('plug', ['controllable' => true] + $pill)['label']);
    }

    public function testLightSettingsAreCheckedAndOnlyForAPlug(): void
    {
        $light = \Dashboard\WakeHub\WakeHubActions::light(...);
        self::assertSame([], $light('device', 'on', ['action' => 'on', 'confirm' => false]));
        self::assertSame(['component' => 'rgb', 'channel' => 0, 'rgb' => [1, 2, 3]], $light('plug', 'set', ['action' => 'set', 'component' => 'rgb', 'channel' => 0, 'rgb' => [1, 2, 3]]));
        foreach ([['plug', 'set', []], ['plug', 'set', ['channel' => 1]], ['amt', 'on', ['brightness' => 5]], ['plug', 'on', ['brightness' => 101]], ['plug', 'on', ['rgb' => [1, 2]]], ['plug', 'on', ['component' => 'lamp']]] as [$kind, $action, $input]) {
            try {
                $light($kind, $action, $input);
                self::fail(json_encode([$kind, $action, $input]) . ' was accepted.');
            } catch (\Dashboard\Support\ValidationException $e) {
                self::assertNotSame([], $e->fields());
            }
        }
    }

    public function testTvRemoteCallsTheHubAndKeepsConfirm(): void
    {
        Config::overlay('APP_SECRET', 'unit-test-app-secret-value');
        $db = new WakePrefMemory();
        $settings = new WakeHubSettings($db);
        $settings->save(1, ['base_url' => 'http://hub.lan:9000', 'token' => 'wake-token-not-in-the-clear-99']);
        $calls = [];
        $cache = STORAGE_DIR . '/cache/wakehub-icons/1/6/12';
        if (is_file($cache)) {
            unlink($cache);
        }
        if (is_file($cache . '.type')) {
            unlink($cache . '.type');
        }
        $png = base64_encode("\x89PNG\r\n\x1A\n" . str_repeat('a', 16));
        $hub = new WakeHubService($db, new AuditLog($db), $settings, function (string $method, string $url, ?string $body) use (&$calls, $png): array {
            $path = (string) parse_url($url, PHP_URL_PATH);
            $query = (string) parse_url($url, PHP_URL_QUERY);
            $calls[] = [$method, $path, $body, $query];
            if ($path === '/api/v1/rokus/6/apps') {
                return ['status' => 200, 'body' => '{"roku_id":6,"apps":[{"id":"12","name":"News"}]}'];
            }
            if ($path === '/api/v1/rokus/6/icon') {
                return ['status' => 200, 'body' => json_encode(['app_id' => '12', 'content_type' => 'image/png', 'size' => 24, 'data_base64' => $png], JSON_THROW_ON_ERROR)];
            }
            if ($path === '/api/v1/rokus/6/key') {
                return ['status' => 200, 'body' => '{"roku_id":6,"ok":true,"keys":["Home"],"event":"press"}'];
            }
            if ($path === '/api/v1/samsung/2/key') {
                return ['status' => 200, 'body' => '{"samsung_id":2,"key":"KEY_POWER","ok":true}'];
            }
            if ($path === '/api/v1/android-tvs/3/remote-pair') {
                return ['status' => 200, 'body' => '{"android_tv_id":3,"paired":false}'];
            }
            if ($path === '/api/v1/samsung/2/status' || $path === '/api/v1/android-tvs/3/status') {
                return ['status' => 404, 'body' => '{"error":{"code":"not_found","message":"missing"}}'];
            }

            return ['status' => 404, 'body' => '{"error":{"code":"not_found","message":"missing"}}'];
        });
        $apps = $hub->apps(1, 'roku:6');
        self::assertSame('roku:6', $apps['device_id']);
        self::assertSame('News', $apps['apps'][0]['name']);
        $icon = $hub->icon(1, 'roku:6', '12');
        self::assertSame('image/png', $icon['content_type']);
        self::assertArrayNotHasKey('bytes', $icon);
        self::assertSame($png, $icon['data_base64']);
        $again = $hub->icon(1, 'roku:6', '12');
        self::assertSame($icon['data_base64'], $again['data_base64']);
        $iconCalls = array_values(array_filter($calls, static fn (array $call): bool => $call[1] === '/api/v1/rokus/6/icon'));
        self::assertCount(1, $iconCalls);

        try {
            $hub->key(1, 'roku:6', ['key' => 'PowerOff', 'confirm' => false], 'ai', 'wake_hub_tv_key', []);
            self::fail('PowerOff without confirm must be refused');
        } catch (WakeHubException $e) {
            self::assertSame('confirmation_required', $e->codeName);
        }
        $hub->key(1, 'roku:6', ['key' => 'Home', 'confirm' => false], 'ai', 'wake_hub_tv_key', []);
        $home = array_values(array_filter($calls, static fn (array $call): bool => $call[1] === '/api/v1/rokus/6/key'));
        self::assertNotSame([], $home);
        self::assertStringContainsString('"confirm":false', (string) $home[0][2]);

        try {
            $hub->key(1, 'samsung:2', ['key' => 'KEY_POWER'], 'ai', 'wake_hub_tv_key', []);
            self::fail('KEY_POWER without confirm must be refused');
        } catch (WakeHubException $e) {
            self::assertSame('confirmation_required', $e->codeName);
        }
        $hub->key(1, 'samsung:2', ['key' => 'KEY_POWER', 'confirm' => true], 'ai', 'wake_hub_tv_key', []);
        $power = array_values(array_filter($calls, static fn (array $call): bool => $call[1] === '/api/v1/samsung/2/key'));
        self::assertSame('{"key":"KEY_POWER"}', $power[0][2]);

        $hub->remotePair(1, 'android_tv:3', [], 'ai', 'wake_hub_tv_remote_pair', []);

        try {
            $hub->status(1, 'samsung:2');
            self::fail('an older hub must ask for an update');
        } catch (WakeHubException $e) {
            self::assertSame('wakehub_update', $e->codeName);
            self::assertSame('Update Wake Hub to use this.', $e->getMessage());
        }
        try {
            $hub->apps(1, 'roku:6');
        } catch (WakeHubException $e) {
            self::fail($e->getMessage());
        }
        $old = new WakeHubService($db, new AuditLog($db), $settings, static fn (): array => [
            'status' => 405,
            'body' => '{"error":{"code":"method","message":"no"}}',
        ]);
        try {
            $old->media(1, 'roku:6');
            self::fail('405 must ask for an update');
        } catch (WakeHubException $e) {
            self::assertSame('Update Wake Hub to use this.', $e->getMessage());
        }
    }

    public function testIconBodyOverTheCapIsRefusedBeforeItIsKept(): void
    {
        Config::overlay('APP_SECRET', 'unit-test-app-secret-value');
        $db = new WakePrefMemory();
        $settings = new WakeHubSettings($db);
        $settings->save(1, ['base_url' => 'http://hub.lan:9000', 'token' => 'wake-token-not-in-the-clear-99']);
        $hub = new WakeHubService($db, new AuditLog($db), $settings, static fn (): array => [
            'status' => 200,
            'body' => str_repeat('a', WakeHubClient::ICON_HTTP_MAX + 1),
        ]);
        try {
            $hub->icon(1, 'roku:6', '77');
            self::fail('an icon body over the cap must be refused');
        } catch (WakeHubException $e) {
            self::assertSame('The app icon was larger than the size cap.', $e->getMessage());
        }
    }

    public function testIconCacheDropsExpiredAndOldestFiles(): void
    {
        Config::overlay('APP_SECRET', 'unit-test-app-secret-value');
        $db = new WakePrefMemory();
        $settings = new WakeHubSettings($db);
        $settings->save(1, ['base_url' => 'http://hub.lan:9000', 'token' => 'wake-token-not-in-the-clear-99']);
        $root = STORAGE_DIR . '/cache/wakehub-icons/1/6';
        if (!is_dir($root)) {
            mkdir($root, 0770, true);
        }
        foreach (glob($root . '/*') ?: [] as $old) {
            unlink($old);
        }
        $png = "\x89PNG\r\n\x1A\n" . str_repeat('a', 16);
        for ($i = 1; $i <= 64; $i++) {
            file_put_contents($root . '/' . $i, $png);
            file_put_contents($root . '/' . $i . '.type', 'image/png');
            touch($root . '/' . $i, time() - 1000 + $i);
        }
        file_put_contents($root . '/old', $png);
        file_put_contents($root . '/old.type', 'image/png');
        touch($root . '/old', time() - 90000);
        $encoded = base64_encode($png);
        $hub = new WakeHubService($db, new AuditLog($db), $settings, static fn (): array => [
            'status' => 200,
            'body' => json_encode(['app_id' => '99', 'content_type' => 'image/png', 'size' => strlen($png), 'data_base64' => $encoded], JSON_THROW_ON_ERROR),
        ]);
        $hub->icon(1, 'roku:6', '99');
        self::assertFileDoesNotExist($root . '/old');
        self::assertFileDoesNotExist($root . '/1');
        self::assertFileExists($root . '/99');
        $kept = array_values(array_filter(glob($root . '/*') ?: [], static fn (string $path): bool => !str_ends_with($path, '.type')));
        self::assertLessThanOrEqual(64, count($kept));
    }

    public function testLaunchByNameAndTuneKeys(): void
    {
        Config::overlay('APP_SECRET', 'unit-test-app-secret-value');
        $db = new WakePrefMemory();
        $settings = new WakeHubSettings($db);
        $settings->save(1, ['base_url' => 'http://hub.lan:9000', 'token' => 'wake-token-not-in-the-clear-99']);
        $calls = [];
        $hub = new WakeHubService($db, new AuditLog($db), $settings, function (string $method, string $url, ?string $body) use (&$calls): array {
            $path = (string) parse_url($url, PHP_URL_PATH);
            $calls[] = [$method, $path, $body];
            if ($path === '/api/v1/rokus/6/apps') {
                return ['status' => 200, 'body' => '{"roku_id":6,"apps":[{"id":"12","name":"News"},{"id":"13","name":"News Hour"}]}'];
            }
            if ($path === '/api/v1/rokus/6/launch') {
                return ['status' => 200, 'body' => '{"roku_id":6,"ok":true}'];
            }
            if ($path === '/api/v1/rokus/6/device-info') {
                return ['status' => 200, 'body' => '{"roku_id":6,"is_tv":true}'];
            }
            if ($path === '/api/v1/rokus/6/key') {
                return ['status' => 200, 'body' => '{"roku_id":6,"ok":true}'];
            }
            if ($path === '/api/v1/rokus/6/tune') {
                return ['status' => 200, 'body' => '{"roku_id":6,"ok":true,"channel":"5.1"}'];
            }
            if ($path === '/api/v1/rokus/7/tune') {
                return ['status' => 400, 'body' => '{"error":{"code":"invalid","message":"This device cannot tune channels"}}'];
            }
            if ($path === '/api/v1/android-tvs/3/key' || $path === '/api/v1/android-tvs/3/text') {
                return ['status' => 200, 'body' => '{"android_tv_id":3,"ok":true}'];
            }
            if ($path === '/api/v1/samsung/2/key') {
                return ['status' => 200, 'body' => '{"samsung_id":2,"ok":true}'];
            }

            return ['status' => 404, 'body' => '{"error":{"code":"not_found","message":"missing"}}'];
        });
        $hub->launch(1, 'roku:6', ['app_id' => 'News Hour'], 'ai', 'wake_hub_tv_launch', []);
        $launch = array_values(array_filter($calls, static fn (array $call): bool => $call[1] === '/api/v1/rokus/6/launch'));
        self::assertStringContainsString('"app_id":"13"', (string) $launch[0][2]);
        try {
            $hub->launch(1, 'roku:6', ['app_id' => 'New'], 'ai', 'wake_hub_tv_launch', []);
            self::fail('ambiguous name');
        } catch (ValidationException $e) {
            self::assertStringContainsString('Several apps match', implode(' ', $e->fields()));
        }
        $tuned = $hub->tune(1, 'roku:6', ['channel' => '5.1'], 'ai', 'wake_hub_tv_tune_channel', []);
        self::assertSame('5.1', $tuned['channel']);
        self::assertSame('hub', $tuned['method']);
        $rokuTune = array_values(array_filter($calls, static fn (array $call): bool => $call[1] === '/api/v1/rokus/6/tune'));
        self::assertSame('{"channel":"5.1"}', (string) $rokuTune[0][2]);
        self::assertSame([], array_values(array_filter($calls, static fn (array $call): bool => $call[1] === '/api/v1/rokus/6/key')));
        try {
            $hub->tune(1, 'roku:7', ['channel' => '5'], 'ai', 'wake_hub_tv_tune_channel', []);
            self::fail('not a tv');
        } catch (WakeHubException $e) {
            self::assertSame('This device cannot tune channels', $e->getMessage());
        }
        try {
            $hub->tune(1, 'plug:2', ['channel' => '5'], 'ai', 'wake_hub_tv_tune_channel', []);
            self::fail('plug');
        } catch (ValidationException $e) {
            self::assertSame('This device cannot tune channels', implode(' ', $e->fields()));
        }
        $old = new WakeHubService($db, new AuditLog($db), $settings, static fn (): array => [
            'status' => 404,
            'body' => '{"detail":"Not Found"}',
        ]);
        try {
            $old->tune(1, 'roku:6', ['channel' => '5'], 'ai', 'wake_hub_tv_tune_channel', []);
            self::fail('an older hub must ask for a Roku tune update');
        } catch (WakeHubException $e) {
            self::assertSame('wakehub_update', $e->codeName);
            self::assertSame('Update Wake Hub to tune channels on Roku.', $e->getMessage());
        }
        $unknown = new WakeHubService($db, new AuditLog($db), $settings, static fn (): array => [
            'status' => 400,
            'body' => '{"error":{"code":"invalid","message":"Unknown action"}}',
        ]);
        try {
            $unknown->tune(1, 'roku:6', ['channel' => '5'], 'ai', 'wake_hub_tv_tune_channel', []);
            self::fail('an unknown action must ask for a Roku tune update');
        } catch (WakeHubException $e) {
            self::assertSame('Update Wake Hub to tune channels on Roku.', $e->getMessage());
        }
        $hub->tune(1, 'android_tv:3', ['channel' => '12'], 'ai', 'wake_hub_tv_tune_channel', []);
        $android = array_values(array_filter($calls, static fn (array $call): bool => $call[1] === '/api/v1/android-tvs/3/key'));
        self::assertStringContainsString('"1"', (string) $android[0][2]);
        $hub->tune(1, 'android_tv:3', ['channel' => '5.1'], 'ai', 'wake_hub_tv_tune_channel', []);
        $text = array_values(array_filter($calls, static fn (array $call): bool => $call[1] === '/api/v1/android-tvs/3/text'));
        self::assertStringContainsString('5.1', (string) $text[0][2]);
        $hub->tune(1, 'samsung:2', ['channel' => '5.1'], 'ai', 'wake_hub_tv_tune_channel', []);
        $samsung = array_values(array_filter($calls, static fn (array $call): bool => $call[1] === '/api/v1/samsung/2/key'));
        self::assertNotSame([], $samsung);
    }

    public function testPowerOnRetriesUnreachableThenSucceeds(): void
    {
        $tries = 0;
        $client = new WakeHubClient('http://hub.lan:9000', 'wake-token', static function () use (&$tries): array {
            $tries++;
            if ($tries < 3) {
                throw new \RuntimeException('No route to host');
            }

            return ['status' => 200, 'body' => '{"name":"Desk","sent":true,"reachable":true}'];
        }, ['attempts' => 3, 'backoff_ms' => 0, 'budget_ms' => 5000]);
        $out = $client->wake(WakeHubTarget::parse(4));
        self::assertSame(3, $tries);
        self::assertSame(3, $out['attempts']);
        self::assertSame('Desk', $out['name']);
    }

    public function testPowerOnStopsAfterTheAttemptLimitAndNamesTheLastError(): void
    {
        $tries = 0;
        $client = new WakeHubClient('http://hub.lan:9000', 'wake-token', static function () use (&$tries): never {
            $tries++;
            throw new \RuntimeException('No route to host');
        }, ['attempts' => 3, 'backoff_ms' => 0, 'budget_ms' => 5000]);
        try {
            $client->power(WakeHubTarget::parse(4), 'on', false);
            self::fail('expected the retries to run out');
        } catch (WakeHubException $e) {
            self::assertSame(3, $tries);
            self::assertSame('wakehub_unreachable', $e->codeName);
            self::assertSame(3, $e->extra['attempts']);
            self::assertStringContainsString('No route to host', (string) $e->extra['final_error']);
            self::assertStringContainsString('Tried 3 times', $e->getMessage());
            self::assertStringContainsString('No route to host', $e->getMessage());
        }
    }

    public function testPowerOffDoesNotRetry(): void
    {
        $tries = 0;
        $client = new WakeHubClient('http://hub.lan:9000', 'wake-token', static function () use (&$tries): never {
            $tries++;
            throw new \RuntimeException('No route to host');
        }, ['attempts' => 4, 'backoff_ms' => 0, 'budget_ms' => 5000]);
        try {
            $client->power(WakeHubTarget::parse(4), 'off', true);
            self::fail('expected an unreachable hub');
        } catch (WakeHubException $e) {
            self::assertSame(1, $tries);
            self::assertSame('wakehub_unreachable', $e->codeName);
        }
    }

    public function testRetrySettingsStayInTheSavedWakeHubView(): void
    {
        Config::overlay('APP_SECRET', 'unit-test-app-secret-value');
        $db = new WakePrefMemory();
        $settings = new WakeHubSettings($db);
        $view = $settings->save(1, [
            'base_url' => 'http://hub.lan:9000',
            'token' => 'wake-token-not-in-the-clear-99',
            'retry_attempts' => 5,
            'retry_backoff_ms' => 200,
            'retry_budget_s' => 12,
        ]);
        self::assertSame(5, $view['retry_attempts']);
        self::assertSame(200, $view['retry_backoff_ms']);
        self::assertSame(12, $view['retry_budget_s']);
        self::assertSame(5, $settings->credentials(1)['retry_attempts']);
        try {
            $settings->save(1, ['retry_attempts' => 9]);
            self::fail('9 tries was accepted');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('retry_attempts', $e->fields());
        }
    }

    public function testVolumeReadsWhatTheTvReportsAndStepsWithKeys(): void
    {
        self::assertSame(['volume' => 12, 'mute' => false, 'supports' => true], WakeHubVolume::of('roku', ['volume' => 12, 'muted' => false]));
        self::assertNull(WakeHubVolume::of('roku', ['supports_audio_volume_control' => true])['volume']);
        Config::overlay('APP_SECRET', 'unit-test-app-secret-value');
        $db = new WakePrefMemory();
        $settings = new WakeHubSettings($db);
        $settings->save(1, ['base_url' => 'http://hub.lan:9000', 'token' => 'wake-token-not-in-the-clear-99']);
        $volume = 10;
        $mute = false;
        $keys = [];
        $hub = new WakeHubService($db, new AuditLog($db), $settings, function (string $method, string $url, ?string $body) use (&$volume, &$mute, &$keys): array {
            $path = (string) parse_url($url, PHP_URL_PATH);
            if ($path === '/api/v1/rokus/6/status') {
                return ['status' => 200, 'body' => json_encode(['roku_id' => 6, 'on' => true, 'volume' => $volume, 'mute' => $mute], JSON_THROW_ON_ERROR)];
            }
            if ($path === '/api/v1/rokus/6/key') {
                $sent = json_decode((string) $body, true);
                $keys[] = $sent['keys'] ?? [$sent['key'] ?? ''];
                foreach ($sent['keys'] ?? [$sent['key'] ?? ''] as $one) {
                    if ($one === 'VolumeUp') {
                        $volume++;
                    } elseif ($one === 'VolumeDown') {
                        $volume--;
                    } elseif ($one === 'VolumeMute') {
                        $mute = !$mute;
                    }
                }

                return ['status' => 200, 'body' => '{"roku_id":6,"ok":true}'];
            }

            return ['status' => 404, 'body' => '{"error":{"code":"not_found","message":"missing"}}'];
        });
        $now = $hub->volume(1, 'roku:6');
        self::assertSame(10, $now['volume']);
        self::assertFalse($now['mute']);
        $set = $hub->setVolume(1, 'roku:6', ['action' => 'set', 'volume' => 12], 'ai', 'wake_hub_tv_set_volume', []);
        self::assertSame(12, $set['volume']);
        self::assertSame(['VolumeUp', 'VolumeUp'], $keys[0]);
        $muted = $hub->setVolume(1, 'roku:6', ['action' => 'mute'], 'ai', 'wake_hub_tv_set_volume', []);
        self::assertTrue($muted['mute']);
        $again = $hub->setVolume(1, 'roku:6', ['action' => 'mute'], 'ai', 'wake_hub_tv_set_volume', []);
        self::assertTrue($again['unchanged']);
        $open = $hub->setVolume(1, 'roku:6', ['action' => 'unmute'], 'ai', 'wake_hub_tv_set_volume', []);
        self::assertFalse($open['mute']);
    }

    public function testSetVolumeSendsMoreThanSixteenStepsInBatches(): void
    {
        Config::overlay('APP_SECRET', 'unit-test-app-secret-value');
        $db = new WakePrefMemory();
        $settings = new WakeHubSettings($db);
        $settings->save(1, ['base_url' => 'http://hub.lan:9000', 'token' => 'wake-token-not-in-the-clear-99']);
        $volume = 10;
        $batches = [];
        $hub = new WakeHubService($db, new AuditLog($db), $settings, function (string $method, string $url, ?string $body) use (&$volume, &$batches): array {
            $path = (string) parse_url($url, PHP_URL_PATH);
            if ($path === '/api/v1/rokus/6/status') {
                return ['status' => 200, 'body' => json_encode(['roku_id' => 6, 'on' => true, 'volume' => $volume, 'mute' => false], JSON_THROW_ON_ERROR)];
            }
            if ($path === '/api/v1/rokus/6/key') {
                $sent = json_decode((string) $body, true);
                $keys = $sent['keys'] ?? [$sent['key'] ?? ''];
                $batches[] = $keys;
                foreach ($keys as $one) {
                    if ($one === 'VolumeUp') {
                        $volume++;
                    }
                }

                return ['status' => 200, 'body' => '{"roku_id":6,"ok":true}'];
            }

            return ['status' => 404, 'body' => '{"error":{"code":"not_found","message":"missing"}}'];
        });
        $set = $hub->setVolume(1, 'roku:6', ['action' => 'set', 'volume' => 40], 'ai', 'wake_hub_tv_set_volume', []);
        self::assertSame(40, $set['volume']);
        self::assertFalse($set['unchanged']);
        self::assertCount(2, $batches);
        self::assertCount(16, $batches[0]);
        self::assertCount(14, $batches[1]);
    }

    public function testSetVolumeReportsTheReachedValueWhenTheTvStopsMoving(): void
    {
        Config::overlay('APP_SECRET', 'unit-test-app-secret-value');
        $db = new WakePrefMemory();
        $settings = new WakeHubSettings($db);
        $settings->save(1, ['base_url' => 'http://hub.lan:9000', 'token' => 'wake-token-not-in-the-clear-99']);
        $volume = 10;
        $hub = new WakeHubService($db, new AuditLog($db), $settings, function (string $method, string $url, ?string $body) use (&$volume): array {
            $path = (string) parse_url($url, PHP_URL_PATH);
            if ($path === '/api/v1/rokus/6/status') {
                return ['status' => 200, 'body' => json_encode(['roku_id' => 6, 'on' => true, 'volume' => $volume, 'mute' => false], JSON_THROW_ON_ERROR)];
            }
            if ($path === '/api/v1/rokus/6/key') {
                $sent = json_decode((string) $body, true);
                foreach ($sent['keys'] ?? [$sent['key'] ?? ''] as $one) {
                    if ($one === 'VolumeUp' && $volume < 26) {
                        $volume++;
                    }
                }

                return ['status' => 200, 'body' => '{"roku_id":6,"ok":true}'];
            }

            return ['status' => 404, 'body' => '{"error":{"code":"not_found","message":"missing"}}'];
        });
        try {
            $hub->setVolume(1, 'roku:6', ['action' => 'set', 'volume' => 40], 'ai', 'wake_hub_tv_set_volume', []);
            self::fail('set volume reported success after the TV stopped');
        } catch (WakeHubException $e) {
            self::assertSame('wakehub_invalid', $e->codeName);
            self::assertSame(26, $e->extra['volume']);
            self::assertSame(40, $e->extra['wanted']);
        }
    }

    public function testMuteIsRefusedWhenTheTvDoesNotReportMute(): void
    {
        Config::overlay('APP_SECRET', 'unit-test-app-secret-value');
        $db = new WakePrefMemory();
        $settings = new WakeHubSettings($db);
        $settings->save(1, ['base_url' => 'http://hub.lan:9000', 'token' => 'wake-token-not-in-the-clear-99']);
        $keys = 0;
        $hub = new WakeHubService($db, new AuditLog($db), $settings, function (string $method, string $url) use (&$keys): array {
            $path = (string) parse_url($url, PHP_URL_PATH);
            if ($path === '/api/v1/rokus/6/status') {
                return ['status' => 200, 'body' => '{"roku_id":6,"on":true,"volume":10}'];
            }
            if ($path === '/api/v1/rokus/6/key') {
                $keys++;

                return ['status' => 200, 'body' => '{"roku_id":6,"ok":true}'];
            }

            return ['status' => 404, 'body' => '{"error":{"code":"not_found","message":"missing"}}'];
        });
        try {
            $hub->setVolume(1, 'roku:6', ['action' => 'mute'], 'ai', 'wake_hub_tv_set_volume', []);
            self::fail('mute was sent without a mute reading');
        } catch (WakeHubException $e) {
            self::assertSame('wakehub_invalid', $e->codeName);
        }
        self::assertSame(0, $keys);
    }

    public function testRetryStopsWhenTheBudgetIsAlreadySpent(): void
    {
        $tries = 0;
        $client = new WakeHubClient('http://hub.lan:9000', 'wake-token', static function () use (&$tries): never {
            $tries++;
            usleep(40000);
            throw new \RuntimeException('No route to host');
        }, ['attempts' => 5, 'backoff_ms' => 0, 'budget_ms' => 30]);
        $started = microtime(true);
        try {
            $client->wake(WakeHubTarget::parse(4));
            self::fail('expected the budget to stop the retries');
        } catch (WakeHubException $e) {
            self::assertSame(1, $tries);
            self::assertSame(1, $e->extra['attempts']);
            self::assertLessThan(0.5, microtime(true) - $started);
        }
    }

    public function testMembershipListsSalvosAndTagsBothWays(): void
    {
        Config::overlay('APP_SECRET', 'unit-test-app-secret-value');
        $db = new WakePrefMemory();
        $settings = new WakeHubSettings($db);
        $settings->save(1, ['base_url' => 'http://hub.lan:9000', 'token' => 'wake-token-not-in-the-clear-99']);
        $hub = new WakeHubService($db, new AuditLog($db), $settings, static function (string $method, string $url): array {
            $path = (string) parse_url($url, PHP_URL_PATH);
            $lists = [
                '/api/v1/devices' => [
                    ['id' => 2, 'name' => 'Desk', 'host' => '10.0.0.4', 'enabled' => true, 'tags' => ['office']],
                    ['id' => 3, 'name' => 'NAS', 'host' => '10.0.0.8', 'enabled' => true, 'tags' => ['rack']],
                ],
                '/api/v1/rokus' => [['id' => 6, 'name' => 'Bedroom TV', 'host' => '192.168.0.50', 'tags' => ['office']]],
                '/api/v1/salvos' => [[
                    'id' => 1, 'name' => 'Office on', 'slug' => 'office-on',
                    'steps' => [
                        ['target_kind' => 'device', 'target_id' => 2],
                        ['target_kind' => 'tag', 'tags' => ['office']],
                    ],
                ]],
                '/api/v1/tags' => ['office', 'rack'],
            ];
            if (isset($lists[$path])) {
                return ['status' => 200, 'body' => json_encode($lists[$path], JSON_THROW_ON_ERROR)];
            }

            return ['status' => 404, 'body' => '{"error":{"code":"not_found","message":"missing"}}'];
        });
        $all = $hub->membership(1, []);
        self::assertContains('office', array_column($all['tags'], 'tag'));
        $office = $hub->membership(1, ['tag' => 'office']);
        self::assertSame(['device:2', 'roku:6'], array_column($office['devices'], 'id'));
        $salvo = $hub->membership(1, ['salvo' => 'office-on']);
        self::assertContains('device:2', array_column($salvo['devices'], 'id'));
        self::assertContains('roku:6', array_column($salvo['devices'], 'id'));
        $device = $hub->membership(1, ['device_id' => '2']);
        self::assertSame(['office'], $device['tags']);
        self::assertSame('office-on', $device['salvos'][0]['slug']);
    }
}

final class WakePrefMemory extends Database
{
    public function __construct()
    {
    }

    /** @var array<string, array{id: int, value: string}> */
    public array $rows = [];

    /** @var list<array{action: string, detail: string}> */
    public array $audits = [];

    private int $seq = 1;

    public function fetchAll(string $sql, array $params = []): array
    {
        return [];
    }

    public function fetchOne(string $sql, array $params = []): ?array
    {
        if (str_contains($sql, 'settings_registry')) {
            $key = $params[0] . '|' . $params[1];
            if (!isset($this->rows[$key])) {
                return null;
            }
            $value = $this->rows[$key]['value'];
            $secret = strlen($value) > 40;

            return ['value_type' => $secret ? 'secret' : 'string', 'value_text' => $secret ? null : $value, 'value_encrypted' => $secret ? $value : null];
        }
        if (str_starts_with($sql, 'SELECT id')) {
            $key = $params[0] . '|' . $params[1];

            return isset($this->rows[$key]) ? ['id' => $this->rows[$key]['id']] : null;
        }

        return null;
    }

    public function execute(string $sql, array $params = []): int
    {
        if (str_starts_with(ltrim($sql), 'INSERT') && str_contains($sql, 'settings_registry')) {
            $value = (string) (($params[5] ?? null) ?: ($params[4] ?? ''));
            $this->rows[$params[3] . '|' . $params[0]] = ['id' => $this->seq++, 'value' => $value];

            return 1;
        }
        if (str_starts_with(ltrim($sql), 'DELETE') && str_contains($sql, 'settings_registry')) {
            unset($this->rows[$params[0] . '|' . $params[1]]);

            return 1;
        }
        if (str_starts_with($sql, 'INSERT INTO audit_events')) {
            $this->audits[] = [
                'action' => (string) $params[3],
                'resource' => (string) $params[4],
                'detail' => (string) $params[5],
            ];

            return 1;
        }

        throw new \RuntimeException($sql);
    }
}
