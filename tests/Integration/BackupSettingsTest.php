<?php

declare(strict_types=1);

namespace Dashboard\Tests\Integration;

use Dashboard\CloudStorage\ConnectionRepository;
use Dashboard\CloudStorage\CredentialCrypto;
use Dashboard\CloudStorage\UserDropboxAppService;
use Dashboard\Config;
use Dashboard\Settings\BackupSettings;
use Dashboard\Settings\ServiceControl;
use Dashboard\Support\ValidationException;

final class BackupSettingsTest extends PgsqlTestCase
{
    private const S3 = ['where' => 's3', 's3_endpoint' => 'https://s3.example.com/', 's3_bucket' => 'box', 's3_key_id' => 'KEYID', 's3_secret' => 'very/secret+key'];

    private int $user;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->migrate();
        Config::overlay('APP_SECRET', 'unit-test-app-secret-value');
        $this->db->execute("INSERT INTO users (username, email, password_hash, is_admin) VALUES ('ada', 'ada@x', 'h', 1)");
        $this->user = (int) $this->db->lastInsertId();
        $this->dir = sys_get_temp_dir() . '/ld-backup-' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/incoming', 0777, true);
    }

    protected function tearDown(): void
    {
        foreach (array_merge(glob($this->dir . '/incoming/*') ?: [], glob($this->dir . '/backup-*') ?: []) as $file) {
            unlink($file);
        }
        rmdir($this->dir . '/incoming');
        rmdir($this->dir);
        Config::overlay('APP_SECRET', null);
        parent::tearDown();
    }

    private function settings(): BackupSettings
    {
        return new BackupSettings($this->db, new ServiceControl($this->dir), $this->dir);
    }

    public function testNothingIsNeededForALocalBackup(): void
    {
        self::assertSame(['LOCAL_KEEP_DAYS' => '7'], $this->settings()->environment());
        self::assertSame('', $this->settings()->view($this->user)['where']);
        self::assertFalse($this->settings()->staysHere());
        $this->settings()->save(['where' => 'here', 'keep_days' => '3'], $this->user);
        self::assertSame(['LOCAL_KEEP_DAYS' => '3'], $this->settings()->environment());
        self::assertTrue($this->settings()->staysHere());
        self::assertFalse($this->settings()->view($this->user)['recovery_key_set']);
    }

    public function testS3KeepsItsSecretAndItsRecoveryKey(): void
    {
        $this->settings()->save(self::S3, $this->user);
        $key = $this->settings()->recoveryKey();
        self::assertGreaterThanOrEqual(40, strlen($key));
        self::assertSame([
            'LOCAL_KEEP_DAYS' => '7',
            'RESTIC_PASSWORD' => $key,
            'RESTIC_REPOSITORY' => 's3:https://s3.example.com/box/lifedash-backups',
            'AWS_ACCESS_KEY_ID' => 'KEYID',
            'AWS_SECRET_ACCESS_KEY' => 'very/secret+key',
        ], $this->settings()->environment());
        $shown = json_encode($this->settings()->view($this->user));
        self::assertStringNotContainsString('secret+key', $shown);
        self::assertStringNotContainsString($key, $shown);

        // A blank secret, or another place for a while, keeps what is saved.
        $this->settings()->save(['s3_secret' => '', 'folder' => '/a/b/'], $this->user);
        $this->settings()->save(['where' => 'here'], $this->user);
        $this->settings()->save(['where' => 's3'], $this->user);
        self::assertSame('s3:https://s3.example.com/box/a/b', $this->settings()->environment()['RESTIC_REPOSITORY']);
        self::assertSame($key, $this->settings()->recoveryKey());
    }

    public function testDropboxUsesTheConnectionThatIsThere(): void
    {
        try {
            $this->settings()->save(['where' => 'dropbox'], $this->user);
            self::fail('Dropbox is not connected.');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('where', $e->fields());
        }
        (new UserDropboxAppService($this->db))->save($this->user, 'appkey', 'appsecret');
        $connections = new ConnectionRepository($this->db);
        $connections->insert(['user_id' => $this->user, 'provider' => 'dropbox', 'credentials_encrypted' => CredentialCrypto::encryptJson(['access_token' => 'a', 'refresh_token' => 'keep-me', 'expires_at' => 1]), 'root_provider_path' => '/x', 'root_provider_id' => 'x']);
        $this->settings()->save(['where' => 'dropbox'], $this->user);
        $env = $this->settings()->environment();
        self::assertSame('rclone:dropbox:lifedash-backups', $env['RESTIC_REPOSITORY']);
        self::assertSame('appkey', $env['RCLONE_CONFIG_DROPBOX_CLIENT_ID']);
        self::assertSame('keep-me', json_decode($env['RCLONE_CONFIG_DROPBOX_TOKEN'], true)['refresh_token']);

        $this->db->execute('UPDATE user_storage_connections SET is_active = 0');
        $this->expectException(ValidationException::class);
        $this->settings()->environment();
    }

    public function testBadInputIsRefused(): void
    {
        foreach ([
            'where' => [], 'folder' => ['folder' => '../etc'] + self::S3, 'keep_days' => ['keep_days' => '0'] + self::S3,
            's3_endpoint' => ['s3_endpoint' => 'https://user:pw@s3.example.com'] + self::S3, 's3_bucket' => ['s3_bucket' => 'a/b'] + self::S3, 's3_secret' => ['s3_secret' => ''] + self::S3,
        ] as $field => $input) {
            try {
                $this->settings()->save($input, $this->user);
                self::fail($field . ' was accepted.');
            } catch (ValidationException $e) {
                self::assertArrayHasKey($field, $e->fields());
            }
        }
    }

    public function testBackUpNowAndHowItWent(): void
    {
        $this->settings()->runNow();
        $asked = json_decode((string) file_get_contents((glob($this->dir . '/incoming/*.json') ?: [''])[0]), true);
        self::assertSame('backup-now', $asked['action']);
        self::assertStringContainsString('"backup-now"', (string) file_get_contents(dirname(__DIR__, 2) . '/deploy/bin/lifedash-service-from-spool'));

        self::assertNull($this->settings()->view($this->user)['last']);
        touch($this->dir . '/backup-running');
        file_put_contents($this->dir . '/backup-status.json', '{"at":"2026-12-29T08:32:47Z","ok":true,"offsite":false,"message":"kept"}');
        $view = $this->settings()->view($this->user);
        self::assertTrue($view['running']);
        self::assertSame(['at' => '2026-12-29T08:32:47Z', 'ok' => true, 'offsite' => false, 'message' => 'kept'], $view['last']);
    }
}
