<?php
/** @var array<string, mixed> $user */
/** @var \Dashboard\DB\Database $db */
$pageTitle = 'Videos';
$videoChannel = (string) \Dashboard\Settings\ToolPrefs::read($db, (int) ($user['id'] ?? 0), 'videos')['channel'];
?>
<?php require __DIR__ . '/partials/head.php'; ?>
<body class="page glass-shell min-h-screen">
<?php require __DIR__ . '/partials/app-shell-open.php'; ?>
<main class="dash-main platform-page" id="videos-app">
    <header class="g-page-head">
        <div><h1 class="g-page-title">Videos</h1></div>
        <div class="g-head-actions"><button type="button" class="btn-primary" data-modal-open="video-modal">New video</button></div>
    </header>
    <p id="board-error" class="ld-error hidden" role="alert"></p>
    <div class="board-columns" id="video-board"><p class="g-empty">Loading…</p></div>
    <?php $modalId = 'video-modal'; $modalTitle = 'New video'; require __DIR__ . '/partials/modal-open.php'; ?>
        <form class="g-form" id="video-add">
            <input type="hidden" name="id">
            <label class="full">Title<input class="input" name="title" required maxlength="200"></label>
            <label>Channel<input class="input" name="channel" required maxlength="120" value="<?= e($videoChannel) ?>"></label>
            <label>Status
                <select class="input" name="status">
                    <option value="idea">Idea</option>
                    <option value="scripted">Scripted</option>
                    <option value="voiced">Voiced</option>
                    <option value="edited">Edited</option>
                    <option value="scheduled">Scheduled</option>
                    <option value="published">Published</option>
                </select>
            </label>
            <label>Target date<input class="input" name="target_date" type="date"></label>
            <label>Tags, comma separated<input class="input" name="tags" maxlength="200"></label>
            <label class="full">Publish link<input class="input" name="publish_url" type="url" maxlength="500"></label>
            <label class="full">Notes<textarea class="input" name="notes" rows="2" maxlength="8000"></textarea></label>
            <p class="g-form-error" hidden></p>
            <div class="g-form-actions"><button type="button" class="btn" data-close>Cancel</button><button class="btn-primary" type="submit">Save video</button></div>
        </form>
    <?php require __DIR__ . '/partials/modal-close.php'; ?>
</main>
<?php require __DIR__ . '/partials/app-shell-close.php'; ?>
<?php require __DIR__ . '/partials/appearance-scripts.php'; ?>
<script src="/assets/js/lifedash-api.js?v=<?= e($assetVer) ?>"></script>
<script src="/assets/js/boards.js?v=<?= e($assetVer) ?>"></script>
</body>
</html>
