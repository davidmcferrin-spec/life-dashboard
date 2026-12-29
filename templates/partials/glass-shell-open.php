<?php
/**
 * Glass app shell for every authenticated page.
 *
 * @var array<string, mixed> $user
 * @var string $glassCrumb
 */
$glassPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
if (!is_string($glassPath) || $glassPath === '') {
    $glassPath = '/';
}
$glassQuery = [];
$glassRawQuery = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_QUERY);
if (is_string($glassRawQuery) && $glassRawQuery !== '') {
    parse_str($glassRawQuery, $glassQuery);
}
$glassQueryString = is_string($glassRawQuery) ? $glassRawQuery : '';
$glassClock = \Dashboard\Shell\ShellClock::read((int) ($user['id'] ?? 0));
$glassAdmin = (int) ($user['is_admin'] ?? 0) === 1;
$glassCrumb = $glassCrumb ?? \Dashboard\Shell\NavMap::crumb($glassPath, $glassQueryString);
$glassTool = \Dashboard\Shell\NavMap::toolId($glassPath, $glassQueryString);
$glassSettingsHref = \Dashboard\Shell\NavMap::settingsHref($glassTool);
$glassHasDrawer = $glassTool === 'health' || \Dashboard\Settings\ToolSettings::hasDrawer($glassTool);
$glassSpaceName = \Dashboard\Shell\NavMap::spaceOf($glassPath);
$glassNavPath = \Dashboard\Shell\NavMap::parent($glassPath);
$glassPinned = in_array($glassPath, ['/', '/todos', '/money', '/brain'], true);
$glassSpaces = \Dashboard\Shell\NavMap::spaces($glassAdmin);
$glassIcon = static function (string $name, string $class = '') : void {
    $glassIconName = $name;
    $glassIconClass = $class;
    require __DIR__ . '/glass-icon.php';
};
$glassActive = static function (string $href) use ($glassNavPath, $glassQueryString): bool {
    return \Dashboard\Shell\NavMap::active($href, $glassNavPath, $glassQueryString);
};
// A pinned page is already marked at the top, so its space stays folded.
$glassSpaceOpen = static function (array $space) use ($glassActive, $glassPinned): bool {
    if ($glassPinned) {
        return false;
    }
    foreach ($space['pages'] as $page) {
        if ($glassActive($page['href'])) {
            return true;
        }
    }

    return false;
};
$glassSettingsButton = static function (string $class) use ($glassHasDrawer, $glassSettingsHref, $glassCrumb, $glassTool, $glassIcon): void {
    if ($glassTool === 'settings') {
        return;
    }
    if ($glassHasDrawer) {
        echo '<button type="button" class="g-iconbtn sliders g-settings-open ' . e($class) . '" aria-label="' . e($glassCrumb) . ' settings" title="' . e($glassCrumb) . ' settings">';
        $glassIcon('sliders-horizontal');
        echo '</button>';
    } elseif ($glassSettingsHref !== '') {
        echo '<a class="g-iconbtn sliders ' . e($class) . '" href="' . e($glassSettingsHref) . '" aria-label="' . e($glassCrumb) . ' settings" title="' . e($glassCrumb) . ' settings">';
        $glassIcon('sliders-horizontal');
        echo '</a>';
    }
};
?>
<div class="g-bg" aria-hidden="true"><i class="b1"></i><i class="b2"></i><i class="b3"></i><i class="b4"></i><i class="b5"></i></div>
<div class="g-app" id="glass-app" data-water-unit="<?= e(\Dashboard\Health\WaterUnit::forShell((int) ($user['id'] ?? 0))) ?>" data-tool="<?= e($glassTool) ?>" data-settings="<?= e($glassSettingsHref) ?>">
    <aside class="g-sidebar" id="app-sidebar">
        <a class="g-brand" href="/"><?php $glassIcon('command'); ?><span>lifedash</span></a>
        <a class="g-nav<?= $glassPath === '/' ? ' active' : '' ?>" href="/"><?php $glassIcon('house'); ?><span>Home</span></a>
        <div class="g-nav-sec">Pinned</div>
        <a class="g-nav<?= $glassActive('/todos') ? ' active' : '' ?>" href="/todos"><?php $glassIcon('list-checks'); ?><span>Todos</span><span class="g-nav-badge" id="glass-todo-count"></span></a>
        <a class="g-nav<?= $glassActive('/money') ? ' active' : '' ?>" href="/money"><?php $glassIcon('wallet'); ?><span>Money</span></a>
        <a class="g-nav<?= $glassActive('/brain') ? ' active' : '' ?>" href="/brain"><?php $glassIcon('vault'); ?><span>Vault</span></a>
        <div class="g-nav-sec">Spaces</div>
        <?php foreach ($glassSpaces as $space): ?>
        <?php $open = $glassSpaceOpen($space); ?>
        <details class="g-space"<?= $open ? ' open' : '' ?>>
            <summary class="g-nav<?= $open ? ' active' : '' ?>">
                <?php $glassIcon($space['icon']); ?>
                <span><?= e($space['label']) ?></span>
                <?php $glassIcon('chevron-right', 's14 chev'); ?>
            </summary>
            <div class="g-space-pages">
                <?php foreach ($space['pages'] as $page): ?>
                <a class="g-nav g-nav-sub<?= $glassActive($page['href']) ? ' active' : '' ?>" href="<?= e($page['href']) ?>"><?php $glassIcon($page['icon']); ?><span><?= e($page['label']) ?></span></a>
                <?php endforeach; ?>
            </div>
        </details>
        <?php endforeach; ?>
        <div class="g-side-foot">
            <a class="g-nav<?= str_starts_with($glassPath, '/settings') ? ' active' : '' ?>" href="/settings"><?php $glassIcon('settings'); ?><span>Settings</span></a>
            <a class="g-nav" href="/logout"><?php $glassIcon('log-out'); ?><span>Sign out</span></a>
        </div>
    </aside>
    <div class="g-main">
        <header class="g-topbar">
            <div class="g-crumbs">
                <a class="g-mobile-brand" href="/"><?php $glassIcon('command'); ?><span>lifedash</span></a>
                <span class="g-crumb-label"><?php if ($glassSpaceName !== '' && $glassSpaceName !== $glassCrumb): ?><span class="g-crumb-space"><?= e($glassSpaceName) ?></span><?php $glassIcon('chevron-right', 's14'); ?><?php endif; ?><?= e($glassCrumb) ?></span>
                <?php if ($glassPath === '/brain'): ?>
                <button type="button" id="brain-show-map" class="g-btn">Map</button>
                <?php elseif ($glassPath === '/clock'): ?>
                <a href="/settings/clock" id="focus-clock-alarm-indicator" class="g-btn<?= empty($alarmOn) ? ' hidden' : '' ?>">Alarm</a>
                <?php elseif (str_starts_with($glassPath, '/cloudpad/canvas')): ?>
                <?php require __DIR__ . '/shell-tools-cloudpad.php'; ?>
                <?php endif; ?>
                <?php $glassSettingsButton('g-settings-desk'); ?>
            </div>
            <button type="button" class="g-ask" id="glass-ask" aria-label="Ask, search, or go to">
                <?php $glassIcon('sparkles'); ?>
                <span class="ph">Ask, search, or go to</span>
                <span class="kbd">Ctrl K</span>
                <?php $glassIcon('mic', 'g-ask-mic'); ?>
            </button>
            <div class="g-top-right">
                <?php $glassSettingsButton('g-settings-mobile'); ?>
                <?php if (isset($privacyItems)): ?>
                <button type="button" class="g-btn g-privacy" id="glass-privacy" aria-pressed="false" aria-label="Privacy" aria-keyshortcuts="Alt+P" data-items="<?= e(implode(' ', $privacyItems)) ?>"><?php $glassIcon('eye', 's14'); ?><?php $glassIcon('eye-off', 's14'); ?><span>Privacy</span></button>
                <?php endif; ?>
                <a class="g-timer-chip" id="glass-timer" href="/clock#timers" hidden><?php $glassIcon('timer', 's14'); ?><span id="glass-timer-text"></span></a>
                <span class="g-clock" id="live-clock" data-zone="<?= e($glassClock['zone']) ?>" data-auto="<?= $glassClock['auto'] ? '1' : '0' ?>"></span>
                <button type="button" class="g-iconbtn" data-player-toggle data-player-icon aria-pressed="false" aria-label="Spotify player" title="Spotify player" hidden><?php $glassIcon('music'); ?></button>
                <?php require __DIR__ . '/appearance-menu.php'; ?>
                <div class="app-notify">
                    <button type="button" id="app-notify-btn" class="g-iconbtn" aria-expanded="false" aria-controls="app-notify-panel" aria-label="Notifications"><?php $glassIcon('bell'); ?></button>
                    <div id="app-notify-panel" class="app-notify-panel g-notify" role="dialog" aria-label="Notifications" hidden>
                        <div class="app-notify-head">
                            <span>Notifications</span>
                            <button type="button" id="app-notify-read" class="app-notify-read" hidden>Mark all read</button>
                        </div>
                        <div id="app-notify-list" class="app-notify-list"></div>
                    </div>
                </div>
            </div>
        </header>
        <div class="g-banner-slot" id="glass-banner" hidden></div>
        <div class="g-content" id="glass-content">
<?php require __DIR__ . '/page-tabs.php'; ?>
