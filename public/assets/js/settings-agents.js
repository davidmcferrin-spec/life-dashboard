'use strict';

const AgentScopes = (function () {
    const CORE = ['metrics', 'widgets', 'life', 'pages', 'money', 'invest', 'search'];

    function listOf(scopes) {
        return Array.isArray(scopes) ? scopes : [];
    }

    function hasCore(scopes, verb, core) {
        const areas = core && core.length ? core : CORE;
        const list = listOf(scopes);
        return areas.every((area) => list.indexOf(area + ':' + verb) !== -1);
    }

    function healthReadGranted(scopes, core) {
        const list = listOf(scopes);
        if (list.indexOf('health:read') !== -1 || list.indexOf('*') !== -1 || list.indexOf('health:write') !== -1) {
            return true;
        }
        return hasCore(list, 'write', core) || hasCore(list, 'read', core);
    }

    function fitnessReadGranted(scopes, core) {
        const list = listOf(scopes);
        if (list.indexOf('fitness:read') !== -1 || list.indexOf('*') !== -1 || list.indexOf('fitness:write') !== -1) {
            return true;
        }
        return hasCore(list, 'write', core) || hasCore(list, 'read', core);
    }

    function isPresetNoise(scope, ignored) {
        if (scope === 'system:read' || scope === 'system:deploy' || scope === 'spotify:playback' || scope === 'pages:bulk') {
            return true;
        }
        if (scope === 'agents:read' || scope === 'agents:write' || scope === 'fs:read' || scope === 'fs:write') {
            return true;
        }
        return !!(ignored && typeof ignored.has === 'function' && ignored.has(scope));
    }

    function checksFor(scopes, areas, ignored) {
        const list = listOf(scopes);
        const set = new Set(list);
        const rest = list.filter((scope) => !isPresetNoise(scope, ignored));
        const checks = {
            all: false,
            read: false,
            reddit: false,
            money: false,
            todos: false,
            spotify: false,
            system_read: set.has('system:read'),
            system_deploy: set.has('system:deploy'),
            spotify_playback: set.has('spotify:playback'),
            pages_bulk: set.has('pages:bulk'),
        };
        if (rest.indexOf('*') !== -1) {
            checks.all = true;
            checks.spotify_playback = true;
            return checks;
        }
        const areaList = areas || [];
        const readOnly = areaList.length > 0
            && rest.length === areaList.length
            && areaList.every((area) => rest.indexOf(area + ':read') !== -1);
        if (readOnly) {
            checks.read = true;
            return checks;
        }
        checks.reddit = set.has('reddit:read') || set.has('reddit:write');
        checks.money = set.has('money:read') || set.has('money:write');
        checks.todos = set.has('todos:read') || set.has('todos:write');
        checks.spotify = set.has('spotify:read') || set.has('spotify:write');
        return checks;
    }

    function healthReadBox(form) {
        return form.querySelector('input[name="guarded_scope"][value="health:read"]');
    }

    function healthWriteBox(form) {
        return form.querySelector('input[name="guarded_scope"][value="health:write"]');
    }

    function fitnessReadBox(form) {
        return form.querySelector('input[name="guarded_scope"][value="fitness:read"]');
    }

    function fitnessWriteBox(form) {
        return form.querySelector('input[name="guarded_scope"][value="fitness:write"]');
    }

    function broadPreset(form) {
        let broad = false;
        form.querySelectorAll('[data-access]').forEach((box) => {
            if (box.checked && (box.value === 'all' || box.value === 'read')) broad = true;
        });
        const select = form.elements && form.elements.access;
        if (select && (select.value === 'all' || select.value === 'read')) broad = true;
        return broad;
    }

    function reflectHealthRead(form) {
        if (!form) return;
        const box = healthReadBox(form);
        if (!box) return;
        const write = healthWriteBox(form);
        if (broadPreset(form) || (write && write.checked)) {
            box.checked = true;
            box.disabled = true;
            return;
        }
        box.disabled = false;
        box.checked = box.dataset.explicit === '1';
    }

    function restoreHealthRead(form, scopes, core) {
        if (!form) return;
        const box = healthReadBox(form);
        if (!box) return;
        const list = listOf(scopes);
        const without = list.filter((scope) => scope !== 'health:read');
        // normalize(['read']) stores health:read beside the expanded reads. That is not a separate choice.
        box.dataset.explicit = list.indexOf('health:read') !== -1 && !healthReadGranted(without, core) ? '1' : '0';
        reflectHealthRead(form);
        if (!box.checked && healthReadGranted(list, core)) {
            box.checked = true;
            box.disabled = true;
        }
    }

    function bindHealthRead(form) {
        if (!form) return;
        const box = healthReadBox(form);
        if (box && box.dataset.healthBound !== '1') {
            box.dataset.healthBound = '1';
            box.addEventListener('change', () => {
                if (!box.disabled) box.dataset.explicit = box.checked ? '1' : '0';
            });
        }
        form.querySelectorAll('[data-access]').forEach((access) => {
            if (access.dataset.healthPresetBound === '1') return;
            access.dataset.healthPresetBound = '1';
            access.addEventListener('change', () => reflectHealthRead(form));
        });
        const select = form.elements && form.elements.access;
        if (select && select.addEventListener && select.dataset.healthPresetBound !== '1') {
            select.dataset.healthPresetBound = '1';
            select.addEventListener('change', () => reflectHealthRead(form));
        }
        const write = healthWriteBox(form);
        if (write && write.dataset.healthWriteBound !== '1') {
            write.dataset.healthWriteBound = '1';
            write.addEventListener('change', () => reflectHealthRead(form));
        }
    }

    function reflectFitnessRead(form) {
        if (!form) return;
        const box = fitnessReadBox(form);
        if (!box) return;
        const write = fitnessWriteBox(form);
        if (broadPreset(form) || (write && write.checked)) {
            box.checked = true;
            box.disabled = true;
            return;
        }
        box.disabled = false;
        box.checked = box.dataset.explicit === '1';
    }

    function restoreFitnessRead(form, scopes, core) {
        if (!form) return;
        const box = fitnessReadBox(form);
        if (!box) return;
        const list = listOf(scopes);
        const without = list.filter((scope) => scope !== 'fitness:read');
        box.dataset.explicit = list.indexOf('fitness:read') !== -1 && !fitnessReadGranted(without, core) ? '1' : '0';
        reflectFitnessRead(form);
        if (!box.checked && fitnessReadGranted(list, core)) {
            box.checked = true;
            box.disabled = true;
        }
    }

    function bindFitnessRead(form) {
        if (!form) return;
        const box = fitnessReadBox(form);
        if (box && box.dataset.fitnessBound !== '1') {
            box.dataset.fitnessBound = '1';
            box.addEventListener('change', () => {
                if (!box.disabled) box.dataset.explicit = box.checked ? '1' : '0';
            });
        }
        form.querySelectorAll('[data-access]').forEach((access) => {
            if (access.dataset.fitnessPresetBound === '1') return;
            access.dataset.fitnessPresetBound = '1';
            access.addEventListener('change', () => reflectFitnessRead(form));
        });
        const select = form.elements && form.elements.access;
        if (select && select.addEventListener && select.dataset.fitnessPresetBound !== '1') {
            select.dataset.fitnessPresetBound = '1';
            select.addEventListener('change', () => reflectFitnessRead(form));
        }
        const write = fitnessWriteBox(form);
        if (write && write.dataset.fitnessWriteBound !== '1') {
            write.dataset.fitnessWriteBound = '1';
            write.addEventListener('change', () => reflectFitnessRead(form));
        }
    }

    function appendGuarded(form, scopes) {
        form.querySelectorAll('input[name="homelab_scope"]:checked, input[name="guarded_scope"]:checked, input[name="privileged_scope"]:checked').forEach((box) => {
            if ((box.value === 'health:read' || box.value === 'fitness:read') && box.disabled) return;
            scopes.push(box.value);
        });
    }

    function scopesFromEdit(form) {
        const scopes = [];
        form.querySelectorAll('[data-access]:checked').forEach((box) => {
            if (box.value === 'all') scopes.push('*');
            else if (box.value === 'read') scopes.push('read');
            else if (box.value === 'reddit') scopes.push('reddit:read', 'reddit:write');
            else if (box.value === 'money') scopes.push('money:read', 'money:write');
            else if (box.value === 'todos') scopes.push('todos:read', 'todos:write');
            else if (box.value === 'spotify') scopes.push('spotify:read', 'spotify:write');
        });
        if (form.elements.spotify_playback && form.elements.spotify_playback.checked) scopes.push('spotify:playback');
        if (form.elements.system_read && form.elements.system_read.checked) scopes.push('system:read');
        if (form.elements.system_deploy && form.elements.system_deploy.checked) scopes.push('system:deploy');
        if (form.elements.pages_bulk && form.elements.pages_bulk.checked) scopes.push('pages:bulk');
        appendGuarded(form, scopes);
        return scopes;
    }

    return {
        CORE: CORE,
        healthReadGranted: healthReadGranted,
        fitnessReadGranted: fitnessReadGranted,
        checksFor: checksFor,
        reflectHealthRead: reflectHealthRead,
        restoreHealthRead: restoreHealthRead,
        bindHealthRead: bindHealthRead,
        reflectFitnessRead: reflectFitnessRead,
        restoreFitnessRead: restoreFitnessRead,
        bindFitnessRead: bindFitnessRead,
        appendGuarded: appendGuarded,
        scopesFromEdit: scopesFromEdit,
    };
})();

const FilesystemRows = (function () {
    const MAX = 20;

    function maxOf(form) {
        const raw = Number(form.dataset && form.dataset.fsMax);
        if (!Number.isFinite(raw) || raw < 1) return MAX;
        return raw;
    }

    function rows(form) {
        return Array.prototype.slice.call(form.querySelectorAll('[data-fs-rows] [data-fs-row]'));
    }

    function reindex(form) {
        rows(form).forEach((row, index) => {
            row.querySelectorAll('[data-fs-field]').forEach((field) => {
                const key = field.dataset.fsField;
                if (key) field.name = 'roots[' + index + '][' + key + ']';
            });
        });
    }

    function freshRow(form) {
        const template = form.querySelector('[data-fs-template]');
        if (!template || !template.content) return null;
        const row = template.content.querySelector('[data-fs-row]');
        if (!row) return null;
        const copy = row.cloneNode(true);
        copy.querySelectorAll('input').forEach((input) => {
            input.value = '';
        });
        const select = copy.querySelector('select');
        if (select) select.value = '0';
        return copy;
    }

    function paint(form) {
        const count = rows(form).length;
        const max = maxOf(form);
        const add = form.querySelector('[data-fs-add]');
        if (add) add.disabled = count >= max;
        const label = form.querySelector('[data-fs-count]');
        if (label) label.textContent = count + ' / ' + max;
    }

    function addRow(form) {
        if (rows(form).length >= maxOf(form)) return false;
        const list = form.querySelector('[data-fs-rows]');
        const row = freshRow(form);
        if (!list || !row) return false;
        list.appendChild(row);
        reindex(form);
        paint(form);
        const name = row.querySelector('[data-fs-field="name"]');
        if (name && name.focus) name.focus();
        return true;
    }

    function removeRow(form, row) {
        if (!row || !row.remove) return;
        row.remove();
        const list = form.querySelector('[data-fs-rows]');
        if (list && rows(form).length === 0) {
            const blank = freshRow(form);
            if (blank) list.appendChild(blank);
        }
        reindex(form);
        paint(form);
    }

    function bind(form) {
        if (!form || !form.addEventListener || form.dataset.fsBound === '1') return;
        form.dataset.fsBound = '1';
        form.addEventListener('click', (event) => {
            const target = event.target;
            if (!target || !target.closest) return;
            const add = target.closest('[data-fs-add]');
            if (add && form.contains(add)) {
                event.preventDefault();
                addRow(form);
                return;
            }
            const remove = target.closest('[data-fs-remove]');
            if (!remove || !form.contains(remove)) return;
            const row = remove.closest('[data-fs-row]');
            if (row) removeRow(form, row);
        });
        reindex(form);
        paint(form);
    }

    return {
        MAX: MAX,
        addRow: addRow,
        removeRow: removeRow,
        bind: bind,
        paint: paint,
        rows: rows,
    };
})();

const FilesystemBrowser = (function () {
    function defaultName(directory) {
        const trimmed = String(directory || '').trim().replace(/\/+$/, '');
        if (trimmed === '' || trimmed === '/') return 'root';
        const base = trimmed.split('/').pop() || 'root';
        const cleaned = base.replace(/[^A-Za-z0-9._-]/g, '').slice(0, 64);
        return cleaned || 'root';
    }

    function applyPath(row, directory) {
        if (!row || !row.querySelector) return;
        const input = row.querySelector('[data-fs-field="path"]');
        const name = row.querySelector('[data-fs-field="name"]');
        if (input) input.value = directory;
        if (name && String(name.value || '').trim() === '') name.value = defaultName(directory);
    }

    function clear(node) {
        if (!node) return;
        while (node.firstChild) node.removeChild(node.firstChild);
    }

    function bind(form, modal, deps) {
        if (!form || !modal || !form.addEventListener || form.dataset.fsBrowseBound === '1') return;
        const load = deps && deps.load;
        if (typeof load !== 'function') return;
        form.dataset.fsBrowseBound = '1';
        const crumbs = modal.querySelector('[data-fs-browse-crumbs]');
        const list = modal.querySelector('[data-fs-browse-list]');
        const current = modal.querySelector('[data-fs-browse-current]');
        const note = modal.querySelector('[data-fs-browse-note]');
        const error = modal.querySelector('[data-fs-browse-error]');
        const up = modal.querySelector('[data-fs-browse-up]');
        let row = null;
        let listing = null;
        let ticket = 0;

        function open() {
            listing = null;
            if (current) current.textContent = '';
            if (note) note.textContent = '';
            if (error) error.textContent = '';
            if (up) up.hidden = true;
            clear(crumbs);
            clear(list);
            modal.classList.remove('hidden');
            document.body.classList.add('app-modal-open');
            const select = modal.querySelector('[data-fs-browse-select]');
            if (select && select.focus) select.focus();
        }

        function close() {
            modal.classList.add('hidden');
            document.body.classList.remove('app-modal-open');
            row = null;
        }

        function paint(data) {
            listing = data;
            if (current) current.textContent = data.path || '';
            if (up) up.hidden = data.parent == null;
            if (note) {
                note.textContent = data.truncated ? 'Showing the first 500 folders.' : (data.readable === false ? 'That folder could not be read.' : '');
            }
            clear(crumbs);
            (data.breadcrumbs || []).forEach((crumb) => {
                const button = document.createElement('button');
                button.type = 'button';
                button.textContent = crumb.label;
                button.addEventListener('click', () => show(crumb.path));
                crumbs.appendChild(button);
            });
            clear(list);
            const dirs = data.dirs || [];
            if (dirs.length === 0 && data.readable !== false) {
                const empty = document.createElement('li');
                empty.className = 'text-muted text-xs';
                empty.textContent = 'No subfolders.';
                list.appendChild(empty);
            }
            dirs.forEach((dir) => {
                const item = document.createElement('li');
                const button = document.createElement('button');
                button.type = 'button';
                button.className = 'fs-browse-dir';
                const label = document.createElement('span');
                label.textContent = dir.name;
                button.appendChild(label);
                const hints = [];
                if (dir.readable === false) hints.push('not readable');
                if (dir.writable === false) hints.push('not writable');
                if (hints.length) {
                    const hint = document.createElement('span');
                    hint.className = 'text-muted text-xs';
                    hint.textContent = hints.join(' · ');
                    button.appendChild(hint);
                }
                button.addEventListener('click', () => show(dir.path));
                item.appendChild(button);
                list.appendChild(item);
            });
        }

        function show(directory) {
            const mine = ++ticket;
            listing = null;
            if (error) error.textContent = '';
            return Promise.resolve(load(directory == null ? '' : directory)).then((data) => {
                if (mine !== ticket) return;
                paint(data || {});
            }).catch((err) => {
                if (mine !== ticket) return;
                listing = null;
                clear(crumbs);
                clear(list);
                if (current) current.textContent = '';
                if (up) up.hidden = true;
                if (error) error.textContent = (err && err.message) ? err.message : 'That directory could not be opened.';
            });
        }

        form.addEventListener('click', (event) => {
            const target = event.target;
            if (!target || !target.closest) return;
            const browse = target.closest('[data-fs-browse]');
            if (!browse || !form.contains(browse)) return;
            event.preventDefault();
            row = browse.closest('[data-fs-row]');
            const input = row && row.querySelector('[data-fs-field="path"]');
            open();
            show(input && input.value ? input.value : '');
        });

        modal.addEventListener('click', (event) => {
            const target = event.target;
            if (!target || !target.closest) return;
            if (target.closest('[data-fs-browse-close]')) {
                event.preventDefault();
                close();
                return;
            }
            if (target.closest('[data-fs-browse-up]')) {
                event.preventDefault();
                if (listing && listing.parent != null) show(listing.parent);
                return;
            }
            if (target.closest('[data-fs-browse-select]')) {
                event.preventDefault();
                if (row && listing && listing.path) applyPath(row, listing.path);
                close();
            }
        });

        document.addEventListener('keydown', (event) => {
            if (event.key === 'Escape' && !modal.classList.contains('hidden')) close();
        });
    }

    return {
        defaultName: defaultName,
        applyPath: applyPath,
        bind: bind,
    };
})();

const OpenCodeModelField = (function () {
    function groupsOf(payload) {
        const groups = [];
        const rows = payload && Array.isArray(payload.providers) ? payload.providers : [];
        rows.forEach((row) => {
            const provider = String(row && row.provider || '');
            const models = [];
            (row && row.models || []).forEach((model) => {
                if (typeof model === 'string' && model && models.indexOf(model) === -1) models.push(model);
            });
            if (provider && models.length) groups.push({ provider: provider, models: models });
        });
        return groups;
    }

    function listed(groups) {
        const models = [];
        groups.forEach((group) => group.models.forEach((model) => {
            if (models.indexOf(model) === -1) models.push(model);
        }));
        return models;
    }

    function withExtras(groups, extras) {
        const extra = [];
        (extras || []).forEach((model) => {
            if (typeof model === 'string' && model && extra.indexOf(model) === -1) extra.push(model);
        });
        const rest = [];
        groups.forEach((group) => {
            const models = group.models.filter((model) => extra.indexOf(model) === -1);
            if (models.length) rest.push({ provider: group.provider, models: models });
        });
        if (!extra.length) return rest;
        return [{ provider: 'routing', models: extra }].concat(rest);
    }

    function plan(saved, payload, extras, optional) {
        const live = groupsOf(payload);
        const groups = withExtras(live, extras);
        const models = listed(groups);
        const liveModels = listed(live);
        const serverUp = !!(payload && payload.reachable && liveModels.length);
        const detail = payload && typeof payload.detail === 'string' && payload.detail
            ? payload.detail
            : 'OpenCode is not answering on 127.0.0.1:4096.';
        if (!serverUp && models.length === 0) {
            return { mode: 'fallback', reason: 'unreachable', groups: groups, note: detail };
        }
        if (!serverUp && models.indexOf(saved) === -1 && !(optional && saved === '')) {
            return { mode: 'fallback', reason: 'unreachable', groups: groups, note: detail };
        }
        if (saved !== '' && models.indexOf(saved) === -1) {
            return {
                mode: 'fallback',
                reason: 'missing',
                groups: groups,
                note: 'Saved model is not in the live list. Type a provider/model, or pick one below.',
            };
        }
        return {
            mode: 'select',
            reason: 'listed',
            groups: groups,
            note: serverUp
                ? 'Models from the OpenCode server on 127.0.0.1:4096.'
                : detail,
        };
    }

    function fill(select, groups, optional) {
        select.replaceChildren();
        if (optional) {
            const blank = document.createElement('option');
            blank.value = '';
            blank.textContent = 'Default';
            select.appendChild(blank);
        }
        groups.forEach((group) => {
            const optgroup = document.createElement('optgroup');
            optgroup.label = group.provider;
            group.models.forEach((model) => {
                const option = document.createElement('option');
                option.value = model;
                option.textContent = model;
                optgroup.appendChild(option);
            });
            select.appendChild(optgroup);
        });
    }

    function show(node, visible) {
        node.hidden = !visible;
        node.classList.toggle('hidden', !visible);
    }

    function fieldName(field) {
        return field.getAttribute('data-model-name') || 'model';
    }

    function fieldOptional(field) {
        return field.getAttribute('data-model-optional') === '1';
    }

    function routerModels(root) {
        const plugin = root.querySelector ? root.querySelector('[data-opencode-router-plugin]') : null;
        const value = plugin ? plugin.value : 'none';
        if (value === 'opencode-auto-model') return ['router/auto'];
        if (value === 'opencode-auto-router') return ['auto-router/default'];
        return [];
    }

    function apply(field, payload, extras) {
        const select = field.querySelector('[data-opencode-model-select]');
        const text = field.querySelector('[data-opencode-model-text]');
        const note = field.querySelector('[data-opencode-models-note]');
        const name = fieldName(field);
        const optional = fieldOptional(field);
        const saved = select.getAttribute('name') === name ? select.value : text.value;
        const next = plan(saved, payload, extras, optional);
        if (next.mode === 'select') {
            fill(select, next.groups, optional);
            select.value = saved;
            select.setAttribute('name', name);
            select.required = !optional;
            text.removeAttribute('name');
            text.required = false;
            show(select, true);
            show(text, false);
        } else {
            if (next.reason === 'missing' || (next.groups && next.groups.length)) fill(select, next.groups, optional);
            select.removeAttribute('name');
            select.required = false;
            text.setAttribute('name', name);
            text.required = !optional;
            show(select, next.reason === 'missing' || (next.reason === 'unreachable' && next.groups && next.groups.length > 0));
            show(text, true);
        }
        if (note) note.textContent = next.note;
        return next;
    }

    function bind(field, load) {
        const root = field.closest && typeof field.closest === 'function' ? (field.closest('form') || field) : field;
        const button = root.querySelector ? root.querySelector('[data-opencode-models-refresh]') : null;
        const fields = root.querySelectorAll ? Array.from(root.querySelectorAll('[data-opencode-model-field]')) : [field];
        if (!button || typeof button.addEventListener !== 'function') return;
        let last = { reachable: false, providers: [], detail: 'OpenCode is not answering on 127.0.0.1:4096.' };
        function paint() {
            const extras = routerModels(root);
            fields.forEach((item) => {
                const select = item.querySelector('[data-opencode-model-select]');
                if (!select || typeof select.addEventListener !== 'function') return;
                apply(item, last, extras);
            });
        }
        fields.forEach((item) => {
            const select = item.querySelector('[data-opencode-model-select]');
            const text = item.querySelector('[data-opencode-model-text]');
            if (!select || !text || typeof select.addEventListener !== 'function') return;
            select.addEventListener('change', () => {
                const active = select.getAttribute('name') === fieldName(item);
                if (active || select.value !== '') text.value = select.value;
            });
        });
        const plugin = root.querySelector('[data-opencode-router-plugin]');
        if (plugin && typeof plugin.addEventListener === 'function') {
            plugin.addEventListener('change', paint);
        }
        async function refresh() {
            button.disabled = true;
            try {
                last = await load();
            } catch (err) {
                last = {
                    reachable: false,
                    providers: [],
                    detail: (err && err.message) || 'OpenCode is not answering on 127.0.0.1:4096.',
                };
            } finally {
                button.disabled = false;
                paint();
            }
        }
        button.addEventListener('click', (event) => {
            event.preventDefault();
            refresh();
        });
        refresh();
    }

    return { plan: plan, apply: apply, bind: bind };
})();

if (typeof module !== 'undefined' && module.exports) {
    module.exports = AgentScopes;
    module.exports.FilesystemRows = FilesystemRows;
    module.exports.FilesystemBrowser = FilesystemBrowser;
    module.exports.OpenCodeModelField = OpenCodeModelField;
}

if (typeof document !== 'undefined') {
(function () {
    const fsForm = document.getElementById('filesystem-form');
    if (fsForm) {
        FilesystemRows.bind(fsForm);
        const browseModal = document.getElementById('fs-browse-modal');
        if (browseModal && window.LD && window.LD.api) {
            FilesystemBrowser.bind(fsForm, browseModal, {
                load: (directory) => window.LD.api.get('/settings/filesystem/browse?path=' + encodeURIComponent(directory || '')),
            });
        }
    }

    const modelField = document.getElementById('opencode-model-field');
    if (modelField && window.LD && window.LD.api) {
        OpenCodeModelField.bind(modelField, () => window.LD.api.get('/opencode/models'));
    }

    const { api, esc } = window.LD;
    const modal = document.getElementById('agent-token-modal');
    const tokenEl = document.getElementById('agent-token-value');
    const headerEl = document.getElementById('agent-token-header');
    const statusEl = document.getElementById('agent-token-status');

    const tokenRoot = document.getElementById('agent-tokens');
    const admin = tokenRoot.dataset.admin === '1';
    const areas = JSON.parse(tokenRoot.dataset.areas || '[]');
    const parsedCore = JSON.parse(tokenRoot.dataset.core || '[]');
    const coreAreas = Array.isArray(parsedCore) && parsedCore.length ? parsedCore : AgentScopes.CORE;
    const homelabAreas = JSON.parse(tokenRoot.dataset.homelab || '[]');
    const guardedAreas = JSON.parse(tokenRoot.dataset.guarded || '[]');
    const privilegedAreas = JSON.parse(tokenRoot.dataset.privileged || '[]');
    const homelabScopeNames = new Set();
    homelabAreas.forEach((area) => {
        homelabScopeNames.add(area + ':read');
        homelabScopeNames.add(area + ':write');
    });
    guardedAreas.forEach((area) => {
        homelabScopeNames.add(area + ':read');
        homelabScopeNames.add(area + ':write');
    });
    privilegedAreas.forEach((area) => {
        homelabScopeNames.add(area + ':read');
        homelabScopeNames.add(area + ':write');
    });
    const editModal = document.getElementById('agent-edit-modal');
    const deleteModal = document.getElementById('agent-delete-modal');
    const oauthModal = document.getElementById('oauth-edit-modal');
    let tokenRows = [];
    let deleteId = 0;

    function paintTokens(tokens) {
        tokenRows = tokens || [];
        tokenRoot.innerHTML = tokenRows.map((t) => {
            const actions = [];
            if (!t.revoked && admin) actions.push(`<button type="button" class="btn text-xs" data-edit="${t.id}">Edit</button>`);
            if (!t.revoked) actions.push(`<button type="button" class="btn text-xs" data-revoke="${t.id}">Revoke</button>`);
            if (t.revoked && admin) actions.push(`<button type="button" class="btn text-xs" data-delete="${t.id}">Delete</button>`);
            const hop = t.last_transport === 'https' ? 'HTTPS' : (t.last_transport === 'http' ? 'HTTP' : 'not seen yet');
            return `<div class="ld-life-row">
                <span>${esc(t.name)} <span class="ld-meta">${esc(t.prefix)}… ${t.revoked ? 'revoked' : esc(t.scopes.join(' '))}${t.expires_at ? ' · expires ' + esc(t.expires_at.slice(0, 10)) : ''} · ${hop}</span></span>
                <span class="ld-metric-actions">${actions.join('')}</span>
            </div>`;
        }).join('') || window.DashboardEmpty.html({
            title: 'No tokens yet',
            body: 'Create a token to let an agent call the API.',
            actionLabel: 'AI connections',
            actionHref: '/settings/agents',
        });
    }

    function paintAudit(events) {
        const el = document.getElementById('agent-audit');
        el.innerHTML = (events || []).map((e) => {
            const name = e.detail && e.detail.token_name ? ' · ' + esc(e.detail.token_name) : '';
            const gone = e.detail && e.detail.deleted ? ' · deleted' : '';
            return `<div class="ld-life-row"><span>${esc(e.actor)}${e.tool ? ' · ' + esc(e.tool) : ''} ${esc(e.action)}${name}${gone}</span><span class="ld-meta">${esc(e.resource || '')}</span></div>`;
        }).join('') || window.DashboardEmpty.html({
            title: 'No writes yet',
            body: 'Agent changes will be listed here.',
            actionLabel: 'AI connections',
            actionHref: '/settings/agents',
        });
    }

    function findToken(id) {
        return tokenRows.find((row) => String(row.id) === String(id)) || null;
    }

    function checksFor(scopes) {
        return AgentScopes.checksFor(scopes, areas, homelabScopeNames);
    }

    function openModal(el) {
        if (!el) return;
        el.classList.remove('hidden');
        document.body.classList.add('app-modal-open');
    }

    function closeModal(el) {
        if (!el) return;
        el.classList.add('hidden');
        document.body.classList.remove('app-modal-open');
    }

    async function load() {
        const [tokens, audit, prompt] = await Promise.all([
            api.get('/tokens'),
            api.get('/audit'),
            api.get('/agent-prompt'),
        ]);
        paintTokens(tokens.tokens);
        paintAudit(audit.events);
        document.getElementById('agent-prompt').value = prompt.prompt;
    }

    function openTokenModal(token) {
        tokenEl.value = token;
        headerEl.value = 'Bearer ' + token;
        statusEl.textContent = '';
        document.getElementById('agent-token-url').value = modal.dataset.mcpUrl || '';
        modal.classList.remove('hidden');
        document.body.classList.add('app-modal-open');
        tokenEl.focus();
    }

    function closeTokenModal() {
        modal.classList.add('hidden');
        document.body.classList.remove('app-modal-open');
        tokenEl.value = '';
        headerEl.value = '';
        statusEl.textContent = '';
    }

    async function copyText(text, field, button, doneLabel) {
        const label = button.dataset.label || button.textContent;
        button.dataset.label = label;
        try {
            await navigator.clipboard.writeText(text);
            statusEl.textContent = doneLabel;
            button.textContent = 'Copied';
            window.setTimeout(() => {
                button.textContent = label;
            }, 1600);
        } catch (err) {
            field.focus();
            field.select();
            statusEl.textContent = 'Clipboard blocked. The field is selected — press Ctrl+C.';
        }
    }

    document.getElementById('agent-create').addEventListener('submit', async (e) => {
        e.preventDefault();
        const form = e.target;
        const errEl = document.getElementById('agent-create-error');
        const submit = form.querySelector('button[type="submit"]');
        errEl.textContent = '';
        submit.disabled = true;
        try {
            const data = new FormData(form);
            const access = String(data.get('access'));
            const scopes = access === 'reddit'
                ? ['reddit:read', 'reddit:write']
                : (access === 'money'
                    ? ['money:read', 'money:write']
                    : (access === 'todos'
                        ? ['todos:read', 'todos:write']
                        : (access === 'spotify'
                            ? ['spotify:read', 'spotify:write']
                            : (access === 'read' ? ['read'] : ['*']))));
            if (data.get('spotify_playback')) scopes.push('spotify:playback');
            if (data.get('system_read')) scopes.push('system:read');
            if (data.get('system_deploy')) scopes.push('system:deploy');
            if (data.get('pages_bulk')) scopes.push('pages:bulk');
            AgentScopes.appendGuarded(form, scopes);
            const res = await api.post('/tokens', { name: String(data.get('name')), scopes });
            const token = res.token && res.token.token;
            if (!token) {
                throw new Error('The server did not return a token.');
            }
            form.reset();
            const createdHealth = form.querySelector('input[name="guarded_scope"][value="health:read"]');
            if (createdHealth) createdHealth.dataset.explicit = '0';
            AgentScopes.reflectHealthRead(form);
            AgentScopes.reflectFitnessRead(form);
            openTokenModal(token);
            await load();
        } catch (err) {
            errEl.textContent = err.message || 'Could not create the token.';
        } finally {
            submit.disabled = false;
        }
    });

    modal.addEventListener('click', (e) => {
        if (e.target.closest('[data-close]')) closeTokenModal();
    });

    document.addEventListener('keydown', (e) => {
        if (e.key !== 'Escape') return;
        if (!modal.classList.contains('hidden')) closeTokenModal();
        if (editModal && !editModal.classList.contains('hidden')) closeModal(editModal);
        if (oauthModal && !oauthModal.classList.contains('hidden')) closeModal(oauthModal);
        if (deleteModal && !deleteModal.classList.contains('hidden')) closeModal(deleteModal);
    });

    document.getElementById('agent-token-copy').addEventListener('click', (e) => {
        copyText(tokenEl.value, tokenEl, e.currentTarget, 'Token copied. Paste it only into the MCP client.');
    });

    document.getElementById('agent-token-copy-header').addEventListener('click', (e) => {
        copyText(headerEl.value, headerEl, e.currentTarget, 'Header copied. Paste it into the Authorization header value.');
    });

    function openEdit(id) {
        const row = findToken(id);
        if (!row || !editModal || row.revoked) return;
        const form = document.getElementById('agent-edit');
        form.dataset.id = String(row.id);
        form.elements.name.value = row.name;
        const checks = checksFor(row.scopes);
        form.querySelectorAll('[data-access]').forEach((box) => {
            box.checked = checks[box.value] === true;
        });
        form.elements.system_read.checked = checks.system_read;
        form.elements.system_deploy.checked = checks.system_deploy;
        if (form.elements.pages_bulk) form.elements.pages_bulk.checked = checks.pages_bulk === true;
        if (form.elements.spotify_playback) form.elements.spotify_playback.checked = checks.spotify_playback === true;
        applyHomelab(form, row.scopes);
        document.getElementById('agent-edit-current').textContent = 'Current scopes: ' + row.scopes.join(' ');
        document.getElementById('agent-edit-error').textContent = '';
        openModal(editModal);
        form.elements.name.focus();
    }

    function openDelete(id) {
        const row = findToken(id);
        if (!row || !deleteModal || !row.revoked) return;
        deleteId = row.id;
        document.getElementById('agent-delete-name').textContent = row.name;
        document.getElementById('agent-delete-error').textContent = '';
        openModal(deleteModal);
        document.getElementById('agent-delete-confirm').focus();
    }

    function bindExclusive(root) {
        if (!root) return;
        root.querySelectorAll('[data-access]').forEach((box) => {
            box.addEventListener('change', () => {
                if (!box.checked) return;
                root.querySelectorAll('[data-access]').forEach((other) => {
                    if (other !== box) other.checked = false;
                });
            });
        });
    }

    function scopesFromEdit(form) {
        return AgentScopes.scopesFromEdit(form);
    }

    function explicitScopeBoxes(root, checkedOnly) {
        const selector = checkedOnly
            ? 'input[name="homelab_scope"]:checked, input[name="guarded_scope"]:checked, input[name="privileged_scope"]:checked'
            : 'input[name="homelab_scope"], input[name="guarded_scope"], input[name="privileged_scope"]';
        return root.querySelectorAll(selector);
    }

    function applyHomelab(form, scopes) {
        const set = new Set(scopes || []);
        explicitScopeBoxes(form, false).forEach((box) => {
            box.checked = set.has(box.value);
        });
        AgentScopes.restoreHealthRead(form, scopes, coreAreas);
        AgentScopes.restoreFitnessRead(form, scopes, coreAreas);
    }

    if (editModal) {
        bindExclusive(editModal);
        AgentScopes.bindHealthRead(document.getElementById('agent-edit'));
        AgentScopes.bindFitnessRead(document.getElementById('agent-edit'));
        editModal.addEventListener('click', (e) => {
            if (e.target.closest('[data-close]')) closeModal(editModal);
        });
        document.getElementById('agent-edit').addEventListener('submit', async (e) => {
            e.preventDefault();
            const form = e.target;
            const errEl = document.getElementById('agent-edit-error');
            const submit = form.querySelector('button[type="submit"]');
            errEl.textContent = '';
            submit.disabled = true;
            try {
                await api.post('/tokens/' + form.dataset.id + '/update', {
                    name: form.elements.name.value,
                    scopes: scopesFromEdit(form),
                });
                closeModal(editModal);
                await load();
            } catch (err) {
                errEl.textContent = err.message || 'Could not save the token.';
            } finally {
                submit.disabled = false;
            }
        });
    }

    if (deleteModal) {
        deleteModal.addEventListener('click', (e) => {
            if (e.target.closest('[data-close]')) closeModal(deleteModal);
        });
        document.getElementById('agent-delete-confirm').addEventListener('click', async () => {
            const errEl = document.getElementById('agent-delete-error');
            const button = document.getElementById('agent-delete-confirm');
            errEl.textContent = '';
            button.disabled = true;
            try {
                await api.post('/tokens/' + deleteId + '/delete', {});
                closeModal(deleteModal);
                deleteId = 0;
                await load();
            } catch (err) {
                errEl.textContent = err.message || 'Could not delete the token.';
            } finally {
                button.disabled = false;
            }
        });
    }

    document.getElementById('agent-tokens').addEventListener('click', async (e) => {
        const edit = e.target.closest('[data-edit]');
        if (edit) {
            openEdit(edit.dataset.edit);
            return;
        }
        const del = e.target.closest('[data-delete]');
        if (del) {
            openDelete(del.dataset.delete);
            return;
        }
        const btn = e.target.closest('[data-revoke]');
        if (!btn) return;
        btn.disabled = true;
        try {
            await api.post('/tokens/' + btn.dataset.revoke + '/revoke', {});
            await load();
        } catch (err) {
            btn.disabled = false;
            btn.insertAdjacentHTML('afterend', '<span class="ld-field-error">' + esc(err.message || 'Could not revoke the token.') + '</span>');
        }
    });

    function openOauth(button) {
        if (!oauthModal) return;
        const form = document.getElementById('oauth-edit');
        const scopes = JSON.parse(button.dataset.oauthScopes || '[]');
        form.dataset.id = button.dataset.oauthEdit;
        form.dataset.scopes = JSON.stringify(scopes);
        const checks = checksFor(scopes);
        const preset = checks.all || checks.read || checks.reddit || checks.money || checks.todos || checks.spotify
            || checks.system_read || checks.system_deploy || checks.spotify_playback;
        form.dataset.preset = preset ? '1' : '0';
        form.dataset.touched = '0';
        form.elements.name.value = button.dataset.oauthName || '';
        form.querySelectorAll('[data-access]').forEach((box) => {
            box.checked = checks[box.value] === true;
        });
        form.elements.system_read.checked = checks.system_read;
        form.elements.system_deploy.checked = checks.system_deploy;
        if (form.elements.pages_bulk) form.elements.pages_bulk.checked = checks.pages_bulk === true;
        if (form.elements.spotify_playback) form.elements.spotify_playback.checked = checks.spotify_playback === true;
        applyHomelab(form, scopes);
        const current = scopes.length ? scopes.join(' ') : 'none';
        document.getElementById('oauth-edit-current').textContent = button.dataset.oauthLimited === '1'
            ? 'Current scopes: ' + current
            : 'Not limited yet. Saving sets the scopes this client may use. Current grant: ' + current;
        document.getElementById('oauth-edit-error').textContent = '';
        document.getElementById('oauth-revoke').action = '/settings/oauth/' + button.dataset.oauthEdit + '/revoke';
        openModal(oauthModal);
        form.elements.name.focus();
    }

    const oauthList = document.getElementById('oauth-clients');
    if (oauthList) {
        oauthList.addEventListener('click', (e) => {
            const button = e.target.closest('[data-oauth-edit]');
            if (button) openOauth(button);
        });
    }

    if (oauthModal) {
        bindExclusive(oauthModal);
        AgentScopes.bindHealthRead(document.getElementById('oauth-edit'));
        AgentScopes.bindFitnessRead(document.getElementById('oauth-edit'));
        oauthModal.querySelectorAll('[data-access], input[name="spotify_playback"], input[name="system_read"], input[name="system_deploy"], input[name="pages_bulk"], input[name="homelab_scope"], input[name="guarded_scope"], input[name="privileged_scope"]').forEach((box) => {
            box.addEventListener('change', () => {
                document.getElementById('oauth-edit').dataset.touched = '1';
            });
        });
        oauthModal.addEventListener('click', (e) => {
            if (e.target.closest('[data-close]')) closeModal(oauthModal);
        });
        document.getElementById('oauth-edit').addEventListener('submit', async (e) => {
            e.preventDefault();
            const form = e.target;
            const errEl = document.getElementById('oauth-edit-error');
            const submit = form.querySelector('button[type="submit"]');
            errEl.textContent = '';
            submit.disabled = true;
            try {
                let scopes = scopesFromEdit(form);
                if (scopes.length === 0 && form.dataset.preset === '0' && form.dataset.touched !== '1') {
                    scopes = JSON.parse(form.dataset.scopes || '[]');
                }
                await api.post('/oauth/clients/' + form.dataset.id + '/update', {
                    name: form.elements.name.value,
                    scopes: scopes,
                });
                window.location.assign('/settings/agents');
            } catch (err) {
                errEl.textContent = err.message || 'Could not save the client.';
                submit.disabled = false;
            }
        });
    }

    const createForm = document.getElementById('agent-create');
    AgentScopes.bindHealthRead(createForm);
    AgentScopes.reflectHealthRead(createForm);
    AgentScopes.bindFitnessRead(createForm);
    AgentScopes.reflectFitnessRead(createForm);

    document.getElementById('agent-copy-prompt').addEventListener('click', async () => {
        await navigator.clipboard.writeText(document.getElementById('agent-prompt').value);
    });

    load().catch((err) => {
        document.getElementById('agent-tokens').textContent = err.message;
    });
})();
}
