(function () {
    const root = document.getElementById('handoffs-app');
    if (!root || !window.LD) return;
    const esc = window.LD.esc;
    const api = window.LD.api;
    const error = document.getElementById('handoff-error');
    const board = document.getElementById('handoff-board');
    const detail = document.getElementById('handoff-detail');
    const agentSelect = document.getElementById('handoff-agent');
    const tagInput = document.getElementById('handoff-tag');
    const STATUSES = [
        ['open', 'Open'],
        ['claimed', 'Claimed'],
        ['in_progress', 'In progress'],
        ['blocked', 'Blocked'],
        ['done', 'Done'],
        ['cancelled', 'Cancelled'],
    ];
    let rows = [];
    let selected = 0;

    function showError(err) {
        window.GlassShell.fail(error, err);
    }

    function clearError() {
        error.textContent = '';
        error.classList.add('hidden');
        document.querySelectorAll('#handoffs-app .g-form-error').forEach(function (line) { line.hidden = true; });
    }

    function agentMatch(row, agent) {
        if (!agent) return true;
        if (agent === '__anyone__') return !row.to_agent;
        const name = agent.toLowerCase();
        return [row.to_agent, row.from_agent, row.claimed_by].some(function (value) {
            return String(value || '').toLowerCase() === name;
        });
    }

    function knownAgents() {
        const names = {};
        rows.forEach(function (row) {
            [row.to_agent, row.from_agent, row.claimed_by].forEach(function (value) {
                if (value) names[value] = value;
            });
        });
        return Object.keys(names).sort(function (a, b) {
            return a.localeCompare(b);
        });
    }

    function fillAgents() {
        const current = agentSelect.value;
        const names = knownAgents();
        agentSelect.innerHTML = '<option value="">Every agent</option><option value="__anyone__">Anyone</option>'
            + names.map(function (name) {
                return '<option value="' + esc(name) + '">' + esc(name) + '</option>';
            }).join('');
        if ([...agentSelect.options].some(function (option) { return option.value === current; })) {
            agentSelect.value = current;
        }
        const list = document.getElementById('handoff-agents');
        list.innerHTML = names.map(function (name) {
            return '<option value="' + esc(name) + '"></option>';
        }).join('');
    }

    function when(stamp) {
        const at = new Date(String(stamp).replace(' ', 'T').replace(/([^Zz])$/, function (last) { return /[+-]\d\d:?\d\d$/.test(stamp) ? last : last + 'Z'; }));
        return Number.isNaN(at.getTime()) ? String(stamp) : at.toLocaleString([], { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' });
    }

    function word(value) {
        const text = String(value || '').replace(/_/g, ' ');
        return text.charAt(0).toUpperCase() + text.slice(1);
    }

    function card(row) {
        const chips = (row.overdue ? '<span class="g-chip bad">Overdue</span>' : '') + (row.priority === 'high' ? '<span class="g-chip warn">High</span>' : '');
        return '<button type="button" class="board-card handoff-card" data-id="' + esc(row.id) + '"><b>' + esc(row.title) + '</b>'
            + '<small>' + esc(['For ' + (row.to_agent || 'anyone'), row.due_at ? 'due ' + when(row.due_at) : ''].filter(Boolean).join(', ')) + '</small>'
            + ((row.tags || []).length ? '<small>' + row.tags.map(esc).join(', ') + '</small>' : '') + chips + '</button>';
    }

    function paint() {
        fillAgents();
        const agent = agentSelect.value;
        const filtered = rows.filter(function (row) { return agentMatch(row, agent); });
        const columns = root.dataset.finished === '1' ? STATUSES : STATUSES.filter(function (pair) { return pair[0] !== 'done' && pair[0] !== 'cancelled'; });
        board.innerHTML = columns.map(function (pair) {
            const cards = filtered.filter(function (row) { return row.status === pair[0]; });
            return '<section class="board-column"><h2>' + esc(pair[1]) + ' <span>' + cards.length + '</span></h2>'
                + (cards.map(card).join('') || '<p class="board-empty">None</p>') + '</section>';
        }).join('');
    }

    function threadItem(event) {
        const status = event.status ? ', ' + word(event.status).toLowerCase() : '';
        const body = event.body ? '<p class="handoff-body">' + esc(event.body) + '</p>' : '';
        return '<li><p class="platform-meta">' + esc(event.sender) + ', ' + esc(word(event.kind).toLowerCase()) + esc(status) + ', ' + esc(when(event.created_at)) + '</p>' + body + '</li>';
    }

    function paintDetail(payload) {
        const row = payload.handoff;
        const events = payload.events || [];
        const pages = (row.linked_page_ids || []).map(function (id) {
            return '<a href="/brain?page=' + esc(id) + '">Page ' + esc(id) + '</a>';
        }).join(' ');
        const urls = (row.linked_urls || []).map(function (url) {
            return '<a href="' + esc(url) + '" rel="noopener">' + esc(url) + '</a>';
        }).join('<br>');
        const options = STATUSES.map(function (pair) {
            return '<option value="' + pair[0] + '"' + (pair[0] === row.status ? ' selected' : '') + '>' + esc(pair[1]) + '</option>';
        }).join('');
        document.getElementById('handoff-detail-modal-title').textContent = row.title;
        detail.innerHTML = '<p class="g-cap">' + esc([word(row.status), 'from ' + row.from_agent + ' to ' + (row.to_agent || 'anyone'), row.claimed_by ? 'claimed by ' + row.claimed_by : '', row.due_at ? 'due ' + when(row.due_at) : ''].filter(Boolean).join(', ')) + (row.overdue ? ' <span class="g-chip bad">Overdue</span>' : '') + '</p>'
            + (row.body ? '<p class="handoff-body">' + esc(row.body) + '</p>' : '')
            + (pages ? '<p>' + pages + '</p>' : '')
            + (urls ? '<p>' + urls + '</p>' : '')
            + '<ol class="handoff-thread">' + events.map(threadItem).join('') + '</ol>'
            + '<form class="g-inline-form" id="handoff-comment"><textarea class="input" name="body" aria-label="Comment" placeholder="Add a comment" rows="2" required maxlength="4000"></textarea><button class="btn" type="submit">Comment</button></form>'
            + '<form class="g-inline-form" id="handoff-reassign"><input class="input" name="to_agent" aria-label="Reassign to" placeholder="Anyone" maxlength="60" value="' + esc(row.to_agent || '') + '"><button class="btn" type="submit">Reassign</button></form>'
            + '<form class="g-inline-form" id="handoff-status"><select class="input" name="status" aria-label="Status">' + options + '</select><input class="input" name="note" placeholder="Note" maxlength="4000"><button class="btn" type="submit">Update status</button></form>'
            + '<div class="g-form-actions"><button class="btn-primary" type="button" id="handoff-close-done">Mark done</button><button class="btn" type="button" id="handoff-close-cancel">Cancel handoff</button></div>';
        document.getElementById('handoff-comment').addEventListener('submit', function (event) {
            event.preventDefault();
            act(api.post('/handoffs/' + row.id + '/comment', { body: event.target.body.value }));
        });
        document.getElementById('handoff-reassign').addEventListener('submit', function (event) {
            event.preventDefault();
            const name = event.target.to_agent.value.trim();
            act(api.post('/handoffs/' + row.id + '/reassign', { to_agent: name || null }));
        });
        document.getElementById('handoff-status').addEventListener('submit', function (event) {
            event.preventDefault();
            act(api.post('/handoffs/' + row.id + '/status', {
                status: event.target.status.value,
                note: event.target.note.value,
            }));
        });
        document.getElementById('handoff-close-done').addEventListener('click', function () {
            act(api.post('/handoffs/' + row.id + '/close', { status: 'done' }));
        });
        document.getElementById('handoff-close-cancel').addEventListener('click', function () {
            act(api.post('/handoffs/' + row.id + '/close', { status: 'cancelled' }));
        });
    }

    function act(promise) {
        clearError();
        promise.then(function () {
            return load();
        }).catch(showError);
    }

    async function openCard(id) {
        selected = id;
        const payload = await api.get('/handoffs/' + id);
        paintDetail(payload);
        window.GlassShell.openModal('handoff-detail-modal');
    }

    async function load() {
        clearError();
        const tag = tagInput.value.trim();
        const query = tag ? '?tag=' + encodeURIComponent(tag) : '';
        const data = await api.get('/handoffs' + query);
        rows = data.handoffs || [];
        paint();
        const shown = !document.getElementById('handoff-detail-modal').classList.contains('hidden');
        if (selected && shown && rows.some(function (row) { return row.id === selected; })) {
            await openCard(selected);
        } else if (selected) {
            selected = 0;
            window.GlassShell.closeModal('handoff-detail-modal');
            detail.innerHTML = '';
        }
    }

    board.addEventListener('click', function (event) {
        const cardButton = event.target.closest('.handoff-card');
        if (!cardButton) return;
        openCard(Number(cardButton.dataset.id)).catch(showError);
    });
    agentSelect.addEventListener('change', paint);
    document.getElementById('handoff-filters').addEventListener('submit', function (event) {
        event.preventDefault();
        load().catch(showError);
    });
    tagInput.addEventListener('input', window.LD.debounce(function () { load().catch(showError); }, 300));
    document.addEventListener('lifedash:tool-settings', function () { window.location.reload(); });
    document.getElementById('handoff-create').addEventListener('submit', function (event) {
        event.preventDefault();
        const form = event.target;
        const body = {
            title: form.title.value,
            body: form.body.value,
            to_agent: form.to_agent.value.trim() || null,
            priority: form.priority.value,
            tags: form.tags.value,
            linked_page_ids: form.pages.value,
            linked_urls: form.urls.value.split(/\s+/).filter(Boolean),
        };
        if (form.due_at.value) body.due_at = form.due_at.value;
        clearError();
        api.post('/handoffs', body).then(function () {
            form.reset();
            window.GlassShell.closeModal('handoff-modal');
            return load();
        }).catch(showError);
    });

    load().catch(showError);
})();
