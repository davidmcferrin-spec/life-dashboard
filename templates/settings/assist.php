<?php
/**
 * Assist: shortcut routing, provider order, and optional local speech.
 *
 * @var array<string, mixed> $user
 * @var array<string, mixed> $assist
 * @var array{api_url: string, secret_hint: string} $grok
 * @var list<array<string, mixed>> $assistTurns
 */

$pageTitle = 'Assist';
$active = 'assist';
$flash = $_SESSION['settings_flash'] ?? null;
unset($_SESSION['settings_flash']);
$settingsFormId = 'assist-form';
$settingsSubmitLabel = 'Save';

require __DIR__ . '/_shell-top.php';

$pageEyebrow = 'Administration';
$pageHeading = 'Answer the routine questions first.';
require __DIR__ . '/../partials/page-heading.php';
?>
<p class="text-muted text-sm mt-1 mb-6">Shortcuts cover what is playing, the host, Unraid, open and overdue todos, a vault lookup, and a dashboard snapshot. Anything else follows the provider order. Ollama stays on one local call at a time unless you raise the cap. Speech works in the browser with nothing else configured.</p>

<form id="assist-form" method="post" action="/settings/assist" autocomplete="off">
    <input type="hidden" name="_csrf" value="<?= e(isset($assistCsrf) ? (string) $assistCsrf : csrfToken()) ?>">
    <input type="hidden" name="enabled_present" value="1">

    <div class="settings-field">
        <label class="settings-label" for="assist-concurrency">Local model concurrency</label>
        <input class="input" id="assist-concurrency" name="local_concurrency" type="number" min="1" max="4" step="1" required value="<?= e((string) ($assist['local_concurrency'] ?? 1)) ?>">
        <p class="text-muted text-sm">This machine runs Ollama on the CPU. 1 keeps the dashboard responsive.</p>
    </div>

    <fieldset class="settings-field">
        <legend class="settings-label">Provider order</legend>
        <?php foreach (($assist['providers'] ?? []) as $index => $provider): ?>
        <?php $id = (string) ($provider['id'] ?? ''); ?>
        <div class="assist-provider">
            <label for="assist-pos-<?= e($id) ?>"><?= e((string) ($provider['label'] ?? $id)) ?></label>
            <input class="input" id="assist-pos-<?= e($id) ?>" name="position[<?= e($id) ?>]" type="number" min="1" max="3" step="1" required value="<?= e((string) ($index + 1)) ?>">
            <label>
                <input type="checkbox" name="enabled[<?= e($id) ?>]" value="1"<?= !empty($provider['enabled']) ? ' checked' : '' ?>>
                Enabled
            </label>
        </div>
        <?php endforeach; ?>
        <p class="text-muted text-sm">Grok uses the URL and secret on <a href="/settings/grok">Settings → Grok</a><?= ($grok['secret_hint'] ?? '') !== '' ? ' (secret saved)' : '' ?>. Ollama uses the chat model on <a href="/settings/ollama">Local AI</a>.</p>
    </fieldset>

    <div class="settings-field">
        <label class="settings-label" for="assist-grok-model">Grok model</label>
        <input class="input" id="assist-grok-model" name="grok_model" type="text" maxlength="80" spellcheck="false" autocomplete="off" value="<?= e((string) ($assist['grok_model'] ?? '')) ?>" placeholder="Required when Grok is enabled">
    </div>

    <div class="settings-field">
        <label class="settings-label" for="assist-openai-url">OpenAI-compatible URL</label>
        <input class="input" id="assist-openai-url" name="openai_url" type="url" inputmode="url" maxlength="300" spellcheck="false" autocomplete="off" value="<?= e((string) ($assist['openai_url'] ?? '')) ?>" placeholder="http://127.0.0.1:8080/v1">
    </div>
    <div class="settings-field">
        <label class="settings-label" for="assist-openai-model">OpenAI-compatible model</label>
        <input class="input" id="assist-openai-model" name="openai_model" type="text" maxlength="80" spellcheck="false" autocomplete="off" value="<?= e((string) ($assist['openai_model'] ?? '')) ?>">
    </div>
    <?php
        $secretId = 'assist-openai-token';
        $secretName = 'openai_token';
        $secretLabel = 'OpenAI-compatible token';
        $secretHint = (string) ($assist['openai_token_hint'] ?? '');
        $secretValue = '';
        $secretPlaceholder = '';
        $secretAutocomplete = 'off';
        $secretHidden = false;
        require __DIR__ . '/../partials/secret-field.php';
    ?>

    <fieldset class="settings-field">
        <legend class="settings-label">Speech</legend>
        <p class="text-muted text-sm">Push-to-talk uses the browser Web Speech API. Spoken replies use the browser voice. A local URL is optional. Speech-to-text expects the audio body and returns JSON <span class="mono">text</span> or <span class="mono">transcript</span>. Text-to-speech expects JSON <span class="mono">{"text":"..."}</span> and returns audio or JSON <span class="mono">audio_base64</span>.</p>
        <label>
            <input type="radio" name="stt_prefer" value="browser"<?= ($assist['stt_prefer'] ?? 'browser') !== 'server' ? ' checked' : '' ?>>
            Browser speech
        </label>
        <label>
            <input type="radio" name="stt_prefer" value="server"<?= ($assist['stt_prefer'] ?? '') === 'server' ? ' checked' : '' ?>>
            Server speech
        </label>
    </fieldset>
    <div class="settings-field">
        <label class="settings-label" for="assist-stt-url">Speech-to-text URL</label>
        <input class="input" id="assist-stt-url" name="stt_url" type="url" inputmode="url" maxlength="300" spellcheck="false" autocomplete="off" value="<?= e((string) ($assist['stt_url'] ?? '')) ?>">
    </div>
    <?php
        $secretId = 'assist-stt-token';
        $secretName = 'stt_token';
        $secretLabel = 'Speech-to-text token';
        $secretHint = (string) ($assist['stt_token_hint'] ?? '');
        $secretValue = '';
        require __DIR__ . '/../partials/secret-field.php';
    ?>
    <div class="settings-field">
        <label class="settings-label" for="assist-tts-url">Text-to-speech URL</label>
        <input class="input" id="assist-tts-url" name="tts_url" type="url" inputmode="url" maxlength="300" spellcheck="false" autocomplete="off" value="<?= e((string) ($assist['tts_url'] ?? '')) ?>">
    </div>
    <?php
        $secretId = 'assist-tts-token';
        $secretName = 'tts_token';
        $secretLabel = 'Text-to-speech token';
        $secretHint = (string) ($assist['tts_token_hint'] ?? '');
        $secretValue = '';
        require __DIR__ . '/../partials/secret-field.php';
    ?>
</form>

<?php if ($assistTurns !== []): ?>
<section class="settings-field">
    <h2 class="settings-label">Recent turns</h2>
    <ul class="assist-turns">
        <?php foreach ($assistTurns as $turn): ?>
        <li>
            <span class="mono"><?= e((string) ($turn['route'] ?? '')) ?></span>
            <?php if (!empty($turn['shortcut'])): ?><span><?= e((string) $turn['shortcut']) ?></span><?php endif; ?>
            <?php if (!empty($turn['provider'])): ?><span><?= e((string) $turn['provider']) ?></span><?php endif; ?>
            <?php if (!empty($turn['fallback_reason'])): ?><span class="text-muted"><?= e((string) $turn['fallback_reason']) ?></span><?php endif; ?>
        </li>
        <?php endforeach; ?>
    </ul>
</section>
<?php endif; ?>

<?php require __DIR__ . '/_shell-bottom.php'; ?>
