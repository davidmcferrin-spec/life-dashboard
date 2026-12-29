(function () {
    'use strict';
    if (!document.body.classList.contains('glass-shell')) return;

    const ask = document.getElementById('glass-ask');
    const panel = document.getElementById('glass-ask-panel');
    const search = document.getElementById('app-search');
    const drawer = document.getElementById('health-settings');
    const settingsClose = document.getElementById('health-settings-close');

    function openAsk() {
        if (!panel) return;
        panel.hidden = false;
        if (search) search.focus();
    }

    if (ask) ask.addEventListener('click', openAsk);
    document.addEventListener('keydown', function (event) {
        if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 'k') {
            event.preventDefault();
            openAsk();
        }
        if (event.key === 'Escape') {
            if (panel) panel.hidden = true;
            if (drawer) drawer.hidden = true;
        }
    });
    document.querySelectorAll('.g-settings-open').forEach(function (button) {
        button.addEventListener('click', function () {
            if (drawer) drawer.hidden = !drawer.hidden;
        });
    });
    if (settingsClose && drawer) {
        settingsClose.addEventListener('click', function () {
            drawer.hidden = true;
        });
    }
    document.querySelectorAll('[data-glass-settings]').forEach(function (button) {
        button.addEventListener('click', function () {
            if (drawer) drawer.hidden = false;
        });
    });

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
})();
