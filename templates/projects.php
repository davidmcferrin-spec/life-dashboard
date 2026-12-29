<?php
/** @var array<string, mixed> $user */
$pageTitle = 'Projects';
?>
<?php require __DIR__ . '/partials/head.php'; ?>
<body class="page glass-shell ld-shell-page min-h-screen">
<?php require __DIR__ . '/partials/app-shell-open.php'; ?>
<main class="project-page mx-auto px-4 py-8 space-y-4" id="projects-app" data-page="index">
    <?php $pageEyebrow = 'Work'; $pageHeading = 'Projects'; require __DIR__ . '/partials/page-heading.php'; ?>
    <p class="ld-page-lead">One page per project. Repos, vault pages, Dropbox paths, links, and tasks stay where they already live.</p>
    <p id="project-error" class="text-danger mono text-xs hidden" role="alert"></p>
    <form id="project-create" class="surface p-4 hub-form">
        <label class="flex-1 min-w-[12rem]">
            <span class="mono text-xs text-faint block mb-1">Name</span>
            <input class="input mono text-sm w-full" name="name" maxlength="120" required>
        </label>
        <label class="flex-1 min-w-[12rem]">
            <span class="mono text-xs text-faint block mb-1">Summary</span>
            <input class="input mono text-sm w-full" name="summary" maxlength="4000">
        </label>
        <button class="btn-primary text-sm" type="submit">Create</button>
    </form>
    <div id="project-list" class="project-grid"></div>
</main>
<?php require __DIR__ . '/partials/app-shell-close.php'; ?>
<?php require __DIR__ . '/partials/appearance-scripts.php'; ?>
<script src="/assets/js/lifedash-api.js?v=<?= e($assetVer) ?>"></script>
<script src="/assets/js/projects.js?v=<?= e($assetVer) ?>"></script>
</body>
</html>
