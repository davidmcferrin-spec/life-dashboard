(function () {
    'use strict';
    if (!document.body.classList.contains('glass-shell')) return;

    const ask = document.getElementById('glass-ask');
    const palette = document.getElementById('glass-palette');
    const paletteInput = document.getElementById('glass-palette-input');
    const paletteResults = document.getElementById('glass-palette-results');
    const paletteMic = document.getElementById('glass-palette-mic');
    const toolDrawer = document.getElementById('tool-settings');
    const healthDrawer = document.getElementById('health-settings');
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
    let lastFocus = null;

    function csrfHeaders(json) {
        const headers = { Accept: 'application/json' };
        if (json) headers['Content-Type'] = 'application/json';
        headers['X-CSRF-Token'] = window.getCsrfToken ? window.getCsrfToken() : '';
        return headers;
    }

    function drawer() {
        return healthDrawer || toolDrawer;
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

    function openDrawer() {
        const node = drawer();
        if (!node) return;
        rememberFocus();
        node.hidden = false;
        if (node === toolDrawer) loadToolSettings();
        const first = focusables(node)[0] || node;
        first.focus();
    }

    function closeDrawer() {
        const wasOpen = (healthDrawer && !healthDrawer.hidden) || (toolDrawer && !toolDrawer.hidden);
        if (healthDrawer) healthDrawer.hidden = true;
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

    function showBanner(text, tone) {
        if (!banner || !text) return;
        banner.hidden = false;
        banner.innerHTML = '<div class="g-alert' + (tone === 'ok' ? ' ok' : '') + '" role="status"><span class="msg"></span><button type="button" class="g-btn" data-banner-dismiss>Dismiss</button></div>';
        banner.querySelector('.msg').textContent = text;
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

    function promoteAlerts() {
        const nodes = document.querySelectorAll('.ld-error, .platform-error, .settings-error, [data-inline-alert], [role="alert"], .ld-field-error, [data-add-note], [data-homelab-status], .homelab-form-note, .text-danger, .flight-error');
        nodes.forEach(function (node) {
            if (node.closest('#glass-banner, #glass-error-modal, .g-overlay, .g-dialog')) return;
            if (node.getAttribute('data-promoted') === '1') return;
            if (node.matches('button, a, input, select, textarea')) return;
            const text = (node.textContent || '').trim();
            if (!text || node.classList.contains('hidden') || node.hidden) return;
            if (/^(Loading|Ready|Saved|OK|Revoked)\b/i.test(text)) return;
            if (node.hasAttribute('data-homelab-status')) return;
            const style = window.getComputedStyle(node);
            if (style.display === 'none' || style.visibility === 'hidden') return;
            showError(text);
            node.setAttribute('data-promoted', '1');
        });
    }

    function renderPalette(data) {
        if (!paletteResults) return;
        paletteRows = [];
        const parts = [];
        const answerText = data.answer && data.answer.text ? String(data.answer.text) : '';
        const answerOk = answerText !== '' && !/could not answer|No configured provider|No answer yet/i.test(answerText);
        if (answerOk) {
            parts.push('<div class="g-palette-answer"><p></p><div class="g-palette-actions"></div></div>');
        }
        function addGroup(title, rows, kind) {
            if (!rows || !rows.length) return;
            parts.push('<p class="g-palette-label">' + title + '</p>');
            rows.forEach(function (row) {
                const i = paletteRows.length;
                paletteRows.push({ kind: kind, row: row });
                const hint = row.hint || row.group || row.dataset || '';
                parts.push('<button type="button" class="g-palette-row" data-i="' + i + '"><span>' + escapeHtml(row.label || row.title || '') + '</span><small>' + escapeHtml(hint) + '</small></button>');
            });
        }
        addGroup('Go to', data.goto || [], 'goto');
        addGroup('Settings', data.settings || [], 'settings');
        addGroup('Do', data.actions || [], 'action');
        addGroup('Found', (data.hits || []).map(function (hit) {
            return { label: hit.title, hint: hit.dataset, href: hit.url };
        }), 'goto');
        paletteResults.innerHTML = parts.join('');
        if (answerOk) {
            const box = paletteResults.querySelector('.g-palette-answer p');
            if (box) box.textContent = answerText;
            const actions = paletteResults.querySelector('.g-palette-actions');
            (data.answer.actions || []).forEach(function (action) {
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

    function escapeHtml(value) {
        return String(value).replace(/[&<>"']/g, function (ch) {
            return ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[ch];
        });
    }

    function markPalette() {
        if (!paletteResults) return;
        paletteResults.querySelectorAll('.g-palette-row').forEach(function (row, i) {
            row.classList.toggle('on', i === paletteIndex);
        });
    }

    function runPalette(q, askNow) {
        const seq = ++paletteSeq;
        if (paletteAbort) paletteAbort.abort();
        paletteAbort = typeof AbortController === 'function' ? new AbortController() : null;
        const url = '/api/v1/search/palette?q=' + encodeURIComponent(q || '') + (askNow ? '&ask=1' : '');
        fetch(url, { credentials: 'same-origin', headers: { Accept: 'application/json' }, signal: paletteAbort ? paletteAbort.signal : undefined })
            .then(function (res) { return res.ok ? res.json() : null; })
            .then(function (data) { if (seq === paletteSeq && data) renderPalette(data); })
            .catch(function () {});
    }

    function runAction(id) {
        fetch('/api/v1/search/palette', {
            method: 'POST',
            credentials: 'same-origin',
            headers: csrfHeaders(true),
            body: JSON.stringify({ id: id, q: paletteInput ? paletteInput.value : '' })
        }).then(function (res) {
            return res.json().catch(function () { return {}; }).then(function (data) {
                return { ok: res.ok, data: data };
            });
        }).then(function (result) {
            if (!result.ok) {
                showBanner((result.data && result.data.error) || 'That action did not finish.');
                return;
            }
            if (result.data && result.data.href) window.location.href = result.data.href;
        }).catch(function () { showBanner('That action did not finish.'); });
    }

    function activatePalette() {
        const item = paletteRows[paletteIndex];
        if (!item) {
            if (paletteInput && paletteInput.value.trim() !== '') runPalette(paletteInput.value, true);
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
        const type = field.type === 'number' ? 'number' : 'text';
        return '<label class="g-fld">' + escapeHtml(field.label) + '<input name="' + name + '" type="' + type + '" value="' + escapeHtml(value == null ? '' : value) + '"></label>';
    }

    function loadToolSettings() {
        if (!toolDrawer) return;
        fetch('/api/v1/settings/tool/' + encodeURIComponent(tool), { credentials: 'same-origin', headers: { Accept: 'application/json' } })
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
                || (healthDrawer && !healthDrawer.hidden)
                || (toolDrawer && !toolDrawer.hidden)
                || (palette && !palette.hidden);
            if (layerOpen) {
                event.preventDefault();
                event.stopImmediatePropagation();
            }
            if (errorModal && !errorModal.hidden) closeError();
            else if ((healthDrawer && !healthDrawer.hidden) || (toolDrawer && !toolDrawer.hidden)) closeDrawer();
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
            if (paletteInput.value.trim() !== '' && (!paletteRows.length || event.shiftKey)) {
                runPalette(paletteInput.value, true);
            } else {
                activatePalette();
            }
        }
    });
    if (paletteInput) {
        paletteInput.addEventListener('input', function () {
            window.clearTimeout(paletteTimer);
            paletteTimer = window.setTimeout(function () {
                runPalette(paletteInput.value, paletteInput.value.trim().length > 2);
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
    const healthClose = document.getElementById('health-settings-close');
    if (healthClose) healthClose.addEventListener('click', closeDrawer);
    const toolForm = document.getElementById('tool-settings-form');
    if (toolForm) {
        toolForm.addEventListener('submit', function (event) {
            event.preventDefault();
            const body = {};
            toolForm.querySelectorAll('input, select').forEach(function (input) {
                if (!input.name) return;
                body[input.name] = input.type === 'checkbox' ? input.checked : input.value;
            });
            if (!Object.keys(body).length) return;
            fetch('/api/v1/settings/tool/' + encodeURIComponent(tool), {
                method: 'POST',
                credentials: 'same-origin',
                headers: csrfHeaders(true),
                body: JSON.stringify(body)
            }).then(function (res) { return res.ok ? res.json() : Promise.reject(); })
                .then(function () { closeDrawer(); showBanner('Settings saved.', 'ok'); })
                .catch(function () { showError('Those settings did not save.'); });
        });
    }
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
                    runPalette(text, true);
                }
            };
            rec.start();
        });
    }

    const clockEl = document.getElementById('live-clock');
    function paintClock() {
        if (!clockEl) return;
        const now = window.DashboardTime && typeof window.DashboardTime.now === 'function'
            ? window.DashboardTime.now()
            : new Date();
        clockEl.textContent = now.toLocaleTimeString('en-US', { hour: 'numeric', minute: '2-digit' });
    }
    paintClock();
    setInterval(paintClock, 1000);

    const count = document.getElementById('glass-todo-count');
    if (count) {
        fetch('/api/todos/widget', { credentials: 'same-origin', headers: { Accept: 'application/json' } })
            .then(function (res) { return res.ok ? res.json() : null; })
            .then(function (data) {
                const n = data && Array.isArray(data.items) ? data.items.length : 0;
                if (n) count.textContent = String(n);
            })
            .catch(function () {});
    }

    document.querySelectorAll('.g-nav[href*="#"]').forEach(function (link) {
        const href = link.getAttribute('href') || '';
        const hash = href.split('#')[1] || '';
        if (hash && location.pathname === '/homelab' && location.hash === '#' + hash) {
            link.classList.add('active');
        }
    });
    window.addEventListener('hashchange', function () {
        document.querySelectorAll('.g-nav[href*="#"]').forEach(function (link) {
            const href = link.getAttribute('href') || '';
            link.classList.toggle('active', location.pathname === '/homelab' && href.endsWith(location.hash));
        });
    });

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

    promoteAlerts();
    const observer = new MutationObserver(function () { promoteAlerts(); });
    observer.observe(document.body, { childList: true, subtree: true, characterData: true, attributes: true, attributeFilter: ['class', 'hidden'] });
})();
