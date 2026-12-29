<?php
/** @var array<string, mixed> $user */
$pageTitle = 'Calls';
?>
<?php require __DIR__ . '/partials/head.php'; ?>
<body class="page glass-shell min-h-screen">
<?php require __DIR__ . '/partials/app-shell-open.php'; ?>
<main class="dash-main platform-page" id="calls-app">
    <header class="g-page-head">
        <div><h1 class="g-page-title">Calls</h1></div>
        <div class="g-head-actions">
            <button type="button" class="btn" data-modal-open="contact-modal">Add contact</button>
            <button type="button" class="btn-primary" data-modal-open="call-modal">Log a call</button>
        </div>
    </header>
    <p id="board-error" class="ld-error hidden" role="alert"></p>
    <div class="g-cols">
        <section class="g-panel w4" aria-labelledby="calls-return-title">
            <div class="g-panel-head"><h2 class="g-panel-title" id="calls-return-title">To call back</h2></div>
            <div class="g-home-list g-call-list" id="call-returns"><p class="g-empty">Loading…</p></div>
        </section>
        <section class="g-panel w2" aria-labelledby="calls-contacts-title">
            <div class="g-panel-head"><h2 class="g-panel-title" id="calls-contacts-title">Contacts</h2></div>
            <div class="g-panel-body">
                <form id="contact-find" role="search"><input class="input" name="q" type="search" aria-label="Find a contact" placeholder="Name, phone, email, or tag" maxlength="160"></form>
                <div class="g-home-list" id="contact-list"><p class="g-empty">Type at least 2 letters to find someone.</p></div>
            </div>
        </section>
        <section class="g-panel w6" aria-labelledby="calls-recent-title">
            <div class="g-panel-head"><h2 class="g-panel-title" id="calls-recent-title">Recent calls</h2></div>
            <div class="g-home-list g-call-list" id="call-list"><p class="g-empty">Loading…</p></div>
        </section>
    </div>
    <?php $modalId = 'call-modal'; $modalTitle = 'Log a call'; require __DIR__ . '/partials/modal-open.php'; ?>
        <form class="g-form" id="call-log">
            <label>To<input class="input" name="to_number" type="tel" maxlength="20"></label>
            <label>From<input class="input" name="from_number" type="tel" maxlength="20"></label>
            <label class="full">What it was about<input class="input" name="purpose" maxlength="240"></label>
            <label>How it ended<input class="input" name="outcome" maxlength="80"></label>
            <label>Length in seconds<input class="input" name="duration" type="number" min="0" max="86400"></label>
            <label class="full">Placed by<input class="input" name="placed_by" maxlength="80"></label>
            <label class="full">Summary<textarea class="input" name="summary" rows="3" maxlength="4000"></textarea></label>
            <p class="g-form-error" hidden></p>
            <div class="g-form-actions"><button type="button" class="btn" data-close>Cancel</button><button class="btn-primary" type="submit">Log call</button></div>
        </form>
    <?php require __DIR__ . '/partials/modal-close.php'; ?>
    <?php $modalId = 'contact-modal'; $modalTitle = 'Add contact'; require __DIR__ . '/partials/modal-open.php'; ?>
        <form class="g-form" id="contact-add">
            <label>Name<input class="input" name="name" required maxlength="160"></label>
            <label>Organization<input class="input" name="org" maxlength="160"></label>
            <label>Phones, comma separated<input class="input" name="phones" maxlength="200"></label>
            <label>Emails, comma separated<input class="input" name="emails" maxlength="300"></label>
            <label class="full">Tags, comma separated<input class="input" name="tags" maxlength="200"></label>
            <label class="full">Notes<textarea class="input" name="notes" rows="2" maxlength="4000"></textarea></label>
            <p class="g-form-error" hidden></p>
            <div class="g-form-actions"><button type="button" class="btn" data-close>Cancel</button><button class="btn-primary" type="submit">Save contact</button></div>
        </form>
    <?php require __DIR__ . '/partials/modal-close.php'; ?>
</main>
<?php require __DIR__ . '/partials/app-shell-close.php'; ?>
<?php require __DIR__ . '/partials/appearance-scripts.php'; ?>
<script src="/assets/js/lifedash-api.js?v=<?= e($assetVer) ?>"></script>
<script src="/assets/js/boards.js?v=<?= e($assetVer) ?>"></script>
</body>
</html>
