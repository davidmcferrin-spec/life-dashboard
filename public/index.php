<?php

declare(strict_types=1);

require __DIR__ . '/load-app.php';

use Dashboard\Api\AdminCloudStorageHandler;
use Dashboard\Api\ClipboardsHandler;
use Dashboard\Api\CloudPadHandler;
use Dashboard\Api\SharedCloudPadHandler;
use Dashboard\Api\SharedClipboardHandler;
use Dashboard\Api\FilesHandler;
use Dashboard\Api\StorageHandler;
use Dashboard\Api\SharedFileHandler;
use Dashboard\Share\ShareAccessGate;
use Dashboard\Share\ShareDeniedResponse;
use Dashboard\Api\FeedsHandler;
use Dashboard\Api\FlightsHandler;
use Dashboard\Api\PackagesHandler;
use Dashboard\Api\BookmarksHandler;
use Dashboard\Api\PingsHandler;
use Dashboard\Api\NotificationsHandler;
use Dashboard\Api\ClockAlarmHandler;
use Dashboard\Api\PreferencesHandler;
use Dashboard\Api\JarvisWizardHandler;
use Dashboard\Api\StocksHandler;
use Dashboard\Api\TodosHandler;
use Dashboard\Auth\Auth;
use Dashboard\Bookmark\BookmarkService;
use Dashboard\DB\Database;
use Dashboard\DB\Schema;
use Dashboard\Router\Router;
use Dashboard\Settings\FeedPreferenceService;
use Dashboard\Settings\PreferenceService;
use Dashboard\Deploy\DeployService;
use Dashboard\System\SystemHealthService;
use Dashboard\User\UserService;

$db = Database::getInstance();

// Legacy (SQLite on Dreamhost) auto-migrated on every request. On PostgreSQL,
// migrations run at deploy time (deploy/bin/lifedash-deploy) so concurrent
// requests never race a schema change; AUTO_MIGRATE=true restores the old behaviour.
if (!$db->isPgsql() || \Dashboard\Config::bool('AUTO_MIGRATE', false)) {
    (new Schema($db))->migrate(quiet: true);
}
$auth = new Auth($db);

$router = new Router();

// Unauthenticated liveness/readiness probe for uptime monitors and the
// Cloudflare tunnel. Reveals nothing beyond up/down.
$router->get('/healthz', function () use ($db): void {
    header('Cache-Control: no-store');
    try {
        $db->fetchScalar('SELECT 1');
        jsonResponse(['status' => 'ok']);
    } catch (\Throwable $e) {
        error_log('[Dashboard][healthz] ' . $e->getMessage());
        jsonResponse(['status' => 'db_unavailable'], 503);
    }
});

// -------------------------------------------------------
// Public routes
// -------------------------------------------------------

$router->get('/login', function () use ($auth): void {
    if ($auth->user() !== null) {
        redirect(consumeLoginNext() ?? '/');
    }
    require VIEWS_DIR . '/login.php';
});

$router->post('/login', function () use ($auth): void {
    validateCsrf();

    $identifier = trim($_POST['identifier'] ?? '');
    $password   = $_POST['password'] ?? '';

    $user = $auth->attempt($identifier, $password);

    if ($user === null) {
        $_SESSION['login_error'] = 'Invalid username or password.';
        redirect('/login');
    }

    redirect(consumeLoginNext() ?? '/');
});

(new \Dashboard\Auth\OAuthController($db, $auth))->register($router);

$router->get('/logout', function () use ($auth): void {
    $auth->logout();
    redirect('/login');
});

// Auto-login via token URL: /auto/{64-char hex token}
$router->get('/auto/{token}', function (array $params) use ($auth): void {
    $user = $auth->attemptWithToken($params['token']);

    if ($user === null) {
        // Don't reveal why it failed — just redirect to login
        redirect('/login');
    }

    redirect('/');
});

// Public clipboard share links (12-char code grants access to one board only)
$sharedClipboardApi = new SharedClipboardHandler($db);

$router->get('/share/denied', function (): void {
    ShareDeniedResponse::html();
});

$router->get('/share/clipboard/{token}', function (array $params) use ($db): void {
    $shareToken = (string) ($params['token'] ?? '');
    if (!ShareAccessGate::clipboardShareAllowed($shareToken, $db)) {
        ShareDeniedResponse::html();
    }
    $pageTitle      = 'Shared clipboard';
    $themePref      = 'jarvis';
    $themeLocalOnly = true;
    require VIEWS_DIR . '/share/clipboard.php';
});

$router->get('/api/share/clipboard/{token}', function (array $params) use ($sharedClipboardApi): void {
    $sharedClipboardApi->get($params);
});

$router->post('/api/share/clipboard/{token}/save', function (array $params) use ($sharedClipboardApi): void {
    $sharedClipboardApi->save($params);
});

$sharedCloudPadApi = new SharedCloudPadHandler($db);

$router->get('/share/cloudpad/{token}', function (array $params) use ($db): void {
    $shareToken = (string) ($params['token'] ?? '');
    if (!ShareAccessGate::cloudpadShareAllowed($shareToken, $db)) {
        ShareDeniedResponse::html();
    }
    $pageTitle      = 'Shared CloudPad canvas';
    $themePref      = 'jarvis';
    $themeLocalOnly = true;
    require VIEWS_DIR . '/share/cloudpad.php';
});

$router->get('/api/share/cloudpad/{token}', function (array $params) use ($sharedCloudPadApi): void {
    $sharedCloudPadApi->get($params);
});

$sharedFileApi = new SharedFileHandler($db);

$router->get('/share/file/{token}', function (array $params) use ($db): void {
    $shareToken = (string) ($params['token'] ?? '');
    if (!ShareAccessGate::fileShareAllowed($shareToken, $db)) {
        ShareDeniedResponse::html();
    }
    $pageTitle      = 'Shared file';
    $themePref      = 'jarvis';
    $themeLocalOnly = true;
    require VIEWS_DIR . '/share/file.php';
});

$router->get('/api/share/file/{token}', function (array $params) use ($sharedFileApi): void {
    $sharedFileApi->get($params);
});

$router->get('/api/share/file/{token}/download', function (array $params) use ($sharedFileApi): void {
    $sharedFileApi->download($params);
});

// -------------------------------------------------------
// Authenticated routes
// -------------------------------------------------------

$router->get('/', function () use ($auth, $db): void {
    $user = $auth->requireAuth();
    require VIEWS_DIR . '/dashboard.php';
});

$router->get('/clipboards', function () use ($auth): void {
    $user = $auth->requireAuth();
    require VIEWS_DIR . '/settings/clipboards.php';
});

$router->get('/cloudpad', function () use ($auth): void {
    $user = $auth->requireAuth();
    $_GET['tab'] = 'cloudpad';
    require VIEWS_DIR . '/settings/clipboards.php';
});

$router->get('/flights', function () use ($auth): void {
    $user = $auth->requireAuth();
    require VIEWS_DIR . '/flights.php';
});

$router->get('/packages', function () use ($auth): void {
    $user = $auth->requireAuth();
    require VIEWS_DIR . '/settings/packages.php';
});

$router->get('/news', function () use ($auth): void {
    $user = $auth->requireAuth();
    require VIEWS_DIR . '/news.php';
});

$router->get('/feeds', function () use ($auth): void {
    $user = $auth->requireAuth();
    require VIEWS_DIR . '/feeds.php';
});

$router->get('/todos', function () use ($auth): void {
    $user = $auth->requireAuth();
    require VIEWS_DIR . '/todos.php';
});

$router->get('/projects', function () use ($auth): void {
    $user = $auth->requireAuth();
    require VIEWS_DIR . '/projects.php';
});

$router->get('/projects/{slug}', function (array $params) use ($auth): void {
    $user = $auth->requireAuth();
    $projectSlug = (string) ($params['slug'] ?? '');
    require VIEWS_DIR . '/project.php';
});

$router->get('/digest', function () use ($auth): void {
    $user = $auth->requireAuth();
    require VIEWS_DIR . '/digest.php';
});

$router->get('/hermes', function () use ($auth): void {
    $user = $auth->requireAdmin();
    require VIEWS_DIR . '/hermes.php';
});

$router->get('/agents', function () use ($auth): void {
    $user = $auth->requireAdmin();
    require VIEWS_DIR . '/agents.php';
});

$router->get('/health', function () use ($auth): void {
    $user = $auth->requireAuth();
    require VIEWS_DIR . '/health.php';
});

$router->get('/health/bathroom', function () use ($auth): void {
    $user = $auth->requireAuth();
    $log = ($_GET['log'] ?? '') === 'bowel' ? 'bowel' : 'pee';
    require VIEWS_DIR . '/bathroom.php';
});

$router->get('/health/bowel', function () use ($auth): void {
    $auth->requireAuth();
    redirect('/health/bathroom?log=bowel');
});

$router->get('/health/meals', function () use ($auth): void {
    $user = $auth->requireAuth();
    require VIEWS_DIR . '/food-log.php';
});

$router->get('/health/duplicates', function () use ($auth): void {
    $user = $auth->requireAdmin();
    require VIEWS_DIR . '/health-duplicates.php';
});

$router->get('/health/hidden', function () use ($auth): void {
    $user = $auth->requireAdmin();
    require VIEWS_DIR . '/health-hidden.php';
});

$router->get('/fitness', function () use ($auth): void {
    $user = $auth->requireAuth();
    require VIEWS_DIR . '/fitness.php';
});

$router->get('/brief', function () use ($auth): void {
    $user = $auth->requireAuth();
    require VIEWS_DIR . '/brief.php';
});

$router->get('/handoffs', function () use ($auth, $db): void {
    $user = $auth->requireAuth();
    require VIEWS_DIR . '/handoffs.php';
});

$router->get('/trips', function () use ($auth): void {
    $user = $auth->requireAuth();
    require VIEWS_DIR . '/trips.php';
});

$router->get('/calls', function () use ($auth): void {
    $user = $auth->requireAuth();
    require VIEWS_DIR . '/calls.php';
});

$router->get('/videos', function () use ($auth, $db): void {
    $user = $auth->requireAuth();
    require VIEWS_DIR . '/videos.php';
});

$router->get('/graph', function () use ($auth): void {
    $user = $auth->requireAuth();
    require VIEWS_DIR . '/graph.php';
});

$router->get('/shopping', function () use ($auth): void {
    $user = $auth->requireAuth();
    require VIEWS_DIR . '/shopping.php';
});

$router->get('/pantry', function () use ($auth): void {
    $user = $auth->requireAuth();
    require VIEWS_DIR . '/pantry.php';
});

$router->get('/spotify', function () use ($auth): void {
    $user = $auth->requireAuth();
    require VIEWS_DIR . '/spotify.php';
});

$router->get('/clock', function () use ($auth): void {
    $user = $auth->requireAuth();
    require VIEWS_DIR . '/clock.php';
});

$router->get('/calendar', function () use ($auth): void {
    $user = $auth->requireAuth();
    require VIEWS_DIR . '/calendar.php';
});

$router->get('/documents', function () use ($auth): void {
    $user = $auth->requireAuth();
    require VIEWS_DIR . '/documents.php';
});

$router->get('/trips/map', function () use ($auth): void {
    $user = $auth->requireAuth();
    require VIEWS_DIR . '/travel-map.php';
});

$router->get('/trips/duplicates', function () use ($auth): void {
    $user = $auth->requireAuth();
    require VIEWS_DIR . '/trips-duplicates.php';
});

$router->get('/automations', function () use ($auth): void {
    $user = $auth->requireAuth();
    require VIEWS_DIR . '/automations.php';
});

$router->get('/house', function () use ($auth): void {
    $user = $auth->requireAdmin();
    require VIEWS_DIR . '/house.php';
});

$router->get('/alerts', function () use ($auth): void {
    $user = $auth->requireAuth();
    require VIEWS_DIR . '/alerts.php';
});

$router->get('/settings', function () use ($auth): void {
    $user = $auth->requireAuth();
    require VIEWS_DIR . '/settings.php';
});

$router->get('/settings/appearance', function () use ($auth): void {
    $user = $auth->requireAuth();
    require VIEWS_DIR . '/settings/appearance.php';
});

$router->get('/settings/account', function () use ($auth): void {
    $user = $auth->requireAuth();
    require VIEWS_DIR . '/settings/account.php';
});

$router->get('/settings/jarvis', function () use ($auth): void {
    $user = $auth->requireAuth();
    require VIEWS_DIR . '/settings/jarvis.php';
});

$router->get('/settings/clock', function () use ($auth): void {
    $user = $auth->requireAuth();
    require VIEWS_DIR . '/settings/clock.php';
});

$router->get('/stocks', function () use ($auth): void {
    $user = $auth->requireAuth();
    require VIEWS_DIR . '/stocks.php';
});

$router->get('/wake', function () use ($auth): void {
    $user = $auth->requireAuth();
    require VIEWS_DIR . '/wake.php';
});

$router->get('/repos', function () use ($auth, $db): void {
    $user = $auth->requireAdmin();
    $github = (new \Dashboard\Repos\GitHubSettings($db))->view();
    require VIEWS_DIR . '/repos.php';
});

$router->get('/homelab', function () use ($auth, $db): void {
    $user = $auth->requireAuth();
    $homelabServices = array_intersect_key(
        \Dashboard\Homelab\Catalog::SERVICES,
        array_flip(\Dashboard\Homelab\HomelabService::fromDatabase($db)->enabledIds((int) $user['id']))
    );
    require VIEWS_DIR . '/homelab.php';
});

$router->get('/settings/stocks', function () use ($auth): void {
    $auth->requireAuth();
    redirect('/stocks');
});

$router->get('/settings/bookmarks', function () use ($auth, $db): void {
    $user = $auth->requireAuth();
    $capture = \Dashboard\Bookmark\BookmarkCaptureService::fromDatabase($db);
    $bookmarkletHref = $capture->bookmarkletHref((int) $user['id']);
    require VIEWS_DIR . '/settings/bookmarks.php';
});

$router->get('/settings/feeds', function () use ($auth): void {
    $user = $auth->requireAuth();
    require VIEWS_DIR . '/settings/feeds.php';
});

$router->get('/settings/flights', function (): void {
    redirect('/flights');
});

$router->get('/settings/flight-provider', function () use ($auth, $db): void {
    $user = $auth->requireAdmin();
    $flightSetup = null;
    foreach ((new \Dashboard\Settings\SetupConfig($db))->view()['groups'] as $group) {
        if (($group['id'] ?? '') === 'flights') {
            $flightSetup = $group;
            break;
        }
    }
    if (!is_array($flightSetup)) {
        http_response_code(500);
        echo 'Flight provider settings are unavailable.';
        return;
    }
    require VIEWS_DIR . '/settings/flight-provider.php';
});

$router->post('/settings/flight-provider', function () use ($auth, $db): void {
    validateCsrf();
    $user = $auth->requireAdmin();
    $values = [
        'FLIGHT_PROVIDER'         => (string) ($_POST['provider'] ?? ''),
        'OPENSKY_CLIENT_ID'       => (string) ($_POST['opensky_client_id'] ?? ''),
        'OPENSKY_CLIENT_SECRET'   => (string) ($_POST['opensky_client_secret'] ?? ''),
        'FLIGHTAWARE_API_KEY'     => (string) ($_POST['flightaware_key'] ?? ''),
    ];
    try {
        (new \Dashboard\Settings\SetupConfig($db))->save('flights', $values, (int) $user['id']);
        \Dashboard\Support\SettingsFlash::ok('Flight provider saved.');
    } catch (\InvalidArgumentException $e) {
        \Dashboard\Support\SettingsFlash::error($e->getMessage());
    }
    redirect('/settings/flight-provider');
});

$router->get('/settings/packages', function () use ($auth): void {
    $auth->requireAuth();
    $query = $_SERVER['QUERY_STRING'] ?? '';
    redirect('/packages' . ($query !== '' ? '?' . $query : ''));
});

$router->get('/settings/clipboards', function () use ($auth): void {
    $auth->requireAuth();
    $query = $_SERVER['QUERY_STRING'] ?? '';
    redirect('/clipboards' . ($query !== '' ? '?' . $query : ''));
});

$router->get('/settings/cloudpad', function () use ($auth): void {
    $auth->requireAuth();
    redirect('/cloudpad');
});

$router->get('/cloudpad/canvas/{id}', function (array $params) use ($auth): void {
    $user = $auth->requireAuth();
    $canvasId = (int) ($params['id'] ?? 0);
    if ($canvasId <= 0) {
        redirect('/cloudpad');
    }
    require VIEWS_DIR . '/cloudpad/canvas.php';
});

$router->get('/settings/weather', function () use ($auth): void {
    $user = $auth->requireAuth();
    require VIEWS_DIR . '/settings/weather.php';
});

$router->get('/settings/pings', function () use ($auth): void {
    $user = $auth->requireAuth();
    require VIEWS_DIR . '/settings/pings.php';
});

$router->get('/settings/todos', function () use ($auth): void {
    $user = $auth->requireAuth();
    require VIEWS_DIR . '/settings/todos.php';
});

$router->post('/settings/todos/display', function () use ($auth, $db): void {
    validateCsrf();
    $user = $auth->requireAuth();
    (new \Dashboard\Settings\ToolSettings($db))->save((int) $user['id'], 'todos', [
        'default_list' => (string) ($_POST['default_list'] ?? ''),
        'start_view' => (string) ($_POST['start_view'] ?? 'list'),
        'show_overdue_home' => isset($_POST['show_overdue_home']),
        'remind_morning' => isset($_POST['remind_morning']),
    ]);
    \Dashboard\Support\SettingsFlash::ok('Todo display settings saved.');
    redirect('/settings/todos');
});

$router->get('/settings/tokens', function () use ($auth, $db): void {
    $user   = $auth->requireAuth();
    $tokens = $auth->getTokens((int) $user['id']);
    require VIEWS_DIR . '/settings/tokens.php';
});

$router->post('/settings/tokens/create', function () use ($auth): void {
    validateCsrf();
    $user = $auth->requireAuth();

    $label    = trim($_POST['label'] ?? '');
    $expiry   = $_POST['expires_in'] ?: null; // e.g. 'P30D', 'P1Y', or empty

    $token = $auth->createToken((int) $user['id'], $label ?: null, $expiry);

    $_SESSION['new_token'] = $token;
    redirect('/settings/tokens');
});

$router->post('/settings/tokens/revoke', function () use ($auth): void {
    validateCsrf();
    $user    = $auth->requireAuth();
    $tokenId = (int) ($_POST['token_id'] ?? 0);

    $auth->revokeToken($tokenId, (int) $user['id']);
    redirect('/settings/tokens');
});

$router->post('/settings/tokens/regenerate', function () use ($auth): void {
    validateCsrf();
    $user    = $auth->requireAuth();
    $tokenId = (int) ($_POST['token_id'] ?? 0);

    $newToken = $auth->regenerateToken($tokenId, (int) $user['id']);

    if ($newToken !== null) {
        $_SESSION['new_token'] = $newToken;
    }

    redirect('/settings/tokens');
});

$router->post('/settings/tokens/expiry', function () use ($auth): void {
    validateCsrf();
    $user      = $auth->requireAuth();
    $tokenId   = (int) ($_POST['token_id'] ?? 0);
    $expiresIn = $_POST['expires_in'] ?: null;

    $auth->setTokenExpiry($tokenId, (int) $user['id'], $expiresIn);
    redirect('/settings/tokens');
});

$userService = new UserService($db, $auth);

$router->get('/settings/setup', function () use ($auth, $db): void {
    \Dashboard\Settings\BrowserOnly::reject();
    $user = $auth->requireAdmin();
    $setupState = (new \Dashboard\Settings\SetupConfig($db))->view();
    require VIEWS_DIR . '/settings/setup.php';
});

$router->post('/api/setup', function () use ($auth, $db): void {
    \Dashboard\Settings\BrowserOnly::reject();
    validateCsrf();
    $user = $auth->requireAuth();
    if (!$auth->isAdmin($user)) {
        jsonResponse(['error' => 'Admin only.'], 403);
    }
    $body = json_decode(file_get_contents('php://input') ?: '', true);
    if (!is_array($body)) {
        jsonResponse(['error' => 'Body must be a JSON object.'], 422);
    }
    $values = is_array($body['values'] ?? null) ? $body['values'] : [];
    try {
        $setup = new \Dashboard\Settings\SetupConfig($db);
        $setup->save((string) ($body['group'] ?? ''), $values, (int) $user['id']);
        jsonResponse(['ok' => true, 'setup' => $setup->view()]);
    } catch (\InvalidArgumentException $e) {
        jsonResponse(['error' => $e->getMessage()], 422);
    }
});

$router->post('/api/setup/service', function () use ($auth): void {
    \Dashboard\Settings\BrowserOnly::reject();
    validateCsrf();
    $user = $auth->requireAuth();
    if (!$auth->isAdmin($user)) {
        jsonResponse(['error' => 'Admin only.'], 403);
    }
    $body = json_decode(file_get_contents('php://input') ?: '', true);
    $action = is_array($body) ? (string) ($body['action'] ?? '') : '';
    if ($action !== 'restart-mcp') {
        jsonResponse(['error' => 'Unknown service action.'], 422);
        return;
    }
    try {
        $queued = (new \Dashboard\Settings\ServiceControl())->request('restart-mcp');
        jsonResponse(['ok' => true, 'service' => $queued]);
    } catch (\Throwable $e) {
        jsonResponse(['error' => $e->getMessage()], 422);
    }
});

$router->get('/settings/tunnel', function () use ($auth, $db): void {
    \Dashboard\Settings\BrowserOnly::reject();
    $user = $auth->requireAdmin();
    $tunnelPage = new \Dashboard\Settings\TunnelSettings($db);
    $tunnelPage->queueStatus();
    $tunnel = $tunnelPage->view();
    require VIEWS_DIR . '/settings/tunnel.php';
});

$router->get('/api/settings/tunnel', function () use ($auth, $db): void {
    \Dashboard\Settings\BrowserOnly::reject();
    $user = $auth->requireAuth();
    if (!$auth->isAdmin($user)) {
        jsonResponse(['error' => 'Admin only.'], 403);
    }
    $tunnelPage = new \Dashboard\Settings\TunnelSettings($db);
    $tunnelPage->queueStatus();
    jsonResponse(['ok' => true, 'tunnel' => $tunnelPage->view()]);
});

$router->post('/api/settings/tunnel', function () use ($auth, $db): void {
    \Dashboard\Settings\BrowserOnly::reject();
    validateCsrf();
    $user = $auth->requireAuth();
    if (!$auth->isAdmin($user)) {
        jsonResponse(['error' => 'Admin only.'], 403);
    }
    $body = json_decode(file_get_contents('php://input') ?: '', true);
    if (!is_array($body)) {
        jsonResponse(['error' => 'Body must be a JSON object.'], 422);
        return;
    }
    $tunnelPage = new \Dashboard\Settings\TunnelSettings($db);
    try {
        $action = (string) ($body['action'] ?? 'save');
        if ($action === 'save') {
            $values = is_array($body['values'] ?? null) ? $body['values'] : [];
            $tunnelPage->save($values, (int) $user['id']);
        } else {
            $tunnelPage->act($action);
        }
        $tunnelPage->queueStatus();
        jsonResponse(['ok' => true, 'tunnel' => $tunnelPage->view()]);
    } catch (\InvalidArgumentException $e) {
        jsonResponse(['error' => $e->getMessage()], 422);
    }
});

$router->get('/settings/ollama', function () use ($auth, $db): void {
    $user = $auth->requireAdmin();
    $ollama = (new \Dashboard\Ollama\OllamaService($db))->view();
    require VIEWS_DIR . '/settings/ollama.php';
});

$router->get('/settings/host', function () use ($auth, $db): void {
    $user = $auth->requireAdmin();
    $monitor = new \Dashboard\Host\HostMonitor($db);
    $host = $monitor->live(($_GET['fresh'] ?? '') === '1');
    $hostOptions = $monitor->options();
    require VIEWS_DIR . '/settings/host.php';
});

$router->post('/settings/host', function () use ($auth, $db): void {
    validateCsrf();
    $user = $auth->requireAdmin();
    try {
        (new \Dashboard\Host\HostMonitor($db))->saveOptions($_POST, (int) $user['id']);
        \Dashboard\Support\SettingsFlash::ok('System settings saved.');
    } catch (\InvalidArgumentException $e) {
        \Dashboard\Support\SettingsFlash::error($e->getMessage());
    }
    redirect('/settings/host');
});

$router->get('/settings/system', function () use ($auth, $db): void {
    $user         = $auth->requireAdmin();
    $health       = new SystemHealthService();
    $cronJobs     = $health->getCronJobs();
    $jobStates    = array_column(\Dashboard\Alerts\JobWatch::fromDatabase($db)->states(), null, 'job');
    $healthChecks = $health->getHealthChecks();
    $logTails     = [];

    foreach ($health->jobIds() as $jobId) {
        $logTails[$jobId] = $health->tailLog($jobId);
    }

    $deployStatus = (new DeployService($db))->status();

    require VIEWS_DIR . '/settings/system.php';
});

$router->get('/settings/cloud-storage', function () use ($auth): void {
    $user = $auth->requireAdmin();
    require VIEWS_DIR . '/settings/cloud-storage.php';
});

$adminCloudApi = new AdminCloudStorageHandler();

$router->get('/api/admin/cloud-storage', function () use ($auth, $adminCloudApi): void {
    $user = $auth->requireAdmin();
    $adminCloudApi->status($user);
});

$router->post('/api/admin/cloud-storage', function () use ($auth, $adminCloudApi): void {
    $user = $auth->requireAdmin();
    $adminCloudApi->save($user);
});

$router->get('/settings/users', function () use ($auth, $userService): void {
    $user     = $auth->requireAdmin();
    $accounts = $userService->listAccounts();
    require VIEWS_DIR . '/settings/users.php';
});

$router->post('/settings/users/create', function () use ($auth, $userService): void {
    validateCsrf();
    $auth->requireAdmin();

    try {
        $userService->createAccount(
            trim((string) ($_POST['username'] ?? '')),
            trim((string) ($_POST['email'] ?? '')),
            (string) ($_POST['password'] ?? ''),
            isset($_POST['is_admin']),
        );
        \Dashboard\Support\SettingsFlash::ok('User created.');
    } catch (\InvalidArgumentException $e) {
        \Dashboard\Support\SettingsFlash::error($e->getMessage());
    }

    redirect('/settings/users');
});

$router->post('/settings/users/{id}/update', function (array $params) use ($auth, $userService): void {
    validateCsrf();
    $acting = $auth->requireAdmin();
    $id     = (int) $params['id'];

    try {
        $userService->updateAccount(
            $id,
            trim((string) ($_POST['username'] ?? '')),
            trim((string) ($_POST['email'] ?? '')),
            isset($_POST['is_admin']),
            (int) $acting['id'],
        );
        \Dashboard\Support\SettingsFlash::ok('Account updated.');
    } catch (\InvalidArgumentException $e) {
        \Dashboard\Support\SettingsFlash::error($e->getMessage());
    }

    redirect('/settings/users');
});

$router->post('/settings/users/{id}/password', function (array $params) use ($auth, $userService): void {
    validateCsrf();
    $auth->requireAdmin();
    $id = (int) $params['id'];

    try {
        $userService->setPassword($id, (string) ($_POST['password'] ?? ''));
        \Dashboard\Support\SettingsFlash::ok('Password updated.');
    } catch (\InvalidArgumentException $e) {
        \Dashboard\Support\SettingsFlash::error($e->getMessage());
    }

    redirect('/settings/users');
});

$router->post('/settings/users/{id}/delete', function (array $params) use ($auth, $userService): void {
    validateCsrf();
    $acting = $auth->requireAdmin();
    $id     = (int) $params['id'];

    try {
        $userService->deleteAccount($id, (int) $acting['id']);
        \Dashboard\Support\SettingsFlash::ok('User deleted.');
    } catch (\InvalidArgumentException $e) {
        \Dashboard\Support\SettingsFlash::error($e->getMessage());
    }

    redirect('/settings/users');
});

$prefService = new PreferenceService($db);
$feedPrefs   = FeedPreferenceService::fromDatabase($db);
$bookmarks   = BookmarkService::fromDatabase($db);

$router->post('/settings/preferences', function () use ($auth, $prefService): void {
    validateCsrf();
    $user   = $auth->requireAuth();
    $userId = (int) $user['id'];

    try {
        $prefService->setSearchEngine($userId, (string) ($_POST['search_engine'] ?? 'google'));
        $prefService->setTheme($userId, (string) ($_POST['theme'] ?? 'dark'));
        if (isset($_POST['color_scheme'])) {
            $prefService->setColorScheme($userId, (string) $_POST['color_scheme']);
        }
        if (isset($_POST['jarvis_accent'])) {
            $prefService->setJarvisAccent($userId, (string) $_POST['jarvis_accent']);
        }
        $prefService->setClockFormat($userId, (string) ($_POST['clock_format'] ?? '12h'));
        $prefService->setShowBroadcastWeek($userId, isset($_POST['show_broadcast_week']));
        $prefService->setShowBookmarkIcons($userId, isset($_POST['show_bookmark_icons']));
        $prefService->setAiPresence($userId, isset($_POST['ai_presence']));
        $prefService->setGridMaxWidth($userId, isset($_POST['grid_max_width']));
        $prefService->setPrivacyItems($userId, array_values(array_filter((array) ($_POST['privacy_items'] ?? []), 'is_string')));
    } catch (\InvalidArgumentException $e) {
        \Dashboard\Support\SettingsFlash::error($e->getMessage());
        redirect('/settings/appearance');
    }

    // Widget visibility/order/height/columns are legacy (pre-grid) prefs: the grid
    // (dashboard_widgets) is the source of truth; they are read once to seed it.

    \Dashboard\Support\SettingsFlash::ok('General settings saved.');
    redirect('/settings/appearance');
});

$router->post('/settings/clock', function () use ($auth, $prefService): void {
    validateCsrf();
    $user   = $auth->requireAuth();
    $userId = (int) $user['id'];

    try {
        $prefService->setFocusClockFromPost($userId, $_POST);
    } catch (\InvalidArgumentException $e) {
        \Dashboard\Support\SettingsFlash::error($e->getMessage());
        redirect('/settings/clock');
    }

    \Dashboard\Support\SettingsFlash::ok('Clock settings saved.');
    redirect('/settings/clock');
});

$router->post('/settings/feeds', function () use ($auth, $feedPrefs): void {
    validateCsrf();
    $user   = $auth->requireAuth();
    $userId = (int) $user['id'];

    $sources = $feedPrefs->listWithState($userId);
    $enabled = [];
    foreach ($sources as $source) {
        $id           = (int) $source['id'];
        $enabled[$id] = isset($_POST['feed'][$id]);
    }
    $feedPrefs->save($userId, $enabled);

    \Dashboard\Support\SettingsFlash::ok('Dashboard feed pins saved.');
    redirect('/settings/feeds');
});

$router->post('/settings/feeds/add', function () use ($auth, $feedPrefs): void {
    validateCsrf();
    $user   = $auth->requireAuth();
    $userId = (int) $user['id'];

    try {
        $feedPrefs->feedSourceService()->create(
            $userId,
            trim((string) ($_POST['name'] ?? '')),
            trim((string) ($_POST['url'] ?? '')),
        );
        \Dashboard\Support\SettingsFlash::ok('Feed added.');
    } catch (\InvalidArgumentException $e) {
        \Dashboard\Support\SettingsFlash::error($e->getMessage());
    }

    redirect('/settings/feeds');
});

$router->post('/settings/feeds/{id}/delete', function (array $params) use ($auth, $feedPrefs): void {
    validateCsrf();
    $user     = $auth->requireAuth();
    $userId   = (int) $user['id'];
    $sourceId = (int) ($params['id'] ?? 0);

    try {
        $feedPrefs->feedSourceService()->delete($userId, $sourceId);
        \Dashboard\Support\SettingsFlash::ok('Feed deleted.');
    } catch (\InvalidArgumentException $e) {
        \Dashboard\Support\SettingsFlash::error($e->getMessage());
    }

    redirect('/settings/feeds');
});

$router->post('/settings/bookmarks/folder/create', function () use ($auth, $bookmarks): void {
    validateCsrf();
    $user = $auth->requireAuth();
    try {
        $bookmarks->createFolder((int) $user['id'], (string) ($_POST['name'] ?? ''), $_POST['icon'] ?? null);
        \Dashboard\Support\SettingsFlash::ok('Folder created.');
    } catch (\Throwable $e) {
        \Dashboard\Support\SettingsFlash::error($e->getMessage());
    }
    redirect('/settings/bookmarks');
});

$router->post('/settings/bookmarks/folder/{id}/update', function (array $params) use ($auth, $bookmarks): void {
    validateCsrf();
    $user = $auth->requireAuth();
    $id   = (int) $params['id'];
    try {
        if (!$bookmarks->updateFolder($id, (int) $user['id'], (string) ($_POST['name'] ?? ''), $_POST['icon'] ?? null)) {
            \Dashboard\Support\SettingsFlash::error('Folder not found.');
        } else {
            \Dashboard\Support\SettingsFlash::ok('Folder updated.');
        }
    } catch (\Throwable $e) {
        \Dashboard\Support\SettingsFlash::error($e->getMessage());
    }
    redirect('/settings/bookmarks');
});

$router->post('/settings/bookmarks/folder/{id}/delete', function (array $params) use ($auth, $bookmarks): void {
    validateCsrf();
    $user = $auth->requireAuth();
    $bookmarks->deleteFolder((int) $params['id'], (int) $user['id']);
    \Dashboard\Support\SettingsFlash::ok('Folder deleted.');
    redirect('/settings/bookmarks');
});

$router->post('/settings/bookmarks/create', function () use ($auth, $bookmarks): void {
    validateCsrf();
    $user     = $auth->requireAuth();
    $folderId = isset($_POST['folder_id']) && $_POST['folder_id'] !== ''
        ? (int) $_POST['folder_id']
        : null;
    try {
        $bookmarks->createBookmark(
            (int) $user['id'],
            (string) ($_POST['title'] ?? ''),
            (string) ($_POST['url'] ?? ''),
            $folderId,
            $_POST['favicon_url'] ?? null,
        );
        \Dashboard\Support\SettingsFlash::ok('Bookmark added.');
    } catch (\Throwable $e) {
        \Dashboard\Support\SettingsFlash::error($e->getMessage());
    }
    redirect('/settings/bookmarks');
});

$router->post('/settings/bookmarks/{id}/update', function (array $params) use ($auth, $bookmarks): void {
    validateCsrf();
    $user = $auth->requireAuth();
    $folderRaw = $_POST['folder_id'] ?? '';
    $folderId  = $folderRaw !== '' && $folderRaw !== null ? (int) $folderRaw : null;
    try {
        if (!$bookmarks->updateBookmark(
            (int) $params['id'],
            (int) $user['id'],
            (string) ($_POST['title'] ?? ''),
            (string) ($_POST['url'] ?? ''),
            $folderId,
            $_POST['favicon_url'] ?? null,
        )) {
            \Dashboard\Support\SettingsFlash::error('Bookmark not found.');
        } else {
            \Dashboard\Support\SettingsFlash::ok('Bookmark updated.');
        }
    } catch (\Throwable $e) {
        \Dashboard\Support\SettingsFlash::error($e->getMessage());
    }
    redirect('/settings/bookmarks');
});

$router->post('/settings/bookmarks/{id}/delete', function (array $params) use ($auth, $bookmarks): void {
    validateCsrf();
    $user = $auth->requireAuth();
    $bookmarks->deleteBookmark((int) $params['id'], (int) $user['id']);
    \Dashboard\Support\SettingsFlash::ok('Bookmark deleted.');
    redirect('/settings/bookmarks');
});

// -------------------------------------------------------
// JSON API routes (called by JS widgets)
// -------------------------------------------------------

$preferencesApi = new PreferencesHandler($db);

$router->get('/api/preferences', function () use ($auth, $preferencesApi): void {
    $user = $auth->requireAuth();
    $preferencesApi->get($user);
});

$router->post('/api/preferences', function () use ($auth, $preferencesApi): void {
    $user = $auth->requireAuth();
    $preferencesApi->save($user);
});

$jarvisWizard = new JarvisWizardHandler($db);
$router->post('/api/jarvis/identity', function () use ($auth, $jarvisWizard): void {
    \Dashboard\Settings\BrowserOnly::reject();
    validateCsrf();
    $jarvisWizard->saveIdentity($auth->requireAuth());
});
$router->post('/api/jarvis/voice', function () use ($auth, $jarvisWizard): void {
    \Dashboard\Settings\BrowserOnly::reject();
    validateCsrf();
    $jarvisWizard->saveVoice($auth->requireAuth());
});
$router->post('/api/jarvis/routines', function () use ($auth, $jarvisWizard): void {
    \Dashboard\Settings\BrowserOnly::reject();
    validateCsrf();
    $jarvisWizard->saveRoutines($auth->requireAuth());
});
$router->post('/api/jarvis/routines/confirm', function () use ($auth, $jarvisWizard): void {
    \Dashboard\Settings\BrowserOnly::reject();
    validateCsrf();
    $jarvisWizard->confirmRoutine($auth->requireAuth());
});
$router->post('/api/jarvis/privacy', function () use ($auth, $jarvisWizard): void {
    \Dashboard\Settings\BrowserOnly::reject();
    validateCsrf();
    $jarvisWizard->savePrivacy($auth->requireAuth());
});
$router->post('/api/jarvis/initialize', function () use ($auth, $jarvisWizard): void {
    \Dashboard\Settings\BrowserOnly::reject();
    validateCsrf();
    $jarvisWizard->initialize($auth->requireAuth());
});

$router->get('/api/weather', function () use ($auth): void {
    $auth->requireAuth();
    require PUBLIC_DIR . '/api/weather.php';
});

$router->get('/api/time', function () use ($auth): void {
    $auth->requireAuth();
    require PUBLIC_DIR . '/api/time.php';
});

$feedsApi = new FeedsHandler($db);

$router->get('/api/feeds', function () use ($auth, $feedsApi): void {
    $user = $auth->requireAuth();
    $feedsApi->list($user);
});

$flightsApi  = new FlightsHandler($db);
$packagesApi = new PackagesHandler($db);
$pingsApi    = new PingsHandler($db);
$stocksApi   = new StocksHandler($db);
$bookmarksApi = new BookmarksHandler($db);

$router->get('/api/flights', function () use ($auth, $flightsApi): void {
    $user = $auth->requireAuth();
    $flightsApi->list($user);
});

$router->post('/api/flights/create', function () use ($auth, $flightsApi): void {
    $user = $auth->requireAuth();
    $flightsApi->create($user);
});

$router->post('/api/flights/{id}/update', function (array $params) use ($auth, $flightsApi): void {
    $user = $auth->requireAuth();
    $flightsApi->update($user, $params);
});

$router->post('/api/flights/{id}/delete', function (array $params) use ($auth, $flightsApi): void {
    $user = $auth->requireAuth();
    $flightsApi->delete($user, $params);
});

$router->get('/api/packages', function () use ($auth, $packagesApi): void {
    $user = $auth->requireAuth();
    $packagesApi->list($user);
});

$router->post('/api/packages/create', function () use ($auth, $packagesApi): void {
    $user = $auth->requireAuth();
    $packagesApi->create($user);
});

$router->post('/api/packages/{id}/update', function (array $params) use ($auth, $packagesApi): void {
    $user = $auth->requireAuth();
    $packagesApi->update($user, $params);
});

$router->post('/api/packages/{id}/delete', function (array $params) use ($auth, $packagesApi): void {
    $user = $auth->requireAuth();
    $packagesApi->delete($user, $params);
});

$router->get('/api/pings', function () use ($auth, $pingsApi): void {
    $user = $auth->requireAuth();
    $pingsApi->list($user);
});

$router->post('/api/pings/create', function () use ($auth, $pingsApi): void {
    $user = $auth->requireAuth();
    $pingsApi->create($user);
});

$router->post('/api/pings/{id}/update', function (array $params) use ($auth, $pingsApi): void {
    $user = $auth->requireAuth();
    $pingsApi->update($user, $params);
});

$router->post('/api/pings/{id}/delete', function (array $params) use ($auth, $pingsApi): void {
    $user = $auth->requireAuth();
    $pingsApi->delete($user, $params);
});

$notificationsApi = new NotificationsHandler($db);

$router->get('/api/notifications', function () use ($auth, $notificationsApi): void {
    $user = $auth->requireApiUser();
    $notificationsApi->list($user);
});

$router->post('/api/notifications', function () use ($auth, $notificationsApi): void {
    $user = $auth->requireApiUser();
    $notificationsApi->create($user);
});

$router->post('/api/notifications/read', function () use ($auth, $notificationsApi): void {
    $user = $auth->requireApiUser();
    $notificationsApi->markAll($user);
});

$router->post('/api/notifications/{id}/read', function (array $params) use ($auth, $notificationsApi): void {
    $user = $auth->requireApiUser();
    $notificationsApi->markRead($user, $params);
});

$router->get('/api/bookmarks', function () use ($auth, $bookmarksApi): void {
    $user = $auth->requireAuth();
    $bookmarksApi->list($user);
});

$router->post('/api/bookmarks/folders/create', function () use ($auth, $bookmarksApi): void {
    $user = $auth->requireAuth();
    $bookmarksApi->createFolder($user);
});

$router->post('/api/bookmarks/folders/{id}/update', function (array $params) use ($auth, $bookmarksApi): void {
    $user = $auth->requireAuth();
    $bookmarksApi->updateFolder($user, $params);
});

$router->post('/api/bookmarks/folders/{id}/delete', function (array $params) use ($auth, $bookmarksApi): void {
    $user = $auth->requireAuth();
    $bookmarksApi->deleteFolder($user, $params);
});

$router->post('/api/bookmarks/create', function () use ($auth, $bookmarksApi): void {
    $user = $auth->requireAuth();
    $bookmarksApi->createBookmark($user);
});

$router->get('/api/bookmarks/{id}/favicon', function (array $params) use ($auth, $bookmarksApi): void {
    $user = $auth->requireAuth();
    $bookmarksApi->streamFavicon($user, $params);
});

$router->get('/api/bookmarks/{id}/favicon/candidates', function (array $params) use ($auth, $bookmarksApi): void {
    $user = $auth->requireAuth();
    $bookmarksApi->faviconCandidates($user, $params);
});

$router->post('/api/bookmarks/{id}/favicon/fetch', function (array $params) use ($auth, $bookmarksApi): void {
    $user = $auth->requireAuth();
    $bookmarksApi->fetchFavicon($user, $params);
});

$router->post('/api/bookmarks/{id}/favicon/upload', function (array $params) use ($auth, $bookmarksApi): void {
    $user = $auth->requireAuth();
    $bookmarksApi->uploadFavicon($user, $params);
});

$router->get('/api/bookmarks/capture-token', function () use ($auth, $bookmarksApi): void {
    $user = $auth->requireAuth();
    $bookmarksApi->captureToken($user);
});

$router->post('/api/bookmarks/capture-from-page', function () use ($bookmarksApi): void {
    $bookmarksApi->captureFromPage();
});

$router->post('/api/bookmarks/{id}/update', function (array $params) use ($auth, $bookmarksApi): void {
    $user = $auth->requireAuth();
    $bookmarksApi->updateBookmark($user, $params);
});

$router->post('/api/bookmarks/{id}/delete', function (array $params) use ($auth, $bookmarksApi): void {
    $user = $auth->requireAuth();
    $bookmarksApi->deleteBookmark($user, $params);
});

$router->get('/api/stocks', function () use ($auth, $stocksApi): void {
    $user = $auth->requireAuth();
    $stocksApi->list($user);
});

$router->post('/api/stocks/create', function () use ($auth, $stocksApi): void {
    $user = $auth->requireAuth();
    $stocksApi->create($user);
});

$router->post('/api/stocks/{id}/update', function (array $params) use ($auth, $stocksApi): void {
    $user = $auth->requireAuth();
    $stocksApi->update($user, $params);
});

$router->post('/api/stocks/{id}/delete', function (array $params) use ($auth, $stocksApi): void {
    $user = $auth->requireAuth();
    $stocksApi->delete($user, $params);
});

$todosApi = new TodosHandler($db);

$router->get('/api/todos', function () use ($auth, $todosApi): void {
    $user = $auth->requireAuth();
    $todosApi->list($user);
});

$router->get('/api/todos/widget', function () use ($auth, $todosApi): void {
    $user = $auth->requireAuth();
    $todosApi->widget($user);
});

$router->get('/api/todos/assigned', function () use ($auth, $todosApi): void {
    $user = $auth->requireAuth();
    $todosApi->assigned($user);
});

$router->post('/api/todos/create', function () use ($auth, $todosApi): void {
    $user = $auth->requireAuth();
    $todosApi->createList($user);
});

$router->get('/api/todos/{id}/items', function (array $params) use ($auth, $todosApi): void {
    $user = $auth->requireAuth();
    $todosApi->listItems($user, $params);
});

$router->post('/api/todos/{id}/update', function (array $params) use ($auth, $todosApi): void {
    $user = $auth->requireAuth();
    $todosApi->updateList($user, $params);
});

$router->post('/api/todos/{id}/delete', function (array $params) use ($auth, $todosApi): void {
    $user = $auth->requireAuth();
    $todosApi->deleteList($user, $params);
});

$router->post('/api/todos/{id}/items/create', function (array $params) use ($auth, $todosApi): void {
    $user = $auth->requireAuth();
    $todosApi->createItem($user, $params);
});

$router->post('/api/todos/{id}/archive-completed', function (array $params) use ($auth, $todosApi): void {
    $user = $auth->requireAuth();
    $todosApi->archiveCompleted($user, $params);
});

$router->post('/api/todos/items/{id}/update', function (array $params) use ($auth, $todosApi): void {
    $user = $auth->requireAuth();
    $todosApi->updateItem($user, $params);
});

$router->post('/api/todos/items/{id}/delete', function (array $params) use ($auth, $todosApi): void {
    $user = $auth->requireAuth();
    $todosApi->deleteItem($user, $params);
});

$router->get('/api/todos/{id}/shares', function (array $params) use ($auth, $todosApi): void {
    $user = $auth->requireAuth();
    $todosApi->listShares($user, $params);
});

$router->post('/api/todos/{id}/shares/user', function (array $params) use ($auth, $todosApi): void {
    $user = $auth->requireAuth();
    $todosApi->shareWithUser($user, $params);
});

$router->post('/api/todos/{id}/shares/user/{shareId}/remove', function (array $params) use ($auth, $todosApi): void {
    $user = $auth->requireAuth();
    $todosApi->removeUserShare($user, $params);
});

$clipboardsApi = new ClipboardsHandler($db);

$router->get('/api/clipboards', function () use ($auth, $clipboardsApi): void {
    $user = $auth->requireAuth();
    $clipboardsApi->list($user);
});

$router->post('/api/clipboards/create', function () use ($auth, $clipboardsApi): void {
    $user = $auth->requireAuth();
    $clipboardsApi->create($user);
});

$router->get('/api/clipboards/{id}', function (array $params) use ($auth, $clipboardsApi): void {
    $user = $auth->requireAuth();
    $clipboardsApi->get($user, $params);
});

$router->post('/api/clipboards/{id}/save', function (array $params) use ($auth, $clipboardsApi): void {
    $user = $auth->requireAuth();
    $clipboardsApi->save($user, $params);
});

$router->post('/api/clipboards/{id}/settings', function (array $params) use ($auth, $clipboardsApi): void {
    $user = $auth->requireAuth();
    $clipboardsApi->settings($user, $params);
});

$router->post('/api/clipboards/{id}/delete', function (array $params) use ($auth, $clipboardsApi): void {
    $user = $auth->requireAuth();
    $clipboardsApi->delete($user, $params);
});

$router->get('/api/clipboards/{id}/shares', function (array $params) use ($auth, $clipboardsApi): void {
    $user = $auth->requireAuth();
    $clipboardsApi->listShares($user, $params);
});

$router->post('/api/clipboards/{id}/shares/link', function (array $params) use ($auth, $clipboardsApi): void {
    $user = $auth->requireAuth();
    $clipboardsApi->createShareLink($user, $params);
});

$router->post('/api/clipboards/{id}/shares/link/{linkId}/revoke', function (array $params) use ($auth, $clipboardsApi): void {
    $user = $auth->requireAuth();
    $clipboardsApi->revokeShareLink($user, $params);
});

$router->post('/api/clipboards/{id}/shares/user', function (array $params) use ($auth, $clipboardsApi): void {
    $user = $auth->requireAuth();
    $clipboardsApi->shareWithUser($user, $params);
});

$router->post('/api/clipboards/{id}/shares/user/{shareId}/remove', function (array $params) use ($auth, $clipboardsApi): void {
    $user = $auth->requireAuth();
    $clipboardsApi->removeUserShare($user, $params);
});

$cloudpadApi = new CloudPadHandler($db);

$router->get('/api/cloudpad', function () use ($auth, $cloudpadApi): void {
    $user = $auth->requireAuth();
    $cloudpadApi->list($user);
});

$router->post('/api/cloudpad/create', function () use ($auth, $cloudpadApi): void {
    $user = $auth->requireAuth();
    $cloudpadApi->create($user);
});

$router->get('/api/cloudpad/{id}', function (array $params) use ($auth, $cloudpadApi): void {
    $user = $auth->requireAuth();
    $cloudpadApi->get($user, $params);
});

$router->post('/api/cloudpad/{id}/save', function (array $params) use ($auth, $cloudpadApi): void {
    $user = $auth->requireAuth();
    $cloudpadApi->save($user, $params);
});

$router->post('/api/cloudpad/{id}/update', function (array $params) use ($auth, $cloudpadApi): void {
    $user = $auth->requireAuth();
    $cloudpadApi->update($user, $params);
});

$router->post('/api/cloudpad/{id}/delete', function (array $params) use ($auth, $cloudpadApi): void {
    $user = $auth->requireAuth();
    $cloudpadApi->delete($user, $params);
});

$router->get('/api/cloudpad/{id}/control', function (array $params) use ($auth, $cloudpadApi): void {
    $user = $auth->requireAuth();
    $cloudpadApi->controlStatus($user, $params);
});

$router->post('/api/cloudpad/{id}/control/take', function (array $params) use ($auth, $cloudpadApi): void {
    $user = $auth->requireAuth();
    $cloudpadApi->controlTake($user, $params);
});

$router->post('/api/cloudpad/{id}/control/request', function (array $params) use ($auth, $cloudpadApi): void {
    $user = $auth->requireAuth();
    $cloudpadApi->controlRequest($user, $params);
});

$router->post('/api/cloudpad/{id}/control/grant', function (array $params) use ($auth, $cloudpadApi): void {
    $user = $auth->requireAuth();
    $cloudpadApi->controlGrant($user, $params);
});

$router->post('/api/cloudpad/{id}/control/deny', function (array $params) use ($auth, $cloudpadApi): void {
    $user = $auth->requireAuth();
    $cloudpadApi->controlDeny($user, $params);
});

$router->post('/api/cloudpad/{id}/control/release', function (array $params) use ($auth, $cloudpadApi): void {
    $user = $auth->requireAuth();
    $cloudpadApi->controlRelease($user, $params);
});

$router->post('/api/cloudpad/{id}/control/heartbeat', function (array $params) use ($auth, $cloudpadApi): void {
    $user = $auth->requireAuth();
    $cloudpadApi->controlHeartbeat($user, $params);
});

$router->get('/api/cloudpad/{id}/shares', function (array $params) use ($auth, $cloudpadApi): void {
    $user = $auth->requireAuth();
    $cloudpadApi->listShares($user, $params);
});

$router->post('/api/cloudpad/{id}/shares/link', function (array $params) use ($auth, $cloudpadApi): void {
    $user = $auth->requireAuth();
    $cloudpadApi->createShareLink($user, $params);
});

$router->post('/api/cloudpad/{id}/shares/link/{linkId}/revoke', function (array $params) use ($auth, $cloudpadApi): void {
    $user = $auth->requireAuth();
    $cloudpadApi->revokeShareLink($user, $params);
});

$router->post('/api/cloudpad/{id}/shares/user', function (array $params) use ($auth, $cloudpadApi): void {
    $user = $auth->requireAuth();
    $cloudpadApi->shareWithUser($user, $params);
});

$router->post('/api/cloudpad/{id}/shares/user/{shareId}/remove', function (array $params) use ($auth, $cloudpadApi): void {
    $user = $auth->requireAuth();
    $cloudpadApi->removeUserShare($user, $params);
});

$filesApi = new FilesHandler($db);

$router->get('/api/files', function () use ($auth, $filesApi): void {
    $user = $auth->requireAuth();
    $filesApi->list($user);
});

$router->get('/api/files/shared-with-me', function () use ($auth, $filesApi): void {
    $user = $auth->requireAuth();
    $filesApi->listSharedWithMe($user);
});

$router->post('/api/files/upload', function () use ($auth, $filesApi): void {
    $user = $auth->requireAuth();
    $filesApi->upload($user);
});

$router->get('/api/files/{id}/download', function (array $params) use ($auth, $filesApi): void {
    $user = $auth->requireAuth();
    $filesApi->download($user, $params);
});

$router->post('/api/files/{id}/delete', function (array $params) use ($auth, $filesApi): void {
    $user = $auth->requireAuth();
    $filesApi->delete($user, $params);
});

$router->get('/api/files/{id}/shares', function (array $params) use ($auth, $filesApi): void {
    $user = $auth->requireAuth();
    $filesApi->listShares($user, $params);
});

$router->post('/api/files/{id}/shares/link', function (array $params) use ($auth, $filesApi): void {
    $user = $auth->requireAuth();
    $filesApi->createShareLink($user, $params);
});

$router->post('/api/files/{id}/shares/link/{linkId}/revoke', function (array $params) use ($auth, $filesApi): void {
    $user = $auth->requireAuth();
    $filesApi->revokeShareLink($user, $params);
});

$router->post('/api/files/{id}/shares/user', function (array $params) use ($auth, $filesApi): void {
    $user = $auth->requireAuth();
    $filesApi->shareWithUser($user, $params);
});

$router->post('/api/files/{id}/shares/user/{shareId}/remove', function (array $params) use ($auth, $filesApi): void {
    $user = $auth->requireAuth();
    $filesApi->removeUserShare($user, $params);
});

$storageApi = new StorageHandler($db);

$router->get('/api/storage/status', function () use ($auth, $storageApi): void {
    $user = $auth->requireAuth();
    $storageApi->connectionStatus($user);
});

$router->get('/api/storage/browse', function () use ($auth, $storageApi): void {
    $user = $auth->requireAuth();
    $storageApi->browse($user);
});

$router->post('/api/storage/upload', function () use ($auth, $storageApi): void {
    $user = $auth->requireAuth();
    $storageApi->upload($user);
});

$router->post('/api/storage/folder', function () use ($auth, $storageApi): void {
    $user = $auth->requireAuth();
    $storageApi->createFolder($user);
});

$router->get('/api/storage/shared-with-me', function () use ($auth, $storageApi): void {
    $user = $auth->requireAuth();
    $storageApi->listSharedWithMe($user);
});

$router->post('/api/storage/connect/s3', function () use ($auth, $storageApi): void {
    $user = $auth->requireAuth();
    $storageApi->connectS3($user);
});

$router->post('/api/storage/dropbox-app', function () use ($auth, $storageApi): void {
    $user = $auth->requireAuth();
    $storageApi->saveDropboxApp($user);
});

$router->post('/api/storage/dropbox-app/test', function () use ($auth, $storageApi): void {
    $user = $auth->requireAuth();
    $storageApi->testDropboxApp($user);
});

$router->post('/api/storage/dropbox-app/clear', function () use ($auth, $storageApi): void {
    $user = $auth->requireAuth();
    $storageApi->clearDropboxApp($user);
});

$router->post('/api/storage/disconnect', function () use ($auth, $storageApi): void {
    $user = $auth->requireAuth();
    $storageApi->disconnect($user);
});

$router->get('/api/storage/disconnect/stats', function () use ($auth, $storageApi): void {
    $user = $auth->requireAuth();
    $storageApi->disconnectStats($user);
});

$router->post('/api/storage/migrate-local', function () use ($auth, $storageApi): void {
    $user = $auth->requireAuth();
    $storageApi->migrateLocal($user);
});

$router->post('/api/storage/dismiss-migration', function () use ($auth, $storageApi): void {
    $user = $auth->requireAuth();
    $storageApi->dismissMigration($user);
});

$router->get('/api/storage/connect/dropbox', function () use ($auth, $storageApi): void {
    $user = $auth->requireAuth();
    $storageApi->startOAuthRedirect($user, 'dropbox');
});

$router->get('/api/storage/oauth/callback/dropbox', function () use ($auth, $storageApi): void {
    $user = $auth->requireAuth();
    $storageApi->oauthCallback($user, 'dropbox');
});

$router->get('/api/storage/{id}/download', function (array $params) use ($auth, $storageApi): void {
    $user = $auth->requireAuth();
    $storageApi->download($user, $params);
});

$router->post('/api/storage/{id}/delete', function (array $params) use ($auth, $storageApi): void {
    $user = $auth->requireAuth();
    $storageApi->deleteNode($user, $params);
});

$router->get('/api/storage/{id}/shares', function (array $params) use ($auth, $storageApi): void {
    $user = $auth->requireAuth();
    $storageApi->listShares($user, $params);
});

$router->post('/api/storage/{id}/shares/link', function (array $params) use ($auth, $storageApi): void {
    $user = $auth->requireAuth();
    $storageApi->createShareLink($user, $params);
});

$router->post('/api/storage/{id}/shares/link/{linkId}/revoke', function (array $params) use ($auth, $storageApi): void {
    $user = $auth->requireAuth();
    $storageApi->revokeShareLink($user, $params);
});

$router->post('/api/storage/{id}/shares/user', function (array $params) use ($auth, $storageApi): void {
    $user = $auth->requireAuth();
    $storageApi->shareWithUser($user, $params);
});

$router->post('/api/storage/{id}/shares/user/{shareId}/remove', function (array $params) use ($auth, $storageApi): void {
    $user = $auth->requireAuth();
    $storageApi->removeUserShare($user, $params);
});

$clockAlarmApi = new ClockAlarmHandler($db);

$router->get('/api/clock/alarm-sounds', function () use ($auth, $clockAlarmApi): void {
    $user = $auth->requireAuth();
    $clockAlarmApi->list($user);
});

$router->get('/api/clock/alarm-sound/mine', function () use ($auth, $clockAlarmApi): void {
    $user = $auth->requireAuth();
    $clockAlarmApi->stream($user, 'mine');
});

$router->get('/api/clock/alarm-sound/{id}', function (array $params) use ($auth, $clockAlarmApi): void {
    $user = $auth->requireAuth();
    $clockAlarmApi->stream($user, $params['id'] ?? '');
});

$router->get('/api/clock/alarm-sound', function () use ($auth, $clockAlarmApi): void {
    $user = $auth->requireAuth();
    $clockAlarmApi->stream($user, 'mine');
});

$router->post('/api/clock/alarm-sound', function () use ($auth, $clockAlarmApi): void {
    $user = $auth->requireAuth();
    $clockAlarmApi->upload($user);
});

$router->post('/api/clock/alarm-sound/delete', function () use ($auth, $clockAlarmApi): void {
    $user = $auth->requireAuth();
    $clockAlarmApi->delete($user, $auth->isAdmin($user));
});

// -------------------------------------------------------
// L1: /api/v1 (metrics, datapoints, habits, widgets, layout, realtime)
// -------------------------------------------------------
$lifedash = \Dashboard\Tracking\Services::fromDatabase($db);

// An automation's own web address. The long random part is the key, and only its hash is stored.
// Opening it runs nothing, since a link preview or a prefetch opens it too. The page has a button.
$router->get('/hooks/{token}', function (): void {
    header('Cache-Control: no-store');
    header('Referrer-Policy: no-referrer');
    $ran = null;
    require VIEWS_DIR . '/hook.php';
});
$router->post('/hooks/{token}', function (array $params) use ($db): void {
    $raw = file_get_contents('php://input', false, null, 0, 20_000);
    $data = json_decode((string) $raw, true);
    $button = isset($_POST['_button']);
    $known = \Dashboard\Automation\AutomationRunner::fromDatabase($db)->hook((string) $params['token'], is_array($data) ? $data : array_diff_key($_POST, ['_button' => 1]));
    if ($button) {
        http_response_code($known ? 202 : 404);
        header('Cache-Control: no-store');
        header('Referrer-Policy: no-referrer');
        $ran = $known;
        require VIEWS_DIR . '/hook.php';

        return;
    }
    // It says the same for one that is turned off, so a guess learns nothing.
    jsonResponse($known ? ['ok' => true] : ['error' => 'Not found.'], $known ? 202 : 404);
});

$router->get('/api/v1/strava/webhook', function () use ($db): void {
    $settings = new \Dashboard\Health\StravaSettings($db);
    $connection = $settings->connection();
    $expected = is_array($connection) ? (string) ($connection['verify_token'] ?? '') : '';
    $challenge = \Dashboard\Health\StravaWebhook::challenge((string) ($_SERVER['QUERY_STRING'] ?? ''), $expected);
    if ($challenge === null) {
        jsonResponse(['error' => 'Verify token did not match.'], 403);
    }
    jsonResponse(['hub.challenge' => $challenge]);
});

$router->post('/api/v1/strava/webhook', function () use ($db): void {
    $raw = file_get_contents('php://input');
    $event = is_string($raw) && $raw !== '' ? json_decode($raw, true) : [];
    if (!is_array($event)) {
        jsonResponse(['ok' => true]);
    }
    try {
        $result = (new \Dashboard\Health\StravaService($db, \Dashboard\Support\Clock::fromConfig()))->applyEvent($event);
        jsonResponse(['ok' => true] + $result);
    } catch (\Dashboard\Health\StravaException $e) {
        jsonResponse(['ok' => false, 'error' => $e->getMessage()]);
    } catch (\Dashboard\Support\ValidationException $e) {
        jsonResponse(['ok' => false, 'error' => $e->getMessage()]);
    }
});

(new \Dashboard\Api\V1\ApiV1($auth, $lifedash))->register($router);

$router->get('/settings/trackers', function () use ($auth, $lifedash): void {
    $user = $auth->requireAuth();
    $lifedash->metrics->ensureMood((int) $user['id']);
    require VIEWS_DIR . '/settings/trackers.php';
});

$router->get('/brain', function () use ($auth): void {
    $user = $auth->requireAuth();
    require VIEWS_DIR . '/brain.php';
});

$router->get('/brain/graph', function () use ($auth): void {
    $user = $auth->requireAuth();
    require VIEWS_DIR . '/brain-graph.php';
});

$router->post('/settings/agents/plain-http', function () use ($auth, $db): void {
    if (\Dashboard\Mcp\PlainHttp::changeBlocked($_SERVER, \Dashboard\Api\AgentAccess::currentUser() !== null)) {
        jsonResponse(['error' => \Dashboard\Mcp\PlainHttp::CHANGE_DENIED], 403);
    }
    $user = $auth->requireAuth();
    validateCsrf();
    $allowed = (string) ($_POST['allow_plain_http'] ?? '') === '1';
    (new \Dashboard\Mcp\PlainHttpSettings($db))->save($allowed, (int) $user['id']);
    redirect('/settings/agents');
});

$router->post('/settings/agents/opencode', function () use ($auth, $db): void {
    validateCsrf();
    $user = $auth->requireAdmin();
    $userId = (int) $user['id'];
    try {
        (new \Dashboard\Agents\OpenCodeSettings($db))->save($_POST, $userId);
        (new \Dashboard\Audit\AuditLog($db))->record($userId, 'user', null, 'POST', '/settings/agents/opencode', [
            'entity' => 'opencode',
        ]);
        \Dashboard\Support\SettingsFlash::ok('OpenCode saved. The web UI is on the LAN at port 4096, with basic auth.');
    } catch (\Dashboard\Support\ValidationException $e) {
        \Dashboard\Support\SettingsFlash::error($e->getMessage());
    }
    redirect('/settings/agents#opencode');
});

$router->post('/settings/agents/filesystem', function () use ($auth, $db): void {
    validateCsrf();
    $user = $auth->requireAdmin();
    $userId = (int) $user['id'];
    try {
        (new \Dashboard\Mcp\FilesystemSettings($db))->save($_POST, $userId);
        (new \Dashboard\Audit\AuditLog($db))->record($userId, 'user', null, 'POST', '/settings/agents/filesystem', [
            'entity' => 'fs',
        ]);
        \Dashboard\Support\SettingsFlash::ok('MCP filesystem allowlist saved.');
    } catch (\Dashboard\Support\ValidationException $e) {
        $_SESSION['old_filesystem_roots'] = \Dashboard\Mcp\FilesystemSettings::submittedRoots($_POST['roots'] ?? null);
        (new \Dashboard\Audit\AuditLog($db))->record($userId, 'user', null, 'POST', '/settings/agents/filesystem', [
            'entity' => 'fs',
            'error'  => $e->getMessage(),
        ]);
        \Dashboard\Support\SettingsFlash::error($e->getMessage());
    }
    redirect('/settings/agents#filesystem');
});

$router->get('/api/v1/settings/filesystem/browse', function () use ($auth): void {
    $user = $auth->requireApiUser();
    if (!$auth->isAdmin($user)) {
        jsonResponse(['error' => 'Admin only.'], 403);
    }
    header('Cache-Control: no-store');
    $path = $_GET['path'] ?? '';
    if (!is_string($path)) {
        jsonResponse(['error' => 'Path must be a string.'], 422);
    }
    try {
        jsonResponse(\Dashboard\Mcp\FilesystemSettings::browse($path));
    } catch (\Dashboard\Support\ValidationException $e) {
        jsonResponse(['error' => $e->getMessage(), 'fields' => $e->fields()], 422);
    }
});

$router->post('/settings/agents/github', function () use ($auth, $db): void {
    validateCsrf();
    $user = $auth->requireAdmin();
    $userId = (int) $user['id'];
    try {
        $owners = preg_split('/[\s,]+/', trim((string) ($_POST['owners'] ?? ''))) ?: [];
        (new \Dashboard\Repos\GitHubSettings($db))->save([
            'token' => (string) ($_POST['token'] ?? ''),
            'clear_token' => (string) ($_POST['clear_token'] ?? '') === '1',
            'owners' => $owners,
            'root' => (string) ($_POST['root'] ?? ''),
        ], $userId);
        (new \Dashboard\Audit\AuditLog($db))->record($userId, 'user', null, 'POST', '/settings/agents/github', [
            'entity' => 'repos',
            'action' => 'settings',
        ]);
        \Dashboard\Support\SettingsFlash::ok('GitHub repository settings saved.');
    } catch (\Dashboard\Support\ValidationException $e) {
        \Dashboard\Support\SettingsFlash::error($e->getMessage());
    }
    redirect('/settings/agents#github-repos');
});

$router->get('/settings/agents', function () use ($auth, $db): void {
    $user = $auth->requireAuth();
    $oauthClients = (new \Dashboard\Auth\OAuthService(new \Dashboard\Auth\PgOAuthStore($db)))->listClients((int) $user['id']);
    $plainHttp = (new \Dashboard\Mcp\PlainHttpSettings($db))->state();
    $opencode = (new \Dashboard\Agents\OpenCodeSettings($db))->view();
    $filesystem = (new \Dashboard\Mcp\FilesystemSettings($db))->view();
    $github = (new \Dashboard\Repos\GitHubSettings($db))->view();
    require VIEWS_DIR . '/settings/agents.php';
});

// One server-wide key. The page shows the mask, not the secret.
$router->get('/settings/grok', function () use ($auth, $db): void {
    $user = $auth->requireAdmin();
    $grok = (new \Dashboard\Settings\GrokConnection($db))->view();
    require VIEWS_DIR . '/settings/grok.php';
});

$router->get('/settings/assist', function () use ($auth, $db): void {
    $user = $auth->requireAdmin();
    $assist = (new \Dashboard\Assist\AssistSettings($db))->get()->view();
    $grok = (new \Dashboard\Settings\GrokConnection($db))->view();
    try {
        $assistTurns = (new \Dashboard\Assist\PgTurnStore($db))->recent((int) $user['id'], 8);
    } catch (\PDOException) {
        $assistTurns = [];
    }
    require VIEWS_DIR . '/settings/assist.php';
});

$router->post('/settings/assist', function () use ($auth, $db): void {
    validateCsrf();
    $user = $auth->requireAdmin();
    try {
        (new \Dashboard\Assist\AssistSettings($db))->save($_POST, (int) $user['id']);
        \Dashboard\Support\SettingsFlash::ok('Assist settings saved.');
    } catch (\Dashboard\Support\ValidationException $e) {
        \Dashboard\Support\SettingsFlash::error($e->getMessage());
    } catch (\InvalidArgumentException $e) {
        \Dashboard\Support\SettingsFlash::error($e->getMessage());
    }
    redirect('/settings/assist');
});

$router->post('/settings/grok', function () use ($auth, $db): void {
    validateCsrf();
    $user = $auth->requireAdmin();
    try {
        (new \Dashboard\Settings\GrokConnection($db))->save([
            'api_url'    => (string) ($_POST['api_url'] ?? ''),
            'api_secret' => (string) ($_POST['api_secret'] ?? ''),
        ], (int) $user['id']);
        \Dashboard\Support\SettingsFlash::ok('Grok connection saved.');
    } catch (\InvalidArgumentException $e) {
        \Dashboard\Support\SettingsFlash::error($e->getMessage());
    }
    redirect('/settings/grok');
});

$router->get('/settings/pantry', function () use ($auth): void {
    $user = $auth->requireAuth();
    require VIEWS_DIR . '/settings/pantry.php';
});

$router->get('/settings/audit', function () use ($auth): void {
    $user = $auth->requireAuth();
    require VIEWS_DIR . '/settings/audit.php';
});

$router->get('/settings/stock-sheet', function () use ($auth, $lifedash): void {
    $user = $auth->requireAuth();
    $sheetPage = $lifedash->sheets->page((int) $user['id']);
    $sheetSettings = $sheetPage['settings'];
    $sheetSync = $sheetPage['sync'];
    require VIEWS_DIR . '/settings/stock-sheet.php';
});

$router->post('/settings/stock-sheet', function () use ($auth, $db, $lifedash): void {
    validateCsrf();
    $user = $auth->requireAuth();
    $userId = (int) $user['id'];
    try {
        $lifedash->sheets->saveSettings($userId, [
            'spreadsheet_id'       => (string) ($_POST['spreadsheet_id'] ?? ''),
            'service_account_json' => (string) ($_POST['service_account_json'] ?? ''),
        ]);
        (new \Dashboard\Audit\AuditLog($db))->record($userId, 'user', null, 'POST', '/settings/stock-sheet', [
            'entity' => 'stock_sheet',
        ]);
        \Dashboard\Support\SettingsFlash::ok('Stocks sheet saved.');
    } catch (\Dashboard\Support\ValidationException $e) {
        \Dashboard\Support\SettingsFlash::error($e->getMessage());
    }
    redirect('/settings/stock-sheet');
});

$router->post('/settings/stock-sheet/refresh', function () use ($auth, $db, $lifedash): void {
    validateCsrf();
    $user = $auth->requireAuth();
    $userId = (int) $user['id'];
    $result = $lifedash->sheets->refresh($userId);
    (new \Dashboard\Audit\AuditLog($db))->record($userId, 'user', null, 'POST', '/settings/stock-sheet/refresh', [
        'entity' => 'stock_sheet',
    ]);
    if (empty($result['configured'])) {
        \Dashboard\Support\SettingsFlash::error('Save a service account key first.');
    } elseif (!empty($result['ok'])) {
        \Dashboard\Support\SettingsFlash::ok('Sheet pulled.');
    } else {
        \Dashboard\Support\SettingsFlash::error((string) ($result['sync']['sync_error'] ?? 'The sheet was not pulled.'));
    }
    redirect('/settings/stock-sheet');
});

$router->get('/settings/wake-hub', function () use ($auth, $db): void {
    $user = $auth->requireAuth();
    $wakeSettings = (new \Dashboard\WakeHub\WakeHubSettings($db))->view((int) $user['id']);
    require VIEWS_DIR . '/settings/wake-hub.php';
});

$router->post('/settings/wake-hub', function () use ($auth, $db): void {
    validateCsrf();
    $user = $auth->requireAuth();
    $userId = (int) $user['id'];
    try {
        (new \Dashboard\WakeHub\WakeHubSettings($db))->save($userId, [
            'base_url' => (string) ($_POST['base_url'] ?? ''),
            'token'    => (string) ($_POST['token'] ?? ''),
            'retry_attempts' => $_POST['retry_attempts'] ?? null,
            'retry_backoff_ms' => $_POST['retry_backoff_ms'] ?? null,
            'retry_budget_s' => $_POST['retry_budget_s'] ?? null,
        ]);
        (new \Dashboard\Audit\AuditLog($db))->record($userId, 'user', null, 'POST', '/settings/wake-hub', [
            'entity' => 'wake_hub',
        ]);
        \Dashboard\Support\SettingsFlash::ok('Wake Hub saved.');
    } catch (\Dashboard\Support\ValidationException $e) {
        \Dashboard\Support\SettingsFlash::error($e->getMessage());
    }
    redirect('/settings/wake-hub');
});

$router->post('/settings/wake-hub/test', function () use ($auth, $db): void {
    validateCsrf();
    $user = $auth->requireAuth();
    $userId = (int) $user['id'];
    try {
        $result = \Dashboard\WakeHub\WakeHubService::fromDatabase($db)->test($userId);
        \Dashboard\Support\SettingsFlash::ok('Connected. ' . (int) $result['devices'] . ' devices.');
    } catch (\Dashboard\WakeHub\WakeHubException $e) {
        \Dashboard\Support\SettingsFlash::error($e->getMessage());
    } catch (\Dashboard\Support\ValidationException $e) {
        \Dashboard\Support\SettingsFlash::error($e->getMessage());
    }
    redirect('/settings/wake-hub');
});

$router->get('/settings/homelab', function () use ($auth, $db): void {
    $user = $auth->requireAuth();
    $homelabSettings = (new \Dashboard\Homelab\Settings($db))->view((int) $user['id']);
    require VIEWS_DIR . '/settings/homelab.php';
});

$router->post('/settings/homelab/{service}', function (array $p) use ($auth, $db): void {
    validateCsrf();
    $user = $auth->requireAuth();
    $userId = (int) $user['id'];
    $service = (string) ($p['service'] ?? '');
    try {
        \Dashboard\Homelab\Catalog::get($service);
        (new \Dashboard\Homelab\Settings($db))->save($userId, $service, [
            'enabled' => $_POST['enabled'] ?? '0',
            'base_url' => (string) ($_POST['base_url'] ?? ''),
            'api_key' => (string) ($_POST['api_key'] ?? ''),
            'username' => (string) ($_POST['username'] ?? ''),
            'password' => (string) ($_POST['password'] ?? ''),
            'auth' => (string) ($_POST['auth'] ?? ''),
            'token' => (string) ($_POST['token'] ?? ''),
            'user' => (string) ($_POST['user'] ?? ''),
        ]);
        (new \Dashboard\Audit\AuditLog($db))->record($userId, 'user', null, 'POST', '/settings/homelab/' . $service, [
            'entity' => $service,
            'action' => 'settings',
        ]);
        \Dashboard\Support\SettingsFlash::ok(\Dashboard\Homelab\Catalog::label($service) . ' saved.');
    } catch (\Dashboard\Support\ValidationException $e) {
        \Dashboard\Support\SettingsFlash::error($e->getMessage());
    }
    redirect('/settings/homelab');
});

$router->post('/settings/homelab/{service}/test', function (array $p) use ($auth, $db): void {
    validateCsrf();
    $user = $auth->requireAuth();
    $userId = (int) $user['id'];
    $service = (string) ($p['service'] ?? '');
    try {
        $result = \Dashboard\Homelab\HomelabService::fromDatabase($db)->test($userId, $service);
        $version = trim((string) ($result['version'] ?? ''));
        $reachable = $result['label'] . ' is reachable' . ($version !== '' ? ' (' . $version . ').' : '.');
        if (empty($result['enabled'])) {
            $reachable .= ' It is turned off until you enable it.';
        }
        \Dashboard\Support\SettingsFlash::ok($reachable);
    } catch (\Dashboard\Homelab\HomelabException $e) {
        \Dashboard\Support\SettingsFlash::error($e->getMessage());
    } catch (\Dashboard\Support\ValidationException $e) {
        \Dashboard\Support\SettingsFlash::error($e->getMessage());
    }
    redirect('/settings/homelab');
});

$router->get('/settings/health', function () use ($auth, $db): void {
    $user = $auth->requireAdmin();
    $userId = (int) $user['id'];
    $wearables = (new \Dashboard\Health\HealthSettings($db))->view();
    $bridge = (new \Dashboard\Health\BridgeToken($db))->view($userId);
    $strava = (new \Dashboard\Health\StravaSettings($db))->view();
    $callbackBase = \Dashboard\Health\StravaService::callbackBase();
    $bridgePlain = $_SESSION['health_bridge_token'] ?? null;
    unset($_SESSION['health_bridge_token']);
    $display = (new \Dashboard\Health\HealthBoard($db, \Dashboard\Support\Clock::fromConfig()))->display($userId);
    $sourceApps = \Dashboard\Health\HealthSources::seen($db, $userId);
    require VIEWS_DIR . '/settings/health.php';
});

$router->post('/settings/health', function () use ($auth, $db): void {
    validateCsrf();
    $user = $auth->requireAdmin();
    $userId = (int) $user['id'];
    $action = (string) ($_POST['action'] ?? 'wearables');
    try {
        if ($action === 'display') {
            (new \Dashboard\Health\HealthDisplay($db))->save($userId, [
                'units' => (string) ($_POST['units'] ?? 'imperial'),
                'ranges_source' => (string) ($_POST['ranges_source'] ?? 'cited'),
                'goal_steps' => (int) ($_POST['goal_steps'] ?? 10000),
                'goal_sleep_hours' => (float) ($_POST['goal_sleep_hours'] ?? 7),
                'water_unit' => (string) ($_POST['water_unit'] ?? 'oz'),
                'goal_water' => (float) ($_POST['goal_water'] ?? 0),
                'goal_water_unit' => (string) ($_POST['goal_water_unit'] ?? 'oz'),
                'show_stale' => isset($_POST['show_stale']),
            ] + array_intersect_key($_POST, array_flip(array_merge(
                ['ag1', 'ag1_unit', 'coffee', 'coffee_unit'],
                array_map(static fn (string $metric): string => 'preferred_' . $metric, \Dashboard\Health\HealthDisplay::PREFERRED)
            ))));
            \Dashboard\Support\SettingsFlash::ok('Health display settings saved.');
        } elseif ($action === 'wearables') {
            (new \Dashboard\Health\HealthSettings($db))->save([
                'api_url'    => (string) ($_POST['api_url'] ?? ''),
                'user_id'    => (string) ($_POST['user_id'] ?? ''),
                'api_secret' => (string) ($_POST['api_secret'] ?? ''),
            ], $userId);
            \Dashboard\Support\SettingsFlash::ok('Open Wearables connection saved.');
        } elseif ($action === 'bridge_mint') {
            $created = (new \Dashboard\Health\BridgeToken($db))->mint($userId);
            $_SESSION['health_bridge_token'] = (string) $created['token'];
            \Dashboard\Support\SettingsFlash::ok('Bridge token created. Copy it into the phone app. It is not shown again.');
        } elseif ($action === 'bridge_revoke') {
            (new \Dashboard\Health\BridgeToken($db))->revoke($userId);
            \Dashboard\Support\SettingsFlash::ok('Bridge token revoked.');
        } elseif ($action === 'strava_app') {
            (new \Dashboard\Health\StravaSettings($db))->saveApp($_POST, $userId);
            \Dashboard\Support\SettingsFlash::ok('Strava app settings saved.');
        } elseif ($action === 'strava_disconnect') {
            $confirm = (string) ($_POST['confirm'] ?? '') === '1';
            (new \Dashboard\Health\StravaService($db, \Dashboard\Support\Clock::fromConfig()))->disconnect($userId, $confirm);
            \Dashboard\Support\SettingsFlash::ok('Strava disconnected.');
        } elseif ($action === 'strava_sync') {
            $result = (new \Dashboard\Health\StravaService($db, \Dashboard\Support\Clock::fromConfig()))->sync($userId);
            if (empty($result['connected'])) {
                \Dashboard\Support\SettingsFlash::error('Strava is not connected.');
            } else {
                $synced = 'Strava sync stored ' . (int) ($result['activities'] ?? 0) . ' activities.';
                if (!empty($result['error'])) {
                    \Dashboard\Support\SettingsFlash::error($synced . ' ' . $result['error']);
                } else {
                    \Dashboard\Support\SettingsFlash::ok($synced);
                }
            }
        } elseif ($action === 'strava_webhook_create') {
            $base = \Dashboard\Health\StravaService::callbackBase();
            $created = (new \Dashboard\Health\StravaService($db, \Dashboard\Support\Clock::fromConfig()))
                ->createSubscription($userId, $base . '/api/v1/strava/webhook');
            \Dashboard\Support\SettingsFlash::ok('Strava webhook ' . $created['subscription_id'] . ' created.');
        } elseif ($action === 'strava_webhook_view') {
            $view = (new \Dashboard\Health\StravaService($db, \Dashboard\Support\Clock::fromConfig()))->subscription($userId);
            \Dashboard\Support\SettingsFlash::ok($view['subscription_id'] === null
                ? 'Strava has no webhook subscription.'
                : ('Strava webhook ' . $view['subscription_id'] . '.'));
        } elseif ($action === 'strava_webhook_delete') {
            $confirm = (string) ($_POST['confirm'] ?? '') === '1';
            (new \Dashboard\Health\StravaService($db, \Dashboard\Support\Clock::fromConfig()))->deleteSubscription($userId, $confirm);
            \Dashboard\Support\SettingsFlash::ok('Strava webhook deleted.');
        }
    } catch (\InvalidArgumentException $e) {
        \Dashboard\Support\SettingsFlash::error($e->getMessage());
    } catch (\Dashboard\Health\StravaException $e) {
        \Dashboard\Support\SettingsFlash::error($e->getMessage());
    } catch (\Dashboard\Support\ValidationException $e) {
        \Dashboard\Support\SettingsFlash::error($e->getMessage());
    }
    redirect('/settings/health');
});

$router->post('/settings/health/strava/connect', function () use ($auth, $db): void {
    validateCsrf();
    $user = $auth->requireAdmin();
    $base = \Dashboard\Health\StravaService::callbackBase();
    if ($base === '') {
        \Dashboard\Support\SettingsFlash::error('Open this page on the dashboard host before connecting Strava.');
        redirect('/settings/health');
    }
    try {
        $state = bin2hex(random_bytes(16));
        $_SESSION['strava_oauth_state'] = $state;
        $url = (new \Dashboard\Health\StravaService($db, \Dashboard\Support\Clock::fromConfig()))
            ->authorizeUrl($base . '/strava/callback', $state);
    } catch (\Dashboard\Support\ValidationException $e) {
        \Dashboard\Support\SettingsFlash::error($e->getMessage());
        redirect('/settings/health');
    }
    redirect($url);
});

$router->get('/strava/callback', function () use ($auth, $db): void {
    $user = $auth->requireAdmin();
    $expected = (string) ($_SESSION['strava_oauth_state'] ?? '');
    unset($_SESSION['strava_oauth_state']);
    $state = (string) ($_GET['state'] ?? '');
    if ($expected === '' || !hash_equals($expected, $state)) {
        \Dashboard\Support\SettingsFlash::error('Strava returned a state that did not match. Try Connect again.');
        redirect('/settings/health');
    }
    if (isset($_GET['error'])) {
        \Dashboard\Support\SettingsFlash::error('Strava did not authorize the connection.');
        redirect('/settings/health');
    }
    $code = (string) ($_GET['code'] ?? '');
    if ($code === '') {
        \Dashboard\Support\SettingsFlash::error('Strava did not return a code.');
        redirect('/settings/health');
    }
    try {
        $result = (new \Dashboard\Health\StravaService($db, \Dashboard\Support\Clock::fromConfig()))->connect((int) $user['id'], $code);
        $connected = 'Strava connected. Stored ' . (int) ($result['activities'] ?? 0) . ' activities from the last 90 days.';
        if (!empty($result['error'])) {
            \Dashboard\Support\SettingsFlash::error($connected . ' ' . $result['error']);
        } else {
            \Dashboard\Support\SettingsFlash::ok($connected);
        }
    } catch (\Dashboard\Health\StravaException $e) {
        \Dashboard\Support\SettingsFlash::error($e->getMessage());
    } catch (\Dashboard\Support\ValidationException $e) {
        \Dashboard\Support\SettingsFlash::error($e->getMessage());
    }
    redirect('/settings/health');
});

$router->get('/settings/home', function () use ($auth, $db): void {
    $user = $auth->requireAdmin();
    $homeAssistant = (new \Dashboard\Home\HomeSettings($db))->view();
    require VIEWS_DIR . '/settings/home.php';
});

$router->post('/settings/home', function () use ($auth, $db): void {
    validateCsrf();
    $user = $auth->requireAdmin();
    try {
        (new \Dashboard\Home\HomeSettings($db))->save([
            'base_url'   => (string) ($_POST['base_url'] ?? ''),
            'api_secret' => (string) ($_POST['api_secret'] ?? ''),
            'timeout'    => (string) ($_POST['timeout'] ?? ''),
            'entities'   => (string) ($_POST['entities'] ?? ''),
        ], (int) $user['id']);
        \Dashboard\Support\SettingsFlash::ok('Home Assistant connection saved.');
    } catch (\Dashboard\Support\ValidationException $e) {
        \Dashboard\Support\SettingsFlash::error($e->getMessage());
    } catch (\InvalidArgumentException $e) {
        \Dashboard\Support\SettingsFlash::error($e->getMessage());
    }
    redirect('/settings/home');
});

$router->get('/settings/backups', function () use ($auth, $db): void {
    $user = $auth->requireAdmin();
    $backup = (new \Dashboard\Settings\BackupSettings($db))->view((int) $user['id']);
    $recoveryKey = '';
    require VIEWS_DIR . '/settings/backups.php';
});

$router->post('/settings/backups', function () use ($auth, $db): void {
    validateCsrf();
    $user = $auth->requireAdmin();
    $settings = new \Dashboard\Settings\BackupSettings($db);
    try {
        $settings->save(array_intersect_key($_POST, array_flip(['where', 'folder', 'keep_days', 's3_endpoint', 's3_bucket', 's3_key_id', 's3_secret'])), (int) $user['id']);
    } catch (\Dashboard\Support\ValidationException $e) {
        \Dashboard\Support\SettingsFlash::error(implode(' ', $e->fields()) ?: $e->getMessage());
        redirect('/settings/backups');
    }
    // A backup right away is also the test of what was saved.
    try {
        $settings->runNow();
        \Dashboard\Support\SettingsFlash::ok('Saved. A backup is starting, to try it out.');
    } catch (\Dashboard\Support\ValidationException $e) {
        \Dashboard\Support\SettingsFlash::error('Saved, but a backup could not be started. ' . $e->getMessage());
        redirect('/settings/backups');
    }
    redirect('/settings/backups?started=1');
});

$router->post('/settings/backups/run', function () use ($auth, $db): void {
    validateCsrf();
    $auth->requireAdmin();
    try {
        (new \Dashboard\Settings\BackupSettings($db))->runNow();
    } catch (\Dashboard\Support\ValidationException $e) {
        \Dashboard\Support\SettingsFlash::error($e->getMessage());
        redirect('/settings/backups');
    }
    redirect('/settings/backups?started=1');
});

$router->post('/settings/backups/key', function () use ($auth, $db): void {
    validateCsrf();
    $user = $auth->requireAdmin();
    // Only a person who is signed in sees this, never a key or an AI.
    if (\Dashboard\Api\AgentAccess::currentUser() !== null) {
        http_response_code(403);
        return;
    }
    $settings = new \Dashboard\Settings\BackupSettings($db);
    $backup = $settings->view((int) $user['id']);
    $recoveryKey = $settings->recoveryKey();
    header('Cache-Control: no-store');
    require VIEWS_DIR . '/settings/backups.php';
});

$router->get('/settings/life', function () use ($auth, $lifedash): void {
    $user = $auth->requireAuth();
    $lifedash->life->ensureDefaults((int) $user['id']);
    require VIEWS_DIR . '/settings/life.php';
});

$router->get('/money', function () use ($auth): void {
    $user = $auth->requireAuth();
    require VIEWS_DIR . '/money.php';
});

$router->get('/investing', function () use ($auth): void {
    $user = $auth->requireAuth();
    require VIEWS_DIR . '/investing.php';
});

$router->get('/settings/money', function () use ($auth): void {
    $auth->requireAuth();
    redirect('/money');
});

$router->get('/settings/investing', function () use ($auth): void {
    $auth->requireAuth();
    redirect('/investing');
});

$router->get('/settings/spotify', function () use ($auth, $db): void {
    $user = $auth->requireAuth();
    $spotify = \Dashboard\Spotify\SpotifyService::fromDatabase($db)->settings((int) $user['id']);
    $flash = $_SESSION['settings_flash'] ?? null;
    unset($_SESSION['settings_flash']);
    require VIEWS_DIR . '/settings/spotify.php';
});

$router->get('/settings/spotify/connect', function () use ($auth, $db): void {
    $user = $auth->requireAuth();
    try {
        $begun = \Dashboard\Spotify\SpotifyService::fromDatabase($db)->account()->beginConnect();
        redirect($begun['url']);
    } catch (\Throwable $e) {
        \Dashboard\Support\SettingsFlash::error($e->getMessage());
        redirect('/settings/spotify');
    }
});

$router->get('/settings/spotify/callback', function () use ($auth, $db): void {
    $user = $auth->requireAuth();
    $error = (string) ($_GET['error'] ?? '');
    if ($error !== '') {
        \Dashboard\Support\SettingsFlash::error('Spotify did not connect (' . preg_replace('/[^a-z_]/', '', $error) . ').');
        redirect('/settings/spotify');
    }
    try {
        $spotify = \Dashboard\Spotify\SpotifyService::fromDatabase($db);
        $spotify->account()->finishConnect(
            (int) $user['id'],
            (string) ($_GET['code'] ?? ''),
            (string) ($_GET['state'] ?? ''),
        );
        $spotify->sync()->pullDeferred((int) $user['id']);
        \Dashboard\Support\SettingsFlash::ok('Spotify connected.');
    } catch (\Throwable $e) {
        \Dashboard\Support\SettingsFlash::error($e->getMessage());
    }
    redirect('/settings/spotify');
});

$router->post('/settings/spotify/disconnect', function () use ($auth, $db): void {
    validateCsrf();
    $user = $auth->requireAuth();
    \Dashboard\Spotify\SpotifyService::fromDatabase($db)->account()->disconnect((int) $user['id']);
    \Dashboard\Support\SettingsFlash::ok('Spotify disconnected. Saved playlists and history stay on this server.');
    redirect('/settings/spotify');
});

$router->post('/settings/spotify/sync', function () use ($auth, $db): void {
    validateCsrf();
    $user = $auth->requireAuth();
    try {
        $result = \Dashboard\Spotify\SpotifyService::fromDatabase($db)->sync()->pull((int) $user['id']);
        \Dashboard\Support\SettingsFlash::ok(!empty($result['queued']) ? 'Spotify sync queued.' : 'Spotify sync finished.');
    } catch (\Throwable $e) {
        \Dashboard\Support\SettingsFlash::error($e->getMessage());
    }
    redirect('/settings/spotify');
});

$router->post('/settings/spotify/player', function () use ($auth, $db): void {
    validateCsrf();
    $user = $auth->requireAuth();
    $on = ($_POST['enabled'] ?? '') === '1';
    \Dashboard\Spotify\SpotifyService::fromDatabase($db)->setPlayerEnabled((int) $user['id'], $on);
    \Dashboard\Support\SettingsFlash::ok($on ? 'Spotify player on.' : 'Spotify player off.');
    redirect('/settings/spotify');
});

$router->post('/settings/spotify/likes', function () use ($auth, $db): void {
    validateCsrf();
    $user = $auth->requireAuth();
    $on = ($_POST['enabled'] ?? '') === '1';
    \Dashboard\Spotify\SpotifyService::fromDatabase($db)->setLikeOnThumbsUp((int) $user['id'], $on);
    \Dashboard\Support\SettingsFlash::ok($on
        ? 'Thumbs up will also save to Liked Songs.'
        : 'Thumbs up records the rating here.');
    redirect('/settings/spotify');
});

$router->get('/settings/reddit', function () use ($auth, $lifedash): void {
    $user = $auth->requireAuth();
    $subs = $lifedash->reddit->list((int) $user['id']);
    $flash = $_SESSION['settings_flash'] ?? null;
    unset($_SESSION['settings_flash']);
    require VIEWS_DIR . '/settings/reddit.php';
});

$router->post('/settings/reddit/add', function () use ($auth, $lifedash): void {
    validateCsrf();
    $user = $auth->requireAuth();
    try {
        $lifedash->reddit->add(
            (int) $user['id'],
            (string) ($_POST['name'] ?? ''),
            (string) ($_POST['sort'] ?? 'hot'),
            (string) ($_POST['include'] ?? ''),
            (string) ($_POST['exclude'] ?? ''),
        );
        \Dashboard\Support\SettingsFlash::ok('Subreddit saved. Fetch now, or wait for the half-hour job.');
    } catch (\Throwable $e) {
        \Dashboard\Support\SettingsFlash::error($e->getMessage());
    }
    redirect('/settings/reddit');
});

$router->post('/settings/reddit/update', function () use ($auth, $lifedash): void {
    validateCsrf();
    $user = $auth->requireAuth();
    try {
        $lifedash->reddit->add(
            (int) $user['id'],
            (string) ($_POST['name'] ?? ''),
            (string) ($_POST['sort'] ?? 'hot'),
            (string) ($_POST['include'] ?? ''),
            (string) ($_POST['exclude'] ?? ''),
        );
        \Dashboard\Support\SettingsFlash::ok('Saved.');
    } catch (\Throwable $e) {
        \Dashboard\Support\SettingsFlash::error($e->getMessage());
    }
    redirect('/settings/reddit');
});

$router->post('/settings/reddit/remove', function () use ($auth, $lifedash): void {
    validateCsrf();
    $user = $auth->requireAuth();
    try {
        $lifedash->reddit->remove((int) $user['id'], (string) ($_POST['name'] ?? ''));
        \Dashboard\Support\SettingsFlash::ok('Removed.');
    } catch (\Throwable $e) {
        \Dashboard\Support\SettingsFlash::error($e->getMessage());
    }
    redirect('/settings/reddit');
});

$router->post('/settings/reddit/refresh', function () use ($auth, $lifedash): void {
    validateCsrf();
    $user = $auth->requireAuth();
    $errors = $lifedash->reddit->refresh((int) $user['id']);
    if ($errors === []) {
        \Dashboard\Support\SettingsFlash::ok('Fetched.');
    } else {
        \Dashboard\Support\SettingsFlash::error('Fetched with errors: ' . implode('; ', $errors));
    }
    redirect('/settings/reddit');
});

$router->get('/reddit', function () use ($auth, $lifedash): void {
    $user = $auth->requireAuth();
    $subs = $lifedash->reddit->list((int) $user['id']);
    $posts = $lifedash->reddit->posts((int) $user['id'], ['limit' => 60]);
    require VIEWS_DIR . '/reddit.php';
});

// -------------------------------------------------------
// Dispatch
// -------------------------------------------------------

\Dashboard\Api\AgentAccess::prepare($db);
$router->dispatch();
