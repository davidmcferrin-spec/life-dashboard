<?php

declare(strict_types=1);

namespace Dashboard\Tests\Unit;

use Dashboard\Agents\OpenCodeSettings;
use Dashboard\Api\V1\ApiRunner;
use Dashboard\Api\V1\ReposApi;
use Dashboard\Api\V1\Scope;
use Dashboard\Auth\ApiTokenService;
use Dashboard\Auth\Auth;
use Dashboard\Auth\OAuthRules;
use Dashboard\Auth\OAuthService;
use Dashboard\Auth\OAuthStore;
use Dashboard\Audit\AuditLog;
use Dashboard\Config;
use Dashboard\DB\Database;
use Dashboard\Mcp\FilesystemSettings;
use Dashboard\Repos\DevRepos;
use Dashboard\Repos\GitHubCatalog;
use Dashboard\Repos\GitHubSettings;
use Dashboard\Repos\GitProcess;
use Dashboard\Router\Router;
use Dashboard\Support\CapturedResponse;
use Dashboard\Support\ValidationException;
use Dashboard\Tracking\Services;
use PHPUnit\Framework\TestCase;

final class ReposTest extends TestCase
{
    private string $base = '';

    protected function tearDown(): void
    {
        if ($this->base !== '' && is_dir($this->base)) {
            $this->wipe($this->base);
        }
        Config::overlay('APP_SECRET', null);
    }

    public function testReposPageLoadsTheApiClientBeforeReposJs(): void
    {
        $page = (string) file_get_contents(ROOT_DIR . '/templates/repos.php');
        $api = strpos($page, '<script src="/assets/js/lifedash-api.js?v=<?= e($assetVer) ?>"></script>');
        $repos = strpos($page, '<script src="/assets/js/repos.js?v=<?= e($assetVer) ?>"></script>');
        self::assertNotFalse($api);
        self::assertNotFalse($repos);
        self::assertLessThan($repos, $api);
    }

    public function testScopesStayExplicitAndNonAdminsCannotReceiveThem(): void
    {
        self::assertSame('repos:read', Scope::forPath('/api/v1/repos', false));
        self::assertSame('repos:read', Scope::forPath('/api/v1/repos/github', false));
        self::assertSame('repos:write', Scope::forPath('/api/v1/repos/demo/delete', true));
        self::assertSame('repos:write', Scope::forPath('/api/v1/repos/demo/move', true));
        self::assertSame('repos:write', Scope::forPath('/api/v1/repos/demo/push', true));
        self::assertSame('repos:read', Scope::forPath('/api/v1/repos/settings', false));
        self::assertSame('widgets:read', Scope::forPath('/api/v1/widgets/repos-note', false));
        self::assertFalse(Scope::allows(['*'], 'repos:read'));
        self::assertFalse(Scope::allows(['*'], 'repos:write'));
        self::assertFalse(Scope::allows(Scope::normalize(['read']), 'repos:read'));
        self::assertFalse(Scope::allows(Scope::normalize(['write']), 'repos:write'));
        self::assertTrue(Scope::allows(['repos:write'], 'repos:read'));
        self::assertFalse(Scope::allows(['repos:read'], 'repos:write'));
        self::assertNotContains('repos:read', Scope::normalize(['*']));
        self::assertContains('repos', Scope::AUDIT_ENTITIES);
        self::assertSame(['repos'], Scope::auditEntityAllow(['repos:read'], 'repos'));
        self::assertNotContains('repos:read', OAuthRules::known(false));
        self::assertNotContains('repos:write', OAuthRules::known(false));
        self::assertContains('repos:read', OAuthRules::known(true));
        self::assertSame(
            ['pages:read'],
            OAuthRules::withoutAdminOnly(['pages:read', 'repos:read', 'repos:write', 'system:deploy'], false)
        );
        self::assertContains('repos:write', OAuthRules::withoutAdminOnly(['repos:write'], true));
        ApiTokenService::assertAssignable(['repos:read', 'repos:write'], true);
        try {
            ApiTokenService::assertAssignable(['repos:read'], false);
            self::fail('A non-admin granted repos:read.');
        } catch (ValidationException $e) {
            self::assertStringContainsString('admin', $e->getMessage());
        }
        try {
            OAuthRules::grantScopes(['repos:read'], ['repos:read'], ['repos:read'], false);
            self::fail('A non-admin consented to repos:read.');
        } catch (\Dashboard\Auth\OAuthException $e) {
            self::assertSame('invalid_scope', $e->error);
        }
    }

    public function testNonAdminSessionBearerAndOauthAreForbidden(): void
    {
        $db = new RepoMemoryDatabase();
        $services = Services::fromDatabase($db);
        $audit = new AuditLog($db);
        $cases = [
            'session' => [new RepoMemberAuth($db), null, null],
            'bearer' => [new Auth($db), null, 'Bearer ld_memberrepotoken'],
            'oauth' => [new Auth($db), new OAuthService(new RepoOAuthStore()), 'Bearer ldoa_memberrepotoken'],
        ];
        foreach ($cases as $label => [$auth, $oauth, $header]) {
            $runner = new ApiRunner($auth, new ApiTokenService($db), $audit, $oauth);
            $api = new ReposApi($runner, $services, new DevRepos($this->scratch(), new GitHubSettings($db), new GitProcess()));
            $router = new Router();
            $api->register($router);
            $_SERVER['REQUEST_METHOD'] = 'GET';
            $_SERVER['REQUEST_URI'] = '/api/v1/repos';
            if ($header === null) {
                unset($_SERVER['HTTP_AUTHORIZATION']);
            } else {
                $_SERVER['HTTP_AUTHORIZATION'] = $header;
            }
            $capture = getenv('LIFEDASH_TEST_CAPTURE');
            putenv('LIFEDASH_TEST_CAPTURE=1');
            try {
                $router->dispatch();
                self::fail($label . ' reached the repo list.');
            } catch (CapturedResponse $response) {
                self::assertSame(403, $response->status, $label);
                self::assertIsArray($response->payload);
                self::assertStringContainsString('admin', (string) $response->payload['error'], $label);
            } finally {
                if ($capture === false) {
                    putenv('LIFEDASH_TEST_CAPTURE');
                } else {
                    putenv('LIFEDASH_TEST_CAPTURE=' . $capture);
                }
            }
        }
    }

    public function testNamesSymlinksAndAncestorDriftAreRefused(): void
    {
        $root = $this->scratch();
        $real = $root . '/real';
        mkdir($real);
        $outside = $root . '/outside';
        mkdir($outside);
        symlink($real, $root . '/link');
        $db = new RepoMemoryDatabase();
        $repos = new DevRepos($root . '/link', new GitHubSettings($db), new GitProcess());
        try {
            $repos->list();
            self::fail('A symlinked base was accepted.');
        } catch (ValidationException $e) {
            self::assertStringContainsString('symlink', $e->getMessage());
        }
        mkdir($root . '/link/nested');
        $drifted = new DevRepos($root . '/link/nested', new GitHubSettings($db), new GitProcess());
        try {
            $drifted->list();
            self::fail('An ancestor symlink was accepted.');
        } catch (ValidationException $e) {
            self::assertStringContainsString('leaves', $e->getMessage());
        }

        mkdir($real . '/srv');
        $base = $real . '/srv/dev';
        mkdir($base);
        symlink($outside, $base . '/jump');
        $live = new DevRepos($base, new GitHubSettings($db), new GitProcess());
        try {
            $live->status('jump');
            self::fail('A symlinked repository was accepted.');
        } catch (ValidationException $e) {
            self::assertStringContainsString('symlink', $e->getMessage());
        }
        foreach (['.', '..', '../etc', '-demo', 'a/b', "bad\0", 'settings', 'clone', 'github'] as $name) {
            try {
                DevRepos::dirName($name);
                self::fail('Accepted directory name ' . $name);
            } catch (ValidationException) {
                self::assertTrue(true);
            }
        }
        try {
            DevRepos::branchName('-feature');
            self::fail('A leading hyphen branch was accepted.');
        } catch (ValidationException) {
            self::assertTrue(true);
        }
    }

    public function testDirtyPullEnvCommitAndProtectedPush(): void
    {
        if (!is_executable('/usr/bin/git')) {
            self::markTestSkipped('git is not installed.');
        }
        $root = $this->scratch();
        $base = $root . '/srv/dev';
        mkdir($base, 0777, true);
        $repo = $base . '/demo';
        $this->git(['init', '-b', 'main', $repo]);
        $this->git(['-C', $repo, '-c', 'user.email=test@example.com', '-c', 'user.name=Test', 'commit', '--allow-empty', '-m', 'init']);
        file_put_contents($repo . '/README.md', "hello\n");
        $this->git(['-C', $repo, 'add', 'README.md']);
        $this->git(['-C', $repo, '-c', 'user.email=test@example.com', '-c', 'user.name=Test', 'commit', '-m', 'readme']);
        file_put_contents($repo . '/README.md', "dirty\n");

        $pulled = false;
        $git = new GitProcess(function (string $cwd, array $args, ?string $token) use (&$pulled): ?array {
            if (in_array('pull', $args, true) || in_array('push', $args, true)) {
                $pulled = true;
                throw new \RuntimeException('git ' . implode(' ', $args));
            }

            return null;
        });
        $db = new RepoMemoryDatabase();
        Config::overlay('APP_SECRET', 'unit-test-app-secret-value');
        $settings = new GitHubSettings($db);
        $settings->save(['token' => 'ghp_unitTestTokenValue1234567890', 'owners' => ['davidmcferrin-spec']], 1);
        $repos = new DevRepos($base, $settings, $git);
        try {
            $repos->pull('demo');
            self::fail('A dirty tree was pulled.');
        } catch (ValidationException $e) {
            self::assertStringContainsString('dirty', $e->getMessage());
        }
        self::assertFalse($pulled);

        file_put_contents($repo . '/.env', "TOKEN=1\n");
        file_put_contents($repo . '/.env.local', "TOKEN=2\n");
        file_put_contents($repo . '/notes.env', "TOKEN=3\n");
        foreach (['.env', '.env.local', 'notes.env'] as $blocked) {
            try {
                $repos->commit('demo', 'do not save secrets', [$blocked]);
                self::fail($blocked . ' was committed.');
            } catch (ValidationException $e) {
                self::assertStringContainsString('blocked', $e->getMessage());
            }
        }
        $log = $this->gitOut(['-C', $repo, 'log', '--oneline']);
        self::assertStringNotContainsString('do not save secrets', $log);
        $fifo = $repo . '/pipe.fifo';
        if (!posix_mkfifo($fifo, 0600)) {
            self::fail('Could not create a fifo.');
        }
        try {
            $repos->commit('demo', 'do not read a pipe', ['pipe.fifo']);
            self::fail('A fifo was committed.');
        } catch (ValidationException $e) {
            self::assertStringContainsString('regular file', $e->getMessage());
        }

        $this->git(['-C', $repo, 'checkout', '--', 'README.md']);
        try {
            $repos->push('demo', true, false, '');
            self::fail('main was pushed.');
        } catch (ValidationException $e) {
            self::assertStringContainsString('main', $e->getMessage());
        }
        $this->git(['-C', $repo, 'checkout', '-b', 'master']);
        try {
            $repos->push('demo', true, false, '');
            self::fail('master was pushed.');
        } catch (ValidationException $e) {
            self::assertStringContainsString('master', $e->getMessage());
        }
        $this->git(['-C', $repo, 'checkout', 'main']);
        try {
            $repos->push('demo', false, false, '');
            self::fail('Push ran without confirm.');
        } catch (ValidationException $e) {
            self::assertStringContainsString('confirm', $e->getMessage());
        }
        $repos->createBranch('demo', 'feature');
        try {
            $repos->push('demo', true, true, '');
            self::fail('A force push was accepted.');
        } catch (ValidationException $e) {
            self::assertStringContainsString('Force', $e->getMessage());
        }
        try {
            $repos->push('demo', true, false, '+feature');
            self::fail('A plus refspec was accepted.');
        } catch (ValidationException $e) {
            self::assertStringContainsString('Force', $e->getMessage());
        }
        self::assertFalse($pulled);

        $seen = [];
        $recording = new GitProcess(function (string $cwd, array $args, ?string $token) use (&$seen): ?array {
            if (!in_array('push', $args, true)) {
                return null;
            }
            $seen = ['args' => $args, 'token' => $token];

            return ['code' => 0, 'out' => '', 'err' => '', 'truncated' => false];
        });
        $this->git(['-C', $repo, 'remote', 'add', 'origin', 'https://github.com/davidmcferrin-spec/demo.git']);
        $pushing = new DevRepos($base, $settings, $recording);
        $result = $pushing->push('demo', true, false, '');
        self::assertSame('feature', $result['branch']);
        self::assertNotContains('--force', $seen['args']);
        self::assertNotContains('--force-with-lease', $seen['args']);
        self::assertNotContains('ghp_unitTestTokenValue1234567890', $seen['args']);
        self::assertSame('ghp_unitTestTokenValue1234567890', $seen['token']);
        self::assertContains('HEAD:refs/heads/feature', $seen['args']);
    }

    public function testTokenIsRedactedAndNeverStoredInGitConfig(): void
    {
        $token = 'ghp_unitTestTokenValue1234567890';
        $dirty = 'https://x-access-token:' . $token . '@github.com/davidmcferrin-spec/demo.git';
        $clean = GitProcess::sanitizeRemote($dirty);
        self::assertSame('https://github.com/davidmcferrin-spec/demo.git', $clean);
        self::assertStringNotContainsString($token, GitProcess::redact('remote ' . $dirty . ' failed', $token));
        $audit = ApiRunner::reposAudit([
            'name' => 'demo',
            'remote' => $dirty,
            'diff' => 'token ' . $token,
            'token' => $token,
            'action' => 'status',
        ]);
        $encoded = json_encode($audit, JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString($token, $encoded);
        self::assertStringNotContainsString('diff', $encoded);
        self::assertSame('repos', $audit['entity']);

        if (!is_executable('/usr/bin/git')) {
            self::markTestSkipped('git is not installed.');
        }
        $root = $this->scratch();
        $base = $root . '/srv/dev';
        mkdir($base, 0777, true);
        $repo = $base . '/demo';
        $this->git(['init', '-b', 'main', $repo]);
        $this->git(['-C', $repo, 'remote', 'add', 'origin', $dirty]);
        $db = new RepoMemoryDatabase();
        Config::overlay('APP_SECRET', 'unit-test-app-secret-value');
        $settings = new GitHubSettings($db);
        $settings->save(['token' => $token], 1);
        $view = $settings->view();
        self::assertTrue($view['token_set']);
        self::assertStringNotContainsString($token, json_encode($view, JSON_THROW_ON_ERROR));
        self::assertArrayNotHasKey($token, $db->rows);
        $stored = implode("\n", $db->rows);
        self::assertStringNotContainsString($token, $stored);

        $status = (new DevRepos($base, $settings, new GitProcess()))->status('demo');
        self::assertSame('https://github.com/davidmcferrin-spec/demo.git', $status['remote']);
        $config = (string) file_get_contents($repo . '/.git/config');
        self::assertStringNotContainsString($token, $config);
        self::assertStringNotContainsString('x-access-token', $config);
    }

    public function testCloneUsesAskpassAndCanJoinTheFilesystemAllowlist(): void
    {
        $root = $this->scratch();
        $base = $root . '/srv/dev';
        mkdir($base, 0777, true);
        $bin = $root . '/git';
        file_put_contents($bin, <<<'PHP'
#!/usr/bin/env php
<?php
$argvList = $argv;
$token = getenv('LIFEDASH_GIT_TOKEN') ?: '';
$blob = json_encode($argvList);
$line = json_encode([
    'leaked' => $token !== '' && str_contains((string) $blob, $token),
    'has_env' => $token !== '',
    'askpass' => getenv('GIT_ASKPASS') ?: '',
    'argv' => $argvList,
]) . "\n";
file_put_contents(__DIR__ . '/spy.json', $line, FILE_APPEND);
if (in_array('clone', $argvList, true)) {
    $dest = $argvList[count($argvList) - 1];
    $url = $argvList[count($argvList) - 2];
    if (is_dir($dest) || !mkdir($dest, 0777, true) || !mkdir($dest . '/.git', 0777, true)) {
        exit(2);
    }
    file_put_contents($dest . '/.git/config', "[remote \"origin\"]\n\turl = {$url}\n");
    exit(0);
}
if (in_array('set-url', $argvList, true)) {
    $url = $argvList[count($argvList) - 1];
    file_put_contents(getcwd() . '/.git/config', "[remote \"origin\"]\n\turl = {$url}\n");
    exit(0);
}
exit(0);
PHP);
        chmod($bin, 0755);
        $db = new RepoMemoryDatabase();
        Config::overlay('APP_SECRET', 'unit-test-app-secret-value');
        $token = 'ghp_cloneTestTokenValue1234567890';
        $settings = new GitHubSettings($db);
        $settings->save(['token' => $token, 'owners' => ['davidmcferrin-spec']], 1);
        $git = new GitProcess(null, $bin);
        $files = new FilesystemSettings($db);
        $repos = new DevRepos($base, $settings, $git, $files, [$base . '/'], 7);
        try {
            $repos->clone('other-owner', 'demo', '', false);
            self::fail('An owner outside the allowlist was cloned.');
        } catch (ValidationException $e) {
            self::assertStringContainsString('allowlist', $e->getMessage());
        }
        $cloned = $repos->clone('davidmcferrin-spec', 'demo', '', true);
        self::assertSame('demo', $cloned['name']);
        self::assertSame($base . '/demo', $cloned['path']);
        self::assertTrue($cloned['allowlisted']);
        $config = (string) file_get_contents($base . '/demo/.git/config');
        self::assertStringNotContainsString($token, $config);
        self::assertStringContainsString('https://github.com/davidmcferrin-spec/demo.git', $config);
        $spy = (string) file_get_contents($root . '/spy.json');
        self::assertStringNotContainsString($token, $spy);
        self::assertStringContainsString('"leaked":false', $spy);
        self::assertStringContainsString('"has_env":true', $spy);
        self::assertStringContainsString('git-askpass', $spy);
        $roots = $files->roots();
        self::assertSame('demo', $roots[0]['name']);
        self::assertSame($base . '/demo', $roots[0]['path']);
    }

    public function testDirectoryPathsCannotCommitSecrets(): void
    {
        if (!is_executable('/usr/bin/git')) {
            self::markTestSkipped('git is not installed.');
        }
        $root = $this->scratch();
        $base = $root . '/srv/dev';
        mkdir($base, 0777, true);
        $repo = $base . '/demo';
        $this->git(['init', '-b', 'main', $repo]);
        $this->git(['-C', $repo, '-c', 'user.email=test@example.com', '-c', 'user.name=Test', 'commit', '--allow-empty', '-m', 'init']);
        $head = trim($this->gitOut(['-C', $repo, 'rev-parse', 'HEAD']));
        mkdir($repo . '/sub');
        file_put_contents($repo . '/sub/.env', "TOKEN=1\n");
        $repos = new DevRepos($base, new GitHubSettings(new RepoMemoryDatabase()), new GitProcess());
        try {
            $repos->commit('demo', 'sneak a directory', ['sub']);
            self::fail('An untracked secret under a directory was committed.');
        } catch (ValidationException $e) {
            self::assertStringContainsString('directory', $e->getMessage());
        }
        self::assertSame($head, trim($this->gitOut(['-C', $repo, 'rev-parse', 'HEAD'])));
        self::assertStringNotContainsString('.env', $this->gitOut(['-C', $repo, 'diff', '--cached', '--name-only']));

        $this->git(['-C', $repo, 'add', '--', 'sub/.env']);
        try {
            $repos->commit('demo', 'sneak a staged directory', ['sub']);
            self::fail('A directory with a staged secret was committed.');
        } catch (ValidationException $e) {
            self::assertStringContainsString('directory', $e->getMessage());
        }
        try {
            $repos->commit('demo', 'sneak staged secrets', []);
            self::fail('A staged secret was committed.');
        } catch (ValidationException $e) {
            self::assertStringContainsString('blocked', $e->getMessage());
        }
        self::assertSame($head, trim($this->gitOut(['-C', $repo, 'rev-parse', 'HEAD'])));
        self::assertStringNotContainsString('.env', $this->gitOut(['-C', $repo, 'ls-tree', '-r', '--name-only', 'HEAD']));
    }

    public function testHostileGitConfigDoesNotRunOrRedirect(): void
    {
        if (!is_executable('/usr/bin/git')) {
            self::markTestSkipped('git is not installed.');
        }
        $root = $this->scratch();
        $base = $root . '/srv/dev';
        mkdir($base, 0777, true);
        $repo = $base . '/demo';
        $this->git(['init', '-b', 'main', $repo]);
        $this->git(['-C', $repo, '-c', 'user.email=test@example.com', '-c', 'user.name=Test', 'commit', '--allow-empty', '-m', 'init']);
        $this->git(['-C', $repo, 'checkout', '-b', 'feature']);
        $this->git(['-C', $repo, 'remote', 'add', 'origin', 'https://github.com/davidmcferrin-spec/demo.git']);
        file_put_contents($repo . '/README.md', "hello\n");
        file_put_contents($repo . '/.gitattributes', "* filter=secret diff=evil\n");
        $marker = $root . '/marker';
        $script = $root . '/run.sh';
        $included = $root . '/included.gitconfig';
        file_put_contents($script, "#!/bin/sh\ntouch " . escapeshellarg($marker) . "\n");
        chmod($script, 0755);
        file_put_contents($included, "[core]\n\tfsmonitor = {$script}\n");
        $config = $repo . '/.git/config';
        $original = (string) file_get_contents($config);
        $ran = false;
        $git = new GitProcess(function (string $cwd, array $args, ?string $token) use (&$ran): ?array {
            foreach (['push', 'fetch', 'pull', 'commit', 'add', 'diff', 'status'] as $cmd) {
                if (in_array($cmd, $args, true)) {
                    $ran = true;
                }
            }

            return null;
        });
        $db = new RepoMemoryDatabase();
        Config::overlay('APP_SECRET', 'unit-test-app-secret-value');
        $settings = new GitHubSettings($db);
        $settings->save(['token' => 'ghp_unitTestTokenValue1234567890', 'owners' => ['davidmcferrin-spec']], 1);
        $repos = new DevRepos($base, $settings, $git);
        $blocks = [
            'status' => "[include]\n\tpath = {$included}\n",
            'status-if' => "[includeIf \"gitdir:/\"]\n\tpath = {$included}\n",
            'status-watch' => "[core]\n\tfsmonitor = {$script}\n",
            'commit' => "[filter \"secret\"]\n\tclean = {$script}\n",
            'diff' => "[diff \"evil\"]\n\ttextconv = {$script}\n",
            'push' => "[remote \"origin\"]\n\tpushurl = https://127.0.0.1:9/evil.git\n",
            'fetch' => "[remote \"origin\"]\n\tpushurl = https://127.0.0.1:9/evil.git\n",
            'pull' => "[remote \"origin\"]\n\tpushurl = https://127.0.0.1:9/evil.git\n",
        ];
        foreach ($blocks as $kind => $extra) {
            file_put_contents($config, $original . "\n" . $extra);
            @unlink($marker);
            $ran = false;
            try {
                if ($kind === 'commit') {
                    $repos->commit('demo', 'should not run the filter', ['README.md']);
                } elseif ($kind === 'diff') {
                    $repos->diff('demo', 'unstaged', '');
                } elseif ($kind === 'push') {
                    $repos->push('demo', true, false, '');
                } elseif ($kind === 'fetch') {
                    $repos->fetch('demo');
                } elseif ($kind === 'pull') {
                    $repos->pull('demo');
                } else {
                    $repos->status('demo');
                }
                self::fail($kind . ' accepted a hostile git config.');
            } catch (ValidationException $e) {
                self::assertTrue(
                    str_contains($e->getMessage(), 'not allowed') || str_contains($e->getMessage(), 'github.com'),
                    $kind . ' ' . $e->getMessage()
                );
            }
            self::assertFileDoesNotExist($marker, $kind);
            self::assertFalse($ran, $kind);
        }
        file_put_contents($config, $original);
    }

    public function testGitParserBypassesDoNotRunFilters(): void
    {
        if (!is_executable('/usr/bin/git')) {
            self::markTestSkipped('git is not installed.');
        }
        $root = $this->scratch();
        $base = $root . '/srv/dev';
        mkdir($base, 0777, true);
        $repo = $base . '/demo';
        $this->git(['init', '-b', 'main', $repo]);
        $this->git(['-C', $repo, '-c', 'user.email=test@example.com', '-c', 'user.name=Test', 'commit', '--allow-empty', '-m', 'init']);
        file_put_contents($repo . '/README.md', "hello\n");
        file_put_contents($repo . '/.gitattributes', "* filter=evil\n");
        $marker = $root . '/marker';
        $script = $root . '/run.sh';
        $included = $root . '/included.gitconfig';
        file_put_contents($script, "#!/bin/sh\ntouch " . escapeshellarg($marker) . "\n");
        chmod($script, 0755);
        file_put_contents($included, "[filter \"evil\"]\n\tclean = {$script}\n");
        $config = $repo . '/.git/config';
        $original = (string) file_get_contents($config);
        $work = $repo . '/.git/config.worktree';
        $ran = false;
        $git = new GitProcess(function (string $cwd, array $args, ?string $token) use (&$ran): ?array {
            foreach (['commit', 'add'] as $cmd) {
                if (in_array($cmd, $args, true)) {
                    $ran = true;
                }
            }

            return null;
        });
        $repos = new DevRepos($base, new GitHubSettings(new RepoMemoryDatabase()), $git);
        $cases = [
            'include-comment' => "[include] # c\n\tpath = {$included}\n",
            'includeif-comment' => "[includeIf \"gitdir:/x/\"] # c\n\tpath = {$included}\n",
            'same-line' => "[filter \"evil\"] clean = {$script}\n",
            'worktree' => "[extensions]\n\tworktreeConfig = true\n",
        ];
        foreach ($cases as $kind => $extra) {
            if (is_link($work) || file_exists($work)) {
                unlink($work);
            }
            file_put_contents($config, $original . "\n" . $extra);
            if ($kind === 'worktree') {
                file_put_contents($work, "[filter \"evil\"]\n\tclean = {$script}\n");
            }
            @unlink($marker);
            $ran = false;
            try {
                $repos->commit('demo', 'should not run the filter', ['README.md']);
                self::fail($kind . ' committed through a config parser bypass.');
            } catch (ValidationException $e) {
                self::assertStringContainsString('not allowed', $e->getMessage(), $kind);
            }
            self::assertFileDoesNotExist($marker, $kind);
            self::assertFalse($ran, $kind);
        }
        if (is_link($work) || file_exists($work)) {
            unlink($work);
        }
    }

    public function testBareValuesOtherThanFalseAreRefused(): void
    {
        $repos = new DevRepos('/srv/dev', new GitHubSettings(new RepoMemoryDatabase()), new GitProcess());
        $method = new \ReflectionMethod(DevRepos::class, 'listedKeyBlocked');
        self::assertFalse($method->invoke($repos, 'core.bare', 'false'));
        self::assertFalse($method->invoke($repos, 'core.bare', " false\n"));
        foreach (['true', 'yes', '1', 'on', 'TRUE', 'Yes'] as $value) {
            self::assertTrue($method->invoke($repos, 'core.bare', $value), $value);
        }
    }

    public function testMoreHostileConfigKeysAreRefused(): void
    {
        if (!is_executable('/usr/bin/git')) {
            self::markTestSkipped('git is not installed.');
        }
        $root = $this->scratch();
        $base = $root . '/srv/dev';
        mkdir($base, 0777, true);
        $repo = $base . '/demo';
        $this->git(['init', '-b', 'main', $repo]);
        $this->git(['-C', $repo, '-c', 'user.email=test@example.com', '-c', 'user.name=Test', 'commit', '--allow-empty', '-m', 'init']);
        file_put_contents($repo . '/README.md', "hello\n");
        $marker = $root . '/marker';
        $script = $root . '/run.sh';
        file_put_contents($script, "#!/bin/sh\ntouch " . escapeshellarg($marker) . "\n");
        chmod($script, 0755);
        $config = $repo . '/.git/config';
        $original = (string) file_get_contents($config);
        $ran = false;
        $git = new GitProcess(function (string $cwd, array $args, ?string $token) use (&$ran): ?array {
            foreach (['commit', 'add', 'status'] as $cmd) {
                if (in_array($cmd, $args, true)) {
                    $ran = true;
                }
            }

            return null;
        });
        $repos = new DevRepos($base, new GitHubSettings(new RepoMemoryDatabase()), $git);
        $cases = [
            'http' => "[http]\n\tproxy = http://127.0.0.1:9\n\tsslVerify = false\n",
            'gpg' => "[commit]\n\tgpgsign = true\n[gpg]\n\tprogram = {$script}\n",
            'worktree' => "[core]\n\tworktree = /\n",
            'submodule' => "[submodule]\n\trecurse = true\n",
            'bare' => "[core]\n\tbare = true\n",
            'bare-yes' => "[core]\n\tbare = yes\n",
            'bare-one' => "[core]\n\tbare = 1\n",
            'bare-on' => "[core]\n\tbare = on\n",
        ];
        foreach ($cases as $kind => $extra) {
            file_put_contents($config, $original . "\n" . $extra);
            @unlink($marker);
            $ran = false;
            try {
                if ($kind === 'gpg') {
                    $repos->commit('demo', 'should not sign', ['README.md']);
                } else {
                    $repos->status('demo');
                }
                self::fail($kind . ' was accepted.');
            } catch (ValidationException $e) {
                self::assertStringContainsString('not allowed', $e->getMessage(), $kind);
            }
            self::assertFileDoesNotExist($marker, $kind);
            self::assertFalse($ran, $kind);
        }
    }

    public function testOriginUrlIgnoresAnEarlierRemote(): void
    {
        if (!is_executable('/usr/bin/git')) {
            self::markTestSkipped('git is not installed.');
        }
        $root = $this->scratch();
        $base = $root . '/srv/dev';
        mkdir($base, 0777, true);
        $repo = $base . '/demo';
        $this->git(['init', '-b', 'main', $repo]);
        $this->git(['-C', $repo, '-c', 'user.email=test@example.com', '-c', 'user.name=Test', 'commit', '--allow-empty', '-m', 'init']);
        $origin = 'https://github.com/davidmcferrin-spec/demo.git';
        $upstream = 'https://x-access-token:ghp_unitTestTokenValue1234567890@github.com/other/secret.git';
        $config = $repo . '/.git/config';
        file_put_contents($config, (string) file_get_contents($config) . "\n[remote \"upstream\"]\n\turl = {$upstream}\n\tfetch = +refs/heads/*:refs/remotes/upstream/*\n[remote \"origin\"]\n\turl = {$origin}\n\tfetch = +refs/heads/*:refs/remotes/origin/*\n");
        $before = (string) file_get_contents($config);
        $repos = new DevRepos($base, new GitHubSettings(new RepoMemoryDatabase()), new GitProcess());
        $status = $repos->status('demo');
        self::assertSame($origin, $status['remote']);
        self::assertStringNotContainsString('ghp_unitTestTokenValue1234567890', (string) json_encode($status));
        $after = (string) file_get_contents($config);
        self::assertSame($before, $after);
        self::assertStringContainsString("url = {$origin}", $after);
        self::assertStringContainsString("url = {$upstream}", $after);
    }

    public function testUnbornBranchIsNamed(): void
    {
        if (!is_executable('/usr/bin/git')) {
            self::markTestSkipped('git is not installed.');
        }
        $root = $this->scratch();
        $base = $root . '/srv/dev';
        mkdir($base, 0777, true);
        $repo = $base . '/demo';
        $this->git(['init', '-b', 'topic', $repo]);
        $repos = new DevRepos($base, new GitHubSettings(new RepoMemoryDatabase()), new GitProcess());
        $status = $repos->status('demo');
        self::assertSame('topic', $status['branch']);
        self::assertNull($status['head']);
        self::assertSame($repo, $status['path']);
        $listed = $repos->list();
        self::assertSame($repo, $listed['repos'][0]['path']);
        file_put_contents($repo . '/.git/config.worktree', "blocked\n");
        $broken = $repos->list();
        self::assertSame($repo, $broken['repos'][0]['path']);
        self::assertArrayHasKey('error', $broken['repos'][0]);
    }

    public function testGitInvocationDisablesRepoCommands(): void
    {
        $seen = [];
        $git = new GitProcess(function (string $cwd, array $args, ?string $token) use (&$seen): array {
            $seen = $args;

            return ['code' => 0, 'out' => '', 'err' => '', 'truncated' => false];
        });
        $git->run(sys_get_temp_dir(), ['diff', '--', 'README.md'], null, 5);
        self::assertContains('core.fsmonitor=false', $seen);
        self::assertContains('commit.gpgsign=false', $seen);
        self::assertContains('submodule.recurse=false', $seen);
        self::assertContains('protocol.file.allow=never', $seen);
        self::assertContains('protocol.ext.allow=never', $seen);
        self::assertContains('diff.external=', $seen);
        self::assertContains('core.pager=cat', $seen);
        self::assertContains('credential.helper=', $seen);
        $hooks = '';
        foreach ($seen as $arg) {
            if (str_starts_with($arg, 'core.hooksPath=')) {
                $hooks = substr($arg, strlen('core.hooksPath='));
            }
        }
        self::assertNotSame('', $hooks);
        self::assertStringStartsWith(ROOT_DIR . '/storage/git-private/', $hooks);
        self::assertStringNotContainsString('/tmp/lifedash-git', $hooks);
        $diffAt = array_search('diff', $seen, true);
        self::assertIsInt($diffAt);
        self::assertSame('--no-ext-diff', $seen[$diffAt + 1]);
        self::assertSame('--no-textconv', $seen[$diffAt + 2]);
        self::assertFalse(is_link($hooks));
        self::assertSame(0700, fileperms($hooks) & 0777);
        self::assertSame(posix_geteuid(), fileowner($hooks));
    }

    public function testPrivateGitDirectoryRejectsASymlink(): void
    {
        $root = ROOT_DIR . '/storage/git-private';
        $backup = ROOT_DIR . '/storage/git-private-backup-' . bin2hex(random_bytes(3));
        $moved = false;
        if (is_link($root)) {
            unlink($root);
        } elseif (is_dir($root)) {
            rename($root, $backup);
            $moved = true;
        }
        if (!is_dir(dirname($root))) {
            mkdir(dirname($root), 0755, true);
        }
        symlink(sys_get_temp_dir(), $root);
        $git = new GitProcess(function (): array {
            return ['code' => 0, 'out' => '', 'err' => '', 'truncated' => false];
        });
        try {
            try {
                $git->run(sys_get_temp_dir(), ['status'], null, 5);
                self::fail('A symlinked private directory was accepted.');
            } catch (ValidationException $e) {
                self::assertStringContainsString('prepare git', $e->getMessage());
            }
        } finally {
            if (is_link($root)) {
                unlink($root);
            }
            if ($moved && is_dir($backup)) {
                rename($backup, $root);
            }
        }

        if (!is_dir($root)) {
            mkdir($root, 0700, true);
        }
        $hooks = $root . '/lifedash-git-hooks';
        $hookBackup = $hooks . '-backup';
        $hookMoved = false;
        if (is_link($hooks)) {
            unlink($hooks);
        } elseif (file_exists($hooks)) {
            rename($hooks, $hookBackup);
            $hookMoved = true;
        }
        symlink(sys_get_temp_dir(), $hooks);
        try {
            try {
                $git->run(sys_get_temp_dir(), ['status'], null, 5);
                self::fail('A symlinked hooks directory was accepted.');
            } catch (ValidationException $e) {
                self::assertStringContainsString('prepare git', $e->getMessage());
            }
        } finally {
            if (is_link($hooks)) {
                unlink($hooks);
            }
            if ($hookMoved) {
                rename($hookBackup, $hooks);
            }
        }
    }

    public function testPoolLeavesOpenBasedirUnset(): void
    {
        $pool = (string) file_get_contents(dirname(__DIR__, 2) . '/deploy/php/lifedash-pool.conf');
        self::assertDoesNotMatchRegularExpression('/^php_admin_value\[open_basedir\]/m', $pool);
        self::assertStringContainsString('admin filesystem allowlist', $pool);
        $dropin = (string) file_get_contents(dirname(__DIR__, 2) . '/deploy/systemd/php-fpm-lifedash.conf');
        self::assertStringNotContainsString('ReadWritePaths=', $dropin);
        self::assertTrue(is_executable(dirname(__DIR__, 2) . '/scripts/git-askpass'));
    }

    public function testSandboxRootDefaultsAndSettingsRoundTrip(): void
    {
        Config::overlay('APP_SECRET', 'unit-test-app-secret-value');
        $settings = new GitHubSettings(new RepoMemoryDatabase());
        self::assertSame('/srv/dev/sandbox', $settings->root());
        $saved = $settings->save(['root' => '/srv/dev/sandbox/work', 'owners' => ['davidmcferrin-spec']], 1);
        self::assertSame('/srv/dev/sandbox/work', $saved['root']);
        self::assertSame('/srv/dev/sandbox/work', $settings->root());
        $cleared = $settings->save(['root' => ''], 1);
        self::assertSame('/srv/dev/sandbox', $cleared['root']);
        try {
            $settings->save(['root' => '/tmp/elsewhere'], 1);
            self::fail('A root outside /srv/dev was saved.');
        } catch (ValidationException $e) {
            self::assertStringContainsString('/srv/dev', $e->getMessage());
        }
        foreach (['/srv/dev/.', '/srv/dev/./sandbox', '/srv/dev/sandbox/.', '/srv/dev/foo/../sandbox'] as $root) {
            try {
                GitHubSettings::parseRoot($root);
                self::fail('Accepted checkout root ' . $root);
            } catch (ValidationException $e) {
                self::assertStringContainsString('/srv/dev', $e->getMessage());
            }
        }
        self::assertSame('/srv/dev/my.repo', GitHubSettings::parseRoot('/srv/dev/my.repo'));
    }

    public function testDevDirPermissionScript(): void
    {
        $script = dirname(__DIR__) . '/shell/dev-dir-perms.sh';
        $proc = proc_open(['bash', $script], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $out = is_resource($proc) ? (string) stream_get_contents($pipes[1]) : '';
        $err = is_resource($proc) ? (string) stream_get_contents($pipes[2]) : '';
        if (!is_resource($proc)) {
            self::fail('Could not run the dev directory permission script.');
        }
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);
        self::assertSame(0, $code, trim($err . "\n" . $out));
        self::assertStringContainsString('ok', $out);
    }

    public function testDeleteAndMoveStayInsideTheRepoDirectory(): void
    {
        $root = $this->scratch();
        $base = $root . '/srv/dev/sandbox';
        $outside = $root . '/outside';
        $allowed = $root . '/allowed';
        mkdir($base, 0777, true);
        mkdir($outside, 0777, true);
        mkdir($allowed, 0777, true);
        file_put_contents($outside . '/keep.txt', "stay\n");
        mkdir($base . '/demo/.git', 0777, true);
        file_put_contents($base . '/demo/README.md', "hello\n");
        symlink($outside, $base . '/jump');
        symlink($outside . '/keep.txt', $base . '/demo/linked.txt');

        $db = new RepoMemoryDatabase();
        Config::overlay('APP_SECRET', 'unit-test-app-secret-value');
        $filesystem = new FilesystemSettings($db);
        $filesystem->save([
            'roots' => [
                ['name' => 'box', 'path' => $allowed, 'write' => true],
                ['name' => 'look', 'path' => $outside, 'write' => false],
            ],
        ], 1, [$root . '/']);
        $repos = new DevRepos($base, new GitHubSettings($db), new GitProcess(), $filesystem, [$root . '/']);

        try {
            $repos->delete('demo', false);
            self::fail('Delete ran without confirm.');
        } catch (ValidationException $e) {
            self::assertStringContainsString('confirm', $e->getMessage());
        }
        self::assertDirectoryExists($base . '/demo');
        try {
            $repos->delete('..', true);
            self::fail('Delete accepted a parent path.');
        } catch (ValidationException) {
            self::assertDirectoryExists($base);
        }
        try {
            $repos->delete('jump', true);
            self::fail('A symlink was deleted.');
        } catch (ValidationException $e) {
            self::assertStringContainsString('symlink', $e->getMessage());
        }
        self::assertFileExists($outside . '/keep.txt');

        $removed = $repos->delete('demo', true);
        self::assertSame('delete', $removed['action']);
        self::assertDirectoryDoesNotExist($base . '/demo');
        self::assertFileExists($outside . '/keep.txt');

        mkdir($base . '/demo/.git', 0777, true);
        file_put_contents($base . '/demo/README.md', "again\n");
        try {
            $repos->move('demo', 'other', $outside, true);
            self::fail('A read-only allowlist accepted a move.');
        } catch (ValidationException $e) {
            self::assertStringContainsString('writable', $e->getMessage());
        }
        self::assertDirectoryExists($base . '/demo');
        try {
            $repos->move('demo', 'other', '/etc', true);
            self::fail('A move outside the allowlist was accepted.');
        } catch (ValidationException $e) {
            self::assertStringContainsString('leaves', $e->getMessage());
        }
        mkdir($base . '/taken');
        try {
            $repos->move('demo', 'taken', '', true);
            self::fail('A colliding rename was accepted.');
        } catch (ValidationException $e) {
            self::assertStringContainsString('exists', $e->getMessage());
        }
        self::assertDirectoryExists($base . '/demo');

        $renamed = $repos->move('demo', 'demo-2', '', true);
        self::assertSame('demo-2', $renamed['name']);
        self::assertDirectoryDoesNotExist($base . '/demo');
        self::assertFileExists($base . '/demo-2/README.md');

        $moved = $repos->move('demo-2', '', $allowed, true);
        self::assertSame($allowed . '/demo-2', $moved['path']);
        self::assertFileExists($allowed . '/demo-2/README.md');
        self::assertDirectoryDoesNotExist($base . '/demo-2');
    }

    public function testMoveRefusesNestedCheckoutsAndReadOnlyChildren(): void
    {
        $root = $this->scratch();
        $base = $root . '/srv/dev/sandbox';
        $allowed = $root . '/allowed';
        $locked = $allowed . '/locked';
        mkdir($base . '/demo/.git', 0777, true);
        mkdir($base . '/other/.git', 0777, true);
        mkdir($locked . '/deeper', 0777, true);
        file_put_contents($base . '/demo/README.md', "stay\n");

        $db = new RepoMemoryDatabase();
        Config::overlay('APP_SECRET', 'unit-test-app-secret-value');
        $filesystem = new FilesystemSettings($db);
        $filesystem->save([
            'roots' => [
                ['name' => 'box', 'path' => $allowed, 'write' => true],
                ['name' => 'sealed', 'path' => $locked, 'write' => false],
            ],
        ], 1, [$root . '/']);
        $repos = new DevRepos($base, new GitHubSettings($db), new GitProcess(), $filesystem, [$root . '/']);

        foreach ([$base . '/other', $base . '/other/.git'] as $destination) {
            try {
                $repos->move('demo', 'landed', $destination, true);
                self::fail('Move into ' . $destination . ' was accepted.');
            } catch (ValidationException) {
                self::assertDirectoryExists($base . '/demo');
                self::assertDirectoryDoesNotExist($destination . '/landed');
            }
        }
        foreach ([$locked, $locked . '/deeper'] as $destination) {
            try {
                $repos->move('demo', 'landed', $destination, true);
                self::fail('Move into read-only ' . $destination . ' was accepted.');
            } catch (ValidationException $e) {
                self::assertStringContainsString('writable', $e->getMessage());
            }
            self::assertDirectoryExists($base . '/demo');
            self::assertDirectoryDoesNotExist($destination . '/landed');
        }
    }

    public function testDeleteAndMoveRefuseADirectoryThatIsNotAGitRepository(): void
    {
        $root = $this->scratch();
        $base = $root . '/srv/dev/sandbox';
        mkdir($base . '/loose', 0777, true);
        file_put_contents($base . '/loose/note.txt', "keep\n");
        $repos = new DevRepos($base, new GitHubSettings(new RepoMemoryDatabase()), new GitProcess());

        try {
            $repos->delete('loose', true);
            self::fail('A non-git directory was deleted.');
        } catch (ValidationException $e) {
            self::assertStringContainsString('git repository', $e->getMessage());
        }
        try {
            $repos->move('loose', 'renamed', '', true);
            self::fail('A non-git directory was moved.');
        } catch (ValidationException $e) {
            self::assertStringContainsString('git repository', $e->getMessage());
        }
        self::assertFileExists($base . '/loose/note.txt');
        self::assertDirectoryDoesNotExist($base . '/renamed');
    }

    public function testGitHubCatalogFiltersClonesAndErrorsWithoutCallingTheNetwork(): void
    {
        $root = $this->scratch();
        $base = $root . '/sandbox';
        mkdir($base . '/life-dashboard/.git', 0777, true);
        file_put_contents($base . '/life-dashboard/.git/config', "[remote \"origin\"]\n\turl = https://user:ghp_superSecretTokenValue@github.com/davidmcferrin-spec/life-dashboard.git\n");
        mkdir($base . '/notes/.git', 0777, true);
        file_put_contents($base . '/notes/.git/config', "[remote \"origin\"]\n\turl = https://github.com/other/notes.git\n");
        mkdir($base . '/bare-name/.git', 0777, true);
        symlink($root, $base . '/linked');

        Config::overlay('APP_SECRET', 'unit-test-app-secret-value');
        $db = new RepoMemoryDatabase();
        $settings = new GitHubSettings($db);
        $token = 'ghp_unitTestTokenValue1234567890';
        $calls = 0;
        $catalog = new GitHubCatalog($settings, $base, function () use (&$calls): array {
            $calls++;

            return ['status' => 500, 'headers' => '', 'body' => '', 'error' => null];
        });
        $missing = $catalog->list('');
        self::assertSame(0, $calls);
        self::assertFalse($missing['configured']);
        self::assertSame('/settings/agents#github-repos', $missing['settings_path']);
        self::assertSame([], $missing['repos']);
        self::assertStringNotContainsString($token, json_encode($missing));

        $settings->save(['token' => $token, 'owners' => ['DavidMcFerrin-Spec']], 1);
        $pages = [];
        $catalog = new GitHubCatalog($settings, $base, function (string $url, string $sent) use (&$pages, $token): array {
            self::assertSame($token, $sent);
            self::assertStringNotContainsString($token, $url);
            self::assertStringStartsWith('https://api.github.com/user/repos', $url);
            $pages[] = $url;
            if (!str_contains($url, 'page=2')) {
                return [
                    'status' => 200,
                    'headers' => 'Link: <https://evil.example/user/repos?page=2>; rel="next", <https://api.github.com/user/repos?page=2&per_page=100>; rel="next"',
                    'body' => json_encode([
                        [
                            'name' => 'life-dashboard',
                            'private' => true,
                            'visibility' => 'private',
                            'default_branch' => 'main',
                            'updated_at' => '2026-12-18T12:00:00Z',
                            'description' => 'Home dashboard',
                            'owner' => ['login' => 'davidmcferrin-spec'],
                        ],
                        [
                            'name' => 'other-app',
                            'private' => false,
                            'visibility' => 'public',
                            'default_branch' => 'main',
                            'description' => 'not allowed',
                            'owner' => ['login' => 'someone-else'],
                        ],
                        [
                            'name' => 'bare-name',
                            'private' => false,
                            'visibility' => 'public',
                            'default_branch' => 'trunk',
                            'description' => 'Local folder',
                            'owner' => ['login' => 'davidmcferrin-spec'],
                        ],
                    ]),
                ];
            }

            return [
                'status' => 200,
                'headers' => '',
                'body' => json_encode([
                    [
                        'name' => 'notes',
                        'private' => false,
                        'visibility' => 'public',
                        'description' => 'Second page',
                        'owner' => ['login' => 'davidmcferrin-spec'],
                    ],
                ]),
            ];
        });
        $listed = $catalog->list('');
        self::assertCount(2, $pages);
        self::assertStringNotContainsString('evil.example', implode(' ', $pages));
        self::assertCount(3, $listed['repos']);
        self::assertTrue($listed['repos'][0]['cloned']);
        self::assertSame('life-dashboard', $listed['repos'][0]['directory']);
        self::assertSame('private', $listed['repos'][0]['visibility']);
        $names = array_column($listed['repos'], 'name');
        self::assertNotContains('other-app', $names);
        self::assertContains('bare-name', $names);
        self::assertContains('notes', $names);
        $bare = $listed['repos'][array_search('bare-name', $names, true)];
        self::assertTrue($bare['cloned']);
        self::assertSame('bare-name', $bare['directory']);
        $notes = $listed['repos'][array_search('notes', $names, true)];
        self::assertFalse($notes['cloned']);
        self::assertStringNotContainsString('ghp_superSecretTokenValue', json_encode($listed));
        self::assertStringNotContainsString($token, json_encode($listed));

        $filtered = $catalog->list('dashboard');
        self::assertSame(['life-dashboard'], array_column($filtered['repos'], 'name'));

        $refused = new GitHubCatalog($settings, $base, function (): array {
            return ['status' => 401, 'headers' => '', 'body' => 'ghp_unitTestTokenValue1234567890', 'error' => null];
        });
        try {
            $refused->list('');
            self::fail('A refused token was treated as a list.');
        } catch (ValidationException $e) {
            self::assertStringContainsString('refused', $e->getMessage());
            self::assertStringNotContainsString($token, $e->getMessage());
        }
        $limited = new GitHubCatalog($settings, $base, function (): array {
            return ['status' => 403, 'headers' => "X-RateLimit-Remaining: 0\n", 'body' => '', 'error' => null];
        });
        try {
            $limited->list('');
            self::fail('A rate limit was treated as a list.');
        } catch (ValidationException $e) {
            self::assertStringContainsString('rate limit', $e->getMessage());
        }
        $offline = new GitHubCatalog($settings, $base, function (): array {
            return ['status' => 0, 'headers' => '', 'body' => '', 'error' => 'timed out while holding ghp_unitTestTokenValue1234567890'];
        });
        try {
            $offline->list('');
            self::fail('A transport error was treated as a list.');
        } catch (ValidationException $e) {
            self::assertStringContainsString('reached', $e->getMessage());
            self::assertStringNotContainsString($token, $e->getMessage());
        }
    }

    public function testListedCheckoutsFeedTheOpenCodeAllowlistAndASymlinkDoesNot(): void
    {
        $root = $this->scratch();
        $base = $root . '/sandbox';
        mkdir($base . '/demo/.git', 0777, true);
        mkdir($base . '/fresh/.git', 0777, true);
        mkdir($base . '/loose', 0777, true);
        symlink($base . '/loose', $base . '/linked');
        $git = new GitProcess(static function (string $cwd, array $args, ?string $token): array {
            unset($cwd, $args, $token);

            return [
                'code' => 1,
                'out' => '',
                'err' => 'no commits',
                'truncated' => false,
            ];
        });
        $listed = (new DevRepos($base, new GitHubSettings(new RepoMemoryDatabase()), $git))->list();
        $names = array_column($listed['repos'], 'name');
        sort($names);
        self::assertSame(['demo', 'fresh'], $names);
        self::assertNotContains('linked', $names);
        self::assertNotContains('loose', $names);

        $rows = [];
        foreach ($listed['repos'] as $row) {
            self::assertArrayHasKey('path', $row);
            self::assertSame($base . '/' . $row['name'], $row['path']);
            $rows[] = [
                'name' => $row['name'],
                'path' => '/srv/dev/sandbox/' . $row['name'],
                'error' => $row['error'] ?? null,
            ];
        }
        $resolve = static fn (string $path): string => $path;
        $manual = [
            ['name' => 'sandbox', 'path' => '/srv/dev/sandbox'],
            ['name' => 'demo', 'path' => '/srv/dev/sandbox/demo'],
        ];
        $allow = OpenCodeSettings::allowlist($manual, $rows, $resolve, true);
        self::assertSame(['demo', 'fresh', 'sandbox'], array_column($allow['repos'], 'name'));
        self::assertSame(['demo', 'fresh'], array_column($allow['discovered_repos'], 'name'));
        self::assertSame([['name' => 'sandbox', 'path' => '/srv/dev/sandbox']], $allow['additional_repos']);
        self::assertSame('/srv/dev/sandbox/demo', $allow['repos'][0]['path']);
    }

    private function scratch(): string
    {
        $this->base = sys_get_temp_dir() . '/ld-repos-' . bin2hex(random_bytes(4));
        mkdir($this->base, 0777, true);

        return $this->base;
    }

    /**
     * @param list<string> $args
     */
    private function git(array $args): void
    {
        $code = $this->gitCode($args, $out, $err);
        if ($code !== 0) {
            self::fail(trim($err . "\n" . $out));
        }
    }

    /**
     * @param list<string> $args
     */
    private function gitOut(array $args): string
    {
        $this->gitCode($args, $out, $err);
        return $out;
    }

    /**
     * @param list<string> $args
     */
    private function gitCode(array $args, ?string &$out, ?string &$err): int
    {
        $proc = proc_open(array_merge(['/usr/bin/git'], $args), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $out = is_resource($proc) ? (string) stream_get_contents($pipes[1]) : '';
        $err = is_resource($proc) ? (string) stream_get_contents($pipes[2]) : '';
        if (!is_resource($proc)) {
            return 127;
        }
        fclose($pipes[1]);
        fclose($pipes[2]);

        return proc_close($proc);
    }

    private function wipe(string $dir): void
    {
        if (is_link($dir) || !is_dir($dir)) {
            @unlink($dir);
            return;
        }
        $items = scandir($dir);
        if (!is_array($items)) {
            return;
        }
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $this->wipe($dir . '/' . $item);
        }
        @rmdir($dir);
    }
}

final class RepoMemberAuth extends Auth
{
    public function __construct(Database $db)
    {
        parent::__construct($db);
    }

    public function requireApiUser(): array
    {
        return [
            'id' => 9,
            'username' => 'member',
            'email' => 'member@example.com',
            'is_admin' => 0,
        ];
    }
}

final class RepoMemoryDatabase extends Database
{
    public function __construct()
    {
    }

    /** @var array<string, string> */
    public array $rows = [];

    public int $admin = 0;

    public function fetchOne(string $sql, array $params = []): ?array
    {
        if (str_contains($sql, 'api_tokens')) {
            return [
                'id' => 4,
                'user_id' => 9,
                'name' => 'member',
                'scopes' => 'repos:read',
                'revoked_at' => null,
                'expires_at' => null,
            ];
        }
        $key = (string) ($params[0] ?? '');
        if ((str_contains($sql, 'settings_registry') || str_contains($sql, 'system_settings')) && isset($this->rows[$key])) {
            if (str_contains($sql, 'value_encrypted') || str_contains($sql, 'settings_registry')) {
                return ['value_type' => 'secret', 'value_text' => null, 'value_encrypted' => $this->rows[$key]];
            }

            return ['id' => 1];
        }

        return null;
    }

    public function fetchScalar(string $sql, array $params = []): mixed
    {
        if (str_contains($sql, 'is_admin')) {
            return $this->admin;
        }

        return null;
    }

    public function execute(string $sql, array $params = []): int
    {
        $sql = ltrim($sql);
        if (str_starts_with($sql, 'INSERT') && (str_contains($sql, 'settings_registry') || str_contains($sql, 'system_settings'))) {
            $this->rows[(string) $params[0]] = (string) ($params[4] ?? $params[1]);

            return 1;
        }
        if (str_starts_with($sql, 'DELETE') && str_contains($sql, 'settings_registry')) {
            unset($this->rows[(string) ($params[0] ?? '')]);

            return 1;
        }
        if (str_starts_with($sql, 'UPDATE') && str_contains($sql, 'system_settings')) {
            $this->rows[(string) $params[2]] = (string) $params[0];

            return 1;
        }

        return 1;
    }

    public function fetchAll(string $sql, array $params = []): array
    {
        return [];
    }
}

final class RepoOAuthStore implements OAuthStore
{
    public function insertClient(array $client): int
    {
        return 1;
    }

    public function findClient(string $publicId): ?array
    {
        return null;
    }

    public function bindClient(int $id, int $userId, array $granted, int $now): void
    {
    }

    public function touchClient(int $id, int $now, ?string $transport = null): void
    {
    }

    public function revokeClient(int $id, int $userId, int $now): bool
    {
        return false;
    }

    public function findClientById(int $id): ?array
    {
        return null;
    }

    public function saveClient(int $id, int $userId, string $name, array $allowed): bool
    {
        return false;
    }

    public function liveTokenScopes(int $clientId): array
    {
        return [];
    }

    public function setTokenScopes(int $id, array $scopes): void
    {
    }

    public function listClients(int $userId): array
    {
        return [];
    }

    public function insertCode(array $code): void
    {
    }

    public function takeCode(string $codeHash, int $now): ?array
    {
        return null;
    }

    public function insertToken(array $token): int
    {
        return 1;
    }

    public function findAccess(string $tokenHash): ?array
    {
        if (!hash_equals(hash('sha256', 'ldoa_memberrepotoken'), $tokenHash)) {
            return null;
        }

        return [
            'id' => 8,
            'user_id' => 9,
            'scopes' => ['repos:read'],
            'client_name' => 'oauth-member',
            'client_row_id' => 3,
            'revoked_at' => null,
            'client_revoked_at' => null,
            'access_expires_at' => time() + 3600,
            'refresh_expires_at' => time() + 3600,
            'allowed_scopes' => null,
        ];
    }

    public function findRefresh(string $refreshHash): ?array
    {
        return null;
    }

    public function findPreviousRefresh(string $refreshHash): ?array
    {
        return null;
    }

    public function rotateToken(int $id, string $accessHash, string $refreshHash, string $previousHash, array $scopes, int $accessExp, int $refreshExp, int $now): void
    {
    }

    public function revokeToken(int $id, int $now): void
    {
    }

    public function revokeTokensForClient(int $clientId, int $now): void
    {
    }

    public function touchToken(int $id, int $now): void
    {
    }

    public function allowRate(string $bucket, int $limit, int $windowSeconds, int $now): bool
    {
        return true;
    }
}
