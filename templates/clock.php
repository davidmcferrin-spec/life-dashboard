<?php
/**
 * clock.php — the clock, and the timers under it.
 *
 * @var array<string, mixed> $user
 */

use Dashboard\Clock\TimerService;
use Dashboard\DB\Database;
use Dashboard\Settings\FocusClockPreference;
use Dashboard\Settings\PreferenceService;

$db            = Database::getInstance();
$focusClock    = (new PreferenceService($db))->getFocusClock((int) $user['id']);
$pageTitle     = 'Clock';
$focusClockJson = json_encode($focusClock, JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
$datePos       = (string) ($focusClock['date_position'] ?? 'below');
$background    = isset(FocusClockPreference::BACKGROUNDS[$focusClock['background'] ?? '']) ? (string) $focusClock['background'] : 'black';
$clockIcon     = static function (string $name): void {
    readfile(PUBLIC_DIR . '/assets/vendor/lucide/' . $name . '.svg');
};
?>
<?php require __DIR__ . '/partials/head.php'; ?>
<link rel="stylesheet" href="/assets/css/clock.css?v=<?= e($assetVer) ?>">
<body class="page glass-shell ld-shell-page min-h-screen" data-page="clock">

<?php require __DIR__ . '/partials/app-shell-open.php'; ?>

<main class="dash-main clock-main">
    <header class="g-page-head">
        <div><h1 class="g-page-title">Clock</h1><p class="g-page-sub">The time, and timers that ring here, on the voice pod, and on your phone.</p></div>
        <div class="g-head-actions"><button type="button" class="btn-primary" id="timer-new">New timer</button></div>
    </header>

    <section class="clock-stage" id="clock-stage" data-background="<?= e($background) ?>" aria-label="Clock">
        <button type="button" class="clock-full" id="clock-full" aria-label="Full screen" title="Full screen (F)">
            <span class="clock-full-on"><?php $clockIcon('maximize-2'); ?></span><span class="clock-full-off"><?php $clockIcon('minimize-2'); ?></span>
        </button>
        <div
            id="focus-clock-stack"
            class="focus-clock-stack"
            data-date-position="<?= e($datePos) ?>"
            style="--fc-time-color: <?= e((string) ($focusClock['time_color'] ?? '#39ff14')) ?>; --fc-date-color: <?= e((string) ($focusClock['date_color'] ?? '#64748b')) ?>; --focus-clock-scale: <?= e((string) (($focusClock['scale_percent'] ?? 100) / 100)) ?>;"
        >
            <div id="focus-clock-meta" class="focus-clock-meta<?= $datePos === 'hidden' ? ' hidden' : '' ?>">
                <div id="focus-clock-date" class="focus-clock-date"></div>
                <div id="focus-clock-week" class="focus-clock-week<?= empty($focusClock['show_broadcast_week']) ? ' hidden' : '' ?>"></div>
            </div>
            <div id="focus-clock-time-wrap" class="focus-clock-time-wrap">
                <div
                    id="focus-clock-time"
                    class="focus-clock-time font-<?= e((string) ($focusClock['font'] ?? 'dseg7')) ?>"
                    data-colon-blink="<?= !empty($focusClock['colon_blink']) && ($focusClock['font'] ?? '') === 'dseg7' && ($focusClock['show_seconds'] ?? true) ? '1' : '0' ?>"
                    role="timer"
                >--:--</div>
            </div>
        </div>
        <div class="clock-running" id="clock-running" hidden></div>
    </section>

    <section id="timers" class="clock-timers" aria-labelledby="timers-title">
        <div class="clock-timers-head">
            <h2 id="timers-title">Timers</h2>
            <div class="clock-quick" id="timer-quick" aria-label="Start a one-time timer">
                <button type="button" class="btn" data-quick="1500" data-name="Focus">Focus 25 min</button>
                <button type="button" class="btn" data-quick="300" data-name="Break">Break 5 min</button>
                <button type="button" class="btn" data-quick="480" data-name="Eggs">Eggs 8 min</button>
                <button type="button" class="btn" data-quick="60">1 min</button>
                <button type="button" class="btn" data-quick="600">10 min</button>
                <button type="button" class="btn" data-quick="up" data-name="Stopwatch">Stopwatch</button>
            </div>
        </div>
        <p id="timer-error" class="ld-error hidden" role="alert"></p>
        <p id="timer-permission" class="clock-note" hidden>To hear about a timer while this tab is in the background, <button type="button" class="g-linkbtn link" id="timer-allow">allow browser notifications</button>.</p>
        <div id="timer-list" class="g-cards"><p class="g-empty">Loading…</p></div>
    </section>

    <?php $modalId = 'timer-modal'; $modalTitle = 'New timer'; require __DIR__ . '/partials/modal-open.php'; ?>
        <form id="timer-form" class="g-form" novalidate>
            <label class="full">Name<input class="input" name="name" maxlength="80" placeholder="Tea"></label>
            <label class="full">Type
                <select class="input" name="mode">
                    <option value="down">Count down</option>
                    <option value="up">Count up</option>
                    <option value="until">Until a time of day</option>
                </select>
            </label>
            <fieldset class="full clock-length" data-for="down up">
                <legend data-length-label>Length</legend>
                <label>Hours<input class="input" name="h" type="number" min="0" max="24" inputmode="numeric" placeholder="0"></label>
                <label>Minutes<input class="input" name="m" type="number" min="0" max="1440" inputmode="numeric" placeholder="0"></label>
                <label>Seconds<input class="input" name="s" type="number" min="0" max="59" inputmode="numeric" placeholder="0"></label>
            </fieldset>
            <label class="full" data-for="until">Ends at<input class="input" name="until_time" type="time"></label>
            <label class="full">Sound
                <span class="clock-sound">
                    <select class="input" name="sound">
                        <?php foreach (TimerService::TONES as $key => $label): ?>
                        <option value="<?= e($key) ?>"><?= e($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <button type="button" class="btn" id="timer-preview">Listen</button>
                </span>
            </label>
            <label>Ring for, seconds<input class="input" name="ring_seconds" type="number" min="5" max="600" value="60" inputmode="numeric"></label>
            <label>Snooze, minutes<input class="input" name="snooze_minutes" type="number" min="1" max="60" value="5" inputmode="numeric"></label>
            <label class="check full"><input type="checkbox" name="notify" checked> Send a dashboard notification</label>
            <label class="check full"><input type="checkbox" name="ring_pod" checked> Send to the voice pod</label>
            <label class="check full"><input type="checkbox" name="ring_phone" checked> Ring on my phone</label>
            <label class="check full"><input type="checkbox" name="keep" checked> Keep it after it finishes, so I can start it again</label>
            <p class="g-form-error" role="alert" hidden></p>
            <div class="g-form-actions">
                <button type="button" class="btn-danger clock-delete hidden" id="timer-delete">Delete</button>
                <button type="button" class="btn" data-close>Cancel</button>
                <button type="submit" class="btn" value="save">Save</button>
                <button type="submit" class="btn-primary" value="start">Save and start</button>
            </div>
        </form>
    <?php require __DIR__ . '/partials/modal-close.php'; ?>
</main>
<?php require __DIR__ . '/partials/app-shell-close.php'; ?>

<script type="application/json" id="focus-clock-config"><?= $focusClockJson ?></script>

<?php require __DIR__ . '/partials/appearance-scripts.php'; ?>
<script src="/assets/js/focus-clock-tz.js?v=<?= e($assetVer) ?>" defer></script>
<script src="/assets/js/clock-alarm.js?v=<?= e($assetVer) ?>" defer></script>
<script src="/assets/js/clock-page.js?v=<?= e($assetVer) ?>" defer></script>
<script src="/assets/js/clock-timers.js?v=<?= e($assetVer) ?>" defer></script>
<script src="/assets/js/lifedash-api.js?v=<?= e($assetVer) ?>" defer></script>
<script src="/assets/js/lifedash-realtime.js?v=<?= e($assetVer) ?>" defer></script>
</body>
</html>
