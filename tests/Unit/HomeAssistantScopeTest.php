<?php

declare(strict_types=1);

namespace Dashboard\Tests\Unit;

use Dashboard\Api\V1\ApiRunner;
use Dashboard\Api\V1\Scope;
use Dashboard\Auth\ApiTokenService;
use Dashboard\Auth\OAuthRules;
use Dashboard\Support\ValidationException;
use PHPUnit\Framework\TestCase;

final class HomeAssistantScopeTest extends TestCase
{
    public function testItIsGrantedOnlyByName(): void
    {
        self::assertSame('homeassistant:read', Scope::forPath('/api/v1/homeassistant/states', false));
        self::assertSame('homeassistant:read', Scope::forPath('/api/v1/homeassistant/summary', false));
        self::assertSame('homeassistant:write', Scope::forPath('/api/v1/homeassistant/call', true));
        self::assertSame('home:read', Scope::forPath('/api/v1/home/briefing', false));
        foreach (['read', 'write', '*'] as $broad) {
            self::assertFalse(Scope::allows(Scope::normalize([$broad]), 'homeassistant:read'), $broad);
        }
        self::assertFalse(Scope::allows(['home:write'], 'homeassistant:write'));
        self::assertTrue(Scope::allows(['homeassistant:write'], 'homeassistant:read'));
        self::assertSame('home_assistant', ApiRunner::entityFromPath('/api/v1/homeassistant/calendars'));
    }

    public function testOnlyAnAdminCanGrantIt(): void
    {
        self::assertNotContains('homeassistant:write', OAuthRules::known(false));
        self::assertContains('homeassistant:write', OAuthRules::known(true));
        self::assertSame(['todos:read'], OAuthRules::withoutAdminOnly(['todos:read', 'homeassistant:read'], false));
        ApiTokenService::assertAssignable(['homeassistant:write'], true);
        $this->expectException(ValidationException::class);
        ApiTokenService::assertAssignable(['homeassistant:write'], false);
    }
}
