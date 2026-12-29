<?php
/** @var array<string, mixed> $user */
$pageTitle = 'Links';
?>
<?php require __DIR__ . '/partials/head.php'; ?>
<body class="page glass-shell min-h-screen">
<?php require __DIR__ . '/partials/app-shell-open.php'; ?>
<main class="dash-main platform-page" id="graph-app">
    <header class="g-page-head">
        <div><h1 class="g-page-title">Links</h1><p class="g-page-sub">What is connected to what, across notes, money, health, and briefs.</p></div>
        <div class="g-head-actions"><form id="graph-search" class="g-filter" role="search"><input class="input" name="q" type="search" aria-label="Find" placeholder="Find a page, bill, or day" maxlength="80"></form><button type="button" class="btn-primary" data-modal-open="graph-modal">Link two things</button></div>
    </header>
    <p id="graph-error" class="ld-error hidden" role="alert"></p>
    <div class="g-cols">
        <section class="g-panel" aria-labelledby="graph-list-title">
            <div class="g-panel-head"><h2 class="g-panel-title" id="graph-list-title">Everything linked</h2></div>
            <div class="g-panel-body" id="graph-results"><p class="g-empty">Loading…</p></div>
        </section>
        <section class="g-panel" aria-labelledby="graph-near-title">
            <div class="g-panel-head"><h2 class="g-panel-title" id="graph-near-title">Connections</h2></div>
            <div class="g-panel-body" id="graph-neighbors"><p class="g-empty">Pick something on the left to see what it connects to.</p></div>
        </section>
    </div>
    <?php $modalId = 'graph-modal'; $modalTitle = 'Link two things'; require __DIR__ . '/partials/modal-open.php'; ?>
        <form class="g-form" id="graph-link">
            <label class="full">From<select class="input" name="from" required></select></label>
            <label class="full">To<select class="input" name="to" required></select></label>
            <p class="g-form-error" hidden></p>
            <div class="g-form-actions"><button type="button" class="btn" data-close>Cancel</button><button class="btn-primary" type="submit">Link them</button></div>
        </form>
    <?php require __DIR__ . '/partials/modal-close.php'; ?>
</main>
<?php require __DIR__ . '/partials/app-shell-close.php'; ?>
<?php require __DIR__ . '/partials/appearance-scripts.php'; ?>
<script src="/assets/js/lifedash-api.js?v=<?= e($assetVer) ?>"></script>
<script src="/assets/js/graph.js?v=<?= e($assetVer) ?>"></script>
</body>
</html>
