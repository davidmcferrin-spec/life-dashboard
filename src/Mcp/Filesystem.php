<?php

declare(strict_types=1);

namespace Dashboard\Mcp;

use Dashboard\Support\ConflictException;
use Dashboard\Support\ForbiddenException;
use Dashboard\Support\NotFoundException;
use Dashboard\Support\ValidationException;

/**
 * Allowlisted filesystem reads and writes.
 * Every call re-checks the root and refuses symlinks, traversal, and blocked names.
 */
final class Filesystem
{
    public const MAX_BYTES = 1048576;

    public const MAX_ENTRIES = 1000;

    public const MAX_DEPTH = 5;

    public const MAX_PATH = 300;

    /**
     * @param list<array{name: string, path: string, write: bool}> $roots
     * @param list<string>|null $prefixes null allows any absolute directory
     */
    public function __construct(
        private readonly array $roots,
        private readonly ?array $prefixes = null,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function listRoots(): array
    {
        $rows = [];
        foreach ($this->roots as $root) {
            if (!is_array($root)) {
                continue;
            }
            $name = (string) ($root['name'] ?? '');
            $path = (string) ($root['path'] ?? '');
            $write = FilesystemSettings::writeFlag($root['write'] ?? false);
            if ($name === '' || $path === '') {
                continue;
            }
            $rows[] = [
                'name'  => $name,
                'path'  => $path,
                'write' => $write,
            ] + FilesystemSettings::liveStatus($path, $this->allowedPrefixes());
        }

        return $this->stamp('', '', 0, null, ['roots' => $rows]);
    }

    /**
     * @return array<string, mixed>
     */
    public function listDir(string $root, string $path, int $maxDepth = 1): array
    {
        if ($maxDepth < 1 || $maxDepth > self::MAX_DEPTH) {
            throw ValidationException::withFields(['max_depth' => 'Depth must be from 1 to ' . self::MAX_DEPTH . '.']);
        }
        $located = $this->locate($root, $path, false);
        if (!is_dir($located['absolute']) || is_link($located['absolute'])) {
            throw ValidationException::withFields(['path' => 'That path is not a directory.']);
        }
        $entries = [];
        $truncated = false;
        $this->walk($located['root'], $located['absolute'], $located['rel'], 1, $maxDepth, $entries, $truncated);

        return $this->stamp($located['name'], $located['rel'], 0, null, [
            'entries'   => $entries,
            'truncated' => $truncated,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function stat(string $root, string $path): array
    {
        $located = $this->locate($root, $path, true);
        if (!$located['exists']) {
            return $this->stamp($located['name'], $located['rel'], 0, null, [
                'exists'   => false,
                'type'     => null,
                'size'     => null,
                'mtime'    => null,
                'writable' => false,
            ]);
        }
        $absolute = $located['absolute'];
        $dir = is_dir($absolute);
        $file = is_file($absolute);
        // filesize() and hash_file() block on a FIFO. A socket or device is the same kind of wait.
        if (!$dir && !$file) {
            return $this->stamp($located['name'], $located['rel'], 0, null, [
                'exists'   => true,
                'type'     => 'other',
                'size'     => 0,
                'mtime'    => (int) filemtime($absolute),
                'writable' => false,
            ]);
        }
        $size = $dir ? 0 : (int) filesize($absolute);
        $hash = !$dir && $size <= self::MAX_BYTES ? hash_file('sha256', $absolute) : null;
        $hash = is_string($hash) ? $hash : null;

        return $this->stamp($located['name'], $located['rel'], $dir ? 0 : $size, $hash, [
            'exists'   => true,
            'type'     => $dir ? 'dir' : 'file',
            'size'     => $size,
            'mtime'    => (int) filemtime($absolute),
            'writable' => $located['write'] && is_writable($absolute),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function readFile(string $root, string $path, int $offset = 0, int $limit = self::MAX_BYTES): array
    {
        if ($offset < 0 || $offset > 67108864) {
            throw ValidationException::withFields(['offset' => 'Offset is out of range.']);
        }
        if ($limit < 1 || $limit > self::MAX_BYTES) {
            throw ValidationException::withFields(['limit' => 'Read at most 1 MiB.']);
        }
        $located = $this->locate($root, $path, false);
        $absolute = $located['absolute'];
        if (is_dir($absolute) || !is_file($absolute)) {
            throw ValidationException::withFields(['path' => 'That path is not a file.']);
        }
        $size = (int) filesize($absolute);
        $slice = '';
        if ($offset < $size) {
            $read = file_get_contents($absolute, false, null, $offset, $limit);
            if (!is_string($read)) {
                throw ValidationException::withFields(['path' => 'That file could not be read.']);
            }
            $slice = $read;
        }
        $binary = str_contains($slice, "\0") || !mb_check_encoding($slice, 'UTF-8');
        $encoding = $binary ? 'base64' : 'utf-8';

        return $this->stamp($located['name'], $located['rel'], strlen($slice), hash('sha256', $slice), [
            'encoding'  => $encoding,
            'content'   => $binary ? base64_encode($slice) : $slice,
            'offset'    => $offset,
            'truncated' => ($offset + strlen($slice)) < $size,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function writeFile(
        string $root,
        string $path,
        string $content,
        string $encoding = 'utf-8',
        ?string $expectedSha256 = null,
        bool $createParents = false,
    ): array {
        $located = $this->locate($root, $path, true);
        $this->requireWrite($located);
        if ($located['rel'] === '') {
            throw ValidationException::withFields(['path' => 'Refusing to write the root directory.']);
        }
        $bytes = $this->bytes($content, $encoding);
        if (strlen($bytes) > self::MAX_BYTES) {
            throw ValidationException::withFields(['content' => 'Write at most 1 MiB.']);
        }
        $expected = $this->expectedHash($expectedSha256);
        $absolute = $located['absolute'];
        if ($located['exists'] && is_dir($absolute)) {
            throw ValidationException::withFields(['path' => 'That path is a directory.']);
        }
        $this->ensureParent($located['root'], $absolute, $createParents);
        $this->put($absolute, $bytes, $expected);
        $hash = hash('sha256', $bytes);

        return $this->stamp($located['name'], $located['rel'], strlen($bytes), $hash, [
            'encoding' => $encoding === 'base64' ? 'base64' : 'utf-8',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function mkdir(string $root, string $path, bool $recursive = false): array
    {
        $located = $this->locate($root, $path, true);
        $this->requireWrite($located);
        if ($located['rel'] === '') {
            throw ValidationException::withFields(['path' => 'Refusing to create the root directory.']);
        }
        $absolute = $located['absolute'];
        if ($located['exists']) {
            if (is_dir($absolute) && !is_link($absolute)) {
                return $this->stamp($located['name'], $located['rel'], 0, null, ['created' => false]);
            }
            throw ValidationException::withFields(['path' => 'That path already exists.']);
        }
        if (!$recursive) {
            $parent = dirname($absolute);
            if (!is_dir($parent) || is_link($parent)) {
                throw ValidationException::withFields(['path' => 'The parent directory does not exist.']);
            }
            if (!mkdir($absolute, 0755)) {
                throw ValidationException::withFields(['path' => 'That directory could not be created.']);
            }
        } else {
            $this->ensureParent($located['root'], $absolute, true);
            if (!is_dir($absolute) && !mkdir($absolute, 0755)) {
                throw ValidationException::withFields(['path' => 'That directory could not be created.']);
            }
        }

        return $this->stamp($located['name'], $located['rel'], 0, null, ['created' => true]);
    }

    /**
     * @return array<string, mixed>
     */
    public function delete(string $root, string $path, bool $confirm, bool $recursive = false): array
    {
        if ($confirm !== true) {
            throw ValidationException::withFields(['confirm' => 'Deletion requires confirm.']);
        }
        $located = $this->locate($root, $path, false);
        $this->requireWrite($located);
        if ($located['rel'] === '' || $located['absolute'] === $located['root']) {
            throw ValidationException::withFields(['path' => 'Refusing to delete a filesystem root.']);
        }
        $absolute = $located['absolute'];
        $size = is_file($absolute) ? (int) filesize($absolute) : 0;
        $hash = is_file($absolute) && $size <= self::MAX_BYTES ? hash_file('sha256', $absolute) : null;
        $hash = is_string($hash) ? $hash : null;
        if (is_dir($absolute)) {
            $names = scandir($absolute);
            $children = is_array($names) ? array_diff($names, ['.', '..']) : [];
            if ($children !== [] && $recursive !== true) {
                throw ValidationException::withFields(['path' => 'That directory is not empty.']);
            }
            if ($recursive === true) {
                $this->assertNoReadOnlyDescendant($absolute);
            }
            // A parent delete must not remove .git, .env, or a symlink underneath it.
            $this->assertDeletableTree($absolute);
            $this->purge($located['root'], $absolute);
        } elseif (!unlink($absolute)) {
            throw ValidationException::withFields(['path' => 'That file could not be deleted.']);
        }

        return $this->stamp($located['name'], $located['rel'], $size, $hash, [
            'deleted' => true,
        ]);
    }

    /**
     * @param list<array<string, mixed>> $entries
     */
    private function walk(string $root, string $dir, string $rel, int $depth, int $maxDepth, array &$entries, bool &$truncated): void
    {
        if ($truncated || count($entries) >= self::MAX_ENTRIES) {
            $truncated = true;

            return;
        }
        $names = scandir($dir);
        if (!is_array($names)) {
            throw ValidationException::withFields(['path' => 'That directory could not be read.']);
        }
        sort($names, SORT_STRING);
        foreach ($names as $name) {
            if ($name === '.' || $name === '..' || self::blocked($name)) {
                continue;
            }
            if (count($entries) >= self::MAX_ENTRIES) {
                $truncated = true;

                return;
            }
            $child = ($dir === '/' ? '' : $dir) . '/' . $name;
            if (is_link($child)) {
                continue;
            }
            $childRel = $rel === '' ? $name : $rel . '/' . $name;
            if (!$this->inside($root, $child)) {
                continue;
            }
            $isDir = is_dir($child);
            $isFile = is_file($child);
            if (!$isDir && !$isFile) {
                $entries[] = [
                    'name'  => $name,
                    'path'  => $childRel,
                    'type'  => 'other',
                    'size'  => 0,
                    'mtime' => (int) filemtime($child),
                ];
                continue;
            }
            $entries[] = [
                'name'  => $name,
                'path'  => $childRel,
                'type'  => $isDir ? 'dir' : 'file',
                'size'  => $isDir ? 0 : (int) filesize($child),
                'mtime' => (int) filemtime($child),
            ];
            if ($isDir && $depth < $maxDepth) {
                $this->walk($root, $child, $childRel, $depth + 1, $maxDepth, $entries, $truncated);
            }
        }
    }

    /**
     * @return array{name: string, root: string, write: bool, rel: string, absolute: string, exists: bool}
     */
    private function locate(string $rootName, string $path, bool $allowMissing): array
    {
        $path = str_replace('\\', '/', $path);
        if (str_contains($path, "\0") || str_contains($path, '..') || str_contains($path, '//') || strlen($path) > self::MAX_PATH) {
            throw ValidationException::withFields(['path' => 'That path is not allowed.']);
        }
        $absoluteInput = str_starts_with($path, '/');
        if ($rootName === '' && !$absoluteInput) {
            throw ValidationException::withFields(['root' => 'Name a root or pass an absolute path.']);
        }
        if ($rootName !== '') {
            $named = $this->checkedRoot($this->named($rootName));
            $candidate = $absoluteInput ? FilesystemSettings::canonical($path) : $this->join($named['path'], $path);
            if (!$this->inside($named['path'], $candidate)) {
                throw ValidationException::withFields(['path' => 'That path leaves the root.']);
            }
        } else {
            $candidate = FilesystemSettings::canonical($path);
        }
        // Lexical match first. A missing or symlinked child must not fall through to a writable ancestor.
        $configured = [];
        foreach ($this->roots as $root) {
            if (!is_array($root)) {
                continue;
            }
            $configuredPath = FilesystemSettings::canonical((string) ($root['path'] ?? ''));
            if ($configuredPath === '' || !$this->inside($configuredPath, $candidate)) {
                continue;
            }
            $configured[] = ['root' => $root, 'path' => $configuredPath];
        }
        if ($configured === []) {
            throw ValidationException::withFields(['path' => 'That path is not inside an allowlisted root.']);
        }
        usort($configured, static fn (array $a, array $b): int => strlen($b['path']) <=> strlen($a['path']));
        $bestPath = $configured[0]['path'];
        $bestLen = strlen($bestPath);
        foreach ($configured as $row) {
            if (strlen($row['path']) < $bestLen) {
                break;
            }
            if ($row['path'] !== $bestPath) {
                throw ValidationException::withFields(['path' => 'That path matches more than one root.']);
            }
        }

        return $this->finish($this->checkedRoot($configured[0]['root']), $candidate, $allowMissing);
    }

    /**
     * @param array<string, mixed> $root
     * @return array{name: string, path: string, write: bool}
     */
    private function named(string $name): array
    {
        if (preg_match('/^[A-Za-z0-9._-]{1,64}$/', $name) !== 1) {
            throw ValidationException::withFields(['root' => 'That root is not on the allowlist.']);
        }
        foreach ($this->roots as $root) {
            if (is_array($root) && (string) ($root['name'] ?? '') === $name) {
                return $root;
            }
        }
        throw ValidationException::withFields(['root' => 'That root is not on the allowlist.']);
    }

    /**
     * The stored root is checked again on every call. A symlink or a moved directory is refused.
     *
     * @param array<string, mixed> $root
     * @return array{name: string, path: string, write: bool}
     */
    private function checkedRoot(array $root): array
    {
        $name = (string) ($root['name'] ?? '');
        $path = FilesystemSettings::canonical((string) ($root['path'] ?? ''));
        $allowed = $this->allowedPrefixes();
        if (!FilesystemSettings::lexical($path, $allowed) || FilesystemSettings::gitSegment($path)) {
            throw ValidationException::withFields(['root' => 'That root leaves the allowlist.']);
        }
        if (is_link($path)) {
            throw ValidationException::withFields(['root' => 'That root is a symlink.']);
        }
        if (!is_dir($path)) {
            throw ValidationException::withFields(['root' => 'That root directory was not found.']);
        }
        $real = realpath($path);
        $real = is_string($real) ? FilesystemSettings::canonical($real) : $real;
        // An ancestor symlink makes realpath differ from the saved path. Follow that and the root can move.
        if (!is_string($real) || $real !== $path || !FilesystemSettings::lexical($real, $allowed) || FilesystemSettings::gitSegment($real)) {
            throw ValidationException::withFields(['root' => 'That root leaves the allowlist.']);
        }

        return [
            'name'  => $name,
            'path'  => $real,
            'write' => FilesystemSettings::writeFlag($root['write'] ?? false),
        ];
    }

    /**
     * @param array{name: string, path: string, write: bool} $live
     * @return array{name: string, root: string, write: bool, rel: string, absolute: string, exists: bool}
     */
    private function finish(array $live, string $candidate, bool $allowMissing): array
    {
        $candidate = FilesystemSettings::canonical($candidate);
        if (!$this->inside($live['path'], $candidate) || strlen($candidate) > self::MAX_PATH) {
            throw ValidationException::withFields(['path' => 'That path leaves the root.']);
        }
        $this->assertLexical($candidate);
        [$existing, $missing] = $this->splitMissing($candidate);
        if (is_link($existing)) {
            throw ValidationException::withFields(['path' => 'Symlinks are not allowed.']);
        }
        $this->assertNoLinkBetween($live['path'], $existing);
        $real = realpath($existing);
        // A resolved path must be the root or root + slash, so /srv/dev does not accept /srv/devX.
        if (!is_string($real) || $real !== $existing || !$this->inside($live['path'], $real)) {
            throw ValidationException::withFields(['path' => 'That path leaves the root.']);
        }
        if ($missing === []) {
            $absolute = $real;
            $exists = true;
        } elseif (!$allowMissing) {
            throw new NotFoundException('That file was not found.');
        } else {
            foreach ($missing as $part) {
                $this->assertComponent($part);
            }
            $absolute = ($real === '/' ? '' : $real) . '/' . implode('/', $missing);
            if (!$this->inside($live['path'], $absolute) || strlen($absolute) > self::MAX_PATH) {
                throw ValidationException::withFields(['path' => 'That path leaves the root.']);
            }
            $exists = false;
        }
        $rel = $this->relativeTo($live['path'], $absolute);
        foreach ($rel === '' ? [] : explode('/', $rel) as $part) {
            $this->assertComponent($part);
        }

        return [
            'name'     => $live['name'],
            'root'     => $live['path'],
            'write'    => $live['write'],
            'rel'      => $rel,
            'absolute' => $absolute,
            'exists'   => $exists,
        ];
    }

    /**
     * @return array{0: string, 1: list<string>}
     */
    private function splitMissing(string $candidate): array
    {
        $missing = [];
        $current = $candidate;
        while ($current !== '/' && $current !== '' && !is_link($current) && !file_exists($current)) {
            $missing[] = basename($current);
            $parent = dirname($current);
            if ($parent === $current) {
                break;
            }
            $current = $parent;
        }

        return [$current, array_reverse($missing)];
    }

    private function assertNoLinkBetween(string $root, string $existing): void
    {
        if (!$this->inside($root, $existing)) {
            throw ValidationException::withFields(['path' => 'That path leaves the root.']);
        }
        if (is_link($root)) {
            throw ValidationException::withFields(['path' => 'Symlinks are not allowed.']);
        }
        if ($existing === $root) {
            return;
        }
        $rel = $this->relativeTo($root, $existing);
        $acc = $root === '/' ? '' : $root;
        foreach (explode('/', $rel) as $part) {
            if ($part === '') {
                continue;
            }
            $acc .= '/' . $part;
            if (is_link($acc)) {
                throw ValidationException::withFields(['path' => 'Symlinks are not allowed.']);
            }
        }
    }

    private function assertLexical(string $path): void
    {
        if (!FilesystemSettings::shape($path)) {
            throw ValidationException::withFields(['path' => 'That path is not allowed.']);
        }
    }

    private function assertComponent(string $part): void
    {
        if ($part === '' || preg_match('/^[A-Za-z0-9._-]+$/', $part) !== 1) {
            throw ValidationException::withFields(['path' => 'That path is not allowed.']);
        }
        if (self::blocked($part)) {
            throw ValidationException::withFields(['path' => 'That file is blocked.']);
        }
    }

    private function join(string $root, string $rel): string
    {
        $rel = trim($rel);
        $root = FilesystemSettings::canonical($root);
        if ($rel === '' || $rel === '.') {
            return $root;
        }
        if ($root === '/') {
            return '/' . $rel;
        }

        return $root . '/' . $rel;
    }

    private function inside(string $root, string $path): bool
    {
        $root = FilesystemSettings::canonical($root);
        $path = FilesystemSettings::canonical($path);
        if ($root === '/') {
            return $path === '/' || str_starts_with($path, '/');
        }

        return $path === $root || str_starts_with($path, $root . '/');
    }

    private function relativeTo(string $root, string $absolute): string
    {
        $root = FilesystemSettings::canonical($root);
        $absolute = FilesystemSettings::canonical($absolute);
        if ($absolute === $root) {
            return '';
        }
        if ($root === '/') {
            return ltrim(substr($absolute, 1), '/');
        }

        return substr($absolute, strlen($root) + 1);
    }

    /**
     * @return list<string>
     */
    private function allowedPrefixes(): array
    {
        return FilesystemSettings::activePrefixes($this->prefixes);
    }

    /**
     * @param array{write: bool} $located
     */
    private function requireWrite(array $located): void
    {
        if ($located['write'] !== true) {
            throw new ForbiddenException('That root is read-only.');
        }
    }

    private function bytes(string $content, string $encoding): string
    {
        if ($encoding === '' || $encoding === 'utf-8') {
            if (!mb_check_encoding($content, 'UTF-8')) {
                throw ValidationException::withFields(['content' => 'Use encoding base64 for a file that is not UTF-8.']);
            }

            return $content;
        }
        if ($encoding !== 'base64') {
            throw ValidationException::withFields(['encoding' => 'Encoding must be utf-8 or base64.']);
        }
        $decoded = base64_decode($content, true);
        if (!is_string($decoded)) {
            throw ValidationException::withFields(['content' => 'Content is not valid base64.']);
        }

        return $decoded;
    }

    private function expectedHash(?string $expected): ?string
    {
        if ($expected === null || $expected === '') {
            return null;
        }
        $expected = strtolower($expected);
        if (preg_match('/^[a-f0-9]{64}$/', $expected) !== 1) {
            throw ValidationException::withFields(['expected_sha256' => 'expected_sha256 must be 64 hex characters.']);
        }

        return $expected;
    }

    private function ensureParent(string $root, string $absolute, bool $create): void
    {
        $parent = dirname($absolute);
        if (is_dir($parent) && !is_link($parent)) {
            $this->assertNoLinkBetween($root, $parent);

            return;
        }
        if (!$create) {
            throw ValidationException::withFields(['path' => 'The parent directory does not exist.']);
        }
        if (!$this->inside($root, $parent)) {
            throw ValidationException::withFields(['path' => 'That path leaves the root.']);
        }
        $rel = $this->relativeTo($root, $parent);
        $acc = $root === '/' ? '' : FilesystemSettings::canonical($root);
        foreach (explode('/', $rel) as $part) {
            if ($part === '') {
                continue;
            }
            $this->assertComponent($part);
            $acc .= '/' . $part;
            if (is_link($acc)) {
                throw ValidationException::withFields(['path' => 'Symlinks are not allowed.']);
            }
            if (is_dir($acc)) {
                continue;
            }
            if (file_exists($acc)) {
                throw ValidationException::withFields(['path' => 'That path already exists.']);
            }
            if (!mkdir($acc, 0755)) {
                throw ValidationException::withFields(['path' => 'The parent directory could not be created.']);
            }
        }
    }

    private function put(string $absolute, string $bytes, ?string $expected): void
    {
        $dir = dirname($absolute);
        if (!is_dir($dir) || is_link($dir)) {
            throw ValidationException::withFields(['path' => 'The parent directory does not exist.']);
        }
        $handle = null;
        if ($expected !== null) {
            if (!is_file($absolute) || is_link($absolute)) {
                throw new ConflictException('The file changed before this write.', 'stale_write');
            }
            $handle = fopen($absolute, 'rb');
            if ($handle === false) {
                throw ValidationException::withFields(['path' => 'That file could not be read.']);
            }
            if (!flock($handle, LOCK_EX)) {
                fclose($handle);
                throw ValidationException::withFields(['path' => 'That file could not be locked.']);
            }
            // Re-hash under the lock so a write that landed after the caller read it is refused.
            $current = hash_file('sha256', $absolute);
            if ($current !== $expected) {
                flock($handle, LOCK_UN);
                fclose($handle);
                throw new ConflictException('The file changed before this write.', 'stale_write', [
                    'sha256' => is_string($current) ? $current : null,
                ]);
            }
        } elseif (is_link($absolute)) {
            throw ValidationException::withFields(['path' => 'Symlinks are not allowed.']);
        }
        $tmp = ($dir === '/' ? '' : $dir) . '/.lifedash-fs-' . bin2hex(random_bytes(8)) . '.tmp';
        $written = file_put_contents($tmp, $bytes, LOCK_EX);
        if ($written !== strlen($bytes)) {
            @unlink($tmp);
            if (is_resource($handle)) {
                flock($handle, LOCK_UN);
                fclose($handle);
            }
            throw ValidationException::withFields(['path' => 'That file could not be written.']);
        }
        if (!rename($tmp, $absolute)) {
            @unlink($tmp);
            if (is_resource($handle)) {
                flock($handle, LOCK_UN);
                fclose($handle);
            }
            throw ValidationException::withFields(['path' => 'That file could not be written.']);
        }
        if (is_resource($handle)) {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    private function assertDeletableTree(string $absolute): void
    {
        if (is_link($absolute)) {
            throw ValidationException::withFields(['path' => 'Symlinks are not allowed.']);
        }
        if (self::blocked(basename($absolute))) {
            throw ValidationException::withFields(['path' => 'That file is blocked.']);
        }
        if (!is_dir($absolute)) {
            return;
        }
        $names = scandir($absolute);
        if (!is_array($names)) {
            throw ValidationException::withFields(['path' => 'That directory could not be read.']);
        }
        foreach ($names as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $this->assertDeletableTree($absolute . '/' . $name);
        }
    }

    private function assertNoReadOnlyDescendant(string $absolute): void
    {
        $absolute = FilesystemSettings::canonical($absolute);
        foreach ($this->roots as $root) {
            if (!is_array($root) || FilesystemSettings::writeFlag($root['write'] ?? false)) {
                continue;
            }
            $path = FilesystemSettings::canonical((string) ($root['path'] ?? ''));
            if ($path === '' || $path === $absolute) {
                continue;
            }
            if ($this->inside($absolute, $path)) {
                throw ValidationException::withFields(['path' => 'A read-only directory is inside that path.']);
            }
        }
    }

    private function purge(string $root, string $absolute): void
    {
        $root = FilesystemSettings::canonical($root);
        $absolute = FilesystemSettings::canonical($absolute);
        if (!$this->inside($root, $absolute) || $absolute === $root) {
            throw ValidationException::withFields(['path' => 'Refusing to delete a filesystem root.']);
        }
        if (is_link($absolute) || self::blocked(basename($absolute))) {
            throw ValidationException::withFields(['path' => 'That file is blocked.']);
        }
        if (is_dir($absolute)) {
            $names = scandir($absolute);
            if (!is_array($names)) {
                throw ValidationException::withFields(['path' => 'That directory could not be read.']);
            }
            foreach ($names as $name) {
                if ($name === '.' || $name === '..') {
                    continue;
                }
                $this->purge($root, $absolute . '/' . $name);
            }
            if (!rmdir($absolute)) {
                throw ValidationException::withFields(['path' => 'That directory could not be deleted.']);
            }

            return;
        }
        if (!unlink($absolute)) {
            throw ValidationException::withFields(['path' => 'That file could not be deleted.']);
        }
    }

    public static function blocked(string $name): bool
    {
        $name = strtolower($name);

        return $name === '.git'
            || $name === '.env'
            || str_starts_with($name, '.env')
            || str_ends_with($name, '.env')
            || str_contains($name, '.env.');
    }

    /**
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    private function stamp(string $root, string $path, int $bytes, ?string $sha256, array $extra): array
    {
        return $extra + [
            'root'   => $root,
            'path'   => $path,
            'bytes'  => $bytes,
            'sha256' => $sha256,
        ];
    }
}
