<?php
/** @var array<string, mixed> $user */
$pageTitle = 'Workout duplicates';
$glassCrumb = 'Health';
$glassIcon = static function (string $name, string $class = '') : void {
    $glassIconName = $name;
    $glassIconClass = $class;
    require __DIR__ . '/partials/glass-icon.php';
};
?>
<?php require __DIR__ . '/partials/head.php'; ?>
<body class="page glass-shell">
<?php require __DIR__ . '/partials/glass-shell-open.php'; ?>
<div class="health-page" id="health-review">
    <p class="ld-error hidden" id="health-review-error" role="alert"></p>
    <div id="health-review-body"><p class="rv-empty">Loading duplicate clusters.</p></div>
</div>
<?php require __DIR__ . '/partials/glass-shell-close.php'; ?>
<aside class="g-drawer" id="health-settings" hidden role="dialog" aria-modal="true" aria-labelledby="health-settings-title" tabindex="-1">
    <div class="g-drawer-head"><?php $glassIcon('sliders-horizontal'); ?><span id="health-settings-title">Health settings</span><button type="button" class="g-iconbtn" id="health-settings-close" aria-label="Close"><?php $glassIcon('x'); ?></button></div>
    <form class="g-drawer-body" id="health-dedupe-settings">
        <label class="g-fld">Units
            <select name="units" id="health-set-units">
                <option value="imperial">Imperial (lb, mi)</option>
                <option value="metric">Metric (kg, km)</option>
            </select>
        </label>
        <label class="g-fld">Show water in
            <select name="water_unit" id="health-set-water-unit">
                <?php foreach (\Dashboard\Health\WaterUnit::NAMES as $key => $name): ?>
                <option value="<?= e($key) ?>"><?= e($name) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <div class="rv-set-row">
            <div><b>Auto-dedupe workouts after sync</b><small>Off by default. When off, a sync never hides duplicates. You review them here and apply.</small></div>
            <label class="g-check"><input type="checkbox" id="health-set-dedupe"> On</label>
        </div>
        <div class="rv-note"><?php $glassIcon('shield-check'); ?><div>Manual workouts are always kept, even when auto-dedupe is on.</div></div>
        <div class="g-drawer-actions">
            <button class="g-btn primary" type="submit">Save</button>
            <a class="g-link" href="/settings/health">All settings</a>
        </div>
    </form>
</aside>
<div class="g-overlay" id="dedupe-apply-modal" hidden>
    <div class="g-dialog rv-dialog" role="alertdialog" aria-labelledby="apply-title">
        <h3 id="apply-title"><?php $glassIcon('circle-alert'); ?> Apply workout dedupe?</h3>
        <p id="apply-copy"></p>
        <div class="rv-diff" id="apply-minutes"></div>
        <ul class="rv-list" id="apply-list"></ul>
        <p class="ld-error hidden" id="apply-error" role="alert"></p>
        <div class="row"><button type="button" class="g-btn" id="apply-cancel">Cancel</button><button type="button" class="g-btn primary" id="apply-go">Hide duplicates</button></div>
    </div>
</div>
<?php require __DIR__ . '/partials/appearance-scripts.php'; ?>
<script src="/assets/js/lifedash-api.js?v=<?= e($assetVer) ?>"></script>
<script src="/assets/js/lifedash-realtime.js?v=<?= e($assetVer) ?>"></script>
<script src="/assets/js/review.js?v=<?= e($assetVer) ?>"></script>
<script src="/assets/js/health-review.js?v=<?= e($assetVer) ?>"></script>
</body>
</html>
