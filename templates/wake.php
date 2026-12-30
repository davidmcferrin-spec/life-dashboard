<?php
/** @var array<string, mixed> $user */
$pageTitle = 'Wake';
?>
<?php require __DIR__ . '/partials/head.php'; ?>
<body class="page glass-shell min-h-screen">
<?php require __DIR__ . '/partials/app-shell-open.php'; ?>
<main class="dash-main mx-auto py-6 platform-page">
    <?php $pageEyebrow = 'LAN'; $pageHeading = 'Wake'; require __DIR__ . '/partials/page-heading.php'; ?>
    <section class="platform-card wake-hub-page">
        <?php $wakeRemote = true; require __DIR__ . '/partials/wake-hub-card.php'; ?>
    </section>
</main>
<?php require __DIR__ . '/partials/app-shell-close.php'; ?>
<?php require __DIR__ . '/partials/appearance-scripts.php'; ?>
<script src="/assets/js/wake-hub.js?v=<?= e($assetVer) ?>"></script>
</body>
</html>
