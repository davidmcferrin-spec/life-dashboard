<?php

declare(strict_types=1);

namespace Dashboard\Api\V1;

use Dashboard\Mcp\FilesystemSettings;
use Dashboard\Repos\DevRepos;
use Dashboard\Repos\GitHubCatalog;
use Dashboard\Repos\GitHubSettings;
use Dashboard\Repos\GitProcess;
use Dashboard\Router\Router;
use Dashboard\Support\ForbiddenException;
use Dashboard\Support\ValidationException;
use Dashboard\Tracking\Services;

final class ReposApi
{
    public function __construct(
        private readonly ApiRunner $runner,
        private readonly Services $svc,
        private readonly ?DevRepos $repos = null,
        private readonly ?GitHubCatalog $github = null,
    ) {}

    public function register(Router $r): void
    {
        $r->get('/api/v1/repos/settings', fn () => $this->run(function (int $u): array {
            $this->assertAdmin($u);

            return $this->settings()->view();
        }));
        $r->post('/api/v1/repos/settings', fn () => $this->run(function (int $u): array {
            $this->assertAdmin($u);

            return $this->settings()->save($this->runner->body(), $u);
        }, true));
        $r->get('/api/v1/repos', fn () => $this->run(function (int $u): array {
            $this->assertAdmin($u);

            return $this->repos()->list();
        }));
        $r->get('/api/v1/repos/github', fn () => $this->run(function (int $u): array {
            $this->assertAdmin($u);

            return $this->github()->list($this->query('q'));
        }));
        $r->post('/api/v1/repos/clone', fn () => $this->run(function (int $u): array {
            $this->assertAdmin($u);
            $body = $this->runner->body();

            return $this->reposFor($u)->clone(
                $this->text($body, 'owner'),
                $this->text($body, 'repo'),
                $this->text($body, 'name'),
                $this->flag($body, 'add_to_allowlist'),
            );
        }, true));
        $r->get('/api/v1/repos/{name}', fn (array $p) => $this->run(function (int $u) use ($p): array {
            $this->assertAdmin($u);

            return $this->repos()->status($this->name($p));
        }));
        $r->get('/api/v1/repos/{name}/diff', fn (array $p) => $this->run(function (int $u) use ($p): array {
            $this->assertAdmin($u);

            return $this->repos()->diff($this->name($p), $this->query('which'), $this->query('ref'));
        }));
        $r->post('/api/v1/repos/{name}/fetch', fn (array $p) => $this->run(function (int $u) use ($p): array {
            $this->assertAdmin($u);

            return $this->reposFor($u)->fetch($this->name($p));
        }, true));
        $r->post('/api/v1/repos/{name}/pull', fn (array $p) => $this->run(function (int $u) use ($p): array {
            $this->assertAdmin($u);

            return $this->reposFor($u)->pull($this->name($p));
        }, true));
        $r->post('/api/v1/repos/{name}/checkout', fn (array $p) => $this->run(function (int $u) use ($p): array {
            $this->assertAdmin($u);

            return $this->reposFor($u)->checkout($this->name($p), $this->text($this->runner->body(), 'branch'));
        }, true));
        $r->post('/api/v1/repos/{name}/branch', fn (array $p) => $this->run(function (int $u) use ($p): array {
            $this->assertAdmin($u);

            return $this->reposFor($u)->createBranch($this->name($p), $this->text($this->runner->body(), 'branch'));
        }, true));
        $r->post('/api/v1/repos/{name}/commit', fn (array $p) => $this->run(function (int $u) use ($p): array {
            $this->assertAdmin($u);
            $body = $this->runner->body();

            return $this->reposFor($u)->commit($this->name($p), $this->text($body, 'message'), $this->paths($body));
        }, true));
        $r->post('/api/v1/repos/{name}/delete', fn (array $p) => $this->run(function (int $u) use ($p): array {
            $this->assertAdmin($u);
            $body = $this->runner->body();

            return $this->reposFor($u)->delete($this->name($p), $this->flag($body, 'confirm'));
        }, true));
        $r->post('/api/v1/repos/{name}/move', fn (array $p) => $this->run(function (int $u) use ($p): array {
            $this->assertAdmin($u);
            $body = $this->runner->body();

            return $this->reposFor($u)->move(
                $this->name($p),
                $this->text($body, 'name'),
                $this->text($body, 'destination'),
                $this->flag($body, 'confirm'),
            );
        }, true));
        $r->post('/api/v1/repos/{name}/push', fn (array $p) => $this->run(function (int $u) use ($p): array {
            $this->assertAdmin($u);
            $body = $this->runner->body();

            return $this->reposFor($u)->push(
                $this->name($p),
                $this->flag($body, 'confirm'),
                $this->flag($body, 'force') || $this->flag($body, 'force_with_lease'),
                $this->text($body, 'refspec'),
            );
        }, true));
    }

    private function repos(): DevRepos
    {
        return $this->repos ?? $this->reposFor(0);
    }

    private function reposFor(int $userId): DevRepos
    {
        if ($this->repos !== null) {
            return $this->repos;
        }

        $settings = $this->settings();

        return new DevRepos(
            $settings->root(),
            $settings,
            new GitProcess(),
            new FilesystemSettings($this->svc->db),
            null,
            $userId,
        );
    }

    private function github(): GitHubCatalog
    {
        if ($this->github !== null) {
            return $this->github;
        }
        $settings = $this->settings();

        return new GitHubCatalog($settings, $settings->root());
    }

    private function settings(): GitHubSettings
    {
        return new GitHubSettings($this->svc->db);
    }

    private function assertAdmin(int $userId): void
    {
        // A bearer or OAuth token is not an admin grant. The user on the token has to still be an admin.
        $flag = $this->svc->db->fetchScalar('SELECT is_admin FROM users WHERE id = ?', [$userId]);
        if ((int) $flag !== 1) {
            throw new ForbiddenException('GitHub repos require an admin.');
        }
    }

    /**
     * @param array<string, string> $params
     */
    private function name(array $params): string
    {
        return DevRepos::dirName((string) ($params['name'] ?? ''));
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
    private function text(array $body, string $key): string
    {
        if (!array_key_exists($key, $body)) {
            return '';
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

    /**
     * @param array<string, mixed> $body
     * @return list<string>
     */
    private function paths(array $body): array
    {
        if (!array_key_exists('paths', $body) || $body['paths'] === null) {
            return [];
        }
        if (!is_array($body['paths'])) {
            throw ValidationException::withFields(['paths' => 'paths must be a list of files.']);
        }
        $out = [];
        foreach ($body['paths'] as $path) {
            if (!is_string($path)) {
                throw ValidationException::withFields(['paths' => 'paths must be a list of files.']);
            }
            $out[] = $path;
        }

        return $out;
    }

    /**
     * @param callable(int): array<string, mixed> $fn
     */
    private function run(callable $fn, bool $mutating = false): void
    {
        $this->runner->run($fn, 200, $mutating);
    }
}
