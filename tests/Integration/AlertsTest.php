<?php

declare(strict_types=1);

namespace Dashboard\Tests\Integration;

use Dashboard\Alerts\AlertRules;
use Dashboard\Api\V1\ApiV1;
use Dashboard\Auth\Auth;
use Dashboard\Config;
use Dashboard\Health\BridgeToken;
use Dashboard\Notification\NotificationService;
use Dashboard\Router\Router;
use Dashboard\Settings\ToolSettings;
use Dashboard\Support\CapturedResponse;
use Dashboard\Support\Clock;
use Dashboard\Support\ValidationException;
use Dashboard\Tracking\Services;
use Dashboard\WakeHub\WakeHubService;
use Dashboard\WakeHub\WakeHubSettings;

final class AlertsTest extends PgsqlTestCase
{
    private Services $svc;

    private int $user;

    private AlertRules $rules;

    private NotificationService $notes;

    /** @var array<string, array<string, mixed>> what the pretend Wake Hub answers, by path */
    private array $hub = [];

    private bool $hubDown = false;

    private string $slow = '';

    private int $asked = 0;

    private ?\Closure $during = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->migrate();
        Config::overlay('APP_SECRET', 'unit-test-app-secret-value');
        $this->db->execute("INSERT INTO users (username, email, password_hash, is_admin) VALUES ('ada', 'a@x', 'h', 1)");
        $this->user = (int) $this->db->lastInsertId();
        $this->svc = new Services($this->db, new Clock('America/Chicago'));
        $settings = new WakeHubSettings($this->db);
        $settings->save($this->user, ['base_url' => 'http://127.0.0.1:9', 'token' => 'sample-token']);
        $this->notes = new NotificationService($this->db);
        $wake = new WakeHubService($this->db, $this->svc->audit, $settings, function (string $method, string $url): array {
            $this->asked++;
            if ($this->during !== null) {
                ($this->during)();
            }
            if ($this->hubDown) {
                throw new \RuntimeException('no route');
            }
            $path = (string) parse_url($url, PHP_URL_PATH);
            if ($path === $this->slow) {
                return ['status' => 0, 'body' => '', 'sent' => true];
            }

            return ['status' => 200, 'body' => (string) json_encode($this->hub[$path] ?? [])];
        });
        $this->rules = new AlertRules($this->db, $wake, $this->notes);
        $this->hub = [
            '/api/v1/pdus' => [['id' => 1, 'name' => 'Rack', 'outlets' => [['number' => 1, 'name' => 'Switch']]]],
            '/api/v1/plugs' => [['id' => 2, 'name' => 'Heater']],
        ];
        $this->pdu(25.0);
        $this->plug(100.0);
    }

    protected function tearDown(): void
    {
        Config::overlay('APP_SECRET', null);
        parent::tearDown();
    }

    public function testATemperatureAlertFiresOnceAndClears(): void
    {
        $alert = $this->rules->create($this->user, ['reading' => 'wake|pdu:1|temperature_c', 'test' => 'above', 'threshold' => 86, 'unit' => '°F', 'urgent' => true], true)['alert'];
        self::assertSame('Rack temperature over 86 °F', $alert['name']);
        self::assertSame('new', $alert['state']);

        $now = time();
        self::assertSame(0, $this->rules->run(null, $now)['fired']);
        $this->pdu(31.0);
        self::assertSame(1, $this->rules->run(null, $now + 300)['fired']);
        self::assertSame(0, $this->rules->run(null, $now + 600)['fired']);

        $sent = $this->notes->list($this->user, 'phone')['notifications'];
        self::assertCount(1, $sent);
        self::assertSame('Rack temperature is 87.8 °F, over 86 °F.', $sent[0]['body']);
        self::assertSame(['alert', true, true, '/alerts'], [$sent[0]['kind'], $sent[0]['urgent'], $sent[0]['phone'], $sent[0]['href']]);
        self::assertSame(1, $this->rules->list($this->user)['firing']);

        $this->pdu(25.0);
        $this->rules->run(null, $now + 900);
        self::assertSame(1, $this->rules->run(null, $now + 1200)['cleared']);
        $sent = $this->notes->list($this->user)['notifications'];
        self::assertSame('Rack temperature over 86 °F: back to normal', $sent[0]['title']);
        self::assertTrue($sent[1]['read']);
        self::assertFalse($sent[0]['urgent']);
    }

    public function testOnePduReadAnswersForItsOutletsAndADeadHubIsAskedOnce(): void
    {
        foreach ([['wake|pdu:1|temperature_c', 'above', ['threshold' => 90]], ['wake|pdu:1:1|state', 'is', ['want' => 'Off']], ['wake|plug:2|power_w', 'below', ['threshold' => 5]]] as [$key, $test, $more]) {
            $this->rules->create($this->user, ['reading' => $key, 'test' => $test] + $more, true);
        }
        $this->asked = 0;
        self::assertSame(['checked' => 3, 'fired' => 0, 'cleared' => 0, 'unread' => 0, 'busy' => false], $this->rules->run());
        self::assertSame(2, $this->asked);

        $this->hubDown = true;
        $this->asked = 0;
        $now = time();
        foreach (range(0, 7) as $i) {
            $this->rules->run(null, $now + $i * 300);
        }
        self::assertSame(8, $this->asked);
        $sent = $this->notes->list($this->user)['notifications'];
        self::assertCount(1, $sent);
        self::assertSame('3 alerts cannot be checked', $sent[0]['title']);
        self::assertFalse($this->rules->list($this->user)['alerts'][0]['readable']);
    }

    public function testOneSlowTargetDoesNotHideTheOthers(): void
    {
        $this->rules->create($this->user, ['reading' => 'wake|pdu:1|temperature_c', 'test' => 'silent'], true);
        $this->rules->create($this->user, ['reading' => 'wake|plug:2|power_w', 'test' => 'above', 'threshold' => 50], true);
        $this->slow = '/api/v1/pdus/1/outlets';
        self::assertSame(2, $this->rules->run()['fired']);
        self::assertSame(
            ['Heater watts is 100 W, over 50 W.', 'Rack temperature is not answering.'],
            array_column($this->notes->list($this->user)['notifications'], 'body')
        );
    }

    public function testABadRuleIsRefusedInPlainWords(): void
    {
        $bad = [
            'reading' => ['reading' => 'wake|plug:99|power_w', 'test' => 'above', 'threshold' => 1],
            'threshold' => ['reading' => 'wake|plug:2|power_w', 'test' => 'above'],
            'unit' => ['reading' => 'wake|plug:2|power_w', 'test' => 'above', 'threshold' => 1, 'unit' => '°F'],
            'want' => ['reading' => 'wake|plug:2|state', 'test' => 'is', 'want' => 'Melting'],
            'test' => ['reading' => 'wake|plug:2|state', 'test' => 'above', 'threshold' => 1],
            'for_minutes' => ['reading' => 'wake|plug:2|power_w', 'test' => 'above', 'threshold' => 1, 'for_minutes' => -5],
        ];
        foreach ($bad as $field => $input) {
            try {
                $this->rules->create($this->user, $input, true);
                self::fail($field . ' was accepted');
            } catch (ValidationException $e) {
                self::assertArrayHasKey($field, $e->fields());
            }
        }
        self::assertSame([], $this->rules->list($this->user)['alerts']);
    }

    public function testARenameKeepsTheStateAndANewLimitStartsOver(): void
    {
        $id = $this->rules->create($this->user, ['reading' => 'wake|plug:2|power_w', 'test' => 'above', 'threshold' => 50], true)['alert']['id'];
        self::assertSame(1, $this->rules->run()['fired']);
        self::assertSame('firing', $this->rules->update($this->user, $id, ['name' => 'Heater left on'], true)['alert']['state']);
        // The source being away must not stop a rule from being turned off.
        $this->hubDown = true;
        self::assertSame('new', $this->rules->update($this->user, $id, ['threshold' => 500], true)['alert']['state']);
        self::assertSame(0, $this->notes->list($this->user)['unread']);
        self::assertSame('Heater left on', $this->rules->list($this->user)['alerts'][0]['name']);
        // A name written from the rule follows it.
        self::assertSame('Heater watts over 500 W', $this->rules->update($this->user, $id, ['name' => ''], true)['alert']['name']);
        self::assertSame('Heater watts over 600 W', $this->rules->update($this->user, $id, ['name' => 'Heater watts over 500 W', 'threshold' => 600], true)['alert']['name']);
        self::assertFalse($this->rules->update($this->user, $id, ['enabled' => false], true)['alert']['enabled']);
        self::assertSame(0, $this->rules->run()['checked']);
    }

    public function testAnEditMadeDuringACheckWins(): void
    {
        $id = $this->rules->create($this->user, ['reading' => 'wake|plug:2|power_w', 'test' => 'above', 'threshold' => 50], true)['alert']['id'];
        $this->during = fn () => $this->db->execute('UPDATE alert_rules SET threshold = 500 WHERE id = ?', [$id]);
        self::assertSame(0, $this->rules->run()['fired']);
        self::assertSame('new', $this->rules->list($this->user)['alerts'][0]['state']);
        self::assertSame(0, $this->notes->list($this->user)['unread']);
    }

    public function testThePhoneGetsOnlyTheKindsThatAreOn(): void
    {
        (new ToolSettings($this->db))->save($this->user, 'alerts', ['phone_message' => false]);
        self::assertFalse($this->notes->create($this->user, 'Backup finished')['phone']);
        self::assertTrue($this->notes->create($this->user, 'Tunnel is down', '', null, 'system')['phone']);
        self::assertFalse($this->notes->create($this->user, 'Tea finished', '', null, 'timer')['phone']);
        self::assertCount(1, $this->notes->list($this->user, 'phone')['notifications']);
        self::assertCount(3, $this->notes->list($this->user)['notifications']);
    }

    public function testThePhoneTokenReadsAndDismissesButCannotSeeAlertsOrTheServer(): void
    {
        $phone = (string) (new BridgeToken($this->db, $this->svc->tokens))->mint($this->user)['token'];
        $id = $this->notes->create($this->user, 'Backup finished', '', '/todos')['id'];
        self::assertSame(1, $this->call($phone, 'GET', '/api/v1/notifications?phone=1')->payload['unread']);
        self::assertSame(200, $this->call($phone, 'POST', '/api/v1/notifications/' . $id . '/read')->status);
        self::assertSame(0, $this->call($phone, 'GET', '/api/v1/notifications?phone=1')->payload['unread']);
        self::assertSame(404, $this->call($phone, 'POST', '/api/v1/notifications/999999/read')->status);
        self::assertSame(422, $this->call($phone, 'POST', '/api/v1/notifications')->status);
        self::assertSame(403, $this->call($phone, 'GET', '/api/v1/alerts')->status);

        // An admin's key without system:read does not learn about this server through an alert.
        $key = (string) $this->svc->tokens->create($this->user, 'desk', ['alerts:read'], null, true)['token'];
        self::assertFalse($this->call($key, 'GET', '/api/v1/alerts/reading?key=' . rawurlencode('host||cpu.util'))->payload['answered']);
        self::assertSame(403, $this->call($key, 'POST', '/api/v1/alerts/check')->status);
    }

    private function pdu(float $celsius): void
    {
        $this->hub['/api/v1/pdus/1/outlets'] = ['ok' => true, 'temperature_c' => $celsius, 'bank_amps' => [1.5, 2], 'outlets' => [['number' => 1, 'name' => 'Switch', 'on' => true]]];
    }

    private function plug(float $watts): void
    {
        $this->hub['/api/v1/plugs/2/status'] = ['ok' => true, 'on' => true, 'power_w' => $watts];
    }

    private function call(string $token, string $method, string $uri): CapturedResponse
    {
        $saved = $_SERVER;
        $get = $_GET;
        putenv('LIFEDASH_TEST_CAPTURE=1');
        $_SERVER['REQUEST_METHOD'] = $method;
        $_SERVER['REQUEST_URI'] = $uri;
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $token;
        parse_str((string) parse_url($uri, PHP_URL_QUERY), $_GET);
        try {
            $router = new Router();
            (new ApiV1(new Auth($this->db), $this->svc))->register($router);
            $router->dispatch();
            self::fail('The route did not answer ' . $uri);
        } catch (CapturedResponse $response) {
            return $response;
        } finally {
            $_SERVER = $saved;
            $_GET = $get;
            putenv('LIFEDASH_TEST_CAPTURE');
        }
    }
}
