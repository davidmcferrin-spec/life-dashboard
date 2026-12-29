<?php
/** @var array<string, mixed> $user */
$pageTitle = 'Morning brief';
?>
<?php require __DIR__ . '/partials/head.php'; ?>
<body class="page glass-shell min-h-screen">
<?php require __DIR__ . '/partials/app-shell-open.php'; ?>
<main class="dash-main platform-page" id="brief-app">
    <header class="g-page-head">
        <div><h1 class="g-page-title">Morning brief</h1><p class="g-page-sub">What today looks like: tasks, money, health, and what changed.</p></div>
        <div class="g-head-actions"><button type="button" class="btn" data-modal-open="brief-modal">Schedule</button><button type="button" class="btn-primary" id="brief-now">Brief me now</button></div>
    </header>
    <p id="brief-error" class="ld-error hidden" role="alert"></p>
    <section class="platform-card platform-pre" id="brief-output" aria-live="polite" hidden></section>
    <div class="platform-list" id="brief-history"><p class="g-empty">Loading…</p></div>
    <?php $modalId = 'brief-modal'; $modalTitle = 'Brief schedule'; require __DIR__ . '/partials/modal-open.php'; ?>
        <form class="g-form" id="brief-schedule">
            <label class="check full"><input type="checkbox" name="enabled" value="1"> Write a brief every day</label>
            <label>At<input class="input" type="time" name="local_time" value="07:00" required></label>
            <p class="g-form-error" hidden></p>
            <div class="g-form-actions"><button type="button" class="btn" data-close>Cancel</button><button class="btn-primary" type="submit">Save schedule</button></div>
        </form>
    <?php require __DIR__ . '/partials/modal-close.php'; ?>
</main>
<?php require __DIR__ . '/partials/app-shell-close.php'; ?>
<?php require __DIR__ . '/partials/appearance-scripts.php'; ?>
<script src="/assets/js/lifedash-api.js?v=<?= e($assetVer) ?>"></script>
<script src="/assets/js/brief.js?v=<?= e($assetVer) ?>"></script>
</body>
</html>
