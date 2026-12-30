<?php

declare(strict_types=1);

namespace Dashboard\Tests\Integration;

use Dashboard\Config;
use Dashboard\Automation\Actions;
use Dashboard\Automation\Facts;
use Dashboard\Automation\Known;
use Dashboard\Home\HomeAssistant;
use Dashboard\Home\HomeCoverage;
use Dashboard\Home\HomeSettings;
use Dashboard\Home\HomeSocket;
use Dashboard\Homelab\HomelabException;
use Dashboard\Settings\ToolPrefs;
use Dashboard\Support\Clock;
use Dashboard\Support\ForbiddenException;
use Dashboard\Support\NotFoundException;
use Dashboard\Support\ValidationException;

final class HomeAssistantTest extends PgsqlTestCase
{
    /** @var resource|null */
    private static $server = null;

    private static int $port = 0;

    private int $user;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::$port = (int) substr(strrchr((string) stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);
        $null = ['file', '/dev/null', 'w'];
        self::$server = proc_open([PHP_BINARY, dirname(__DIR__) . '/fixtures/home-assistant.php', (string) self::$port], [['file', '/dev/null', 'r'], $null, $null], $pipes) ?: null;
        for ($i = 0; $i < 50; $i++) {
            $try = @stream_socket_client('tcp://127.0.0.1:' . self::$port, $code, $text, 1);
            if ($try !== false) {
                fclose($try);
                break;
            }
            usleep(100_000);
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$server !== null) {
            proc_terminate(self::$server);
            proc_close(self::$server);
        }
        parent::tearDownAfterClass();
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->migrate();
        Config::overlay('APP_SECRET', 'unit-test-app-secret-value');
        $this->db->execute("INSERT INTO users (username, email, password_hash, is_admin) VALUES ('ada', 'ada@x', 'h', 1)");
        $this->user = (int) $this->db->lastInsertId();
        $this->connect('good-token');
    }

    protected function tearDown(): void
    {
        Config::overlay('APP_SECRET', null);
        parent::tearDown();
    }

    private function connect(string $token): void
    {
        (new HomeSettings($this->db))->save(['base_url' => 'http://127.0.0.1:' . self::$port, 'api_secret' => $token], $this->user);
    }

    public function testAConnectionThatStaysOpenIsHeard(): void
    {
        $socket = HomeSocket::connect('http://127.0.0.1:' . self::$port, 'good-token');
        $socket->tell(['id' => 7, 'type' => 'subscribe_events', 'event_type' => 'state_changed']);
        $heard = static function () use ($socket): array {
            for ($i = 0; $i < 5; $i++) {
                if (($message = $socket->next(5.0)) !== null) {
                    return $message;
                }
            }
            self::fail('Nothing was heard.');
        };
        $first = $heard();
        self::assertSame(['result', 7, true], [$first['type'], $first['id'], $first['success']]);
        self::assertSame('state_changed', $heard()['event']['event_type']);
        self::assertNull($socket->next(0.2));
        // A quiet house still gets pings. One alone must not hold up the service or end the connection.
        $socket->tell(['id' => 8, 'type' => 'only_ping']);
        $asked = microtime(true);
        self::assertNull($socket->next(5.0));
        self::assertLessThan(3.0, microtime(true) - $asked);
        $socket->tell(['id' => 9, 'type' => 'get_config']);
        self::assertSame(9, $heard()['id']);
        $socket->close();
        $this->expectException(\RuntimeException::class);
        HomeSocket::connect('http://127.0.0.1:' . self::$port, 'bad-token');
    }

    private function home(): HomeAssistant
    {
        return new HomeAssistant($this->db, new Clock('America/Chicago', new \DateTimeImmutable('2026-12-29T18:00:00Z')));
    }

    /** @return array<string, string> */
    private function refused(callable $do): array
    {
        try {
            $do();
        } catch (ValidationException $e) {
            return $e->fields();
        }
        self::fail('That was allowed.');
    }

    public function testStatesAreShortAndCanBeNarrowed(): void
    {
        $all = $this->home()->states(['areas' => '1']);
        self::assertSame(8, $all['total']);
        self::assertSame(['Ada', 'Door camera', 'Front door', 'Home', 'Kitchen light', 'Office', 'Printer', 'Travel Mode'], array_column($all['states'], 'name'));
        self::assertSame('Hall', $all['states'][2]['area']);
        self::assertSame(['lock.front'], array_column($this->home()->states(['domain' => 'lock'])['states'], 'entity_id'));
        self::assertSame(['light.kitchen'], array_column($this->home()->states(['area' => 'kitchen'])['states'], 'entity_id'));
        self::assertSame(['total' => 8, 'states' => [['entity_id' => 'camera.door', 'name' => 'Door camera', 'state' => 'idle']]], $this->home()->states(['limit' => '1', 'offset' => '1']));
        $two = $this->home()->state(['entity_id' => 'lock.front,light.gone']);
        self::assertSame([['lock.front'], ['light.gone']], [array_column($two['states'], 'entity_id'), $two['missing']]);
        $this->expectException(NotFoundException::class);
        $this->home()->states(['area' => 'Attic']);
    }

    public function testCoverageFactsAnswerFromHomeAssistant(): void
    {
        $facts = Facts::fromDatabase($this->db, new Clock('America/Chicago', new \DateTimeImmutable('2026-12-29T18:00:00Z')));
        foreach (HomeCoverage::ROUTES as $route => $row) {
            if (!isset($row['fact'])) {
                continue;
            }
            $key = HomeCoverage::sampleFact($row);
            self::assertNotNull($facts->reading($this->user, $key), $route . ' fact ' . $key . ' did not answer.');
        }
        self::assertSame('home', $facts->reading($this->user, 'ha|person.ada|state')['raw']);
        self::assertSame('1', $facts->reading($this->user, 'ha|zone.home|state')['raw']);
    }

    public function testSummaryNamesPeopleZonesAndTravel(): void
    {
        $summary = $this->home()->summary();
        self::assertSame(8, $summary['entity_count']);
        // The printer is home too, and it is not a person.
        self::assertSame([['entity_id' => 'person.ada', 'name' => 'Ada', 'state' => 'home']], $summary['people']);
        self::assertSame('zone.home', $summary['zones'][0]['entity_id']);
        self::assertSame('input_boolean.travel_mode', $summary['travel'][0]['entity_id']);
    }

    public function testEveryServiceCanBeCalledAfterAYes(): void
    {
        foreach (['button.press', 'siren.turn_on', 'lock.open', 'cover.toggle', 'alarm_control_panel.alarm_disarm', 'script.good_night', 'homeassistant.restart'] as $name) {
            [$domain, $service] = explode('.', $name);
            $call = ['domain' => $domain, 'service' => $service, 'data' => ['entity_id' => $domain . '.one']];
            self::assertSame(['confirm'], array_keys($this->refused(fn () => $this->home()->call($call))), $name);
            self::assertSame($name . ' ' . $domain . '.one', $this->home()->call($call + ['confirm' => true])['did']);
        }
    }

    public function testAnAutomationsYesIsTheOnlyOne(): void
    {
        $known = new Known($this->db, $this->user, null, static fn (string $scope): bool => true);
        $act = new Actions($this->db, new Clock('America/Chicago'));
        foreach ([
            ['do' => 'home', 'service' => 'button.press', 'entity_id' => 'button.one'],
            ['do' => 'home', 'service' => 'lock.unlock', 'entity_id' => 'lock.front', 'just_do' => true],
            ['do' => 'ha_event', 'event_type' => 'doorbell'],
            ['do' => 'ha_set_state', 'entity_id' => 'sensor.note', 'state' => 'on'],
            ['do' => 'ha_request', 'method' => 'POST', 'path' => '/api/services/button/press'],
            ['do' => 'ha_command', 'type' => 'config/area_registry/create'],
        ] as $step) {
            $saved = Actions::clean($step, $known);
            self::assertArrayNotHasKey('confirm', $saved);
            self::assertSame(!isset($step['just_do']), Actions::asks($saved));
            self::assertNull($act->run($this->user, $saved, 'test'));
        }
        foreach (Actions::KINDS as $kind) {
            self::assertNotContains('confirm', array_column($kind['fields'], 0));
        }
    }

    public function testThePersonsPlaceIsReadThroughTheRealList(): void
    {
        $clock = new Clock('America/Chicago', new \DateTimeImmutable('2026-12-29T18:00:00Z'));
        ToolPrefs::save($this->db, $this->user, 'location', ['person_entity' => 'person.ada']);
        $facts = Facts::fromDatabase($this->db, $clock);
        $facts->location()->savePlace($this->user, null, ['name' => 'Home', 'kind' => 'home', 'where' => '40.0, -100.0']);
        $facts->location()->poll($this->user);
        $row = $this->db->fetchOne("SELECT latitude, accuracy_m FROM location_points WHERE user_id = ? AND who = 'me'", [$this->user]);
        self::assertSame([40.0, 12], [(float) $row['latitude'], (int) $row['accuracy_m']]);
        self::assertSame('Home', $facts->location()->now($this->user)['people'][0]['place']);
        // An attribute that the short list leaves out is read from the entity.
        self::assertSame('12', $facts->reading($this->user, 'ha|person.ada|gps_accuracy')['raw']);
        self::assertNull($facts->reading($this->user, 'ha|person.ada|battery'));
    }

    public function testAHomeAssistantThatHangsIsWaitedForOnce(): void
    {
        $hung = stream_socket_server('tcp://127.0.0.1:0');
        (new HomeSettings($this->db))->save(['base_url' => 'http://' . stream_socket_get_name($hung, false), 'api_secret' => 'good-token', 'timeout' => '1'], $this->user);
        $facts = Facts::fromDatabase($this->db, new Clock('America/Chicago'));
        $asked = microtime(true);
        foreach (['light.kitchen|state', 'person.ada|gps_accuracy', 'lock.front|state', 'config|version', 'summary|people_home'] as $key) {
            self::assertNull($facts->reading($this->user, 'ha|' . $key));
        }
        self::assertLessThan(2.5, microtime(true) - $asked);
        fclose($hung);
    }

    public function testTheHousePagesPickDoesNotHideAnythingFromTheApi(): void
    {
        (new HomeSettings($this->db))->save(['base_url' => 'http://127.0.0.1:' . self::$port, 'entities' => 'light.kitchen'], $this->user);
        self::assertSame(1, $this->home()->states(['picked' => '1'])['total']);
        self::assertSame(8, $this->home()->states([])['total']);
    }

    public function testADoorUnlocksOnlyAfterAYes(): void
    {
        $unlock = ['domain' => 'lock', 'service' => 'unlock', 'data' => ['entity_id' => 'lock.front', 'code' => '0000']];
        self::assertArrayHasKey('confirm', $this->refused(fn () => $this->home()->call($unlock)));
        self::assertArrayHasKey('confirm', $this->refused(fn () => $this->home()->call($unlock + ['confirm' => 'true'])));
        $done = $this->home()->call($unlock + ['confirm' => true]);
        // The code is not repeated, since what was done goes to the audit log.
        self::assertSame('lock.unlock lock.front', $done['did']);
        self::assertSame('done', $done['changed'][0]['state']);
        self::assertSame('light.turn_on light.kitchen', $this->home()->call(['domain' => 'light', 'service' => 'turn_on', 'data' => ['entity_id' => 'light.kitchen']])['did']);
        self::assertSame(['ok' => true], $this->home()->call(['domain' => 'weather', 'service' => 'get_forecasts', 'data' => ['entity_id' => 'weather.home'], 'return_response' => true])['response']);
        $services = $this->home()->services(['domain' => 'lock'])['services'];
        self::assertSame([false, true], [$services['lock']['needs_confirm'], $services['unlock']['needs_confirm']]);
    }

    public function testWhatNeedsAYes(): void
    {
        foreach ([['lock', 'open'], ['cover', 'open_cover'], ['switch', 'turn_off'], ['scene', 'turn_on'], ['script', 'turn_on'], ['alarm_control_panel', 'alarm_disarm'], ['homeassistant', 'restart'], ['shell_command', 'x']] as [$domain, $service]) {
            self::assertTrue(HomeAssistant::needsConfirm($domain, $service, ['entity_id' => $domain . '.x']), $domain);
        }
        foreach ([['lock', 'lock'], ['cover', 'close_cover'], ['light', 'turn_off'], ['media_player', 'media_pause']] as [$domain, $service]) {
            self::assertFalse(HomeAssistant::needsConfirm($domain, $service, ['entity_id' => $domain . '.x']), $domain);
        }
        // A call that could reach many devices.
        foreach ([[], ['entity_id' => 'all'], ['entity_id' => ['light.a', 'all']], ['entity_id' => 'light.a', 'area_id' => 'den'], ['entity_id' => []]] as $data) {
            self::assertTrue(HomeAssistant::needsConfirm('light', 'turn_off', $data));
        }
    }

    public function testHistoryLogAndPictures(): void
    {
        $history = $this->home()->history(['entity_id' => 'lock.front', 'start' => '2026-12-28']);
        self::assertSame(['2026-12-28T00:00:00-06:00', '2026-12-29T12:00:00-06:00'], [$history['start'], $history['end']]);
        self::assertSame(['locked', 'unlocked'], array_column($history['history'][0]['points'], 'state'));
        self::assertArrayHasKey('end', $this->refused(fn () => $this->home()->history(['entity_id' => 'lock.front', 'start' => '2027-01-01'])));
        self::assertArrayHasKey('start', $this->refused(fn () => $this->home()->history(['entity_id' => 'lock.front', 'start' => 'yesterday'])));
        self::assertSame(['total' => 3, 'lines' => ['url?token=[hidden]', '[hidden] here']], $this->home()->errorLog(['lines' => '2']));
        self::assertSame('image/png', $this->home()->camera(['entity_id' => 'camera.door'])['image']['type']);
        self::assertSame('It is hi', $this->home()->template(['template' => 'hi'])['text']);
    }

    public function testAnyOtherAddressCanBeReached(): void
    {
        self::assertSame(['method' => 'GET', 'path' => '/api/config', 'query' => ['a' => '1'], 'raw' => ''], $this->home()->request(['path' => '/api/config?a=1'])['result']);
        $save = ['method' => 'POST', 'path' => '/api/config/automation/config/7', 'body' => []];
        self::assertArrayHasKey('confirm', $this->refused(fn () => $this->home()->request($save)));
        // An empty body is an object, which is what Home Assistant wants.
        self::assertSame('{}', $this->home()->request($save + ['confirm' => true])['result']['raw']);
        self::assertArrayHasKey('confirm', $this->refused(fn () => $this->home()->request(['path' => '/api/webhook/x'])));
        foreach (['http://box.example/api/', '/auth/token', '/api/../auth', '/api/%2e%2e/auth', '/api//x', "/api/x\r\nHost: y", '/api/stream', '/api/x#y'] as $path) {
            self::assertArrayHasKey('path', $this->refused(fn () => $this->home()->request(['path' => $path])), $path);
        }
    }

    public function testAWebSocketCommand(): void
    {
        $list = $this->home()->command(['type' => 'config/device_registry/list', 'data' => ['id' => 9, 'x' => 1]]);
        self::assertSame(['id' => 1, 'type' => 'config/device_registry/list', 'x' => 1], $list['result']);
        $heard = $this->home()->command(['type' => 'subscribe_events', 'seconds' => 1]);
        self::assertSame([['event_type' => 'state_changed']], $heard['events']);
        $change = ['type' => 'config/area_registry/create', 'data' => ['name' => str_repeat('a', 300)]];
        self::assertArrayHasKey('confirm', $this->refused(fn () => $this->home()->command($change)));
        self::assertSame(300, strlen($this->home()->command($change + ['confirm' => true])['result']['name']));
        self::assertStringContainsString('Unknown command.', $this->refused(fn () => $this->home()->command(['type' => 'nope', 'confirm' => true]))['type']);
        foreach (['call_service', 'execute_script', 'config/auth/create', 'auth/long_lived_access_token', 'fire_event', 'backup/generate', 'config/entity_registry/remove'] as $type) {
            self::assertArrayHasKey('confirm', $this->refused(fn () => $this->home()->command(['type' => $type])), $type);
        }
    }

    public function testABadTokenIsSaidPlainly(): void
    {
        $this->connect('wrong-token');
        foreach ([fn () => $this->home()->config(), fn () => $this->home()->command(['type' => 'get_config'])] as $do) {
            try {
                $do();
                self::fail('A bad token was accepted.');
            } catch (HomelabException $e) {
                self::assertStringContainsString('refused the token', $e->getMessage());
                self::assertSame(502, $e->status);
            }
        }
    }

    public function testOnlyAnAdminMayUseIt(): void
    {
        $this->home()->check($this->user);
        $this->db->execute("INSERT INTO users (username, email, password_hash, is_admin) VALUES ('bob', 'bob@x', 'h', 0)");
        $other = (int) $this->db->lastInsertId();
        $this->expectException(ForbiddenException::class);
        $this->home()->check($other);
    }
}
