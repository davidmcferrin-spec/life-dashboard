<?php
/** @var array<string, mixed> $user */
$pageTitle = 'Agents';
?>
<?php require __DIR__ . '/partials/head.php'; ?>
<body class="page glass-shell min-h-screen">
<?php require __DIR__ . '/partials/app-shell-open.php'; ?>
<main class="dash-main platform-page" id="agents-app">
    <header class="g-page-head">
        <div><h1 class="g-page-title">Agents</h1><p class="g-page-sub">A job waits here until you approve it.</p></div>
        <div class="g-head-actions"><button type="button" class="btn" data-modal-open="agents-message-modal">Message an agent</button><button type="button" class="btn-primary" data-modal-open="agents-job-modal">New job</button></div>
    </header>
    <p id="agents-error" class="ld-error hidden" role="alert"></p>
    <section class="platform-card" id="agents-jobs">
        <h2>Jobs</h2>
        <div id="agents-job-list" class="agents-job-list"></div>
    </section>
    <article class="platform-card" id="agents-unified">
        <h2>On this machine</h2>
        <div class="agents-unified-grid">
            <section>
                <h2 class="agents-section-title"><span class="agents-mark" aria-hidden="true"><?php readfile(__DIR__ . '/../public/assets/vendor/lucide/server.svg'); ?></span>OpenCode</h2>
                <div id="agents-opencode" class="platform-meta">Loading…</div>
            </section>
            <section>
                <h2 class="agents-section-title"><span class="agents-mark" aria-hidden="true"><?php readfile(__DIR__ . '/../public/assets/vendor/lucide/gauge.svg'); ?></span>Ollama</h2>
                <div id="agents-ollama" class="platform-meta">Loading…</div>
            </section>
            <section>
                <h2 class="agents-section-title"><span class="agents-mark" aria-hidden="true"><?php readfile(__DIR__ . '/../public/assets/vendor/lucide/command.svg'); ?></span>Claude Code</h2>
                <div id="agents-claude" class="platform-meta">Loading…</div>
            </section>
            <section>
                <h2 class="agents-section-title"><span class="agents-mark" aria-hidden="true"><?php readfile(__DIR__ . '/../public/assets/vendor/lucide/sparkles.svg'); ?></span>Grok CLI</h2>
                <div id="agents-grok" class="platform-meta">Loading…</div>
            </section>
            <section>
                <h2 class="agents-section-title"><span class="agents-mark" aria-hidden="true"><?php readfile(__DIR__ . '/../public/assets/vendor/lucide/bot.svg'); ?></span>Hermes</h2>
                <div id="agents-hermes" class="platform-meta">Loading…</div>
            </section>
        </div>
        <details class="platform-meta"><summary>How to reach the OpenCode web UI</summary>
            <p id="agents-access" class="agents-access"></p>
            <p><a href="/settings/agents#opencode">OpenCode settings</a></p>
        </details>
    </article>
    <section class="platform-card" id="agents-activity">
        <h2>Session log</h2>
        <p id="agents-totals" class="platform-meta">All time: loading usage…</p>
        <div class="agents-table-wrap">
            <table class="platform-table">
                <thead>
                    <tr>
                        <th>When</th>
                        <th>Source</th>
                        <th>Steps</th>
                        <th>Duration</th>
                        <th>Model</th>
                        <th>Tokens</th>
                        <th>Cost</th>
                    </tr>
                </thead>
                <tbody id="agents-runs"></tbody>
            </table>
        </div>
    </section>
    <?php $modalId = 'agents-job-modal'; $modalTitle = 'New job'; require __DIR__ . '/partials/modal-open.php'; ?>
        <form class="g-form" id="agents-queue">
            <label class="full">
                <span>Repo</span>
                <select class="input" name="repo" id="agents-repo" required></select>
            </label>
            
                <label>
                    <span>Worker</span>
                    <select class="input" name="backend" id="agents-backend">
                        <option value="opencode">OpenCode</option>
                        <option value="claude">Claude Code</option>
                        <option value="grok">Grok CLI</option>
                    </select>
                </label>
                <label>
                    <span>Kind</span>
                    <select class="input" name="kind" id="agents-kind">
                        <option value="code">Coding</option>
                        <option value="quick">Quick</option>
                        <option value="review">Read-only review</option>
                        <option value="preflight">Preflight lint and test</option>
                    </select>
                </label>
            <label class="full">
                <span>Model</span>
                <input class="input" name="model" id="agents-model" list="agents-models" maxlength="161" spellcheck="false" placeholder="Leave blank to use the model for this kind">
                <p class="text-muted text-xs" id="agents-model-note">Blank uses the model saved for this kind.</p>
                <datalist id="agents-models"></datalist>
            </label>
            <label class="full">
                <span>Title</span>
                <input class="input" name="title" maxlength="200" placeholder="Optional">
            </label>
            <label class="full">
                <span>Prompt</span>
                <textarea class="input" name="prompt" maxlength="8000" rows="5" required placeholder="What should this job do?"></textarea>
            </label>
            <p class="g-form-error" hidden></p>
            <div class="g-form-actions"><button type="button" class="btn" data-close>Cancel</button><button class="btn-primary" type="submit">Queue for approval</button></div>
        </form>
    <?php require __DIR__ . '/partials/modal-close.php'; ?>
    <?php $modalId = 'agents-message-modal'; $modalTitle = 'Message an agent'; require __DIR__ . '/partials/modal-open.php'; ?>
    <form class="g-form" id="agents-send">
        <textarea class="input full" name="message" maxlength="8000" aria-label="Message Hermes" rows="3" placeholder="Message Hermes" required></textarea>
        <div class="g-form-actions">
            <button class="btn" type="button" id="agents-poll">Check for a reply</button>
            <button class="btn" type="button" id="agents-stop">Stop</button>
            <button class="btn-primary" type="submit">Send</button>
        </div>
    </form>
    <form class="g-form" id="agents-ask">
        <textarea class="input full" name="prompt" maxlength="4000" aria-label="Ask OpenClaw" rows="3" placeholder="Ask OpenClaw" required></textarea>
        <div class="g-form-actions"><button class="btn-primary" type="submit">Ask</button></div>
    </form>
        <pre class="platform-pre" id="agents-output" aria-live="polite"></pre>
        <p class="g-form-error" hidden></p>
    <?php require __DIR__ . '/partials/modal-close.php'; ?>
</main>
<?php require __DIR__ . '/partials/app-shell-close.php'; ?>
<?php require __DIR__ . '/partials/appearance-scripts.php'; ?>
<script src="/assets/js/lifedash-api.js?v=<?= e($assetVer) ?>"></script>
<script src="/assets/js/agents-fleet.js?v=<?= e($assetVer) ?>"></script>
</body>
</html>
