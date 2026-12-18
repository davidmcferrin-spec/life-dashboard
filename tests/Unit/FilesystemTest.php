<?php

declare(strict_types=1);

namespace Dashboard\Tests\Unit;

use Dashboard\Api\V1\ApiRunner;
use Dashboard\Api\V1\Scope;
use Dashboard\Auth\OAuthRules;
use Dashboard\Mcp\Filesystem;
use Dashboard\Mcp\FilesystemSettings;
use Dashboard\Support\ConflictException;
use Dashboard\Support\ForbiddenException;
use Dashboard\Support\NotFoundException;
use Dashboard\Support\ValidationException;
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
        mkdir($dev . '/.GIT');
        file_put_contents($dev . '/.GIT/config', "secret\n");

        $this->rejects(static fn () => $fs->readFile('dev', '.ENV'));
        $this->rejects(static fn () => $fs->readFile('dev', 'foo.ENV'));
        $this->rejects(static fn () => $fs->readFile('dev', '.ENV.local'));
        $this->rejects(static fn () => $fs->readFile('dev', '.GIT/config'));
        $this->rejects(static fn () => $fs->writeFile('dev', '.ENV', 'nope'));
        $names = array_column($fs->listDir('dev', '')['entries'], 'name');
        self::assertNotContains('.ENV', $names);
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

        foreach ([
            '/srv/devX/app',
            '/srv/lifedash/app',
            '/run/lifedash/state',
            '/etc/lifedash/opencode.json',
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
            ['name' => 'bad', 'path' => '/srv/dev/escape', 'write' => false],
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

    private function rejects(callable $fn): void
    {
        try {
            $fn();
            self::fail('The filesystem call should have been refused.');
        } catch (ValidationException | ForbiddenException) {
            self::assertTrue(true);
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
        if (is_file($path)) {
            unlink($path);
        }
    }
}
