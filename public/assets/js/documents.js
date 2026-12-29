/**
 * documents.js — the Documents page: what expires next, and the form to log a paper.
 */
'use strict';

const DocumentView = (function () {
    const GROUPS = [['expired', 'Expired'], ['soon', 'Expires soon'], ['ok', 'Good for now'], ['none', 'No expiry date']];
    const CHIPS = { expired: 'bad', soon: 'warn', ok: 'ok', none: 'neutral' };

    /** Only the groups that have something, in the order they matter. */
    function groups(documents) {
        return GROUPS.map(([state, title]) => [state, title, documents.filter((one) => one.state === state)]).filter((group) => group[2].length);
    }

    function date(day) {
        return new Date(day + 'T12:00:00Z').toLocaleDateString('en-US', { timeZone: 'UTC', month: 'short', day: 'numeric', year: 'numeric' });
    }

    function detail(one) {
        return [one.kind_label, one.owner, one.place && 'Kept in ' + one.place].filter(Boolean).join(' · ');
    }

    function count(data) {
        const all = data.documents.length;
        if (all === 0) return 'Nothing logged yet.';
        const parts = [all + (all === 1 ? ' document' : ' documents')];
        if (data.expired) parts.push(data.expired + ' expired');
        if (data.soon) parts.push(data.soon + (data.soon === 1 ? ' expires soon' : ' expire soon'));
        return parts.join(', ');
    }

    return { groups, date, detail, count, CHIPS };
})();

(function () {
    if (typeof document === 'undefined' || !document.getElementById('documents-app')) return;
    const $ = (id) => document.getElementById(id);
    const api = window.LD.api;
    const errorLine = $('doc-error');
    const form = $('doc-form');
    const field = form.elements;
    let kinds = null;
    let editing = null;
    let turn = 0;

    function el(tag, className, text) {
        const node = document.createElement(tag);
        if (className) node.className = className;
        if (text !== undefined) node.textContent = text;
        return node;
    }

    function row(one) {
        const node = el('div', 'g-row');
        const about = el('div');
        about.append(el('b', '', one.name), el('small', '', DocumentView.detail(one)));
        if (one.notes) about.append(el('small', 'doc-notes', one.notes));
        const end = el('div', 'end alert-end');
        if (one.expires_on) {
            const chip = el('span', 'g-chip ' + DocumentView.CHIPS[one.state], one.when.charAt(0).toUpperCase() + one.when.slice(1));
            chip.title = DocumentView.date(one.expires_on);
            end.append(el('small', 'doc-date', DocumentView.date(one.expires_on)), chip);
        }
        if (one.link) {
            const link = el('a', 'btn', 'Open');
            link.href = one.link;
            link.setAttribute('aria-label', 'Open ' + one.name);
            if (!one.link.startsWith('/')) { link.target = '_blank'; link.rel = 'noopener noreferrer'; }
            end.append(link);
        }
        const edit = el('button', 'btn', 'Edit');
        edit.type = 'button';
        edit.setAttribute('aria-label', 'Edit ' + one.name);
        edit.addEventListener('click', function () { open(one); });
        end.append(edit);
        node.append(about, end);
        return node;
    }

    function draw(data) {
        if (kinds === null) {
            kinds = data.kinds;
            Object.keys(kinds).forEach(function (key) {
                field.kind.append(new Option(kinds[key], key));
                $('doc-kind').append(new Option(kinds[key], key));
            });
        }
        $('doc-count').textContent = DocumentView.count(data);
        const groups = DocumentView.groups(data.documents).map(function ([state, title, rows]) {
            const panel = el('section', 'g-panel doc-' + state);
            const head = el('header', 'g-panel-head');
            head.append(el('h2', 'g-panel-title', title));
            const list = el('div', 'g-home-list');
            list.append.apply(list, rows.map(row));
            panel.append(head, list);
            return panel;
        });
        if (groups.length === 0) {
            const panel = el('section', 'g-panel');
            panel.append(el('p', 'g-empty', $('doc-kind').value ? 'Nothing of this kind.' : 'Log a passport, an insurance policy, or a warranty, and you are told before it runs out.'));
            groups.push(panel);
        }
        $('doc-groups').replaceChildren.apply($('doc-groups'), groups);
    }

    function read() {
        const mine = ++turn;
        return api.get('/documents?kind=' + encodeURIComponent($('doc-kind').value)).then(function (data) {
            if (mine !== turn) return;
            errorLine.classList.add('hidden');
            draw(data);
        }).catch(function (err) { if (mine === turn) GlassShell.fail(errorLine, err); });
    }

    function open(one) {
        editing = one;
        form.reset();
        $('doc-modal-title').textContent = one ? 'Edit document' : 'Add document';
        $('doc-delete').hidden = !one;
        field.remind_days.querySelectorAll('[data-extra]').forEach((option) => option.remove());
        const days = String(one ? one.remind_days : 30);
        if (!Array.from(field.remind_days.options).some((option) => option.value === days)) {
            const extra = new Option(days + ' days before', days);
            extra.dataset.extra = '';
            field.remind_days.append(extra);
        }
        field.remind_days.value = days;
        field.kind.value = one ? one.kind : $('doc-kind').value || 'id';
        ['name', 'owner', 'issued_on', 'expires_on', 'place', 'link', 'notes'].forEach(function (key) { field[key].value = one && one[key] ? one[key] : ''; });
        GlassShell.openModal('doc-modal');
    }

    form.addEventListener('submit', function (event) {
        event.preventDefault();
        const button = form.querySelector('[type="submit"]');
        const body = { remind_days: Number(field.remind_days.value) };
        ['name', 'kind', 'owner', 'issued_on', 'expires_on', 'place', 'link', 'notes'].forEach(function (key) { body[key] = field[key].value; });
        button.disabled = true;
        api.post(editing ? '/documents/' + editing.id : '/documents', body).then(function () {
            GlassShell.closeModal('doc-modal');
            return read();
        }).catch(function (err) { GlassShell.fail(errorLine, err); }).finally(function () { button.disabled = false; });
    });
    $('doc-delete').addEventListener('click', async function () {
        const one = editing;
        if (!one || !await window.AppModal.confirm({ title: 'Delete ' + one.name + '?', message: 'It leaves this log. The paper and its file are not touched.', confirmLabel: 'Delete', danger: true })) return;
        api.post('/documents/' + one.id + '/delete', { confirm: true }).then(function () {
            GlassShell.closeModal('doc-modal');
            return read();
        }).catch(function (err) { GlassShell.fail(errorLine, err); });
    });
    $('doc-new').addEventListener('click', function () { open(null); });
    $('doc-kind').addEventListener('change', read);
    read();
    document.addEventListener('visibilitychange', function () { if (!document.hidden) read(); });
})();

if (typeof module !== 'undefined') module.exports = DocumentView;
