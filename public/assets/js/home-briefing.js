(function () {
    'use strict';
    const root = document.getElementById('home-briefing');
    if (!root) return;
    const text = document.getElementById('home-take-text');
    const sources = document.getElementById('home-take-sources');
    fetch('/api/v1/home/briefing?take=1', { credentials: 'same-origin', headers: { Accept: 'application/json' } })
        .then(function (res) { return res.ok ? res.json() : null; })
        .then(function (data) {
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
        })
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
    document.querySelectorAll('[data-call-returned]').forEach(function (button) {
        button.addEventListener('click', function () {
            const id = button.getAttribute('data-call-returned');
            fetch('/api/v1/calls/' + encodeURIComponent(id) + '/status', {
                method: 'POST',
                credentials: 'same-origin',
                headers: csrfHeaders(),
                body: JSON.stringify({ status: 'returned', return_needed: false })
            }).then(function (res) {
                if (res.ok) window.location.reload();
            }).catch(function () {});
        });
    });
})();
