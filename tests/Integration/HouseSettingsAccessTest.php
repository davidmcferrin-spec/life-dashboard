<?php

declare(strict_types=1);

namespace Dashboard\Tests\Integration;

use Dashboard\Api\V1\ApiV1;
use Dashboard\Auth\Auth;
use Dashboard\Config;
use Dashboard\Home\HomeSettings;
use Dashboard\Router\Router;
use Dashboard\Support\CapturedResponse;
use Dashboard\Support\ForbiddenException;
use Dashboard\Support\ValidationException;
use Dashboard\Tracking\Services;

final class HouseSettingsAccessTest extends PgsqlTestCase
{
    private int $admin;

    private int $member;

    private Services $svc;

    private string $sessionDir = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->migrate();
        Config::overlay('APP_SECRET', 'unit-test-app-secret-value');
        $this->db->execute("INSERT INTO users (username, email, password_hash, is_admin) VALUES ('ada', 'ada@x', 'h', 1)");
        $this->admin = (int) $this->db->lastInsertId();
        $this->db->execute("INSERT INTO users (username, email, password_hash, is_admin) VALUES ('bob', 'bob@x', 'h', 0)");
        $this->member = (int) $this->db->lastInsertId();
        $this->svc = Services::fromDatabase($this->db);
        (new HomeSettings($this->db))->save([
            'base_url' => 'http://ha.lan:8123',
            'api_secret' => 'home-token-not-in-the-clear-99',
        ], $this->admin);
        $this->httpHelpers();
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        $this->sessionDir = sys_get_temp_dir() . '/lifedash-house-' . bin2hex(random_bytes(4));
        mkdir($this->sessionDir);
        ini_set('session.save_path', $this->sessionDir);
        ini_set('session.use_cookies', '0');
        ini_set('session.use_only_cookies', '1');
        ini_set('session.cache_limiter', '');
        putenv('LIFEDASH_TEST_CAPTURE=1');
    }

    protected function tearDown(): void
    {
        Config::overlay('APP_SECRET', null);
        putenv('LIFEDASH_TEST_CAPTURE');
        unset($_SERVER['HTTP_AUTHORIZATION'], $_SERVER['HTTP_X_LIFEDASH_TOOL'], $_SERVER['HTTP_X_CSRF_TOKEN'], $_SERVER['REQUEST_URI'], $_SERVER['REQUEST_METHOD'], $_GET);
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        if ($this->sessionDir !== '' && is_dir($this->sessionDir)) {
            foreach (glob($this->sessionDir . '/*') ?: [] as $file) {
                unlink($file);
            }
            rmdir($this->sessionDir);
        }
        parent::tearDown();
    }

    public function testANonAdminSessionCannotSaveHouseSettings(): void
    {
        $this->signIn($this->member);
        $saved = $this->dispatchSession('POST', '/api/v1/settings/tool/house');
        self::assertSame(403, $saved->status);
        self::assertSame('http://ha.lan:8123', (new HomeSettings($this->db))->view()['base_url']);
        self::assertNotNull((new HomeSettings($this->db))->connection());
    }

    public function testASystemReadTokenCannotSaveHouseSettings(): void
    {
        $token = $this->svc->tokens->create($this->admin, 'system', ['system:read'], null, true);
        $saved = $this->dispatchBearer((string) $token['token'], 'POST', '/api/v1/settings/tool/house');
        self::assertSame(403, $saved->status);
        self::assertStringContainsString('homeassistant:write', (string) ($saved->payload['error'] ?? ''));
        self::assertSame('http://ha.lan:8123', (new HomeSettings($this->db))->view()['base_url']);
    }

    public function testAnOriginChangeWithoutATokenIsRejectedAndAPathChangeKeepsIt(): void
    {
        $settings = new HomeSettings($this->db);
        try {
            $settings->save(['base_url' => 'http://other.lan:8123'], $this->admin);
            self::fail('An origin change without a token was saved.');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('api_secret', $e->fields());
        }
        self::assertSame('http://ha.lan:8123', $settings->view()['base_url']);
        self::assertSame('home-token-not-in-the-clear-99', $settings->connection()['token'] ?? null);

        $settings->save(['base_url' => 'http://ha.lan:8123/lovelace'], $this->admin);
        self::assertSame('http://ha.lan:8123/lovelace', $settings->view()['base_url']);
        self::assertSame('home-token-not-in-the-clear-99', $settings->connection()['token'] ?? null);
    }

    public function testClearingTheAddressDoesNotStoreANewlySubmittedToken(): void
    {
        $settings = new HomeSettings($this->db);
        $settings->save([
            'base_url' => '',
            'api_secret' => 'replacement-token-not-in-the-clear-77',
        ], $this->admin);
        self::assertSame('', $settings->view()['base_url']);
        self::assertFalse($settings->view()['configured']);
        self::assertNull($settings->connection());
        self::assertSame('', $settings->view()['secret_hint']);
    }

    public function testANonAdminCannotReadHouseSettingsEither(): void
    {
        $this->expectException(ForbiddenException::class);
        (new \Dashboard\Settings\ToolSettings($this->db))->get($this->member, 'house');
    }

    private function signIn(int $userId): void
    {
        initAppSession();
        $_SESSION['dashboard_user_id'] = $userId;
        $_SESSION['dashboard_session_hash'] = hash_hmac('sha256', (string) $userId, Config::get('APP_SECRET'));
        $_SESSION['csrf_token'] = 'house-csrf';
        $_SERVER['HTTP_X_CSRF_TOKEN'] = 'house-csrf';
        $_SERVER['HTTP_ACCEPT'] = 'application/json';
        unset($_SERVER['HTTP_AUTHORIZATION']);
    }

    private function dispatchSession(string $method, string $uri): CapturedResponse
    {
        $_SERVER['REQUEST_URI'] = $uri;
        $_SERVER['REQUEST_METHOD'] = $method;
        $_GET = [];
        try {
            $router = new Router();
            (new ApiV1(new Auth($this->db), $this->svc))->register($router);
            $router->dispatch();
            self::fail('The route did not return JSON for ' . $uri);
        } catch (CapturedResponse $response) {
            return $response;
        }
    }

    private function dispatchBearer(string $token, string $method, string $uri): CapturedResponse
    {
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $token;
        $_SERVER['HTTP_X_LIFEDASH_TOOL'] = 'house_test';
        $_SERVER['REQUEST_URI'] = $uri;
        $_SERVER['REQUEST_METHOD'] = $method;
        $_GET = [];
        try {
            $router = new Router();
            (new ApiV1(new Auth($this->db), $this->svc))->register($router);
            $router->dispatch();
            self::fail('The route did not return JSON for ' . $uri);
        } catch (CapturedResponse $response) {
            return $response;
        }
    }

    private function httpHelpers(): void
    {
        if (!function_exists('initAppSession')) {
            eval('namespace { function initAppSession(): void { if (session_status() !== PHP_SESSION_ACTIVE) { session_name("dashboard_sess_test"); session_start(); } } }');
        }
        if (function_exists('validateCsrf')) {
            return;
        }
        $src = (string) file_get_contents(ROOT_DIR . '/bootstrap.php');
        $start = strpos($src, 'function requestCsrfToken(): string');
        self::assertNotFalse($start);
        eval('namespace { use Dashboard\\Config; ' . substr($src, $start) . ' }');
    }
}
