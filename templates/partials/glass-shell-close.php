<?php
$glassIcon = $glassIcon ?? static function (string $name, string $class = '') : void {
    $glassIconName = $name;
    $glassIconClass = $class;
    require __DIR__ . '/glass-icon.php';
};
$glassPath = $glassPath ?? (string) (parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/');
$glassTool = $glassTool ?? \Dashboard\Shell\NavMap::toolId($glassPath);
$glassSettingsHref = $glassSettingsHref ?? \Dashboard\Shell\NavMap::settingsHref($glassTool);
$glassCrumb = $glassCrumb ?? 'Home';
?>
        </div>
    </div>
    <nav class="g-tabbar" aria-label="Primary">
        <a class="g-tab<?= $glassPath === '/' ? ' active' : '' ?>" href="/"><?php $glassIcon('house', 's20'); ?><span>Home</span></a>
        <a class="g-tab<?= str_starts_with($glassPath, '/todos') ? ' active' : '' ?>" href="/todos"><?php $glassIcon('list-checks', 's20'); ?><span>Todos</span></a>
        <a class="g-tab<?= str_starts_with($glassPath, '/money') ? ' active' : '' ?>" href="/money"><?php $glassIcon('wallet', 's20'); ?><span>Money</span></a>
        <a class="g-tab<?= str_starts_with($glassPath, '/brain') ? ' active' : '' ?>" href="/brain"><?php $glassIcon('vault', 's20'); ?><span>Vault</span></a>
        <button type="button" class="g-tab" id="glass-more" aria-expanded="false" aria-controls="glass-more-panel"><?php $glassIcon('ellipsis', 's20'); ?><span>More</span></button>
    </nav>
</div>

<div class="g-more" id="glass-more-panel" hidden>
    <div class="g-more-card">
        <div class="g-drawer-head"><?php $glassIcon('ellipsis'); ?><span>More</span><button type="button" class="g-iconbtn" id="glass-more-close" aria-label="Close"><?php $glassIcon('x'); ?></button></div>
        <div class="g-more-body">
            <?php foreach (\Dashboard\Shell\NavMap::spaces((int) ($user['is_admin'] ?? 0) === 1) as $space): ?>
            <p class="g-nav-sec"><?= e($space['label']) ?></p>
            <?php foreach ($space['pages'] as $page): ?>
            <a class="g-nav" href="<?= e($page['href']) ?>"><?php $glassIcon($page['icon']); ?><span><?= e($page['label']) ?></span></a>
            <?php endforeach; ?>
            <?php endforeach; ?>
            <a class="g-nav" href="/settings"><?php $glassIcon('settings'); ?><span>Settings</span></a>
            <a class="g-nav" href="/logout"><?php $glassIcon('log-out'); ?><span>Sign out</span></a>
        </div>
    </div>
</div>

<div class="g-palette" id="glass-palette" hidden>
    <div class="g-palette-card" role="dialog" aria-modal="true" aria-label="Ask, search, or go to" tabindex="-1">
        <form class="g-palette-form" id="glass-palette-form">
            <?php $glassIcon('sparkles'); ?>
            <input id="glass-palette-input" type="search" placeholder="Ask, search, or go to" autocomplete="off" spellcheck="false" aria-controls="glass-palette-results">
            <button type="button" class="g-iconbtn" id="glass-palette-mic" aria-label="Speak" hidden><?php $glassIcon('mic'); ?></button>
        </form>
        <div id="glass-palette-results" class="g-palette-results"></div>
        <div class="g-palette-foot">
            <span id="glass-palette-enter">Enter to open</span>
            <span>Ctrl Enter to add a todo</span>
            <span>Arrows to move</span>
            <span>Esc to close</span>
        </div>
    </div>
</div>

<?php if ($glassTool !== 'health'): ?>
<aside class="g-drawer" id="tool-settings" hidden role="dialog" aria-modal="true" aria-labelledby="tool-settings-title" tabindex="-1">
    <div class="g-drawer-head"><?php $glassIcon('sliders-horizontal'); ?><span id="tool-settings-title"><?= e($glassCrumb) ?> settings</span><button type="button" class="g-iconbtn" id="tool-settings-close" aria-label="Close"><?php $glassIcon('x'); ?></button></div>
    <form class="g-drawer-body" id="tool-settings-form">
        <div id="tool-settings-fields"></div>
        <p class="g-form-error" id="tool-settings-error" role="alert" hidden></p>
        <div class="g-drawer-actions">
            <button class="g-btn primary" type="submit" id="tool-settings-save" hidden>Save</button>
            <a class="g-link" id="tool-settings-all" href="<?= e($glassSettingsHref !== '' ? $glassSettingsHref : '/settings') ?>">All settings</a>
        </div>
    </form>
</aside>
<?php endif; ?>

<div class="g-overlay" id="glass-error-modal" hidden>
    <div class="g-dialog" role="alertdialog" aria-modal="true" aria-labelledby="glass-error-title" tabindex="-1">
        <h3 id="glass-error-title"><?php $glassIcon('circle-alert'); ?> Something went wrong</h3>
        <p id="glass-error-copy"></p>
        <div class="row">
            <button type="button" class="g-btn primary" id="glass-error-dismiss">OK</button>
        </div>
    </div>
</div>

<div class="assist-slot" hidden>
    <button type="button" id="assist-open" aria-controls="assist-panel">Ask</button>
    <div id="assist-panel" hidden>
        <form id="assist-form-bar">
            <input id="assist-text" type="text" maxlength="2000">
            <button type="button" id="assist-mic">Mic</button>
            <button type="submit">Send</button>
        </form>
        <p id="assist-answer"></p>
        <button type="button" id="assist-replay">Replay</button>
        <p id="assist-meta"></p>
        <label><input id="assist-speak" type="checkbox"> Speak replies</label>
    </div>
</div>
<form class="app-header-search" hidden>
    <input id="app-search" type="search" name="q">
    <div id="app-search-results" hidden></div>
</form>
<script src="/assets/js/glass-shell.js?v=<?= e($assetVer ?? '1') ?>"></script>
