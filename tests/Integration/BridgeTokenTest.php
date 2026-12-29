<?php

declare(strict_types=1);

namespace Dashboard\Tests\Integration;

use Dashboard\Auth\ApiTokenService;
use Dashboard\Config;
use Dashboard\Health\BridgeToken;
use Dashboard\Settings\SystemSettingsRepository;

final class BridgeTokenTest extends PgsqlTestCase
{
    private int $user;

    private ApiTokenService $tokens;

    private BridgeToken $bridge;

    protected function setUp(): void
    {
        parent::setUp();
        $this->migrate();
        Config::overlay('APP_SECRET', 'unit-test-app-secret-value');
        $this->db->execute("INSERT INTO users (username, email, password_hash, is_admin) VALUES ('ada', 'a@x', 'h', 1)");
        $this->user = (int) $this->db->lastInsertId();
        $this->tokens = new ApiTokenService($this->db);
        $this->bridge = new BridgeToken($this->db, $this->tokens);
    }

    protected function tearDown(): void
    {
        Config::overlay('APP_SECRET', null);
        parent::tearDown();
    }

    public function testAnOlderPhoneTokenGainsTheNewScopesAndStaysTheSameToken(): void
    {
        $old = $this->tokens->create($this->user, BridgeToken::NAME, ['health:write', 'timers:read', 'timers:write']);
        $other = $this->tokens->create($this->user, 'desk', ['todos:read']);
        (new SystemSettingsRepository($this->db))->setJson('health_bridge', ['token_id' => (int) $old['id']], $this->user);

        self::assertSame(['notifications:read', 'notifications:write', 'phone:write'], $this->bridge->keepCurrent());
        self::assertEqualsCanonicalizing(BridgeToken::SCOPES, $this->tokens->get($this->user, (int) $old['id'])['scopes']);
        self::assertSame((int) $old['id'], (int) ($this->tokens->authenticate((string) $old['token'])['id'] ?? 0));
        self::assertSame(['todos:read'], $this->tokens->get($this->user, (int) $other['id'])['scopes']);
        self::assertSame(1, (int) $this->db->fetchScalar("SELECT COUNT(*) FROM audit_events WHERE resource = ?", ['api_token/' . $old['id']]));
        self::assertSame([], $this->bridge->keepCurrent());
    }

    public function testAScopeTakenOffByHandStaysOffAndARevokedTokenIsLeftAlone(): void
    {
        self::assertSame([], $this->bridge->keepCurrent());
        $id = (int) $this->bridge->mint($this->user)['id'];
        $this->tokens->update($this->user, $id, BridgeToken::NAME, ['health:write']);
        self::assertSame([], $this->bridge->keepCurrent());
        self::assertNotContains('timers:write', $this->tokens->get($this->user, $id)['scopes']);

        (new SystemSettingsRepository($this->db))->setJson('health_bridge', ['token_id' => $id], $this->user);
        $this->tokens->revoke($this->user, $id);
        self::assertSame([], $this->bridge->keepCurrent());
    }
}
