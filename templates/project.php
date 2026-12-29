<?php
/** @var array<string, mixed> $user */
/** @var string $projectSlug */
$pageTitle = 'Project';
$slug = isset($projectSlug) ? (string) $projectSlug : '';
?>
<?php require __DIR__ . '/partials/head.php'; ?>
<body class="page glass-shell min-h-screen">
<?php require __DIR__ . '/partials/app-shell-open.php'; ?>
<main class="dash-main" id="projects-app" data-page="hub" data-slug="<?= e($slug) ?>">
    <header class="g-page-head">
        <div><h1 class="g-page-title" id="project-heading">Project</h1><p id="project-summary" class="g-page-sub"></p></div>
        <div class="g-head-actions">
            <button type="button" class="btn" id="project-delete">Delete</button>
            <button type="button" class="btn" data-modal-open="project-edit-modal">Edit</button>
            <a class="btn" id="project-board" href="/todos?view=board">Task board</a>
            <button type="button" class="btn-primary" data-modal-open="project-link-modal">Add link</button>
        </div>
    </header>
    <p id="project-error" class="ld-error hidden" role="alert"></p>
    <div id="project-hub" class="g-cols"><p class="g-empty">Loading…</p></div>
    <?php $modalId = 'project-edit-modal'; $modalTitle = 'Edit project'; require __DIR__ . '/partials/modal-open.php'; ?>
        <form id="project-edit-form" class="g-form">
            <label class="full">Name<input class="input" name="name" maxlength="120" required></label>
            <label class="full">Summary<input class="input" name="summary" maxlength="4000"></label>
            <p class="g-form-error" hidden></p>
            <div class="g-form-actions"><button type="button" class="btn" data-close>Cancel</button><button class="btn-primary" type="submit">Save project</button></div>
        </form>
    <?php require __DIR__ . '/partials/modal-close.php'; ?>
    <?php $modalId = 'project-link-modal'; $modalTitle = 'Add a link'; require __DIR__ . '/partials/modal-open.php'; ?>
        <form id="project-link-form" class="g-form">
            <label>Kind
                <select class="input" name="kind" id="project-link-kind">
                    <option value="github">GitHub</option>
                    <option value="vault">Vault page</option>
                    <option value="dropbox">Dropbox path</option>
                    <option value="link">Link</option>
                    <option value="snippet">Snippet</option>
                </select>
            </label>
            <label>Label<input class="input" name="label" maxlength="200"></label>
            <label class="full" id="project-link-target-wrap"><span id="project-link-target-label">Repository</span><input class="input" name="target" id="project-link-target" maxlength="500"></label>
            <label id="project-link-ref-wrap" class="full hidden">Vault page number, when two pages share a title<input class="input" name="ref_id" inputmode="numeric"></label>
            <p class="g-form-error" hidden></p>
            <div class="g-form-actions"><button type="button" class="btn" data-close>Cancel</button><button class="btn-primary" type="submit">Add link</button></div>
        </form>
    <?php require __DIR__ . '/partials/modal-close.php'; ?>
</main>
<?php require __DIR__ . '/partials/app-shell-close.php'; ?>
<?php require __DIR__ . '/partials/appearance-scripts.php'; ?>
<script src="/assets/js/lifedash-api.js?v=<?= e($assetVer) ?>"></script>
<script src="/assets/js/projects.js?v=<?= e($assetVer) ?>"></script>
</body>
</html>
