<?php
/** @var array<string, mixed> $user */
$pageTitle = 'Health';
$glassCrumb = 'Health';
$glassIcon = static function (string $name, string $class = '') : void {
    $glassIconName = $name;
    $glassIconClass = $class;
    require __DIR__ . '/partials/glass-icon.php';
};
?>
<?php require __DIR__ . '/partials/head.php'; ?>
<body class="page glass-shell">
<?php require __DIR__ . '/partials/glass-shell-open.php'; ?>
<div class="health-page" id="health-app">
    <div class="g-page-head">
        <div>
            <h1 class="g-page-title">Health</h1>
            <p class="g-page-sub">Latest known value for each metric. Trends use stored daily values.</p>
        </div>
        <div class="g-seg" id="health-range" role="tablist" aria-label="Range">
            <button type="button" class="on" data-days="1">Today</button>
            <button type="button" data-days="7">7 days</button>
            <button type="button" data-days="30">30 days</button>
            <button type="button" data-days="90">90 days</button>
            <button type="button" data-days="365">1 year</button>
            <button type="button" data-days="0">All</button>
        </div>
    </div>
    <section class="health-hero" id="health-hero"></section>
    <section class="g-panel health-trend" aria-labelledby="health-trend-title">
        <div class="g-panel-head">
            <?php $glassIcon('chart-line'); ?><h2 class="g-panel-title" id="health-trend-title">Trend</h2>
            <span class="sub" id="health-trend-when"></span>
            <select id="health-trend-metric" aria-label="What to show"></select>
        </div>
        <div class="g-panel-body">
            <p class="ld-error" id="health-trend-error" role="alert"></p>
            <div class="chart-stats" id="health-trend-stats"></div>
            <div class="trend-chart" id="health-trend-chart"></div>
            <div id="health-trend-years"></div>
        </div>
    </section>
    <section class="g-panel" id="health-drinks" aria-labelledby="health-drinks-title">
        <div class="g-panel-head"><?php $glassIcon('glass-water'); ?><h2 class="g-panel-title" id="health-drinks-title">Water, AG1, and coffee</h2></div>
        <p class="ld-error hidden" id="health-drinks-error" role="alert"></p>
        <div class="drinks" id="health-drinks-body"></div>
    </section>
    <div class="g-section-label"><h3>Latest</h3><span>Status color uses the cited ranges. Trend only means no standard range is applied.</span></div>
    <section class="health-metrics" id="health-metrics"></section>
    <section class="health-mid" id="health-mid"></section>
    <section class="health-bottom" id="health-bottom"></section>
    <p class="g-sources" id="health-sources"></p>
    <details class="g-panel health-log">
        <summary class="g-panel-head"><?php $glassIcon('list-checks'); ?><span class="g-panel-title">Logs and connections</span></summary>
        <div class="g-panel-body health-log-stack">
            <p class="ld-error" id="health-log-error" role="alert"></p>
            <section class="g-panel" id="health-setup" hidden></section>
            <section class="g-panel" id="health-mindfulness"></section>
            <section class="g-panel" id="health-strava"></section>
            <section class="g-panel">
                <div class="g-panel-head"><?php $glassIcon('timer'); ?><span class="g-panel-title">Workouts</span></div>
                <div class="g-panel-body">
                    <div id="health-workouts"></div>
                    <div class="health-log-actions">
                        <button type="button" class="g-btn" id="health-sync">Sync Open Wearables</button>
                        <a class="g-link" href="/settings/health">Connection</a>
                    </div>
                </div>
            </section>
            <div class="health-log-grid">
                <form id="health-workout-form" class="g-panel health-log-form">
                    <p>Log workout</p>
                    <input name="title" placeholder="Title" required maxlength="80">
                    <input name="minutes" type="number" min="1" max="1440" step="1" placeholder="Minutes" required>
                    <input name="start" type="datetime-local" aria-label="Start">
                    <input name="end" type="datetime-local" aria-label="End">
                    <input name="type" placeholder="Type" maxlength="32">
                    <input name="distance_m" type="number" min="0" max="500000" step="1" placeholder="Distance, meters">
                    <input name="calories" type="number" min="0" max="20000" step="1" placeholder="Calories">
                    <input name="source" placeholder="Source" maxlength="32">
                    <input name="origin_pkg" placeholder="Origin" maxlength="120">
                    <input name="note" placeholder="Note" maxlength="500">
                    <button class="g-btn primary" type="submit">Save workout</button>
                </form>
                <form id="health-glucose-form" class="g-panel health-log-form">
                    <p>Glucose</p>
                    <input name="mg_dl" type="number" min="20" max="600" step="0.1" placeholder="mg/dL" required>
                    <select name="context" aria-label="Context">
                        <option value="random">Random</option>
                        <option value="fasting">Fasting</option>
                        <option value="pre_meal">Before a meal</option>
                        <option value="post_meal">After a meal</option>
                        <option value="bedtime">Bedtime</option>
                    </select>
                    <button class="g-btn primary" type="submit">Save glucose</button>
                </form>
                <form id="health-sleep-night-form" class="g-panel health-log-form">
                    <p>Sleep night</p>
                    <input name="day" type="date" aria-label="Night" required>
                    <input name="snore_min" type="number" min="0" max="1440" step="0.1" placeholder="Snore minutes">
                    <input name="apnea_ahi" type="number" min="0" max="200" step="0.1" placeholder="Apnea events per hour">
                    <button class="g-btn primary" type="submit">Save night</button>
                </form>
                <form id="health-meal-form" class="g-panel health-log-form">
                    <p>Log meal <a href="/health/meals">Open the food log</a></p>
                    <select name="meal_type" aria-label="Meal" required>
                        <option value="breakfast">Breakfast</option>
                        <option value="lunch">Lunch</option>
                        <option value="dinner">Dinner</option>
                        <option value="snack">Snack</option>
                        <option value="other">Other</option>
                    </select>
                    <input name="description" placeholder="What you ate" required maxlength="500">
                    <input name="place" placeholder="Place, optional" maxlength="160">
                    <input name="cost" type="number" min="0" max="100000" step="0.01" placeholder="Cost, optional">
                    <label class="g-check"><input type="checkbox" name="eaten_out"> Eaten out</label>
                    <button class="g-btn primary" type="submit">Save meal</button>
                    <div id="health-meals"></div>
                </form>
                <form id="health-bp-form" class="g-panel health-log-form">
                    <p>Blood pressure</p>
                    <input name="systolic" type="number" min="50" max="300" step="1" placeholder="Systolic" required>
                    <input name="diastolic" type="number" min="30" max="200" step="1" placeholder="Diastolic" required>
                    <input name="pulse" type="number" min="20" max="250" step="1" placeholder="Pulse, optional">
                    <button class="g-btn primary" type="submit">Save reading</button>
                </form>
                <form id="health-body-form" class="g-panel health-log-form">
                    <p>Weight</p>
                    <input id="health-weight-input" name="weight" type="number" min="1" max="1500" step="0.1" placeholder="Weight, pounds" required>
                    <button class="g-btn primary" type="submit">Save weight</button>
                </form>
                <form id="health-med-form" class="g-panel health-log-form">
                    <p>Medications</p>
                    <div id="health-meds"></div>
                    <input name="name" placeholder="Name" required maxlength="160">
                    <input name="dose" placeholder="Dose" maxlength="80">
                    <input name="schedule" placeholder="Schedule" maxlength="160">
                    <button class="g-btn primary" type="submit">Add medication</button>
                </form>
                <form id="health-appt-form" class="g-panel health-log-form">
                    <p>Appointments</p>
                    <div id="health-appts"></div>
                    <input name="provider" placeholder="Provider" required maxlength="160">
                    <input name="specialty" placeholder="Specialty" maxlength="80">
                    <input name="starts_at" type="datetime-local" aria-label="When" required>
                    <input name="location" placeholder="Location" maxlength="200">
                    <button class="g-btn primary" type="submit">Add appointment</button>
                </form>
            </div>
        </div>
    </details>
</div>
<?php require __DIR__ . '/partials/glass-shell-close.php'; ?>

<aside class="g-drawer" id="health-settings" hidden role="dialog" aria-modal="true" aria-labelledby="health-settings-title" tabindex="-1">
    <div class="g-drawer-head"><?php $glassIcon('sliders-horizontal'); ?><span id="health-settings-title">Health settings</span><button type="button" class="g-iconbtn" id="health-settings-close" aria-label="Close"><?php $glassIcon('x'); ?></button></div>
    <form class="g-drawer-body" id="health-settings-form">
        <label class="g-fld">Units
            <select name="units" id="health-set-units">
                <option value="imperial">Imperial (lb, mi)</option>
                <option value="metric">Metric (kg, km)</option>
            </select>
        </label>
        <label class="g-fld">Show water in
            <select name="water_unit" id="health-set-water-unit">
                <?php foreach (\Dashboard\Health\WaterUnit::NAMES as $key => $name): ?>
                <option value="<?= e($key) ?>"><?= e($name) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <label class="g-fld">Ranges source
            <select name="ranges_source" id="health-set-ranges">
                <option value="cited">Cited clinical ranges</option>
                <option value="trend">Trend only</option>
            </select>
        </label>
        <div class="g-bridge" id="health-bridge-status"></div>
        <div>
            <div class="g-fld">Goals</div>
            <label class="g-goal-row">Steps <input name="goal_steps" id="health-set-steps" type="number" min="1000" max="50000"></label>
            <label class="g-goal-row">Sleep, hours <input name="goal_sleep_hours" id="health-set-sleep" type="number" min="4" max="12" step="0.5"></label>
            <label class="g-goal-row"><span>Water, <span id="health-set-water-name">oz</span></span> <input name="goal_water" id="health-set-water" type="number" min="0" step="any"></label>
        </div>
        <label class="g-check"><input type="checkbox" name="show_stale" id="health-set-stale"> Show stale readings</label>
        <div class="rv-set-row">
            <div><b>Auto-dedupe workouts after sync</b><small>Off by default. When off, a sync never hides duplicates. You review them on Workout duplicates and apply.</small></div>
            <label class="g-check"><input type="checkbox" id="health-set-dedupe"> On</label>
        </div>
        <div class="rv-note"><span>Manual workouts are always kept, even when auto-dedupe is on.</span></div>
        <div class="g-drawer-actions">
            <button class="g-btn primary" type="submit">Save</button>
            <a class="g-link" href="/settings/health">All settings</a>
        </div>
    </form>
</aside>

<div class="g-overlay" id="health-day-modal" hidden>
    <div class="g-modal" role="dialog" aria-modal="true" aria-labelledby="health-day-title" tabindex="-1">
        <div class="g-modal-head">
            <div>
                <span class="g-eyebrow" id="health-day-when"></span>
                <h2 id="health-day-title">Day</h2>
            </div>
            <button type="button" class="g-iconbtn" data-close aria-label="Close"><?php $glassIcon('x'); ?></button>
        </div>
        <div class="g-modal-tools">
            <div class="g-seg" id="health-day-mode">
                <button type="button" class="on" data-asof="0">Recorded this day</button>
                <button type="button" data-asof="1">Last known as of this day</button>
            </div>
            <p class="hint">Last known adds the newest value on or before this day, with the date it was recorded.</p>
            <label class="g-check"><input type="checkbox" id="health-day-hidden"> Show hidden</label>
        </div>
        <div class="g-modal-body" id="health-day-body"></div>
    </div>
</div>

<div class="g-overlay" id="health-error-modal" hidden>
    <div class="g-dialog" role="alertdialog" aria-modal="true" aria-labelledby="health-error-title">
        <h3 id="health-error-title"><?php $glassIcon('circle-alert'); ?> Could not refresh health data</h3>
        <p id="health-error-copy">The dashboard could not load the latest health store. Values already on screen may be out of date. Try again, or dismiss and keep the values already shown.</p>
        <div class="row">
            <button type="button" class="g-btn" id="health-error-dismiss">Dismiss</button>
            <button type="button" class="g-btn primary" id="health-error-retry">Try again</button>
        </div>
    </div>
</div>
<?php require __DIR__ . '/partials/appearance-scripts.php'; ?>
<script src="/assets/js/lifedash-api.js?v=<?= e($assetVer) ?>"></script>
<script src="/assets/js/drinks.js?v=<?= e($assetVer) ?>"></script>
<script src="/assets/js/health-trend.js?v=<?= e($assetVer) ?>"></script>
<script src="/assets/js/health.js?v=<?= e($assetVer) ?>"></script>
</body>
</html>
