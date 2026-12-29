<?php

declare(strict_types=1);

namespace Dashboard\Tests\Integration;

use Dashboard\Alerts\AlertRules;
use Dashboard\Alerts\PhoneChoices;
use Dashboard\Alerts\WakeAlerts;
use Dashboard\Config;
use Dashboard\Notification\NotificationService;
use Dashboard\Support\Clock;
use Dashboard\Support\ValidationException;
use Dashboard\Tracking\Services;
use Dashboard\WakeHub\WakeHubService;
use Dashboard\WakeHub\WakeHubSettings;

final class WakeAlertsTest extends PgsqlTestCase
{
    private int $user;

    private WakeAlerts $alerts;

    private AlertRules $rules;

    private NotificationService $notes;

    private PhoneChoices $phone;

    private WakeHubService $wake;

    /** @var list<array<string, mixed>> */
    private array $probes = [];

    /** @var list<array<string, mixed>>|null null is a Wake Hub from before it had alerts */
    private ?array $active = [];

    /** @var list<array<string, mixed>> */
    private array $history = [];

    /** @var array<string, array<string, mixed>> */
    private array $limits = [];

    private bool $paused = false;

    private bool $down = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->migrate();
        Config::overlay('APP_SECRET', 'unit-test-app-secret-value');
        $this->db->execute("INSERT INTO users (username, email, password_hash, is_admin) VALUES ('ada', 'a@x', 'h', 1)");
        $this->user = (int) $this->db->lastInsertId();
        $settings = new WakeHubSettings($this->db);
        $settings->save($this->user, ['base_url' => 'http://127.0.0.1:9', 'token' => 'sample-token']);
        $svc = new Services($this->db, new Clock('America/Chicago'));
        $this->notes = new NotificationService($this->db);
        $this->wake = new WakeHubService($this->db, $svc->audit, $settings, fn (string $method, string $url): array => $this->answer($url));
        $this->alerts = new WakeAlerts($this->db, $this->wake, $this->notes);
        $this->rules = new AlertRules($this->db, $this->wake, $this->notes);
        $this->phone = new PhoneChoices($this->db, $this->rules, $this->alerts);
        $this->probes = [$this->probe(100, 'Freezer', -18.0), $this->probe(101, 'Fridge', 3.0)];
        $this->limits = ['temperature:100' => ['role' => 'freezer', 'high_c' => -12.0, 'low_c' => null]];
    }

    protected function tearDown(): void
    {
        Config::overlay('APP_SECRET', null);
        parent::tearDown();
    }

    public function testATemperatureAlertIsPassedOnOnceInFahrenheitAndItsEndIsTold(): void
    {
        self::assertSame(0, $this->alerts->run()['fired']);
        $this->active = [$this->alert(1, 100, 'high', -5.0)];
        $this->probes[0] = $this->probe(100, 'Freezer', -5.0);
        self::assertSame(1, $this->alerts->run()['fired']);
        self::assertSame(0, $this->alerts->run()['fired']);

        $sent = $this->sent(true);
        self::assertCount(1, $sent);
        self::assertSame(['Freezer is too warm', '23 °F, the limit is 10.4 °F.'], [$sent[0]['title'], $sent[0]['body']]);
        self::assertSame(['alert', true, true, '/alerts'], [$sent[0]['kind'], $sent[0]['urgent'], $sent[0]['phone'], $sent[0]['href']]);

        $this->active = [];
        $this->probes[0] = $this->probe(100, 'Freezer', -18.0);
        self::assertSame(1, $this->alerts->run()['cleared']);
        self::assertSame(0, $this->alerts->run()['cleared']);
        $sent = $this->sent();
        self::assertSame(['Freezer: back to normal', 'Now -0.4 °F.', false], [$sent[0]['title'], $sent[0]['body'], $sent[0]['urgent']]);
        self::assertTrue($sent[1]['read']);
    }

    public function testAPillThatGoesQuietIsOneNotificationAndOneWhenItIsBack(): void
    {
        $this->active = [$this->alert(1, 100, 'stale', null), $this->alert(2, 101, 'stale', null)];
        self::assertSame(1, $this->alerts->run()['fired']);
        self::assertSame(['Cold storage stopped reporting', 'Freezer, Fridge.'], [$this->sent()[0]['title'], $this->sent()[0]['body']]);

        $this->active = [$this->alert(2, 101, 'stale', null)];
        self::assertSame(0, $this->alerts->run()['cleared']);
        $this->active = [];
        self::assertSame(1, $this->alerts->run()['cleared']);
        self::assertCount(2, $this->sent());
        self::assertSame('It is reporting again.', $this->sent()[0]['body']);
    }

    public function testAnAlertThatCameAndWentIsStillToldButOldHistoryIsNot(): void
    {
        $old = ['cleared_at' => '2026-01-01T01:00:00+00:00', 'active' => false] + $this->alert(1, 100, 'high', -5.0);
        $this->history = [$old];
        self::assertSame(0, $this->alerts->run()['fired']);

        $this->history = [['cleared_at' => '2026-01-02T00:04:00+00:00', 'started_at' => '2026-01-02T00:01:00+00:00'] + $this->alert(2, 100, 'high', -5.0), $old];
        self::assertSame(1, $this->alerts->run()['fired']);
        self::assertSame(0, $this->alerts->run()['fired']);
        self::assertSame(['Freezer was too warm', 'It is over now, after 3 minutes.'], [$this->sent()[0]['title'], $this->sent()[0]['body']]);
    }

    public function testTakingTheLimitAwayEndsTheAlertWithoutSayingItIsFixed(): void
    {
        $this->active = [$this->alert(1, 100, 'high', -5.0)];
        $this->alerts->run();
        $this->active = [];
        $this->limits = [];
        self::assertSame(1, $this->alerts->run()['cleared']);
        self::assertCount(1, $this->sent());
        self::assertTrue($this->sent()[0]['read']);
    }

    public function testAFullDiskAndAnAbsentHubAreEachToldOnce(): void
    {
        $now = time();
        $this->paused = true;
        $this->alerts->run(null, $now);
        $this->alerts->run(null, $now + 300);
        self::assertSame(["Wake Hub's disk is full"], array_column($this->sent(), 'title'));
        $this->paused = false;
        $this->alerts->run(null, $now + 600);
        self::assertSame('Wake Hub is logging again', $this->sent()[0]['title']);

        $this->down = true;
        $this->alerts->run(null, $now + 900);
        self::assertCount(2, $this->sent());
        $this->alerts->run(null, $now + 2700);
        $this->alerts->run(null, $now + 3000);
        self::assertCount(3, $this->sent());
        self::assertSame('Wake Hub is not answering', $this->sent()[0]['title']);
        $this->down = false;
        $this->alerts->run(null, $now + 3300);
        self::assertSame('Wake Hub answers again', $this->sent()[0]['title']);
    }

    public function testAnOldWakeHubWithoutAlertsOrProbesSaysNothing(): void
    {
        $this->active = null;
        $this->probes = [];
        self::assertSame(['hubs' => 1, 'fired' => 0, 'cleared' => 0, 'unread' => 0, 'busy' => false], $this->alerts->run());
        $this->down = true;
        $this->alerts->run(null, time());
        $this->alerts->run(null, time() + 7200);
        self::assertSame([], $this->sent());
    }

    public function testEachThingIsPickedForThePhoneOnItsOwn(): void
    {
        $rule = $this->rules->create($this->user, ['reading' => 'wake|plug:3|temperature:100', 'test' => 'above', 'threshold' => 0, 'unit' => '°F'], true)['alert'];
        $this->alerts->run();
        $list = $this->levels();
        self::assertSame('notify', $list['rule:' . $rule['id']]);
        self::assertSame('popup', $list['wake:plug:3|temperature:100|high']);
        self::assertSame('notify', $list['wake:plug:3|temperature:101|stale']);
        self::assertArrayNotHasKey('wake:plug:3|temperature:101|high', $list);
        self::assertSame('notify', $list['wake:hub|disk']);
        self::assertSame('notify', $list['kind:reminder']);

        $this->phone->set($this->user, ['key' => 'wake:plug:3|temperature:100|high', 'level' => 'off']);
        $this->phone->set($this->user, ['key' => 'rule:' . $rule['id'], 'level' => 'popup']);
        $this->phone->set($this->user, ['key' => 'kind:reminder', 'level' => 'off']);
        $list = $this->levels();
        self::assertSame(['off', 'popup', 'off'], [$list['wake:plug:3|temperature:100|high'], $list['rule:' . $rule['id']], $list['kind:reminder']]);
        self::assertTrue($this->rules->list($this->user)['alerts'][0]['urgent']);

        $this->active = [$this->alert(1, 100, 'high', -5.0), $this->alert(2, 101, 'low', -1.0)];
        self::assertSame(2, $this->alerts->run()['fired']);
        self::assertSame(['Fridge is too cold'], array_column($this->sent(true), 'title'));
        self::assertCount(2, $this->sent());

        self::assertFalse($this->phone->set($this->user, ['alerts_on' => false])['alerts_on']);
        foreach ([['key' => 'wake:nothing', 'level' => 'off'], ['key' => 'wake:hub|disk'], ['key' => 'wake:hub|disk', 'pod' => 'yes'], ['key' => 'wake:hub|disk', 'level' => null], ['key' => 'kind:system', 'level' => 'popup'], ['alerts_on' => 'yes'], []] as $bad) {
            try {
                $this->phone->set($this->user, $bad);
                self::fail(json_encode($bad) . ' was accepted.');
            } catch (ValidationException $e) {
                self::assertNotSame([], $e->fields());
            }
        }
    }

    public function testEachProbePicksWebPhoneAndPodOnItsOwn(): void
    {
        $this->limits['temperature:101'] = ['role' => 'refrigerator', 'high_c' => 4.0, 'low_c' => 0.0];
        $this->alerts->run();
        $row = $this->choice('wake:plug:3|temperature:100|high');
        self::assertSame([true, false, 'popup'], [$row['web'], $row['pod'], $row['level']]);

        // The freezer to the phone and the pod, the fridge nowhere.
        $this->phone->set($this->user, ['key' => 'wake:plug:3|temperature:100|high', 'web' => false]);
        $this->phone->set($this->user, ['key' => 'wake:plug:3|temperature:100|high', 'pod' => true]);
        $this->phone->set($this->user, ['key' => 'wake:plug:3|temperature:101|low', 'web' => false, 'level' => 'off']);
        $row = $this->choice('wake:plug:3|temperature:100|high');
        self::assertSame([false, true, 'popup'], [$row['web'], $row['pod'], $row['level']]);
        self::assertTrue($this->choice('wake:plug:3|temperature:101|high')['web'], 'Too warm keeps its own choice.');

        $this->active = [$this->alert(1, 100, 'high', -5.0), $this->alert(2, 101, 'low', -1.0)];
        $this->alerts->run();
        self::assertSame([], $this->sent());
        self::assertSame(0, $this->notes->unreadCount($this->user));
        self::assertSame([['Freezer is too warm'], ['Freezer is too warm']], [array_column($this->sent('phone'), 'title'), array_column($this->sent('pod'), 'title')]);

        // The end follows the same choice, and is not urgent.
        $this->active = [];
        $this->alerts->run();
        self::assertSame([], $this->sent());
        self::assertSame(['Freezer: back to normal', false], [$this->sent('pod')[0]['title'], $this->sent('pod')[0]['urgent']]);
        self::assertCount(2, $this->sent('phone'));
    }

    public function testAPillThatGoesQuietNamesOnlyTheProbesThatGoSomewhere(): void
    {
        $this->alerts->run();
        $this->phone->set($this->user, ['key' => 'wake:plug:3|temperature:101|stale', 'web' => false, 'level' => 'off']);
        $this->active = [$this->alert(1, 100, 'stale', null), $this->alert(2, 101, 'stale', null)];
        $this->alerts->run();
        self::assertSame(['Freezer stopped reporting', 'Wake Hub has no new reading from it.'], [$this->sent()[0]['title'], $this->sent()[0]['body']]);
    }

    public function testRulesAndOtherKindsPickTheirPlacesToo(): void
    {
        $rule = $this->rules->create($this->user, ['reading' => 'wake|plug:3|temperature:100', 'test' => 'above', 'threshold' => 0, 'unit' => '°F'], true)['alert'];
        self::assertSame([true, true, false], [$rule['web'], $rule['phone'], $rule['pod']]);
        $this->phone->set($this->user, ['key' => 'rule:' . $rule['id'], 'web' => false, 'pod' => true]);
        $this->phone->set($this->user, ['key' => 'kind:message', 'web' => false, 'pod' => true]);
        $this->probes[0] = $this->probe(100, 'Freezer', 5.0);
        $this->rules->run();
        $this->notes->create($this->user, 'Backup finished');
        self::assertSame([], $this->sent());
        self::assertSame(['Backup finished', 'Freezer temperature over 0 °F'], array_column($this->sent('pod'), 'title'));
        // One nobody sees here is not cleared from here.
        $this->notes->markAllRead($this->user);
        self::assertSame(2, $this->notes->unreadCount($this->user, 'phone'));
        // A timer has its own switches.
        self::assertTrue($this->notes->create($this->user, 'Tea finished', '', null, 'timer')['web']);
    }

    public function testAProbeCanBeWatchedAndAStaleOneIsNoReading(): void
    {
        $rule = $this->rules->create($this->user, ['reading' => 'wake|plug:3|temperature:100', 'test' => 'above', 'threshold' => 50, 'unit' => '°F'], true)['alert'];
        self::assertSame('Freezer temperature over 50 °F', $rule['name']);
        self::assertSame(-18.0, (float) $this->rules->readNow($this->user, 'wake|plug:3|temperature:100', true)['value']);
        $this->probes[0]['stale'] = true;
        self::assertNull($this->rules->readNow($this->user, 'wake|plug:3|temperature:100', true)['value']);
    }

    /** @return array<string, mixed> */
    private function choice(string $key): array
    {
        return array_column($this->phone->list($this->user)['choices'], null, 'key')[$key];
    }

    /** @return array<string, string> */
    private function levels(): array
    {
        return array_column($this->phone->list($this->user)['choices'], 'level', 'key');
    }

    /** @return list<array<string, mixed>> */
    private function sent(string|bool $channel = 'web'): array
    {
        return $this->notes->list($this->user, $channel === true ? 'phone' : $channel)['notifications'];
    }

    /** @return array{status: int, body: string} */
    private function answer(string $url): array
    {
        if ($this->down) {
            throw new \RuntimeException('no route');
        }
        $plug = ['id' => 3, 'name' => 'Cold storage', 'shelly_profile' => 'pill', 'sensors' => $this->probes, 'sensor_alerts' => $this->limits];
        $body = match ((string) parse_url($url, PHP_URL_PATH)) {
            '/api/v1/plugs' => $this->probes === [] ? [] : [$plug],
            '/api/v1/plugs/3/status' => ['controllable' => false, 'on' => false] + $plug,
            '/api/v1/alerts' => $this->active,
            '/api/v1/alerts/history' => $this->active === null ? null : $this->history,
            '/healthz' => ['status' => 'ok', 'logging_paused' => $this->paused],
            default => [],
        };

        return $body === null ? ['status' => 404, 'body' => '{"error":{"message":"Not Found"}}'] : ['status' => 200, 'body' => (string) json_encode($body)];
    }

    /** @return array<string, mixed> */
    private function probe(int $id, string $name, float $celsius): array
    {
        return ['component' => 'temperature', 'id' => $id, 'name' => $name, 'temperature_c' => $celsius, 'temperature_unit' => 'F', 'stale' => false];
    }

    /** @return array<string, mixed> */
    private function alert(int $id, int $sensor, string $kind, ?float $celsius): array
    {
        return [
            'id' => $id, 'plug_id' => 3, 'plug_name' => 'Cold storage', 'sensor_key' => 'temperature:' . $sensor, 'kind' => $kind,
            'started_at' => '2026-01-01T00:00:0' . $id . '+00:00', 'cleared_at' => null, 'reading_c' => $celsius, 'message' => 'x', 'active' => true,
        ];
    }
}
