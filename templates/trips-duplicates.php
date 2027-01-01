<?php
/** @var array<string, mixed> $user */
$pageTitle = 'Trip duplicates';
$glassCrumb = 'Trips';
$glassIcon = static function (string $name, string $class = '') : void {
    $glassIconName = $name;
    $glassIconClass = $class;
    require __DIR__ . '/partials/glass-icon.php';
};
?>
<?php require __DIR__ . '/partials/head.php'; ?>
<body class="page glass-shell">
<?php require __DIR__ . '/partials/glass-shell-open.php'; ?>
<div class="platform-page" id="trips-review">
    <p class="ld-error hidden" id="trips-review-error" role="alert"></p>
    <div id="trips-review-body"><p class="rv-empty">Loading duplicate trips.</p></div>
</div>
<div class="g-overlay" id="trip-remove-modal" hidden>
    <div class="g-dialog rv-dialog" role="alertdialog" aria-labelledby="rm-title">
        <h3 id="rm-title"><?php $glassIcon('triangle-alert'); ?> Remove trip</h3>
        <p>Choose what happens to this trip. Hide is the default and can be undone.</p>
        <div class="rv-choice">
            <button type="button" class="rv-opt on" id="trip-hide-opt"><div><b>Hide trip</b><small>Removes it from lists and widgets. The trip, its stays and its packing page stay saved, and you can restore it later.</small></div></button>
            <button type="button" class="rv-opt danger" id="trip-purge-opt"><div><b>Purge permanently</b><small id="trip-purge-copy">Deletes the trip for good. Stays, shopping items and handoffs are unlinked, not deleted. This cannot be undone.</small></div></button>
        </div>
        <div class="rv-type" id="trip-purge-type" hidden>
            <label>To purge, type the trip name: <b id="trip-purge-name"></b></label>
            <input class="rv-input" id="trip-purge-typed" autocomplete="off">
        </div>
        <p class="ld-error hidden" id="trip-remove-error" role="alert"></p>
        <div class="row"><button type="button" class="g-btn" id="trip-remove-cancel">Cancel</button><button type="button" class="g-btn primary" id="trip-remove-go">Hide trip</button></div>
    </div>
</div>
<?php require __DIR__ . '/partials/glass-shell-close.php'; ?>
<?php require __DIR__ . '/partials/appearance-scripts.php'; ?>
<script src="/assets/js/lifedash-api.js?v=<?= e($assetVer) ?>"></script>
<script src="/assets/js/lifedash-realtime.js?v=<?= e($assetVer) ?>"></script>
<script src="/assets/js/review.js?v=<?= e($assetVer) ?>"></script>
<script src="/assets/js/trips-review.js?v=<?= e($assetVer) ?>"></script>
</body>
</html>
