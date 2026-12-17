(function () {
    const root = document.getElementById('agents-app');
    if (!root || !window.LD) return;
    const esc = window.LD.esc;
    const error = document.getElementById('agents-error');
    let runId = '';

    function fail(err) {
        error.textContent = err && err.message ? err.message : 'Agents did not load.';
        error.classList.remove('hidden');
    }

    function lines(parts) {
        return parts.map(function (line) {
            return '<p>' + esc(line) + '</p>';
        }).join('');
    }

    function money(value) {
        if (value === null || value === undefined || value === '') return '—';
        return '$' + value;
    }

    function duration(ms) {
        const n = Number(ms) || 0;
        if (n < 1000) return n + ' ms';
        return (n / 1000).toFixed(1) + ' s';
    }

    function load() {
        return Promise.all([
            window.LD.api.get('/agents/status'),
            window.LD.api.get('/agents/activity'),
            window.LD.api.get('/agents/opencode/jobs'),
        ]).then(function (parts) {
            error.classList.add('hidden');
            renderStatus(parts[0]);
            renderActivity(parts[1]);
            renderJobs(parts[2]);
        }).catch(fail);
    }

    function renderStatus(data) {
        const open = data.opencode || {};
        const server = open.server || {};
        const ollama = data.ollama || {};
        const hermes = data.hermes || {};
        const gateway = hermes.gateway || {};
        const sessions = (hermes.sessions || []).map(function (row) { return row.title || row.id; });
        const cap = data.concurrency || {};
        document.getElementById('agents-opencode').innerHTML = lines([
            open.installed ? 'Installed' : 'Not installed on this machine yet.',
            open.version ? 'Version ' + open.version : 'Version not reported.',
            'Model ' + (open.model || 'ollama/lifedash-coder'),
            server.url ? 'Web UI ' + server.url : 'Web UI is local only.',
            server.detail || open.detail || '',
            'Running ' + (cap.running || 0) + ' of ' + (cap.limit || 1) + '.',
        ]);
        const models = ollama.models || [];
        document.getElementById('agents-ollama').innerHTML = lines([
            ollama.detail || 'No Ollama detail.',
            models.length ? 'Models: ' + models.join(', ') : 'No models reported.',
        ]);
        document.getElementById('agents-hermes').innerHTML = lines([
            gateway.detail || 'No gateway detail.',
            hermes.version ? 'Version ' + hermes.version : 'Version not reported.',
            sessions.length ? 'Sessions: ' + sessions.join(', ') : 'No sessions yet.',
        ]);
        const access = data.access || {};
        document.getElementById('agents-access').textContent = access.detail || open.detail || '';
    }

    function renderActivity(data) {
        const totals = data.totals || {};
        document.getElementById('agents-totals').textContent =
            (totals.runs || 0) + ' runs · ' + (totals.total_tokens || 0) + ' tokens · ' + money(totals.cost_usd);
        const body = document.getElementById('agents-runs');
        const runs = data.runs || [];
        if (!runs.length) {
            body.innerHTML = '<tr><td colspan="7">No runs yet.</td></tr>';
            return;
        }
        body.innerHTML = runs.map(function (row) {
            const model = [row.provider, row.model].filter(Boolean).join(' / ');
            return '<tr><td>' + esc(row.created_at || '') + '</td><td>' + esc(row.source || '') +
                '</td><td>' + esc(String(row.steps || 0)) + '</td><td>' + esc(duration(row.duration_ms)) +
                '</td><td>' + esc(model || '—') + '</td><td>' + esc(row.total_tokens == null ? '—' : String(row.total_tokens)) +
                '</td><td>' + esc(money(row.cost_usd)) + '</td></tr>';
        }).join('');
    }

    function renderJobs(data) {
        const list = document.getElementById('agents-job-list');
        const jobs = data.jobs || [];
        if (!jobs.length) {
            list.innerHTML = '<p class="platform-meta">No jobs yet.</p>';
            return;
        }
        const queued = jobs.some(function (job) { return job.status === 'queued'; });
        const drain = queued
            ? '<form class="agents-approve" id="agents-drain">' +
                '<label><input type="checkbox" name="confirm"> I approve running the queued jobs</label>' +
                '<button class="btn" type="submit">Run queued jobs</button></form>'
            : '';
        list.innerHTML = drain + jobs.map(function (job) {
            const pending = job.status === 'pending_approval';
            const approve = pending
                ? '<form class="agents-approve" data-approve="' + esc(String(job.id)) + '">' +
                    '<label><input type="checkbox" name="confirm"> I approve this OpenCode run</label>' +
                    '<button class="btn" type="submit">Run</button>' +
                    '</form>' +
                    '<button class="btn" type="button" data-reject="' + esc(String(job.id)) + '">Reject</button>'
                : '';
            const diff = job.diff ? '<pre class="platform-pre agents-diff">' + esc(job.diff) + '</pre>' : '';
            const tests = job.tests ? '<pre class="platform-pre agents-diff">' + esc(job.tests) + '</pre>' : '';
            return '<article class="agents-job"><p><strong>' + esc(job.title || job.kind) + '</strong> · ' +
                esc(job.kind) + ' · ' + esc(job.status) + '</p>' +
                '<p class="platform-meta">' + esc(job.model || '') +
                (job.duration_ms ? ' · ' + esc(duration(job.duration_ms)) : '') +
                (job.total_tokens != null ? ' · ' + esc(String(job.total_tokens)) + ' tokens' : '') +
                (job.cost_usd ? ' · ' + esc(money(job.cost_usd)) : '') + '</p>' +
                (job.error ? '<p class="platform-meta">' + esc(job.error) + '</p>' : '') +
                diff + tests + approve + '</article>';
        }).join('');
        const drainForm = document.getElementById('agents-drain');
        if (drainForm) {
            drainForm.addEventListener('submit', function (event) {
                event.preventDefault();
                if (!drainForm.confirm.checked) {
                    fail({ message: 'Approve the queued jobs before they can run.' });
                    return;
                }
                window.LD.api.post('/agents/opencode/jobs/pump', { confirm: true })
                    .then(function () { return load(); })
                    .catch(fail);
            });
        }
        list.querySelectorAll('[data-approve]').forEach(function (form) {
            form.addEventListener('submit', function (event) {
                event.preventDefault();
                if (!form.confirm.checked) {
                    fail({ message: 'Approve the job before it can run.' });
                    return;
                }
                window.LD.api.post('/agents/opencode/jobs/' + encodeURIComponent(form.dataset.approve) + '/approve', { confirm: true })
                    .then(function () { return load(); })
                    .catch(fail);
            });
        });
        list.querySelectorAll('[data-reject]').forEach(function (button) {
            button.addEventListener('click', function () {
                window.LD.api.post('/agents/opencode/jobs/' + encodeURIComponent(button.dataset.reject) + '/reject', {})
                    .then(function () { return load(); })
                    .catch(fail);
            });
        });
    }

    document.getElementById('agents-queue').addEventListener('submit', function (event) {
        event.preventDefault();
        const form = new FormData(event.target);
        window.LD.api.post('/agents/opencode/jobs', {
            kind: form.get('kind'),
            title: form.get('title'),
            prompt: form.get('prompt'),
        }).then(function () {
            event.target.reset();
            return load();
        }).catch(fail);
    });

    document.getElementById('agents-send').addEventListener('submit', function (event) {
        event.preventDefault();
        const message = new FormData(event.target).get('message');
        window.LD.api.post('/agents/hermes/runs', { message: message }).then(function (data) {
            runId = data.run_id || '';
            document.getElementById('agents-output').textContent = 'Started ' + runId;
            event.target.reset();
        }).catch(fail);
    });
    document.getElementById('agents-poll').addEventListener('click', function () {
        if (!runId) { fail({ message: 'Send a message first.' }); return; }
        window.LD.api.get('/agents/hermes/runs/' + encodeURIComponent(runId)).then(function (data) {
            document.getElementById('agents-output').textContent = (data.status || '') + (data.output ? '\n' + data.output : '');
            return load();
        }).catch(fail);
    });
    document.getElementById('agents-stop').addEventListener('click', function () {
        if (!runId) { fail({ message: 'Send a message first.' }); return; }
        window.LD.api.post('/agents/hermes/runs/' + encodeURIComponent(runId) + '/stop', {}).then(function (data) {
            document.getElementById('agents-output').textContent = data.detail || (data.supported ? 'Stopped.' : 'Stop is not supported.');
        }).catch(fail);
    });
    document.getElementById('agents-ask').addEventListener('submit', function (event) {
        event.preventDefault();
        const prompt = new FormData(event.target).get('prompt');
        window.LD.api.post('/agents/openclaw/ask', { prompt: prompt }).then(function (data) {
            document.getElementById('agents-output').textContent = data.output || data.detail || '';
            return load();
        }).catch(fail);
    });
    load();
})();
