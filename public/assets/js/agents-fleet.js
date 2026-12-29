(function () {
    const root = document.getElementById('agents-app');
    if (!root || !window.LD) return;
    const esc = window.LD.esc;
    const error = document.getElementById('agents-error');
    let runId = '';
    let timer = 0;
    let backendSynced = false;
    let fleetOpen = {};
    const POLL_MS = 4000;

    function fail(err) {
        if (window.GlassShell) {
            window.GlassShell.fail(error, err || { message: 'Agents did not load.' });
            return;
        }
        error.textContent = err && err.message ? err.message : 'Agents did not load.';
        error.classList.remove('hidden');
    }

    function lines(parts) {
        return parts.filter(Boolean).map(function (line) {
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

    function node(tag, text) {
        const el = document.createElement(tag);
        if (text != null) el.textContent = text;
        return el;
    }

    function load(patch) {
        if (document.hidden && patch) return Promise.resolve();
        return Promise.all([
            window.LD.api.get('/agents/status'),
            window.LD.api.get('/agents/activity'),
            window.LD.api.get('/agents/opencode/jobs'),
        ]).then(function (parts) {
            error.classList.add('hidden');
            renderStatus(parts[0]);
            renderActivity(parts[1]);
            patchJobs(parts[2]);
            fillRepos((parts[0].opencode && parts[0].opencode.repos) || []);
        }).catch(fail);
    }

    function startPoll() {
        if (timer) window.clearInterval(timer);
        timer = 0;
        if (document.hidden) return;
        timer = window.setInterval(function () {
            if (document.hidden) return;
            load(true);
        }, POLL_MS);
    }

    document.addEventListener('visibilitychange', function () {
        if (document.hidden) {
            if (timer) window.clearInterval(timer);
            timer = 0;
            return;
        }
        load(true);
        startPoll();
    });

    function renderStatus(data) {
        const open = data.opencode || {};
        fleetOpen = open;
        const server = open.server || {};
        const ollama = data.ollama || {};
        const hermes = data.hermes || {};
        const gateway = hermes.gateway || {};
        const sessions = (hermes.sessions || []).map(function (row) { return row.title || row.id; });
        const cap = data.concurrency || {};
        document.getElementById('agents-opencode').innerHTML = lines([
            open.installed ? '' : 'Not installed on this machine yet.',
            open.version ? 'Version ' + open.version : '',
            open.installed ? 'Model ' + (open.model || 'ollama/lifedash-coder') : '',
            providerLine(open.providers),
            open.installed ? server.detail || '' : '',
            'Running ' + (cap.running || 0) + ' of ' + (cap.limit || 1) + ' on this machine.',
        ]);
        const models = ollama.models || [];
        document.getElementById('agents-ollama').innerHTML = lines([
            ollama.detail || 'No Ollama detail.',
            models.length ? 'Models: ' + models.join(', ') : '',
        ]);
        paintCli('agents-claude', data.claude, 'Claude Code');
        paintCli('agents-grok', data.grok, 'Grok CLI');
        fillModels(open);
        paintModelHint(open);
        syncBackend(open);
        document.getElementById('agents-hermes').innerHTML = lines([
            gateway.detail || 'No gateway detail.',
            hermes.version ? 'Version ' + hermes.version : '',
            sessions.length ? 'Sessions: ' + sessions.join(', ') : '',
        ]);
        const access = data.access || {};
        document.getElementById('agents-access').textContent = access.detail || open.detail || '';
    }

    function renderActivity(data) {
        const totals = data.totals || {};
        document.getElementById('agents-totals').textContent =
            'All time: ' + (totals.runs || 0) + ' runs · ' + (totals.total_tokens || 0) + ' tokens · ' + money(totals.cost_usd);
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

    function providerLine(providers) {
        const names = (providers || []).map(function (row) { return row.provider; }).filter(Boolean);
        return names.length ? 'Providers: ' + names.join(', ') : '';
    }

    function paintCli(id, row, label) {
        const el = document.getElementById(id);
        if (!el) return;
        row = row || {};
        el.innerHTML = lines([
            row.installed ? '' : 'Not installed on this machine yet.',
            row.version ? 'Version ' + row.version : '',
            row.model ? 'Model ' + row.model : (row.installed ? 'Uses its own default model.' : ''),
        ]);
        if (label) el.dataset.label = label;
    }

    function paintModelHint(open) {
        const note = document.getElementById('agents-model-note');
        const kind = document.getElementById('agents-kind');
        if (!note || !kind) return;
        const slots = {
            code: open.model_code,
            review: open.model_review,
            preflight: open.model_preflight,
            quick: open.model_quick,
        };
        const picked = slots[kind.value] || open.model || '';
        note.textContent = picked
            ? 'Blank uses ' + picked + ' for this kind.'
            : 'Blank uses the default model for this kind.';
    }

    function fillModels(open) {
        const list = document.getElementById('agents-models');
        if (!list) return;
        const providers = open && open.providers ? open.providers : open;
        const ids = [];
        if (open && open.router_model && ids.indexOf(open.router_model) === -1) ids.push(open.router_model);
        (providers || []).forEach(function (row) {
            (row.models || []).forEach(function (model) {
                if (ids.indexOf(model) === -1) ids.push(model);
            });
        });
        const joined = ids.join('\n');
        if (list.dataset.models === joined) return;
        list.textContent = '';
        ids.forEach(function (model) {
            const option = node('option');
            option.value = model;
            list.appendChild(option);
        });
        list.dataset.models = joined;
    }

    function syncBackend(open) {
        if (backendSynced) return;
        const select = document.getElementById('agents-backend');
        if (!select) return;
        const backend = open && open.backend;
        if (backend !== 'opencode' && backend !== 'claude' && backend !== 'grok') return;
        select.value = backend;
        backendSynced = true;
    }

    function fillRepos(repos) {
        const select = document.getElementById('agents-repo');
        if (!select) return;
        const names = repos.map(function (repo) { return repo.name; }).join('\n');
        if (select.dataset.names === names) return;
        const current = select.value;
        select.textContent = '';
        repos.forEach(function (repo) {
            const option = node('option', repo.name);
            option.value = repo.name;
            select.appendChild(option);
        });
        if (current) select.value = current;
        select.dataset.names = names;
    }

    function bindApprove(form) {
        form.addEventListener('submit', function (event) {
            event.preventDefault();
            const box = form.querySelector('input[name="confirm"]');
            if (!box || !box.checked) {
                fail({ message: 'Approve the job before it can run.' });
                return;
            }
            window.LD.api.post('/agents/opencode/jobs/' + encodeURIComponent(form.dataset.approve) + '/approve', { confirm: true })
                .then(function () { return load(true); })
                .catch(fail);
        });
    }

    function bindReject(button) {
        button.addEventListener('click', function () {
            window.LD.api.post('/agents/opencode/jobs/' + encodeURIComponent(button.dataset.reject) + '/reject', {})
                .then(function () { return load(true); })
                .catch(fail);
        });
    }

    function bindDrain(form) {
        form.addEventListener('submit', function (event) {
            event.preventDefault();
            const box = form.querySelector('input[name="confirm"]');
            if (!box || !box.checked) {
                fail({ message: 'Approve the queued jobs before they can run.' });
                return;
            }
            window.LD.api.post('/agents/opencode/jobs/pump', { confirm: true })
                .then(function () { return load(true); })
                .catch(fail);
        });
    }

    function ensureDrain(list, queued) {
        let form = document.getElementById('agents-drain');
        if (!queued) {
            if (form) form.remove();
            return;
        }
        if (form) return;
        form = node('form');
        form.id = 'agents-drain';
        form.className = 'agents-approve';
        const label = node('label');
        const box = node('input');
        box.type = 'checkbox';
        box.name = 'confirm';
        label.appendChild(box);
        label.appendChild(document.createTextNode(' I approve running the queued jobs'));
        const button = node('button', 'Run queued jobs');
        button.className = 'btn';
        button.type = 'submit';
        form.appendChild(label);
        form.appendChild(button);
        list.insertBefore(form, list.firstChild);
        bindDrain(form);
    }

    function setText(article, name, text) {
        const el = article.querySelector('[data-field="' + name + '"]');
        if (el && el.textContent !== text) el.textContent = text;
    }

    function ensureBlock(article, className, text) {
        let block = article.querySelector('details.' + className);
        if (!text) {
            if (block) block.remove();
            return;
        }
        if (!block) {
            block = node('details');
            block.className = className;
            const labels = {
                'agents-diff-wrap': 'Diff',
                'agents-tests-wrap': 'Tests',
                'agents-output-wrap': 'Output',
            };
            const summary = node('summary', labels[className] || 'Details');
            const pre = node('pre', text);
            pre.className = 'platform-pre agents-diff';
            block.appendChild(summary);
            block.appendChild(pre);
            article.appendChild(block);
            return;
        }
        const open = block.open;
        const pre = block.querySelector('pre');
        if (pre && pre.textContent !== text) pre.textContent = text;
        block.open = open;
    }

    function ensureActions(article, job) {
        const pending = job.status === 'pending_approval';
        let form = article.querySelector('[data-approve]');
        let reject = article.querySelector('[data-reject]');
        if (!pending) {
            if (form) form.remove();
            if (reject) reject.remove();
            return;
        }
        if (!form) {
            form = node('form');
            form.className = 'agents-approve';
            form.dataset.approve = String(job.id);
            const label = node('label');
            const box = node('input');
            box.type = 'checkbox';
            box.name = 'confirm';
            label.appendChild(box);
            label.appendChild(document.createTextNode(' I approve this run'));
            const button = node('button', 'Run');
            button.className = 'btn';
            button.type = 'submit';
            form.appendChild(label);
            form.appendChild(button);
            article.appendChild(form);
            bindApprove(form);
        }
        if (!reject) {
            reject = node('button', 'Reject');
            reject.className = 'btn';
            reject.type = 'button';
            reject.dataset.reject = String(job.id);
            article.appendChild(reject);
            bindReject(reject);
        }
    }

    function jobArticle(job) {
        const article = node('article');
        article.className = 'agents-job';
        article.dataset.job = String(job.id);
        const title = node('p');
        const badge = node('span', backendLabel(job.backend));
        badge.className = 'agents-badge';
        badge.dataset.field = 'badge';
        title.appendChild(badge);
        title.appendChild(node('strong', job.title || job.kind));
        title.appendChild(document.createTextNode(' · ' + (job.kind || '')));
        const status = node('span', job.status || '');
        status.dataset.field = 'status';
        title.appendChild(document.createTextNode(' · '));
        title.appendChild(status);
        article.appendChild(title);
        const meta = node('p', jobMeta(job));
        meta.className = 'platform-meta';
        meta.dataset.field = 'meta';
        article.appendChild(meta);
        const err = node('p', job.error || '');
        err.className = 'platform-meta';
        err.dataset.field = 'error';
        if (!job.error) err.hidden = true;
        article.appendChild(err);
        article.appendChild(node('p', job.repo ? 'Repo ' + job.repo : ''));
        return article;
    }

    function backendLabel(backend) {
        if (backend === 'claude') return 'Claude Code';
        if (backend === 'grok') return 'Grok CLI';
        return 'OpenCode';
    }

    function jobMeta(job) {
        const model = job.model || '';
        const provider = job.provider || '';
        const named = model.indexOf('/') >= 0 ? model : [provider, model].filter(Boolean).join('/');
        return named +
            (job.duration_ms ? ' · ' + duration(job.duration_ms) : '') +
            (job.total_tokens != null ? ' · ' + String(job.total_tokens) + ' tokens' : '') +
            (job.cost_usd ? ' · ' + money(job.cost_usd) : '');
    }

    function patchJobs(data) {
        const list = document.getElementById('agents-job-list');
        const jobs = data.jobs || [];
        const empty = list.querySelector('[data-empty]');
        if (!jobs.length) {
            list.textContent = '';
            const note = node('p', 'No jobs yet.');
            note.className = 'platform-meta';
            note.dataset.empty = '1';
            list.appendChild(note);
            return;
        }
        if (empty) empty.remove();
        ensureDrain(list, jobs.some(function (job) { return job.status === 'queued'; }));
        const seen = {};
        jobs.forEach(function (job) {
            const id = String(job.id);
            seen[id] = true;
            let article = list.querySelector('[data-job="' + id + '"]');
            if (!article) {
                article = jobArticle(job);
                list.appendChild(article);
            }
            setText(article, 'status', job.status || '');
            setText(article, 'badge', backendLabel(job.backend));
            setText(article, 'meta', jobMeta(job));
            const err = article.querySelector('[data-field="error"]');
            if (err) {
                err.textContent = job.error || '';
                err.hidden = !job.error;
            }
            ensureBlock(article, 'agents-diff-wrap', job.diff || '');
            ensureBlock(article, 'agents-output-wrap', job.output || '');
            ensureBlock(article, 'agents-tests-wrap', job.tests || '');
            ensureActions(article, job);
        });
        list.querySelectorAll('[data-job]').forEach(function (article) {
            if (!seen[article.dataset.job]) article.remove();
        });
    }

    const kindSelect = document.getElementById('agents-kind');
    if (kindSelect && typeof kindSelect.addEventListener === 'function') {
        kindSelect.addEventListener('change', function () {
            paintModelHint(fleetOpen);
        });
    }
    document.getElementById('agents-queue').addEventListener('submit', function (event) {
        event.preventDefault();
        const form = new FormData(event.target);
        const body = {
            kind: form.get('kind'),
            title: form.get('title'),
            repo: form.get('repo'),
            prompt: form.get('prompt'),
            backend: form.get('backend') || 'opencode',
        };
        const model = form.get('model');
        if (model) body.model = model;
        window.LD.api.post('/agents/opencode/jobs', body).then(function () {
            event.target.reset();
            if (window.GlassShell) window.GlassShell.closeModal('agents-job-modal');
            return load(true);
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
            return load(true);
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
            return load(true);
        }).catch(fail);
    });
    load(false);
    startPoll();
})();
