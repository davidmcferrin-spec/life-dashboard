<?php
/** @var array<string, mixed> $user */
$pageTitle = 'Fitness';
?>
<?php require __DIR__ . '/partials/head.php'; ?>
<body class="page min-h-screen">
<?php require __DIR__ . '/partials/app-shell-open.php'; ?>
<main class="dash-main mx-auto py-6 platform-page" id="fitness-app">
    <?php $pageEyebrow = 'Challenge'; $pageHeading = 'Fitness'; require __DIR__ . '/partials/page-heading.php'; ?>
    <p class="platform-lead">Today's session, the 30-day grid, and the plan Jim can coach from. Missing health numbers stay blank.</p>
    <div id="fitness-error-dialog" class="settings-flash-dialog hidden" role="alertdialog" aria-modal="true" aria-labelledby="fitness-error-title" hidden>
        <button type="button" class="settings-flash-backdrop" data-fitness-dismiss aria-label="Dismiss"></button>
        <div class="settings-flash-panel">
            <h2 id="fitness-error-title" class="settings-flash-title">Error</h2>
            <p id="fitness-error-text" class="settings-flash-text"></p>
            <div class="settings-flash-actions">
                <button type="button" class="btn-primary text-sm" data-fitness-dismiss>OK</button>
            </div>
        </div>
    </div>
    <p id="fitness-error" class="ld-error hidden" role="alert"></p>
    <section class="platform-card" id="fitness-today"></section>
    <form class="platform-card platform-form" id="fitness-log-form">
        <p class="platform-kicker">Log today</p>
        <label class="platform-meta">Move
            <select class="input" name="move"><option value="unknown">Unknown</option><option value="yes">Yes</option><option value="no">No</option></select>
        </label>
        <label class="platform-meta">Fuel
            <select class="input" name="fuel"><option value="unknown">Unknown</option><option value="yes">Yes</option><option value="no">No</option></select>
        </label>
        <label class="platform-meta">Recover
            <select class="input" name="recover"><option value="unknown">Unknown</option><option value="yes">Yes</option><option value="no">No</option></select>
        </label>
        <label class="platform-meta">Protein grams
            <input class="input" name="protein_g" type="number" min="0" step="1">
        </label>
        <label class="platform-meta">Notes
            <input class="input" name="notes" maxlength="500">
        </label>
        <button class="btn-primary" type="submit">Save day</button>
    </form>
    <section class="platform-card" id="fitness-grid"></section>
    <section class="platform-card" id="fitness-program"></section>
    <section class="platform-card" id="fitness-benchmarks"></section>
    <section class="platform-card" id="fitness-trends"></section>
    <form class="platform-card platform-form" id="fitness-profile-form">
        <p class="platform-kicker">Profile</p>
        <label class="platform-meta">Goals (up to two, ranked)
            <input class="input" name="goals" maxlength="160" placeholder="get stronger, feel better">
        </label>
        <label class="platform-meta">Experience
            <select class="input" name="experience">
                <option value="">Unset</option>
                <option value="new">New</option>
                <option value="returning">Returning</option>
                <option value="intermediate">Intermediate</option>
            </select>
        </label>
        <label class="platform-meta">Equipment
            <input class="input" name="equipment" maxlength="200" placeholder="home dumbbells, walk">
        </label>
        <label class="platform-meta">Days per week
            <input class="input" name="days_per_week" type="number" min="1" max="7">
        </label>
        <label class="platform-meta">Session minutes
            <input class="input" name="session_min" type="number" min="10" max="180">
        </label>
        <label class="platform-meta">Preferred time
            <input class="input" name="preferred_time" maxlength="32">
        </label>
        <label class="platform-meta">Units
            <select class="input" name="units">
                <option value="lb">lb</option>
                <option value="kg">kg</option>
            </select>
        </label>
        <label class="platform-meta">Height
            <input class="input" name="height" type="number" min="1" step="0.1">
        </label>
        <label class="platform-meta">Weight
            <input class="input" name="weight" type="number" min="1" step="0.1">
        </label>
        <label class="platform-meta">Food restrictions
            <input class="input" name="restrictions" maxlength="200">
        </label>
        <label class="platform-meta">Prep day
            <input class="input" name="prep_day" maxlength="16">
        </label>
        <label class="platform-meta">Protein mode
            <select class="input" name="protein_mode">
                <option value="">Unset</option>
                <option value="grams">Grams</option>
                <option value="simple">Simple</option>
            </select>
        </label>
        <label class="platform-meta">Protein target (g)
            <input class="input" name="protein_target_g" type="number" min="1" step="1">
        </label>
        <label class="platform-meta">Grocery budget
            <input class="input" name="grocery_budget" type="number" min="0" step="0.01">
        </label>
        <label class="platform-meta">Wearable
            <input class="input" name="wearable" maxlength="64">
        </label>
        <label class="platform-meta">Bedtime
            <input class="input" name="bedtime" maxlength="8" placeholder="22:30">
        </label>
        <label class="platform-meta">Wake
            <input class="input" name="wake" maxlength="8" placeholder="06:30">
        </label>
        <label class="platform-meta">Morning messages
            <select class="input" name="morning_messages">
                <option value="on_change">When the plan changes</option>
                <option value="daily">Every day</option>
            </select>
        </label>
        <label class="platform-meta">Day 1
            <input class="input" name="start_date" type="date">
        </label>
        <label class="platform-meta">Limits
            <input class="input" name="limits" maxlength="200">
        </label>
        <label class="platform-meta">Safety screen
            <select class="input" name="safety_screen">
                <option value="">Unset</option>
                <option value="clear">Clear</option>
                <option value="needs_clearance">Needs clearance</option>
            </select>
        </label>
        <button class="btn-primary" type="submit">Save profile</button>
    </form>
</main>
<?php require __DIR__ . '/partials/app-shell-close.php'; ?>
<?php require __DIR__ . '/partials/appearance-scripts.php'; ?>
<script src="/assets/js/lifedash-api.js?v=<?= e($assetVer) ?>"></script>
<script src="/assets/js/fitness.js?v=<?= e($assetVer) ?>"></script>
</body>
</html>
