<?php
/**
 * @var array<string, mixed> $user
 * @var array{base_url: string, secret_hint: string, configured: bool, timeout: int, entities: string} $homeAssistant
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
            <p class="platform-lead">The dashboard's link to Home Assistant. The token is stored encrypted, and it needs to come from a Home Assistant administrator. To let an assistant use the house, give its key <span class="mono">homeassistant:read</span> or <span class="mono">homeassistant:write</span> under AI connections.</p>
            <form id="home-connection-form" method="post" action="/settings/home" autocomplete="off">
                <input type="hidden" name="_csrf" value="<?= e(csrfToken()) ?>">
                <div class="settings-field">
                    <label class="settings-label" for="ha-url">Address</label>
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
                    <label class="settings-label" for="ha-timeout">Seconds to wait for an answer</label>
                    <input class="input" id="ha-timeout" name="timeout" type="number" min="1" max="60" value="<?= e((string) ($homeAssistant['timeout'] ?? 15)) ?>">
                </div>
                <div class="settings-field">
                    <label class="settings-label" for="ha-entities">Show only these on the House page</label>
                    <textarea class="input" id="ha-entities" name="entities" rows="4" spellcheck="false" placeholder="light.kitchen"><?= e((string) ($homeAssistant['entities'] ?? '')) ?></textarea>
                    <p class="text-muted text-xs">One entity id on each line. Leave it empty to show everything. This changes only what the page shows: automations and assistants still reach the rest.</p>
                </div>
            </form>
<?php require __DIR__ . '/_shell-bottom.php'; ?>
