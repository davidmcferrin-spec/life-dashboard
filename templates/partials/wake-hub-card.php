<?php
/**
 * Device list for the Wake page and the dashboard card.
 */
if (empty($wakeIconsReady)) {
    $wakeIconsReady = true;
    $wakeIcon = static function (string $name): void {
        $path = __DIR__ . '/../../public/assets/vendor/lucide/' . $name . '.svg';
        if (is_file($path)) {
            readfile($path);
        }
    };
    foreach (['play' => 'play', 'on' => 'activity', 'off' => 'wifi-off', 'cycle' => 'refresh-cw', 'reboot' => 'rotate-ccw', 'shutdown' => 'circle-alert', 'server' => 'server', 'log' => 'chart-line', 'light' => 'sun', 'remote' => 'monitor', 'more' => 'chevron-down'] as $key => $file) {
        echo '<template id="wake-ico-' . e($key) . '">';
        $wakeIcon($file);
        echo '</template>';
    }
}
?>
<div class="wake-hub" data-wake-hub<?php if (!empty($wakeRemote)) { echo ' data-wake-remote'; } ?>>
    <div class="wake-salvo-row" data-wake-salvos hidden></div>
    <div class="wake-hub-head">
        <h2 class="section-title">
            <span class="ld-w-icon" aria-hidden="true"><?php readfile(__DIR__ . '/../../public/assets/vendor/lucide/server.svg'); ?></span>
            Wake Hub
        </h2>
    </div>
    <p class="wake-hub-status mono text-xs" data-wake-status>Loading…</p>
    <div class="ld-error hidden" id="wake-error" role="alert" data-wake-error hidden>
        <span data-wake-error-text></span>
        <button type="button" class="wake-hub-error-dismiss" data-wake-error-dismiss aria-label="Dismiss"><?php readfile(__DIR__ . '/../../public/assets/vendor/lucide/x.svg'); ?></button>
    </div>
    <a class="nav-link mono text-xs wake-hub-manage" href="/settings/wake-hub">Manage</a>
    <ul class="wake-hub-list" data-wake-list></ul>
</div>
