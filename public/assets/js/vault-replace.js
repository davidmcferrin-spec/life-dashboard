/**
 * Find and replace for the open note, and a folder or vault preview.
 * Writes go through the same page APIs as the bots, with the CSRF header.
 */
'use strict';

(function () {
    function highlight(snippet, match) {
        const text = String(snippet || '');
        const needle = String(match || '');
        if (needle === '' || !text.includes(needle)) return esc(text);
        const at = text.indexOf(needle);
        return esc(text.slice(0, at)) + '<mark>' + esc(needle) + '</mark>' + esc(text.slice(at + needle.length));
    }

    function esc(value) {
        return String(value ?? '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;');
    }

    function field(label, id, value) {
        return '<label class="ld-field">' + label
            + '<input id="' + id + '" class="input w-full" type="text" value="' + esc(value || '') + '" autocomplete="off"></label>';
    }

    function close(modal) {
        modal.remove();
        if (!document.querySelector('.app-modal:not(.hidden)')) {
            document.body.classList.remove('app-modal-open');
        }
    }

    function shell(id, title, body) {
        const icon = document.getElementById('brain-icon-x');
        const closeIcon = icon && icon.innerHTML ? icon.innerHTML : '';
        const modal = document.createElement('div');
        modal.id = id;
        modal.className = 'app-modal';
        modal.setAttribute('role', 'dialog');
        modal.setAttribute('aria-modal', 'true');
        modal.setAttribute('aria-labelledby', id + '-title');
        modal.innerHTML = ''
            + '<div class="app-modal-backdrop" data-close aria-hidden="true"></div>'
            + '<div class="app-modal-panel surface vault-replace-panel">'
            + '<div class="flex items-center justify-between gap-2 mb-3">'
            + '<h3 id="' + id + '-title" class="section-title text-sm">' + title + '</h3>'
            + '<button type="button" class="app-modal-close" data-close aria-label="Close">' + closeIcon + '</button>'
            + '</div>'
            + body
            + '<p class="ld-field-error" data-error role="alert"></p>'
            + '</div>';
        modal.addEventListener('click', (event) => {
            if (event.target.closest('[data-close]')) close(modal);
        });
        document.body.classList.add('app-modal-open');
        document.body.appendChild(modal);
        return modal;
    }

    function paintSnippets(list, snippets) {
        list.innerHTML = (snippets || []).map((row) => {
            const hit = typeof row === 'string' ? { snippet: row, inserted: '' } : row;
            return '<p class="vault-replace-hit">' + highlight(hit.snippet, hit.inserted || '') + '</p>';
        }).join('') || '<p class="ld-meta">No matches yet.</p>';
    }

    function mount(ctx) {
        const pageBtn = document.getElementById('brain-find');
        const vaultBtn = document.getElementById('brain-find-vault');
        if (pageBtn) pageBtn.addEventListener('click', () => {
            if (ctx.closeMenu) ctx.closeMenu();
            openPage(ctx);
        });
        if (vaultBtn) vaultBtn.addEventListener('click', () => openVault(ctx));
    }

    async function openPage(ctx) {
        const page = ctx.page();
        if (!page) {
            ctx.setStatus('Open a note first.');
            return;
        }
        await ctx.flush().catch((err) => {
            ctx.setStatus(err.message);
        });
        const live = ctx.page();
        if (!live) return;
        const modal = shell('vault-replace-page', 'Find and replace', ''
            + '<div class="vault-replace-grid">'
            + field('Find', 'vault-replace-find')
            + field('Replace', 'vault-replace-with')
            + '<label class="flex items-center gap-2 text-sm"><input id="vault-replace-regex" type="checkbox"> Regular expression</label>'
            + field('Heading', 'vault-replace-heading')
            + '</div>'
            + '<div id="vault-replace-hits" class="vault-replace-list" aria-live="polite"></div>'
            + '<div class="vault-replace-actions">'
            + '<button type="button" class="btn" id="vault-replace-one">Replace</button>'
            + '<button type="button" class="btn-primary" id="vault-replace-all">Replace all</button>'
            + '</div>');
        const findEl = modal.querySelector('#vault-replace-find');
        const withEl = modal.querySelector('#vault-replace-with');
        const regexEl = modal.querySelector('#vault-replace-regex');
        const headingEl = modal.querySelector('#vault-replace-heading');
        const hits = modal.querySelector('#vault-replace-hits');
        const error = modal.querySelector('[data-error]');
        let timer = null;

        function payload(occurrence) {
            const version = ctx.page() ? ctx.page().version : live.version;
            const body = {
                page_id: live.id,
                mode: 'replace',
                find: findEl.value,
                replace: withEl.value,
                regex: regexEl.checked,
                occurrence: occurrence,
            };
            if (version) body.expected_version = version;
            const heading = headingEl.value.trim();
            if (heading) body.heading = heading;
            return body;
        }

        async function preview() {
            error.textContent = '';
            if (findEl.value.trim() === '') {
                hits.innerHTML = '';
                return;
            }
            try {
                const body = {
                    scope: 'page',
                    page_id: live.id,
                    find: findEl.value,
                    replace: withEl.value,
                    regex: regexEl.checked,
                    occurrence: 'all',
                    dry_run: true,
                };
                const heading = headingEl.value.trim();
                if (heading) body.heading = heading;
                const res = await ctx.api.post('/pages/find-replace', body);
                const page = (res.preview || [])[0];
                paintSnippets(hits, page ? page.snippets : []);
            } catch (err) {
                hits.innerHTML = '';
                error.textContent = err.message || 'No matches.';
            }
        }

        function schedule() {
            clearTimeout(timer);
            timer = setTimeout(() => { preview().catch(() => {}); }, 250);
        }

        findEl.addEventListener('input', schedule);
        withEl.addEventListener('input', schedule);
        regexEl.addEventListener('change', schedule);
        headingEl.addEventListener('input', schedule);

        async function apply(occurrence) {
            error.textContent = '';
            if (findEl.value.trim() === '') {
                error.textContent = 'Find is required.';
                return;
            }
            const buttons = modal.querySelectorAll('button');
            buttons.forEach((button) => { button.disabled = true; });
            try {
                await ctx.flush();
                const res = await ctx.api.post('/pages/patch', payload(occurrence));
                if (res.page) ctx.show(res.page);
                ctx.setStatus('Replaced ' + (res.matches || 0) + '.');
                close(modal);
            } catch (err) {
                buttons.forEach((button) => { button.disabled = false; });
                error.textContent = err.message || 'Nothing was written.';
            }
        }

        modal.querySelector('#vault-replace-one').addEventListener('click', () => { apply('first').catch(() => {}); });
        modal.querySelector('#vault-replace-all').addEventListener('click', () => { apply('all').catch(() => {}); });
        findEl.focus();
    }

    function openVault(ctx) {
        const folders = ctx.folders();
        const currentFolder = ctx.folder();
        const options = folders.map((folder) => {
            const pad = '\u00a0'.repeat((folder.depth || 0) * 2);
            const selected = currentFolder && Number(currentFolder) === Number(folder.id) ? ' selected' : '';
            return '<option value="' + folder.id + '"' + selected + '>' + pad + esc(folder.name) + '</option>';
        }).join('');
        const modal = shell('vault-replace-wide', 'Find and replace', ''
            + '<div class="vault-replace-grid">'
            + '<label class="ld-field">Where<select id="vault-replace-scope" class="input w-full">'
            + '<option value="folder">This folder</option>'
            + '<option value="vault">Whole vault</option>'
            + '</select></label>'
            + '<label class="ld-field" id="vault-replace-folder-field">Folder<select id="vault-replace-folder" class="input w-full">' + options + '</select></label>'
            + '<label class="flex items-center gap-2 text-sm" id="vault-replace-sub-field"><input id="vault-replace-sub" type="checkbox"> Include subfolders</label>'
            + field('Find', 'vault-wide-find')
            + field('Replace', 'vault-wide-with')
            + '<label class="flex items-center gap-2 text-sm"><input id="vault-wide-regex" type="checkbox"> Regular expression</label>'
            + '</div>'
            + '<div id="vault-wide-hits" class="vault-replace-list" aria-live="polite"></div>'
            + '<div class="vault-replace-actions">'
            + '<button type="button" class="btn" id="vault-wide-preview">Preview</button>'
            + '<button type="button" class="btn-primary" id="vault-wide-apply" disabled>Apply</button>'
            + '</div>');
        const scopeEl = modal.querySelector('#vault-replace-scope');
        const folderEl = modal.querySelector('#vault-replace-folder');
        const folderField = modal.querySelector('#vault-replace-folder-field');
        const subField = modal.querySelector('#vault-replace-sub-field');
        const findEl = modal.querySelector('#vault-wide-find');
        const withEl = modal.querySelector('#vault-wide-with');
        const regexEl = modal.querySelector('#vault-wide-regex');
        const hits = modal.querySelector('#vault-wide-hits');
        const error = modal.querySelector('[data-error]');
        const applyBtn = modal.querySelector('#vault-wide-apply');
        let planToken = '';

        function syncScope() {
            const folder = scopeEl.value === 'folder';
            folderField.hidden = !folder;
            subField.hidden = !folder;
            planToken = '';
            applyBtn.disabled = true;
        }

        function body(dry) {
            const payload = {
                scope: scopeEl.value,
                find: findEl.value,
                replace: withEl.value,
                regex: regexEl.checked,
                occurrence: 'all',
                dry_run: dry,
            };
            if (scopeEl.value === 'folder') {
                payload.folder_id = Number(folderEl.value);
                payload.include_subfolders = modal.querySelector('#vault-replace-sub').checked;
            }
            if (!dry) {
                payload.confirm = true;
                payload.plan_token = planToken;
            }
            return payload;
        }

        function clearPlan() {
            planToken = '';
            applyBtn.disabled = true;
        }

        scopeEl.addEventListener('change', () => { syncScope(); hits.innerHTML = ''; });
        [folderEl, findEl, withEl, regexEl, modal.querySelector('#vault-replace-sub')].forEach((el) => {
            el.addEventListener('input', clearPlan);
            el.addEventListener('change', clearPlan);
        });
        syncScope();

        modal.querySelector('#vault-wide-preview').addEventListener('click', async () => {
            error.textContent = '';
            clearPlan();
            hits.innerHTML = '';
            if (findEl.value.trim() === '') {
                error.textContent = 'Find is required.';
                return;
            }
            if (scopeEl.value === 'folder' && !folderEl.value) {
                error.textContent = 'Choose a folder.';
                return;
            }
            try {
                const res = await ctx.api.post('/pages/find-replace', body(true));
                planToken = res.plan_token || '';
                applyBtn.disabled = planToken === '';
                const blocks = (res.preview || []).map((page) => {
                    const lines = (page.snippets || []).map((hit) => '<p class="vault-replace-hit">' + highlight(hit.snippet, hit.inserted || '') + '</p>').join('');
                    return '<section><p class="text-sm">' + esc(page.title) + ' <span class="ld-meta">' + page.matches + '</span></p>' + lines + '</section>';
                }).join('');
                const warnings = (res.warnings || []).map((row) => '<p class="ld-meta">' + esc(row.title) + ' was skipped (' + esc(row.reason) + ').</p>').join('');
                hits.innerHTML = blocks + warnings || '<p class="ld-meta">No matches.</p>';
            } catch (err) {
                error.textContent = err.message || 'Nothing was written.';
            }
        });

        applyBtn.addEventListener('click', async () => {
            error.textContent = '';
            if (!planToken) {
                error.textContent = 'Preview the matches before applying.';
                return;
            }
            try {
                const res = await ctx.api.post('/pages/find-replace', body(false));
                const skipped = (res.skipped || []).length;
                ctx.setStatus('Updated ' + (res.pages || 0) + (skipped ? ', skipped ' + skipped : '') + '.');
                const open = ctx.page();
                if (open && (res.page_ids || []).indexOf(open.id) !== -1) {
                    const fresh = await ctx.api.get('/pages/' + open.id);
                    ctx.show(fresh.page);
                }
                close(modal);
            } catch (err) {
                error.textContent = err.message || 'Nothing was written.';
            }
        });
        findEl.focus();
    }

    window.VaultReplace = { mount: mount, highlight: highlight };
})();
