<?php

declare(strict_types=1);

namespace Dashboard\Api\V1;

use Dashboard\Mcp\Filesystem;
use Dashboard\Mcp\FilesystemSettings;
use Dashboard\Router\Router;
use Dashboard\Support\ForbiddenException;
use Dashboard\Support\ValidationException;
use Dashboard\Tracking\Services;

final class FilesystemApi
{
    public function __construct(
        private readonly ApiRunner $runner,
        private readonly Services $svc,
    ) {}

    public function register(Router $r): void
    {
        $r->get('/api/v1/fs/roots', fn () => $this->run(function (int $u): array {
            $this->assertAdmin($u);

            return $this->fs()->listRoots();
        }));
        $r->get('/api/v1/fs/list', fn () => $this->run(function (int $u): array {
            $this->assertAdmin($u);
            $depth = array_key_exists('max_depth', $_GET) ? $this->bounded($_GET['max_depth'], 'max_depth', 1, Filesystem::MAX_DEPTH) : 1;

            return $this->fs()->listDir($this->query('root'), $this->query('path'), $depth);
        }));
        $r->get('/api/v1/fs/stat', fn () => $this->run(function (int $u): array {
            $this->assertAdmin($u);

            return $this->fs()->stat($this->query('root'), $this->query('path'));
        }));
        $r->get('/api/v1/fs/file', fn () => $this->run(function (int $u): array {
            $this->assertAdmin($u);
            $offset = array_key_exists('offset', $_GET) ? $this->bounded($_GET['offset'], 'offset', 0, 67108864) : 0;
            $limit = array_key_exists('limit', $_GET) ? $this->bounded($_GET['limit'], 'limit', 1, Filesystem::MAX_BYTES) : Filesystem::MAX_BYTES;

            return $this->fs()->readFile($this->query('root'), $this->query('path'), $offset, $limit);
        }));
        $r->post('/api/v1/fs/file', fn () => $this->run(function (int $u): array {
            $this->assertAdmin($u);
            $body = $this->runner->body();
            if (!array_key_exists('content', $body)) {
                throw ValidationException::withFields(['content' => 'content is required.']);
            }

            return $this->fs()->writeFile(
                $this->text($body, 'root'),
                $this->text($body, 'path'),
                $this->text($body, 'content'),
                $this->text($body, 'encoding', 'utf-8'),
                $this->optionalText($body, 'expected_sha256'),
                $this->flag($body, 'create_parents'),
            );
        }, 200, true));
        $r->post('/api/v1/fs/mkdir', fn () => $this->run(function (int $u): array {
            $this->assertAdmin($u);
            $body = $this->runner->body();

            return $this->fs()->mkdir($this->text($body, 'root'), $this->text($body, 'path'), $this->flag($body, 'recursive'));
        }, 200, true));
        $r->post('/api/v1/fs/delete', fn () => $this->run(function (int $u): array {
            $this->assertAdmin($u);
            $body = $this->runner->body();

            return $this->fs()->delete(
                $this->text($body, 'root'),
                $this->text($body, 'path'),
                ($body['confirm'] ?? false) === true,
                $this->flag($body, 'recursive'),
            );
        }, 200, true));
    }

    private function fs(): Filesystem
    {
        return new Filesystem((new FilesystemSettings($this->svc->db))->roots());
    }

    private function assertAdmin(int $userId): void
    {
        // A bearer or OAuth token is not an admin grant. The user on the token has to still be an admin.
        $flag = $this->svc->db->fetchScalar('SELECT is_admin FROM users WHERE id = ?', [$userId]);
        if ((int) $flag !== 1) {
            throw new ForbiddenException('The MCP filesystem requires an admin.');
        }
    }

    private function query(string $key): string
    {
        $value = $_GET[$key] ?? '';
        if (!is_string($value)) {
            throw ValidationException::withFields([$key => $key . ' must be a string.']);
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $body
     */
    private function text(array $body, string $key, string $default = ''): string
    {
        if (!array_key_exists($key, $body)) {
            return $default;
        }
        $value = $body[$key];
        if (!is_string($value)) {
            throw ValidationException::withFields([$key => $key . ' must be a string.']);
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $body
     */
    private function optionalText(array $body, string $key): ?string
    {
        if (!array_key_exists($key, $body) || $body[$key] === null || $body[$key] === '') {
            return null;
        }
        if (!is_string($body[$key])) {
            throw ValidationException::withFields([$key => $key . ' must be a string.']);
        }

        return $body[$key];
    }

    /**
     * @param array<string, mixed> $body
     */
    private function flag(array $body, string $key): bool
    {
        if (!array_key_exists($key, $body)) {
            return false;
        }
        if (!is_bool($body[$key])) {
            throw ValidationException::withFields([$key => $key . ' must be true or false.']);
        }

        return $body[$key];
    }

    private function bounded(mixed $value, string $field, int $min, int $max): int
    {
        if (is_string($value) && preg_match('/^\d+$/', $value) === 1) {
            $value = (int) $value;
        }
        if (!is_int($value) || $value < $min || $value > $max) {
            throw ValidationException::withFields([$field => $field . ' is out of range.']);
        }

        return $value;
    }

    /**
     * @param callable(int): array<string, mixed> $fn
     */
    private function run(callable $fn, int $status = 200, bool $mutating = false): void
    {
        $this->runner->run($fn, $status, $mutating);
    }
}
