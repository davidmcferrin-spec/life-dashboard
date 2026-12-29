<?php
$pageTitle = 'Repositories';
$repoRoot = (string) (($github ?? [])['root'] ?? '/srv/dev/sandbox');
?>
<?php require __DIR__ . '/partials/head.php'; ?>
<body class="page glass-shell min-h-screen">
<?php require __DIR__ . '/partials/app-shell-open.php'; ?>
<main class="dash-main repo-page py-6">
    <?php $pageEyebrow = 'Code'; $pageHeading = 'Repositories'; require __DIR__ . '/partials/page-heading.php'; ?>
    <p class="platform-lead">GitHub checkouts in <?= e($repoRoot) ?>. Push asks first, and it stays off main and master.</p>
    <div class="repo-layout" data-repos data-repo-root="<?= e($repoRoot) ?>">
        <section class="platform-card">
            <h2 class="section-title">Clone</h2>
            <p class="text-muted text-xs">Manual clone, when the repository is not in the GitHub list.</p>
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
            <p class="text-muted text-xs">The token, the directory, and the owner list are saved under <a href="/settings/agents#github-repos">Settings, AI connections</a>.</p>
            <?php if (empty(($github ?? ['token_set' => false])['token_set'])): ?>
            <?php require __DIR__ . '/partials/github-token-help.php'; ?>
            <?php endif; ?>
        </section>
        <div class="repo-column">
            <section class="platform-card" data-github>
                <div class="repo-github-head">
                    <h2 class="section-title">GitHub repositories</h2>
                    <button type="button" class="btn repo-icon-btn" data-github-refresh>
                        <span class="repo-icon" data-icon="refresh-cw"></span>
                        Refresh
                    </button>
                </div>
                <label class="settings-field">Filter
                    <input class="input" data-github-q autocomplete="off" spellcheck="false" placeholder="Owner, name, or description">
                </label>
                <p class="repo-note" data-github-note>Loading GitHub repositories…</p>
                <div class="repo-list" data-github-list></div>
            </section>
            <section>
                <h2 class="section-title">On this machine</h2>
                <p class="repo-note" data-list-note>Loading repositories…</p>
                <div class="repo-list" data-list></div>
            </section>
        </div>
    </div>
    <div class="app-modal hidden" data-delete-modal role="dialog" aria-modal="true" aria-labelledby="repo-delete-title">
        <div class="app-modal-backdrop" data-close aria-hidden="true"></div>
        <div class="app-modal-panel surface">
            <div class="flex items-center justify-between gap-3">
                <h2 class="section-title" id="repo-delete-title">Delete repository</h2>
                <button type="button" class="app-modal-close" data-close aria-label="Close"><?php readfile(__DIR__ . '/../public/assets/vendor/lucide/x.svg'); ?></button>
            </div>
            <p>This removes that directory from the server.</p>
            <p class="mono" data-delete-path></p>
            <p class="repo-note" data-delete-note></p>
            <div class="repo-actions">
                <button type="button" class="btn" data-close>Cancel</button>
                <button type="button" class="btn" data-delete-confirm>Delete</button>
            </div>
        </div>
    </div>
    <div class="app-modal hidden" data-move-modal role="dialog" aria-modal="true" aria-labelledby="repo-move-title">
        <div class="app-modal-backdrop" data-close aria-hidden="true"></div>
        <div class="app-modal-panel surface">
            <div class="flex items-center justify-between gap-3">
                <h2 class="section-title" id="repo-move-title">Move or rename</h2>
                <button type="button" class="app-modal-close" data-close aria-label="Close"><?php readfile(__DIR__ . '/../public/assets/vendor/lucide/x.svg'); ?></button>
            </div>
            <form class="platform-form" data-move-form>
                <label class="settings-field">New name
                    <input class="input" name="name" autocomplete="off" spellcheck="false">
                </label>
                <label class="settings-field">Destination directory
                    <input class="input" name="destination" autocomplete="off" spellcheck="false" placeholder="<?= e($repoRoot) ?>">
                </label>
                <p class="text-muted text-xs">Leave the destination blank to rename inside <?= e($repoRoot) ?>. Another directory has to be on the filesystem allowlist with write permission.</p>
                <p class="repo-note" data-move-note></p>
                <div class="repo-actions">
                    <button type="button" class="btn" data-close>Cancel</button>
                    <button type="submit" class="btn-primary">Move</button>
                </div>
            </form>
        </div>
    </div>
</main>
<?php require __DIR__ . '/partials/app-shell-close.php'; ?>
<?php require __DIR__ . '/partials/appearance-scripts.php'; ?>
<script src="/assets/js/lifedash-api.js?v=<?= e($assetVer) ?>"></script>
<script src="/assets/js/repos.js?v=<?= e($assetVer) ?>"></script>
</body>
</html>
