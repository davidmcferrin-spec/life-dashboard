(function () {
    'use strict';
    if (!document.body.classList.contains('glass-shell')) return;

    const ask = document.getElementById('glass-ask');
    const palette = document.getElementById('glass-palette');
    const paletteInput = document.getElementById('glass-palette-input');
    const paletteResults = document.getElementById('glass-palette-results');
    const paletteMic = document.getElementById('glass-palette-mic');
    const toolDrawer = document.getElementById('tool-settings');
    // The Health page puts its drawer after this script, so it is looked up when it is needed.
    function healthDrawer() { return document.getElementById('health-settings'); }
    const moreBtn = document.getElementById('glass-more');
    const morePanel = document.getElementById('glass-more-panel');
    const banner = document.getElementById('glass-banner');
    const errorModal = document.getElementById('glass-error-modal');
    const errorCopy = document.getElementById('glass-error-copy');
    const app = document.getElementById('glass-app');
    const tool = app ? app.getAttribute('data-tool') || 'home' : 'home';
    let paletteRows = [];
    let paletteIndex = 0;
    let paletteTimer = 0;
    let paletteSeq = 0;
    let paletteAbort = null;
    let paletteData = {};
    let lastFocus = null;

    function csrfHeaders(json) {
        const headers = { Accept: 'application/json' };
        if (json) headers['Content-Type'] = 'application/json';
        headers['X-CSRF-Token'] = window.getCsrfToken ? window.getCsrfToken() : '';
        return headers;
    }

    function drawer() {
        return healthDrawer() || toolDrawer;
    }

    function rememberFocus(fallback) {
        const active = document.activeElement;
        if (active instanceof HTMLElement && active !== document.body && active !== document.documentElement) {
            lastFocus = active;
            return;
        }
        lastFocus = fallback || lastFocus;
    }

    function restoreFocus() {
        const target = lastFocus && document.contains(lastFocus) ? lastFocus : ask;
        if (target && typeof target.focus === 'function') target.focus();
        lastFocus = null;
    }

    function focusables(root) {
        if (!root) return [];
        return Array.prototype.filter.call(
            root.querySelectorAll('a[href], button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])'),
            function (el) { return !el.hidden && el.getClientRects().length > 0; }
        );
    }

    function trapTab(event, root) {
        if (event.key !== 'Tab' || !root || root.hidden) return;
        const list = focusables(root);
        if (!list.length) {
            event.preventDefault();
            root.focus();
            return;
        }
        const first = list[0];
        const last = list[list.length - 1];
        if (event.shiftKey && (document.activeElement === first || document.activeElement === root)) {
            event.preventDefault();
            last.focus();
        } else if (!event.shiftKey && document.activeElement === last) {
            event.preventDefault();
            first.focus();
        }
    }

    function openLayer() {
        if (errorModal && !errorModal.hidden) return errorModal.querySelector('.g-dialog') || errorModal;
        const node = drawer();
        if (node && !node.hidden) return node;
        if (palette && !palette.hidden) return palette.querySelector('.g-palette-card') || palette;
        return null;
    }

    // Homelab keeps one form per app, so the drawer follows the tab that is open.
    function toolUrl() {
        const part = app ? app.getAttribute('data-part') || '' : '';
        return '/api/v1/settings/tool/' + encodeURIComponent(tool) + (part ? '?part=' + encodeURIComponent(part) : '');
    }

    function openDrawer() {
        const node = drawer();
        if (!node) return;
        if (tool === 'homelab' && app && !app.getAttribute('data-part')) {
            window.location.href = app.getAttribute('data-settings') || '/settings/homelab';
            return;
        }
        rememberFocus();
        node.hidden = false;
        const line = document.getElementById('tool-settings-error');
        if (line) { line.hidden = true; line.textContent = ''; }
        if (node === toolDrawer) loadToolSettings();
        const first = focusables(node)[0] || node;
        first.focus();
    }

    function closeDrawer() {
        const wasOpen = (healthDrawer() && !healthDrawer().hidden) || (toolDrawer && !toolDrawer.hidden);
        if (healthDrawer()) healthDrawer().hidden = true;
        if (toolDrawer) toolDrawer.hidden = true;
        if (wasOpen) restoreFocus();
    }

    function openPalette(seed) {
        if (!palette || !paletteInput) return;
        rememberFocus(ask);
        palette.hidden = false;
        paletteInput.value = seed || '';
        paletteInput.focus();
        runPalette(paletteInput.value, false);
    }

    function closePalette() {
        if (!palette || palette.hidden) return;
        palette.hidden = true;
        restoreFocus();
    }

    function openMore(on) {
        if (!morePanel || !moreBtn) return;
        morePanel.hidden = !on;
        moreBtn.setAttribute('aria-expanded', on ? 'true' : 'false');
    }

    function showBanner(text, tone, action) {
        if (!banner || !text) return;
        banner.hidden = false;
        banner.innerHTML = '<div class="g-alert' + (tone === 'ok' ? ' ok' : '') + '" role="status"><span class="msg"></span><button type="button" class="g-btn" data-banner-dismiss>Dismiss</button></div>';
        banner.querySelector('.msg').textContent = text;
        if (action) {
            const btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'g-btn';
            btn.textContent = action.label;
            btn.addEventListener('click', function () {
                banner.hidden = true;
                action.run();
            });
            banner.querySelector('.g-alert').insertBefore(btn, banner.querySelector('[data-banner-dismiss]'));
        }
    }

    function showError(text) {
        if (!errorModal || !errorCopy) {
            showBanner(text);
            return;
        }
        errorCopy.textContent = text;
        if (errorModal.hidden) rememberFocus();
        errorModal.hidden = false;
        const dialog = errorModal.querySelector('.g-dialog') || errorModal;
        const first = focusables(dialog)[0] || dialog;
        first.focus();
    }

    function closeError() {
        if (!errorModal || errorModal.hidden) return;
        errorModal.hidden = true;
        restoreFocus();
    }

    // A question goes to the assistant. A name goes to the page. "money" is a name.
    function looksLikeQuestion(q) {
        const text = String(q || '').trim();
        if (text === '') return false;
        if (/\?$/.test(text)) return true;
        return /^(what|whats|what's|when|where|who|why|how|which|is|are|am|do|does|did|can|could|should|will|would|tell|summarize|summarise|explain|give me|show me)\b/i.test(text)
            && text.split(/\s+/).length > 1;
    }

    // First row wins on Enter: a page the person named, else the assistant for a
    // question, else whatever matched. Adding a todo is never the first row.
    function paletteOrder(q, data) {
        const groups = [];
        const goto = { title: 'Go to', rows: data.goto || [], kind: 'goto' };
        const settings = { title: 'Settings', rows: data.settings || [], kind: 'goto' };
        const found = {
            title: 'Found',
            rows: (data.hits || []).map(function (hit) {
                return { label: hit.title, hint: datasetName(hit.dataset), href: hit.url };
            }),
            kind: 'goto'
        };
        const ask = { title: 'Ask', rows: q === '' ? [] : [{ label: 'Ask: ' + q, hint: 'Assistant' }], kind: 'ask' };
        const act = { title: 'Do', rows: data.actions || [], kind: 'action' };
        if (looksLikeQuestion(q)) {
            groups.push(ask, goto, settings, found, act);
        } else {
            groups.push(goto, settings, found, ask, act);
        }
        return groups.filter(function (group) { return group.rows.length > 0; });
    }

    function datasetName(value) {
        const names = { todos: 'Todo', pages: 'Vault', bookmarks: 'Bookmark', clipboards: 'Clipboard', shopping: 'Shopping', pantry: 'Pantry' };
        const key = String(value || '');
        return names[key] || (key ? key.charAt(0).toUpperCase() + key.slice(1).replace(/_/g, ' ') : '');
    }

    function renderPalette(data) {
        if (!paletteResults) return;
        paletteData = data || {};
        paletteRows = [];
        const q = paletteInput ? paletteInput.value.trim() : '';
        const answer = paletteData.answer || null;
        const parts = [];
        if (answer) {
            parts.push('<div class="g-palette-answer' + (answer.ok === false ? ' is-off' : '') + '" role="status"><p></p><div class="g-palette-actions"></div></div>');
        }
        paletteOrder(q, paletteData).forEach(function (group) {
            if (answer && group.kind === 'ask') return;
            parts.push('<p class="g-palette-label">' + group.title + '</p>');
            group.rows.forEach(function (row) {
                const i = paletteRows.length;
                paletteRows.push({ kind: group.kind, row: row });
                const hint = row.hint || row.group || '';
                parts.push('<button type="button" class="g-palette-row" data-i="' + i + '"><span>' + escapeHtml(row.label || row.title || '') + '</span><small>' + escapeHtml(hint) + '</small></button>');
            });
        });
        paletteResults.innerHTML = parts.join('');
        if (answer) {
            const box = paletteResults.querySelector('.g-palette-answer p');
            if (box) box.textContent = answer.text || 'No answer yet.';
            const actions = paletteResults.querySelector('.g-palette-actions');
            (answer.actions || []).forEach(function (action) {
                const btn = document.createElement('button');
                btn.type = 'button';
                btn.className = 'g-btn' + (action.id === 'move_overdue_friday' ? ' primary' : '');
                btn.textContent = action.label;
                btn.addEventListener('click', function () { runAction(action.id); });
                if (actions) actions.appendChild(btn);
            });
        }
        paletteIndex = 0;
        markPalette();
    }

    function askPalette() {
        const q = paletteInput ? paletteInput.value.trim() : '';
        if (q === '') return;
        window.clearTimeout(paletteTimer);
        paletteData = Object.assign({}, paletteData, { answer: { text: 'Thinking…', actions: [] } });
        renderPalette(paletteData);
        runPalette(q, true);
    }

    function escapeHtml(value) {
        return String(value).replace(/[&<>"']/g, function (ch) {
            return ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[ch];
        });
    }

    function markPalette() {
        if (!paletteResults) return;
        paletteResults.querySelectorAll('.g-palette-row').forEach(function (row, i) {
            row.classList.toggle('on', i === paletteIndex);
            if (i === paletteIndex && typeof row.scrollIntoView === 'function') row.scrollIntoView({ block: 'nearest' });
        });
        const enter = document.getElementById('glass-palette-enter');
        const item = paletteRows[paletteIndex];
        if (enter) enter.textContent = item && item.kind === 'ask' ? 'Enter to ask' : (item && item.kind === 'action' ? 'Enter to do it' : 'Enter to open');
    }

    function runPalette(q, askNow) {
        const seq = ++paletteSeq;
        if (paletteAbort) paletteAbort.abort();
        paletteAbort = typeof AbortController === 'function' ? new AbortController() : null;
        const url = '/api/v1/search/palette?q=' + encodeURIComponent(q || '') + (askNow ? '&ask=1' : '');
        fetch(url, { credentials: 'same-origin', headers: { Accept: 'application/json' }, signal: paletteAbort ? paletteAbort.signal : undefined })
            .then(function (res) { return res.ok ? res.json() : null; })
            .then(function (data) {
                if (seq !== paletteSeq) return;
                if (data) {
                    renderPalette(data);
                } else if (askNow) {
                    renderPalette(Object.assign({}, paletteData, { answer: { ok: false, text: 'The assistant could not answer that.', actions: [] } }));
                }
            })
            .catch(function (err) {
                if (seq !== paletteSeq || (err && err.name === 'AbortError') || !askNow) return;
                renderPalette(Object.assign({}, paletteData, { answer: { ok: false, text: 'The dashboard could not be reached.', actions: [] } }));
            });
    }

    function runAction(id, extra) {
        const typed = paletteInput ? paletteInput.value.trim() : '';
        return fetch('/api/v1/search/palette', {
            method: 'POST',
            credentials: 'same-origin',
            headers: csrfHeaders(true),
            body: JSON.stringify(Object.assign({ id: id, q: typed }, extra || {}))
        }).then(function (res) {
            return res.json().catch(function () { return {}; }).then(function (data) {
                return { ok: res.ok, data: data };
            });
        }).then(function (result) {
            if (!result.ok) {
                closePalette();
                showBanner((result.data && result.data.error) || 'That action did not finish.');
                return;
            }
            finishAction(id, result.data || {});
        }).catch(function () {
            closePalette();
            showBanner('That action did not finish.');
        });
    }

    // Adding or moving a todo keeps the person where they are and offers the way back.
    function finishAction(id, data) {
        if (id === 'move_overdue_friday') {
            const moved = Array.isArray(data.moved) ? data.moved : [];
            closePalette();
            if (!moved.length) {
                showBanner('Nothing was overdue.', 'ok');
                return;
            }
            showBanner('Moved ' + moved.length + (moved.length === 1 ? ' todo' : ' todos') + ' to Friday.', 'ok', {
                label: 'Undo',
                run: function () { runAction('undo_move', { moved: moved }); }
            });
            announceTodos();
            return;
        }
        if (id === 'undo_move') {
            showBanner('Put back ' + (data.restored || 0) + (data.restored === 1 ? ' due date.' : ' due dates.'), 'ok');
            announceTodos();
            return;
        }
        if (id === 'add_todo') {
            closePalette();
            showBanner('Added “' + ((data.todo && data.todo.title) || 'todo') + '”.', 'ok', {
                label: 'Open todos',
                run: function () { window.location.href = '/todos'; }
            });
            announceTodos();
            return;
        }
        if (id === 'save_note') {
            const page = data.page || {};
            window.location.href = page.id ? '/brain?page=' + encodeURIComponent(page.id) : '/brain';
            return;
        }
        if (data.href) window.location.href = data.href;
    }

    function announceTodos() {
        paintTodoCount();
        document.dispatchEvent(new CustomEvent('lifedash:todos-changed'));
    }

    function activatePalette() {
        const item = paletteRows[paletteIndex];
        if (!item || item.kind === 'ask') {
            askPalette();
            return;
        }
        if (item.kind === 'action') {
            runAction(item.row.id);
            return;
        }
        const href = item.row.href;
        if (href) window.location.href = href;
    }

    function fieldHtml(field, value) {
        const name = escapeHtml(field.name);
        if (field.type === 'checkbox') {
            return '<label class="g-check"><input type="checkbox" name="' + name + '"' + (value ? ' checked' : '') + '> ' + escapeHtml(field.label) + '</label>';
        }
        if (field.type === 'select') {
            let html = '<label class="g-fld">' + escapeHtml(field.label) + '<select name="' + name + '">';
            Object.keys(field.options || {}).forEach(function (key) {
                html += '<option value="' + escapeHtml(key) + '"' + (String(value) === String(key) ? ' selected' : '') + '>' + escapeHtml(field.options[key]) + '</option>';
            });
            return html + '</select></label>';
        }
        if (field.type === 'textarea') {
            return '<label class="g-fld">' + escapeHtml(field.label) + '<textarea name="' + name + '" rows="5" maxlength="2000">' + escapeHtml(value == null ? '' : value) + '</textarea></label>';
        }
        if (field.type === 'note') {
            return '<p class="g-drawer-note"><span class="g-chip ' + (field.tone === 'ok' ? 'ok' : 'warn') + '">' + (field.tone === 'ok' ? 'Set up' : 'Not finished') + '</span> ' + escapeHtml(field.label) + '</p>';
        }
        if (field.type === 'help') {
            return '<details class="g-drawer-help"><summary>Where to find these</summary><p>' + escapeHtml(field.label) + '</p></details>';
        }
        if (field.type === 'password') {
            return '<label class="g-fld">' + escapeHtml(field.label) + '<input name="' + name + '" type="password" autocomplete="new-password" spellcheck="false" placeholder="' + escapeHtml(field.placeholder || '') + '" value=""></label>';
        }
        const type = field.type === 'number' ? 'number' : 'text';
        return '<label class="g-fld">' + escapeHtml(field.label) + '<input name="' + name + '" type="' + type + '" value="' + escapeHtml(value == null ? '' : value) + '"></label>';
    }

    // A field with a condition shows only while the select it depends on holds that value.
    function paintConditions(root, list) {
        list.forEach(function (field) {
            if (!field.when) return;
            const input = root.querySelector('[name="' + field.name + '"]');
            const label = input ? input.closest('label') : null;
            if (!label) return;
            label.hidden = !Object.keys(field.when).every(function (key) {
                const source = root.querySelector('[name="' + key + '"]');
                return source && source.value === field.when[key];
            });
        });
    }

    function loadToolSettings() {
        if (!toolDrawer) return;
        fetch(toolUrl(), { credentials: 'same-origin', headers: { Accept: 'application/json' } })
            .then(function (res) { return res.ok ? res.json() : null; })
            .then(function (data) {
                if (!data) return;
                const title = document.getElementById('tool-settings-title');
                const fields = document.getElementById('tool-settings-fields');
                const all = document.getElementById('tool-settings-all');
                const save = document.getElementById('tool-settings-save');
                if (title) title.textContent = data.title || 'Settings';
                if (all && data.href) all.href = data.href;
                if (!fields) return;
                const list = data.fields || [];
                fields.innerHTML = list.map(function (field) {
                    return fieldHtml(field, data.values ? data.values[field.name] : '');
                }).join('');
                paintConditions(fields, list);
                fields.onchange = function () { paintConditions(fields, list); };
                if (save) save.hidden = list.length === 0;
                const node = drawer();
                if (node && !node.hidden) {
                    const first = focusables(node)[0] || node;
                    first.focus();
                }
            })
            .catch(function () {});
    }

    if (ask) ask.addEventListener('click', function () { openPalette(''); });
    document.addEventListener('keydown', function (event) {
        if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 'k') {
            event.preventDefault();
            openPalette('');
        }
        if (event.key === 'Escape') {
            const layerOpen = (errorModal && !errorModal.hidden)
                || (healthDrawer() && !healthDrawer().hidden)
                || (toolDrawer && !toolDrawer.hidden)
                || (palette && !palette.hidden);
            if (layerOpen) {
                event.preventDefault();
                event.stopImmediatePropagation();
            }
            if (errorModal && !errorModal.hidden) closeError();
            else if ((healthDrawer() && !healthDrawer().hidden) || (toolDrawer && !toolDrawer.hidden)) closeDrawer();
            else closePalette();
            openMore(false);
        }
        trapTab(event, openLayer());
        if (!palette || palette.hidden) return;
        if (event.key === 'ArrowDown') {
            event.preventDefault();
            paletteIndex = Math.min(paletteRows.length - 1, paletteIndex + 1);
            markPalette();
        }
        if (event.key === 'ArrowUp') {
            event.preventDefault();
            paletteIndex = Math.max(0, paletteIndex - 1);
            markPalette();
        }
        if (event.key === 'Enter' && document.activeElement === paletteInput) {
            event.preventDefault();
            if (event.isComposing) return;
            if (event.ctrlKey || event.metaKey) {
                if (paletteInput.value.trim() !== '') runAction('add_todo');
                return;
            }
            // The list lags the typing by a moment, so a question is judged on the text itself.
            if (paletteIndex === 0 && looksLikeQuestion(paletteInput.value)) askPalette();
            else activatePalette();
        }
    });
    if (paletteInput) {
        paletteInput.addEventListener('input', function () {
            window.clearTimeout(paletteTimer);
            paletteTimer = window.setTimeout(function () {
                runPalette(paletteInput.value, false);
            }, 180);
        });
    }
    if (palette) {
        palette.addEventListener('click', function (event) {
            if (event.target === palette) closePalette();
            const row = event.target.closest('.g-palette-row');
            if (!row) return;
            paletteIndex = Number(row.getAttribute('data-i') || 0);
            activatePalette();
        });
    }
    document.querySelectorAll('.g-settings-open, [data-glass-settings]').forEach(function (button) {
        button.addEventListener('click', openDrawer);
    });
    const toolClose = document.getElementById('tool-settings-close');
    if (toolClose) toolClose.addEventListener('click', closeDrawer);
    document.addEventListener('click', function (event) {
        if (event.target.closest && event.target.closest('#health-settings-close')) closeDrawer();
    });
    const toolForm = document.getElementById('tool-settings-form');
    if (toolForm) {
        toolForm.addEventListener('submit', function (event) {
            event.preventDefault();
            const body = {};
            const line = document.getElementById('tool-settings-error');
            if (line) { line.hidden = true; line.textContent = ''; }
            toolForm.querySelectorAll('input, select, textarea').forEach(function (input) {
                if (!input.name) return;
                body[input.name] = input.type === 'checkbox' ? input.checked : input.value;
            });
            if (!Object.keys(body).length) return;
            fetch(toolUrl(), {
                method: 'POST',
                credentials: 'same-origin',
                headers: csrfHeaders(true),
                body: JSON.stringify(body)
            }).then(function (res) {
                return res.json().catch(function () { return {}; }).then(function (data) {
                    if (!res.ok) {
                        const err = new Error(data.error || 'Those settings did not save.');
                        err.fields = data.fields;
                        throw err;
                    }
                    return data;
                });
            }).then(function (data) {
                closeDrawer();
                showBanner('Settings saved.', 'ok');
                applyToolSettings(body);
                document.dispatchEvent(new CustomEvent('lifedash:tool-settings', { detail: { tool: tool, values: data.values || {} } }));
            }).catch(function (err) {
                const text = Object.values((err && err.fields) || {})[0] || (err && err.message) || 'Those settings did not save.';
                if (line) {
                    line.textContent = text;
                    line.hidden = false;
                    return;
                }
                showError(text);
            });
        });
    }
    function applyToolSettings(values) {
        if (tool === 'homelab') {
            window.setTimeout(function () { window.location.reload(); }, 400);
            return;
        }
        if (tool === 'spotify' && 'player_enabled' in values) {
            document.dispatchEvent(new CustomEvent('ld-spotify-player', { detail: { on: !!values.player_enabled } }));
            return;
        }
        if (tool === 'clock') {
            window.setTimeout(function () { window.location.reload(); }, 400);
            return;
        }
        if (tool !== 'home' || !window.DashboardTheme) return;
        if (values.color_scheme) window.DashboardTheme.applyScheme(values.color_scheme);
        if ('starfield_background' in values && window.DashboardStarfield) window.DashboardStarfield.setStarfieldPref(!!values.starfield_background);
        if (values.theme) window.DashboardTheme.apply(values.theme);
    }
    if (/[?&]settings=1\b/.test(location.search)) openDrawer();
    if (moreBtn) moreBtn.addEventListener('click', function () { openMore(morePanel && morePanel.hidden); });
    const moreClose = document.getElementById('glass-more-close');
    if (moreClose) moreClose.addEventListener('click', function () { openMore(false); });
    if (banner) {
        banner.addEventListener('click', function (event) {
            if (event.target.closest('[data-banner-dismiss]')) banner.hidden = true;
        });
    }
    const errorDismiss = document.getElementById('glass-error-dismiss');
    if (errorDismiss) errorDismiss.addEventListener('click', closeError);

    const Speech = window.SpeechRecognition || window.webkitSpeechRecognition;
    if (Speech && paletteMic) {
        paletteMic.hidden = false;
        paletteMic.addEventListener('click', function () {
            const rec = new Speech();
            rec.lang = 'en-US';
            rec.onresult = function (event) {
                const text = event.results[0] && event.results[0][0] ? event.results[0][0].transcript : '';
                if (paletteInput) {
                    paletteInput.value = text;
                    askPalette();
                }
            };
            rec.start();
        });
    }

    // The colors menu closes like any other menu.
    const look = document.querySelector('.g-look');
    if (look) {
        document.addEventListener('click', function (event) {
            if (look.open && !look.contains(event.target)) look.open = false;
        });
        look.addEventListener('keydown', function (event) {
            if (event.key !== 'Escape' || !look.open) return;
            event.stopPropagation();
            look.open = false;
            look.querySelector('summary').focus();
        });
    }

    const clockEl = document.getElementById('live-clock');
    function paintClock() {
        if (!clockEl) return;
        const now = window.DashboardTime && typeof window.DashboardTime.now === 'function'
            ? window.DashboardTime.now()
            : new Date();
        // The same zone as the Clock page: this device's zone when that is on, else the saved zone.
        const auto = clockEl.dataset.auto === '1';
        clockEl.textContent = now.toLocaleTimeString('en-US', { hour: 'numeric', minute: '2-digit', timeZone: auto ? undefined : (clockEl.dataset.zone || undefined) });
        const greeting = document.getElementById('home-greeting');
        if (!greeting) return;
        const hour = Number(now.toLocaleTimeString('en-US', { hour: 'numeric', hourCycle: 'h23', timeZone: auto ? undefined : (clockEl.dataset.zone || undefined) }));
        greeting.textContent = hour < 12 ? 'Good morning' : (hour < 17 ? 'Good afternoon' : 'Good evening');
    }
    paintClock();
    setInterval(paintClock, 1000);

    function paintTodoCount() {
        const count = document.getElementById('glass-todo-count');
        if (!count) return;
        fetch('/api/todos/widget', { credentials: 'same-origin', headers: { Accept: 'application/json' } })
            .then(function (res) { return res.ok ? res.json() : null; })
            .then(function (data) {
                const n = data && Array.isArray(data.items) ? data.items.length : 0;
                count.textContent = n ? String(n) : '';
            })
            .catch(function () {});
    }
    paintTodoCount();

    // A form opens from its button, so a page starts with its information.
    function setModal(modal, on) {
        if (!modal) return;
        modal.classList.toggle('hidden', !on);
        document.body.classList.toggle('app-modal-open', !!document.querySelector('.app-modal:not(.hidden)'));
    }
    document.addEventListener('click', function (event) {
        const opener = event.target.closest('[data-modal-open]');
        if (opener) {
            event.preventDefault();
            setModal(document.getElementById(opener.getAttribute('data-modal-open')), true);
            return;
        }
        const close = event.target.closest('.g-form-modal [data-close]');
        if (close) setModal(close.closest('.g-form-modal'), false);
    });
    /** The error line of the open dialog's form. A dialog built without one gets one above its buttons. */
    function formErrorLine() {
        const form = document.querySelector('.app-modal:not(.hidden) form');
        if (!form) return document.querySelector('.g-form-modal:not(.hidden) .g-form-error');
        let line = form.querySelector('.g-form-error');
        if (!line) {
            line = document.createElement('p');
            line.className = 'g-form-error';
            line.setAttribute('role', 'alert');
            let before = form.querySelector('[type="submit"]');
            while (before && before.parentElement !== form) before = before.parentElement;
            form.insertBefore(line, before);
        }
        return line;
    }
    document.addEventListener('submit', function (event) {
        event.target.querySelectorAll('.g-form-error').forEach(function (line) { line.hidden = true; });
    }, true);
    /** Puts an error in the open form, or else on the page, where it stays in view while the page scrolls. */
    function showFailure(pageLine, err) {
        const text = Object.values((err && err.fields) || {})[0] || (err && err.message) || String(err || 'That did not work.');
        const line = formErrorLine();
        if (line) {
            line.textContent = text;
            line.hidden = false;
        } else if (pageLine) {
            pageLine.textContent = text;
            pageLine.classList.remove('hidden');
            pageLine.hidden = false;
        }
    }

    window.GlassShell = {
        fail: showFailure,
        openModal: function (id) { setModal(document.getElementById(id), true); },
        closeModal: function (id) { setModal(document.getElementById(id), false); },
        banner: showBanner,
        error: showError
    };

    const find = document.getElementById('settings-find');
    if (find) {
        find.addEventListener('input', function () {
            const q = find.value.trim().toLowerCase();
            document.querySelectorAll('.g-settings-grid .g-settings-row').forEach(function (row) {
                const hay = (row.textContent || '').toLowerCase();
                row.hidden = q !== '' && hay.indexOf(q) === -1;
            });
            document.querySelectorAll('.g-settings-grid .g-panel').forEach(function (panel) {
                const visible = panel.querySelector('.g-settings-row:not([hidden])');
                panel.hidden = q !== '' && !visible;
            });
        });
    }

    // The save bar says so only after something on the form changed.
    document.querySelectorAll('[data-dirty-for]').forEach(function (note) {
        const form = document.getElementById(note.dataset.dirtyFor);
        if (!form) return;
        const show = function () { note.hidden = false; };
        form.addEventListener('input', show);
        form.addEventListener('change', show);
        form.addEventListener('reset', function () { note.hidden = true; });
    });

    // The saved Travel page leaves with the session.
    document.addEventListener('click', function (event) {
        if (event.target.closest('a[href="/logout"]') && window.caches) window.caches.delete('lifedash-travel-v1');
    });
})();
