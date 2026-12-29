(function () {
    const root = document.getElementById('graph-app');
    if (!root || !window.LD) return;
    const esc = window.LD.esc;
    const error = document.getElementById('graph-error');
    const results = document.getElementById('graph-results');
    const neighbors = document.getElementById('graph-neighbors');

    function fail(err) {
        window.GlassShell.fail(error, err);
    }

    const linkForm = document.getElementById('graph-link');
    const names = { page: 'Notes', bill: 'Bills', envelope: 'Envelopes', digest: 'Release notes', health: 'Health days', brief: 'Briefs' };

    function label(node) {
        const day = /^Health (\d{4}-\d\d-\d\d)$/.exec(node.label || '');
        return day ? window.LD.fmt.monthDay(day[1]) : node.label;
    }

    function paint(data, all) {
        const nodes = (data && data.nodes) || [];
        const omitted = (data && data.omitted) || [];
        const groups = {};
        nodes.forEach(function (node) { (groups[node.kind] = groups[node.kind] || []).push(node); });
        results.innerHTML = Object.keys(groups).sort().map(function (kind) {
            return '<h3 class="g-sub">' + esc(names[kind] || kind) + '</h3><div class="g-tags">' + groups[kind].map(function (node) {
                return '<button type="button" class="g-btn" data-kind="' + esc(node.kind) + '" data-ref="' + esc(node.ref_id) + '">' + esc(label(node)) + '</button>';
            }).join('') + '</div>';
        }).join('') + (nodes.length ? '' : '<p class="g-empty">Nothing matches that.</p>')
            + (omitted.length ? '<p class="g-cap">This key cannot see: ' + esc(omitted.join(', ')) + '</p>' : '');
        if (all) {
            const options = '<option value="">Choose…</option>' + Object.keys(groups).sort().map(function (kind) {
                return '<optgroup label="' + esc(names[kind] || kind) + '">' + groups[kind].map(function (node) {
                    return '<option value="' + esc(node.kind + ':' + node.ref_id) + '">' + esc(label(node)) + '</option>';
                }).join('') + '</optgroup>';
            }).join('');
            linkForm.elements.from.innerHTML = options;
            linkForm.elements.to.innerHTML = options;
        }
    }

    function search(q) {
        const path = q ? '/graph?q=' + encodeURIComponent(q) : '/graph';
        return window.LD.api.get(path).then(function (data) {
            error.classList.add('hidden');
            paint(data, !q);
        }).catch(fail);
    }

    document.getElementById('graph-search').addEventListener('submit', function (event) {
        event.preventDefault();
        search(new FormData(event.target).get('q') || '');
    });
    results.addEventListener('click', function (event) {
        const button = event.target.closest('button[data-kind]');
        if (!button) return;
        window.LD.api.get('/graph/neighbors?kind=' + encodeURIComponent(button.dataset.kind) + '&ref=' + encodeURIComponent(button.dataset.ref))
            .then(function (data) {
                results.querySelectorAll('[aria-pressed]').forEach(function (node) { node.removeAttribute('aria-pressed'); });
                button.setAttribute('aria-pressed', 'true');
                const edges = (data.edges || []).map(function (edge) {
                    return '<div class="g-row"><div><b>' + esc(edge.from_label) + '</b><small>to ' + esc(edge.to_label) + '</small></div><span class="g-chip">' + esc(String(edge.kind).replace(/_/g, ' ')) + '</span></div>';
                }).join('');
                neighbors.innerHTML = '<p class="g-trip-name">' + esc(data.node.label) + '</p>' + (edges ? '<div class="g-home-list">' + edges + '</div>' : '<p class="g-empty">Nothing is linked to this yet.</p>');
            }).catch(fail);
    });
    document.getElementById('graph-link').addEventListener('submit', function (event) {
        event.preventDefault();
        const from = linkForm.elements.from.value.split(':');
        const to = linkForm.elements.to.value.split(':');
        window.LD.api.post('/graph/edges', { from_kind: from[0], from_ref: Number(from[1]), to_kind: to[0], to_ref: Number(to[1]) }).then(function () {
            linkForm.reset();
            window.GlassShell.closeModal('graph-modal');
            window.GlassShell.banner('Linked.', 'ok');
            return search('');
        }).catch(fail);
    });
    search('');
})();
