<?php
/** @var array<string, mixed> $user */
$pageTitle = 'Automations';
?>
<?php require __DIR__ . '/partials/head.php'; ?>
<body class="page glass-shell min-h-screen">
<?php require __DIR__ . '/partials/app-shell-open.php'; ?>
<main class="dash-main" id="rules-app" data-timezone="<?= e(\Dashboard\Support\Clock::fromConfig()->timezone()->getName()) ?>">
    <header class="g-page-head">
        <div><h1 class="g-page-title">Automations</h1><p class="g-page-sub" id="rules-count">Loading…</p></div>
        <div class="g-head-actions"><button type="button" class="btn-primary" id="rule-new">New automation</button></div>
    </header>
    <p id="rules-error" class="ld-error hidden" role="alert"></p>
    <section class="g-panel" id="asks" aria-labelledby="asks-title" hidden>
        <div class="g-panel-head"><h2 class="g-panel-title" id="asks-title">Waiting for your OK</h2></div>
        <div class="g-home-list" id="asks-list"></div>
    </section>
    <div class="g-cols">
        <section class="g-panel w4" aria-labelledby="rules-title">
            <div class="g-panel-head"><h2 class="g-panel-title" id="rules-title">What runs by itself</h2></div>
            <div class="g-home-list" id="rules-list"><p class="g-empty">Loading…</p></div>
        </section>
        <div class="w2 rules-side">
            <section class="g-panel" aria-labelledby="blocks-title">
                <div class="g-panel-head"><h2 class="g-panel-title" id="blocks-title">Blocks</h2><button type="button" class="btn" id="block-new">Add</button></div>
                <div class="g-home-list" id="blocks-list"></div>
            </section>
            <section class="g-panel" aria-labelledby="who-title">
                <div class="g-panel-head"><h2 class="g-panel-title" id="who-title">Where now</h2><button type="button" class="btn" id="source-open">Settings</button></div>
                <div class="g-home-list" id="who-list"></div>
            </section>
            <section class="g-panel" aria-labelledby="places-title">
                <div class="g-panel-head"><h2 class="g-panel-title" id="places-title">Places</h2><button type="button" class="btn" id="place-new">Add</button></div>
                <div class="g-home-list" id="places-list"></div>
            </section>
        </div>
    </div>
    <section class="g-panel" aria-labelledby="runs-title">
        <div class="g-panel-head"><h2 class="g-panel-title" id="runs-title">What ran</h2></div>
        <div class="g-home-list" id="runs-list"></div>
    </section>

    <?php $modalId = 'rule-modal'; $modalTitle = 'New automation'; require __DIR__ . '/partials/modal-open.php'; ?>
        <form id="rule-form" class="g-form" novalidate>
            <label class="full">Name<input class="input" name="name" maxlength="80"></label>
            <label class="full" data-block>What it is for<input class="input" name="about" maxlength="300"></label>
            <p class="full g-row-note" id="rule-problems"></p>
            <div class="full auto-editor" id="rule-editor"></div>
            <label class="full check" data-rule><input type="checkbox" name="on_phone"> Show in the phone app, to run it by hand or from a widget</label>
            <details class="full auto-more" data-rule>
                <summary>More</summary>
                <div class="auto-fields">
                    <label>If it is set off while it still runs<select class="input" name="again"><option value="skip">Let the first one finish</option><option value="restart">Stop it and start again</option></select></label>
                    <label>Rest after it ran<select class="input" name="cooldown_minutes"><option value="">Picked for you</option><option value="0">None</option><option value="5">5 minutes</option><option value="10">10 minutes</option><option value="30">30 minutes</option><option value="60">60 minutes</option></select></label>
                    <label>Wait for my answer<select class="input" name="ask_minutes"><option value="5">5 minutes</option><option value="15">15 minutes</option><option value="60">1 hour</option><option value="240">4 hours</option><option value="1440">1 day</option></select></label>
                    <label class="check"><input type="checkbox" name="new_hook"> Make a new web address. The old one stops working</label>
                </div>
            </details>
            <ol class="full auto-test" id="rule-test" aria-live="polite"></ol>
            <p class="g-form-error" role="alert" hidden></p>
            <div class="g-form-actions"><button type="button" class="btn-danger" id="rule-delete">Delete</button><button type="button" class="btn" id="rule-try">Try it</button><button type="button" class="btn" data-close>Cancel</button><button class="btn-primary" type="submit">Save</button></div>
        </form>
    <?php require __DIR__ . '/partials/modal-close.php'; ?>

    <?php $modalId = 'hook-modal'; $modalTitle = 'Its web address'; require __DIR__ . '/partials/modal-open.php'; ?>
        <div class="g-form">
            <p class="full g-row-note">Copy it now. It is a password, so it is not shown again. Call it with POST, or open it in a browser and press Run it. What you send as JSON can be used in the steps as {trigger.data.name}.</p>
            <label class="full">Address<input class="input" id="hook-address" readonly></label>
            <div class="g-form-actions"><button type="button" class="btn" id="hook-copy">Copy</button><button type="button" class="btn-primary" data-close>Done</button></div>
        </div>
    <?php require __DIR__ . '/partials/modal-close.php'; ?>

    <?php $modalId = 'place-modal'; $modalTitle = 'Add place'; require __DIR__ . '/partials/modal-open.php'; ?>
        <form id="place-form" class="g-form" novalidate>
            <label>Name<input class="input" name="name" maxlength="80"></label>
            <label>Kind<select class="input" name="kind"><option value="home">Home</option><option value="office">Office</option><option value="other">Other</option></select></label>
            <label class="full">Where<input class="input" name="where" maxlength="2000" autocomplete="off" list="city-list" placeholder="A city, a map link, or 34.73, -86.58"></label>
            <label class="check full"><input type="checkbox" name="here"> Use where my phone was last</label>
            <label class="full">Counts as there within
                <select class="input" name="radius_m"></select>
            </label>
            <p class="full g-row-note">Places can sit inside each other. At home you are also in the city around it.</p>
            <datalist id="city-list"></datalist>
            <p class="g-form-error" role="alert" hidden></p>
            <div class="g-form-actions"><button type="button" class="btn-danger" id="place-delete">Delete</button><button type="button" class="btn" data-close>Cancel</button><button class="btn-primary" type="submit">Save</button></div>
        </form>
    <?php require __DIR__ . '/partials/modal-close.php'; ?>

    <?php $modalId = 'source-modal'; $modalTitle = 'Location settings'; require __DIR__ . '/partials/modal-open.php'; ?>
        <form id="source-form" class="g-form" novalidate>
            <p class="full g-row-note">The phone app sends your location about once an hour when you turn that on in the app. Home Assistant is heard at once, so automations act sooner with it.</p>
            <label class="full" data-admin>Me, in Home Assistant<select class="input" name="person_entity"></select></label>
            <label class="full" data-admin>The car, in Home Assistant<select class="input" name="car_entity"></select></label>
            <label class="full">Keep location history for
                <select class="input" name="keep_days"><option value="30">30 days</option><option value="365">1 year</option><option value="730">2 years</option><option value="1825">5 years</option><option value="0">Always</option></select>
            </label>
            <p class="g-form-error" role="alert" hidden></p>
            <div class="g-form-actions"><button type="button" class="btn-danger" id="source-forget">Delete location history</button><button type="button" class="btn" data-close>Cancel</button><button class="btn-primary" type="submit">Save</button></div>
        </form>
    <?php require __DIR__ . '/partials/modal-close.php'; ?>
</main>
<?php require __DIR__ . '/partials/app-shell-close.php'; ?>
<?php require __DIR__ . '/partials/appearance-scripts.php'; ?>
<script src="/assets/js/lifedash-api.js?v=<?= e($assetVer) ?>"></script>
<script src="/assets/js/automation-editor.js?v=<?= e($assetVer) ?>"></script>
<script src="/assets/js/automations.js?v=<?= e($assetVer) ?>"></script>
</body>
</html>
