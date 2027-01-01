<?php
/** @var array<string, mixed> $user */
$pageTitle = 'Hidden workouts';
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
<div class="health-page" id="health-hidden">
    <p class="ld-error hidden" id="health-review-error" role="alert"></p>
    <div id="health-hidden-body"><p class="rv-empty">Loading hidden workouts.</p></div>
</div>
<?php require __DIR__ . '/partials/glass-shell-close.php'; ?>
<?php require __DIR__ . '/partials/appearance-scripts.php'; ?>
<script src="/assets/js/lifedash-api.js?v=<?= e($assetVer) ?>"></script>
<script src="/assets/js/lifedash-realtime.js?v=<?= e($assetVer) ?>"></script>
<script src="/assets/js/review.js?v=<?= e($assetVer) ?>"></script>
<script src="/assets/js/health-review.js?v=<?= e($assetVer) ?>"></script>
</body>
</html>
