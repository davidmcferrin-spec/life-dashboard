(function () {
    'use strict';
    const root = document.getElementById('home-briefing');
    if (!root) return;
    const text = document.getElementById('home-take-text');
    const sources = document.getElementById('home-take-sources');
    const needs = document.getElementById('home-needs');
    const needsLine = document.getElementById('home-needs-line');

    function paintTake(data) {
        if (!data || !text) return;
        const take = data.take || {};
        if (take.text) {
            text.textContent = take.text;
        } else {
            text.textContent = take.empty || 'No sources have data for a summary yet.';
        }
        if (sources) {
            const names = Array.isArray(take.sources) ? take.sources : (data.sources || []);
            sources.textContent = names.length ? 'From ' + names.join(', ') : '';
        }
    }

    function paintNeeds(data) {
        if (!data) return;
        root.setAttribute('data-needs', String(data.needs_count || 0));
        if (needsLine) needsLine.textContent = data.needs_line || '';
        if (!needs) return;
        const rows = Array.isArray(data.needs) ? data.needs : [];
        if (!rows.length) {
            needs.innerHTML = '<p class="g-empty">Nothing needs you right now.</p>';
            return;
        }
        needs.innerHTML = rows.map(function (row) {
            const title = escapeHtml(row.title || '');
            const detail = escapeHtml(row.detail || '');
            const action = escapeHtml(row.action || 'Open');
            let control;
            if (row.kind === 'call' && Number(row.id) > 0) {
                control = '<button type="button" class="g-btn" data-call-returned="' + escapeHtml(String(row.id)) + '">' + action + '</button>';
            } else {
                control = '<a class="g-btn" href="' + escapeHtml(row.href || '/') + '">' + action + '</a>';
            }
            return '<div class="g-row g-home-need ' + escapeHtml(row.tone || '') + '">' + icon(row.icon || 'circle-alert') + '<div><b>' + title + '</b><small>' + detail + '</small></div>' + control + '</div>';
        }).join('');
        bindReturned();
    }

    function icon(name) {
        return '<span class="g-ic" style="--g-icon:url(/assets/vendor/lucide/' + String(name).replace(/[^a-z0-9-]/g, '') + '.svg)" aria-hidden="true"></span>';
    }

    // The page shows the last known server state. This repaints it once they answered.
    function paintServers(data) {
        const box = document.getElementById('home-server-list');
        const rows = data && Array.isArray(data.servers) ? data.servers : [];
        if (!box || !rows.length) return;
        box.innerHTML = rows.map(function (row) {
            return '<div class="g-row g-home-server"><i class="dot ' + escapeHtml(row.tone || 'ok') + '"></i><div><b>'
                + escapeHtml(row.name || '') + '</b></div><small>' + escapeHtml(row.detail || '') + '</small></div>';
        }).join('');
    }

    function escapeHtml(value) {
        return String(value).replace(/[&<>"']/g, function (ch) {
            return ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[ch];
        });
    }

    function loadBriefing(withTake) {
        return fetch('/api/v1/home/briefing' + (withTake ? '?take=1' : ''), { credentials: 'same-origin', headers: { Accept: 'application/json' } })
            .then(function (res) { return res.ok ? res.json() : null; });
    }

    function refresh() {
        return loadBriefing(false).then(function (data) {
            paintNeeds(data);
            paintServers(data);
        }).catch(function () {});
    }
    refresh();
    document.addEventListener('lifedash:todos-changed', refresh);

    loadBriefing(true)
        .then(paintTake)
        .catch(function () {
            if (text) text.textContent = 'The assistant could not write a summary from the current sources.';
        });

    function csrfHeaders() {
        return {
            Accept: 'application/json',
            'Content-Type': 'application/json',
            'X-CSRF-Token': window.getCsrfToken ? window.getCsrfToken() : ''
        };
    }
    const pause = document.getElementById('home-playing-pause');
    if (pause) {
        pause.addEventListener('click', function () {
            fetch('/api/v1/spotify/playback/pause', { method: 'POST', credentials: 'same-origin', headers: csrfHeaders(), body: '{}' })
                .then(function (res) { if (res.ok) pause.textContent = 'Paused'; })
                .catch(function () {});
        });
    }
    function bindReturned() {
        document.querySelectorAll('[data-call-returned]').forEach(function (button) {
            if (button.getAttribute('data-bound') === '1') return;
            button.setAttribute('data-bound', '1');
            button.addEventListener('click', function () {
                const id = button.getAttribute('data-call-returned');
                fetch('/api/v1/calls/' + encodeURIComponent(id) + '/status', {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: csrfHeaders(),
                    body: JSON.stringify({ status: 'returned', return_needed: false })
                }).then(function (res) {
                    if (!res.ok) return;
                    return loadBriefing(false).then(paintNeeds);
                }).catch(function () {});
            });
        });
    }
    bindReturned();

    function send(path, body) {
        return fetch('/api/v1' + path, {
            method: 'POST', credentials: 'same-origin', headers: csrfHeaders(), body: JSON.stringify(body || {})
        }).then(function (res) {
            return res.json().catch(function () { return {}; }).then(function (data) {
                if (!res.ok) throw new Error(data.error || 'That did not save.');
                return data;
            });
        });
    }

    function failed(err) {
        if (window.GlassShell) window.GlassShell.error(err && err.message ? err.message : 'That did not save.');
    }

    function paintHabitRing() {
        const ring = document.getElementById('home-ring-habits');
        if (!ring) return;
        const total = Number(ring.getAttribute('data-total')) || 0;
        const done = document.querySelectorAll('#home-habits .g-tick[aria-pressed="true"]').length;
        ring.querySelector('.g-ring').style.setProperty('--pct', total ? String(Math.round(done / total * 100)) : '0');
        ring.querySelector('b').textContent = done + '/' + total;
        ring.querySelector('.dl').textContent = (total - done) + ' left today';
    }

    function busy(button, work) {
        if (button.disabled) return;
        button.disabled = true;
        work().catch(failed).then(function () { button.disabled = false; });
    }

    const habits = document.getElementById('home-habits');
    if (habits) {
        habits.addEventListener('click', function (event) {
            const tick = event.target.closest('.g-tick');
            if (!tick) return;
            const row = tick.closest('[data-habit]');
            const id = row.getAttribute('data-habit');
            const counting = tick.getAttribute('data-count') === '1' && tick.getAttribute('aria-pressed') !== 'true';
            busy(tick, function () {
                const call = counting
                    ? send('/datapoints/increment', { metric_id: Number(id), amount: 1 })
                    : send('/habits/' + encodeURIComponent(id) + '/toggle');
                return call.then(function () {
                    return fetch('/api/v1/habits/today', { credentials: 'same-origin', headers: { Accept: 'application/json' } });
                }).then(function (res) { return res.json(); }).then(function (data) {
                    (data.items || []).forEach(function (item) {
                        if (item.kind !== 'habit' || String(item.metric_id) !== id) return;
                        tick.setAttribute('aria-pressed', item.done ? 'true' : 'false');
                        row.classList.toggle('done', !!item.done);
                        const small = row.querySelector('small');
                        if (tick.getAttribute('data-count') === '1') small.textContent = item.progress + ' of ' + item.daily_target;
                        else small.textContent = item.streak > 0 ? item.streak + (item.streak === 1 ? ' day' : ' days') + ' in a row' : '';
                    });
                    paintHabitRing();
                });
            });
        });
    }

    const mood = root.querySelector('.g-mood');
    if (mood) {
        mood.addEventListener('click', function (event) {
            const button = event.target.closest('button[data-value]');
            if (!button) return;
            busy(button, function () {
                return send('/metrics/' + mood.getAttribute('data-metric') + '/datapoints', { value: Number(button.getAttribute('data-value')), source: 'widget' })
                    .then(function () {
                        mood.querySelectorAll('button').forEach(function (other) {
                            other.setAttribute('aria-pressed', other === button ? 'true' : 'false');
                        });
                    });
            });
        });
    }

    const water = document.getElementById('home-water');
    if (water) {
        water.addEventListener('click', function (event) {
            const button = event.target.closest('[data-water]');
            if (!button) return;
            busy(button, function () {
                return send('/datapoints/increment', { key: water.getAttribute('data-key'), amount: Number(button.getAttribute('data-water')) })
                    .then(function (data) {
                        const goal = Number(water.getAttribute('data-goal')) || 0;
                        const now = Number(data.progress != null ? data.progress : (data.item || {}).progress);
                        if (!isFinite(now)) return;
                        water.querySelector('small').textContent = now + ' of ' + goal + ' ' + water.getAttribute('data-unit');
                        water.querySelector('.g-bar i').style.width = (goal ? Math.min(100, Math.round(now / goal * 100)) : 0) + '%';
                    });
            });
        });
    }

    const shop = document.getElementById('home-shopping');
    if (shop) {
        shop.addEventListener('click', function (event) {
            const tick = event.target.closest('.g-tick');
            if (!tick) return;
            const row = tick.closest('[data-shop]');
            const bought = tick.getAttribute('aria-pressed') !== 'true';
            busy(tick, function () {
                return send('/shopping/items/' + row.getAttribute('data-shop') + '/check', { bought: bought }).then(function () {
                    tick.setAttribute('aria-pressed', bought ? 'true' : 'false');
                    row.classList.toggle('done', bought);
                });
            });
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
