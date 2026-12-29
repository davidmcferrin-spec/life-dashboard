<?php
/**
 * Account facts. Password changes for other users stay on Users.
 *
 * @var array<string, mixed> $user
 */

$pageTitle = 'Account';
$active = 'account';
$settingsFormId = '';
require __DIR__ . '/_shell-top.php';
?>
            <?php $pageEyebrow = 'Settings'; $pageHeading = 'Account'; require __DIR__ . '/../partials/page-heading.php'; ?>
            <p class="text-muted text-sm mb-6">Password and sign-in for this dashboard.</p>
            <p class="text-faint mono text-xs mb-4">
                Account <span class="text-muted"><?= e((string) $user['username']) ?></span>
                <?php if (!empty($user['last_login_at'])): ?>
                · Last login <?= e((string) $user['last_login_at']) ?>
                <?php endif; ?>
                <?php if (!empty($user['last_active_at'])): ?>
                · Last active <?= e((string) $user['last_active_at']) ?>
                <?php endif; ?>
            </p>
            <p class="settings-help">Auto-login tokens are under <a class="link" href="/settings/tokens">Auto-login tokens</a>. An admin can set a password on <a class="link" href="/settings/users">Users</a>.</p>
<?php require __DIR__ . '/_shell-bottom.php'; ?>
