<?php
/** @var array<string, mixed> $user */

$pageTitle = 'Alerts';
?>
<?php require __DIR__ . '/partials/head.php'; ?>
<body class="page glass-shell min-h-screen">
<?php require __DIR__ . '/partials/app-shell-open.php'; ?>
<main class="dash-main" id="alerts-app">
    <header class="g-page-head">
        <div><h1 class="g-page-title">Alerts</h1><p class="g-page-sub" id="alerts-count">Loading…</p></div>
        <div class="g-head-actions">
            <button type="button" class="btn" id="alerts-check">Check now</button>
            <button type="button" class="btn-primary" id="alerts-new">New alert</button>
        </div>
    </header>
    <p id="alerts-error" class="ld-error hidden" role="alert"></p>
    <section class="g-panel"><div class="g-home-list" id="alerts-list"></div></section>
    <section class="g-panel" aria-labelledby="phone-title">
        <header class="g-panel-head"><h2 class="g-panel-title" id="phone-title">Where each one goes</h2>
            <button type="button" class="btn push-open" id="push-open"<?= (int) ($user['is_admin'] ?? 0) === 1 ? '' : ' hidden' ?>>Faster alerts</button>
            <label class="phone-all"><input type="checkbox" id="phone-all" disabled> Alerts on the phone</label></header>
        <div class="g-home-list" id="phone-list"><p class="g-empty">Loading…</p></div>
    </section>
    <p class="g-page-sub">Web is the bell on the dashboard. Pod says it out loud on the voice pod, and quiet hours on the pod hold it unless the phone is set to pop up. Checked every 5 minutes. The phone app looks about every 10 minutes, or hears at once when that is on in its settings.</p>

    <?php $modalId = 'alert-modal'; $modalTitle = 'Alert'; require __DIR__ . '/partials/modal-open.php'; ?>
        <form id="alert-form" class="g-form" novalidate>
            <label class="full">Watch<select class="input" name="reading" required></select></label>
            <p class="full g-row-note" id="alert-now" aria-live="polite"></p>
            <label>When it<select class="input" name="test"></select></label>
            <label data-for="above below"><span id="alert-limit">Limit</span><input class="input" name="threshold" type="number" step="any" inputmode="decimal"></label>
            <label data-for="unit">Unit<select class="input" name="unit"><option value="°F">°F</option><option value="°C">°C</option></select></label>
            <label data-for="is">State<select class="input" name="want"></select></label>
            <label>For at least
                <select class="input" name="for_minutes">
                    <option value="0">Tell me at once</option><option value="10">10 minutes</option><option value="30">30 minutes</option><option value="60">1 hour</option><option value="240">4 hours</option>
                </select>
            </label>
            <label>Remind me
                <select class="input" name="repeat_minutes">
                    <option value="0">Only once</option><option value="60">Every hour</option><option value="240">Every 4 hours</option><option value="1440">Every day</option>
                </select>
            </label>
            <label class="full">Name<input class="input" name="name" maxlength="80" placeholder="Written from the rule when blank"></label>
            <label class="check full"><input type="checkbox" name="web"> Show it on the dashboard</label>
            <label class="check full"><input type="checkbox" name="pod"> Say it on the voice pod</label>
            <label class="check full"><input type="checkbox" name="phone"> Send it to the phone</label>
            <label class="check full"><input type="checkbox" name="urgent"> Urgent, so it also pops up on the phone's screen</label>
            <label class="check full"><input type="checkbox" name="tell_clear"> Tell me when it is back to normal</label>
            <p class="g-form-error" role="alert" hidden></p>
            <div class="g-form-actions"><button type="button" class="btn-danger" id="alert-delete">Delete</button><button type="button" class="btn" data-close>Cancel</button><button class="btn-primary" type="submit">Save</button></div>
        </form>
    <?php require __DIR__ . '/partials/modal-close.php'; ?>

    <?php $modalId = 'push-modal'; $modalTitle = 'Faster urgent alerts'; require __DIR__ . '/partials/modal-open.php'; ?>
        <form id="push-form" class="g-form" novalidate>
            <p class="full g-row-note">The phone app looks about every 10 minutes, or hears at once when Alerts at once is on in its settings. The dashboard can also push an alert that cannot wait, such as a freezer, through your own ntfy server and the ntfy app. Only alerts set to pop up on the phone are sent.</p>
            <label class="full">Server<input class="input" name="url" maxlength="300" autocomplete="off" placeholder="https://ntfy.example.com"></label>
            <label>Topic<input class="input" name="topic" maxlength="64" autocomplete="off"></label>
            <label>Access token<input class="input" name="token" type="password" maxlength="200" autocomplete="off"></label>
            <label class="check full"><input type="checkbox" name="details"> Send what the alert says. Off sends only that there is one</label>
            <label class="check full"><input type="checkbox" name="enabled"> Push urgent alerts</label>
            <p class="full g-row-note">On a public server, anyone who knows the topic can read it. Use your own, with a token.</p>
            <p class="g-form-error" role="alert" hidden></p>
            <div class="g-form-actions"><button type="button" class="btn" id="push-test">Save and test</button><button type="button" class="btn" data-close>Cancel</button><button class="btn-primary" type="submit">Save</button></div>
        </form>
    <?php require __DIR__ . '/partials/modal-close.php'; ?>
</main>
<?php require __DIR__ . '/partials/app-shell-close.php'; ?>
<?php require __DIR__ . '/partials/appearance-scripts.php'; ?>
<script src="/assets/js/lifedash-api.js?v=<?= e($assetVer) ?>"></script>
<script src="/assets/js/alerts.js?v=<?= e($assetVer) ?>"></script>
</body>
</html>
