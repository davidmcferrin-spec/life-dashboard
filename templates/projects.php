<?php
/** @var array<string, mixed> $user */
$pageTitle = 'Projects';
?>
<?php require __DIR__ . '/partials/head.php'; ?>
<body class="page glass-shell min-h-screen">
<?php require __DIR__ . '/partials/app-shell-open.php'; ?>
<main class="dash-main" id="projects-app" data-page="index">
    <header class="g-page-head">
        <div><h1 class="g-page-title">Projects</h1><p class="g-page-sub">Repos, notes, files, and tasks for one piece of work, in one place.</p></div>
        <div class="g-head-actions"><button type="button" class="btn-primary" data-modal-open="project-modal">New project</button></div>
    </header>
    <p id="project-error" class="ld-error hidden" role="alert"></p>
    <div id="project-list" class="g-cards"><p class="g-empty">Loading…</p></div>
    <?php $modalId = 'project-modal'; $modalTitle = 'New project'; require __DIR__ . '/partials/modal-open.php'; ?>
        <form id="project-create" class="g-form">
            <label class="full">Name<input class="input" name="name" maxlength="120" required></label>
            <label class="full">Summary<input class="input" name="summary" maxlength="4000"></label>
            <p class="g-form-error" hidden></p>
            <div class="g-form-actions"><button type="button" class="btn" data-close>Cancel</button><button class="btn-primary" type="submit">Create project</button></div>
        </form>
    <?php require __DIR__ . '/partials/modal-close.php'; ?>
</main>
<?php require __DIR__ . '/partials/app-shell-close.php'; ?>
<?php require __DIR__ . '/partials/appearance-scripts.php'; ?>
<script src="/assets/js/lifedash-api.js?v=<?= e($assetVer) ?>"></script>
<script src="/assets/js/projects.js?v=<?= e($assetVer) ?>"></script>
</body>
</html>
