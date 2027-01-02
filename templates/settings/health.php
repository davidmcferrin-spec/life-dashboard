<?php

use Dashboard\Health\HealthSources;
use Dashboard\Health\WaterUnit;

/**
 * @var array<string, mixed> $user
 * @var array{api_url: string, user_id: string, secret_hint: string, configured: bool} $wearables
 */
$pageTitle = 'Health';
$active = 'health';
$flash = $_SESSION['settings_flash'] ?? null;
unset($_SESSION['settings_flash']);
$settingsFormId = 'health-connection-form';
$settingsSubmitLabel = 'Save';
require __DIR__ . '/_shell-top.php';
?>
            <?php $pageEyebrow = 'Connections'; $pageHeading = 'Health'; require __DIR__ . '/../partials/page-heading.php'; ?>
            <p class="platform-lead">Open Wearables stays available. The phone bridge posts Health Connect samples with a token from this page. Strava uses the client id and secret you paste here.</p>
            <?php $display = is_array($display ?? null) ? $display : \Dashboard\Health\HealthDisplay::defaults(); ?>
            <h2 class="settings-label">Display</h2>
            <p class="platform-lead">Units, cited ranges, goals, and stale readings for the Health page. Speed follows the unit choice: mph for imperial, km/h for metric.</p>
            <form method="post" action="/settings/health">
                <input type="hidden" name="_csrf" value="<?= e(csrfToken()) ?>">
                <input type="hidden" name="action" value="display">
                <div class="settings-field">
                    <label class="settings-label" for="health-units">Units</label>
                    <select class="input" id="health-units" name="units">
                        <option value="imperial"<?= ($display['units'] ?? '') === 'imperial' ? ' selected' : '' ?>>Imperial (lb, mi, mph)</option>
                        <option value="metric"<?= ($display['units'] ?? '') === 'metric' ? ' selected' : '' ?>>Metric (kg, km, km/h)</option>
                    </select>
                </div>
                <div class="settings-field">
                    <label class="settings-label" for="health-water-unit">Show water in</label>
                    <select class="input" id="health-water-unit" name="water_unit">
                        <?php foreach (WaterUnit::NAMES as $key => $name): ?>
                        <option value="<?= e($key) ?>"<?= $display['water_unit'] === $key ? ' selected' : '' ?>><?= e($name) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <p class="platform-lead">Used on Home, the Health page, widgets, and the phone app.</p>
                </div>
                <div class="settings-field">
                    <label class="settings-label" for="health-ranges">Ranges source</label>
                    <select class="input" id="health-ranges" name="ranges_source">
                        <option value="cited"<?= ($display['ranges_source'] ?? '') === 'cited' ? ' selected' : '' ?>>Cited clinical ranges</option>
                        <option value="trend"<?= ($display['ranges_source'] ?? '') === 'trend' ? ' selected' : '' ?>>Trend only</option>
                    </select>
                </div>
                <div class="settings-field">
                    <label class="settings-label" for="health-goal-steps">Step goal</label>
                    <input class="input" id="health-goal-steps" name="goal_steps" type="number" min="1000" max="50000" step="1" value="<?= e((string) ($display['goal_steps'] ?? 10000)) ?>">
                </div>
                <div class="settings-field">
                    <label class="settings-label" for="health-goal-sleep">Sleep goal, hours</label>
                    <input class="input" id="health-goal-sleep" name="goal_sleep_hours" type="number" min="4" max="12" step="0.5" value="<?= e((string) ($display['goal_sleep_hours'] ?? 7)) ?>">
                </div>
                <?php $waterUnit = (string) $display['water_unit']; ?>
                <div class="settings-field">
                    <label class="settings-label" for="health-goal-water">Water goal, <?= e(WaterUnit::label($waterUnit)) ?></label>
                    <input class="input" id="health-goal-water" name="goal_water" type="number" min="0" step="any" value="<?= e((string) WaterUnit::value((float) $display['goal_water_ml'], $waterUnit)) ?>">
                    <input type="hidden" name="goal_water_unit" value="<?= e($waterUnit) ?>">
                </div>
                <?php foreach (['ag1' => 'AG1 serving', 'coffee' => 'Coffee cup'] as $drink => $label): ?>
                <div class="settings-field">
                    <label class="settings-label" for="health-<?= $drink ?>"><?= $label ?>, <?= e(WaterUnit::label($waterUnit)) ?></label>
                    <input class="input" id="health-<?= $drink ?>" name="<?= $drink ?>" type="number" min="0" step="any" value="<?= e((string) WaterUnit::value((float) $display[$drink . '_ml'], $waterUnit)) ?>">
                    <input type="hidden" name="<?= $drink ?>_unit" value="<?= e($waterUnit) ?>">
                </div>
                <?php endforeach; ?>
                <p class="platform-lead">AG1 and the first <?= \Dashboard\Health\DrinkLog::COFFEES_THAT_COUNT ?> coffees of a day count as water. A change here is for drinks logged from now on.</p>
                <label class="platform-meta"><input type="checkbox" name="show_stale" value="1"<?= !empty($display['show_stale']) ? ' checked' : '' ?>> Show stale readings</label>
                <h2 class="settings-label">Preferred sources</h2>
                <p class="platform-lead">When two apps write the same metric on one day, the daily value uses the one you pick here. An app is listed once it has sent that reading.</p>
                <?php
                $preferred = is_array($display['preferred_sources'] ?? null) ? $display['preferred_sources'] : [];
                $preferredLabels = [
                    'body' => 'Weight', 'body_fat' => 'Body fat', 'lean_mass' => 'Lean mass', 'body_water' => 'Body water',
                    'glucose' => 'Glucose', 'oxygen_sat' => 'Blood oxygen', 'bp' => 'Blood pressure', 'sleep' => 'Sleep',
                    'steps' => 'Steps', 'hrv' => 'HRV', 'resting_hr' => 'Resting heart rate',
                ];
                foreach ($preferredLabels as $metric => $label):
                ?>
                <?php
                $chosen = (string) ($preferred[$metric] ?? '');
                $apps = array_column($sourceApps[$metric] ?? [], 'name', 'package');
                // A saved choice stays in the list after its app is gone.
                if ($chosen !== '' && !isset($apps[$chosen])) {
                    $apps[$chosen] = HealthSources::name(null, $chosen) ?? $chosen;
                }
                ?>
                <div class="settings-field">
                    <label class="settings-label" for="health-preferred-<?= e($metric) ?>"><?= e($label) ?></label>
                    <select class="input" id="health-preferred-<?= e($metric) ?>" name="preferred_<?= e($metric) ?>"<?= $apps === [] ? ' disabled' : '' ?>>
                        <option value=""><?= $apps === [] ? 'No app has sent this yet' : 'Any app' ?></option>
                        <?php foreach ($apps as $package => $name): ?>
                        <option value="<?= e((string) $package) ?>"<?= $chosen === $package ? ' selected' : '' ?>><?= e($name) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <?php endforeach; ?>
                <button class="btn-primary" type="submit">Save display</button>
            </form>
            <form id="health-connection-form" method="post" action="/settings/health" autocomplete="off">
                <input type="hidden" name="_csrf" value="<?= e(csrfToken()) ?>">
                <div class="settings-field">
                    <label class="settings-label" for="ow-url">Open Wearables URL</label>
                    <input class="input" id="ow-url" name="api_url" type="url" inputmode="url" autocomplete="off" spellcheck="false" placeholder="https://wearables.example" value="<?= e((string) ($wearables['api_url'] ?? '')) ?>">
                </div>
                <div class="settings-field">
                    <label class="settings-label" for="ow-user">User id</label>
                    <input class="input" id="ow-user" name="user_id" autocomplete="off" spellcheck="false" placeholder="UUID from Open Wearables" value="<?= e((string) ($wearables['user_id'] ?? '')) ?>">
                </div>
                <?php
                $secretId = 'ow-api-secret';
                $secretName = 'api_secret';
                $secretLabel = 'API key';
                $secretHint = (string) ($wearables['secret_hint'] ?? '');
                $secretValue = '';
                $secretPlaceholder = '';
                $secretAutocomplete = 'off';
                $secretHidden = false;
                require __DIR__ . '/../partials/secret-field.php';
                ?>
            </form>

            <h2 class="settings-label">Health bridge</h2>
            <p class="platform-lead">Create a token, copy it into the Android app with this dashboard's base URL, and grant Health Connect read access on the phone. The token is stored hashed and shown once. Plain read, write, and * do not include it.</p>
            <?php if (!empty($bridgePlain)): ?>
                <div class="settings-field">
                    <label class="settings-label" for="bridge-token">Bridge token</label>
                    <input class="input" id="bridge-token" readonly value="<?= e((string) $bridgePlain) ?>">
                </div>
            <?php endif; ?>
            <?php $bridgeToken = is_array($bridge['token'] ?? null) ? $bridge['token'] : null; ?>
            <?php $ingest = is_array($bridge['ingest'] ?? null) ? $bridge['ingest'] : []; ?>
            <p class="platform-meta"><?= $bridgeToken ? 'Active token ' . e((string) $bridgeToken['prefix']) . '…' : 'No bridge token.' ?></p>
            <p class="platform-meta">Last ingest <?= e((string) ($ingest['last_ok_at'] ?? 'never')) ?><?= !empty($ingest['last_error']) ? ' · ' . e((string) $ingest['last_error']) : '' ?></p>
            <?php if (!empty($ingest['counts']) && is_array($ingest['counts'])): ?>
                <p class="platform-meta"><?php foreach ($ingest['counts'] as $kind => $count): ?><?= e((string) $kind) ?> <?= e((string) $count) ?> · <?php endforeach; ?></p>
            <?php endif; ?>
            <form method="post" action="/settings/health">
                <input type="hidden" name="_csrf" value="<?= e(csrfToken()) ?>">
                <input type="hidden" name="action" value="bridge_mint">
                <button class="btn-primary" type="submit">Create bridge token</button>
            </form>
            <?php if ($bridgeToken): ?>
            <form method="post" action="/settings/health">
                <input type="hidden" name="_csrf" value="<?= e(csrfToken()) ?>">
                <input type="hidden" name="action" value="bridge_revoke">
                <button class="btn" type="submit">Revoke bridge token</button>
            </form>
            <?php endif; ?>

            <section id="samsung-import" class="health-import">
                <h2 class="settings-label">Samsung Health history</h2>
                <p class="platform-lead">Brings in years of history from before the phone app. In Samsung Health, open Settings, tap Download personal data, and zip the folder it saves. The zip is read on this device, and only what the dashboard shows is sent. A day that the phone app already covers stays as it is, and importing twice counts nothing twice.</p>
                <div class="settings-field">
                    <label class="settings-label" for="samsung-file">Export, as a zip</label>
                    <input class="input" id="samsung-file" type="file" accept=".zip,application/zip">
                </div>
                <progress id="samsung-bar" class="health-import-bar" max="1" value="0" aria-label="Import" hidden></progress>
                <p id="samsung-line" class="platform-meta" role="status"></p>
                <p id="samsung-error" class="ld-error" role="alert"></p>
                <ul id="samsung-found" class="samsung-found" hidden></ul>
                <button id="samsung-go" class="btn-primary" type="button" hidden>Import</button>
            </section>

            <h2 class="settings-label">Strava</h2>
            <?php
            $callback = rtrim((string) ($callbackBase ?? ''), '/');
            $callbackUrl = $callback !== '' ? $callback . '/strava/callback' : '';
            $webhookUrl = $callback !== '' ? $callback . '/api/v1/strava/webhook' : '';
            ?>
            <p class="platform-lead">Create an API application at strava.com/settings/api. Set the Authorization Callback Domain to the host of the callback URL, with no path. Scopes requested here are read and activity:read_all.</p>
            <?php if ($callbackUrl !== ''): ?>
                <p class="platform-meta">Callback <?= e($callbackUrl) ?></p>
                <p class="platform-meta">Webhook <?= e($webhookUrl) ?></p>
            <?php endif; ?>
            <form method="post" action="/settings/health" autocomplete="off">
                <input type="hidden" name="_csrf" value="<?= e(csrfToken()) ?>">
                <input type="hidden" name="action" value="strava_app">
                <div class="settings-field">
                    <label class="settings-label" for="strava-client">Client id</label>
                    <input class="input" id="strava-client" name="client_id" inputmode="numeric" autocomplete="off" value="<?= e((string) ($strava['client_id'] ?? '')) ?>">
                </div>
                <?php
                $secretId = 'strava-secret';
                $secretName = 'client_secret';
                $secretLabel = 'Client secret';
                $secretHint = (string) ($strava['secret_hint'] ?? '');
                $secretValue = '';
                $secretPlaceholder = '';
                $secretAutocomplete = 'off';
                $secretHidden = false;
                require __DIR__ . '/../partials/secret-field.php';
                $secretId = 'strava-verify';
                $secretName = 'verify_token';
                $secretLabel = 'Webhook verify token';
                $secretHint = (string) ($strava['verify_hint'] ?? '');
                require __DIR__ . '/../partials/secret-field.php';
                ?>
                <button class="btn-primary" type="submit">Save Strava</button>
            </form>
            <p class="platform-meta"><?= !empty($strava['connected']) ? 'Connected' : 'Not connected' ?><?= !empty($strava['athlete_id']) ? ' · athlete ' . e((string) $strava['athlete_id']) : '' ?></p>
            <p class="platform-meta">Last sync <?= e((string) ($strava['last_ok_at'] ?? 'never')) ?><?= !empty($strava['last_error']) ? ' · ' . e((string) $strava['last_error']) : '' ?></p>
            <p class="platform-meta">Webhook <?= isset($strava['subscription_id']) && $strava['subscription_id'] !== null ? e((string) $strava['subscription_id']) : 'none' ?></p>
            <?php if (!empty($strava['configured']) && empty($strava['connected'])): ?>
            <form method="post" action="/settings/health/strava/connect">
                <input type="hidden" name="_csrf" value="<?= e(csrfToken()) ?>">
                <button class="btn-primary" type="submit">Connect Strava</button>
            </form>
            <?php endif; ?>
            <?php if (!empty($strava['connected'])): ?>
            <form method="post" action="/settings/health">
                <input type="hidden" name="_csrf" value="<?= e(csrfToken()) ?>">
                <input type="hidden" name="action" value="strava_sync">
                <button class="btn" type="submit">Sync Strava</button>
            </form>
            <section id="strava-history" class="health-import">
                <h2 class="settings-label">Strava history</h2>
                <p class="platform-lead">The sync brings in new activities and began with the last 90 days. This goes back through everything on Strava. Importing twice counts nothing twice.</p>
                <progress id="strava-bar" class="health-import-bar" aria-label="Import" hidden></progress>
                <p id="strava-line" class="platform-meta" role="status"></p>
                <p id="strava-error" class="ld-error" role="alert"></p>
                <button id="strava-go" class="btn-primary" type="button">Import all history</button>
            </section>
            <form method="post" action="/settings/health">
                <input type="hidden" name="_csrf" value="<?= e(csrfToken()) ?>">
                <input type="hidden" name="action" value="strava_disconnect">
                <label class="platform-meta"><input type="checkbox" name="confirm" value="1"> Disconnect and deauthorize</label>
                <button class="btn" type="submit">Disconnect</button>
            </form>
            <form method="post" action="/settings/health">
                <input type="hidden" name="_csrf" value="<?= e(csrfToken()) ?>">
                <input type="hidden" name="action" value="strava_webhook_create">
                <button class="btn" type="submit">Create webhook</button>
            </form>
            <form method="post" action="/settings/health">
                <input type="hidden" name="_csrf" value="<?= e(csrfToken()) ?>">
                <input type="hidden" name="action" value="strava_webhook_view">
                <button class="btn" type="submit">View webhook</button>
            </form>
            <form method="post" action="/settings/health">
                <input type="hidden" name="_csrf" value="<?= e(csrfToken()) ?>">
                <input type="hidden" name="action" value="strava_webhook_delete">
                <label class="platform-meta"><input type="checkbox" name="confirm" value="1"> Delete the webhook</label>
                <button class="btn" type="submit">Delete webhook</button>
            </form>
            <?php endif; ?>
<?php $settingsScripts = ['/assets/js/lifedash-api.js?v=' . $assetVer, '/assets/js/samsung-import.js?v=' . $assetVer, '/assets/js/strava-history.js?v=' . $assetVer]; ?>
<?php require __DIR__ . '/_shell-bottom.php'; ?>
