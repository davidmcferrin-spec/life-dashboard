<?php
/** @var array<string, mixed> $user */
$pageTitle = 'Rules';
?>
<?php require __DIR__ . '/partials/head.php'; ?>
<body class="page glass-shell min-h-screen">
<?php require __DIR__ . '/partials/app-shell-open.php'; ?>
<main class="dash-main" id="rules-app" data-timezone="<?= e(\Dashboard\Support\Clock::fromConfig()->timezone()->getName()) ?>">
    <header class="g-page-head">
        <div><h1 class="g-page-title">Rules</h1><p class="g-page-sub" id="rules-count">Loading…</p></div>
        <div class="g-head-actions"><button type="button" class="btn-primary" id="rule-new">New rule</button></div>
    </header>
    <p id="rules-error" class="ld-error hidden" role="alert"></p>
    <div class="g-cols">
        <section class="g-panel w4" aria-labelledby="rules-title">
            <div class="g-panel-head"><h2 class="g-panel-title" id="rules-title">When this, do that</h2></div>
            <div class="g-home-list" id="rules-list"><p class="g-empty">Loading…</p></div>
        </section>
        <div class="w2 rules-side">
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

    <?php $modalId = 'rule-modal'; $modalTitle = 'New rule'; require __DIR__ . '/partials/modal-open.php'; ?>
        <form id="rule-form" class="g-form" novalidate>
            <h3 class="full">When</h3>
            <label class="full">What happens
                <select class="input" name="kind">
                    <option value="me arrive">I arrive at</option><option value="me leave">I leave</option>
                    <option value="car arrive">The car arrives at</option><option value="car leave">The car leaves</option>
                    <option value="time">It is a time of day</option>
                    <option value="state">A room or sensor changes</option>
                    <option value="alert_on">An alert starts</option><option value="alert_off">An alert is over</option>
                </select>
            </label>
            <label class="full" data-for="place">Place<select class="input" name="place_id"></select></label>
            <label class="full" data-for="alert">Alert<select class="input" name="alert_id"></select></label>
            <label data-for="state">Home Assistant sensor<select class="input" name="sensor"></select></label>
            <label data-for="state">Changes to<select class="input" name="sensor_is"></select></label>
            <label class="full" data-for="time">Time<input class="input" type="time" name="at"></label>
            <label class="full" data-for="time">Days
                <select class="input" name="trigger_days"></select>
            </label>
            <label class="full" data-for="wait">Wait first
                <select class="input" name="wait_minutes"><option value="0">No, act at once</option><option value="5">5 minutes</option><option value="10">10 minutes</option><option value="30">30 minutes</option><option value="60">1 hour</option></select>
            </label>

            <h3 class="full">Only if</h3>
            <label>I am<select class="input" name="where_me"></select></label>
            <label>The car is<select class="input" name="where_car"></select></label>
            <label id="if-sensor">This room or sensor<select class="input" name="if_sensor"></select></label>
            <label id="if-is">Is<select class="input" name="if_is"></select></label>
            <label data-for="window">After<input class="input" type="time" name="after"></label>
            <label data-for="window">Before<input class="input" type="time" name="before"></label>
            <label class="full" data-for="window">Days<select class="input" name="days"></select></label>

            <h3 class="full">Do</h3>
            <div class="full rule-actions" id="rule-actions"></div>
            <div class="full"><button type="button" class="btn" id="action-add">Add another</button></div>

            <label class="full">Name<input class="input" name="name" maxlength="80" placeholder="Written from the rule when blank"></label>
            <p class="g-form-error" role="alert" hidden></p>
            <div class="g-form-actions"><button type="button" class="btn-danger" id="rule-delete">Delete</button><button type="button" class="btn" data-close>Cancel</button><button class="btn-primary" type="submit">Save</button></div>
        </form>
    <?php require __DIR__ . '/partials/modal-close.php'; ?>

    <?php $modalId = 'place-modal'; $modalTitle = 'Add place'; require __DIR__ . '/partials/modal-open.php'; ?>
        <form id="place-form" class="g-form" novalidate>
            <label>Name<input class="input" name="name" maxlength="80"></label>
            <label>Kind<select class="input" name="kind"><option value="home">Home</option><option value="office">Office</option><option value="other">Other</option></select></label>
            <label class="full">Where<input class="input" name="where" maxlength="2000" autocomplete="off" placeholder="A map link, or 34.73, -86.58"></label>
            <label class="check full"><input type="checkbox" name="here"> Use where my phone was last</label>
            <label class="full">Counts as there within
                <select class="input" name="radius_m"><option value="100">100 meters</option><option value="200">200 meters</option><option value="400">400 meters</option><option value="1000">1 kilometer</option><option value="3000">3 kilometers</option></select>
            </label>
            <p class="g-form-error" role="alert" hidden></p>
            <div class="g-form-actions"><button type="button" class="btn-danger" id="place-delete">Delete</button><button type="button" class="btn" data-close>Cancel</button><button class="btn-primary" type="submit">Save</button></div>
        </form>
    <?php require __DIR__ . '/partials/modal-close.php'; ?>

    <?php $modalId = 'source-modal'; $modalTitle = 'Location settings'; require __DIR__ . '/partials/modal-open.php'; ?>
        <form id="source-form" class="g-form" novalidate>
            <p class="full g-row-note">The phone app sends your location about once an hour when you turn that on in the app. Home Assistant is read every 2 minutes, so rules act sooner with it.</p>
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
<script src="/assets/js/automations.js?v=<?= e($assetVer) ?>"></script>
</body>
</html>
