/**
 * home-briefing.js — the Home panels.
 *
 * The page reads /api/v1/home/briefing?view=1 in the background: a moment after something
 * changes, every 30 seconds while the page is on screen, and when it comes back into view.
 * Only the panels whose content changed are swapped, so nothing jumps.
 */
(function () {
    'use strict';
    const root = document.getElementById('home-briefing');
    if (!root) return;
    const POLL_MS = 30000;
    // Long enough to undo a wrong tap before a bought item leaves.
    const SETTLE_MS = 3000;
    const EVENT_MS = 1000;
    const text = document.getElementById('home-take-text');
    const sources = document.getElementById('home-take-sources');
    let saving = 0;
    let holdUntil = 0;
    let timer = 0;
    let dueAt = 0;
    let turn = 0;
    let lastRead = Date.now();

    /* Live panels */
    function live(box) {
        const out = new Map();
        box.querySelectorAll('[data-live]').forEach(function (node) { out.set(node.getAttribute('data-live'), node); });
        return out;
    }

    // What the server last sent for each panel. A tap paints ahead of it.
    const sent = new Map();
    live(root).forEach(function (node, key) { sent.set(key, node.outerHTML); });

    function swap(old, fresh) {
        const buttons = Array.from(old.querySelectorAll('button, a'));
        const at = buttons.indexOf(document.activeElement);
        old.replaceWith(fresh);
        if (at < 0) return;
        const next = fresh.querySelectorAll('button, a');
        if (next.length) next[Math.min(at, next.length - 1)].focus({ preventScroll: true });
    }

    function paint(html) {
        const doc = new DOMParser().parseFromString(html, 'text/html');
        const next = doc.getElementById('home-briefing');
        if (!next) return;
        const now = live(root);
        const fresh = live(next);
        fresh.forEach(function (node, key) {
            const old = now.get(key);
            const markup = node.outerHTML;
            if (old && sent.get(key) === markup && !old.hasAttribute('data-touched')) return;
            sent.set(key, markup);
            const node2 = document.importNode(node, true);
            if (old) {
                swap(old, node2);
                return;
            }
            // A panel that was not there, such as Now playing, goes where the server put it.
            const grid = document.getElementById('home-grid');
            if (!node.parentNode || node.parentNode.id !== 'home-grid') return;
            let after = node.nextElementSibling;
            let anchor = null;
            while (after && !anchor) {
                const mark = after.getAttribute('data-live');
                anchor = mark ? live(grid).get(mark) || null : document.getElementById(after.id);
                after = after.nextElementSibling;
            }
            grid.insertBefore(node2, anchor);
        });
        now.forEach(function (node, key) {
            if (fresh.has(key)) return;
            node.remove();
            sent.delete(key);
        });
        // spotify-player.js runs the Now playing panel, and can know a newer song than the server did.
        document.dispatchEvent(new CustomEvent('ld-now-tile'));
        root.setAttribute('data-needs', next.getAttribute('data-needs') || '0');
    }

    function read() {
        timer = 0;
        dueAt = 0;
        const mine = ++turn;
        lastRead = Date.now();
        return fetch('/api/v1/home/briefing?view=1', { credentials: 'same-origin', headers: { Accept: 'application/json' } })
            .then(function (res) {
                if (res.status === 401) window.location.href = '/login';
                return res.ok ? res.json() : null;
            })
            .then(function (data) {
                // A tap that is still being saved, or a newer read, paints on its own.
                if (!data || mine !== turn) return;
                if (saving || Date.now() < holdUntil) soon(EVENT_MS);
                else paint(data.html);
            })
            .catch(function () { /* offline: the next read tries again */ });
    }

    /** Read once, wait ms from now or until the current hold ends, whichever is later. */
    function soon(ms) {
        const at = Math.max(Date.now() + ms, holdUntil);
        if (timer && dueAt >= at) return;
        clearTimeout(timer);
        dueAt = at;
        timer = setTimeout(read, at - Date.now());
    }

    document.addEventListener('ld-spotify-now', function (event) {
        const now = event.detail && event.detail.now;
        if (now && now.name && !document.getElementById('home-playing')) soon(EVENT_MS);
    });
    document.addEventListener('lifedash:todos-changed', function () { soon(0); });
    window.addEventListener('lifedash:event', function () {
        // A sync writes many rows. One read a few seconds later covers them.
        if (!timer && !document.hidden) soon(Math.max(EVENT_MS, 5000 - (Date.now() - lastRead)));
    });
    window.addEventListener('lifedash:resync', function () { soon(0); });
    document.addEventListener('visibilitychange', function () { if (!document.hidden) soon(0); });
    setInterval(function () {
        if (!document.hidden && !timer && Date.now() - lastRead >= POLL_MS - 500) read();
    }, 5000);
    // The page came with the last known server state. This asks the servers now.
    soon(0);

    /** Money goes last, so taking it out leaves no stray comma. */
    function named(names) {
        return names.filter(function (name) { return name !== 'money'; }).concat(names.includes('money') ? ['money'] : []).map(function (name, i) {
            return { text: (i ? ', ' : 'From ') + name, kind: name === 'money' ? 'money' : '' };
        });
    }

    /** One span per part, so privacy mode can take one out and leave the rest. */
    function marked(parts, after) {
        return parts.map(function (part) {
            const span = document.createElement('span');
            span.textContent = part.text + after;
            if (part.kind) span.setAttribute('data-private', part.kind);
            return span;
        });
    }

    /* The assistant's take is written once per visit. */
    fetch('/api/v1/home/briefing?take=1', { credentials: 'same-origin', headers: { Accept: 'application/json' } })
        .then(function (res) { return res.ok ? res.json() : null; })
        .then(function (data) {
            if (!data || !text) return;
            const take = data.take || {};
            const parts = Array.isArray(take.parts) && take.text ? take.parts : [{ text: take.text || take.empty || 'No sources have data for a summary yet.', kind: '' }];
            text.replaceChildren.apply(text, marked(parts, ' '));
            const names = Array.isArray(take.sources) ? take.sources : (data.sources || []);
            if (!sources) return;
            sources.replaceChildren.apply(sources, marked(named(names), ''));
        })
        .catch(function () {
            if (text) text.textContent = 'The assistant could not write a summary from the current sources.';
        });

    /* Taps */
    function send(path, body) {
        return fetch('/api/v1' + path, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-CSRF-Token': window.getCsrfToken ? window.getCsrfToken() : ''
            },
            body: JSON.stringify(body || {})
        }).then(function (res) {
            return res.json().catch(function () { return {}; }).then(function (data) {
                if (!res.ok) throw new Error(data.error || 'That did not save.');
                return data;
            });
        });
    }

    /** Save a tap, show it at once, then let the feed bring the rest up to date. */
    function save(button, path, body, settle, shown) {
        if (button.disabled) return;
        button.disabled = true;
        saving += 1;
        send(path, body).then(function () {
            const panel = button.closest('[data-live]');
            if (panel) panel.setAttribute('data-touched', '');
            if (shown) shown();
            holdUntil = Date.now() + settle;
        }).catch(function (err) {
            if (window.GlassShell) window.GlassShell.error(err && err.message ? err.message : 'That did not save.');
        }).then(function () {
            saving -= 1;
            button.disabled = false;
            soon(0);
        });
    }

    root.addEventListener('click', function (event) {
        const button = event.target.closest('button');
        if (!button) return;
        const pressed = button.getAttribute('aria-pressed') === 'true';
        const row = button.closest('.g-row');

        if (button.hasAttribute('data-call-returned')) {
            save(button, '/calls/' + encodeURIComponent(button.getAttribute('data-call-returned')) + '/status', { status: 'returned', return_needed: false }, 0);
        } else if (button.matches('.g-tick') && row.hasAttribute('data-habit')) {
            const id = row.getAttribute('data-habit');
            if (button.getAttribute('data-count') === '1' && !pressed) {
                save(button, '/datapoints/increment', { metric_id: Number(id), amount: 1 }, 0);
            } else {
                save(button, '/habits/' + encodeURIComponent(id) + '/toggle', {}, 0, function () {
                    button.setAttribute('aria-pressed', pressed ? 'false' : 'true');
                    row.classList.toggle('done', !pressed);
                });
            }
        } else if (button.matches('.g-tick') && row.hasAttribute('data-shop')) {
            save(button, '/shopping/items/' + row.getAttribute('data-shop') + '/check', { bought: !pressed }, SETTLE_MS, function () {
                button.setAttribute('aria-pressed', pressed ? 'false' : 'true');
                row.classList.toggle('done', !pressed);
            });
        } else if (button.closest('.g-mood')) {
            const mood = button.closest('.g-mood');
            save(button, '/metrics/' + mood.getAttribute('data-metric') + '/datapoints', { value: Number(button.getAttribute('data-value')), source: 'widget' }, 0, function () {
                mood.querySelectorAll('button').forEach(function (other) { other.setAttribute('aria-pressed', other === button ? 'true' : 'false'); });
            });
        } else if (button.hasAttribute('data-drink')) {
            save(button, '/health/water/drinks', { kind: button.getAttribute('data-drink') }, 0);
        } else if (button.hasAttribute('data-water')) {
            save(button, '/datapoints/increment', { key: button.closest('#home-water').getAttribute('data-key'), amount: Number(button.getAttribute('data-water')) }, 0);
        }
    });

    /* Timers. timers.js reads them on its own, so one started or dismissed anywhere shows here. */
    const timerPanel = document.getElementById('home-timers');
    const timerList = document.getElementById('home-timer-list');

    function timerButton(label, verb) {
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'g-btn';
        button.dataset.timerDo = verb;
        button.textContent = label;
        return button;
    }

    function timerRow(t, state) {
        const row = document.createElement('div');
        row.className = 'g-row';
        row.dataset.timer = String(t.id);
        const text = document.createElement('div');
        text.append(document.createElement('b'), document.createElement('small'));
        text.firstChild.textContent = t.name;
        row.append(text);
        if (state === 'done') row.append(timerButton('Snooze', 'snooze'), timerButton('Dismiss', 'stop'));
        else {
            if (state === 'paused') row.append(timerButton('Resume', 'start'));
            else if (t.mode !== 'until') row.append(timerButton('Pause', 'pause'));
            row.append(timerButton('Stop', 'stop'));
        }
        return row;
    }

    function paintTimers(timers) {
        const T = window.Timers;
        const rows = timers.map(function (t) { return { t: t, v: T.math.view(t, T.now()) }; })
            .filter(function (row) { return row.v.state !== 'idle'; });
        timerPanel.hidden = !rows.length;
        const mark = JSON.stringify(rows.map(function (row) { return [row.t.id, row.t.name, row.v.state]; }));
        if (timerList.dataset.mark !== mark) {
            timerList.dataset.mark = mark;
            timerList.replaceChildren(...rows.map(function (row) { return timerRow(row.t, row.v.state); }));
        }
        rows.forEach(function (row, i) {
            const left = timerList.children[i].querySelector('small');
            const words = row.v.state === 'done' ? 'Finished' : row.v.text + (row.v.state === 'paused' ? ', paused' : '');
            if (left.textContent !== words) left.textContent = words;
        });
    }

    if (timerPanel) {
        // timers.js is deferred, so it is ready once the page is parsed.
        document.addEventListener('DOMContentLoaded', function () {
            if (window.Timers) window.Timers.on(paintTimers, paintTimers);
        });
        timerList.addEventListener('click', function (event) {
            const button = event.target.closest('[data-timer-do]');
            if (!button) return;
            button.disabled = true;
            window.Timers.act(Number(button.closest('[data-timer]').dataset.timer), button.dataset.timerDo).catch(function (err) {
                window.GlassShell.error(err.message);
            }).finally(function () { button.disabled = false; });
        });
    }

    // Widgets repeat some of what is above, so they stay folded until asked for.
    const board = document.getElementById('home-widgets');
    const toggle = document.getElementById('home-widgets-toggle');
    function setBoard(open, remember) {
        if (!board || !toggle) return;
        if (open) board.removeAttribute('data-folded');
        else board.setAttribute('data-folded', '');
        toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
        toggle.querySelector('span:last-child').textContent = open ? 'Hide my widgets' : 'Show my widgets';
        if (open) window.dispatchEvent(new Event('resize'));
        if (!remember) return;
        try { localStorage.setItem('home_widgets_open', open ? '1' : '0'); } catch (err) { /* private window: not remembered */ }
    }
    if (toggle) {
        toggle.addEventListener('click', function () { setBoard(board.hasAttribute('data-folded'), true); });
        let open = false;
        try { open = localStorage.getItem('home_widgets_open') === '1'; } catch (err) { open = false; }
        setBoard(open, false);
    }
})();
