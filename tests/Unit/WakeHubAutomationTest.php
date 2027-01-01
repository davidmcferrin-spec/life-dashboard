<?php

declare(strict_types=1);

namespace Dashboard\Tests\Unit;

use Dashboard\Alerts\AlertReadings;
use Dashboard\Audit\AuditLog;
use Dashboard\Automation\Actions;
use Dashboard\Automation\Known;
use Dashboard\Automation\Steps;
use Dashboard\Config;
use Dashboard\DB\Database;
use Dashboard\Support\Clock;
use Dashboard\Support\ValidationException;
use Dashboard\WakeHub\WakeHubException;
use Dashboard\WakeHub\WakeHubService;
use Dashboard\WakeHub\WakeHubSettings;
use PHPUnit\Framework\TestCase;

final class WakeHubAutomationTest extends TestCase
{
    protected function tearDown(): void
    {
        Config::overlay('APP_SECRET', null);
    }

    public function testEachRemoteActionSavesAndRuns(): void
    {
        $calls = [];
        [$known, $hub] = $this->ready($calls);
        $steps = [
            ['do' => 'tv_key', 'target' => 'roku:6', 'key' => 'Home', 'just_do' => true],
            ['do' => 'tv_text', 'target' => 'roku:6', 'text' => 'hi', 'just_do' => true],
            ['do' => 'tv_launch', 'target' => 'roku:6', 'app' => 'News', 'just_do' => true],
            ['do' => 'tv_install', 'target' => 'roku:6', 'app_id' => '12', 'just_do' => true],
            ['do' => 'tv_input', 'target' => 'roku:6', 'params' => ['contentId' => 'x'], 'just_do' => true],
            ['do' => 'tv_search', 'target' => 'roku:6', 'keyword' => 'news', 'just_do' => true],
            ['do' => 'tv_tune', 'target' => 'android_tv:3', 'channel' => '5', 'just_do' => true],
            ['do' => 'tv_tune', 'target' => 'roku:6', 'channel' => '5.1', 'just_do' => true],
            ['do' => 'wake_read', 'what' => 'apps', 'target' => 'roku:6'],
            ['do' => 'wake_read', 'what' => 'settings'],
            ['do' => 'wake', 'target' => 'roku:6', 'action' => 'off', 'just_do' => true],
        ];
        $saved = Steps::clean($steps, $known);
        self::assertSame('tv_tune', $saved[6]['do']);
        $rokuTune = Actions::clean(['do' => 'tv_tune', 'target' => 'roku:6', 'channel' => '5.1'], $known);
        self::assertSame('roku:6', $rokuTune['target']);
        self::assertSame('5.1', $rokuTune['channel']);
        try {
            Actions::clean(['do' => 'wake_settings', 'base_url' => 'http://other.lan:9000'], $known);
            self::fail('wake_settings');
        } catch (ValidationException $e) {
            self::assertStringContainsString('That step is not known', implode(' ', $e->fields()) . $e->getMessage());
        }
        try {
            (new Actions($this->db(), new Clock('UTC'), $hub))->run(1, ['do' => 'legacy_tv'], 'test');
            self::fail('legacy_tv');
        } catch (\RuntimeException $e) {
            self::assertSame('This automation cannot do "legacy_tv". That step is not known.', $e->getMessage());
        }
        $act = new Actions($this->db(), new Clock('UTC'), $hub);
        $settings = null;
        foreach ($saved as $step) {
            $answer = $act->run(1, $step, 'test');
            if (($step['what'] ?? '') === 'settings') {
                $settings = $answer;
            }
        }
        $paths = array_column($calls, 1);
        self::assertContains('/api/v1/rokus/6/key', $paths);
        self::assertContains('/api/v1/rokus/6/text', $paths);
        self::assertContains('/api/v1/rokus/6/launch', $paths);
        self::assertContains('/api/v1/rokus/6/install', $paths);
        self::assertContains('/api/v1/rokus/6/input', $paths);
        self::assertContains('/api/v1/rokus/6/search', $paths);
        self::assertContains('/api/v1/rokus/6/tune', $paths);
        self::assertContains('/api/v1/android-tvs/3/key', $paths);
        self::assertContains('/api/v1/rokus/6/power', $paths);
        self::assertIsArray($settings);
        self::assertSame(['base_url', 'configured'], array_keys($settings));
        self::assertSame('http://hub.lan:9000', $settings['base_url']);
        self::assertTrue($settings['configured']);
        self::assertArrayNotHasKey('token_hint', $settings);
        self::assertStringNotContainsString('wake-token', (string) json_encode($settings));
    }

    public function testARokuTuneFailureKeepsTheHubMessage(): void
    {
        Config::overlay('APP_SECRET', 'unit-test-app-secret-value');
        $db = $this->db();
        $settings = new WakeHubSettings($db);
        $settings->save(1, ['base_url' => 'http://hub.lan:9000', 'token' => 'wake-token-not-in-the-clear-99']);
        $hub = new WakeHubService($db, new AuditLog($db), $settings, static function (string $method, string $url): array {
            $path = (string) parse_url($url, PHP_URL_PATH);
            if ($path === '/api/v1/rokus/7/tune') {
                return ['status' => 400, 'body' => '{"error":{"code":"invalid","message":"This device cannot tune channels"}}'];
            }

            return ['status' => 404, 'body' => '{"error":{"code":"not_found","message":"missing"}}'];
        });
        try {
            (new Actions($db, new Clock('UTC'), $hub))->run(1, ['do' => 'tv_tune', 'target' => 'roku:7', 'channel' => '5', 'just_do' => true], 'test');
            self::fail('a Roku without a tuner must keep the hub message');
        } catch (WakeHubException $e) {
            self::assertSame('This device cannot tune channels', $e->getMessage());
        }
    }

    public function testMediaFactUsesThePluginNameWhenTheStateIsEmpty(): void
    {
        $calls = [];
        [, $hub] = $this->ready($calls, ['state' => '', 'plugin' => ['name' => 'Live TV', 'id' => 'tvinput.dtv']]);
        $readings = new AlertReadings($this->db(), $hub, 1, false);
        $media = $readings->now('wake|roku:6|media');
        self::assertSame('Live TV', $media['text'] ?? null);
        self::assertNotSame('Array', $media['text'] ?? null);

        [, $blank] = $this->ready($calls, ['state' => '', 'plugin' => ['id' => 'tvinput.dtv']]);
        self::assertNull((new AlertReadings($this->db(), $blank, 1, false))->now('wake|roku:6|media'));
    }

    public function testTurningATvOffAsksOnceAndRuns(): void
    {
        $calls = [];
        [$known, $hub] = $this->ready($calls);
        foreach ([['do' => 'tv_key', 'target' => 'roku:6', 'key' => 'PowerOff'], ['do' => 'wake', 'target' => 'roku:6', 'action' => 'off']] as $step) {
            $saved = Actions::clean($step, $known);
            self::assertArrayNotHasKey('confirm', $saved);
            self::assertTrue(Actions::asks($saved));
            (new Actions($this->db(), new Clock('UTC'), $hub))->run(1, $saved, 'test');
        }
        self::assertContains('/api/v1/rokus/6/key', array_column($calls, 1));
        self::assertContains('/api/v1/rokus/6/power', array_column($calls, 1));
        Actions::clean(['do' => 'tv_key', 'target' => 'samsung:2', 'key' => 'KEY_POWEROFF'], $known);
        Actions::clean(['do' => 'tv_key', 'target' => 'android_tv:3', 'keys' => 'Home,Sleep'], $known);
    }

    public function testTvFactsReadPowerAppAndMedia(): void
    {
        $calls = [];
        [, $hub] = $this->ready($calls);
        $readings = new AlertReadings($this->db(), $hub, 1, false);
        $state = $readings->now('wake|roku:6|state');
        self::assertSame('Standby', $state['text'] ?? null);
        $app = $readings->now('wake|roku:6|app');
        self::assertSame('Cinema', $app['text'] ?? null);
        $media = $readings->now('wake|roku:6|media');
        self::assertSame('play', $media['text'] ?? null);
        $android = $readings->now('wake|android_tv:3|app');
        self::assertSame('YouTube', $android['text'] ?? null);
    }

    public function testVolumeAndMembershipAreAutomationReadsAndWrites(): void
    {
        $calls = [];
        [$known, $hub] = $this->ready($calls);
        $saved = Actions::clean(['do' => 'tv_volume', 'target' => 'roku:6', 'action' => 'up', 'just_do' => true], $known);
        self::assertSame('tv_volume', $saved['do']);
        $read = Actions::clean(['do' => 'wake_read', 'what' => 'volume', 'target' => 'roku:6'], $known);
        self::assertSame('volume', $read['what']);
        $members = Actions::clean(['do' => 'wake_read', 'what' => 'membership', 'tag' => 'office'], $known);
        self::assertSame('membership', $members['what']);
        $act = new Actions($this->db(), new Clock('UTC'), $hub);
        $volume = $act->run(1, $read, 'test');
        self::assertSame(18, $volume['volume']);
        self::assertFalse($volume['mute']);
        $listed = $act->run(1, $members, 'test');
        self::assertSame('office', $listed['tag']);
        $act->run(1, $saved, 'test');
        self::assertContains('/api/v1/rokus/6/key', array_column($calls, 1));
        $readings = new AlertReadings($this->db(), $hub, 1, false);
        self::assertSame(18.0, $readings->now('wake|roku:6|volume')['value'] ?? null);
        self::assertSame('Unmuted', $readings->now('wake|roku:6|mute')['text'] ?? null);
    }

    /**
     * @param list<array{0: string, 1: string, 2: ?string}> $calls
     * @param array<string, mixed> $media
     * @return array{0: Known, 1: WakeHubService}
     */
    private function ready(array &$calls, array $media = ['state' => 'play', 'plugin' => 'Cinema']): array
    {
        Config::overlay('APP_SECRET', 'unit-test-app-secret-value');
        $db = $this->db();
        $settings = new WakeHubSettings($db);
        $settings->save(1, ['base_url' => 'http://hub.lan:9000', 'token' => 'wake-token-not-in-the-clear-99']);
        $hub = new WakeHubService($db, new AuditLog($db), $settings, function (string $method, string $url, ?string $body) use (&$calls, $media): array {
            $path = (string) parse_url($url, PHP_URL_PATH);
            $calls[] = [$method, $path, $body];
            $ok = static fn (array $row): array => ['status' => 200, 'body' => json_encode($row, JSON_THROW_ON_ERROR)];
            return match ($path) {
                '/api/v1/rokus/6/apps' => $ok(['roku_id' => 6, 'apps' => [['id' => '12', 'name' => 'News']]]),
                '/api/v1/rokus/6/key', '/api/v1/rokus/6/text', '/api/v1/rokus/6/launch', '/api/v1/rokus/6/install', '/api/v1/rokus/6/input', '/api/v1/rokus/6/search', '/api/v1/rokus/6/tune' => $ok(['roku_id' => 6, 'ok' => true]),
                '/api/v1/rokus/6/device-info' => $ok(['roku_id' => 6, 'is_tv' => true]),
                '/api/v1/rokus/6/power' => $ok(['roku_id' => 6, 'ok' => true]),
                '/api/v1/rokus/6/status' => $ok(['roku_id' => 6, 'on' => false, 'power_state' => 'Standby', 'volume' => 18, 'mute' => false]),
                '/api/v1/devices' => ['status' => 200, 'body' => '[{"id":2,"name":"Desk","host":"10.0.0.4","enabled":true,"tags":["office"]}]'],
                '/api/v1/rokus' => ['status' => 200, 'body' => '[{"id":6,"name":"Bedroom TV","host":"192.168.0.50","tags":["office"]}]'],
                '/api/v1/salvos' => ['status' => 200, 'body' => '[]'],
                '/api/v1/tags' => ['status' => 200, 'body' => '["office"]'],
                '/api/v1/rokus/6/active-app' => $ok(['roku_id' => 6, 'app' => ['id' => '12', 'name' => 'Cinema']]),
                '/api/v1/rokus/6/media' => $ok(['roku_id' => 6] + $media),
                '/api/v1/android-tvs/3/status' => $ok(['android_tv_id' => 3, 'on' => true, 'app' => 'YouTube']),
                '/api/v1/android-tvs/3/key' => $ok(['android_tv_id' => 3, 'ok' => true]),
                default => ['status' => 404, 'body' => '{"error":{"code":"not_found","message":"missing"}}'],
            };
        });
        $known = new Known($db, 1, null, static fn (string $scope): bool => str_starts_with($scope, 'wakehub:'));

        return [$known, $hub];
    }

    private function db(): Database
    {
        return new WakePrefMemory();
    }
}
