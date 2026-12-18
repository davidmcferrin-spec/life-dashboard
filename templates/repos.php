<?php
$pageTitle = 'Repositories';
?>
<?php require __DIR__ . '/partials/head.php'; ?>
<body class="page min-h-screen">
<?php require __DIR__ . '/partials/app-shell-open.php'; ?>
<main class="dash-main repo-page py-6">
    <?php $pageEyebrow = 'Code'; $pageHeading = 'Repositories'; require __DIR__ . '/partials/page-heading.php'; ?>
    <p class="platform-lead">GitHub checkouts in /srv/dev. Push asks first, and it stays off main and master.</p>
    <div class="repo-layout" data-repos>
        <section class="platform-card">
            <h2 class="section-title">Clone</h2>
            <form class="platform-form" data-clone>
                <label class="settings-field">Owner
                    <input class="input" name="owner" autocomplete="off" spellcheck="false" value="davidmcferrin-spec">
                </label>
                <label class="settings-field">Repository
                    <input class="input" name="repo" autocomplete="off" spellcheck="false" placeholder="life-dashboard">
                </label>
                <label class="settings-field">Directory
                    <input class="input" name="name" autocomplete="off" spellcheck="false" placeholder="Same as the repository">
                </label>
                <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="add_to_allowlist" value="1"> Add to the filesystem allowlist</label>
                <button type="submit" class="btn-primary">Clone</button>
                <p class="repo-note" data-clone-note></p>
            </form>
            <p class="text-muted text-xs">The token and the owner list are saved under <a href="/settings/agents#github-repos">Settings, AI connections</a>.</p>
            <?php if (empty(($github ?? ['token_set' => false])['token_set'])): ?>
            <?php require __DIR__ . '/partials/github-token-help.php'; ?>
            <?php endif; ?>
        </section>
        <section>
            <p class="repo-note" data-list-note>Loading repositories…</p>
            <div class="repo-list" data-list></div>
        </section>
    </div>
</main>
<?php require __DIR__ . '/partials/app-shell-close.php'; ?>
<?php require __DIR__ . '/partials/appearance-scripts.php'; ?>
<script src="/assets/js/lifedash-api.js?v=<?= e($assetVer) ?>"></script>
<script src="/assets/js/repos.js?v=<?= e($assetVer) ?>"></script>
</body>
</html>
