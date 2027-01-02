<?php

declare(strict_types=1);

namespace Dashboard\Api\V1;

use Dashboard\Audit\AuditLog;
use Dashboard\Audit\TokenStamp;
use Dashboard\Audit\ToolUsage;
use Dashboard\Auth\ApiTokenService;
use Dashboard\Auth\Auth;
use Dashboard\Auth\BearerTokens;
use Dashboard\Auth\OAuthRules;
use Dashboard\Auth\OAuthService;
use Dashboard\Knowledge\BrainActivity;
use Dashboard\Support\PublicUrl;
use Dashboard\Money\AccountNumberGuard;
use Dashboard\Support\CapturedResponse;
use Dashboard\Support\ConflictException;
use Dashboard\Support\ForbiddenException;
use Dashboard\Support\NotFoundException;
use Dashboard\Support\UnauthorizedException;
use Dashboard\Support\ValidationException;
use Dashboard\Health\StravaException;
use Dashboard\Homelab\HomelabException;
use Dashboard\WakeHub\WakeHubException;

/**
 * Session (CSRF on writes) or Authorization: Bearer. Bearer writes are actor "ai".
 */
final class ApiRunner
{
    private ?ApiActor $actor = null;

    private ?int $tokenId = null;

    private ?string $tokenName = null;

    private ?string $editorName = null;

    /** @var array<string, mixed>|null */
    private ?array $jsonBody = null;

    /** @var list<string>|null null means a browser session, which is unrestricted */
    private ?array $grantedScopes = null;

    private ?string $principalKind = null;

    private ?int $principalId = null;

    public function __construct(
        private readonly Auth $auth,
        private readonly ApiTokenService $tokens,
        private readonly AuditLog $audit,
        private readonly ?OAuthService $oauth = null,
        private readonly ?ToolUsage $usage = null,
    ) {}

    public function actor(): ApiActor
    {
        if ($this->actor === null) {
            throw new \LogicException('actor() before authentication.');
        }
        return $this->actor;
    }

    /**
     * @return list<string>|null
     */
    public function grantedScopes(): ?array
    {
        return $this->grantedScopes;
    }

    public function tokenId(): ?int
    {
        return $this->tokenId;
    }

    public function tokenName(): ?string
    {
        return $this->tokenName;
    }

    /** Token name for a bearer call, username for a signed-in session. */
    public function editorName(): string
    {
        $name = trim((string) $this->editorName);
        return $name === '' ? 'user' : $name;
    }

    public function principalKind(): ?string
    {
        return $this->principalKind;
    }

    public function principalId(): ?int
    {
        return $this->principalId;
    }

    /**
     * @param callable(int): array<string, mixed> $fn
     * @param list<string>|string|null $scope one required scope, or any of a list
     */
    public function run(callable $fn, int $status = 200, bool $mutating = false, array|string|null $scope = null): void
    {
        try {
            $userId = $this->authenticate($mutating, $scope);
            $payload = $fn($userId);
            $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
            $statusOut = $status;
            if (isset($payload['http_status']) && is_int($payload['http_status'])) {
                $statusOut = $payload['http_status'];
                unset($payload['http_status']);
            }
            $safePath = self::safePath();
            $deployRead = $method === 'GET' && str_contains($safePath, '/system/deploy');
            $fsRead = $method === 'GET' && ($safePath === '/api/v1/fs' || str_starts_with($safePath, '/api/v1/fs/'));
            // find-replace writes its own row on apply and none on a dry run.
            if ($mutating && !str_contains($safePath, '/api/v1/pages/find-replace')) {
                $this->auditCall($userId, $payload);
            } elseif (($this->actor()->kind === 'ai' && $method === 'GET' && !self::isMetaRead($safePath)) || $deployRead || $fsRead) {
                $this->auditRead($userId, $payload);
            }
            $this->reply($payload, $statusOut);
        } catch (UnauthorizedException $e) {
            header('WWW-Authenticate: ' . OAuthRules::wwwAuthenticate(PublicUrl::mcp()));
            header('Cache-Control: no-store');
            $this->reply(['error' => $e->getMessage()], 401);
        } catch (ForbiddenException $e) {
            $this->auditDeployFailure($e->getMessage());
            $this->reply(['error' => $e->getMessage()], 403);
        } catch (NotFoundException $e) {
            $this->auditDeployFailure($e->getMessage());
            $this->reply(['error' => $e->getMessage()], 404);
        } catch (ValidationException $e) {
            $this->auditDeployFailure($e->getMessage());
            $this->reply(['error' => $e->getMessage(), 'fields' => $e->fields()], 422);
        } catch (ConflictException $e) {
            $this->reply(['error' => $e->getMessage(), 'code' => $e->codeName] + $e->extra, 409);
        } catch (WakeHubException $e) {
            $this->reply(['error' => $e->getMessage(), 'code' => $e->codeName] + $e->extra, $e->status);
        } catch (HomelabException $e) {
            $this->reply(['error' => $e->getMessage(), 'code' => $e->codeName] + $e->extra, $e->status);
        } catch (StravaException $e) {
            $this->reply(['error' => $e->getMessage()], $e->status >= 400 && $e->status < 600 ? $e->status : 502);
        } catch (CapturedResponse $e) {
            throw $e;
        } catch (\Throwable $e) {
            $this->countUse(500);
            throw $e;
        }
    }

    /**
     * Authenticate, then let the callback write the response body.
     * Used for a private image, which is not JSON.
     */
    public function send(callable $fn): void
    {
        try {
            $userId = $this->authenticate(false, null);
            if ($this->actor()->kind === 'ai') {
                $this->auditRead($userId);
            }
            $fn($userId);
            $this->countUse(200);
        } catch (UnauthorizedException $e) {
            header('WWW-Authenticate: ' . OAuthRules::wwwAuthenticate(PublicUrl::mcp()));
            header('Cache-Control: no-store');
            $this->reply(['error' => $e->getMessage()], 401);
        } catch (ForbiddenException $e) {
            $this->reply(['error' => $e->getMessage()], 403);
        } catch (NotFoundException $e) {
            $this->reply(['error' => $e->getMessage()], 404);
        } catch (ValidationException $e) {
            $this->reply(['error' => $e->getMessage(), 'fields' => $e->fields()], 422);
        } catch (ConflictException $e) {
            $this->reply(['error' => $e->getMessage(), 'code' => $e->codeName] + $e->extra, 409);
        } catch (WakeHubException $e) {
            $this->reply(['error' => $e->getMessage(), 'code' => $e->codeName] + $e->extra, $e->status);
        } catch (HomelabException $e) {
            $this->reply(['error' => $e->getMessage(), 'code' => $e->codeName] + $e->extra, $e->status);
        } catch (StravaException $e) {
            $this->reply(['error' => $e->getMessage()], $e->status >= 400 && $e->status < 600 ? $e->status : 502);
        } catch (CapturedResponse $e) {
            throw $e;
        } catch (\Throwable $e) {
            $this->countUse(500);
            throw $e;
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function body(): array
    {
        if ($this->jsonBody !== null) {
            return $this->jsonBody;
        }
        $raw = file_get_contents('php://input');
        if ($raw === false || trim($raw) === '') {
            $this->jsonBody = [];
            return $this->jsonBody;
        }
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            throw ValidationException::withFields(['body' => 'Body must be a JSON object.']);
        }
        $this->jsonBody = $data;
        return $data;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function reply(array $payload, int $status): never
    {
        $this->countUse($status);
        jsonResponse($payload, $status);
    }

    /** One call by a key, refused or not. The count never stops the call. */
    private function countUse(int $status): void
    {
        $path = self::safePath();
        // Every MCP message reads this address first to check its key.
        if ($this->usage === null || $this->principalKind === null || $this->principalId === null || str_contains($path, '/agent-prompt')) {
            return;
        }
        // The phone asks this again as soon as it is answered, about a thousand times a day.
        if ($path === '/api/v1/phone/live' && $status < 400) {
            return;
        }
        try {
            $actor = $this->actor();
            $this->usage->count(
                $actor->userId,
                ToolUsage::label($actor->tool, $path),
                $this->principalKind,
                $this->principalId,
                (string) $this->tokenName,
                $status >= 400
            );
        } catch (\Throwable $e) {
            error_log('Tool usage was not counted: ' . $e->getMessage());
        }
    }

    /**
     * @param list<string>|string|null $scope
     */
    private function authenticate(bool $mutating, array|string|null $scope): int
    {
        $this->grantedScopes = null;
        $this->principalKind = null;
        $this->principalId = null;
        $this->editorName = null;
        $path = \Dashboard\Support\ApiFault::path();
        $bearer = self::bearerToken();
        $tool = self::toolHeader();

        if ($bearer !== null) {
            $oauth = $this->oauth;
            $row = BearerTokens::resolve(
                $bearer,
                fn (string $token): ?array => $this->tokens->authenticate($token),
                fn (string $token): ?array => $oauth?->authenticate($token),
            );
            if ($row === null) {
                throw new UnauthorizedException('Invalid or expired token.');
            }
            if (Scope::sessionOnly($path)) {
                $message = match (true) {
                    str_contains($path, '/api/v1/hermes') => 'Hermes chat requires a signed-in browser session.',
                    default => 'Creating, editing, revoking, and deleting tokens or OAuth clients requires a signed-in browser session.',
                };
                throw new ForbiddenException($message);
            }
            $this->grantedScopes = $row['scopes'];
            $this->actor = new ApiActor('ai', $row['user_id'], $tool);
            $this->tokenId = (int) $row['id'];
            $this->tokenName = (string) $row['name'];
            $this->editorName = $this->clipLabel($this->tokenName !== '' ? $this->tokenName : 'Agent');
            $kind = (string) ($row['principal_kind'] ?? 'token');
            $this->principalKind = in_array($kind, ['token', 'oauth'], true) ? $kind : 'token';
            $this->principalId = isset($row['principal_id']) ? (int) $row['principal_id'] : (int) $row['id'];
            $mailStatus = str_contains($path, '/api/v1/mail/status');
            if (!str_contains($path, '/agent-prompt') && !$mailStatus) {
                $required = $scope ?? Scope::forPath($path, $mutating);
                $allowed = Scope::allowsRequired($row['scopes'], $required);
                if (!$allowed) {
                    $label = is_array($required) ? implode(' or ', $required) : $required;
                    throw new ForbiddenException('Token is missing the ' . $label . ' scope.');
                }
            }
            return $row['user_id'];
        }

        $user = $this->auth->requireApiUser();
        if ($mutating) {
            validateCsrf();
        }
        $this->actor = new ApiActor('user', (int) $user['id'], $tool);
        $this->editorName = $this->clipLabel((string) ($user['username'] ?? 'user'));
        return (int) $user['id'];
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function auditCall(int $userId, array $payload): void
    {
        $actor = $this->actor();
        $this->audit->record(
            $userId,
            $actor->kind,
            $actor->tool,
            'POST',
            self::safePath(),
            $this->auditDetail('write', $payload)
        );
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function auditRead(int $userId, array $payload = []): void
    {
        $actor = $this->actor();
        try {
            $this->audit->record(
                $userId,
                $actor->kind,
                $actor->tool,
                'GET',
                self::safePath(),
                $this->auditDetail('read', $payload)
            );
        } catch (\Throwable) {
            // A read still answers when the audit row cannot be written.
        }
    }

    /**
     * The brain map and the audit feed are not agent work. Recording them
     * would draw a trace every time the map refreshes.
     */
    public static function isMetaRead(string $path): bool
    {
        foreach (['/audit', '/agent-prompt', '/realtime/token', '/pages/graph'] as $part) {
            if (str_contains($path, $part)) {
                return true;
            }
        }
        // The pod and the phone read these every few seconds. Each start, stop, and tap is still logged.
        return in_array($path, ['/api/v1/timers', '/api/v1/notifications', '/api/v1/health/water', '/api/v1/health/bowel/latest', '/api/v1/phone/live'], true);
    }

    /**
     * Entity type and id only. Notes, titles, and payees stay out of the log.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function auditDetail(string $verb, array $payload = []): array
    {
        $extra = [];
        $path = self::safePath();
        if (str_contains($path, '/system/deploy')) {
            $extra['entity'] = 'deploy';
            foreach (['job_id', 'confirm_sha', 'dry_run', 'state', 'mcp_updates', 'changed', 'previous'] as $key) {
                if (!array_key_exists($key, $payload)) {
                    continue;
                }
                $value = $payload[$key];
                if (is_bool($value) || (is_string($value) && preg_match('/^[A-Za-z0-9_:-]{1,80}$/', $value) === 1)) {
                    $extra[$key] = $value;
                }
            }
        }
        if (self::auditsCredentialChange($path)) {
            $extra = array_merge($extra, self::tokenChangeDetail($payload));
        }
        if ($verb === 'read' && str_contains($path, '/api/v1/money/')) {
            $filter = self::moneyFilter($_GET);
            if ($filter !== '') {
                $extra['filter'] = $filter;
            }
        }
        // A page read by its title has no id in the address. The Brain page needs to know which one it was.
        if (str_contains($path, '/api/v1/pages/') && BrainActivity::pageId($path) === null && is_int($payload['page']['id'] ?? null)) {
            $extra['page_id'] = $payload['page']['id'];
        }
        $sector = self::sectorFromPath($path);
        if ($sector !== null) {
            $extra['sector'] = $sector;
        }
        if (str_contains($path, '/assist')) {
            $extra['entity'] = 'assist';
            foreach (['route', 'shortcut', 'provider'] as $key) {
                $value = $payload[$key] ?? null;
                if (is_string($value) && preg_match('/^[A-Za-z0-9_:-]{1,80}$/', $value) === 1) {
                    $extra[$key] = $value;
                }
            }
            $reason = $payload['fallback_reason'] ?? null;
            if (is_string($reason) && $reason !== '' && preg_match('/^[\x20-\x7E]{1,180}$/', $reason) === 1) {
                $extra['fallback_reason'] = $reason;
            }
            if (isset($payload['local_concurrency']) && is_int($payload['local_concurrency'])) {
                $extra['local_concurrency'] = $payload['local_concurrency'];
            }
        }
        if (str_contains($path, '/pantry/lots/disposition')) {
            $asked = $payload['status'] ?? null;
            if ($asked === 'tossed' || $asked === 'eaten') {
                $extra['disposition'] = $asked;
            }
            $results = $payload['results'] ?? null;
            if (is_array($results)) {
                $ids = [];
                $failed = 0;
                foreach ($results as $row) {
                    if (!is_array($row) || !isset($row['lot_id']) || !is_numeric($row['lot_id'])) {
                        continue;
                    }
                    if (($row['ok'] ?? false) === true) {
                        $ids[] = (int) $row['lot_id'];
                    } else {
                        $failed++;
                    }
                }
                $extra['lot_ids'] = array_slice($ids, 0, 40);
                $extra['updated'] = count($ids);
                $extra['failed'] = $failed;
            }
        }
        if (str_contains($path, '/health/ingest')) {
            $counts = $payload['counts'] ?? null;
            if (is_array($counts)) {
                $safe = [];
                foreach ($counts as $key => $value) {
                    if (is_string($key) && preg_match('/^[a-z_]{1,24}$/', $key) === 1 && is_int($value)) {
                        $safe[$key] = $value;
                    }
                }
                $extra['counts'] = $safe;
            }
        }
        $entity = self::entityFromPath($path);
        if ($entity !== null) {
            $extra['entity'] = $entity;
            $id = self::entityIdFromPayload($payload) ?? self::entityIdFromPath($path);
            if ($id !== null) {
                $extra['entity_id'] = $id;
            }
        }
        if ($path === '/api/v1/fs' || str_starts_with($path, '/api/v1/fs/')) {
            $extra = array_merge($extra, self::filesystemAudit($payload));
        }
        if ($path === '/api/v1/repos' || str_starts_with($path, '/api/v1/repos/')) {
            $extra = array_merge($extra, self::reposAudit($payload));
        }
        if (str_contains($path, '/api/v1/agents/opencode')) {
            $extra['entity'] = 'opencode';
            $backend = $payload['backend'] ?? null;
            if (is_string($backend) && in_array($backend, ['opencode', 'claude', 'grok'], true)) {
                $extra['backend'] = $backend;
            }
            $model = $payload['model'] ?? null;
            if (is_string($model) && preg_match('/^[A-Za-z0-9][A-Za-z0-9._:@\/-]{0,160}$/', $model) === 1 && !str_contains($model, '..')) {
                $extra['model'] = $model;
            }
        }
        // What was called and on what. Its data can hold a lock's code, so that is not kept.
        if ($entity === 'home_assistant' && is_string($payload['did'] ?? null)) {
            $extra['did'] = mb_substr($payload['did'], 0, 240);
        }
        if ($entity === 'wake_hub') {
            if (isset($payload['device_id']) && is_numeric($payload['device_id'])) {
                $extra['device_id'] = (int) $payload['device_id'];
            }
            $action = $payload['action'] ?? null;
            if (is_string($action) && preg_match('/^[a-z_]{1,32}$/', $action) === 1) {
                $extra['action'] = $action;
            }
        }
        if ($this->actor()->kind !== 'ai') {
            return $extra;
        }
        return TokenStamp::detail($this->tokenId, $this->tokenName, $verb, $extra);
    }

    /**
     * Name and scopes from an edit, revoke, or delete. The plaintext secret is not copied.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public static function tokenChangeDetail(array $payload): array
    {
        $row = isset($payload['token']) && is_array($payload['token']) ? $payload['token'] : [];
        $out = [];
        if (isset($row['id']) && is_numeric($row['id']) && (int) $row['id'] > 0) {
            $out['token_id'] = (int) $row['id'];
        }
        $name = self::tokenLabel($row['name'] ?? null);
        if ($name !== null) {
            $out['token_name'] = $name;
        }
        $scopes = self::tokenScopeList($row['scopes'] ?? null);
        if ($scopes !== []) {
            $out['scopes'] = $scopes;
        }
        $previous = self::tokenLabel($payload['previous_name'] ?? null);
        if ($previous !== null) {
            $out['previous_name'] = $previous;
        }
        $previousScopes = self::tokenScopeList($payload['previous_scopes'] ?? null);
        if ($previousScopes !== []) {
            $out['previous_scopes'] = $previousScopes;
        }
        if (($payload['deleted'] ?? false) === true) {
            $out['deleted'] = true;
        }
        return $out;
    }

    private static function tokenLabel(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $name = trim($value);
        if ($name === '' || preg_match('/[\x00-\x1F]/', $name) === 1) {
            return null;
        }
        return mb_substr($name, 0, 120);
    }

    public static function auditsCredentialChange(string $path): bool
    {
        return preg_match('#/api/v1/(?:tokens|oauth/clients)/\d+#', $path) === 1;
    }

    /**
     * @return list<string>
     */
    private static function tokenScopeList(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }
        $scopes = [];
        foreach ($value as $scope) {
            if (!is_string($scope) || preg_match('/^[a-z0-9_*:.-]{1,40}$/', $scope) !== 1) {
                continue;
            }
            $scopes[] = $scope;
        }
        return $scopes;
    }

    /**
     * Root, relative path, size, and hash only. File contents stay out of the log.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public static function filesystemAudit(array $payload): array
    {
        $out = ['entity' => 'fs'];
        $root = $payload['root'] ?? null;
        if (is_string($root) && preg_match('/^[A-Za-z0-9._-]{1,64}$/', $root) === 1) {
            $out['root'] = $root;
        }
        $rel = $payload['path'] ?? null;
        if (is_string($rel) && preg_match('#^[A-Za-z0-9._/-]{0,300}$#', $rel) === 1) {
            $out['path'] = $rel;
        }
        if (isset($payload['bytes']) && is_int($payload['bytes']) && $payload['bytes'] >= 0) {
            $out['bytes'] = $payload['bytes'];
        }
        $sha = $payload['sha256'] ?? null;
        if (is_string($sha) && preg_match('/^[a-f0-9]{64}$/', $sha) === 1) {
            $out['sha256'] = $sha;
        }

        return $out;
    }

    /**
     * Repo name, branch, and sanitized remote only. Tokens, diffs, and file contents stay out.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public static function reposAudit(array $payload): array
    {
        $out = ['entity' => 'repos'];
        foreach (['name', 'branch', 'action', 'owner', 'repo', 'remote', 'which', 'ref'] as $key) {
            $value = $payload[$key] ?? null;
            if (!is_string($value) || $value === '') {
                continue;
            }
            $value = \Dashboard\Repos\GitProcess::redact($value);
            if (preg_match('/^[A-Za-z0-9._:\/@-]{1,300}$/', $value) !== 1) {
                continue;
            }
            $out[$key] = $value;
        }
        if (isset($payload['paths']) && is_array($payload['paths'])) {
            $paths = [];
            foreach ($payload['paths'] as $path) {
                if (is_string($path) && preg_match('#^[A-Za-z0-9._/-]{1,300}$#', $path) === 1) {
                    $paths[] = $path;
                }
            }
            if ($paths !== []) {
                $out['paths'] = array_slice($paths, 0, 40);
            }
        }
        if (array_key_exists('allowlisted', $payload)) {
            $out['allowlisted'] = $payload['allowlisted'] === true;
        }
        if (array_key_exists('token_set', $payload)) {
            $out['token_set'] = $payload['token_set'] === true;
        }
        if (isset($payload['owners']) && is_array($payload['owners'])) {
            $owners = [];
            foreach ($payload['owners'] as $owner) {
                if (is_string($owner) && preg_match('/^[A-Za-z0-9-]{1,40}$/', $owner) === 1) {
                    $owners[] = $owner;
                }
            }
            if ($owners !== []) {
                $out['owners'] = array_slice($owners, 0, 20);
            }
        }

        return $out;
    }

    public static function entityFromPath(string $path): ?string
    {
        if ($path === '/api/v1/repos' || str_starts_with($path, '/api/v1/repos/')) {
            return 'repos';
        }
        if (str_starts_with($path, '/api/v1/homeassistant/')) {
            return 'home_assistant';
        }
        if (str_contains($path, '/health/medications/') && str_contains($path, '/doses')) {
            return 'medication_dose';
        }
        $map = [
            '/money/plaid'          => 'plaid',
            '/money/benefit-pots'   => 'benefit_pot',
            '/money/options'        => 'money_options',
            '/money/inflows'        => 'inflow',
            '/money/payments'       => 'payment',
            '/money/payday'         => 'payday',
            '/money/bills'          => 'bill',
            '/money/envelopes'      => 'envelope',
            '/money/category-caps'  => 'budget',
            '/money/sinking-funds'  => 'sinking_fund',
            '/money/transactions'   => 'transaction',
            '/money/accounts'       => 'account',
            '/money/debts'          => 'debt',
            '/money/budget'         => 'budget',
            '/todos/categories'     => 'todo_category',
            '/todos/items'          => 'todo',
            '/todos/board'          => 'todo',
            '/projects'             => 'project',
            '/habits'               => 'habit',
            '/shopping/clear-bought' => 'shopping_item',
            '/shopping/items'       => 'shopping_item',
            '/shopping/lists'       => 'shopping_list',
            '/calls/contacts'       => 'contact',
            '/calls/agencies'       => 'vetted_agency',
            '/calls'                => 'call',
            '/pantry/products'      => 'product',
            '/pantry/recipes'       => 'recipe',
            '/pantry/meals/recipe'  => 'recipe',
            '/pantry/meals/prep'    => 'pantry_lot',
            '/pantry/meals/days'    => 'meal_plan_day',
            '/pantry/categories'    => 'pantry_category',
            '/pantry/meals'         => 'meal_component',
            '/pantry'               => 'pantry_lot',
            '/spotify'              => 'spotify',
            '/health/workouts'      => 'health_workout',
            '/health/meal-log'      => 'meal_log',
            '/health/blood-pressure' => 'blood_pressure',
            '/health/medications'   => 'medication',
            '/health/bowel'         => 'bowel_movement',
            '/health/pee'           => 'pee',
            '/health/water/drinks'  => 'drink',
            '/health/appointments'  => 'appointment',
            '/strava'               => 'strava',
            '/fitness/program'      => 'fitness_program',
            '/fitness/log'          => 'fitness_day',
            '/fitness/days'         => 'fitness_day',
            '/fitness/benchmarks'   => 'fitness_benchmark',
            '/fitness/flags'        => 'fitness_flag',
            '/fitness/workouts'     => 'fitness_workout',
            '/fitness'              => 'fitness_profile',
            '/health'               => 'health_point',
            '/digests'              => 'news_digest',
            '/trips'                => 'trip',
            '/timers'               => 'timer',
            '/alerts'               => 'alert',
            '/notifications'        => 'notification',
            '/v1/phone'             => 'phone',
            '/v1/location'          => 'location',
            '/v1/automations'       => 'automation',
            '/v1/calendar'          => 'calendar',
            '/v1/documents'         => 'document',
            '/videos'               => 'video',
            '/findings'             => 'finding',
            '/brief'                => 'brief',
            '/handoffs'             => 'handoff',
            '/stocks/sheet'         => 'stock_sheet',
            '/wakehub'              => 'wake_hub',
            '/plex'                 => 'plex',
            '/jellyfin'             => 'jellyfin',
            '/unraid'               => 'unraid',
            '/qbittorrent'          => 'qbittorrent',
            '/prowlarr'             => 'prowlarr',
            '/sonarr'               => 'sonarr',
            '/radarr'               => 'radarr',
            '/system/host'          => 'host',
            '/system/jobs'          => 'host',
            '/system/backup'        => 'host',
            '/system/deploy'        => 'deploy',
            '/assist'               => 'assist',
        ];
        foreach ($map as $fragment => $entity) {
            if (str_contains($path, $fragment)) {
                return $entity;
            }
        }
        return null;
    }

    /**
     * @param array<string, mixed> $payload
     */
    public static function entityIdFromPayload(array $payload): ?int
    {
        foreach (['debt', 'account', 'sinking_fund', 'bill', 'envelope', 'payment', 'inflow', 'pot', 'plaid_item', 'todo', 'category', 'project', 'transaction', 'habit', 'item', 'list', 'call', 'contact', 'agency', 'product', 'lot', 'component', 'pairing', 'recipe', 'day', 'playlist', 'prompt', 'reading', 'medication', 'dose', 'appointment', 'meal', 'handoff', 'digest', 'trip', 'video', 'finding', 'timer', 'calendar', 'document', 'place', 'stay', 'flight', 'automation'] as $key) {
            $row = $payload[$key] ?? null;
            if (is_array($row) && isset($row['id']) && is_numeric($row['id']) && (int) $row['id'] > 0) {
                return (int) $row['id'];
            }
        }
        foreach (['debt_id', 'account_id', 'sinking_fund_id', 'todo_id', 'entity_id', 'device_id', 'id'] as $key) {
            if (isset($payload[$key]) && is_numeric($payload[$key]) && (int) $payload[$key] > 0) {
                return (int) $payload[$key];
            }
        }
        return null;
    }

    public static function entityIdFromPath(string $path): ?int
    {
        if (preg_match('#/wakehub/devices/(\d+)\b#', $path, $m) === 1) {
            return (int) $m[1];
        }
        if (preg_match('#/health/blood-pressure/(\d+)\b#', $path, $m) === 1) {
            return (int) $m[1];
        }
        if (preg_match('#/(?:debts|accounts|transactions|sinking-funds|bills|envelopes|payments|inflows|benefit-pots|plaid/items|plaid/accounts|items|categories|habits|lists|calls|contacts|lots|products|recipes|components|playlists|prompts|medications|appointments|handoffs|trips|videos|findings|timers|alerts|notifications|digests|projects|calendar/sources|documents|location/places|location/stays|location/flown|automations)/(\d+)\b#', $path, $m) === 1) {
            return (int) $m[1];
        }
        return null;
    }

    public static function safePath(): string
    {
        return mb_substr(AccountNumberGuard::redact(\Dashboard\Support\ApiFault::path()) ?? \Dashboard\Support\ApiFault::path(), 0, 160);
    }

    /**
     * Tool name and filter only. Values that look like account numbers are removed.
     *
     * @param array<string, mixed> $query
     */
    public static function moneyFilter(array $query): string
    {
        $keep = [];
        foreach (['from', 'to', 'year', 'month', 'category', 'account', 'limit'] as $key) {
            if (!isset($query[$key]) || $query[$key] === '') {
                continue;
            }
            $value = AccountNumberGuard::redact(trim((string) $query[$key])) ?? '';
            if ($value === '' || str_contains($value, '[redacted]')) {
                continue;
            }
            $keep[$key] = mb_substr($value, 0, 80);
        }
        return http_build_query($keep);
    }

    private static function bearerToken(): ?string
    {
        foreach (['HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION'] as $key) {
            $value = $_SERVER[$key] ?? '';
            if (is_string($value) && preg_match('/^Bearer\s+(\S+)/i', $value, $m)) {
                return $m[1];
            }
        }
        return null;
    }

    public static function sectorFromPath(string $path): ?string
    {
        foreach (['money', 'health', 'fitness', 'strava', 'home', 'mail', 'agents'] as $sector) {
            if (str_contains($path, '/api/v1/' . $sector)) {
                return $sector;
            }
        }

        return null;
    }

    private function auditDeployFailure(string $message): void
    {
        if ($this->actor === null) {
            return;
        }
        $path = self::safePath();
        if (!str_contains($path, '/system/deploy')) {
            return;
        }
        $extra = [
            'entity' => 'deploy',
            'error'  => mb_substr($message, 0, 200),
        ];
        $detail = $this->actor->kind === 'ai'
            ? TokenStamp::detail($this->tokenId, $this->tokenName, 'write', $extra)
            : $extra;
        $this->audit->record(
            $this->actor->userId,
            $this->actor->kind,
            $this->actor->tool,
            is_string($_SERVER['REQUEST_METHOD'] ?? null) ? (string) $_SERVER['REQUEST_METHOD'] : 'POST',
            $path,
            $detail
        );
    }

    private function clipLabel(string $value): string
    {
        $value = trim($value);
        if ($value === '') {
            return 'user';
        }
        return mb_substr($value, 0, 80);
    }

    private static function toolHeader(): ?string
    {
        $value = $_SERVER['HTTP_X_LIFEDASH_TOOL'] ?? '';
        if (!is_string($value)) {
            return null;
        }
        $value = trim($value);
        return $value === '' ? null : mb_substr($value, 0, 64);
    }
}
