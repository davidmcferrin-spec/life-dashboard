<?php
/**
 * Agent tokens, the MCP prompt, and the audit trail.
 *
 * @var array<string, mixed> $user
 */

use Dashboard\Config;
use Dashboard\Mcp\PlainHttp;

$mcpPublic = Config::maybe('MCP_PUBLIC_URL');
$mcpPublic = is_string($mcpPublic) ? trim($mcpPublic) : '';
$mcpPort   = Config::maybe('MCP_PORT') ?: '8765';
$mcpLocal  = 'http://127.0.0.1:' . $mcpPort . '/mcp';

$pageTitle   = 'AI connections';
$active      = 'agents';
$extraStyles = ['/assets/css/lifedash.css'];
$flash = null;
if (session_status() === PHP_SESSION_ACTIVE && isset($_SESSION['settings_flash'])) {
    $flash = $_SESSION['settings_flash'];
    unset($_SESSION['settings_flash']);
}
$opencode = $opencode ?? \Dashboard\Agents\OpenCodeSettings::present([]);
$filesystem = $filesystem ?? \Dashboard\Mcp\FilesystemSettings::present([]);
$github = $github ?? ['token_set' => false, 'token_hint' => '', 'owners' => ['davidmcferrin-spec']];

require __DIR__ . '/_shell-top.php';
?>

            <header class="mb-4">
                <?php $pageEyebrow = 'Settings'; $pageHeading = 'AI connections'; require __DIR__ . '/../partials/page-heading.php'; ?>
                <p class="text-muted text-sm mt-1">
                    Set access on each key and revoke a key here. The secret is shown once and is not stored in the page.
                    <a href="/settings/audit">Audit</a> lists what those keys did and does not change access.
                    A bearer token lets Claude or Grok use the same dashboard data as this account.
                    Read and write covers every area, including money, todos, habits, and widgets.
                    Read only cannot change anything.
                    The full token appears once, in a dialog. Writes are marked <span class="text-secondary">source=ai</span> and listed below.
                    If a token is already in the list and you never copied it, revoke it and create a new one.
                    An admin can change the name and scopes of an active token. The secret stays the same and is not shown again.
                    Delete removes a revoked token. The audit log keeps its name.
                </p>
            </header>

            <?php
            $plainHttp = $plainHttp ?? ['allowed' => true, 'source' => 'config', 'config' => true];
            $plainAllowed = !empty($plainHttp['allowed']);
            $plainSource = PlainHttp::sourceText(
                $plainAllowed,
                (string) ($plainHttp['source'] ?? 'config'),
                !empty($plainHttp['config'])
            );
            ?>
            <section class="settings-block mb-4" id="plain-http">
                <h2 class="section-title">Plain HTTP</h2>
                <p class="text-muted text-sm mt-1">
                    Grok and other clients can keep using <span class="mono">http://&lt;lan-ip&gt;:8765/mcp</span> until this is off.
                    This switch is the setting for every account on this server.
                    A signed-in browser is required. An agent token cannot change it.
                </p>
                <form method="POST" action="/settings/agents/plain-http" class="mt-3 space-y-2">
                    <input type="hidden" name="_csrf" value="<?= e(csrfToken()) ?>">
                    <label class="flex items-center gap-2 text-sm text-primary">
                        <input type="checkbox" id="allow-plain-http" name="allow_plain_http" value="1"<?= $plainAllowed ? ' checked' : '' ?>>
                        <span>Allow plain HTTP MCP access (LAN IP)</span>
                    </label>
                    <p id="plain-http-source" class="text-muted text-xs">Effective: <?= e($plainSource) ?></p>
                    <p class="text-muted text-xs">
                        Off answers plain HTTP with 403. The service keeps listening on
                        <span class="mono">0.0.0.0:<?= e((string) $mcpPort) ?></span>.
                        Saving applies that without a restart.
                        <?php if ($mcpPublic !== ''): ?>
                            Clients should use <span class="mono"><?= e($mcpPublic) ?></span>.
                        <?php else: ?>
                            Set the MCP URL on Settings → Setup so clients know the HTTPS address.
                        <?php endif; ?>
                    </p>
                    <button type="submit" class="btn text-sm">Save</button>
                </form>
            </section>

            <section class="settings-block mb-4" id="opencode">
                <h2 class="section-title">OpenCode</h2>
                <p class="text-muted text-sm mt-1">
                    <?= e((string) $opencode['detail']) ?>
                    The shared server is expected at <span class="mono"><?= e((string) $opencode['local_url']) ?></span>.
                    Coding jobs run <span class="mono">opencode run --attach</span> against that loopback address, and only after you approve them.
                    A review uses <span class="mono">/etc/lifedash/opencode-review</span> and does not attach.
                    Preflight runs <span class="mono">lifedash-preflight</span>.
                    The server port is 4096. A different port is refused.
                    The concurrency cap defaults to 1 so a local model does not stack on this machine.
                </p>
                <?php if ((int) ($user['is_admin'] ?? 0) === 1): ?>
                <?php $hint = (string) ($opencode['password_hint'] ?? ''); ?>
                <form method="POST" action="/settings/agents/opencode" class="mt-3 space-y-3" autocomplete="off">
                    <input type="hidden" name="_csrf" value="<?= e(csrfToken()) ?>">
                    <input type="hidden" name="access" value="<?= e((string) $opencode['access']) ?>">
                    <label class="block ld-field">
                        <span>Binary</span>
                        <input class="input w-full" name="binary" required maxlength="180" spellcheck="false" value="<?= e((string) $opencode['binary']) ?>">
                    </label>
                    <label class="block ld-field">
                        <span>Default worker</span>
                        <select class="input w-full" name="backend">
                            <?php foreach (['opencode' => 'OpenCode', 'claude' => 'Claude Code', 'grok' => 'Grok CLI'] as $backendId => $backendLabel): ?>
                                <option value="<?= e($backendId) ?>"<?= (string) ($opencode['backend'] ?? 'opencode') === $backendId ? ' selected' : '' ?>><?= e($backendLabel) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <div class="block ld-field" id="opencode-model-field" data-opencode-model-field data-model-name="model">
                        <span>OpenCode model</span>
                        <div class="opencode-model-row">
                            <select class="input w-full hidden" data-opencode-model-select hidden aria-label="OpenCode model"></select>
                            <input class="input w-full" name="model" data-opencode-model-text required maxlength="161" spellcheck="false" value="<?= e((string) $opencode['model']) ?>">
                            <button type="button" class="btn text-sm" data-opencode-models-refresh><?php readfile(__DIR__ . '/../../public/assets/vendor/lucide/refresh-cw.svg'); ?>Refresh</button>
                        </div>
                        <p class="text-muted text-xs" data-opencode-models-note>A provider and model, such as ollama/lifedash-coder. Refresh loads the live list for every model below.</p>
                    </div>
                    <?php
                    $agentModels = is_array($opencode['agent_models'] ?? null) ? $opencode['agent_models'] : [];
                    $tiers = is_array($opencode['auto_router_tiers'] ?? null) ? $opencode['auto_router_tiers'] : [];
                    $modelSlot = static function (string $name, string $label, string $value): void {
                        ?>
                        <div class="block ld-field" data-opencode-model-field data-model-name="<?= e($name) ?>" data-model-optional="1">
                            <span><?= e($label) ?></span>
                            <div class="opencode-model-row">
                                <select class="input w-full hidden" data-opencode-model-select hidden aria-label="<?= e($label) ?>"></select>
                                <input class="input w-full" name="<?= e($name) ?>" data-opencode-model-text maxlength="161" spellcheck="false" value="<?= e($value) ?>" placeholder="Default">
                            </div>
                        </div>
                        <?php
                    };
                    ?>
                    <div class="opencode-routing">
                        <p class="platform-kicker">Job models</p>
                        <p class="text-muted text-xs">Blank uses the default model. A job can still name its own model.</p>
                        <div class="ld-form-grid">
                            <?php $modelSlot('model_code', 'Coding', (string) ($opencode['model_code'] ?? '')); ?>
                            <?php $modelSlot('model_review', 'Review', (string) ($opencode['model_review'] ?? '')); ?>
                            <?php $modelSlot('model_preflight', 'Preflight', (string) ($opencode['model_preflight'] ?? '')); ?>
                            <?php $modelSlot('model_quick', 'Quick', (string) ($opencode['model_quick'] ?? '')); ?>
                        </div>
                    </div>
                    <div class="opencode-routing">
                        <p class="platform-kicker">OpenCode roles</p>
                        <p class="text-muted text-xs">Blank leaves that OpenCode role on its own default. Small model is for lightweight background work.</p>
                        <div class="ld-form-grid">
                            <?php $modelSlot('small_model', 'Small model', (string) ($opencode['small_model'] ?? '')); ?>
                            <?php $modelSlot('agent_plan', 'Plan', (string) ($agentModels['plan'] ?? '')); ?>
                            <?php $modelSlot('agent_build', 'Build', (string) ($agentModels['build'] ?? '')); ?>
                            <?php $modelSlot('agent_explore', 'Explore', (string) ($agentModels['explore'] ?? '')); ?>
                            <?php $modelSlot('agent_review', 'Review role', (string) ($agentModels['review'] ?? '')); ?>
                        </div>
                    </div>
                    <div class="opencode-routing" id="opencode-auto-router">
                        <p class="platform-kicker">Auto-Model Routing</p>
                        <?php $plugin = (string) ($opencode['auto_router_plugin'] ?? 'none'); ?>
                        <label class="block ld-field">
                            <span>Plugin</span>
                            <select class="input w-full" name="auto_router_plugin" data-opencode-router-plugin>
                                <?php foreach (['none' => 'None', 'opencode-auto-model' => 'opencode-auto-model', 'opencode-auto-router' => 'opencode-auto-router'] as $pluginId => $pluginLabel): ?>
                                    <option value="<?= e($pluginId) ?>"<?= $plugin === $pluginId ? ' selected' : '' ?>><?= e($pluginLabel) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </label>
                        <div class="ld-form-grid">
                            <?php $modelSlot('auto_router_decider', 'Decider', (string) ($opencode['auto_router_decider'] ?? '')); ?>
                            <?php $modelSlot('auto_router_fallback', 'Fallback', (string) ($opencode['auto_router_fallback'] ?? '')); ?>
                            <?php $modelSlot('tier_simple', 'Simple', (string) ($tiers['simple'] ?? '')); ?>
                            <?php $modelSlot('tier_medium', 'Medium', (string) ($tiers['medium'] ?? '')); ?>
                            <?php $modelSlot('tier_complex', 'Complex', (string) ($tiers['complex'] ?? '')); ?>
                            <?php $modelSlot('tier_reasoning', 'Reasoning', (string) ($tiers['reasoning'] ?? '')); ?>
                        </div>
                        <?php $notice = (string) ($opencode['config_notice'] ?? ''); ?>
                        <?php if ($notice !== ''): ?>
                        <p class="text-muted text-xs" role="status"><?= e($notice) ?></p>
                        <?php endif; ?>
                        <pre class="opencode-preview" id="opencode-routing-preview"><?= e((string) json_encode($opencode['routing_preview'] ?? [], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)) ?></pre>
                    </div>
                    <div class="ld-form-grid">
                        <label class="block ld-field">
                            <span>LAN port</span>
                            <input class="input w-full" name="port" required inputmode="numeric" readonly value="4096">
                            <p class="text-muted text-xs">Fixed. systemd and UFW use 4096.</p>
                        </label>
                        <label class="block ld-field">
                            <span>Job cap</span>
                            <input class="input w-full" name="concurrency" required inputmode="numeric" min="1" max="4" value="<?= e((string) $opencode['concurrency']) ?>">
                        </label>
                    </div>
                    <?php $discoveredRepos = is_array($opencode['discovered_repos'] ?? null) ? $opencode['discovered_repos'] : []; ?>
                    <div class="block ld-field">
                        <span>Repos from /repos</span>
                        <?php if ($discoveredRepos === []): ?>
                        <p class="text-muted text-xs">No git checkouts yet. Clone one on <a class="nav-link" href="/repos">repositories</a> and it is included here.</p>
                        <?php else: ?>
                        <ul class="opencode-repo-list">
                            <?php foreach ($discoveredRepos as $repo): ?>
                            <li><span><?= e((string) ($repo['name'] ?? '')) ?></span><span class="text-muted"><?= e((string) ($repo['path'] ?? '')) ?></span></li>
                            <?php endforeach; ?>
                        </ul>
                        <?php endif; ?>
                    </div>
                    <label class="block ld-field">
                        <span>Additional repos</span>
                        <textarea class="input w-full" name="repos" rows="4" spellcheck="false" placeholder="sandbox /srv/dev/sandbox"><?php
                            foreach ($opencode['additional_repos'] ?? [] as $repo) {
                                echo e((string) $repo['name'] . ' ' . (string) $repo['path']) . "\n";
                            }
                        ?></textarea>
                        <p class="text-muted text-xs">One extra directory per line, under /srv/dev or /var/lib/lifedash/repos. Git checkouts on /repos are already included above.</p>
                    </label>
                    <label class="block ld-field">
                        <span>Web UI password</span>
                        <input class="input w-full" name="password" type="password" spellcheck="false" autocomplete="new-password" placeholder="<?= e($hint === '' ? 'Optional. Leave blank to keep the saved password.' : 'Saved. Leave blank to keep it.') ?>">
                        <p class="secret-field-hint"><?php readfile(__DIR__ . '/../../public/assets/vendor/lucide/lock-keyhole.svg'); ?>Encrypted<?php if ($hint !== ''): ?> <span class="secret-field-mask"><?= e($hint === 'set' ? '••••••••' : '•••••••• ' . $hint) ?></span><?php endif; ?></p>
                    </label>
                    <?php
                    $anthropicHint = (string) ($opencode['anthropic_api_key_hint'] ?? '');
                    $xaiHint = (string) ($opencode['xai_api_key_hint'] ?? '');
                    $cli = \Dashboard\Agents\CliWorker::status($opencode);
                    $cliOpen = \Dashboard\Agents\OpenCodeSettings::cliWorkersOpen(
                        $opencode,
                        !empty($cli['claude']['installed']),
                        !empty($cli['grok']['installed'])
                    );
                    ?>
                    <details class="opencode-cli" id="opencode-cli-workers"<?= $cliOpen ? ' open' : '' ?>>
                        <summary>Optional CLI workers (Claude Code / Grok CLI)</summary>
                        <p class="text-muted text-xs">These keys are only for the standalone claude and grok CLIs. They are not needed when the keys are already configured in OpenCode.</p>
                        <div class="ld-form-grid">
                            <label class="block ld-field">
                                <span>Claude Code model</span>
                                <input class="input w-full" name="claude_model" maxlength="120" spellcheck="false" value="<?= e((string) ($opencode['claude_model'] ?? '')) ?>" placeholder="Optional">
                                <p class="text-muted text-xs"><?= !empty($cli['claude']['installed']) ? 'Installed' . ($cli['claude']['version'] ? ' · ' . e((string) $cli['claude']['version']) : '') : 'Not installed on this machine yet.' ?></p>
                            </label>
                            <label class="block ld-field">
                                <span>Grok CLI model</span>
                                <input class="input w-full" name="grok_model" maxlength="120" spellcheck="false" value="<?= e((string) ($opencode['grok_model'] ?? '')) ?>" placeholder="Optional">
                                <p class="text-muted text-xs"><?= !empty($cli['grok']['installed']) ? 'Installed' . ($cli['grok']['version'] ? ' · ' . e((string) $cli['grok']['version']) : '') : 'Not installed on this machine yet.' ?></p>
                            </label>
                        </div>
                        <div class="ld-form-grid">
                            <label class="block ld-field">
                                <span>Claude Code binary</span>
                                <input class="input w-full" name="claude_binary" maxlength="180" spellcheck="false" value="<?= e((string) ($opencode['claude_binary'] ?? '')) ?>" placeholder="/usr/local/bin/claude">
                            </label>
                            <label class="block ld-field">
                                <span>Grok CLI binary</span>
                                <input class="input w-full" name="grok_binary" maxlength="180" spellcheck="false" value="<?= e((string) ($opencode['grok_binary'] ?? '')) ?>" placeholder="/usr/local/bin/grok">
                            </label>
                        </div>
                        <div class="ld-form-grid">
                            <label class="block ld-field">
                                <span>Anthropic API key</span>
                                <input class="input w-full" name="anthropic_api_key" type="password" spellcheck="false" autocomplete="new-password" placeholder="<?= e($anthropicHint === '' ? 'Optional. Claude Code can use its own login.' : 'Saved. Leave blank to keep it.') ?>">
                                <p class="secret-field-hint"><?php readfile(__DIR__ . '/../../public/assets/vendor/lucide/lock-keyhole.svg'); ?>Encrypted<?php if ($anthropicHint !== ''): ?> <span class="secret-field-mask"><?= e($anthropicHint === 'set' ? '••••••••' : '•••••••• ' . $anthropicHint) ?></span><?php endif; ?></p>
                            </label>
                            <label class="block ld-field">
                                <span>xAI API key</span>
                                <input class="input w-full" name="xai_api_key" type="password" spellcheck="false" autocomplete="new-password" placeholder="<?= e($xaiHint === '' ? 'Optional. Grok CLI can use its own login.' : 'Saved. Leave blank to keep it.') ?>">
                                <p class="secret-field-hint"><?php readfile(__DIR__ . '/../../public/assets/vendor/lucide/lock-keyhole.svg'); ?>Encrypted<?php if ($xaiHint !== ''): ?> <span class="secret-field-mask"><?= e($xaiHint === 'set' ? '••••••••' : '•••••••• ' . $xaiHint) ?></span><?php endif; ?></p>
                            </label>
                        </div>
                    </details>
                    <button type="submit" class="btn text-sm">Save OpenCode</button>
                </form>
                <?php else: ?>
                <p class="text-muted text-xs mt-2">An admin saves the binary, model, port, cap, and password. The password is not shown on this page.</p>
                <?php endif; ?>
            </section>

            <section class="settings-block mb-4" id="filesystem">
                <h2 class="section-title">MCP filesystem</h2>
                <p class="text-muted text-sm mt-1">
                    Directories an agent can read through <span class="mono">fs:read</span>.
                    A directory marked read and write also needs <span class="mono">fs:write</span> before a file can change.
                    Any real directory can be listed, including <span class="mono">/</span>.
                    When one directory sits inside another, the longer path decides read and write.
                    Symlinks, <span class="mono">.git</span>, and <span class="mono">.env</span> files are refused.
                    Each saved directory shows whether it exists, is readable, is writable by lifedash, and is inside open_basedir.
                </p>
                <?php
                $fsOld = null;
                if (session_status() === PHP_SESSION_ACTIVE && isset($_SESSION['old_filesystem_roots']) && is_array($_SESSION['old_filesystem_roots'])) {
                    $fsOld = $_SESSION['old_filesystem_roots'];
                    unset($_SESSION['old_filesystem_roots']);
                }
                $fsRoots = is_array($fsOld) ? $fsOld : ($filesystem['roots'] ?? []);
                $fsMax = \Dashboard\Mcp\FilesystemSettings::MAX_ROOTS;
                $fsSlots = $fsRoots;
                if (count($fsSlots) < $fsMax) {
                    $fsSlots[] = ['name' => '', 'path' => '', 'write' => false];
                }
                $fsCount = count($fsSlots);
                ?>
                <?php if ((int) ($user['is_admin'] ?? 0) === 1): ?>
                <form id="filesystem-form" method="POST" action="/settings/agents/filesystem" class="mt-3 space-y-3" data-fs-max="<?= (int) $fsMax ?>" autocomplete="off">
                    <input type="hidden" name="_csrf" value="<?= e(csrfToken()) ?>">
                    <div class="fs-rows" data-fs-rows>
                        <?php foreach ($fsSlots as $fsIndex => $fsRoot): ?>
                        <?php $fsPath = (string) ($fsRoot['path'] ?? ''); ?>
                        <div class="fs-row" data-fs-row>
                            <label class="block ld-field">
                                <span>Name</span>
                                <input class="input w-full" data-fs-field="name" name="roots[<?= (int) $fsIndex ?>][name]" maxlength="64" spellcheck="false" value="<?= e((string) ($fsRoot['name'] ?? '')) ?>" placeholder="life-dashboard">
                            </label>
                            <div class="block ld-field">
                                <span class="fs-caption">Directory</span>
                                <span class="fs-path">
                                    <input class="input w-full" data-fs-field="path" name="roots[<?= (int) $fsIndex ?>][path]" maxlength="300" spellcheck="false" value="<?= e($fsPath) ?>" placeholder="/mnt/data" aria-label="Directory">
                                    <button type="button" class="btn text-sm fs-browse" data-fs-browse><?php readfile(__DIR__ . '/../../public/assets/vendor/lucide/folder-open.svg'); ?>Browse</button>
                                </span>
                            </div>
                            <label class="block ld-field">
                                <span>Access</span>
                                <select class="input w-full" data-fs-field="write" name="roots[<?= (int) $fsIndex ?>][write]">
                                    <option value="0"<?= empty($fsRoot['write']) ? ' selected' : '' ?>>Read only</option>
                                    <option value="1"<?= !empty($fsRoot['write']) ? ' selected' : '' ?>>Read and write</option>
                                </select>
                            </label>
                            <button type="button" class="ld-icon-btn ld-danger" data-fs-remove aria-label="Remove directory"><?php readfile(__DIR__ . '/../../public/assets/vendor/lucide/trash-2.svg'); ?></button>
                            <?php if ($fsPath !== '' && array_key_exists('exists', $fsRoot)): ?>
                            <p class="fs-row-status text-muted text-xs">
                                <?= !empty($fsRoot['exists']) ? 'Exists' : 'Missing' ?>
                                · <?= !empty($fsRoot['readable']) ? 'Readable' : 'Not readable' ?>
                                · <?= !empty($fsRoot['writable']) ? 'Writable by lifedash' : 'Not writable by lifedash' ?>
                                · <?= !empty($fsRoot['open_basedir']) ? 'Inside open_basedir' : 'Outside open_basedir' ?>
                            </p>
                            <?php endif; ?>
                        </div>
                        <?php endforeach; ?>
                    </div>
                    <template data-fs-template>
                        <div class="fs-row" data-fs-row>
                            <label class="block ld-field">
                                <span>Name</span>
                                <input class="input w-full" data-fs-field="name" maxlength="64" spellcheck="false" value="" placeholder="life-dashboard">
                            </label>
                            <div class="block ld-field">
                                <span class="fs-caption">Directory</span>
                                <span class="fs-path">
                                    <input class="input w-full" data-fs-field="path" maxlength="300" spellcheck="false" value="" placeholder="/mnt/data" aria-label="Directory">
                                    <button type="button" class="btn text-sm fs-browse" data-fs-browse><?php readfile(__DIR__ . '/../../public/assets/vendor/lucide/folder-open.svg'); ?>Browse</button>
                                </span>
                            </div>
                            <label class="block ld-field">
                                <span>Access</span>
                                <select class="input w-full" data-fs-field="write">
                                    <option value="0" selected>Read only</option>
                                    <option value="1">Read and write</option>
                                </select>
                            </label>
                            <button type="button" class="ld-icon-btn ld-danger" data-fs-remove aria-label="Remove directory"><?php readfile(__DIR__ . '/../../public/assets/vendor/lucide/trash-2.svg'); ?></button>
                        </div>
                    </template>
                    <p class="text-muted text-xs">Blank rows are ignored. At most <?= (int) $fsMax ?> directories. A path with .. is refused, and the saved path is the resolved directory. Browse picks a folder, or type any path.</p>
                    <div class="fs-actions">
                        <button type="submit" class="btn text-sm">Save filesystem</button>
                        <button type="button" class="btn text-sm" data-fs-add<?= $fsCount >= $fsMax ? ' disabled' : '' ?>><?php readfile(__DIR__ . '/../../public/assets/vendor/lucide/plus.svg'); ?>Add directory</button>
                        <p class="fs-count text-muted text-xs" data-fs-count><?= (int) $fsCount ?> / <?= (int) $fsMax ?></p>
                    </div>
                </form>
                <div id="fs-browse-modal" class="app-modal hidden" role="dialog" aria-modal="true" aria-labelledby="fs-browse-title">
                    <div class="app-modal-backdrop" data-fs-browse-close aria-hidden="true"></div>
                    <div class="app-modal-panel surface fs-browse-panel">
                        <div class="flex items-center justify-between gap-2 mb-3">
                            <h3 id="fs-browse-title" class="section-title text-sm">Choose a directory</h3>
                            <button type="button" class="app-modal-close" data-fs-browse-close aria-label="Close"><?php readfile(__DIR__ . '/../../public/assets/vendor/lucide/x.svg'); ?></button>
                        </div>
                        <div class="fs-browse-bar">
                            <button type="button" class="btn text-sm" data-fs-browse-up>Up</button>
                            <nav class="fs-browse-crumbs" data-fs-browse-crumbs aria-label="Path"></nav>
                        </div>
                        <p class="fs-browse-current mono text-xs" data-fs-browse-current></p>
                        <ul class="fs-browse-list" data-fs-browse-list></ul>
                        <p class="text-muted text-xs" data-fs-browse-note></p>
                        <p class="ld-field-error" data-fs-browse-error role="alert"></p>
                        <div class="flex flex-wrap gap-2 mt-3">
                            <button type="button" class="btn-primary text-sm" data-fs-browse-select>Select this folder</button>
                            <button type="button" class="btn text-sm" data-fs-browse-close>Cancel</button>
                        </div>
                    </div>
                </div>
                <?php else: ?>
                <?php if ($fsRoots === []): ?>
                <p class="text-muted text-xs mt-2">No directories are allowlisted. An admin adds them here.</p>
                <?php else: ?>
                <ul class="mt-2 text-sm">
                    <?php foreach ($fsRoots as $fsRoot): ?>
                    <li class="mono"><?= e((string) $fsRoot['name']) ?> <?= e((string) $fsRoot['path']) ?> · <?= !empty($fsRoot['write']) ? 'read and write' : 'read only' ?></li>
                    <?php endforeach; ?>
                </ul>
                <?php endif; ?>
                <?php endif; ?>
            </section>

            <section class="settings-block mb-4" id="github-repos">
                <h2 class="section-title">GitHub repositories</h2>
                <p class="text-muted text-sm mt-1">
                    Clones live in <span class="mono"><?= e((string) ($github['root'] ?? '/srv/dev/sandbox')) ?></span>.
                    The token is encrypted and is not shown again.
                    Only the owners listed here can be cloned.
                    <a class="nav-link" href="/repos">Open repositories</a>
                </p>
                <?php require __DIR__ . '/../partials/github-token-help.php'; ?>
                <?php if ((int) ($user['is_admin'] ?? 0) === 1): ?>
                <form method="POST" action="/settings/agents/github" class="mt-3 space-y-3" autocomplete="off">
                    <input type="hidden" name="_csrf" value="<?= e(csrfToken()) ?>">
                    <label class="block ld-field">
                        <span>GitHub token</span>
                        <input class="input w-full" name="token" type="password" spellcheck="false" autocomplete="new-password" placeholder="<?= !empty($github['token_set']) ? 'Saved. Leave blank to keep it.' : 'Paste a token' ?>">
                        <p class="secret-field-hint"><?php readfile(__DIR__ . '/../../public/assets/vendor/lucide/lock-keyhole.svg'); ?>Encrypted<?php if (!empty($github['token_hint'])): ?> <span class="secret-field-mask"><?= e((string) $github['token_hint'] === 'set' ? '••••••••' : '•••••••• ' . (string) $github['token_hint']) ?></span><?php endif; ?></p>
                    </label>
                    <label class="flex items-center gap-2 text-sm text-primary">
                        <input type="checkbox" name="clear_token" value="1"> Clear the saved token
                    </label>
                    <label class="block ld-field">
                        <span>Directory</span>
                        <input class="input w-full" name="root" spellcheck="false" autocomplete="off" value="<?= e((string) ($github['root'] ?? '/srv/dev/sandbox')) ?>">
                        <p class="text-muted text-xs">Checkouts are stored here. The default is /srv/dev/sandbox. An empty value uses that default. The directory has to stay under /srv/dev.</p>
                    </label>
                    <label class="block ld-field">
                        <span>Owner allowlist</span>
                        <textarea class="input w-full" name="owners" rows="3" spellcheck="false"><?= e(implode("\n", $github['owners'] ?? [])) ?></textarea>
                        <p class="text-muted text-xs">One GitHub owner per line. The default is davidmcferrin-spec.</p>
                    </label>
                    <button type="submit" class="btn text-sm">Save GitHub</button>
                </form>
                <?php else: ?>
                <p class="text-muted text-xs mt-2">An admin saves the token and the owner allowlist. The token is not shown on this page.</p>
                <?php endif; ?>
            </section>

            <form id="agent-create" class="settings-block space-y-3 mb-4">
                <h2 class="section-title">New token</h2>
                <div class="ld-form-grid">
                    <label class="block ld-field">
                        <span>Name</span>
                        <input name="name" class="input w-full" required maxlength="64" placeholder="Claude" autocomplete="off">
                    </label>
                    <label class="block ld-field">
                        <span>Access</span>
                        <select name="access" class="input w-full">
                            <option value="all">Read and write</option>
                            <option value="read">Read only</option>
                            <option value="reddit">Reddit only</option>
                            <option value="money">Money only (90 days)</option>
                            <option value="todos">Todos only</option>
                            <option value="spotify">Spotify only</option>
                        </select>
                    </label>
                    <label class="flex items-center gap-2 text-sm text-primary">
                        <input type="checkbox" name="spotify_playback" value="1">
                        <span><span class="mono">spotify:playback</span> — control playback</span>
                    </label>
                </div>
                <?php if ((int) ($user['is_admin'] ?? 0) === 1): ?>
                <div class="space-y-1">
                    <label class="flex items-center gap-2 text-sm text-primary">
                        <input type="checkbox" name="system_read" value="1">
                        <span><span class="mono">system:read</span> — host readings, tunnel status, and deploy status and log</span>
                    </label>
                    <label class="flex items-center gap-2 text-sm text-primary">
                        <input type="checkbox" name="system_deploy" value="1">
                        <span><span class="mono">system:deploy</span> — queue an update of main</span>
                    </label>
                    <p class="text-muted text-xs">
                        These are not included in Read and write or Read only. Only an admin can add them.
                        <span class="mono">system:deploy</span> can also read host readings, tunnel status, and the deploy log.
                    </p>
                </div>
                <?php endif; ?>
                <?php require __DIR__ . '/_homelab-scopes.php'; ?>
                <button type="submit" class="btn-primary">Create token</button>
                <p id="agent-create-error" class="ld-field-error" role="alert"></p>
            </form>

            <section class="settings-block mb-4" id="oauth-clients">
                <h2 class="section-title">OAuth clients</h2>
                <p class="text-muted text-sm mt-1">
                    Claude custom connectors register here and ask you to allow scopes.
                    Existing bearer tokens on this page are unchanged.
                    An admin can rename a client and change its scopes. The change applies on the next request, including tokens the client already has. A refresh cannot add a scope back.
                    Revoke cuts off that client and its refresh tokens.
                </p>
                <?php $oauthClients = $oauthClients ?? []; ?>
                <?php if ($oauthClients === []): ?>
                <?php
                $emptyTitle = 'No OAuth clients';
                $emptyBody = 'A client shows up here after it asks to connect.';
                $emptyAction = 'About clients';
                $emptyHref = '#oauth-clients';
                require __DIR__ . '/../partials/empty-panel.php';
                ?>
                <?php else: ?>
                <ul class="mt-3 space-y-3">
                    <?php foreach ($oauthClients as $client): ?>
                    <?php
                    $cap = $client['allowed_scopes'] ?? null;
                    $limited = is_array($cap);
                    $shownScopes = $limited ? $cap : ($client['granted_scopes'] ?? []);
                    ?>
                    <li class="flex flex-wrap items-start justify-between gap-3">
                        <div>
                            <div class="text-primary text-sm"><?= e((string) $client['client_name']) ?></div>
                            <div class="mono text-xs text-muted mt-1"><?= e(implode(' ', $shownScopes)) ?></div>
                            <div class="text-xs text-muted mt-1">
                                Last used
                                <?php if (!empty($client['last_used_at'])): ?>
                                    <?= e(gmdate('Y-m-d H:i', (int) $client['last_used_at'])) ?> UTC
                                <?php else: ?>
                                    never
                                <?php endif; ?>
                                · <?= e(match ($client['last_transport'] ?? '') {
                                    'https' => 'HTTPS',
                                    'http' => 'HTTP',
                                    default => 'not seen yet',
                                }) ?>
                            </div>
                        </div>
                        <div class="flex flex-wrap gap-2">
                            <?php if ((int) ($user['is_admin'] ?? 0) === 1): ?>
                            <button type="button" class="btn text-xs" data-oauth-edit="<?= (int) $client['id'] ?>" data-oauth-name="<?= e((string) $client['client_name']) ?>" data-oauth-scopes="<?= e(json_encode(array_values($shownScopes), JSON_THROW_ON_ERROR)) ?>" data-oauth-limited="<?= $limited ? '1' : '0' ?>">Edit</button>
                            <?php endif; ?>
                            <form method="POST" action="/settings/oauth/<?= (int) $client['id'] ?>/revoke">
                                <input type="hidden" name="_csrf" value="<?= e(csrfToken()) ?>">
                                <button type="submit" class="btn text-xs">Revoke</button>
                            </form>
                        </div>
                    </li>
                    <?php endforeach; ?>
                </ul>
                <?php endif; ?>
            </section>

            <section class="settings-block mb-4">
                <h2 class="section-title">Tokens</h2>
                <div id="agent-tokens" class="mt-2" data-admin="<?= (int) ($user['is_admin'] ?? 0) === 1 ? '1' : '0' ?>" data-areas="<?= e(json_encode(\Dashboard\Api\V1\Scope::AREAS, JSON_THROW_ON_ERROR)) ?>" data-core="<?= e(json_encode(\Dashboard\Api\V1\Scope::CORE, JSON_THROW_ON_ERROR)) ?>" data-homelab="<?= e(json_encode(\Dashboard\Api\V1\Scope::HOMELAB, JSON_THROW_ON_ERROR)) ?>" data-guarded="<?= e(json_encode(\Dashboard\Api\V1\Scope::GUARDED, JSON_THROW_ON_ERROR)) ?>" data-privileged="<?= e(json_encode(\Dashboard\Api\V1\Scope::PRIVILEGED, JSON_THROW_ON_ERROR)) ?>"><p class="empty-state mono text-xs">Loading…</p></div>
            </section>

            <section class="settings-block mb-4">
                <div class="flex items-center justify-between gap-3">
                    <h2 class="section-title">Prompt</h2>
                    <button type="button" id="agent-copy-prompt" class="btn text-xs">Copy</button>
                </div>
                <textarea id="agent-prompt" class="input w-full mt-2 ld-markup" rows="10" readonly></textarea>
            </section>

            <section class="settings-block">
                <h2 class="section-title">Audit</h2>
                <div id="agent-audit" class="mt-2"><p class="empty-state mono text-xs">Loading…</p></div>
            </section>

            <div id="agent-token-modal" class="app-modal hidden" role="dialog" aria-modal="true" aria-labelledby="agent-token-title" data-mcp-url="<?= e($mcpPublic !== '' ? $mcpPublic : $mcpLocal) ?>">
                <div class="app-modal-backdrop" data-close aria-hidden="true"></div>
                <div class="app-modal-panel surface ld-modal-wide">
                    <div class="flex items-center justify-between gap-2 mb-3">
                        <h3 id="agent-token-title" class="section-title text-sm">Copy your agent token</h3>
                        <button type="button" class="app-modal-close" data-close aria-label="Close">×</button>
                    </div>
                    <p class="text-muted text-sm">
                        This is the only time the full token is shown. The list on this page keeps the prefix.
                        Copy it before you close. If you lose it, revoke the token and create another.
                    </p>
                    <h4 class="section-title text-sm mt-3">Connect Grok or Cursor</h4>
                    <ol class="ld-token-steps">
                        <li>Add an MCP server and choose HTTP. Leave <strong>OAuth client ID</strong> and <strong>OAuth client secret</strong> empty. This server uses the bearer token below, not OAuth.</li>
                        <li>Set the URL to the MCP address. It must end in <code>/mcp</code>. <code>/api/v1</code> is the API the MCP server calls for you, not the address you give the client.</li>
                        <li>Add an HTTP header named <code>Authorization</code>. The value is <code>Bearer</code>, a space, then the token. <strong>Copy header</strong> puts that whole value on the clipboard.</li>
                        <li>Do not paste the token into a chat.</li>
                    </ol>
                    <label class="block ld-field">
                        <span>MCP URL</span>
                        <input id="agent-token-url" class="input mono w-full" readonly>
                    </label>
                    <p id="agent-token-url-note" class="text-muted text-xs mt-1<?= $mcpPublic !== '' ? ' hidden' : '' ?>">
                        No public MCP URL is set (<code>MCP_PUBLIC_URL</code>). The address above is the server on this machine.
                        Grok in the cloud cannot reach it. Use the Cloudflare tunnel URL that ends in <code>/mcp</code>, or use Cursor on a computer that can reach this host.
                    </p>
                    <label class="block ld-field mt-3">
                        <span>Token</span>
                        <textarea id="agent-token-value" class="input mono w-full ld-token-secret" rows="2" readonly spellcheck="false"></textarea>
                    </label>
                    <label class="block ld-field mt-3">
                        <span>Authorization header value</span>
                        <textarea id="agent-token-header" class="input mono w-full ld-token-secret" rows="2" readonly spellcheck="false"></textarea>
                    </label>
                    <p id="agent-token-status" class="text-muted text-xs mt-2" role="status"></p>
                    <div class="flex flex-wrap gap-2 mt-3">
                        <button type="button" id="agent-token-copy" class="btn-primary text-sm">Copy token</button>
                        <button type="button" id="agent-token-copy-header" class="btn text-sm">Copy header</button>
                        <button type="button" class="btn text-sm" data-close>Close</button>
                    </div>
                </div>
            </div>

            <?php if ((int) ($user['is_admin'] ?? 0) === 1): ?>
            <div id="oauth-edit-modal" class="app-modal hidden" role="dialog" aria-modal="true" aria-labelledby="oauth-edit-title">
                <div class="app-modal-backdrop" data-close aria-hidden="true"></div>
                <div class="app-modal-panel surface">
                    <div class="flex items-center justify-between gap-2 mb-3">
                        <h3 id="oauth-edit-title" class="section-title text-sm">Edit OAuth client</h3>
                        <button type="button" class="app-modal-close" data-close aria-label="Close">×</button>
                    </div>
                    <p class="text-muted text-sm">The client id does not change. Scope changes apply on the next request, including tokens this client already has.</p>
                    <form id="oauth-edit" class="space-y-3 mt-3">
                        <label class="block ld-field">
                            <span>Name</span>
                            <input name="name" class="input w-full" required maxlength="120" autocomplete="off">
                        </label>
                        <fieldset class="space-y-1">
                            <legend class="text-sm text-primary mb-1">Access</legend>
                            <label class="flex items-center gap-2 text-sm text-primary"><input type="checkbox" data-access value="all"> Read and write</label>
                            <label class="flex items-center gap-2 text-sm text-primary"><input type="checkbox" data-access value="read"> Read only</label>
                            <label class="flex items-center gap-2 text-sm text-primary"><input type="checkbox" data-access value="reddit"> Reddit only</label>
                            <label class="flex items-center gap-2 text-sm text-primary"><input type="checkbox" data-access value="money"> Money only</label>
                            <label class="flex items-center gap-2 text-sm text-primary"><input type="checkbox" data-access value="todos"> Todos only</label>
                            <label class="flex items-center gap-2 text-sm text-primary"><input type="checkbox" data-access value="spotify"> Spotify only</label>
                            <label class="flex items-center gap-2 text-sm text-primary"><input type="checkbox" name="spotify_playback" value="1"> <span class="mono">spotify:playback</span></label>
                            <label class="flex items-center gap-2 text-sm text-primary"><input type="checkbox" name="system_read" value="1"> <span class="mono">system:read</span></label>
                            <label class="flex items-center gap-2 text-sm text-primary"><input type="checkbox" name="system_deploy" value="1"> <span class="mono">system:deploy</span></label>
                        </fieldset>
                        <?php require __DIR__ . '/_homelab-scopes.php'; ?>
                        <p id="oauth-edit-current" class="text-muted text-xs mono"></p>
                        <p id="oauth-edit-error" class="ld-field-error" role="alert"></p>
                        <div class="flex flex-wrap gap-2">
                            <button type="submit" class="btn-primary text-sm">Save</button>
                            <button type="button" class="btn text-sm" data-close>Cancel</button>
                        </div>
                    </form>
                    <form id="oauth-revoke" method="POST" action="/settings/oauth/0/revoke" class="mt-3">
                        <input type="hidden" name="_csrf" value="<?= e(csrfToken()) ?>">
                        <button type="submit" class="btn text-sm">Revoke</button>
                    </form>
                </div>
            </div>
            <div id="agent-edit-modal" class="app-modal hidden" role="dialog" aria-modal="true" aria-labelledby="agent-edit-title">
                <div class="app-modal-backdrop" data-close aria-hidden="true"></div>
                <div class="app-modal-panel surface">
                    <div class="flex items-center justify-between gap-2 mb-3">
                        <h3 id="agent-edit-title" class="section-title text-sm">Edit token</h3>
                        <button type="button" class="app-modal-close" data-close aria-label="Close">×</button>
                    </div>
                    <p class="text-muted text-sm">The secret does not change and is not shown again. Scope changes apply on the next request.</p>
                    <form id="agent-edit" class="space-y-3 mt-3">
                        <label class="block ld-field">
                            <span>Name</span>
                            <input name="name" class="input w-full" required maxlength="64" autocomplete="off">
                        </label>
                        <fieldset class="space-y-1">
                            <legend class="text-sm text-primary mb-1">Access</legend>
                            <label class="flex items-center gap-2 text-sm text-primary"><input type="checkbox" data-access value="all"> Read and write</label>
                            <label class="flex items-center gap-2 text-sm text-primary"><input type="checkbox" data-access value="read"> Read only</label>
                            <label class="flex items-center gap-2 text-sm text-primary"><input type="checkbox" data-access value="reddit"> Reddit only</label>
                            <label class="flex items-center gap-2 text-sm text-primary"><input type="checkbox" data-access value="money"> Money only</label>
                            <label class="flex items-center gap-2 text-sm text-primary"><input type="checkbox" data-access value="todos"> Todos only</label>
                            <label class="flex items-center gap-2 text-sm text-primary"><input type="checkbox" data-access value="spotify"> Spotify only</label>
                            <label class="flex items-center gap-2 text-sm text-primary"><input type="checkbox" name="spotify_playback" value="1"> <span class="mono">spotify:playback</span></label>
                            <label class="flex items-center gap-2 text-sm text-primary"><input type="checkbox" name="system_read" value="1"> <span class="mono">system:read</span></label>
                            <label class="flex items-center gap-2 text-sm text-primary"><input type="checkbox" name="system_deploy" value="1"> <span class="mono">system:deploy</span></label>
                        </fieldset>
                        <?php require __DIR__ . '/_homelab-scopes.php'; ?>
                        <p id="agent-edit-current" class="text-muted text-xs mono"></p>
                        <p id="agent-edit-error" class="ld-field-error" role="alert"></p>
                        <div class="flex flex-wrap gap-2">
                            <button type="submit" class="btn-primary text-sm">Save</button>
                            <button type="button" class="btn text-sm" data-close>Cancel</button>
                        </div>
                    </form>
                </div>
            </div>
            <div id="agent-delete-modal" class="app-modal hidden" role="dialog" aria-modal="true" aria-labelledby="agent-delete-title">
                <div class="app-modal-backdrop" data-close aria-hidden="true"></div>
                <div class="app-modal-panel surface">
                    <div class="flex items-center justify-between gap-2 mb-3">
                        <h3 id="agent-delete-title" class="section-title text-sm">Delete token</h3>
                        <button type="button" class="app-modal-close" data-close aria-label="Close">×</button>
                    </div>
                    <p class="text-muted text-sm">Delete <strong id="agent-delete-name"></strong>? This removes the revoked token. Audit entries keep its name.</p>
                    <p id="agent-delete-error" class="ld-field-error" role="alert"></p>
                    <div class="flex flex-wrap gap-2 mt-3">
                        <button type="button" id="agent-delete-confirm" class="btn-danger text-sm">Delete</button>
                        <button type="button" class="btn text-sm" data-close>Cancel</button>
                    </div>
                </div>
            </div>
            <?php endif; ?>

<?php
$settingsScripts = [
    '/assets/js/lifedash-api.js?v=' . $assetVer,
    '/assets/js/settings-agents.js?v=' . $assetVer,
];
require __DIR__ . '/_shell-bottom.php';
