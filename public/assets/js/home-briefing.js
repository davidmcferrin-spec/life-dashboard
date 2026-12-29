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
            needs.innerHTML = '<p class="g-page-sub">Nothing needs you right now.</p>';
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
                const tone = row.tone === 'bad' ? ' primary' : '';
                control = '<a class="g-btn' + tone + '" href="' + escapeHtml(row.href || '/') + '">' + action + '</a>';
            }
            return '<div class="g-home-need"><div><b>' + title + '</b><small>' + detail + '</small></div>' + control + '</div>';
        }).join('');
        bindReturned();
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
})();
