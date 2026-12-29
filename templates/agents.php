<?php
/** @var array<string, mixed> $user */
$pageTitle = 'Agents';
?>
<?php require __DIR__ . '/partials/head.php'; ?>
<body class="page glass-shell min-h-screen">
<?php require __DIR__ . '/partials/app-shell-open.php'; ?>
<main class="dash-main mx-auto py-6 platform-page" id="agents-app">
    <?php $pageEyebrow = 'Fleet'; $pageHeading = 'Agents'; require __DIR__ . '/partials/page-heading.php'; ?>
    <p class="platform-lead">OpenCode, Claude Code, Grok CLI, Ollama, and Hermes on this machine. Status and the cost log are read-only. A coding job runs only after you approve it, and the OpenCode web UI is on the LAN at port 4096, with basic auth. A connecting key needs an agents grant. A run also needs confirm.</p>
    <p id="agents-error" class="ld-error hidden"></p>

    <article class="platform-card" id="agents-unified">
        <p class="platform-kicker">On this machine</p>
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
        <p id="agents-access" class="platform-meta agents-access"></p>
        <p class="platform-meta"><a href="/settings/agents#opencode">OpenCode settings</a></p>
    </article>

    <section class="platform-card" id="agents-activity">
        <p class="platform-kicker">Session log</p>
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

    <section class="platform-card" id="agents-jobs">
        <p class="platform-kicker">Coding jobs</p>
        <p class="platform-meta">Queue a coding job, a quick job, a read-only review, or a preflight lint and test. Nothing runs until you check approve and submit. The cap is on the status card. Review and preflight stay on OpenCode. A blank model uses the saved model for that kind.</p>
        <form class="platform-form" id="agents-queue">
            <label class="block ld-field">
                <span>Repo</span>
                <select class="input" name="repo" id="agents-repo" required></select>
            </label>
            <div class="ld-form-grid">
                <label class="block ld-field">
                    <span>Worker</span>
                    <select class="input" name="backend" id="agents-backend">
                        <option value="opencode">OpenCode</option>
                        <option value="claude">Claude Code</option>
                        <option value="grok">Grok CLI</option>
                    </select>
                </label>
                <label class="block ld-field">
                    <span>Kind</span>
                    <select class="input" name="kind" id="agents-kind">
                        <option value="code">Coding</option>
                        <option value="quick">Quick</option>
                        <option value="review">Read-only review</option>
                        <option value="preflight">Preflight lint and test</option>
                    </select>
                </label>
            </div>
            <label class="block ld-field">
                <span>Model</span>
                <input class="input" name="model" id="agents-model" list="agents-models" maxlength="161" spellcheck="false" placeholder="Leave blank to use the model for this kind">
                <p class="text-muted text-xs" id="agents-model-note">Blank uses the model saved for this kind.</p>
                <datalist id="agents-models"></datalist>
            </label>
            <label class="block ld-field">
                <span>Title</span>
                <input class="input" name="title" maxlength="200" placeholder="Title">
            </label>
            <label class="block ld-field">
                <span>Prompt</span>
                <textarea class="input" name="prompt" maxlength="8000" required placeholder="What should this job do?"></textarea>
            </label>
            <button class="btn" type="submit"><span class="agents-mark" aria-hidden="true"><?php readfile(__DIR__ . '/../public/assets/vendor/lucide/terminal.svg'); ?></span>Queue for approval</button>
        </form>
        <div id="agents-job-list" class="agents-job-list"></div>
    </section>

    <form class="platform-card platform-form" id="agents-send">
        <p class="platform-kicker">Hermes</p>
        <textarea class="input" name="message" maxlength="8000" placeholder="Message" required></textarea>
        <div class="platform-actions">
            <button class="btn-primary" type="submit">Send</button>
            <button class="btn" type="button" id="agents-poll">Poll</button>
            <button class="btn" type="button" id="agents-stop">Stop</button>
        </div>
    </form>
    <form class="platform-card platform-form" id="agents-ask">
        <p class="platform-kicker">OpenClaw</p>
        <textarea class="input" name="prompt" maxlength="4000" placeholder="Prompt" required></textarea>
        <button class="btn-primary" type="submit">Ask</button>
    </form>
    <pre class="platform-card platform-pre" id="agents-output"></pre>
</main>
<?php require __DIR__ . '/partials/app-shell-close.php'; ?>
<?php require __DIR__ . '/partials/appearance-scripts.php'; ?>
<script src="/assets/js/lifedash-api.js?v=<?= e($assetVer) ?>"></script>
<script src="/assets/js/agents-fleet.js?v=<?= e($assetVer) ?>"></script>
</body>
</html>
