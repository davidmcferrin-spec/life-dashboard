<?php
/** @var array<string, mixed> $user */
$pageTitle = 'Fitness';
$fitnessIcon = static function (string $name): void {
    $path = __DIR__ . '/../public/assets/vendor/lucide/' . $name . '.svg';
    if (is_file($path)) {
        readfile($path);
    }
};
?>
<?php require __DIR__ . '/partials/head.php'; ?>
<body class="page glass-shell min-h-screen">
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
        <p class="platform-kicker">Log a day</p>
        <label class="platform-meta">Date
            <input class="input" name="date" type="date">
        </label>
        <label class="platform-meta">Move
            <select class="input" name="move"><option value="unknown">Unknown</option><option value="yes">Yes</option><option value="no">No</option></select>
        </label>
        <label class="platform-meta">Fuel
            <select class="input" name="fuel"><option value="unknown">Unknown</option><option value="yes">Yes</option><option value="no">No</option></select>
        </label>
        <label class="platform-meta">Recover
            <select class="input" name="recover"><option value="unknown">Unknown</option><option value="yes">Yes</option><option value="no">No</option></select>
        </label>
        <label class="platform-meta">Session type
            <select class="input" name="session_type">
                <option value="">Unset</option>
                <option value="strength">Strength</option>
                <option value="zone2">Zone 2</option>
                <option value="walk">Walk</option>
                <option value="mobility">Mobility</option>
                <option value="benchmark">Benchmark</option>
                <option value="easy">Easy</option>
                <option value="results">Results</option>
            </select>
        </label>
        <label class="platform-meta">Session done
            <select class="input" name="session_done"><option value="">Unset</option><option value="unknown">Unknown</option><option value="yes">Yes</option><option value="no">No</option></select>
        </label>
        <label class="platform-meta">Floor day
            <select class="input" name="floor_day"><option value="">Unset</option><option value="unknown">Unknown</option><option value="yes">Yes</option><option value="no">No</option></select>
        </label>
        <label class="platform-meta">Top set
            <input class="input" name="top_set" maxlength="200">
        </label>
        <label class="platform-meta">Zone 2 minutes
            <input class="input" name="zone2_min" type="number" min="0" step="1">
        </label>
        <label class="platform-meta">Mobility minutes
            <input class="input" name="mobility_min" type="number" min="0" step="1">
        </label>
        <label class="platform-meta">Bedtime hit
            <select class="input" name="bedtime_hit"><option value="">Unset</option><option value="unknown">Unknown</option><option value="yes">Yes</option><option value="no">No</option></select>
        </label>
        <label class="platform-meta">Protein grams
            <input class="input" name="protein_g" type="number" min="0" step="1">
        </label>
        <label class="platform-meta">Steps
            <input class="input" name="steps" type="number" min="0" step="1">
        </label>
        <label class="platform-meta">Sleep hours
            <input class="input" name="sleep_hours" type="number" min="0" max="24" step="0.1">
        </label>
        <label class="platform-meta">Readiness 1 to 5
            <input class="input" name="readiness_1to5" type="number" min="1" max="5" step="1">
        </label>
        <label class="platform-meta">Recovery percent
            <input class="input" name="recovery_pct" type="number" min="0" max="100" step="1">
        </label>
        <label class="platform-meta">HRV ms
            <input class="input" name="hrv_ms" type="number" min="0" step="0.1">
        </label>
        <label class="platform-meta">Resting HR
            <input class="input" name="rhr_bpm" type="number" min="20" max="230" step="1">
        </label>
        <label class="platform-meta">Weight
            <input class="input" name="weight" type="number" min="0" step="0.1">
        </label>
        <label class="platform-meta">Notes
            <input class="input" name="notes" maxlength="500">
        </label>
        <div id="fitness-provenance" class="fitness-provenance"></div>
        <button class="btn-primary" type="submit"><?php $fitnessIcon('check'); ?>Save day</button>
    </form>
    <section class="platform-card" id="fitness-grid"></section>
    <section class="platform-card" id="fitness-program"></section>
    <form class="platform-card platform-form" id="fitness-program-form">
        <p class="platform-kicker">Edit a program day</p>
        <label class="platform-meta">Day
            <input class="input" name="day" type="number" min="1" max="30" value="1">
        </label>
        <label class="platform-meta">Session type
            <select class="input" name="session_type">
                <option value="strength">Strength</option>
                <option value="zone2">Zone 2</option>
                <option value="walk">Walk</option>
                <option value="mobility">Mobility</option>
                <option value="benchmark">Benchmark</option>
                <option value="easy">Easy</option>
                <option value="results">Results</option>
            </select>
        </label>
        <label class="platform-meta">Session
            <input class="input" name="session_text" maxlength="500">
        </label>
        <label class="platform-meta">Floor
            <input class="input" name="floor_text" maxlength="200" value="10 minute walk">
        </label>
        <label class="platform-meta">Focus
            <input class="input" name="focus_text" maxlength="200">
        </label>
        <label class="platform-meta">Reason
            <input class="input" name="reason" maxlength="200" required>
        </label>
        <button class="btn-primary" type="submit"><?php $fitnessIcon('pencil'); ?>Save day change</button>
    </form>
    <form class="platform-card platform-form" id="fitness-cycle-form">
        <p class="platform-kicker">New cycle</p>
        <label class="platform-meta">Start date
            <input class="input" name="start_date" type="date" required>
        </label>
        <button class="btn-primary" type="submit"><?php $fitnessIcon('plus'); ?>Start cycle</button>
    </form>
    <section class="platform-card" id="fitness-benchmarks"></section>
    <form class="platform-card platform-form" id="fitness-benchmark-form">
        <p class="platform-kicker">Benchmarks</p>
        <label class="platform-meta">Which
            <select class="input" name="which">
                <option value="day1">Day 1</option>
                <option value="day29">Day 29</option>
            </select>
        </label>
        <label class="platform-meta">Date
            <input class="input" name="date" type="date">
        </label>
        <label class="platform-meta">Pushups
            <input class="input" name="pushups" type="number" min="0" step="1">
        </label>
        <label class="platform-meta">Pushup version
            <select class="input" name="pushup_version">
                <option value="">Unset</option>
                <option value="wall">Wall</option>
                <option value="incline">Incline</option>
                <option value="floor">Floor</option>
            </select>
        </label>
        <label class="platform-meta">Sit to stand (60 s)
            <input class="input" name="sit_to_stand" type="number" min="0" step="1">
        </label>
        <label class="platform-meta">Plank seconds
            <input class="input" name="plank_sec" type="number" min="0" step="1">
        </label>
        <label class="platform-meta">Mile time
            <input class="input" name="mile_time" maxlength="16" placeholder="12:30">
        </label>
        <label class="platform-meta">Mile average HR
            <input class="input" name="mile_avg_hr" type="number" min="30" max="230" step="1">
        </label>
        <label class="platform-meta">Lift name
            <input class="input" name="lift_name" maxlength="80">
        </label>
        <label class="platform-meta">Lift load
            <input class="input" name="lift_load" type="number" min="0" step="0.5">
        </label>
        <label class="platform-meta">Lift reps
            <input class="input" name="lift_reps" type="number" min="0" step="1">
        </label>
        <button class="btn-primary" type="submit">Save benchmark</button>
    </form>
    <section class="platform-card" id="fitness-trends"></section>
    <section class="platform-card" id="fitness-flags"></section>
    <form class="platform-card platform-form" id="fitness-flag-form">
        <p class="platform-kicker">Coach flag</p>
        <label class="platform-meta">Date
            <input class="input" name="date" type="date">
        </label>
        <label class="platform-meta">Slot
            <select class="input" name="slot">
                <option value="AM">AM</option>
                <option value="midday">Midday</option>
                <option value="PM">PM</option>
                <option value="recap">Recap</option>
            </select>
        </label>
        <label class="platform-meta">Topic
            <input class="input" name="topic" maxlength="80" required>
        </label>
        <label class="platform-meta">Status
            <select class="input" name="status">
                <option value="sent">Sent</option>
                <option value="held">Held</option>
            </select>
        </label>
        <label class="platform-meta">Gist
            <input class="input" name="gist" maxlength="500" required>
        </label>
        <button class="btn-primary" type="submit">Add flag</button>
    </form>
    <form class="platform-card platform-form" id="fitness-topic-form">
        <p class="platform-kicker">Recent topic check</p>
        <label class="platform-meta">Topic
            <input class="input" name="recent_topic" maxlength="80" required>
        </label>
        <label class="platform-meta">Days
            <input class="input" name="days" type="number" min="1" max="30" value="3">
        </label>
        <button class="btn-primary" type="submit">Check topic</button>
        <p id="fitness-topic-result" class="platform-meta"></p>
    </form>
    <form class="platform-card platform-form" id="fitness-workout-form">
        <p class="platform-kicker">Handled workout</p>
        <label class="platform-meta">Workout id
            <input class="input" name="workout_id" maxlength="80" required>
        </label>
        <button class="btn" type="submit" name="action" value="check">Check</button>
        <button class="btn-primary" type="submit" name="action" value="mark">Mark handled</button>
        <p id="fitness-workout-result" class="platform-meta"></p>
    </form>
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
<script src="/assets/js/lifedash-realtime.js?v=<?= e($assetVer) ?>"></script>
<script src="/assets/js/fitness.js?v=<?= e($assetVer) ?>"></script>
</body>
</html>
