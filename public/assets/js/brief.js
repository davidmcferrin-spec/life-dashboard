(function () {
    const root = document.getElementById('brief-app');
    if (!root || !window.LD) return;
    const esc = window.LD.esc;
    const error = document.getElementById('brief-error');
    const out = document.getElementById('brief-output');
    const history = document.getElementById('brief-history');

    function fail(err) {
        window.GlassShell.fail(error, err);
    }

    function when(stamp) {
        const at = new Date(String(stamp).replace(' ', 'T') + (/[zZ]|[+-]\d\d:?\d\d$/.test(stamp) ? '' : 'Z'));
        return Number.isNaN(at.getTime()) ? String(stamp) : at.toLocaleString([], { weekday: 'long', month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' });
    }

    function paint(data) {
        const rows = (data && data.briefs) || [];
        history.innerHTML = rows.length ? rows.map(function (row) {
            return '<article class="platform-card"><p class="platform-meta">' + esc(when(row.composed_at)) + '</p><p class="platform-pre">' + esc(row.body) + '</p></article>';
        }).join('') : '<div class="platform-card"><p class="g-empty">No briefs yet. Ask for one now, or set a time each morning.</p></div>';
    }

    function load() {
        return window.LD.api.get('/brief/history').then(function (data) {
            error.classList.add('hidden');
            paint(data);
        }).catch(fail);
    }

    document.getElementById('brief-now').addEventListener('click', function (event) {
        const button = event.currentTarget;
        button.disabled = true;
        window.LD.api.post('/brief', {}).then(function (data) {
            out.textContent = data.brief && data.brief.body ? data.brief.body : '';
            out.hidden = out.textContent === '';
            return load().then(function () { out.hidden = true; });
        }).catch(fail).finally(function () { button.disabled = false; });
    });
    document.getElementById('brief-schedule').addEventListener('submit', function (event) {
        event.preventDefault();
        const data = new FormData(event.target);
        window.LD.api.post('/brief/schedule', {
            enabled: data.get('enabled') === '1',
            local_time: data.get('local_time'),
        }).then(function () {
            error.classList.add('hidden');
            window.GlassShell.closeModal('brief-modal');
            window.GlassShell.banner('Schedule saved.', 'ok');
        }).catch(fail);
    });
    window.LD.api.get('/brief/schedule').then(function (data) {
        const form = document.getElementById('brief-schedule');
        form.local_time.value = data.local_time || '07:00';
        form.enabled.checked = !!data.enabled;
    }).catch(function () {});
    load();
})();
