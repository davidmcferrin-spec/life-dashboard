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
            ['do' => 'tv_tune', 'target' => 'roku:6', 'channel' => '5', 'just_do' => true],
            ['do' => 'wake_read', 'what' => 'apps', 'target' => 'roku:6'],
            ['do' => 'wake', 'target' => 'roku:6', 'action' => 'off', 'confirm' => true, 'just_do' => true],
        ];
        $saved = Steps::clean($steps, $known);
        self::assertSame('tv_tune', $saved[6]['do']);
        $act = new Actions($this->db(), new Clock('UTC'), $hub);
        foreach ($saved as $step) {
            $act->run(1, $step, 'test');
        }
        $paths = array_column($calls, 1);
        self::assertContains('/api/v1/rokus/6/key', $paths);
        self::assertContains('/api/v1/rokus/6/text', $paths);
        self::assertContains('/api/v1/rokus/6/launch', $paths);
        self::assertContains('/api/v1/rokus/6/install', $paths);
        self::assertContains('/api/v1/rokus/6/input', $paths);
        self::assertContains('/api/v1/rokus/6/search', $paths);
        self::assertContains('/api/v1/rokus/6/power', $paths);
    }

    public function testPowerKeysNeedConfirmOnSave(): void
    {
        $calls = [];
        [$known] = $this->ready($calls);
        try {
            Actions::clean(['do' => 'tv_key', 'target' => 'roku:6', 'key' => 'PowerOff'], $known);
            self::fail('PowerOff without confirm');
        } catch (ValidationException $e) {
            self::assertStringContainsString('confirm', strtolower(implode(' ', $e->fields()) . $e->getMessage()));
        }
        $saved = Actions::clean(['do' => 'tv_key', 'target' => 'roku:6', 'key' => 'PowerOff', 'confirm' => true], $known);
        self::assertTrue($saved['confirm']);
        try {
            Actions::clean(['do' => 'wake', 'target' => 'roku:6', 'action' => 'off'], $known);
            self::fail('TV off without confirm');
        } catch (ValidationException $e) {
            self::assertStringContainsString('confirm', strtolower(implode(' ', $e->fields()) . $e->getMessage()));
        }
        try {
            Actions::clean(['do' => 'tv_key', 'target' => 'samsung:2', 'key' => 'KEY_POWER'], $known);
            self::fail('KEY_POWER');
        } catch (ValidationException $e) {
            self::assertNotSame('', $e->getMessage() . implode(' ', $e->fields()));
        }
        try {
            Actions::clean(['do' => 'tv_key', 'target' => 'android_tv:3', 'keys' => 'Home,Sleep'], $known);
            self::fail('Sleep');
        } catch (ValidationException $e) {
            self::assertNotSame('', $e->getMessage() . implode(' ', $e->fields()));
        }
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

    /**
     * @param list<array{0: string, 1: string, 2: ?string}> $calls
     * @return array{0: Known, 1: WakeHubService}
     */
    private function ready(array &$calls): array
    {
        Config::overlay('APP_SECRET', 'unit-test-app-secret-value');
        $db = $this->db();
        $settings = new WakeHubSettings($db);
        $settings->save(1, ['base_url' => 'http://hub.lan:9000', 'token' => 'wake-token-not-in-the-clear-99']);
        $hub = new WakeHubService($db, new AuditLog($db), $settings, function (string $method, string $url, ?string $body) use (&$calls): array {
            $path = (string) parse_url($url, PHP_URL_PATH);
            $calls[] = [$method, $path, $body];
            $ok = static fn (array $row): array => ['status' => 200, 'body' => json_encode($row, JSON_THROW_ON_ERROR)];
            return match ($path) {
                '/api/v1/rokus/6/apps' => $ok(['roku_id' => 6, 'apps' => [['id' => '12', 'name' => 'News']]]),
                '/api/v1/rokus/6/key', '/api/v1/rokus/6/text', '/api/v1/rokus/6/launch', '/api/v1/rokus/6/install', '/api/v1/rokus/6/input', '/api/v1/rokus/6/search' => $ok(['roku_id' => 6, 'ok' => true]),
                '/api/v1/rokus/6/device-info' => $ok(['roku_id' => 6, 'is_tv' => true]),
                '/api/v1/rokus/6/power' => $ok(['roku_id' => 6, 'ok' => true]),
                '/api/v1/rokus/6/status' => $ok(['roku_id' => 6, 'on' => false, 'power_state' => 'Standby']),
                '/api/v1/rokus/6/active-app' => $ok(['roku_id' => 6, 'app' => ['id' => '12', 'name' => 'Cinema']]),
                '/api/v1/rokus/6/media' => $ok(['roku_id' => 6, 'state' => 'play', 'plugin' => 'Cinema']),
                '/api/v1/android-tvs/3/status' => $ok(['android_tv_id' => 3, 'on' => true, 'app' => 'YouTube']),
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
