<?php
/** @var array<string, mixed> $user */

$pageTitle = 'Documents';
?>
<?php require __DIR__ . '/partials/head.php'; ?>
<body class="page glass-shell min-h-screen">
<?php require __DIR__ . '/partials/app-shell-open.php'; ?>
<main class="dash-main" id="documents-app">
    <header class="g-page-head">
        <div><h1 class="g-page-title">Documents</h1><p class="g-page-sub" id="doc-count">Loading…</p></div>
        <div class="g-head-actions">
            <label class="doc-filter"><select class="input" id="doc-kind" aria-label="Kind"><option value="">Every kind</option></select></label>
            <button type="button" class="btn-primary" id="doc-new">Add document</button>
        </div>
    </header>
    <p id="doc-error" class="ld-error hidden" role="alert"></p>
    <div id="doc-groups"></div>
    <p class="g-page-sub">Reminders come on the day you set, 7 days before, and that day. Where they go is picked on <a href="/alerts">Alerts</a>. This keeps dates and where a paper is, not the file or its number.</p>

    <?php $modalId = 'doc-modal'; $modalTitle = 'Document'; require __DIR__ . '/partials/modal-open.php'; ?>
        <form id="doc-form" class="g-form" novalidate>
            <label>Name<input class="input" name="name" maxlength="160" autocomplete="off" placeholder="Passport" required></label>
            <label>Kind<select class="input" name="kind"></select></label>
            <label>Issued or bought<input class="input" type="date" name="issued_on"></label>
            <label>Expires<input class="input" type="date" name="expires_on"></label>
            <label>First reminder
                <select class="input" name="remind_days">
                    <option value="0">That day</option><option value="7">7 days before</option><option value="14">14 days before</option><option value="30">30 days before</option><option value="60">60 days before</option><option value="90">90 days before</option><option value="180">180 days before</option>
                </select>
            </label>
            <label>Whose it is<input class="input" name="owner" maxlength="80" autocomplete="off"></label>
            <label class="full">Where it is kept<input class="input" name="place" maxlength="200" autocomplete="off" placeholder="Safe, top shelf"></label>
            <label class="full">Link to the file<input class="input" name="link" maxlength="500" autocomplete="off" placeholder="https://… in Paperless, Dropbox, or Drive"></label>
            <label class="full">Notes<textarea class="input" name="notes" rows="3" maxlength="4000"></textarea></label>
            <p class="g-form-error" role="alert" hidden></p>
            <div class="g-form-actions"><button type="button" class="btn-danger" id="doc-delete">Delete</button><button type="button" class="btn" data-close>Cancel</button><button class="btn-primary" type="submit">Save</button></div>
        </form>
    <?php require __DIR__ . '/partials/modal-close.php'; ?>
</main>
<?php require __DIR__ . '/partials/app-shell-close.php'; ?>
<?php require __DIR__ . '/partials/appearance-scripts.php'; ?>
<script src="/assets/js/lifedash-api.js?v=<?= e($assetVer) ?>"></script>
<script src="/assets/js/documents.js?v=<?= e($assetVer) ?>"></script>
</body>
</html>
