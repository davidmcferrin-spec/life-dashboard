<?php
/**
 * @var array<string, mixed> $user
 * @var array<string, mixed> $backup
 * @var string $recoveryKey shown only right after it is asked for
 */
$pageTitle = 'Backups';
$active = 'backups';
$flash = $_SESSION['settings_flash'] ?? null;
unset($_SESSION['settings_flash']);
$settingsFormId = 'backup-form';
$settingsSubmitLabel = 'Save';
require __DIR__ . '/_shell-top.php';
$where = (string) $backup['where'];
?>
            <?php $pageEyebrow = 'Servers and home'; $pageHeading = 'Backups'; require __DIR__ . '/../partials/page-heading.php'; ?>
            <p class="platform-lead">Every night the database, your uploads, and the server's own settings are backed up. Pick where a copy goes, so a dead disk does not take it too. The copy is encrypted before it leaves this server.</p>
            <div class="settings-field" id="backup-app">
                <p class="text-sm mt-4 mb-2" id="backup-last" role="status">Reading the last backup…</p>
                <form method="post" action="/settings/backups/run">
                    <input type="hidden" name="_csrf" value="<?= e(csrfToken()) ?>">
                    <button type="submit" class="btn" id="backup-run">Back up now</button>
                </form>
            </div>
            <form id="backup-form" method="post" action="/settings/backups" autocomplete="off">
                <input type="hidden" name="_csrf" value="<?= e(csrfToken()) ?>">
                <div class="settings-field">
                    <label class="settings-label" for="backup-where">Copy to</label>
                    <select class="input" id="backup-where" name="where" required>
                        <option value=""<?= $where === '' ? ' selected' : '' ?> disabled>Pick a place</option>
                        <option value="dropbox"<?= $where === 'dropbox' ? ' selected' : '' ?>>Dropbox</option>
                        <option value="s3"<?= $where === 's3' ? ' selected' : '' ?>>S3 storage (Amazon, Backblaze, Wasabi, MinIO)</option>
                        <option value="here"<?= $where === 'here' ? ' selected' : '' ?>>Nowhere, keep it on this server only</option>
                    </select>
                </div>
                <div data-backup-for="dropbox" hidden>
                    <p class="text-muted text-sm"><?php if ($backup['dropbox_connected']): ?>This uses the Dropbox you already connected.<?php else: ?>Dropbox is not connected yet. <a href="/settings/clipboards">Connect it on Clipboard</a>, then come back.<?php endif; ?></p>
                </div>
                <div data-backup-for="s3" hidden>
                    <div class="settings-field">
                        <label class="settings-label" for="backup-endpoint">Address</label>
                        <input class="input" id="backup-endpoint" name="s3_endpoint" type="url" inputmode="url" spellcheck="false" placeholder="https://s3.us-east-1.amazonaws.com" value="<?= e((string) $backup['s3_endpoint']) ?>">
                    </div>
                    <div class="settings-field">
                        <label class="settings-label" for="backup-bucket">Bucket</label>
                        <input class="input" id="backup-bucket" name="s3_bucket" spellcheck="false" maxlength="63" value="<?= e((string) $backup['s3_bucket']) ?>">
                    </div>
                    <div class="settings-field">
                        <label class="settings-label" for="backup-key-id">Key id</label>
                        <input class="input" id="backup-key-id" name="s3_key_id" spellcheck="false" value="<?= e((string) $backup['s3_key_id']) ?>">
                    </div>
                    <?php
                    $secretId = 'backup-secret';
                    $secretName = 's3_secret';
                    $secretLabel = 'Secret key';
                    $secretHint = (string) $backup['s3_secret_hint'];
                    require __DIR__ . '/../partials/secret-field.php';
                    ?>
                </div>
                <div class="settings-field" data-backup-for="dropbox s3" hidden>
                    <label class="settings-label" for="backup-folder">Folder</label>
                    <input class="input" id="backup-folder" name="folder" spellcheck="false" maxlength="120" value="<?= e((string) $backup['folder']) ?>">
                </div>
                <div class="settings-field">
                    <label class="settings-label" for="backup-days">Days to keep on this server</label>
                    <input class="input" id="backup-days" name="keep_days" type="number" min="1" max="365" value="<?= (int) $backup['keep_days'] ?>">
                </div>
            </form>
            <?php if ($backup['recovery_key_set']): ?>
            <div class="settings-field" id="backup-key">
                <h2 class="section-title text-sm">Recovery key</h2>
                <p class="text-muted text-sm">If this server is lost, this key is the only way to open the copies. Keep it in your password manager.</p>
                <?php if ($recoveryKey !== ''): ?>
                <p class="mono text-sm"><?= e($recoveryKey) ?></p>
                <?php else: ?>
                <form method="post" action="/settings/backups/key">
                    <input type="hidden" name="_csrf" value="<?= e(csrfToken()) ?>">
                    <button type="submit" class="btn">Show the key</button>
                </form>
                <?php endif; ?>
            </div>
            <?php endif; ?>
<?php
$settingsScripts = ['/assets/js/lifedash-api.js?v=' . $assetVer, '/assets/js/settings-backups.js?v=' . $assetVer];
require __DIR__ . '/_shell-bottom.php';
