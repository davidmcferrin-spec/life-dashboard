<?php
/** @var array<string, mixed> $user */
$pageTitle = 'Audit';
$active = 'audit';
$settingsAutosave = false;
$settingsFooterNote = 'This log is read-only.';
require __DIR__ . '/_shell-top.php';
?>
            <?php $pageEyebrow = 'Account'; $pageHeading = 'Audit'; require __DIR__ . '/../partials/page-heading.php'; ?>
            <p class="platform-lead">What each key did. This list is read-only. It does not change access and it does not revoke a key. Set access or revoke a connection on <a href="/settings/agents">AI connections</a>.</p>
            <p id="audit-error" class="ld-error hidden" role="alert"></p>
            <section id="tool-usage" class="platform-card" aria-labelledby="tool-usage-title">
                <div class="usage-head">
                    <h2 id="tool-usage-title" class="section-title">Tool use</h2>
                    <select id="usage-key" class="input" aria-label="Key">
                        <option value="">All keys</option>
                    </select>
                    <select id="usage-days" class="input" aria-label="Period">
                        <option value="1">Today (UTC)</option>
                        <option value="7">Last 7 days</option>
                        <option value="30" selected>Last 30 days</option>
                        <option value="90">Last 90 days</option>
                        <option value="365">Last year</option>
                    </select>
                </div>
                <p id="usage-totals" class="platform-meta" aria-live="polite"></p>
                <div class="g-table-wrap">
                    <table class="g-table usage-table">
                        <thead><tr><th scope="col">Tool</th><th scope="col">Key</th><th scope="col" class="num">Calls</th><th scope="col" class="num">Failed</th><th scope="col">Last used</th></tr></thead>
                        <tbody id="usage-rows"></tbody>
                    </table>
                </div>
                <button type="button" id="usage-more" class="btn text-sm" hidden></button>
            </section>
            <section class="platform-card" aria-labelledby="audit-title">
                <h2 id="audit-title" class="section-title">Latest actions</h2>
                <div id="audit-app"></div>
            </section>
<?php
$settingsScripts = [
    '/assets/js/lifedash-api.js?v=' . $assetVer,
    '/assets/js/audit.js?v=' . $assetVer,
];
require __DIR__ . '/_shell-bottom.php';
