<?php
/**
 * @var array<string, mixed> $user
 * @var array{base_url: string, secret_hint: string, configured: bool, timeout: int, allowlist: string, entities: string} $homeAssistant
 */
$pageTitle = 'Home Assistant';
$active = 'home';
$flash = $_SESSION['settings_flash'] ?? null;
unset($_SESSION['settings_flash']);
$settingsFormId = 'home-connection-form';
$settingsSubmitLabel = 'Save';
require __DIR__ . '/_shell-top.php';
?>
            <?php $pageEyebrow = 'Connections'; $pageHeading = 'Home Assistant'; require __DIR__ . '/../partials/page-heading.php'; ?>
            <p class="platform-lead">Home Assistant on the LAN. The token is stored encrypted. A connecting key still needs a homeassistant grant before a call includes it.</p>
            <form id="home-connection-form" method="post" action="/settings/home" autocomplete="off">
                <input type="hidden" name="_csrf" value="<?= e(csrfToken()) ?>">
                <div class="settings-field">
                    <label class="settings-label" for="ha-url">Base URL</label>
                    <input class="input" id="ha-url" name="base_url" type="url" inputmode="url" autocomplete="off" spellcheck="false" placeholder="http://homeassistant.local:8123" value="<?= e((string) ($homeAssistant['base_url'] ?? '')) ?>">
                </div>
                <?php
                $secretId = 'ha-token';
                $secretName = 'api_secret';
                $secretLabel = 'Long-lived token';
                $secretHint = (string) ($homeAssistant['secret_hint'] ?? '');
                $secretValue = '';
                $secretPlaceholder = '';
                $secretAutocomplete = 'off';
                $secretHidden = false;
                require __DIR__ . '/../partials/secret-field.php';
                ?>
                <div class="settings-field">
                    <label class="settings-label" for="ha-timeout">Timeout, seconds</label>
                    <input class="input" id="ha-timeout" name="timeout" type="number" min="1" max="60" value="<?= e((string) ($homeAssistant['timeout'] ?? 15)) ?>">
                </div>
                <div class="settings-field">
                    <label class="settings-label" for="ha-allow">Services a generic call may use</label>
                    <textarea class="input" id="ha-allow" name="allowlist" rows="4" spellcheck="false" placeholder="notify.mobile_app"><?= e((string) ($homeAssistant['allowlist'] ?? '')) ?></textarea>
                    <p class="text-muted text-xs">One domain.service on each line. Empty means none. Lights, locks, and the other named controls do not need this list. A generic call always asks first.</p>
                </div>
                <div class="settings-field">
                    <label class="settings-label" for="ha-entities">Entities on the House page</label>
                    <textarea class="input" id="ha-entities" name="entities" rows="4" spellcheck="false" placeholder="light.kitchen"><?= e((string) ($homeAssistant['entities'] ?? '')) ?></textarea>
                    <p class="text-muted text-xs">Optional. One entity id on each line. Empty shows every entity.</p>
                </div>
            </form>
<?php require __DIR__ . '/_shell-bottom.php'; ?>
