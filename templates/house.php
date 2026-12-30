<?php
/** @var array<string, mixed> $user */

$pageTitle = 'House';
?>
<?php require __DIR__ . '/partials/head.php'; ?>
<body class="page glass-shell min-h-screen">
<?php require __DIR__ . '/partials/app-shell-open.php'; ?>
<main class="dash-main" id="house-app">
    <header class="g-page-head">
        <div><h1 class="g-page-title">House</h1><p class="g-page-sub" id="house-count" aria-live="polite">Loading…</p></div>
        <div class="g-head-actions house-filter">
            <input class="input" type="search" id="house-find" placeholder="Find a device" aria-label="Find a device">
            <select class="input" id="house-kind" aria-label="Show">
                <option value="control">Things to control</option><option value="sensor">Sensors</option><option value="">Everything</option>
            </select>
        </div>
    </header>
    <p id="house-error" class="ld-error hidden" role="alert"></p>
    <p id="house-summary" class="g-page-sub" aria-live="polite"></p>
    <div id="house-rooms"></div>

    <?php $modalId = 'house-modal'; $modalTitle = 'Device'; require __DIR__ . '/partials/modal-open.php'; ?>
        <div class="house-detail">
            <p class="g-page-sub" id="house-state"></p>
            <img id="house-picture" alt="" hidden>
            <form id="house-form" class="g-form" novalidate>
                <label>Action<select class="input" name="service"></select></label>
                <label id="house-code">Code<input class="input" type="password" name="code" autocomplete="off" inputmode="numeric"></label>
                <label class="full" id="house-options">Options, as JSON<textarea class="input mono" name="data" rows="2" spellcheck="false" placeholder='{"brightness_pct": 40}'></textarea></label>
                <p class="g-page-sub full" id="house-help"></p>
                <p class="g-form-error" role="alert" hidden></p>
                <div class="g-form-actions"><button type="button" class="btn" data-close>Close</button><button class="btn-primary" type="submit">Run</button></div>
            </form>
            <h3>Last 24 hours</h3>
            <div class="g-home-list" id="house-history"></div>
            <details><summary>Everything it reports</summary><dl id="house-facts"></dl></details>
        </div>
    <?php require __DIR__ . '/partials/modal-close.php'; ?>
</main>
<?php require __DIR__ . '/partials/app-shell-close.php'; ?>
<?php require __DIR__ . '/partials/appearance-scripts.php'; ?>
<script src="/assets/js/lifedash-api.js?v=<?= e($assetVer) ?>"></script>
<script src="/assets/js/house.js?v=<?= e($assetVer) ?>"></script>
</body>
</html>
