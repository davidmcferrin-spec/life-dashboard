(function () {
    const root = document.getElementById('audit-app');
    if (!root || !window.LD) return;
    const el = function (id) { return document.getElementById(id); };
    const esc = window.LD.esc;
    const error = el('audit-error');
    const SHORT = 25;
    let usage = null;
    let all = false;
    let turn = 0;

    function fail(err) { window.GlassShell.fail(error, err); }

    function number(value) { return Number(value || 0).toLocaleString(); }

    function many(count, word) { return number(count) + ' ' + word + (count === 1 ? '' : 's'); }

    function when(stamp) {
        const at = new Date(String(stamp).replace(' ', 'T') + 'Z');
        return Number.isNaN(at.getTime()) ? String(stamp) : at.toLocaleString([], { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' });
    }

    /** A client that sent no tool name is counted as "api:" and the part of the API it called. */
    function toolName(tool) {
        return tool.startsWith('api:') ? tool.slice(4) + ' (no tool name)' : tool;
    }

    function paintUsage() {
        const picked = el('usage-key').value;
        const key = usage.tokens.find(function (row) { return row.key === picked; });
        const rows = usage.tools.filter(function (row) { return !key || row.key === picked; });
        const total = key || usage.totals;
        el('usage-totals').textContent = total.calls === 0
            ? 'No calls in this period.'
            : many(total.calls, 'call') + ' to ' + many(total.tools, 'tool') + (key ? '' : ' from ' + many(total.tokens, 'key')) + '. ' + number(total.failed) + ' failed.';
        el('usage-rows').innerHTML = (all ? rows : rows.slice(0, SHORT)).map(function (row) {
            return '<tr><td>' + esc(toolName(row.tool)) + '</td><td>' + esc(row.token) + '</td><td class="num">' + number(row.calls)
                + '</td><td class="num">' + number(row.failed) + '</td><td>' + esc(when(row.last_used_at)) + '</td></tr>';
        }).join('');
        document.querySelector('.usage-table').hidden = rows.length === 0;
        el('usage-more').hidden = rows.length <= SHORT;
        el('usage-more').textContent = all ? 'Show fewer' : 'Show all ' + number(rows.length);
    }

    function paintKeys() {
        const select = el('usage-key');
        const picked = select.value;
        select.length = 1;
        usage.tokens.forEach(function (row) {
            select.add(new Option(row.name + (row.active ? '' : ' (revoked)') + ', ' + many(row.calls, 'call'), row.key));
        });
        select.value = usage.tokens.some(function (row) { return row.key === picked; }) ? picked : '';
    }

    function loadUsage() {
        const mine = ++turn;
        return window.LD.api.get('/audit/usage?days=' + el('usage-days').value).then(function (data) {
            if (mine !== turn) return;
            error.classList.add('hidden');
            usage = data;
            paintKeys();
            paintUsage();
        });
    }

    el('usage-days').addEventListener('change', function () { loadUsage().catch(fail); });
    el('usage-key').addEventListener('change', function () { if (usage) paintUsage(); });
    el('usage-more').addEventListener('click', function () { all = !all; paintUsage(); });

    window.LD.api.get('/audit').then(function (data) {
        const rows = (data.events || []).map(function (event) {
            const detail = event.detail || {};
            const sector = detail.sector ? ' · ' + detail.sector : '';
            const tool = event.tool || [event.action, String(event.resource || '').replace('/api/v1', '')].filter(Boolean).join(' ');
            return '<div class="platform-row"><span>' + esc(tool) + esc(sector) + '</span><span>' +
                esc(detail.token_name || event.actor || '') + ' · ' + esc(when(event.created_at || '')) + '</span></div>';
        }).join('');
        root.innerHTML = rows || '<p class="platform-meta">No acts yet.</p>';
    }).catch(fail);
    loadUsage().catch(fail);
})();
