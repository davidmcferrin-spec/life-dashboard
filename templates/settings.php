<?php
/**
 * Settings hub. Section forms stay on their own pages.
 *
 * @var array<string, mixed> $user
 */

use Dashboard\DB\Database;
use Dashboard\Settings\PreferenceService;
use Dashboard\Settings\SettingsHub;

$db = Database::getInstance();
$userId = (int) $user['id'];
$admin = (int) ($user['is_admin'] ?? 0) === 1;
$prefs = new PreferenceService($db);
$themePref = $prefs->getTheme($userId);
$starfieldPref = $prefs->getStarfield($userId);
$pageTitle = 'Settings';
$glassCrumb = 'Settings';
$groups = SettingsHub::sections($admin);
$statuses = SettingsHub::statuses($db, $userId, $admin);
$q = trim((string) ($_GET['q'] ?? ''));
$hits = $q !== '' ? SettingsHub::search($q, $admin) : [];
$glassIcon = static function (string $name, string $class = '') : void {
    $glassIconName = $name;
    $glassIconClass = $class;
    require __DIR__ . '/partials/glass-icon.php';
};
?>
<?php require __DIR__ . '/partials/head.php'; ?>
<body class="page glass-shell min-h-screen">
<?php require __DIR__ . '/partials/glass-shell-open.php'; ?>
<div class="g-page-head">
    <div>
        <h1 class="g-page-title">Settings</h1>
        <p class="g-page-sub">Connections, keys and preferences. Everything you use day to day lives in its own tool.</p>
    </div>
</div>
<form class="g-settings-find" method="get" action="/settings">
    <label class="g-fld" for="settings-find">Find a setting
        <input id="settings-find" name="q" type="search" value="<?= e($q) ?>" placeholder="Try weather or key" autocomplete="off">
    </label>
</form>
<?php if ($q !== ''): ?>
<section class="g-panel">
    <div class="g-panel-head"><span class="g-panel-title">Matches</span></div>
    <div class="g-panel-body">
        <?php if ($hits === []): ?>
        <p class="g-page-sub">No setting matches that search.</p>
        <?php else: ?>
        <?php foreach ($hits as $hit): ?>
        <a class="g-settings-row" href="<?= e($hit['href']) ?>">
            <span><?= e($hit['label']) ?></span>
            <small><?= e($hit['group']) ?> · <?= e($statuses[$hit['key']] ?? $hit['hint']) ?></small>
        </a>
        <?php endforeach; ?>
        <?php endif; ?>
    </div>
</section>
<?php endif; ?>
<div class="g-settings-grid">
    <?php foreach ($groups as $group): ?>
    <section class="g-panel" id="settings-<?= e($group['id']) ?>">
        <div class="g-panel-head"><?php $glassIcon($group['icon']); ?><span class="g-panel-title"><?= e($group['title']) ?></span></div>
        <div class="g-settings-rows">
            <?php foreach ($group['rows'] as $row): ?>
            <a class="g-settings-row" href="<?= e($row['href']) ?>">
                <span>
                    <b><?= e($row['label']) ?></b>
                    <small><?= e($statuses[$row['key']] ?? $row['hint']) ?></small>
                </span>
                <?php $glassIcon('chevron-right', 's14'); ?>
            </a>
            <?php endforeach; ?>
        </div>
    </section>
    <?php endforeach; ?>
</div>
<?php require __DIR__ . '/partials/glass-shell-close.php'; ?>
<?php require __DIR__ . '/partials/appearance-scripts.php'; ?>
</body>
</html>
