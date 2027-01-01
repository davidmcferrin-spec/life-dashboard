<?php
/**
 * The vault as a 3D brain. Each folder is a nebula, and a page lights up when it is read or written.
 *
 * @var array<string, mixed> $user
 */

$prefs         = new \Dashboard\Settings\PreferenceService(\Dashboard\DB\Database::getInstance());
$themePref     = $prefs->getTheme((int) $user['id']);
$starfieldPref = $prefs->getStarfield((int) $user['id']);
$pageTitle     = 'Brain';
$extraStyles   = ['/assets/css/lifedash.css'];
?>
<?php require __DIR__ . '/partials/head.php'; ?>
<body class="page glass-shell brain-page brain-screen min-h-screen">

<?php require __DIR__ . '/partials/app-shell-open.php'; ?>

<div id="brain-space" class="brain-space">
    <canvas id="brain-gl" aria-hidden="true"></canvas>
    <canvas id="brain-sky" tabindex="0" role="application" aria-label="Your vault as a brain. Drag to turn it, scroll to fly in, W A S D to move, and Escape to go back. To open a page by name, use Find a page."></canvas>

    <div class="brain-space-top">
        <nav id="brain-crumb" class="brain-glass brain-crumb" aria-label="Where you are"></nav>
        <div class="brain-glass brain-seek" id="brain-seek">
            <input id="brain-search" type="search" placeholder="Find a page" aria-label="Find a page" autocomplete="off" aria-controls="brain-found">
            <ul id="brain-found"></ul>
        </div>
        <div class="brain-glass brain-acts">
            <button type="button" id="brain-follow" aria-pressed="false">Follow AI</button>
            <button type="button" id="brain-replay" aria-pressed="false">Replay today</button>
        </div>
        <p id="brain-note" class="brain-glass brain-note" role="status" hidden></p>
    </div>

    <aside id="brain-side" class="brain-glass brain-about" aria-label="This page" hidden></aside>

    <section id="brain-feed" class="brain-glass brain-feed" aria-label="Activity" hidden>
        <h2>Activity</h2>
        <div id="brain-feed-rows"></div>
    </section>

    <p id="brain-keys" class="brain-keys">Drag to turn, scroll to fly in, right-drag to slide<br>W A S D to fly, Q and E for down and up, Esc to go back</p>

    <div id="brain-none" class="brain-none" hidden>
        <p>This browser has 3D graphics turned off, so the brain cannot be drawn.</p>
        <a class="g-btn" href="/brain">Open the vault</a>
    </div>
</div>
<?php require __DIR__ . '/partials/app-shell-close.php'; ?>

<?php require __DIR__ . '/partials/appearance-scripts.php'; ?>
<script src="/assets/js/lifedash-api.js?v=<?= e($assetVer) ?>"></script>
<script src="/assets/js/brain-markdown.js?v=<?= e($assetVer) ?>"></script>
<script src="/assets/js/brain-nebula.js?v=<?= e($assetVer) ?>"></script>
<script src="/assets/js/brain-space.js?v=<?= e($assetVer) ?>"></script>
<script src="/assets/js/lifedash-realtime.js?v=<?= e($assetVer) ?>"></script>
</body>
</html>
