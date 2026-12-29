<?php
/**
 * Glass app shell. Health uses it now; later pages can switch to the same partial.
 *
 * @var array<string, mixed> $user
 * @var string $glassCrumb
 */
$glassCrumb = $glassCrumb ?? 'Health';
$glassPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
if (!is_string($glassPath) || $glassPath === '') {
    $glassPath = '/';
}
$glassIcon = static function (string $name, string $class = '') : void {
    $glassIconName = $name;
    $glassIconClass = $class;
    require __DIR__ . '/glass-icon.php';
};
$glassActive = static function (string $href) use ($glassPath): bool {
    return $href === $glassPath || ($href !== '/' && str_starts_with($glassPath, $href));
};
?>
<div class="g-bg" aria-hidden="true"><i class="b1"></i><i class="b2"></i><i class="b3"></i><i class="b4"></i><i class="b5"></i></div>
<div class="g-app" id="glass-app">
    <aside class="g-sidebar" id="app-sidebar">
        <a class="g-brand" href="/"><?php $glassIcon('command'); ?><span>lifedash</span></a>
        <a class="g-nav<?= $glassActive('/') && $glassPath === '/' ? ' active' : '' ?>" href="/"><?php $glassIcon('house'); ?><span>Home</span></a>
        <div class="g-nav-sec">Pinned</div>
        <a class="g-nav<?= $glassActive('/todos') ? ' active' : '' ?>" href="/todos"><?php $glassIcon('list-checks'); ?><span>Todos</span><span class="g-nav-badge" id="glass-todo-count"></span></a>
        <a class="g-nav<?= $glassActive('/money') ? ' active' : '' ?>" href="/money"><?php $glassIcon('wallet'); ?><span>Money</span></a>
        <a class="g-nav<?= $glassActive('/brain') ? ' active' : '' ?>" href="/brain"><?php $glassIcon('vault'); ?><span>Vault</span></a>
        <div class="g-nav-sec">Spaces</div>
        <a class="g-nav<?= $glassActive('/brief') ? ' active' : '' ?>" href="/brief"><?php $glassIcon('calendar-days'); ?><span>Today</span><?php $glassIcon('chevron-right', 's14 chev'); ?></a>
        <a class="g-nav<?= $glassActive('/money') ? ' active' : '' ?>" href="/money"><?php $glassIcon('wallet'); ?><span>Finance</span><?php $glassIcon('chevron-right', 's14 chev'); ?></a>
        <a class="g-nav<?= $glassActive('/brain') ? ' active' : '' ?>" href="/brain"><?php $glassIcon('brain'); ?><span>Knowledge</span><?php $glassIcon('chevron-right', 's14 chev'); ?></a>
        <a class="g-nav<?= $glassActive('/health') ? ' active' : '' ?>" href="/health"><?php $glassIcon('heart-pulse'); ?><span>Health</span><?php $glassIcon('chevron-right', 's14 chev'); ?></a>
        <a class="g-nav<?= $glassActive('/pantry') ? ' active' : '' ?>" href="/pantry"><?php $glassIcon('chef-hat'); ?><span>Kitchen</span><?php $glassIcon('chevron-right', 's14 chev'); ?></a>
        <a class="g-nav<?= $glassActive('/trips') ? ' active' : '' ?>" href="/trips"><?php $glassIcon('plane'); ?><span>Travel</span><?php $glassIcon('chevron-right', 's14 chev'); ?></a>
        <a class="g-nav<?= $glassActive('/spotify') ? ' active' : '' ?>" href="/spotify"><?php $glassIcon('music'); ?><span>Media</span><?php $glassIcon('chevron-right', 's14 chev'); ?></a>
        <a class="g-nav<?= $glassActive('/homelab') ? ' active' : '' ?>" href="/homelab"><?php $glassIcon('server'); ?><span>Servers and home</span><?php $glassIcon('chevron-right', 's14 chev'); ?></a>
        <div class="g-side-foot">
            <a class="g-nav<?= $glassActive('/settings') ? ' active' : '' ?>" href="/settings"><?php $glassIcon('settings'); ?><span>Settings</span></a>
        </div>
    </aside>
    <div class="g-main">
        <header class="g-topbar">
            <div class="g-crumbs">
                <a class="g-mobile-brand" href="/"><?php $glassIcon('command'); ?><span>lifedash</span></a>
                <span class="g-crumb-label"><?= e($glassCrumb) ?></span>
                <button type="button" class="g-iconbtn sliders g-settings-open" id="glass-settings-open" aria-label="Health settings"><?php $glassIcon('sliders-horizontal'); ?></button>
            </div>
            <button type="button" class="g-ask" id="glass-ask" aria-label="Ask, search, or go to">
                <?php $glassIcon('sparkles'); ?>
                <span class="ph">Ask, search, or go to</span>
                <span class="kbd">Ctrl K</span>
                <?php $glassIcon('mic', 'g-ask-mic'); ?>
            </button>
            <div class="g-top-right">
                <button type="button" class="g-iconbtn sliders g-settings-open g-settings-mobile" aria-label="Health settings"><?php $glassIcon('sliders-horizontal'); ?></button>
                <span class="g-clock" id="live-clock"></span>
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
        <div class="g-ask-panel" id="glass-ask-panel" hidden>
            <form class="app-header-search g-ask-form" role="search" action="/api/v1/search" method="get">
                <label class="app-header-search-label" for="app-search">Search</label>
                <input id="app-search" type="search" name="q" placeholder="Ask, search, or go to" autocomplete="off" spellcheck="false" aria-keyshortcuts="Control+K Meta+K" aria-controls="app-search-results" aria-expanded="false">
                <button type="button" class="app-header-search-clear" hidden aria-label="Clear search"><?php $glassIcon('x'); ?></button>
                <div id="app-search-results" class="app-header-results" hidden></div>
            </form>
            <div class="assist-slot">
                <button type="button" id="assist-open" class="g-btn" aria-expanded="false" aria-controls="assist-panel">Ask</button>
                <div id="assist-panel" class="assist-panel" hidden>
                    <form id="assist-form-bar" class="assist-form">
                        <label class="app-header-search-label" for="assist-text">Ask</label>
                        <input id="assist-text" type="text" maxlength="2000" placeholder="Ask a question" autocomplete="off" spellcheck="false">
                        <button type="button" id="assist-mic" class="g-btn" aria-pressed="false" aria-label="Hold to talk">Mic</button>
                        <button type="submit" class="g-btn primary">Send</button>
                    </form>
                    <div class="assist-reply">
                        <p id="assist-answer" class="assist-answer"></p>
                        <button type="button" id="assist-replay" class="g-btn" aria-label="Speak this reply">Replay</button>
                    </div>
                    <p id="assist-meta" class="assist-meta"></p>
                    <label class="assist-speak-toggle" for="assist-speak"><input id="assist-speak" type="checkbox"> Speak replies</label>
                </div>
            </div>
        </div>
        <div class="g-banner-slot" id="glass-banner" hidden></div>
        <div class="g-content" id="glass-content">
