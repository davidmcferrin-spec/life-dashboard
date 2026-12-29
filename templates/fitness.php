<?php
/** @var array<string, mixed> $user */
$pageTitle = 'Fitness';
?>
<?php require __DIR__ . '/partials/head.php'; ?>
<body class="page glass-shell min-h-screen">
<?php require __DIR__ . '/partials/app-shell-open.php'; ?>
<main class="dash-main platform-page" id="fitness-app">
    <header class="g-page-head">
        <div><h1 class="g-page-title">Fitness</h1></div>
        <div class="g-head-actions">
            <details class="g-menu">
                <summary class="btn">More</summary>
                <div class="g-menu-list">
                    <button type="button" data-modal-open="fitness-profile-modal">Coaching profile</button>
                    <button type="button" data-modal-open="fitness-cycle-modal">Start a new cycle</button>
                    <button type="button" data-modal-open="fitness-flag-modal">Add a coach flag</button>
                    <button type="button" data-modal-open="fitness-check-modal">Check what was sent</button>
                </div>
            </details>
            <button type="button" class="btn-primary" data-modal-open="fitness-log-modal">Log a day</button>
        </div>
    </header>
    <p id="fitness-error" class="ld-error hidden" role="alert"></p>
    <div class="g-cols">
        <section class="g-panel" aria-labelledby="fitness-today-title">
            <div class="g-panel-head"><h2 class="g-panel-title" id="fitness-today-title">Today</h2></div>
            <div class="g-panel-body" id="fitness-today"></div>
        </section>
        <section class="g-panel" aria-labelledby="fitness-grid-title">
            <div class="g-panel-head"><h2 class="g-panel-title" id="fitness-grid-title">30 days</h2></div>
            <div class="g-panel-body" id="fitness-grid"></div>
        </section>
        <section class="g-panel" aria-labelledby="fitness-trends-title">
            <div class="g-panel-head"><h2 class="g-panel-title" id="fitness-trends-title">Trends</h2></div>
            <div class="g-panel-body" id="fitness-trends"></div>
        </section>
        <section class="g-panel" aria-labelledby="fitness-benchmarks-title">
            <div class="g-panel-head"><h2 class="g-panel-title" id="fitness-benchmarks-title">Day 1 and day 29</h2><button type="button" class="g-head-link g-linkbtn" data-modal-open="fitness-benchmark-modal">Record</button></div>
            <div class="g-panel-body" id="fitness-benchmarks"></div>
        </section>
        <section class="g-panel" aria-labelledby="fitness-program-title">
            <div class="g-panel-head"><h2 class="g-panel-title" id="fitness-program-title">Program</h2></div>
            <div class="g-panel-body" id="fitness-program"></div>
        </section>
        <section class="g-panel" aria-labelledby="fitness-flags-title">
            <div class="g-panel-head"><h2 class="g-panel-title" id="fitness-flags-title">Coach flags</h2></div>
            <div class="g-panel-body" id="fitness-flags"></div>
        </section>
    </div>
    <?php $modalId = 'fitness-log-modal'; $modalTitle = 'Log a day'; require __DIR__ . '/partials/modal-open.php'; ?>
        <form class="g-form" id="fitness-log-form">
            <label>Date
                <input class="input" name="date" type="date">
            </label>
            <label>Move
                <select class="input" name="move"><option value="unknown">Unknown</option><option value="yes">Yes</option><option value="no">No</option></select>
            </label>
            <label>Fuel
                <select class="input" name="fuel"><option value="unknown">Unknown</option><option value="yes">Yes</option><option value="no">No</option></select>
            </label>
            <label>Recover
                <select class="input" name="recover"><option value="unknown">Unknown</option><option value="yes">Yes</option><option value="no">No</option></select>
            </label>
            <label>Session type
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
            <label>Session done
                <select class="input" name="session_done"><option value="">Unset</option><option value="unknown">Unknown</option><option value="yes">Yes</option><option value="no">No</option></select>
            </label>
            <label>Floor day
                <select class="input" name="floor_day"><option value="">Unset</option><option value="unknown">Unknown</option><option value="yes">Yes</option><option value="no">No</option></select>
            </label>
            <label>Top set
                <input class="input" name="top_set" maxlength="200">
            </label>
            <label>Zone 2 minutes
                <input class="input" name="zone2_min" type="number" min="0" step="1">
            </label>
            <label>Mobility minutes
                <input class="input" name="mobility_min" type="number" min="0" step="1">
            </label>
            <label>Bedtime hit
                <select class="input" name="bedtime_hit"><option value="">Unset</option><option value="unknown">Unknown</option><option value="yes">Yes</option><option value="no">No</option></select>
            </label>
            <label>Protein grams
                <input class="input" name="protein_g" type="number" min="0" step="1">
            </label>
            <label>Steps
                <input class="input" name="steps" type="number" min="0" step="1">
            </label>
            <label>Sleep hours
                <input class="input" name="sleep_hours" type="number" min="0" max="24" step="0.1">
            </label>
            <label>Readiness 1 to 5
                <input class="input" name="readiness_1to5" type="number" min="1" max="5" step="1">
            </label>
            <label>Recovery percent
                <input class="input" name="recovery_pct" type="number" min="0" max="100" step="1">
            </label>
            <label>HRV ms
                <input class="input" name="hrv_ms" type="number" min="0" step="0.1">
            </label>
            <label>Resting HR
                <input class="input" name="rhr_bpm" type="number" min="20" max="230" step="1">
            </label>
            <label>Weight
                <input class="input" name="weight" type="number" min="0" step="0.1">
            </label>
            <label class="full">Notes
                <input class="input" name="notes" maxlength="500">
            </label>
            <div id="fitness-provenance" class="fitness-provenance full"></div>
            <p class="g-form-error" hidden></p>
            <div class="g-form-actions"><button type="button" class="btn" data-close>Cancel</button><button class="btn-primary" type="submit">Save day</button></div>
        </form>
    <?php require __DIR__ . '/partials/modal-close.php'; ?>
    <?php $modalId = 'fitness-program-modal'; $modalTitle = 'Edit a program day'; require __DIR__ . '/partials/modal-open.php'; ?>
        <form class="g-form" id="fitness-program-form">
            <label>Day
                <input class="input" name="day" type="number" min="1" max="30" value="1">
            </label>
            <label>Session type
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
            <label>Session
                <input class="input" name="session_text" maxlength="500">
            </label>
            <label>Floor
                <input class="input" name="floor_text" maxlength="200" value="10 minute walk">
            </label>
            <label>Focus
                <input class="input" name="focus_text" maxlength="200">
            </label>
            <label>Reason
                <input class="input" name="reason" maxlength="200" required>
            </label>
            <p class="g-form-error" hidden></p>
            <div class="g-form-actions"><button type="button" class="btn" data-close>Cancel</button><button class="btn-primary" type="submit">Save change</button></div>
        </form>
    <?php require __DIR__ . '/partials/modal-close.php'; ?>
    <?php $modalId = 'fitness-cycle-modal'; $modalTitle = 'Start a new cycle'; require __DIR__ . '/partials/modal-open.php'; ?>
        <form class="g-form" id="fitness-cycle-form">
            <label>Start date
                <input class="input" name="start_date" type="date" required>
            </label>
            <p class="g-form-error" hidden></p>
            <div class="g-form-actions"><button type="button" class="btn" data-close>Cancel</button><button class="btn-primary" type="submit">Start cycle</button></div>
        </form>
    <?php require __DIR__ . '/partials/modal-close.php'; ?>
    <?php $modalId = 'fitness-benchmark-modal'; $modalTitle = 'Record a benchmark'; require __DIR__ . '/partials/modal-open.php'; ?>
        <form class="g-form" id="fitness-benchmark-form">
            <label>Which
                <select class="input" name="which">
                    <option value="day1">Day 1</option>
                    <option value="day29">Day 29</option>
                </select>
            </label>
            <label>Date
                <input class="input" name="date" type="date">
            </label>
            <label>Pushups
                <input class="input" name="pushups" type="number" min="0" step="1">
            </label>
            <label>Pushup version
                <select class="input" name="pushup_version">
                    <option value="">Unset</option>
                    <option value="wall">Wall</option>
                    <option value="incline">Incline</option>
                    <option value="floor">Floor</option>
                </select>
            </label>
            <label>Sit to stand (60 s)
                <input class="input" name="sit_to_stand" type="number" min="0" step="1">
            </label>
            <label>Plank seconds
                <input class="input" name="plank_sec" type="number" min="0" step="1">
            </label>
            <label>Mile time
                <input class="input" name="mile_time" maxlength="16" placeholder="12:30">
            </label>
            <label>Mile average HR
                <input class="input" name="mile_avg_hr" type="number" min="30" max="230" step="1">
            </label>
            <label>Lift name
                <input class="input" name="lift_name" maxlength="80">
            </label>
            <label>Lift load
                <input class="input" name="lift_load" type="number" min="0" step="0.5">
            </label>
            <label>Lift reps
                <input class="input" name="lift_reps" type="number" min="0" step="1">
            </label>
            <p class="g-form-error" hidden></p>
            <div class="g-form-actions"><button type="button" class="btn" data-close>Cancel</button><button class="btn-primary" type="submit">Save benchmark</button></div>
        </form>
    <?php require __DIR__ . '/partials/modal-close.php'; ?>
    <?php $modalId = 'fitness-flag-modal'; $modalTitle = 'Add a coach flag'; require __DIR__ . '/partials/modal-open.php'; ?>
        <form class="g-form" id="fitness-flag-form">
            <label>Date
                <input class="input" name="date" type="date">
            </label>
            <label>Slot
                <select class="input" name="slot">
                    <option value="AM">AM</option>
                    <option value="midday">Midday</option>
                    <option value="PM">PM</option>
                    <option value="recap">Recap</option>
                </select>
            </label>
            <label>Topic
                <input class="input" name="topic" maxlength="80" required>
            </label>
            <label>Status
                <select class="input" name="status">
                    <option value="sent">Sent</option>
                    <option value="held">Held</option>
                </select>
            </label>
            <label>Gist
                <input class="input" name="gist" maxlength="500" required>
            </label>
            <p class="g-form-error" hidden></p>
            <div class="g-form-actions"><button type="button" class="btn" data-close>Cancel</button><button class="btn-primary" type="submit">Save flag</button></div>
        </form>
    <?php require __DIR__ . '/partials/modal-close.php'; ?>
    <?php $modalId = 'fitness-profile-modal'; $modalTitle = 'Coaching profile'; require __DIR__ . '/partials/modal-open.php'; ?>
        <form class="g-form" id="fitness-profile-form">
            <label>Goals (up to two, ranked)
                <input class="input" name="goals" maxlength="160" placeholder="get stronger, feel better">
            </label>
            <label>Experience
                <select class="input" name="experience">
                    <option value="">Unset</option>
                    <option value="new">New</option>
                    <option value="returning">Returning</option>
                    <option value="intermediate">Intermediate</option>
                </select>
            </label>
            <label>Equipment
                <input class="input" name="equipment" maxlength="200" placeholder="home dumbbells, walk">
            </label>
            <label>Days per week
                <input class="input" name="days_per_week" type="number" min="1" max="7">
            </label>
            <label>Session minutes
                <input class="input" name="session_min" type="number" min="10" max="180">
            </label>
            <label>Preferred time
                <input class="input" name="preferred_time" maxlength="32">
            </label>
            <label>Units
                <select class="input" name="units">
                    <option value="lb">lb</option>
                    <option value="kg">kg</option>
                </select>
            </label>
            <label>Height
                <input class="input" name="height" type="number" min="1" step="0.1">
            </label>
            <label>Weight
                <input class="input" name="weight" type="number" min="1" step="0.1">
            </label>
            <label>Food restrictions
                <input class="input" name="restrictions" maxlength="200">
            </label>
            <label>Prep day
                <input class="input" name="prep_day" maxlength="16">
            </label>
            <label>Protein mode
                <select class="input" name="protein_mode">
                    <option value="">Unset</option>
                    <option value="grams">Grams</option>
                    <option value="simple">Simple</option>
                </select>
            </label>
            <label>Protein target (g)
                <input class="input" name="protein_target_g" type="number" min="1" step="1">
            </label>
            <label>Grocery budget
                <input class="input" name="grocery_budget" type="number" min="0" step="0.01">
            </label>
            <label>Wearable
                <input class="input" name="wearable" maxlength="64">
            </label>
            <label>Bedtime
                <input class="input" name="bedtime" maxlength="8" placeholder="22:30">
            </label>
            <label>Wake
                <input class="input" name="wake" maxlength="8" placeholder="06:30">
            </label>
            <label>Morning messages
                <select class="input" name="morning_messages">
                    <option value="on_change">When the plan changes</option>
                    <option value="daily">Every day</option>
                </select>
            </label>
            <label>Day 1
                <input class="input" name="start_date" type="date">
            </label>
            <label>Limits
                <input class="input" name="limits" maxlength="200">
            </label>
            <label>Safety screen
                <select class="input" name="safety_screen">
                    <option value="">Unset</option>
                    <option value="clear">Clear</option>
                    <option value="needs_clearance">Needs clearance</option>
                </select>
            </label>
            <p class="g-form-error" hidden></p>
            <div class="g-form-actions"><button type="button" class="btn" data-close>Cancel</button><button class="btn-primary" type="submit">Save profile</button></div>
        </form>
    <?php require __DIR__ . '/partials/modal-close.php'; ?>
    <?php $modalId = 'fitness-check-modal'; $modalTitle = 'What the coach already sent'; require __DIR__ . '/partials/modal-open.php'; ?>
        <form class="g-form" id="fitness-topic-form">
            <label>Topic
                <input class="input" name="recent_topic" maxlength="80" required>
            </label>
            <label>Days
                <input class="input" name="days" type="number" min="1" max="30" value="3">
            </label>
            <button class="btn-primary" type="submit">Check topic</button>
            <p id="fitness-topic-result"></p>
        </form>
        <form class="g-form" id="fitness-workout-form">
            <label>Workout id
                <input class="input" name="workout_id" maxlength="80" required>
            </label>
            <button class="btn" type="submit" name="action" value="check">Check</button>
            <button class="btn-primary" type="submit" name="action" value="mark">Mark handled</button>
            <p id="fitness-workout-result"></p>
        </form>
    <?php require __DIR__ . '/partials/modal-close.php'; ?>
</main>
<?php require __DIR__ . '/partials/app-shell-close.php'; ?>
<?php require __DIR__ . '/partials/appearance-scripts.php'; ?>
<script src="/assets/js/lifedash-api.js?v=<?= e($assetVer) ?>"></script>
<script src="/assets/js/lifedash-realtime.js?v=<?= e($assetVer) ?>"></script>
<script src="/assets/js/fitness.js?v=<?= e($assetVer) ?>"></script>
</body>
</html>
