<?php
/** @var array<string, mixed> $user */
/** @var string $projectSlug */
$pageTitle = 'Project';
$slug = isset($projectSlug) ? (string) $projectSlug : '';
?>
<?php require __DIR__ . '/partials/head.php'; ?>
<body class="page glass-shell ld-shell-page min-h-screen">
<?php require __DIR__ . '/partials/app-shell-open.php'; ?>
<main class="project-page mx-auto px-4 py-8 space-y-4" id="projects-app" data-page="hub" data-slug="<?= e($slug) ?>">
    <?php $pageEyebrow = 'Work'; $pageHeading = 'Project'; $pageHeadingId = 'project-heading'; require __DIR__ . '/partials/page-heading.php'; ?>
    <p id="project-summary" class="ld-page-lead"></p>
    <p id="project-error" class="text-danger mono text-xs hidden" role="alert"></p>
    <div class="project-actions">
        <a class="btn-primary text-sm" id="project-board" href="/todos?view=board">Board</a>
        <button type="button" class="seg-btn" id="project-edit">Edit</button>
        <button type="button" class="seg-btn" id="project-delete">Delete</button>
    </div>
    <form id="project-edit-form" class="surface p-4 hub-form hidden">
        <label class="flex-1 min-w-[12rem]">
            <span class="mono text-xs text-faint block mb-1">Name</span>
            <input class="input mono text-sm w-full" name="name" maxlength="120" required>
        </label>
        <label class="flex-[2] min-w-[12rem]">
            <span class="mono text-xs text-faint block mb-1">Summary</span>
            <input class="input mono text-sm w-full" name="summary" maxlength="4000">
        </label>
        <button class="btn-primary text-sm" type="submit">Save</button>
    </form>
    <div id="project-hub" class="hub-grid"></div>
    <form id="project-link-form" class="surface p-4 hub-form">
        <p class="mono text-xs text-faint">Add a pointer</p>
        <label>
            <span class="mono text-xs text-faint block mb-1">Kind</span>
            <select class="input mono text-sm" name="kind" id="project-link-kind">
                <option value="github">GitHub</option>
                <option value="vault">Vault page</option>
                <option value="dropbox">Dropbox path</option>
                <option value="link">Link</option>
                <option value="snippet">Snippet</option>
            </select>
        </label>
        <label class="flex-1 min-w-[10rem]">
            <span class="mono text-xs text-faint block mb-1">Label</span>
            <input class="input mono text-sm w-full" name="label" maxlength="200">
        </label>
        <label class="flex-[2] min-w-[12rem]" id="project-link-target-wrap">
            <span class="mono text-xs text-faint block mb-1" id="project-link-target-label">Repository</span>
            <input class="input mono text-sm w-full" name="target" id="project-link-target" maxlength="500">
        </label>
        <label id="project-link-ref-wrap" class="hidden">
            <span class="mono text-xs text-faint block mb-1">Page id</span>
            <input class="input mono text-sm" name="ref_id" inputmode="numeric">
        </label>
        <button class="btn-primary text-sm" type="submit">Add</button>
    </form>
</main>
<?php require __DIR__ . '/partials/app-shell-close.php'; ?>
<?php require __DIR__ . '/partials/appearance-scripts.php'; ?>
<script src="/assets/js/lifedash-api.js?v=<?= e($assetVer) ?>"></script>
<script src="/assets/js/projects.js?v=<?= e($assetVer) ?>"></script>
</body>
</html>
