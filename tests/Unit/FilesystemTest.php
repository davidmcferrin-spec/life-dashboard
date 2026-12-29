<?php

declare(strict_types=1);

namespace Dashboard\Tests\Unit;

use Dashboard\Api\V1\ApiRunner;
use Dashboard\Config;
use Dashboard\Api\V1\FilesystemApi;
use Dashboard\Api\V1\Scope;
use Dashboard\Auth\ApiTokenService;
use Dashboard\Auth\Auth;
use Dashboard\Auth\OAuthRules;
use Dashboard\Audit\AuditLog;
use Dashboard\DB\Database;
use Dashboard\Mcp\Filesystem;
use Dashboard\Mcp\FilesystemSettings;
use Dashboard\Router\Router;
use Dashboard\Support\CapturedResponse;
use Dashboard\Support\ConflictException;
use Dashboard\Support\ForbiddenException;
use Dashboard\Support\NotFoundException;
use Dashboard\Support\ValidationException;
use Dashboard\Tracking\Services;
use PHPUnit\Framework\TestCase;

final class FilesystemTest extends TestCase
{
    private string $base = '';

    protected function tearDown(): void
    {
        if ($this->base !== '' && is_dir($this->base)) {
            $this->wipe($this->base);
        }
    }

    public function testTraversalSymlinkPrefixEdgeAndBlockedNames(): void
    {
        [$fs, $dev, $docs, $devx, $outside] = $this->sandbox();
        file_put_contents($dev . '/note.txt', 'hello');
        file_put_contents($devx . '/secret.txt', 'secret');
        file_put_contents($outside . '/secret.txt', 'outside');
        symlink($outside, $dev . '/escape');
        symlink($devx, $dev . '/jump');
        file_put_contents($dev . '/.env', 'TOKEN=1');
        file_put_contents($dev . '/app.env', 'A=1');
        file_put_contents($dev . '/.env.local', 'B=1');
        mkdir($dev . '/.git');
        file_put_contents($dev . '/.git/config', "[core]\n");

        $read = $fs->readFile('dev', 'note.txt');
        self::assertSame('hello', $read['content']);
        self::assertSame('dev', $fs->readFile('', $dev . '/note.txt')['root']);

        $this->rejects(static fn () => $fs->readFile('', $devx . '/secret.txt'));
        $this->rejects(static fn () => $fs->readFile('dev', '../devX/secret.txt'));
        $this->rejects(static fn () => $fs->readFile('dev', 'escape/secret.txt'));
        $this->rejects(static fn () => $fs->readFile('dev', 'jump/secret.txt'));
        $this->rejects(static fn () => $fs->readFile('dev', '.env'));
        $this->rejects(static fn () => $fs->readFile('dev', 'app.env'));
        $this->rejects(static fn () => $fs->readFile('dev', '.env.local'));
        $this->rejects(static fn () => $fs->readFile('dev', '.git/config'));
        $this->rejects(static fn () => $fs->writeFile('dev', '.env', 'nope'));

        $names = array_column($fs->listDir('dev', '')['entries'], 'name');
        self::assertContains('note.txt', $names);
        self::assertNotContains('.env', $names);
        self::assertNotContains('app.env', $names);
        self::assertNotContains('.env.local', $names);
        self::assertNotContains('.git', $names);
        self::assertNotContains('escape', $names);
        self::assertNotContains('jump', $names);

        $linked = new Filesystem([
            ['name' => 'linked', 'path' => $dev . '/escape', 'write' => true],
        ], [$this->base . '/srv/']);
        $this->rejects(static fn () => $linked->readFile('linked', 'secret.txt'));

        file_put_contents($docs . '/page.txt', 'page');
        self::assertSame('page', $fs->readFile('docs', 'page.txt')['content']);
        try {
            $fs->writeFile('docs', 'page.txt', 'changed');
            self::fail('A read-only root accepted a write.');
        } catch (ForbiddenException) {
            self::assertSame('page', (string) file_get_contents($docs . '/page.txt'));
        }
    }

    public function testWriteCapBinaryHashAndAtomicReplace(): void
    {
        [$fs, $dev] = $this->sandbox();
        $written = $fs->writeFile('dev', 'nested/dir/note.txt', 'hello', 'utf-8', null, true);
        self::assertSame('hello', (string) file_get_contents($dev . '/nested/dir/note.txt'));
        self::assertSame(hash('sha256', 'hello'), $written['sha256']);
        self::assertSame([], glob($dev . '/nested/dir/.lifedash-fs-*') ?: []);

        try {
            $fs->writeFile('dev', 'nested/dir/note.txt', 'other', 'utf-8', str_repeat('ab', 32));
            self::fail('A stale hash was accepted.');
        } catch (ConflictException $e) {
            self::assertSame('stale_write', $e->codeName);
        }
        self::assertSame('hello', (string) file_get_contents($dev . '/nested/dir/note.txt'));
        $fs->writeFile('dev', 'nested/dir/note.txt', 'other', 'utf-8', $written['sha256']);
        self::assertSame('other', (string) file_get_contents($dev . '/nested/dir/note.txt'));
        self::assertSame([], glob($dev . '/nested/dir/.lifedash-fs-*') ?: []);

        $raw = random_bytes(24) . "\0more";
        $fs->writeFile('dev', 'blob.bin', base64_encode($raw), 'base64');
        $read = $fs->readFile('dev', 'blob.bin');
        self::assertSame('base64', $read['encoding']);
        self::assertSame($raw, base64_decode((string) $read['content'], true));
        self::assertSame(hash('sha256', $raw), $read['sha256']);

        $fs->writeFile('dev', 'big.txt', str_repeat('a', Filesystem::MAX_BYTES));
        self::assertSame(Filesystem::MAX_BYTES, filesize($dev . '/big.txt'));
        $this->rejects(static fn () => $fs->writeFile('dev', 'too.txt', str_repeat('b', Filesystem::MAX_BYTES + 1)));
        self::assertFileDoesNotExist($dev . '/too.txt');

        file_put_contents($dev . '/over.txt', str_repeat('c', Filesystem::MAX_BYTES + 1));
        $over = $fs->readFile('dev', 'over.txt');
        self::assertSame(Filesystem::MAX_BYTES, $over['bytes']);
        self::assertTrue($over['truncated']);
    }

    public function testListingCapDepthAndDeleteRules(): void
    {
        [$fs, $dev] = $this->sandbox();
        mkdir($dev . '/many');
        for ($i = 0; $i < 1001; $i++) {
            file_put_contents($dev . '/many/f' . $i . '.txt', 'x');
        }
        $listed = $fs->listDir('dev', 'many');
        self::assertCount(Filesystem::MAX_ENTRIES, $listed['entries']);
        self::assertTrue($listed['truncated']);

        mkdir($dev . '/a/b', 0777, true);
        file_put_contents($dev . '/a/b/c.txt', 'c');
        self::assertSame(['b'], array_column($fs->listDir('dev', 'a', 1)['entries'], 'name'));
        self::assertEqualsCanonicalizing(['b', 'c.txt'], array_column($fs->listDir('dev', 'a', 2)['entries'], 'name'));

        $fs->mkdir('dev', 'box/inner', true);
        $fs->writeFile('dev', 'box/inner/a.txt', 'a');
        $this->rejects(static fn () => $fs->delete('dev', 'box/inner/a.txt', false));
        self::assertFileExists($dev . '/box/inner/a.txt');
        $this->rejects(static fn () => $fs->delete('dev', 'box', true, false));
        self::assertDirectoryExists($dev . '/box');
        $fs->delete('dev', 'box', true, true);
        self::assertDirectoryDoesNotExist($dev . '/box');

        $this->rejects(static fn () => $fs->delete('dev', '', true, true));
        $this->rejects(static fn () => $fs->delete('dev', '.', true, true));
        self::assertDirectoryExists($dev);

        try {
            $fs->readFile('dev', 'missing.txt');
            self::fail('A missing file was read.');
        } catch (NotFoundException) {
            self::assertTrue(true);
        }
    }

    public function testRecursiveDeleteStopsForBlockedNamesAndSymlinks(): void
    {
        [$fs, $dev, , , $outside] = $this->sandbox();
        mkdir($dev . '/keep/.git', 0777, true);
        file_put_contents($dev . '/keep/.git/config', "secret\n");
        file_put_contents($dev . '/keep/.env', "TOKEN=1\n");
        file_put_contents($dev . '/keep/plain.txt', 'keep');
        file_put_contents($outside . '/secret.txt', 'outside');
        symlink($outside, $dev . '/keep/escape');

        $this->rejects(static fn () => $fs->delete('dev', 'keep', true, true));
        self::assertFileExists($dev . '/keep/.git/config');
        self::assertFileExists($dev . '/keep/.env');
        self::assertFileExists($dev . '/keep/plain.txt');
        self::assertTrue(is_link($dev . '/keep/escape'));
        self::assertDirectoryExists($dev . '/keep');
    }

    public function testGitRootsAndCaseVariantsStayBlocked(): void
    {
        [$fs, $dev] = $this->sandbox();
        file_put_contents($dev . '/.ENV', "TOKEN=1\n");
        file_put_contents($dev . '/foo.ENV', "A=1\n");
        file_put_contents($dev . '/.ENV.local', "B=1\n");
        file_put_contents($dev . '/.envrc', "C=1\n");
        file_put_contents($dev . '/.env-prod', "D=1\n");
        file_put_contents($dev . '/.env_local', "E=1\n");
        mkdir($dev . '/.GIT');
        file_put_contents($dev . '/.GIT/config', "secret\n");

        $this->rejects(static fn () => $fs->readFile('dev', '.ENV'));
        $this->rejects(static fn () => $fs->readFile('dev', 'foo.ENV'));
        $this->rejects(static fn () => $fs->readFile('dev', '.ENV.local'));
        $this->rejects(static fn () => $fs->readFile('dev', '.envrc'));
        $this->rejects(static fn () => $fs->readFile('dev', '.env-prod'));
        $this->rejects(static fn () => $fs->readFile('dev', '.env_local'));
        $this->rejects(static fn () => $fs->readFile('dev', '.GIT/config'));
        $this->rejects(static fn () => $fs->writeFile('dev', '.ENV', 'nope'));
        $names = array_column($fs->listDir('dev', '')['entries'], 'name');
        self::assertNotContains('.ENV', $names);
        self::assertNotContains('.envrc', $names);
        self::assertNotContains('.env-prod', $names);
        self::assertNotContains('.env_local', $names);
        self::assertNotContains('foo.ENV', $names);
        self::assertNotContains('.GIT', $names);

        mkdir($dev . '/repo/.GIT', 0777, true);
        file_put_contents($dev . '/repo/.GIT/config', "secret\n");
        $gitRoot = new Filesystem([
            ['name' => 'git', 'path' => $dev . '/repo/.GIT', 'write' => true],
        ], [$this->base . '/srv/']);
        $this->rejects(static fn () => $gitRoot->readFile('git', 'config'));
        self::assertSame("secret\n", (string) file_get_contents($dev . '/repo/.GIT/config'));

        $probe = static function (string $path): array {
            if (str_ends_with($path, '/alias')) {
                return ['link' => false, 'dir' => true, 'real' => '/srv/dev/repo/.git'];
            }

            return ['link' => false, 'dir' => true, 'real' => $path];
        };
        $this->rejects(static fn () => FilesystemSettings::normalizeRoots([
            ['name' => 'git', 'path' => '/srv/dev/repo/.git', 'write' => false],
        ], null, $probe));
        $this->rejects(static fn () => FilesystemSettings::normalizeRoots([
            ['name' => 'git', 'path' => '/srv/dev/repo/.GIT/objects', 'write' => false],
        ], null, $probe));
        $this->rejects(static fn () => FilesystemSettings::normalizeRoots([
            ['name' => 'git', 'path' => '/srv/dev/alias', 'write' => false],
        ], null, $probe));
        self::assertFalse(FilesystemSettings::gitSegment('/srv/dev/repo'));
        self::assertTrue(FilesystemSettings::gitSegment('/srv/dev/repo/.GIT'));
    }

    public function testMostSpecificRootWinsAndAuditOmitsContents(): void
    {
        [$fs, $dev] = $this->sandbox();
        mkdir($dev . '/sub');
        file_put_contents($dev . '/sub/only.txt', 'only');
        $nested = new Filesystem([
            ['name' => 'dev', 'path' => $dev, 'write' => true],
            ['name' => 'sub', 'path' => $dev . '/sub', 'write' => false],
        ], [$this->base . '/srv/']);
        self::assertSame('sub', $nested->stat('', $dev . '/sub/only.txt')['root']);

        $detail = ApiRunner::filesystemAudit([
            'root'     => 'dev',
            'path'     => 'note.txt',
            'bytes'    => 5,
            'sha256'   => hash('sha256', 'hello'),
            'content'  => 'hello',
            'encoding' => 'utf-8',
        ]);
        self::assertSame([
            'entity' => 'fs',
            'root'   => 'dev',
            'path'   => 'note.txt',
            'bytes'  => 5,
            'sha256' => hash('sha256', 'hello'),
        ], $detail);
        self::assertStringNotContainsString('hello', json_encode($detail, JSON_THROW_ON_ERROR));
        $large = ApiRunner::filesystemAudit([
            'root'  => 'dev',
            'path'  => 'over.txt',
            'bytes' => 1048577,
        ]);
        self::assertSame(1048577, $large['bytes']);
        self::assertContains('fs', Scope::AUDIT_ENTITIES);
        self::assertSame(['fs'], Scope::auditEntityAllow(['fs:read'], 'fs'));
        self::assertSame(['fs'], Scope::auditEntityAllow(['fs:write'], 'fs'));
    }

    public function testSettingsRejectPathsOutsideTheAllowlist(): void
    {
        $probe = static function (string $path): array {
            if (str_contains($path, 'link')) {
                return ['link' => true, 'dir' => false, 'real' => false];
            }
            if (str_contains($path, 'escape')) {
                return ['link' => false, 'dir' => true, 'real' => '/etc/lifedash'];
            }
            if (str_contains($path, 'missing')) {
                return ['link' => false, 'dir' => false, 'real' => false];
            }

            return ['link' => false, 'dir' => true, 'real' => $path];
        };
        $saved = FilesystemSettings::normalizeRoots([
            ['name' => 'app', 'path' => '/srv/dev/app', 'write' => '1'],
            ['name' => '', 'path' => ''],
            ['name' => 'repos', 'path' => '/var/lib/lifedash/repos/app', 'write' => '0'],
        ], null, $probe);
        self::assertSame('/srv/dev/app', $saved[0]['path']);
        self::assertTrue($saved[0]['write']);
        self::assertFalse($saved[1]['write']);

        $anywhere = FilesystemSettings::normalizeRoots([
            ['name' => 'devx', 'path' => '/srv/devX/app', 'write' => false],
            ['name' => 'run', 'path' => '/run/lifedash/state', 'write' => '1'],
            ['name' => 'mnt', 'path' => '/mnt/data', 'write' => false],
            ['name' => 'home', 'path' => '/home/david/work', 'write' => false],
            ['name' => 'slash', 'path' => '/', 'write' => false],
        ], null, $probe);
        self::assertSame('/srv/devX/app', $anywhere[0]['path']);
        self::assertTrue($anywhere[1]['write']);
        self::assertSame('/', $anywhere[4]['path']);
        self::assertSame('/etc/lifedash', FilesystemSettings::normalizeRoots([
            ['name' => 'moved', 'path' => '/srv/dev/escape', 'write' => false],
        ], null, $probe)[0]['path']);

        $limited = ['/srv/dev/', '/var/lib/lifedash/repos/'];
        foreach ([
            '/srv/devX/app',
            '/srv/lifedash/app',
            '/run/lifedash/state',
            '/etc/lifedash/opencode.json',
            '/etc/lifedash/opencode/opencode.json',
            '/',
        ] as $path) {
            $this->rejects(static fn () => FilesystemSettings::normalizeRoots([
                ['name' => 'bad', 'path' => $path, 'write' => false],
            ], $limited, $probe));
        }
        foreach ([
            '/srv/dev/../etc',
            '/srv/dev//app',
            "/srv/dev/app\0",
        ] as $path) {
            $this->rejects(static fn () => FilesystemSettings::normalizeRoots([
                ['name' => 'bad', 'path' => $path, 'write' => false],
            ], null, $probe));
        }
        $this->rejects(static fn () => FilesystemSettings::normalizeRoots([
            ['name' => 'bad', 'path' => '/srv/dev/link', 'write' => false],
        ], null, $probe));
        $this->rejects(static fn () => FilesystemSettings::normalizeRoots([
            ['name' => 'bad', 'path' => '/srv/dev/missing', 'write' => false],
        ], null, $probe));
        $this->rejects(static fn () => FilesystemSettings::normalizeRoots([
            ['name' => 'app', 'path' => '/srv/dev/app'],
            ['name' => 'app', 'path' => '/srv/dev/other'],
        ], null, $probe));

        $rows = [];
        for ($i = 0; $i < 21; $i++) {
            $rows[] = ['name' => 'dir' . $i, 'path' => '/srv/dev/dir' . $i, 'write' => false];
        }
        $this->rejects(static fn () => FilesystemSettings::normalizeRoots($rows, null, $probe));
    }

    public function testFilesystemScopesStayExplicit(): void
    {
        self::assertSame('fs:read', Scope::forPath('/api/v1/fs/file', false));
        self::assertSame('fs:write', Scope::forPath('/api/v1/fs/file', true));
        self::assertSame('fs:read', Scope::forPath('/api/v1/fs/roots', false));
        self::assertSame('widgets:read', Scope::forPath('/api/v1/widgets/fs-note', false));
        self::assertSame('agents:write', Scope::forPath('/api/v1/agents/opencode/settings', true));
        self::assertFalse(Scope::allows(['*'], 'fs:read'));
        self::assertFalse(Scope::allows(['*'], 'fs:write'));
        self::assertFalse(Scope::allows(['*'], 'agents:write'));
        self::assertFalse(Scope::allows(Scope::normalize(['read']), 'fs:read'));
        self::assertFalse(Scope::allows(Scope::normalize(['write']), 'fs:write'));
        self::assertTrue(Scope::allows(['fs:write'], 'fs:read'));
        self::assertFalse(Scope::allows(['fs:read'], 'fs:write'));
        self::assertNotContains('fs:read', Scope::normalize(['*']));
        self::assertNotContains('fs:write', Scope::normalize(['write']));
        self::assertSame(['*', 'fs:write'], Scope::normalize(['*', 'fs:write']));
        self::assertContains('fs:read', OAuthRules::known(false));
        self::assertContains('fs:write', OAuthRules::known(false));
        self::assertContains('agents:read', OAuthRules::known(false));
        self::assertFalse(OAuthRules::withinAllowed('fs:write', ['*']));
        self::assertFalse(OAuthRules::withinAllowed('agents:read', ['*']));
        self::assertTrue(OAuthRules::withinAllowed('fs:read', ['*', 'fs:write']));
        ApiTokenService::assertAssignable(['fs:read', 'fs:write'], true);
        try {
            ApiTokenService::assertAssignable(['todos:read', 'fs:write'], false);
            self::fail('A non-admin granted fs:write.');
        } catch (ValidationException $e) {
            self::assertStringContainsString('admin', $e->getMessage());
        }
        try {
            ApiTokenService::assertAssignable(['fs:read'], false);
            self::fail('A non-admin granted fs:read.');
        } catch (ValidationException) {
            self::assertTrue(true);
        }
    }

    public function testNonAdminBearerWithFilesystemWriteIsForbidden(): void
    {
        $db = new class extends Database {
            public function __construct() {}

            public function fetchOne(string $sql, array $params = []): ?array
            {
                if (!str_contains($sql, 'api_tokens')) {
                    return null;
                }

                return [
                    'id'         => 4,
                    'user_id'    => 9,
                    'name'       => 'member',
                    'scopes'     => 'fs:write',
                    'revoked_at' => null,
                    'expires_at' => null,
                ];
            }

            public function fetchScalar(string $sql, array $params = []): mixed
            {
                if (str_contains($sql, 'is_admin')) {
                    return 0;
                }

                return null;
            }

            public function execute(string $sql, array $params = []): int
            {
                return 1;
            }

            public function fetchAll(string $sql, array $params = []): array
            {
                return [];
            }
        };
        $services = Services::fromDatabase($db);
        $runner = new ApiRunner(new Auth($db), new ApiTokenService($db), new AuditLog($db));
        $api = new FilesystemApi($runner, $services);
        $router = new Router();
        $api->register($router);
        $saved = [
            'REQUEST_METHOD' => $_SERVER['REQUEST_METHOD'] ?? null,
            'REQUEST_URI' => $_SERVER['REQUEST_URI'] ?? null,
            'HTTP_AUTHORIZATION' => $_SERVER['HTTP_AUTHORIZATION'] ?? null,
        ];
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/api/v1/fs/roots';
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ld_memberfilesystemtoken';
        $capture = getenv('LIFEDASH_TEST_CAPTURE');
        putenv('LIFEDASH_TEST_CAPTURE=1');
        try {
            $router->dispatch();
            self::fail('A non-admin bearer reached the filesystem.');
        } catch (CapturedResponse $response) {
            self::assertSame(403, $response->status);
            self::assertIsArray($response->payload);
            self::assertStringContainsString('admin', (string) $response->payload['error']);
        } finally {
            foreach ($saved as $key => $value) {
                if ($value === null) {
                    unset($_SERVER[$key]);
                } else {
                    $_SERVER[$key] = $value;
                }
            }
            if ($capture === false) {
                putenv('LIFEDASH_TEST_CAPTURE');
            } else {
                putenv('LIFEDASH_TEST_CAPTURE=' . $capture);
            }
        }
    }

    public function testFifoStatAndListDoNotBlock(): void
    {
        if (!function_exists('posix_mkfifo')) {
            self::markTestSkipped('posix_mkfifo is not available.');
        }
        [$fs, $dev] = $this->sandbox();
        $fifo = $dev . '/pipe';
        self::assertTrue(posix_mkfifo($fifo, 0600));
        $this->armFifoAlarm();
        try {
            $stat = $fs->stat('dev', 'pipe');
            $listed = $fs->listDir('dev', '');
        } finally {
            $this->disarmFifoAlarm();
        }
        self::assertSame('other', $stat['type']);
        self::assertSame(0, $stat['size']);
        self::assertNull($stat['sha256']);
        self::assertSame(0, $stat['bytes']);
        $pipe = null;
        foreach ($listed['entries'] as $entry) {
            if ($entry['name'] === 'pipe') {
                $pipe = $entry;
            }
        }
        self::assertIsArray($pipe);
        self::assertSame('other', $pipe['type']);
        self::assertSame(0, $pipe['size']);
    }

    public function testAncestorSymlinkOnASavedRootIsRefused(): void
    {
        [$fs, $dev] = $this->sandbox();
        unset($fs);
        mkdir($dev . '/actual/project', 0777, true);
        file_put_contents($dev . '/actual/project/note.txt', 'secret');
        symlink($dev . '/actual', $dev . '/alias');
        $drifted = new Filesystem([
            ['name' => 'drift', 'path' => $dev . '/alias/project', 'write' => true],
        ], [$this->base . '/srv/']);
        $this->rejects(static fn () => $drifted->readFile('drift', 'note.txt'));
        $this->rejects(static fn () => $drifted->stat('drift', 'note.txt'));
        self::assertSame('secret', (string) file_get_contents($dev . '/actual/project/note.txt'));
        $status = FilesystemSettings::liveStatus($dev . '/alias/project', [$this->base . '/srv/']);
        self::assertFalse($status['exists']);
        self::assertFalse($status['readable']);
        self::assertTrue(FilesystemSettings::liveStatus($dev . '/actual/project', [$this->base . '/srv/'])['exists']);
    }

    /**
     * @return array{0: Filesystem, 1: string, 2: string, 3: string, 4: string}
     */
    private function sandbox(): array
    {
        $this->base = realpath(sys_get_temp_dir()) . '/ld-fs-' . bin2hex(random_bytes(4));
        $dev = $this->base . '/srv/dev';
        $docs = $this->base . '/srv/docs';
        $devx = $this->base . '/srv/devX';
        $outside = $this->base . '/outside';
        mkdir($dev, 0777, true);
        mkdir($docs, 0777, true);
        mkdir($devx, 0777, true);
        mkdir($outside, 0777, true);
        $fs = new Filesystem([
            ['name' => 'dev', 'path' => $dev, 'write' => true],
            ['name' => 'docs', 'path' => $docs, 'write' => false],
        ], [$this->base . '/srv/']);

        return [$fs, $dev, $docs, $devx, $outside];
    }

    public function testNestedRootsFollowTheLongestPath(): void
    {
        [$baseFs, $dev] = $this->sandbox();
        unset($baseFs);
        mkdir($dev . '/sandbox');
        mkdir($dev . '/wide/locked', 0777, true);
        file_put_contents($dev . '/top.txt', 'top');
        file_put_contents($dev . '/sandbox/note.txt', 'sand');
        file_put_contents($dev . '/wide/plain.txt', 'plain');
        file_put_contents($dev . '/wide/locked/keep.txt', 'keep');

        $childWrites = new Filesystem([
            ['name' => 'dev', 'path' => $dev, 'write' => false],
            ['name' => 'sandbox', 'path' => $dev . '/sandbox', 'write' => true],
        ], null);
        $byAbsolute = $childWrites->writeFile('', $dev . '/sandbox/note.txt', 'changed');
        self::assertSame('sandbox', $byAbsolute['root']);
        $byParent = $childWrites->writeFile('dev', 'sandbox/note.txt', 'again');
        self::assertSame('sandbox', $byParent['root']);
        self::assertSame('again', (string) file_get_contents($dev . '/sandbox/note.txt'));
        $this->rejects(static fn () => $childWrites->writeFile('dev', 'top.txt', 'no'));
        $this->rejects(static fn () => $childWrites->writeFile('', $dev . '/top.txt', 'no'));
        self::assertSame('top', (string) file_get_contents($dev . '/top.txt'));

        $childReads = new Filesystem([
            ['name' => 'dev', 'path' => $dev, 'write' => true],
            ['name' => 'locked', 'path' => $dev . '/wide/locked', 'write' => false],
        ], null);
        $childReads->writeFile('dev', 'top.txt', 'yes');
        self::assertSame('yes', (string) file_get_contents($dev . '/top.txt'));
        $lockedStat = $childReads->stat('dev', 'wide/locked/keep.txt');
        self::assertSame('locked', $lockedStat['root']);
        self::assertFalse($lockedStat['writable']);
        $this->rejects(static fn () => $childReads->writeFile('dev', 'wide/locked/keep.txt', 'no'));
        $this->rejects(static fn () => $childReads->writeFile('', $dev . '/wide/locked/keep.txt', 'no'));
        $this->rejects(static fn () => $childReads->delete('dev', 'wide/locked/keep.txt', true));
        $this->rejects(static fn () => $childReads->delete('', $dev . '/wide', true, true));
        $this->rejects(static fn () => $childReads->delete('dev', 'wide', true, true));
        self::assertSame('keep', (string) file_get_contents($dev . '/wide/locked/keep.txt'));
        self::assertSame('plain', (string) file_get_contents($dev . '/wide/plain.txt'));
        self::assertDirectoryExists($dev . '/wide');

        mkdir($dev . '/loose');
        file_put_contents($dev . '/loose/gone.txt', 'gone');
        $childReads->delete('dev', 'loose', true, true);
        self::assertDirectoryDoesNotExist($dev . '/loose');
    }

    public function testSlashRootReadsANestedFile(): void
    {
        [, $dev] = $this->sandbox();
        file_put_contents($dev . '/note.txt', 'hello');
        $slash = new Filesystem([
            ['name' => 'slash', 'path' => '/', 'write' => false],
        ], null);
        $relative = ltrim($dev, '/') . '/note.txt';
        $read = $slash->readFile('slash', $relative);
        self::assertSame('hello', $read['content']);
        self::assertSame('slash', $read['root']);
        self::assertSame($relative, $read['path']);
        self::assertSame('slash', $slash->readFile('', $dev . '/note.txt')['root']);
        $roots = $slash->listRoots();
        self::assertTrue($roots['roots'][0]['exists']);
        self::assertSame('/', $roots['roots'][0]['path']);
        self::assertTrue(FilesystemSettings::liveStatus('/')['exists']);
        self::assertNull(FilesystemSettings::parentOf('/'));
        self::assertSame('/', FilesystemSettings::breadcrumbs('/')[0]['path']);
        $this->rejects(static fn () => $slash->writeFile('slash', $relative, 'no'));
        self::assertSame('hello', (string) file_get_contents($dev . '/note.txt'));
    }

    public function testBrowseListsDirectoriesAndRefusesUnsafePaths(): void
    {
        [, $dev] = $this->sandbox();
        mkdir($dev . '/b');
        mkdir($dev . '/a');
        mkdir($dev . '/.git');
        file_put_contents($dev . '/note.txt', 'x');
        symlink($dev . '/a', $dev . '/linkdir');
        $listed = FilesystemSettings::browse($dev);
        self::assertSame($dev, $listed['path']);
        self::assertSame(FilesystemSettings::canonical(dirname($dev)), $listed['parent']);
        self::assertSame(['a', 'b'], array_column($listed['dirs'], 'name'));
        self::assertFalse($listed['truncated']);
        self::assertTrue($listed['readable']);
        self::assertSame('/', $listed['breadcrumbs'][0]['path']);
        self::assertSame($dev, $listed['breadcrumbs'][array_key_last($listed['breadcrumbs'])]['path']);

        $many = $dev . '/many';
        mkdir($many);
        for ($i = 0; $i < FilesystemSettings::BROWSE_LIMIT + 1; $i++) {
            mkdir($many . '/d' . str_pad((string) $i, 3, '0', STR_PAD_LEFT));
        }
        $capped = FilesystemSettings::browse($many);
        self::assertCount(FilesystemSettings::BROWSE_LIMIT, $capped['dirs']);
        self::assertTrue($capped['truncated']);
        self::assertSame('d000', $capped['dirs'][0]['name']);

        $root = FilesystemSettings::browse('/');
        self::assertSame('/', $root['path']);
        self::assertNull($root['parent']);
        self::assertSame([['label' => '/', 'path' => '/']], array_slice($root['breadcrumbs'], 0, 1));

        $start = FilesystemSettings::browse('');
        self::assertContains($start['path'], ['/srv/dev', '/']);

        $this->rejects(static fn () => FilesystemSettings::browse($dev . '/missing'));
        $this->rejects(static fn () => FilesystemSettings::browse($dev . '/linkdir'));
        $this->rejects(static fn () => FilesystemSettings::browse($dev . '/../outside'));
        $this->rejects(static fn () => FilesystemSettings::browse($dev . '//a'));
        $this->rejects(static fn () => FilesystemSettings::browse($dev . "/a\0b"));
    }

    public function testMissingReadOnlyChildDoesNotFallThroughToAWritableAncestor(): void
    {
        [, $dev] = $this->sandbox();
        $missing = $dev . '/secrets';
        $fs = new Filesystem([
            ['name' => 'dev', 'path' => $dev, 'write' => true],
            ['name' => 'secrets', 'path' => $missing, 'write' => false],
        ], null);
        foreach ([
            static fn () => $fs->readFile('', $missing . '/note.txt'),
            static fn () => $fs->readFile('dev', 'secrets/note.txt'),
            static fn () => $fs->writeFile('', $missing . '/note.txt', 'x', 'utf-8', null, true),
            static fn () => $fs->writeFile('dev', 'secrets/note.txt', 'x', 'utf-8', null, true),
            static fn () => $fs->mkdir('', $missing . '/nested', true),
            static fn () => $fs->mkdir('dev', 'secrets/nested', true),
        ] as $call) {
            try {
                $call();
                self::fail('A missing read-only root should fail closed.');
            } catch (ValidationException $e) {
                self::assertStringContainsString('not found', $e->getMessage());
            }
        }
        self::assertDirectoryDoesNotExist($missing);

        $link = $dev . '/linked';
        symlink($dev, $link);
        $linked = new Filesystem([
            ['name' => 'dev', 'path' => $dev, 'write' => true],
            ['name' => 'linked', 'path' => $link, 'write' => false],
        ], null);
        foreach ([
            static fn () => $linked->readFile('', $link . '/note.txt'),
            static fn () => $linked->readFile('dev', 'linked/note.txt'),
            static fn () => $linked->writeFile('', $link . '/note.txt', 'x', 'utf-8', null, true),
            static fn () => $linked->mkdir('dev', 'linked/nested', true),
        ] as $call) {
            try {
                $call();
                self::fail('A symlinked read-only root should fail closed.');
            } catch (ValidationException $e) {
                self::assertStringContainsString('symlink', $e->getMessage());
            }
        }
        self::assertFileDoesNotExist($dev . '/note.txt');
        self::assertDirectoryDoesNotExist($dev . '/nested');
        $linked->writeFile('dev', 'top.txt', 'yes');
        self::assertSame('yes', (string) file_get_contents($dev . '/top.txt'));
    }

    public function testOpenBasedirIsCheckedBeforeTheFilesystem(): void
    {
        [, $dev] = $this->sandbox();
        $probed = false;
        $probe = static function (string $path) use (&$probed): array {
            $probed = true;

            return ['link' => false, 'dir' => true, 'real' => $path];
        };
        try {
            FilesystemSettings::checkedPath('/etc/outside-basedir', ['/'], $probe, $dev);
            self::fail('checkedPath should refuse a path outside open_basedir.');
        } catch (ValidationException $e) {
            self::assertSame(FilesystemSettings::OPEN_BASEDIR_MESSAGE, $e->getMessage());
        }
        self::assertFalse($probed);

        $warnings = [];
        set_error_handler(static function (int $errno, string $errstr) use (&$warnings): bool {
            $warnings[] = $errstr;

            return true;
        });
        try {
            FilesystemSettings::browse('/etc/outside-basedir', $dev);
            self::fail('browse should refuse a path outside open_basedir.');
        } catch (ValidationException $e) {
            self::assertSame(FilesystemSettings::OPEN_BASEDIR_MESSAGE, $e->getMessage());
        } finally {
            restore_error_handler();
        }
        self::assertSame([], $warnings);
        self::assertSame($dev, FilesystemSettings::browseStart($dev));
        self::assertSame($dev, FilesystemSettings::browse($dev, $dev)['path']);
        self::assertTrue(FilesystemSettings::inOpenBasedir($dev . '/child', $dev));
        self::assertFalse(FilesystemSettings::inOpenBasedir('/etc/outside-basedir', $dev));
        self::assertTrue(FilesystemSettings::inOpenBasedir('/etc/outside-basedir', ''));
    }

    public function testSaveKeepsSeveralDirectoriesThenDropsOne(): void
    {
        Config::overlay('APP_SECRET', 'unit-test-app-secret-value');
        try {
            $settings = new FilesystemSettings(new MemorySettingsDatabase());
            $probe = static fn (string $path): array => ['link' => false, 'dir' => true, 'real' => $path];
            $first = $settings->save([
                'roots' => [
                    ['name' => 'app', 'path' => '/srv/dev/app', 'write' => '1'],
                    ['name' => 'notes', 'path' => '/srv/dev/notes', 'write' => '0'],
                    ['name' => '', 'path' => ''],
                ],
            ], 3, null, $probe);
            self::assertSame(['app', 'notes'], array_column($first['roots'], 'name'));
            self::assertTrue($first['roots'][0]['write']);
            self::assertFalse($first['roots'][1]['write']);

            $second = $settings->save([
                'roots' => [
                    ['name' => 'notes', 'path' => '/srv/dev/notes', 'write' => '0'],
                ],
            ], 3, null, $probe);
            self::assertSame(['notes'], array_column($second['roots'], 'name'));
            self::assertSame('/srv/dev/notes', $settings->roots()[0]['path']);
            self::assertCount(1, $settings->roots());
        } finally {
            Config::overlay('APP_SECRET', null);
        }
    }

    public function testFilesystemFormRendersEverySavedRowAndOneBlank(): void
    {
        $open = $this->renderAgents([
            ['name' => 'app', 'path' => '/srv/dev/app', 'write' => true, 'exists' => true, 'readable' => true, 'writable' => true, 'open_basedir' => true],
            ['name' => 'notes', 'path' => '/srv/dev/notes', 'write' => false, 'exists' => false, 'readable' => false, 'writable' => false, 'open_basedir' => false],
        ]);
        self::assertStringContainsString('id="filesystem-form"', $open);
        self::assertStringContainsString('data-fs-max="20"', $open);
        self::assertStringNotContainsString('Each path has to be a real directory under', $open);
        self::assertStringContainsString('Any real directory can be listed', $open);
        self::assertStringContainsString('data-fs-browse', $open);
        self::assertStringContainsString('id="fs-browse-modal"', $open);
        self::assertStringContainsString('role="dialog"', $open);
        self::assertStringContainsString('Select this folder', $open);
        self::assertStringContainsString('class="lucide lucide-folder-open"', $open);
        self::assertStringContainsString('Add directory</button>', $open);
        self::assertStringContainsString('class="lucide lucide-plus"', $open);
        self::assertStringContainsString('class="lucide lucide-trash-2"', $open);
        self::assertStringContainsString('aria-label="Remove directory"', $open);
        self::assertStringContainsString('3 / 20', $open);
        self::assertStringContainsString('value="app"', $open);
        self::assertStringContainsString('value="/srv/dev/notes"', $open);
        self::assertStringContainsString('>Read and write</option>', $open);
        self::assertStringContainsString('Writable by lifedash', $open);
        self::assertStringContainsString('Missing', $open);
        self::assertSame(9, substr_count($open, 'name="roots['));
        self::assertSame(1, substr_count($open, '<template'));
        self::assertDoesNotMatchRegularExpression('/<button[^>]*data-fs-add[^>]*\sdisabled/', $open);
        self::assertStringNotContainsString('onclick=', $open);

        $fullRoots = [];
        for ($i = 0; $i < 20; $i++) {
            $fullRoots[] = [
                'name' => 'dir' . $i,
                'path' => '/srv/dev/dir' . $i,
                'write' => false,
                'exists' => true,
                'readable' => true,
                'writable' => false,
                'open_basedir' => true,
            ];
        }
        $full = $this->renderAgents($fullRoots);
        self::assertStringContainsString('20 / 20', $full);
        self::assertMatchesRegularExpression('/<button[^>]*data-fs-add[^>]*\sdisabled/', $full);
        self::assertSame(60, substr_count($full, 'name="roots['));
        self::assertSame(21, substr_count($full, 'data-fs-row>'));

        $guest = $this->renderAgents([], 0);
        self::assertStringNotContainsString('data-fs-add', $guest);
        self::assertStringNotContainsString('data-fs-browse', $guest);
        self::assertStringNotContainsString('action="/settings/agents/filesystem"', $guest);

        $failed = $this->renderAgents([
            ['name' => 'app', 'path' => '/srv/dev/app', 'write' => true, 'exists' => true, 'readable' => true, 'writable' => true, 'open_basedir' => true],
        ], 1, ['kind' => 'error', 'text' => 'That directory was not found.'], [
            ['name' => 'sandbox', 'path' => '/mnt/data/sandbox', 'write' => true],
        ]);
        self::assertStringContainsString('role="alertdialog"', $failed);
        self::assertStringContainsString('aria-modal="true"', $failed);
        self::assertStringContainsString('That directory was not found.', $failed);
        self::assertStringContainsString('value="/mnt/data/sandbox"', $failed);
        self::assertStringNotContainsString('value="/srv/dev/app"', $failed);
        self::assertStringContainsString('class="lucide lucide-circle-alert"', $failed);

        $saved = $this->renderAgents([], 1, 'MCP filesystem allowlist saved.');
        self::assertStringContainsString('id="settings-flash-ok"', $saved);
        self::assertStringContainsString('MCP filesystem allowlist saved.', $saved);
        self::assertStringNotContainsString('id="settings-flash-error"', $saved);
        self::assertStringContainsString('class="lucide lucide-circle-check"', $saved);
    }

    /**
     * @param list<array<string, mixed>> $roots
     */
    /**
     * @param array<string, mixed>|string|null $flash
     * @param list<array<string, mixed>>|null $oldRoots
     */
    private function renderAgents(array $roots, int $admin = 1, mixed $flash = null, ?array $oldRoots = null): string
    {
        $runner = sys_get_temp_dir() . '/fs-form-' . bin2hex(random_bytes(4)) . '.php';
        $root = ROOT_DIR;
        $viewPath = VIEWS_DIR . '/settings/agents.php';
        $filesystem = var_export(['roots' => $roots], true);
        $flashExport = var_export($flash, true);
        $oldExport = var_export($oldRoots, true);
        $code = <<<PHP
<?php
declare(strict_types=1);
require '{$root}/tests/bootstrap.php';
if (!function_exists('csrfToken')) {
    function csrfToken(): string
    {
        return 'test-csrf';
    }
}
\$_SERVER['REQUEST_URI'] = '/settings/agents';
\$user = ['username' => 'dm', 'is_admin' => {$admin}];
\$themePref = 'dark';
\$starfieldPref = false;
\$clockFormat = '12h';
\$filesystem = {$filesystem};
\$flashValue = {$flashExport};
\$oldRoots = {$oldExport};
if (\$flashValue !== null || \$oldRoots !== null) {
    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_start();
    }
    if (\$flashValue !== null) {
        \$_SESSION['settings_flash'] = \$flashValue;
    }
    if (\$oldRoots !== null) {
        \$_SESSION['old_filesystem_roots'] = \$oldRoots;
    }
}
require '{$viewPath}';
PHP;
        file_put_contents($runner, $code);
        $output = [];
        $status = 0;
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($runner) . ' 2>&1', $output, $status);
        @unlink($runner);
        $html = implode("\n", $output);
        self::assertSame(0, $status, $html);

        return $html;
    }

    private function rejects(callable $fn): void
    {
        try {
            $fn();
            self::fail('The filesystem call should have been refused.');
        } catch (ValidationException | ForbiddenException) {
            self::assertTrue(true);
        }
    }

    private function armFifoAlarm(): void
    {
        if (!function_exists('pcntl_async_signals') || !function_exists('pcntl_alarm')) {
            return;
        }
        pcntl_async_signals(true);
        pcntl_signal(SIGALRM, static function (): void {
            throw new \RuntimeException('A filesystem call blocked on a FIFO.');
        });
        pcntl_alarm(2);
    }

    private function disarmFifoAlarm(): void
    {
        if (function_exists('pcntl_alarm')) {
            pcntl_alarm(0);
        }
    }

    private function wipe(string $path): void
    {
        if (is_link($path)) {
            unlink($path);

            return;
        }
        if (is_dir($path)) {
            $names = scandir($path);
            if (is_array($names)) {
                foreach ($names as $name) {
                    if ($name === '.' || $name === '..') {
                        continue;
                    }
                    $this->wipe($path . '/' . $name);
                }
            }
            rmdir($path);

            return;
        }
        if (is_file($path) || file_exists($path)) {
            unlink($path);
        }
    }
}
