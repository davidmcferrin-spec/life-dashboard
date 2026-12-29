<?php
/** @var array<string, mixed> $user */
/** @var \Dashboard\DB\Database $db */
$pageTitle = 'Handoffs';
$handoffFinished = !empty(\Dashboard\Settings\ToolPrefs::read($db, (int) ($user['id'] ?? 0), 'handoffs')['show_finished']);
?>
<?php require __DIR__ . '/partials/head.php'; ?>
<body class="page glass-shell min-h-screen">
<?php require __DIR__ . '/partials/app-shell-open.php'; ?>
<main class="dash-main platform-page" id="handoffs-app" data-finished="<?= $handoffFinished ? '1' : '0' ?>">
    <header class="g-page-head">
        <div><h1 class="g-page-title">Handoffs</h1><p class="g-page-sub">Work passed between you and your bots.</p></div>
        <div class="g-head-actions">
            <form class="g-filter" id="handoff-filters">
                <select class="input" id="handoff-agent" name="agent" aria-label="Agent">
                    <option value="">Every agent</option>
                    <option value="__anyone__">Anyone</option>
                </select>
                <input class="input" id="handoff-tag" name="tag" type="search" maxlength="32" aria-label="Tag" placeholder="Tag">
            </form>
            <button type="button" class="btn-primary" data-modal-open="handoff-modal">New handoff</button>
        </div>
    </header>
    <p id="handoff-error" class="ld-error hidden" role="alert"></p>
    <div class="board-columns" id="handoff-board"><p class="g-empty">Loading…</p></div>
    <?php $modalId = 'handoff-modal'; $modalTitle = 'New handoff'; require __DIR__ . '/partials/modal-open.php'; ?>
        <form class="g-form" id="handoff-create">
            <label class="full">Title<input class="input" name="title" required maxlength="200"></label>
            <label class="full">Details<textarea class="input" name="body" rows="4" maxlength="20000"></textarea></label>
            <label>For<input class="input" name="to_agent" placeholder="Anyone" maxlength="60" list="handoff-agents"></label>
            <datalist id="handoff-agents"></datalist>
            <label>Priority
                <select class="input" name="priority">
                    <option value="normal">Normal</option>
                    <option value="high">High</option>
                    <option value="low">Low</option>
                </select>
            </label>
            <label>Due<input class="input" name="due_at" type="datetime-local"></label>
            <label>Tags, comma separated<input class="input" name="tags" maxlength="200"></label>
            <label class="full">Vault page numbers, comma separated<input class="input" name="pages" maxlength="200"></label>
            <label class="full">Links, one per line<textarea class="input" name="urls" rows="2"></textarea></label>
            <p class="g-form-error" hidden></p>
            <div class="g-form-actions"><button type="button" class="btn" data-close>Cancel</button><button class="btn-primary" type="submit">Create handoff</button></div>
        </form>
    <?php require __DIR__ . '/partials/modal-close.php'; ?>
    <?php $modalId = 'handoff-detail-modal'; $modalTitle = 'Handoff'; require __DIR__ . '/partials/modal-open.php'; ?>
        <div class="handoff-detail" id="handoff-detail"></div>
        <p class="g-form-error" hidden></p>
    <?php require __DIR__ . '/partials/modal-close.php'; ?>
</main>
<?php require __DIR__ . '/partials/app-shell-close.php'; ?>
<?php require __DIR__ . '/partials/appearance-scripts.php'; ?>
<script src="/assets/js/lifedash-api.js?v=<?= e($assetVer) ?>"></script>
<script src="/assets/js/handoffs.js?v=<?= e($assetVer) ?>"></script>
</body>
</html>
