<?php
/** @var array<string, mixed> $user */

$pageTitle = 'Calendar';
?>
<?php require __DIR__ . '/partials/head.php'; ?>
<body class="page glass-shell min-h-screen">
<?php require __DIR__ . '/partials/app-shell-open.php'; ?>
<main class="dash-main" id="calendar-app">
    <header class="g-page-head">
        <div><h1 class="g-page-title">Calendar</h1><p class="g-page-sub" id="cal-range">Loading…</p></div>
        <div class="g-head-actions">
            <button type="button" class="btn" id="cal-back">Earlier</button>
            <button type="button" class="btn" id="cal-today">Today</button>
            <button type="button" class="btn" id="cal-next">Later</button>
            <button type="button" class="btn-primary" id="cal-manage">Calendars</button>
        </div>
    </header>
    <p id="cal-error" class="ld-error hidden" role="alert"></p>
    <div class="cal-legend" id="cal-legend"></div>
    <section class="g-panel" aria-label="Events"><div id="cal-days"></div></section>

    <?php $modalId = 'cal-modal'; $modalTitle = 'Calendars'; require __DIR__ . '/partials/modal-open.php'; ?>
        <div class="g-home-list" id="cal-sources"></div>
        <form id="cal-form" class="g-form" novalidate>
            <h3 class="full" id="cal-form-title">Add a calendar</h3>
            <label class="full">iCal address<input class="input" name="url" type="text" inputmode="url" autocomplete="off" spellcheck="false" placeholder="https://… or webcal://…"></label>
            <p class="full g-row-note" id="cal-url-note">In Google Calendar: Settings, the calendar, then Secret address in iCal format. In Outlook: Shared calendars, Publish, then the ICS link. In iCloud: share as a public calendar. It is read only here, and the address is kept encrypted.</p>
            <label>Name<input class="input" name="name" maxlength="80" autocomplete="off"></label>
            <label>Color<select class="input" name="color"></select></label>
            <label class="check full"><input type="checkbox" name="show_home"> Show it in Coming up on Home</label>
            <label class="check full"><input type="checkbox" name="enabled"> Keep it up to date</label>
            <p class="g-form-error" role="alert" hidden></p>
            <div class="g-form-actions"><button type="button" class="btn-danger" id="cal-delete">Remove</button><button type="button" class="btn" id="cal-cancel">Cancel</button><button class="btn-primary" type="submit">Save</button></div>
        </form>
    <?php require __DIR__ . '/partials/modal-close.php'; ?>
</main>
<?php require __DIR__ . '/partials/app-shell-close.php'; ?>
<?php require __DIR__ . '/partials/appearance-scripts.php'; ?>
<script src="/assets/js/lifedash-api.js?v=<?= e($assetVer) ?>"></script>
<script src="/assets/js/calendar.js?v=<?= e($assetVer) ?>"></script>
</body>
</html>
