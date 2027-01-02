<?php
/** @var array<string, mixed> $user */
/** @var string $log pee or bowel */

$pageTitle = 'Bathroom';
?>
<?php require __DIR__ . '/partials/head.php'; ?>
<body class="page glass-shell min-h-screen">
<?php require __DIR__ . '/partials/app-shell-open.php'; ?>
<main class="dash-main bowel" id="<?= e($log) ?>-app">
    <header class="g-page-head">
        <div><h1 class="g-page-title">Bathroom</h1><p class="g-page-sub"><?= $log === 'pee' ? 'One tap logs it now. Add the rest after, if you want to.' : 'Tap a type to log it now. Add the rest after, if you want to.' ?></p></div>
        <nav class="g-seg" aria-label="Log">
            <a href="/health/bathroom"<?= $log === 'pee' ? ' class="on" aria-current="page"' : '' ?>>Pee</a>
            <a href="/health/bathroom?log=bowel"<?= $log === 'bowel' ? ' class="on" aria-current="page"' : '' ?>>Bowel</a>
        </nav>
    </header>
    <p id="<?= e($log) ?>-error" class="ld-error hidden" role="alert"></p>

<?php if ($log === 'bowel'): ?>
    <section class="g-panel" aria-labelledby="bowel-log-title">
        <header class="g-panel-head"><h2 class="g-panel-title" id="bowel-log-title">Log now</h2><button type="button" class="g-btn" id="bowel-done" hidden>Done</button></header>
        <div class="g-panel-body">
            <div class="bowel-types" id="bowel-types" role="group" aria-label="Bristol stool type"></div>
            <form id="bowel-details" hidden novalidate>
                <p class="bowel-saved" id="bowel-saved" role="status"></p>
                <div class="g-tags" id="bowel-tags" role="group" aria-label="Tags"></div>
                <div class="bowel-fields">
                    <label>Time<input class="input" type="datetime-local" name="logged_at" required></label>
                    <label>Notes<input class="input" type="text" name="notes" maxlength="1000" autocomplete="off"></label>
                </div>
                <button type="button" class="g-btn" id="bowel-remove">Remove this entry</button>
            </form>
        </div>
    </section>
    <dl class="bowel-tiles" id="bowel-tiles">
        <div class="g-metric"><dt class="mc-label">Since last</dt><dd class="mc-val" data-tile="since"><b>…</b></dd><dd class="mc-note"></dd></div>
        <div class="g-metric"><dt class="mc-label">This week</dt><dd class="mc-val" data-tile="count"><b>…</b></dd><dd class="mc-note">Last 7 days</dd></div>
        <div class="g-metric"><dt class="mc-label">Average type</dt><dd class="mc-val" data-tile="average"><b>…</b></dd><dd class="mc-note">Last 7 days. 3 to 5 is usual.</dd></div>
    </dl>

    <div id="bowel-flags"></div>

    <section class="g-panel" aria-labelledby="bowel-chart-title">
        <header class="g-panel-head"><h2 class="g-panel-title" id="bowel-chart-title">Last 30 days</h2></header>
        <div class="g-panel-body">
            <div class="bowel-chart" id="bowel-chart"></div>
            <p class="bowel-legend"><span><i class="usual"></i>Usual range</span><span><i class="gap"></i>3 or more days with nothing logged</span><span><i class="blood"></i>Blood tagged</span></p>
        </div>
    </section>

    <section class="g-panel" aria-labelledby="bowel-list-title">
        <header class="g-panel-head"><h2 class="g-panel-title" id="bowel-list-title">Entries</h2></header>
        <div id="bowel-list"></div>
    </section>
<?php else: ?>
    <section class="g-panel" aria-labelledby="pee-log-title">
        <header class="g-panel-head"><h2 class="g-panel-title" id="pee-log-title">Log now</h2><button type="button" class="g-btn" id="pee-done" hidden>Done</button></header>
        <div class="g-panel-body">
            <button type="button" class="btn-primary pee-now" id="pee-now">I peed</button>
            <form id="pee-details" class="body-details" hidden novalidate>
                <p class="bowel-saved" id="pee-saved" role="status"></p>
                <div class="pee-colors" id="pee-colors" role="group" aria-label="Color"></div>
                <div class="g-tags" id="pee-amounts" role="group" aria-label="Amount"></div>
                <div class="g-tags" id="pee-tags" role="group" aria-label="Tags"></div>
                <div class="bowel-fields">
                    <label>Time<input class="input" type="datetime-local" name="logged_at" required></label>
                    <label>Notes<input class="input" type="text" name="notes" maxlength="1000" autocomplete="off"></label>
                </div>
                <button type="button" class="g-btn" id="pee-remove">Remove this entry</button>
            </form>
        </div>
    </section>
    <dl class="bowel-tiles four">
        <div class="g-metric"><dt class="mc-label">Today</dt><dd class="mc-val" data-tile="today"><b>…</b></dd><dd class="mc-note"></dd></div>
        <div class="g-metric"><dt class="mc-label">Last night</dt><dd class="mc-val" data-tile="night"><b>…</b></dd><dd class="mc-note"></dd></div>
        <div class="g-metric"><dt class="mc-label">Usually per day</dt><dd class="mc-val" data-tile="average"><b>…</b></dd><dd class="mc-note"></dd></div>
        <div class="g-metric"><dt class="mc-label">Longest wait</dt><dd class="mc-val" data-tile="gap"><b>…</b></dd><dd class="mc-note">Last 7 days</dd></div>
    </dl>

    <div id="pee-flags"></div>

    <section class="g-panel" aria-labelledby="pee-chart-title">
        <header class="g-panel-head"><h2 class="g-panel-title" id="pee-chart-title">Last 30 days</h2></header>
        <div class="g-panel-body">
            <div class="bowel-chart" id="pee-chart"></div>
            <p class="bowel-legend"><span><i class="day"></i>Trips in the day</span><span><i class="night"></i>Trips at night</span><span><i class="water"></i>Water</span></p>
            <p class="mc-note">Night is while you were asleep, by the sleep your phone sent. With none for that night, it is 11 PM to 6 AM.</p>
        </div>
    </section>

    <section class="g-panel" aria-labelledby="pee-list-title">
        <header class="g-panel-head"><h2 class="g-panel-title" id="pee-list-title">Entries</h2></header>
        <div id="pee-list"></div>
    </section>
<?php endif; ?>
</main>
<?php require __DIR__ . '/partials/app-shell-close.php'; ?>
<?php require __DIR__ . '/partials/appearance-scripts.php'; ?>
<script src="/assets/js/lifedash-api.js?v=<?= e($assetVer) ?>"></script>
<script src="/assets/js/<?= e($log) ?>.js?v=<?= e($assetVer) ?>"></script>
</body>
</html>
