<?php

declare(strict_types=1);

namespace Dashboard\Agents;

/**
 * What a coding job changed on disk.
 * OpenCode often prints no diff for a directory that is not a git checkout.
 */
final class OpenCodeWorkspace
{
    private const MAX_FILES = 4000;

    private const MAX_TEXT = 12000;

    /**
     * @return array{files: array<string, string>, truncated: bool, git: ?string}
     */
    public static function snapshot(string $dir): array
    {
        $empty = ['files' => [], 'truncated' => false, 'git' => null];
        $root = realpath($dir);
        if ($root === false || !is_dir($root)) {
            return $empty;
        }
        $files = [];
        $truncated = false;
        try {
            $directory = new \RecursiveDirectoryIterator(
                $root,
                \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::CURRENT_AS_FILEINFO
            );
            $filter = new \RecursiveCallbackFilterIterator(
                $directory,
                static function (\SplFileInfo $current): bool {
                    return $current->getFilename() !== '.git';
                }
            );
            $iterator = new \RecursiveIteratorIterator($filter, \RecursiveIteratorIterator::SELF_FIRST);
            $prefix = $root . DIRECTORY_SEPARATOR;
            foreach ($iterator as $info) {
                if (!$info instanceof \SplFileInfo) {
                    continue;
                }
                if (count($files) >= self::MAX_FILES) {
                    $truncated = true;
                    break;
                }
                $full = $info->getPathname();
                if ($full !== $root && !str_starts_with($full, $prefix)) {
                    continue;
                }
                $rel = substr($full, strlen($prefix));
                $rel = str_replace('\\', '/', $rel);
                if ($rel === '' || str_contains($rel, "\0") || preg_match('#(?:^|/)\.\.(?:/|$)#', $rel) === 1) {
                    continue;
                }
                $files[$rel] = self::signature($info);
            }
        } catch (\Throwable $e) {
            // A failed walk must not leave the coding job stuck in running.
            unset($e);

            return $empty;
        }

        return [
            'files'     => $files,
            'truncated' => $truncated,
            'git'       => self::isGit($root) ? self::gitMark($root) : null,
        ];
    }

    /**
     * @param array{files?: array<string, string>, truncated?: bool, git?: ?string} $before
     */
    public static function changes(string $dir, array $before): string
    {
        $after = self::snapshot($dir);
        $beforeFiles = is_array($before['files'] ?? null) ? $before['files'] : [];
        $paths = self::changedPaths($beforeFiles, $after['files']);
        $git = $after['git'];
        if (is_string($git) && $git !== '' && $git !== ($before['git'] ?? null)) {
            return self::clip($git);
        }
        $listed = $paths;
        if (is_string($git)) {
            $listed = array_values(array_filter(
                $paths,
                static fn (array $row): bool => $row['action'] !== 'modified'
            ));
        }
        $text = self::describe($listed);
        if (($before['truncated'] ?? false) || $after['truncated']) {
            $text = trim($text . "\ntruncated");
        }

        return self::clip($text);
    }

    private static function signature(\SplFileInfo $info): string
    {
        if ($info->isLink()) {
            $target = $info->getLinkTarget();

            return 'link:' . str_replace(["\r", "\n", "\0"], '', $target);
        }
        if ($info->isDir()) {
            return 'dir';
        }
        $size = $info->getSize();
        $sig = 'file:' . $size . ':' . $info->getMTime();
        if ($size >= 0 && $size <= 262144) {
            $hash = @md5_file($info->getPathname());
            if (is_string($hash) && $hash !== '') {
                $sig .= ':' . $hash;
            }
        }

        return $sig;
    }

    /**
     * @param array<string, string> $before
     * @param array<string, string> $after
     * @return list<array{action: string, path: string}>
     */
    private static function changedPaths(array $before, array $after): array
    {
        $rows = [];
        foreach ($after as $path => $sig) {
            if (!is_string($path) || !is_string($sig)) {
                continue;
            }
            if (!isset($before[$path])) {
                $rows[] = ['action' => 'created', 'path' => $path];
                continue;
            }
            if ($before[$path] !== $sig && $sig !== 'dir' && $before[$path] !== 'dir') {
                $rows[] = ['action' => 'modified', 'path' => $path];
            }
        }
        foreach ($before as $path => $sig) {
            if (!is_string($path) || isset($after[$path])) {
                continue;
            }
            $rows[] = ['action' => 'deleted', 'path' => $path];
        }
        usort($rows, static function (array $a, array $b): int {
            $order = ['created' => 0, 'modified' => 1, 'deleted' => 2];

            return [$order[$a['action']] ?? 9, $a['path']] <=> [$order[$b['action']] ?? 9, $b['path']];
        });

        return $rows;
    }

    /**
     * @param list<array{action: string, path: string}> $rows
     */
    private static function describe(array $rows): string
    {
        $lines = [];
        foreach ($rows as $row) {
            $lines[] = $row['action'] . ' ' . $row['path'];
        }

        return implode("\n", $lines);
    }

    private static function isGit(string $dir): bool
    {
        return is_dir($dir . '/.git') || is_file($dir . '/.git');
    }

    private static function gitMark(string $dir): ?string
    {
        $status = self::git($dir, ['status', '--short', '--untracked-files=all']);
        $diff = self::git($dir, ['diff', '--']);
        $staged = self::git($dir, ['diff', '--cached', '--']);
        if ($status === null || $diff === null || $staged === null) {
            return null;
        }

        return trim($status . "\n" . $diff . "\n" . $staged);
    }

    /**
     * @param list<string> $args
     */
    private static function git(string $dir, array $args): ?string
    {
        $binary = null;
        foreach (['/usr/bin/git', '/bin/git'] as $candidate) {
            if (is_executable($candidate)) {
                $binary = $candidate;
                break;
            }
        }
        if ($binary === null) {
            return null;
        }
        $command = array_merge([$binary, '-C', $dir, '-c', 'color.ui=never', '--no-optional-locks'], $args);
        $pipes = [];
        $proc = proc_open($command, [
            0 => ['file', '/dev/null', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ], $pipes);
        if (!is_resource($proc)) {
            return null;
        }
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $out = '';
        $deadline = microtime(true) + 3;
        $code = 1;
        while (true) {
            $out .= (string) stream_get_contents($pipes[1]);
            stream_get_contents($pipes[2]);
            if (strlen($out) > self::MAX_TEXT * 2) {
                proc_terminate($proc);
                self::closeGit($proc, $pipes);

                return null;
            }
            $status = proc_get_status($proc);
            if (!(bool) ($status['running'] ?? false)) {
                $code = (int) ($status['exitcode'] ?? 1);
                break;
            }
            if (microtime(true) > $deadline) {
                proc_terminate($proc);
                self::closeGit($proc, $pipes);

                return null;
            }
            usleep(10000);
        }
        $out .= (string) stream_get_contents($pipes[1]);
        self::closeGit($proc, $pipes);
        if ($code !== 0) {
            return null;
        }

        return $out;
    }

    /**
     * @param resource $proc
     * @param array<int, resource> $pipes
     */
    private static function closeGit($proc, array $pipes): void
    {
        foreach ([1, 2] as $fd) {
            if (isset($pipes[$fd]) && is_resource($pipes[$fd])) {
                fclose($pipes[$fd]);
            }
        }
        if (is_resource($proc)) {
            proc_close($proc);
        }
    }

    private static function clip(string $text): string
    {
        return mb_substr(trim($text), 0, self::MAX_TEXT);
    }
}
