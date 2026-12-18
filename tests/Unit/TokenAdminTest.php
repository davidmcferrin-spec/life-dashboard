<?php

declare(strict_types=1);

namespace Dashboard\Tests\Unit;

use Dashboard\Api\V1\ApiRunner;
use Dashboard\Api\V1\Scope;
use PHPUnit\Framework\TestCase;

final class TokenAdminTest extends TestCase
{
    public function testTokenChangeDetailKeepsTheNameAndDropsTheSecret(): void
    {
        $detail = ApiRunner::tokenChangeDetail([
            'deleted' => true,
            'previous_name' => 'Claude',
            'previous_scopes' => ['*', 'system:read'],
            'token' => [
                'id' => 7,
                'name' => 'Household',
                'prefix' => 'ld_abc',
                'scopes' => ['reddit:read', 'reddit:write', 'system:deploy'],
                'token' => 'ld_' . str_repeat('ab', 24),
                'token_hash' => str_repeat('c', 64),
            ],
        ]);
        self::assertSame(7, $detail['token_id']);
        self::assertSame('Household', $detail['token_name']);
        self::assertSame(['reddit:read', 'reddit:write', 'system:deploy'], $detail['scopes']);
        self::assertSame('Claude', $detail['previous_name']);
        self::assertSame(['*', 'system:read'], $detail['previous_scopes']);
        self::assertTrue($detail['deleted']);
        $encoded = json_encode($detail, JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('ld_ab', $encoded);
        self::assertStringNotContainsString(str_repeat('c', 16), $encoded);
    }

    public function testTokenRoutesStayOnTheBrowserSession(): void
    {
        self::assertTrue(Scope::sessionOnly('/api/v1/tokens/4/update'));
        self::assertTrue(Scope::sessionOnly('/api/v1/tokens/4/delete'));
        self::assertTrue(Scope::sessionOnly('/api/v1/tokens/4/revoke'));
    }

    public function testAgentScopesStayExplicitOnCreateAndUpdatePayloads(): void
    {
        self::assertSame(['agents:read'], Scope::normalize(['agents:read']));
        self::assertSame(['agents:write'], Scope::normalize(['agents:write']));
        self::assertSame(['*', 'agents:read', 'agents:write'], Scope::normalize(['*', 'agents:read', 'agents:write']));
        self::assertNotContains('agents:read', Scope::normalize(['*']));
        self::assertNotContains('agents:write', Scope::normalize(['read']));
        self::assertNotContains('agents:write', Scope::normalize(['write']));
        $withRead = Scope::normalize(['read', 'agents:write']);
        self::assertContains('agents:write', $withRead);
        self::assertNotContains('agents:read', $withRead);
        self::assertNotContains('*', $withRead);

        $detail = ApiRunner::tokenChangeDetail([
            'previous_name' => 'Coder',
            'previous_scopes' => ['*', 'agents:read'],
            'token' => [
                'id' => 4,
                'name' => 'Coder',
                'scopes' => ['*', 'agents:write'],
                'token' => 'ld_' . str_repeat('ab', 24),
            ],
        ]);
        self::assertSame(['*', 'agents:write'], $detail['scopes']);
        self::assertSame(['*', 'agents:read'], $detail['previous_scopes']);
        self::assertStringNotContainsString('ld_ab', json_encode($detail, JSON_THROW_ON_ERROR));
    }
}
