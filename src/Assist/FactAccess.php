<?php

declare(strict_types=1);

namespace Dashboard\Assist;

use Dashboard\Api\V1\Scope;

/**
 * Which dashboard sources this caller may read through a shortcut.
 * A browser session is scopes null. Host and homelab then need an admin.
 * A token is checked with the same rules as the source's own route.
 */
final class FactAccess
{
    /**
     * @param list<string>|null $scopes
     */
    private function __construct(
        private readonly ?array $scopes,
        private readonly bool $admin,
    ) {}

    public static function session(bool $admin): self
    {
        return new self(null, $admin);
    }

    /**
     * @param list<string> $scopes
     */
    public static function token(array $scopes): self
    {
        return new self(array_values($scopes), false);
    }

    public function isToken(): bool
    {
        return $this->scopes !== null;
    }

    public function sessionAdmin(): bool
    {
        return $this->scopes === null && $this->admin;
    }

    public function allows(string $scope): bool
    {
        if ($this->scopes === null) {
            return true;
        }

        return Scope::allows($this->scopes, $scope);
    }

    public function denial(string $source): ?string
    {
        return match ($source) {
            'host'    => $this->host(),
            'unraid', 'jellyfin', 'plex' => $this->service($source),
            'spotify' => $this->area('spotify', 'Spotify requires the spotify scope.'),
            'todos'   => $this->area('todos', 'Todos require the todos scope.'),
            'vault'   => $this->area('pages', 'Vault search requires the pages scope.'),
            default   => 'That source is not available for this login.',
        };
    }

    private function host(): ?string
    {
        if ($this->scopes === null) {
            return $this->admin ? null : 'Host status requires an admin session.';
        }

        return Scope::allows($this->scopes, 'system:read') ? null : 'Host status requires system:read.';
    }

    private function service(string $service): ?string
    {
        $label = match ($service) {
            'unraid'   => 'Unraid',
            'jellyfin' => 'Jellyfin',
            'plex'     => 'Plex',
            default    => $service,
        };
        if ($this->scopes === null) {
            return $this->admin ? null : $label . ' requires an admin session.';
        }
        if (Scope::allows($this->scopes, $service . ':read')) {
            return null;
        }

        return $label . ' requires the ' . $service . ' scope.';
    }

    private function area(string $area, string $message): ?string
    {
        if ($this->scopes === null || Scope::allows($this->scopes, $area . ':read')) {
            return null;
        }

        return $message;
    }
}
