<?php

declare(strict_types=1);

namespace Dashboard\Tests\Unit;

use Dashboard\Api\V1\Scope;
use Dashboard\Support\ValidationException;
use Dashboard\WakeHub\WakeHubException;
use Dashboard\WakeHub\WakeHubRemote;
use Dashboard\WakeHub\WakeHubTarget;
use PHPUnit\Framework\TestCase;

final class WakeHubRemoteTest extends TestCase
{
    public function testSamsungAndAndroidTvTargetsParse(): void
    {
        $samsung = WakeHubTarget::parse('samsung:2');
        self::assertSame('samsung', $samsung->kind);
        self::assertSame(2, $samsung->id);
        self::assertSame('samsung:2', $samsung->ref);
        $tv = WakeHubTarget::parse('android_tv:3');
        self::assertSame('android_tv', $tv->kind);
        self::assertSame('android_tv:3', $tv->ref);
        try {
            WakeHubTarget::parse('samsung:0');
            self::fail('zero is not a target');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('device_id', $e->fields());
        }
    }

    public function testAllowlistsMatchWakeHub(): void
    {
        self::assertSame('Home', WakeHubRemote::key('roku', 'Home'));
        self::assertSame('Lit_ ', WakeHubRemote::key('roku', 'Lit_ '));
        self::assertSame('Select', WakeHubRemote::key('android_tv', 'KEYCODE_DPAD_CENTER'));
        self::assertSame('KEY_VOLUP', WakeHubRemote::key('samsung', 'KEY_VOLUP'));
        self::assertSame('12', WakeHubRemote::rokuAppId('12'));
        self::assertSame('dev', WakeHubRemote::rokuAppId('dev'));
        self::assertSame('com.example.app', WakeHubRemote::androidLaunch('com.example.app'));
        self::assertSame('nflx://title', WakeHubRemote::androidLaunch('nflx://title'));
        self::assertSame('ABC123', WakeHubRemote::pairCode('abc123'));
        foreach ([
            static fn () => WakeHubRemote::key('roku', 'Nope'),
            static fn () => WakeHubRemote::key('samsung', 'KEY_volup'),
            static fn () => WakeHubRemote::rokuAppId('netflix'),
            static fn () => WakeHubRemote::androidLaunch('not a package'),
            static fn () => WakeHubRemote::text('roku', str_repeat('a', 201)),
            static fn () => WakeHubRemote::pairCode('xyz'),
        ] as $bad) {
            try {
                $bad();
                self::fail('expected a rejection');
            } catch (ValidationException $e) {
                self::assertNotSame([], $e->fields());
            }
        }
    }

    public function testOffKeysNeedAnExplicitConfirm(): void
    {
        try {
            WakeHubRemote::keys('roku', ['key' => 'PowerOff']);
            self::fail('PowerOff needs confirm');
        } catch (WakeHubException $e) {
            self::assertSame('confirmation_required', $e->codeName);
        }
        $ok = WakeHubRemote::keys('roku', ['key' => 'PowerOff', 'confirm' => true]);
        self::assertTrue($ok['confirm']);
        self::assertSame(['PowerOff'], $ok['keys']);
        $plain = WakeHubRemote::keys('roku', ['key' => 'Home']);
        self::assertFalse($plain['confirm']);
        try {
            WakeHubRemote::keys('android_tv', ['keys' => ['Home', 'Sleep'], 'confirm' => false]);
            self::fail('Sleep needs confirm');
        } catch (WakeHubException $e) {
            self::assertSame('confirmation_required', $e->codeName);
        }
        try {
            WakeHubRemote::keys('samsung', ['key' => 'KEY_POWEROFF']);
            self::fail('KEY_POWEROFF needs confirm');
        } catch (WakeHubException $e) {
            self::assertSame('confirmation_required', $e->codeName);
        }
    }

    public function testIconProxyCapsAndChecksTheImage(): void
    {
        $png = "\x89PNG\r\n\x1A\n" . str_repeat('a', 8);
        $ok = WakeHubRemote::icon([
            'app_id' => '12',
            'content_type' => 'image/png',
            'data_base64' => base64_encode($png),
        ]);
        self::assertSame('image/png', $ok['content_type']);
        self::assertSame(strlen($png), $ok['size']);
        try {
            WakeHubRemote::icon([
                'app_id' => '12',
                'content_type' => 'text/html',
                'data_base64' => base64_encode($png),
            ]);
            self::fail('html is not an icon');
        } catch (WakeHubException $e) {
            self::assertSame(502, $e->status);
        }
        try {
            WakeHubRemote::icon([
                'app_id' => '12',
                'content_type' => 'image/png',
                'data_base64' => base64_encode("\x89PNG\r\n\x1A\n" . str_repeat('a', 262145)),
            ]);
            self::fail('oversized icon');
        } catch (WakeHubException $e) {
            self::assertStringContainsString('size cap', $e->getMessage());
        }
        try {
            WakeHubRemote::icon([
                'app_id' => '12',
                'content_type' => 'image/png',
                'data_base64' => base64_encode('not-an-image'),
            ]);
            self::fail('magic bytes');
        } catch (WakeHubException $e) {
            self::assertSame('wakehub_invalid', $e->codeName);
        }
    }

    public function testOlderHubMapsToTheUpdateMessage(): void
    {
        $missing = new WakeHubException('missing', 'not_found', 404, ['hub_status' => 404]);
        self::assertTrue(WakeHubRemote::older($missing));
        $gone = WakeHubRemote::missing();
        self::assertSame('Update Wake Hub to use this.', $gone->getMessage());
        self::assertSame('wakehub_update', $gone->codeName);
        self::assertFalse(WakeHubRemote::older(new WakeHubException('no', 'wakehub_error', 500, ['hub_status' => 500])));
    }

    public function testWakeHubMetricsStayOnTheWakeHubScope(): void
    {
        $required = Scope::forPath('/api/v1/wakehub/devices/4/metrics', false);
        self::assertSame(['metrics:read', 'wakehub:read'], $required);
        self::assertTrue(Scope::allowsRequired(['metrics:read'], $required));
        self::assertTrue(Scope::allowsRequired(['wakehub:read'], $required));
        self::assertFalse(Scope::allowsRequired(['todos:read'], $required));
        self::assertSame('metrics:read', Scope::forPath('/api/v1/metrics/4', false));
        self::assertSame('wakehub:write', Scope::forPath('/api/v1/wakehub/salvos/metrics/run', true));
    }

    public function testAppNamesResolveAndChannelsStayShort(): void
    {
        $apps = [
            ['id' => '12', 'name' => 'News'],
            ['id' => '13', 'name' => 'News Hour'],
            ['id' => '99', 'name' => 'Cinema'],
        ];
        self::assertSame('99', WakeHubRemote::resolveApp('roku', $apps, 'cinema'));
        self::assertSame('12', WakeHubRemote::resolveApp('roku', $apps, 'News'));
        try {
            WakeHubRemote::resolveApp('roku', $apps, 'New');
            self::fail('ambiguous');
        } catch (ValidationException $e) {
            self::assertStringContainsString('Several apps match', implode(' ', $e->fields()));
        }
        try {
            WakeHubRemote::resolveApp('roku', $apps, 'Nope');
            self::fail('missing');
        } catch (ValidationException $e) {
            self::assertStringContainsString('No app named', implode(' ', $e->fields()));
        }
        self::assertSame('5.1', WakeHubRemote::channel('5.1'));
        try {
            WakeHubRemote::tuneKeys('roku', '5.1');
            self::fail('roku tune');
        } catch (ValidationException $e) {
            self::assertSame('This device cannot tune channels', implode(' ', $e->fields()));
        }
        $cannot = new WakeHubException('This device cannot tune channels', 'invalid', 400, ['hub_status' => 400]);
        self::assertFalse(WakeHubRemote::rokuTuneOlder($cannot));
        $gone = new WakeHubException('Not Found', 'wakehub_error', 404, ['hub_status' => 404]);
        self::assertTrue(WakeHubRemote::rokuTuneOlder($gone));
        self::assertSame('Update Wake Hub to tune channels on Roku.', WakeHubRemote::rokuTuneMissing()->getMessage());
        $unknown = new WakeHubException('Unknown action', 'invalid', 400, ['hub_status' => 400]);
        self::assertTrue(WakeHubRemote::rokuTuneOlder($unknown));
        self::assertSame(['5', 'Enter'], WakeHubRemote::tuneKeys('android_tv', '5'));
        self::assertSame([], WakeHubRemote::tuneKeys('android_tv', '5.1'));
        self::assertSame(['KEY_5', 'KEY_MINUS', 'KEY_1', 'KEY_ENTER'], WakeHubRemote::tuneKeys('samsung', '5.1'));
        try {
            WakeHubRemote::channel('5.1.2');
            self::fail('pattern');
        } catch (ValidationException $e) {
            self::assertNotSame([], $e->fields());
        }
    }
}
