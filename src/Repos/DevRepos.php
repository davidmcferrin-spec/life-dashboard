<?php

declare(strict_types=1);

namespace Dashboard\Repos;

use Dashboard\Mcp\Filesystem;
use Dashboard\Mcp\FilesystemSettings;
use Dashboard\Support\NotFoundException;
use Dashboard\Support\ValidationException;

/**
 * Git checkouts under the configured repo directory, /srv/dev/sandbox unless settings say otherwise.
 * The directory is checked with realpath on every call.
 */
final class DevRepos
{
    /** @param list<string>|null $filesystemPrefixes */
    public function __construct(
        private readonly string $base,
        private readonly GitHubSettings $github,
        private readonly GitProcess $git,
        private readonly ?FilesystemSettings $filesystem = null,
        private readonly ?array $filesystemPrefixes = null,
        private readonly int $userId = 0,
    ) {}

    /**
     * @return array{repos: list<array<string, mixed>>}
     */
    public function list(): array
    {
        $base = $this->base();
        $names = scandir($base);
        if (!is_array($names)) {
            throw ValidationException::withFields(['path' => 'The repo directory could not be read.']);
        }
        $repos = [];
        foreach ($names as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $path = $base . '/' . $name;
            if (is_link($path) || !is_dir($path)) {
                continue;
            }
            try {
                self::dirName($name);
            } catch (ValidationException) {
                continue;
            }
            $real = realpath($path);
            if (!is_string($real) || $real !== $path) {
                continue;
            }
            $git = $path . '/.git';
            if (is_link($git) || !is_dir($git)) {
                continue;
            }
            try {
                $repos[] = $this->summary($path, $name);
            } catch (ValidationException $e) {
                $repos[] = [
                    'name' => $name,
                    'path' => $path,
                    'error' => GitProcess::clip(GitProcess::redact($e->getMessage())),
                ];
            }
            if (count($repos) >= 100) {
                break;
            }
        }

        return ['repos' => $repos];
    }

    /**
     * @return array<string, mixed>
     */
    public function status(string $name): array
    {
        $path = $this->existing($name);

        return $this->summary($path, self::dirName($name));
    }

    /**
     * @return array<string, mixed>
     */
    public function clone(string $owner, string $repo, string $name, bool $addToAllowlist): array
    {
        $owner = $this->allowedOwner($owner);
        $repo = self::dirName($repo);
        $name = $name === '' ? $repo : self::dirName($name);
        $dest = $this->existing($name, false);
        if (file_exists($dest) || is_link($dest)) {
            throw ValidationException::withFields(['name' => 'That directory already exists.']);
        }
        if ($addToAllowlist) {
            $this->requireFilesystem();
        }
        $url = 'https://github.com/' . $owner . '/' . $repo . '.git';
        $this->gitOk($this->base(), ['clone', '--', $url, $dest], true, 90);
        $this->workTree($dest);
        $this->gitOk($dest, ['remote', 'set-url', 'origin', $url], false, 15);
        $this->assertConfigClean($dest);
        $allowlisted = false;
        if ($addToAllowlist && $this->filesystem !== null) {
            $this->filesystem->includeRoot($name, $dest, false, $this->userId, $this->filesystemPrefixes);
            $allowlisted = true;
        }

        return [
            'name' => $name,
            'owner' => $owner,
            'repo' => $repo,
            'remote' => $url,
            'path' => $dest,
            'allowlisted' => $allowlisted,
            'action' => 'clone',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function delete(string $name, bool $confirm): array
    {
        if ($confirm !== true) {
            throw ValidationException::withFields(['confirm' => 'Delete requires confirm.']);
        }
        $base = $this->base();
        $name = self::dirName($name);
        $path = $this->existing($name);
        $this->workTree($path);
        if ($path === $base || !str_starts_with($path, $base . '/') || str_contains(substr($path, strlen($base) + 1), '/')) {
            throw ValidationException::withFields(['name' => 'Delete a directory directly inside the repo directory.']);
        }
        $this->removeTree($path);

        return ['name' => $name, 'path' => $path, 'action' => 'delete'];
    }

    /**
     * @return array<string, mixed>
     */
    public function move(string $name, string $newName, string $destination, bool $confirm): array
    {
        if ($confirm !== true) {
            throw ValidationException::withFields(['confirm' => 'Move requires confirm.']);
        }
        $base = $this->base();
        $name = self::dirName($name);
        $source = $this->existing($name);
        $this->workTree($source);
        $newName = $newName === '' ? $name : self::dirName($newName);
        $destDir = $this->checkedDestination($destination, $base);
        if ($destDir === $source || str_starts_with($destDir, $source . '/')) {
            throw ValidationException::withFields(['destination' => 'That destination is inside the repository.']);
        }
        $target = $destDir . '/' . $newName;
        if ($target === $source) {
            throw ValidationException::withFields(['name' => 'That repository is already at that path.']);
        }
        if (is_link($target) || file_exists($target)) {
            throw ValidationException::withFields(['name' => 'That directory already exists.']);
        }
        if (!@rename($source, $target)) {
            throw ValidationException::withFields(['destination' => 'That repository could not be moved.']);
        }
        $real = realpath($target);
        if (!is_string($real) || $real !== $target || is_link($target)) {
            throw ValidationException::withFields(['destination' => 'That repository could not be moved.']);
        }

        return [
            'name' => $newName,
            'from' => $name,
            'path' => $target,
            'action' => 'move',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function fetch(string $name): array
    {
        $path = $this->existing($name);
        $remote = $this->githubRemote($path);
        $this->gitOk($path, ['fetch', '--prune', 'origin'], true, 60);

        return ['name' => self::dirName($name), 'remote' => $remote, 'action' => 'fetch'];
    }

    /**
     * @return array<string, mixed>
     */
    public function pull(string $name): array
    {
        $path = $this->existing($name);
        $summary = $this->summary($path, self::dirName($name));
        if (($summary['dirty'] ?? false) === true) {
            throw ValidationException::withFields(['name' => 'Pull is refused while the working tree is dirty.']);
        }
        $remote = $this->githubRemote($path);
        $this->gitOk($path, ['pull', '--ff-only'], true, 60);
        $after = $this->summary($path, self::dirName($name));

        return [
            'name' => $after['name'],
            'branch' => $after['branch'],
            'head' => $after['head'],
            'remote' => $remote,
            'action' => 'pull',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function checkout(string $name, string $branch): array
    {
        $branch = self::branchName($branch);
        $path = $this->existing($name);
        $this->assertConfig($path);
        $this->gitOk($path, ['checkout', $branch], false, 20);

        return $this->summary($path, self::dirName($name)) + ['action' => 'checkout'];
    }

    /**
     * @return array<string, mixed>
     */
    public function createBranch(string $name, string $branch): array
    {
        $branch = self::branchName($branch);
        $path = $this->existing($name);
        $this->assertConfig($path);
        $this->gitOk($path, ['checkout', '-b', $branch], false, 20);

        return $this->summary($path, self::dirName($name)) + ['action' => 'branch'];
    }

    /**
     * @return array<string, mixed>
     */
    public function diff(string $name, string $which, string $ref): array
    {
        $path = $this->existing($name);
        $this->assertConfig($path);
        $which = $which === '' ? 'unstaged' : $which;
        if ($which === 'staged') {
            $args = ['diff', '--cached', '--'];
            $ref = '';
        } elseif ($which === 'ref') {
            $ref = self::branchName($ref);
            $args = ['diff', $ref, '--'];
        } elseif ($which === 'unstaged') {
            $args = ['diff', '--'];
            $ref = '';
        } else {
            throw ValidationException::withFields(['which' => 'which must be unstaged, staged, or ref.']);
        }
        $result = $this->git->run($path, $args, null, 20);
        if ($result['code'] !== 0 && !$result['truncated']) {
            throw ValidationException::withFields(['git' => $this->gitFailure($result)]);
        }

        return [
            'name' => self::dirName($name),
            'which' => $which,
            'ref' => $ref,
            'diff' => $result['out'],
            'truncated' => $result['truncated'],
            'action' => 'diff',
        ];
    }

    /**
     * @param list<string> $paths
     * @return array<string, mixed>
     */
    public function commit(string $name, string $message, array $paths): array
    {
        $message = trim($message);
        if ($message === '' || strlen($message) > 2000 || str_contains($message, "\0")) {
            throw ValidationException::withFields(['message' => 'A commit message is required.']);
        }
        $path = $this->existing($name);
        $this->assertConfig($path);
        $clean = [];
        foreach ($paths as $rel) {
            if (!is_string($rel)) {
                throw ValidationException::withFields(['paths' => 'paths must be a list of files.']);
            }
            $clean[] = $this->commitPath($path, $rel);
        }
        if ($clean === []) {
            $clean = $this->stagedPaths($path);
            if ($clean === []) {
                throw ValidationException::withFields(['paths' => 'Nothing is staged, and no paths were given.']);
            }
        } else {
            $this->gitOk($path, array_merge(['add', '--'], $clean), false, 20);
        }
        $this->assertStagedFiles($path);
        $args = [
            '-c', 'user.name=Life Dashboard',
            '-c', 'user.email=lifedash@localhost',
            'commit', '-m', $message, '--',
        ];
        $this->gitOk($path, array_merge($args, $clean), false, 20);
        $summary = $this->summary($path, self::dirName($name));

        return [
            'name' => $summary['name'],
            'branch' => $summary['branch'],
            'head' => $summary['head'],
            'paths' => $clean,
            'action' => 'commit',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function push(string $name, bool $confirm, bool $force, string $refspec): array
    {
        if ($confirm !== true) {
            throw ValidationException::withFields(['confirm' => 'Push requires confirm.']);
        }
        if ($force || str_starts_with($refspec, '+') || str_contains($refspec, '--force')) {
            throw ValidationException::withFields(['force' => 'Force push is refused.']);
        }
        $path = $this->existing($name);
        $summary = $this->summary($path, self::dirName($name));
        $branch = $summary['branch'];
        if (!is_string($branch) || $branch === '' || $branch === 'HEAD' || $branch === 'main' || $branch === 'master') {
            throw ValidationException::withFields(['branch' => 'Push is refused for main and master.']);
        }
        if ($refspec !== '' && $refspec !== $branch) {
            throw ValidationException::withFields(['refspec' => 'Push the current feature branch only.']);
        }
        $remote = $this->githubRemote($path);
        $this->gitOk($path, ['push', 'origin', 'HEAD:refs/heads/' . $branch], true, 60);

        return [
            'name' => $summary['name'],
            'branch' => $branch,
            'remote' => $remote,
            'action' => 'push',
        ];
    }

    public static function dirName(string $name): string
    {
        if (
            preg_match('/^[A-Za-z0-9._-]{1,64}$/', $name) !== 1
            || $name === '.'
            || $name === '..'
            || $name === 'settings'
            || $name === 'clone'
            || $name === 'github'
            || str_starts_with($name, '-')
            || str_contains($name, '..')
        ) {
            throw ValidationException::withFields(['name' => 'Use a directory name of letters, numbers, dots, underscores, or hyphens.']);
        }

        return $name;
    }

    public static function branchName(string $branch): string
    {
        if (
            preg_match('#^[A-Za-z0-9._/-]{1,200}$#', $branch) !== 1
            || str_starts_with($branch, '-')
            || str_starts_with($branch, '/')
            || str_ends_with($branch, '/')
            || str_ends_with($branch, '.lock')
            || str_contains($branch, '..')
            || str_contains($branch, '//')
            || str_contains($branch, '@{')
        ) {
            throw ValidationException::withFields(['branch' => 'That branch name is not allowed.']);
        }
        foreach (explode('/', $branch) as $part) {
            if ($part === '' || str_starts_with($part, '.') || str_ends_with($part, '.') || str_ends_with($part, '.lock')) {
                throw ValidationException::withFields(['branch' => 'That branch name is not allowed.']);
            }
        }

        return $branch;
    }

    /**
     * @return array<string, mixed>
     */
    private function summary(string $path, string $name): array
    {
        $this->workTree($path);
        $this->assertConfig($path);
        $status = $this->gitOk($path, ['status', '--porcelain=v1', '-b', '--untracked-files=all'], false, 20);
        $parsed = $this->parseStatus($status);
        $head = $this->head($path);
        $remote = $this->remote($path, true);

        return [
            'name' => $name,
            'path' => $path,
            'branch' => $parsed['branch'],
            'dirty' => $parsed['staged'] !== [] || $parsed['unstaged'] !== [] || $parsed['untracked'] !== [],
            'head' => $head,
            'ahead' => $parsed['ahead'],
            'behind' => $parsed['behind'],
            'remote' => $remote,
            'staged' => $parsed['staged'],
            'unstaged' => $parsed['unstaged'],
            'untracked' => $parsed['untracked'],
        ];
    }

    private function head(string $path): ?string
    {
        $result = $this->git->run($path, ['rev-parse', '--short=12', 'HEAD'], null, 10);
        if ($result['code'] !== 0) {
            return null;
        }
        $sha = trim($result['out']);
        if (preg_match('/^[0-9a-f]{4,40}$/', $sha) !== 1) {
            return null;
        }

        return $sha;
    }

    private function remote(string $path, bool $repair): ?string
    {
        $this->assertConfig($path);
        // Listed values are not redacted, so a stored credential still differs from the clean URL.
        $stored = $this->configRemote($path);
        $result = $this->git->run($path, ['remote', 'get-url', 'origin'], null, 10);
        if ($result['code'] !== 0 && $stored === null) {
            return null;
        }
        $clean = GitProcess::sanitizeRemote($stored ?? trim($result['out']));
        if ($repair && $stored !== null && $stored !== $clean && preg_match('#^https://github\.com/[A-Za-z0-9._-]+/[A-Za-z0-9._-]+(?:\.git)?$#', $clean) === 1) {
            $this->gitOk($path, ['remote', 'set-url', 'origin', $clean], false, 15);
            $this->assertConfigClean($path);
        }
        if ($clean === '') {
            return null;
        }

        return $clean;
    }

    private function configRemote(string $path): ?string
    {
        return $this->originSetting($path, 'remote.origin.url');
    }

    private function githubRemote(string $path): string
    {
        $this->assertConfig($path);
        $clean = $this->remote($path, true);
        if ($clean === null) {
            throw ValidationException::withFields(['remote' => 'Origin has to be an https://github.com repository.']);
        }
        $this->assertAllowlistedGithub($clean);
        $push = $this->resolvedPushUrl($path, $clean);
        $this->assertAllowlistedGithub($push);

        return $clean;
    }

    private function resolvedPushUrl(string $path, string $fetch): string
    {
        $stored = $this->originSetting($path, 'remote.origin.pushurl');
        $result = $this->git->run($path, ['remote', 'get-url', '--push', 'origin'], null, 10);
        $fromGit = $result['code'] === 0 ? GitProcess::sanitizeRemote(trim($result['out'])) : '';
        $fromFile = $stored === null ? '' : GitProcess::sanitizeRemote($stored);
        if ($fromFile !== '' && $fromFile !== $fetch) {
            return $fromFile;
        }
        if ($fromGit !== '' && $fromGit !== $fetch) {
            return $fromGit;
        }

        return $fromGit !== '' ? $fromGit : $fetch;
    }

    private function assertAllowlistedGithub(string $url): void
    {
        if (preg_match('#^https://github\.com/([A-Za-z0-9](?:[A-Za-z0-9-]{0,37}[A-Za-z0-9])?)/[A-Za-z0-9._-]+(?:\.git)?$#', $url, $match) !== 1) {
            throw ValidationException::withFields(['remote' => 'Origin has to be an https://github.com repository.']);
        }
        $this->allowedOwner($match[1]);
    }

    private function assertConfig(string $path): void
    {
        $git = $path . '/.git';
        if (is_link($git) || !is_dir($git)) {
            throw ValidationException::withFields(['name' => 'That directory is not a git repository.']);
        }
        $config = $git . '/config';
        if (!file_exists($config)) {
            return;
        }
        if (is_link($config) || !is_file($config)) {
            throw ValidationException::withFields(['name' => 'That git config is not a regular file.']);
        }
        $size = filesize($config);
        if (!is_int($size) || $size < 0 || $size > 65536) {
            throw ValidationException::withFields(['name' => 'That git config is not a regular file.']);
        }
        $worktree = $git . '/config.worktree';
        if (is_link($worktree) || file_exists($worktree)) {
            throw ValidationException::withFields(['name' => 'That repository git config is not allowed.']);
        }
        // Git accepts a trailing comment on a header and a key on that same line. Ask git to list the file.
        $listed = $this->git->listConfigFile($config);
        if ($listed['code'] !== 0 || $listed['truncated']) {
            throw ValidationException::withFields(['name' => 'That repository git config is not allowed.']);
        }
        $entries = $this->configEntries($listed['out']);
        foreach ($entries as $key => $value) {
            if ($this->listedKeyBlocked($key, $value)) {
                throw ValidationException::withFields(['name' => 'That repository git config is not allowed.']);
            }
        }
    }

    /**
     * @return array<string, string>
     */
    private function configEntries(string $out): array
    {
        $entries = [];
        foreach (explode("\0", $out) as $record) {
            if ($record === '') {
                continue;
            }
            $break = strpos($record, "\n");
            if ($break === false || $break === 0) {
                throw ValidationException::withFields(['name' => 'That repository git config is not allowed.']);
            }
            $entries[strtolower(substr($record, 0, $break))] = substr($record, $break + 1);
        }

        return $entries;
    }

    private function listedKeyBlocked(string $key, string $value): bool
    {
        if (
            str_starts_with($key, 'include.')
            || str_starts_with($key, 'includeif.')
            || str_starts_with($key, 'filter.')
            || str_starts_with($key, 'credential.')
            || str_starts_with($key, 'alias.')
            || str_starts_with($key, 'url.')
            || str_starts_with($key, 'http.')
            || str_starts_with($key, 'gpg.')
            || str_starts_with($key, 'protocol.')
            || str_starts_with($key, 'submodule.')
        ) {
            return true;
        }
        if ($key === 'core.bare') {
            // git init writes core.bare=false. yes, on, and 1 are bare too.
            return strtolower(trim($value)) !== 'false';
        }
        if (in_array($key, [
            'extensions.worktreeconfig',
            'commit.gpgsign',
            'tag.gpgsign',
            'core.worktree',
            'core.gitproxy',
            'core.alternaterefscommand',
            'core.excludesfile',
            'core.attributesfile',
            'core.fsmonitor',
            'core.hookspath',
            'core.sshcommand',
            'core.askpass',
            'core.pager',
            'core.editor',
            'sequence.editor',
        ], true)) {
            return true;
        }
        if (preg_match('/^remote\..+\.(?:pushurl|proxy|uploadpack|receivepack)$/', $key) === 1) {
            return true;
        }
        if (str_starts_with($key, 'diff.') && preg_match('/\.(?:textconv|command|external)$/', $key) === 1) {
            return true;
        }
        if (str_starts_with($key, 'merge.') && str_ends_with($key, '.driver')) {
            return true;
        }

        return str_ends_with($key, '.insteadof') || str_ends_with($key, '.pushinsteadof');
    }

    private function originSetting(string $path, string $key): ?string
    {
        $config = $path . '/.git/config';
        if (is_link($config) || !is_file($config)) {
            return null;
        }
        $listed = $this->git->listConfigFile($config);
        if ($listed['code'] !== 0 || $listed['truncated']) {
            return null;
        }
        $entries = $this->configEntries($listed['out']);
        $value = $entries[strtolower($key)] ?? null;
        if ($value === null || $value === '') {
            return null;
        }

        return $value;
    }

    private function assertConfigClean(string $path): void
    {
        $config = $path . '/.git/config';
        if (!is_file($config) || is_link($config)) {
            return;
        }
        $text = file_get_contents($config);
        if (!is_string($text)) {
            return;
        }
        $token = $this->github->token() ?? '';
        if ($token !== '' && str_contains($text, $token)) {
            throw ValidationException::withFields(['token' => 'The GitHub token was not stored in git config.']);
        }
        if (preg_match('#https?://[^/\s:@]+:[^/\s@]+@#i', $text) === 1 || preg_match('#\b(?:ghp|gho|ghu|ghs|ghr)_[A-Za-z0-9]{16,}\b#', $text) === 1 || preg_match('#\bgithub_pat_[A-Za-z0-9_]{16,}\b#', $text) === 1) {
            throw ValidationException::withFields(['token' => 'The GitHub token was not stored in git config.']);
        }
    }

    /**
     * @return array{branch: ?string, ahead: ?int, behind: ?int, staged: list<string>, unstaged: list<string>, untracked: list<string>}
     */
    private function parseStatus(string $text): array
    {
        $branch = null;
        $ahead = null;
        $behind = null;
        $staged = [];
        $unstaged = [];
        $untracked = [];
        foreach (preg_split("/\r\n|\n|\r/", $text) ?: [] as $line) {
            if ($line === '') {
                continue;
            }
            if (str_starts_with($line, '## ')) {
                $header = substr($line, 3);
                if (preg_match('/^No commits yet on (\S+)/', $header, $born) === 1) {
                    $branch = $born[1];
                    continue;
                }
                $name = preg_split('/\s|\.{3}/', $header)[0] ?? '';
                if ($name === 'HEAD' || str_starts_with($header, 'HEAD ')) {
                    $branch = null;
                } elseif ($name !== '') {
                    $branch = $name;
                }
                if (preg_match('/ahead (\d+)/', $header, $m) === 1) {
                    $ahead = (int) $m[1];
                }
                if (preg_match('/behind (\d+)/', $header, $m) === 1) {
                    $behind = (int) $m[1];
                }
                continue;
            }
            if (strlen($line) < 4) {
                continue;
            }
            $xy = substr($line, 0, 2);
            $file = substr($line, 3);
            if (str_contains($file, ' -> ')) {
                $file = substr($file, (int) strrpos($file, ' -> ') + 4);
            }
            if ($xy === '??') {
                $untracked[] = $file;
                continue;
            }
            if ($xy[0] !== ' ' && $xy[0] !== '?') {
                $staged[] = $file;
            }
            if ($xy[1] !== ' ' && $xy[1] !== '?') {
                $unstaged[] = $file;
            }
        }

        return [
            'branch' => $branch,
            'ahead' => $ahead,
            'behind' => $behind,
            'staged' => $staged,
            'unstaged' => $unstaged,
            'untracked' => $untracked,
        ];
    }

    /**
     * @return list<string>
     */
    private function stagedPaths(string $path): array
    {
        $out = $this->gitOk($path, ['diff', '--cached', '--name-only', '-z'], false, 15);
        $names = $out === '' ? [] : explode("\0", $out);
        $clean = [];
        foreach ($names as $rel) {
            if ($rel === '') {
                continue;
            }
            $clean[] = $this->commitPath($path, $rel);
        }

        return $clean;
    }

    private function assertStagedFiles(string $path): void
    {
        foreach ($this->stagedPaths($path) as $rel) {
            $this->commitPath($path, $rel);
        }
    }

    private function commitPath(string $repo, string $rel): string
    {
        $rel = str_replace('\\', '/', $rel);
        if (
            $rel === ''
            || str_starts_with($rel, '/')
            || str_starts_with($rel, '-')
            || str_contains($rel, "\0")
            || str_contains($rel, '..')
            || str_contains($rel, '//')
            || preg_match('#^[A-Za-z0-9._/-]+$#', $rel) !== 1
        ) {
            throw ValidationException::withFields(['paths' => 'That path is not allowed.']);
        }
        $cursor = $repo;
        foreach (explode('/', $rel) as $part) {
            if ($part === '' || $part === '.' || $part === '..' || Filesystem::blocked($part)) {
                throw ValidationException::withFields(['paths' => 'That file is blocked.']);
            }
            $cursor .= '/' . $part;
            if (is_link($cursor)) {
                throw ValidationException::withFields(['paths' => 'Symlinks are not allowed.']);
            }
            if (file_exists($cursor) && !is_dir($cursor) && !is_file($cursor)) {
                throw ValidationException::withFields(['paths' => 'That file is not a regular file.']);
            }
        }
        if (is_dir($cursor)) {
            throw ValidationException::withFields(['paths' => 'Commit a file, not a directory.']);
        }

        return $rel;
    }

    private function workTree(string $path): void
    {
        $git = $path . '/.git';
        if (is_link($git) || !is_dir($git)) {
            throw ValidationException::withFields(['name' => 'That directory is not a git repository.']);
        }
    }

    private function allowedOwner(string $owner): string
    {
        $owner = trim($owner);
        if (preg_match('/^[A-Za-z0-9](?:[A-Za-z0-9-]{0,37}[A-Za-z0-9])?$/', $owner) !== 1) {
            throw ValidationException::withFields(['owner' => 'That GitHub owner is not allowed.']);
        }
        foreach ($this->github->owners() as $allowed) {
            if (strcasecmp($allowed, $owner) === 0) {
                return $owner;
            }
        }
        throw ValidationException::withFields(['owner' => 'That GitHub owner is not on the allowlist.']);
    }

    private function checkedDestination(string $destination, string $base): string
    {
        $destination = trim($destination);
        if ($destination === '') {
            return $base;
        }
        if (
            $destination[0] !== '/'
            || str_contains($destination, "\0")
            || str_contains($destination, '..')
            || str_contains($destination, '//')
            || str_contains($destination, "\n")
        ) {
            throw ValidationException::withFields(['destination' => 'That destination is not allowed.']);
        }
        $destination = rtrim($destination, '/');
        if ($destination === '' || is_link($destination) || !is_dir($destination)) {
            throw ValidationException::withFields(['destination' => 'That destination was not found.']);
        }
        $real = realpath($destination);
        if (!is_string($real) || $real !== $destination) {
            throw ValidationException::withFields(['destination' => 'That destination is a symlink.']);
        }
        // A subdirectory of the checkout root is not a rename. It has to be an
        // allowlisted writable directory, so a repo cannot land inside another checkout.
        if ($real === $base) {
            return $real;
        }
        $this->assertWritableAllowlist($real);

        return $real;
    }

    private function assertWritableAllowlist(string $path): void
    {
        if ($this->filesystem === null) {
            throw ValidationException::withFields(['destination' => 'That destination leaves the repo directory.']);
        }
        $fs = new Filesystem($this->filesystem->roots(), $this->filesystemPrefixes);
        try {
            $stat = $fs->stat('', $path);
        } catch (ValidationException) {
            throw ValidationException::withFields(['destination' => 'That destination leaves the repo directory.']);
        }
        if (($stat['writable'] ?? false) !== true || ($stat['type'] ?? '') !== 'dir') {
            throw ValidationException::withFields(['destination' => 'That destination is not writable.']);
        }
        foreach ($this->filesystem->roots() as $root) {
            if (FilesystemSettings::writeFlag($root['write'] ?? false)) {
                continue;
            }
            $rootPath = FilesystemSettings::canonical((string) ($root['path'] ?? ''));
            if ($rootPath === '') {
                continue;
            }
            if ($path === $rootPath || str_starts_with($path, $rootPath . '/')) {
                throw ValidationException::withFields(['destination' => 'That destination is not writable.']);
            }
        }
    }

    private function removeTree(string $root): void
    {
        $real = realpath($root);
        if (!is_string($real) || $real !== $root || is_link($root) || !is_dir($root)) {
            throw ValidationException::withFields(['name' => 'That repository could not be removed.']);
        }
        $state = ['count' => 0];
        $this->removeChildren($root, $real, 0, $state);
        if (!@rmdir($root)) {
            throw ValidationException::withFields(['name' => 'That repository could not be removed.']);
        }
    }

    /**
     * @param array{count: int} $state
     */
    private function removeChildren(string $dir, string $rootReal, int $depth, array &$state): void
    {
        if ($depth > 40) {
            throw ValidationException::withFields(['name' => 'That repository is too deep to remove.']);
        }
        $items = scandir($dir);
        if (!is_array($items)) {
            throw ValidationException::withFields(['name' => 'That repository could not be removed.']);
        }
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $state['count']++;
            if ($state['count'] > 200000) {
                throw ValidationException::withFields(['name' => 'That repository is too large to remove.']);
            }
            $path = $dir . '/' . $item;
            if (is_link($path)) {
                if (!@unlink($path)) {
                    throw ValidationException::withFields(['name' => 'That repository could not be removed.']);
                }
                continue;
            }
            if (is_dir($path)) {
                $child = realpath($path);
                if (!is_string($child) || !str_starts_with($child, $rootReal . '/')) {
                    throw ValidationException::withFields(['name' => 'That repository leaves the repo directory.']);
                }
                $this->removeChildren($path, $rootReal, $depth + 1, $state);
                if (!@rmdir($path)) {
                    throw ValidationException::withFields(['name' => 'That repository could not be removed.']);
                }
                continue;
            }
            if (!@unlink($path)) {
                throw ValidationException::withFields(['name' => 'That repository could not be removed.']);
            }
        }
    }

    private function requireFilesystem(): void
    {
        if ($this->filesystem === null) {
            throw ValidationException::withFields(['add_to_allowlist' => 'The filesystem allowlist is not available.']);
        }
    }

    private function base(): string
    {
        $base = rtrim($this->base, '/');
        if ($base === '' || $base[0] !== '/' || str_contains($base, "\0")) {
            throw ValidationException::withFields(['path' => 'The repo directory is not available.']);
        }
        if (is_link($base)) {
            throw ValidationException::withFields(['path' => 'The repo directory is a symlink.']);
        }
        if (!is_dir($base)) {
            throw ValidationException::withFields(['path' => 'The repo directory was not found.']);
        }
        $real = realpath($base);
        if (!is_string($real) || rtrim($real, '/') !== $base) {
            throw ValidationException::withFields(['path' => 'The repo directory leaves its configured path.']);
        }

        return $base;
    }

    private function existing(string $name, bool $mustExist = true): string
    {
        $name = self::dirName($name);
        $base = $this->base();
        $path = $base . '/' . $name;
        if (is_link($path)) {
            throw ValidationException::withFields(['name' => 'That repository is a symlink.']);
        }
        if (!file_exists($path)) {
            if ($mustExist) {
                throw new NotFoundException('That repository was not found.');
            }

            return $path;
        }
        if (!is_dir($path)) {
            throw ValidationException::withFields(['name' => 'That repository is not a directory.']);
        }
        $real = realpath($path);
        if (!is_string($real) || $real !== $path || !str_starts_with($real, $base . '/')) {
            throw ValidationException::withFields(['name' => 'That repository leaves the repo directory.']);
        }

        return $real;
    }

    /**
     * @param list<string> $args
     */
    private function gitOk(string $cwd, array $args, bool $auth, int $timeout): string
    {
        $token = null;
        if ($auth) {
            $token = $this->github->token();
            if ($token === null || $token === '') {
                throw ValidationException::withFields(['token' => 'Save a GitHub token under Settings, AI connections.']);
            }
        }
        $result = $this->git->run($cwd, $args, $token, $timeout);
        if ($result['truncated']) {
            throw ValidationException::withFields(['git' => 'That git output was too large.']);
        }
        if ($result['code'] !== 0) {
            throw ValidationException::withFields(['git' => $this->gitFailure($result)]);
        }

        return $result['out'];
    }

    /**
     * @param array{code: int, out: string, err: string, truncated: bool} $result
     */
    private function gitFailure(array $result): string
    {
        $detail = trim($result['err']) !== '' ? trim($result['err']) : trim($result['out']);
        $detail = GitProcess::clip(GitProcess::redact($detail));

        return $detail !== '' ? $detail : 'git failed.';
    }
}
