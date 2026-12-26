'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const root = path.join(__dirname, '..', '..');
const script = fs.readFileSync(path.join(root, 'public/assets/js/settings-agents.js'), 'utf8');

function classList() {
    const names = new Set(['hidden']);
    return {
        add(name) { names.add(name); },
        remove(name) { names.delete(name); },
        contains(name) { return names.has(name); },
    };
}

function element(id) {
    const listeners = {};
    return {
        id,
        listeners,
        classList: classList(),
        dataset: {},
        value: '',
        textContent: '',
        innerHTML: '',
        disabled: false,
        action: '',
        addEventListener(type, fn) {
            listeners[type] = fn;
        },
        querySelector() {
            return { disabled: false, textContent: '' };
        },
        querySelectorAll() {
            return [];
        },
        focus() {},
        select() {},
        insertAdjacentHTML() {},
    };
}

function checkable(fields) {
    const listeners = {};
    return {
        ...fields,
        checked: false,
        disabled: false,
        dataset: {},
        addEventListener(type, fn) {
            (listeners[type] ||= []).push(fn);
        },
        fire(type) {
            (listeners[type] || []).forEach((fn) => fn());
        },
    };
}

function scopeForm(id) {
    const access = ['all', 'read', 'reddit', 'money', 'todos', 'spotify'].map((value) => checkable({ value }));
    const explicit = [
        ['homelab_scope', 'sonarr:read'],
        ['homelab_scope', 'sonarr:write'],
        ['guarded_scope', 'health:read'],
        ['guarded_scope', 'health:write'],
        ['guarded_scope', 'fitness:read'],
        ['guarded_scope', 'fitness:write'],
        ['guarded_scope', 'strava:read'],
        ['guarded_scope', 'strava:write'],
        ['privileged_scope', 'agents:read'],
        ['privileged_scope', 'agents:write'],
        ['privileged_scope', 'fs:read'],
        ['privileged_scope', 'fs:write'],
    ].map(([name, value]) => checkable({ name, value }));
    const flags = {
        spotify_playback: checkable({ name: 'spotify_playback' }),
        system_read: checkable({ name: 'system_read' }),
        system_deploy: checkable({ name: 'system_deploy' }),
        pages_bulk: checkable({ name: 'pages_bulk' }),
    };
    const form = element(id);
    form.elements = {
        name: { value: '', focus() {} },
        system_read: flags.system_read,
        system_deploy: flags.system_deploy,
        pages_bulk: flags.pages_bulk,
        spotify_playback: flags.spotify_playback,
    };
    form.boxes = { access, explicit, flags };
    form.fields = {};
    form.querySelectorAll = (selector) => selectBoxes(selector, form.boxes);
    form.querySelector = (selector) => {
        const found = selectBoxes(selector, form.boxes);
        if (found.length) return found[0];
        return { disabled: false, textContent: '', dataset: {}, checked: false, focus() {}, select() {} };
    };
    form.reset = () => {
        form.fields = {};
        access.forEach((box) => { box.checked = false; });
        explicit.forEach((box) => { box.checked = false; });
    };
    return form;
}

function selectBoxes(selector, boxes) {
    if (selector === '[data-access]') return boxes.access;
    if (selector === '[data-access]:checked') return boxes.access.filter((box) => box.checked);
    if (selector === 'input[name="guarded_scope"][value="health:read"]') {
        return boxes.explicit.filter((box) => box.value === 'health:read');
    }
    if (selector === 'input[name="guarded_scope"][value="health:write"]') {
        return boxes.explicit.filter((box) => box.value === 'health:write');
    }
    if (selector === 'input[name="guarded_scope"][value="fitness:read"]') {
        return boxes.explicit.filter((box) => box.value === 'fitness:read');
    }
    if (selector === 'input[name="guarded_scope"][value="fitness:write"]') {
        return boxes.explicit.filter((box) => box.value === 'fitness:write');
    }
    if (selector.includes('[data-access]') && selector.includes('privileged_scope')) {
        return [
            ...boxes.access,
            boxes.flags.spotify_playback,
            boxes.flags.system_read,
            boxes.flags.system_deploy,
            boxes.flags.pages_bulk,
            ...boxes.explicit,
        ];
    }
    if (selector.includes('privileged_scope')) {
        return selector.includes(':checked')
            ? boxes.explicit.filter((box) => box.checked)
            : boxes.explicit;
    }
    return [];
}

function box(boxes, value) {
    return boxes.explicit.find((item) => item.value === value);
}

test('create, edit, and oauth client forms keep agents scopes', async () => {
    const posts = [];
    const nodes = {};
    const get = (id) => {
        if (!nodes[id]) nodes[id] = element(id);
        return nodes[id];
    };
    const createForm = scopeForm('agent-create');
    const editForm = scopeForm('agent-edit');
    const oauthForm = scopeForm('oauth-edit');
    nodes['agent-create'] = createForm;
    const accessSelect = checkable({ value: 'all' });
    accessSelect.value = 'all';
    createForm.elements.access = accessSelect;
    const resetCreate = createForm.reset;
    createForm.reset = () => {
        resetCreate();
        accessSelect.value = 'all';
        createForm.boxes.explicit.forEach((item) => { item.disabled = false; });
    };
    nodes['agent-edit'] = editForm;
    nodes['oauth-edit'] = oauthForm;
    const editModal = element('agent-edit-modal');
    const oauthModal = element('oauth-edit-modal');
    editModal.querySelectorAll = (selector) => selectBoxes(selector, editForm.boxes);
    oauthModal.querySelectorAll = (selector) => selectBoxes(selector, oauthForm.boxes);
    nodes['agent-edit-modal'] = editModal;
    nodes['oauth-edit-modal'] = oauthModal;
    const tokenRoot = element('agent-tokens');
    tokenRoot.dataset = {
        admin: '1',
        areas: JSON.stringify(['metrics', 'pages']),
        homelab: JSON.stringify(['sonarr']),
        guarded: JSON.stringify(['health', 'strava']),
        privileged: JSON.stringify(['agents', 'fs']),
    };
    nodes['agent-tokens'] = tokenRoot;
    nodes['oauth-clients'] = element('oauth-clients');

    const areas = ['metrics', 'pages'];
    const sandbox = {
        Promise,
        console,
        document: {
            body: { classList: classList() },
            getElementById: get,
            addEventListener(type, fn) {
                get('document').listeners[type] = fn;
            },
        },
        window: {},
        FormData: class {
            constructor(form) { this.form = form; }
            get(name) { return Object.prototype.hasOwnProperty.call(this.form.fields, name) ? this.form.fields[name] : null; }
        },
        navigator: { clipboard: { writeText: async () => {} } },
        setTimeout,
        location: { assign() {} },
    };
    sandbox.window = sandbox;
    sandbox.globalThis = sandbox;
    sandbox.window.LD = {
        api: {
            get: async (url) => {
                if (url === '/tokens') {
                    return {
                        tokens: [
                            {
                                id: 1,
                                name: 'Wide',
                                prefix: 'ld_wide',
                                revoked: false,
                                scopes: ['*', 'sonarr:write', 'health:write', 'strava:read', 'strava:write', 'pages:bulk', 'agents:read'],
                                expires_at: null,
                                last_transport: 'https',
                            },
                            {
                                id: 2,
                                name: 'Read',
                                prefix: 'ld_read',
                                revoked: false,
                                scopes: [...areas.map((area) => area + ':read'), 'agents:write', 'fs:write'],
                            },
                            {
                                id: 3,
                                name: 'Todos',
                                prefix: 'ld_todo',
                                revoked: false,
                                scopes: ['todos:read', 'health:read'],
                                expires_at: null,
                                last_transport: null,
                            },
                            {
                                id: 4,
                                name: 'Star',
                                prefix: 'ld_star',
                                revoked: false,
                                scopes: ['*'],
                                expires_at: null,
                                last_transport: null,
                            },
                        ],
                    };
                }
                if (url === '/audit') return { events: [] };
                if (url === '/agent-prompt') return { prompt: '' };
                return {};
            },
            post: async (url, body) => {
                posts.push({ url, body });
                if (url === '/tokens') return { token: { token: 'ld_created' } };
                return { token: { scopes: body.scopes } };
            },
        },
        esc: (value) => String(value),
    };
    sandbox.window.DashboardEmpty = { html: () => '' };

    vm.runInNewContext(script, sandbox);
    await new Promise((resolve) => setImmediate(resolve));

    tokenRoot.listeners.click({
        target: {
            closest(selector) {
                return selector === '[data-edit]' ? { dataset: { edit: '1' } } : null;
            },
        },
    });
    assert.equal(editForm.boxes.access.find((item) => item.value === 'all').checked, true);
    assert.equal(editForm.elements.pages_bulk.checked, true);
    assert.equal(box(editForm.boxes, 'sonarr:write').checked, true);
    assert.equal(box(editForm.boxes, 'health:write').checked, true);
    assert.equal(box(editForm.boxes, 'agents:read').checked, true);
    assert.equal(box(editForm.boxes, 'agents:write').checked, false);
    assert.equal(box(editForm.boxes, 'health:read').checked, true);
    assert.equal(box(editForm.boxes, 'health:write').checked, true);
    assert.equal(box(editForm.boxes, 'strava:read').checked, true);
    assert.equal(box(editForm.boxes, 'strava:write').checked, true);
    editForm.elements.name.value = 'Wide';
    await editForm.listeners.submit({ preventDefault() {}, target: editForm });
    const wide = posts.at(-1).body.scopes;
    ['*', 'sonarr:write', 'pages:bulk', 'health:write', 'strava:read', 'strava:write', 'agents:read'].forEach((scope) => {
        assert.equal(wide.includes(scope), true, scope);
    });
    assert.equal(wide.includes('health:read'), false);

    tokenRoot.listeners.click({
        target: {
            closest(selector) {
                return selector === '[data-edit]' ? { dataset: { edit: '2' } } : null;
            },
        },
    });
    assert.equal(editForm.boxes.access.find((item) => item.value === 'read').checked, true);
    assert.equal(editForm.boxes.access.find((item) => item.value === 'all').checked, false);
    assert.equal(box(editForm.boxes, 'agents:write').checked, true);
    assert.equal(box(editForm.boxes, 'fs:write').checked, true);
    assert.equal(box(editForm.boxes, 'fs:read').checked, false);
    assert.equal(box(editForm.boxes, 'agents:read').checked, false);
    assert.equal(box(editForm.boxes, 'health:read').checked, true);

    editForm.boxes.access.forEach((item) => { item.checked = item.value === 'read'; });
    editForm.boxes.explicit.forEach((item) => { item.checked = item.value === 'agents:write'; });
    editForm.elements.pages_bulk.checked = false;
    editForm.elements.name.value = 'Read';
    await editForm.listeners.submit({ preventDefault() {}, target: editForm });
    assert.equal(JSON.stringify(posts.at(-1)), JSON.stringify({
        url: '/tokens/2/update',
        body: { name: 'Read', scopes: ['read', 'agents:write'] },
    }));

    createForm.fields = { name: 'Coder', access: 'all', pages_bulk: '1' };
    box(createForm.boxes, 'agents:read').checked = true;
    box(createForm.boxes, 'agents:write').checked = true;
    box(createForm.boxes, 'sonarr:read').checked = true;
    await createForm.listeners.submit({ preventDefault() {}, target: createForm });
    assert.equal(JSON.stringify(posts.at(-1).body.scopes), JSON.stringify(['*', 'pages:bulk', 'sonarr:read', 'agents:read', 'agents:write']));

    nodes['oauth-clients'].listeners.click({
        target: {
            closest(selector) {
                if (selector !== '[data-oauth-edit]') return null;
                return {
                    dataset: {
                        oauthEdit: '9',
                        oauthName: 'Claude',
                        oauthLimited: '1',
                        oauthScopes: JSON.stringify(['agents:write', 'sonarr:read']),
                    },
                };
            },
        },
    });
    assert.equal(box(oauthForm.boxes, 'agents:write').checked, true);
    assert.equal(box(oauthForm.boxes, 'sonarr:read').checked, true);
    assert.equal(box(oauthForm.boxes, 'agents:read').checked, false);
    oauthForm.dataset.touched = '0';
    box(oauthForm.boxes, 'agents:read').checked = true;
    box(oauthForm.boxes, 'agents:read').fire('change');
    assert.equal(oauthForm.dataset.touched, '1');
    oauthForm.elements.name.value = 'Claude';
    oauthForm.boxes.access.forEach((item) => { item.checked = false; });
    await oauthForm.listeners.submit({ preventDefault() {}, target: oauthForm });
    assert.equal(JSON.stringify(posts.at(-1).body.scopes), JSON.stringify(['sonarr:read', 'agents:read', 'agents:write']));

    function openToken(id) {
        tokenRoot.listeners.click({
            target: {
                closest(selector) {
                    return selector === '[data-edit]' ? { dataset: { edit: String(id) } } : null;
                },
            },
        });
    }

    openToken(4);
    assert.equal(editForm.boxes.access.find((item) => item.value === 'all').checked, true);
    assert.equal(box(editForm.boxes, 'health:read').checked, true);
    assert.equal(box(editForm.boxes, 'health:write').checked, false);

    openToken(3);
    assert.equal(editForm.boxes.access.find((item) => item.value === 'todos').checked, true);
    assert.equal(editForm.boxes.access.find((item) => item.value === 'all').checked, false);
    assert.equal(editForm.boxes.access.find((item) => item.value === 'read').checked, false);
    const health = box(editForm.boxes, 'health:read');
    assert.equal(health.checked, true);
    assert.equal(health.disabled, false);
    health.checked = false;
    health.fire('change');
    editForm.elements.name.value = 'Todos';
    await editForm.listeners.submit({ preventDefault() {}, target: editForm });
    assert.equal(posts.at(-1).body.scopes.includes('health:read'), false);
    assert.equal(posts.at(-1).body.scopes.includes('todos:read'), true);
    assert.equal(posts.at(-1).body.scopes.includes('*'), false);

    openToken(3);
    box(editForm.boxes, 'health:read').checked = true;
    box(editForm.boxes, 'health:read').fire('change');
    editForm.elements.name.value = 'Todos';
    await editForm.listeners.submit({ preventDefault() {}, target: editForm });
    assert.equal(posts.at(-1).body.scopes.includes('health:read'), true);
    assert.equal(posts.at(-1).body.scopes.includes('*'), false);
    assert.equal(posts.at(-1).body.scopes.includes('read'), false);

    accessSelect.value = 'todos';
    accessSelect.fire('change');
    const createdHealth = box(createForm.boxes, 'health:read');
    createdHealth.checked = true;
    createdHealth.fire('change');
    createForm.fields = { name: 'Narrow', access: 'todos' };
    await createForm.listeners.submit({ preventDefault() {}, target: createForm });
    assert.equal(posts.at(-1).body.scopes.includes('health:read'), true);
    assert.equal(posts.at(-1).body.scopes.includes('todos:read'), true);
    accessSelect.value = 'reddit';
    accessSelect.fire('change');
    assert.equal(box(createForm.boxes, 'health:read').checked, false);
    assert.equal(box(createForm.boxes, 'health:read').dataset.explicit, '0');
    createForm.fields = { name: 'Next', access: 'reddit' };
    await createForm.listeners.submit({ preventDefault() {}, target: createForm });
    assert.equal(JSON.stringify(posts.at(-1).body.scopes), JSON.stringify(['reddit:read', 'reddit:write']));
});

test('stored read only drops implied health:read when narrowed on edit and oauth', async () => {
    const posts = [];
    const nodes = {};
    const get = (id) => {
        if (!nodes[id]) nodes[id] = element(id);
        return nodes[id];
    };
    const editForm = scopeForm('agent-edit');
    const oauthForm = scopeForm('oauth-edit');
    nodes['agent-create'] = scopeForm('agent-create');
    nodes['agent-edit'] = editForm;
    nodes['oauth-edit'] = oauthForm;
    const editModal = element('agent-edit-modal');
    const oauthModal = element('oauth-edit-modal');
    editModal.querySelectorAll = (selector) => selectBoxes(selector, editForm.boxes);
    oauthModal.querySelectorAll = (selector) => selectBoxes(selector, oauthForm.boxes);
    nodes['agent-edit-modal'] = editModal;
    nodes['oauth-edit-modal'] = oauthModal;
    nodes['oauth-clients'] = element('oauth-clients');
    const core = require(path.join(root, 'public/assets/js/settings-agents.js')).CORE;
    const readScopes = core.map((area) => area + ':read').concat(['health:read']);
    const tokenRoot = element('agent-tokens');
    tokenRoot.dataset = {
        admin: '1',
        areas: JSON.stringify(core),
        core: JSON.stringify(core),
        homelab: JSON.stringify(['sonarr']),
        guarded: JSON.stringify(['health', 'strava']),
        privileged: JSON.stringify(['agents', 'fs']),
    };
    nodes['agent-tokens'] = tokenRoot;
    const sandbox = {
        Promise,
        console,
        document: {
            body: { classList: classList() },
            getElementById: get,
            addEventListener(type, fn) {
                get('document').listeners[type] = fn;
            },
        },
        window: {},
        FormData: class {
            constructor(form) { this.form = form; }
            get(name) { return Object.prototype.hasOwnProperty.call(this.form.fields, name) ? this.form.fields[name] : null; }
        },
        navigator: { clipboard: { writeText: async () => {} } },
        setTimeout,
        location: { assign() {} },
    };
    sandbox.window = sandbox;
    sandbox.globalThis = sandbox;
    sandbox.window.LD = {
        api: {
            get: async (url) => {
                if (url === '/tokens') {
                    return {
                        tokens: [{
                            id: 7,
                            name: 'Read',
                            prefix: 'ld_read',
                            revoked: false,
                            scopes: readScopes,
                            expires_at: null,
                            last_transport: null,
                        }],
                    };
                }
                if (url === '/audit') return { events: [] };
                if (url === '/agent-prompt') return { prompt: '' };
                return {};
            },
            post: async (url, body) => {
                posts.push({ url, body });
                if (url === '/tokens') return { token: { token: 'ld_created' } };
                return { token: { scopes: body.scopes } };
            },
        },
        esc: (value) => String(value),
    };
    sandbox.window.DashboardEmpty = { html: () => '' };
    vm.runInNewContext(script, sandbox);
    await new Promise((resolve) => setImmediate(resolve));

    function chooseTodos(form) {
        const todos = form.boxes.access.find((item) => item.value === 'todos');
        todos.checked = true;
        todos.fire('change');
    }

    tokenRoot.listeners.click({
        target: {
            closest(selector) {
                return selector === '[data-edit]' ? { dataset: { edit: '7' } } : null;
            },
        },
    });
    assert.equal(editForm.boxes.access.find((item) => item.value === 'read').checked, true);
    assert.equal(box(editForm.boxes, 'health:read').checked, true);
    assert.equal(box(editForm.boxes, 'health:read').dataset.explicit, '0');
    chooseTodos(editForm);
    assert.equal(editForm.boxes.access.find((item) => item.value === 'read').checked, false);
    assert.equal(box(editForm.boxes, 'health:read').checked, false);
    editForm.elements.name.value = 'Read';
    await editForm.listeners.submit({ preventDefault() {}, target: editForm });
    assert.equal(JSON.stringify(posts.at(-1).body.scopes), JSON.stringify(['todos:read', 'todos:write']));

    nodes['oauth-clients'].listeners.click({
        target: {
            closest(selector) {
                if (selector !== '[data-oauth-edit]') return null;
                return {
                    dataset: {
                        oauthEdit: '4',
                        oauthName: 'Claude',
                        oauthLimited: '1',
                        oauthScopes: JSON.stringify(readScopes),
                    },
                };
            },
        },
    });
    assert.equal(oauthForm.boxes.access.find((item) => item.value === 'read').checked, true);
    assert.equal(box(oauthForm.boxes, 'health:read').checked, true);
    assert.equal(box(oauthForm.boxes, 'health:read').dataset.explicit, '0');
    chooseTodos(oauthForm);
    assert.equal(box(oauthForm.boxes, 'health:read').checked, false);
    oauthForm.elements.name.value = 'Claude';
    await oauthForm.listeners.submit({ preventDefault() {}, target: oauthForm });
    assert.equal(JSON.stringify(posts.at(-1).body.scopes), JSON.stringify(['todos:read', 'todos:write']));
});

test('broad presets keep health:read indicated and a narrow health:read token stays narrow', () => {
    const api = require(path.join(root, 'public/assets/js/settings-agents.js'));
    const areas = ['metrics', 'pages', 'todos'];
    const ignored = new Set(['health:read', 'health:write', 'strava:read', 'strava:write', 'agents:read', 'agents:write', 'sonarr:read']);
    const form = scopeForm('unit-edit');
    api.bindHealthRead(form);

    form.boxes.access.forEach((item) => { item.checked = item.value === 'all'; });
    api.reflectHealthRead(form);
    assert.equal(box(form.boxes, 'health:read').checked, true);
    assert.equal(box(form.boxes, 'health:read').disabled, true);

    form.boxes.access.forEach((item) => { item.checked = item.value === 'read'; });
    form.boxes.access.find((item) => item.value === 'read').fire('change');
    assert.equal(box(form.boxes, 'health:read').checked, true);
    assert.equal(box(form.boxes, 'health:read').disabled, true);
    let saved = api.scopesFromEdit(form);
    assert.equal(saved.includes('read'), true);
    assert.equal(saved.includes('health:read'), false);
    assert.equal(api.checksFor(['*'], areas, ignored).all, true);
    assert.equal(api.checksFor(saved, areas, ignored).all, false);

    form.boxes.access.forEach((item) => { item.checked = false; });
    form.boxes.access.find((item) => item.value === 'read').fire('change');
    box(form.boxes, 'health:read').checked = true;
    box(form.boxes, 'health:read').fire('change');
    saved = api.scopesFromEdit(form);
    assert.deepEqual(saved, ['health:read']);
    assert.equal(api.checksFor(saved, areas, ignored).all, false);
    assert.equal(api.checksFor(saved, areas, ignored).read, false);

    const core = api.CORE;
    api.restoreHealthRead(form, core.map((area) => area + ':read'), core);
    assert.equal(box(form.boxes, 'health:read').checked, true);
    api.restoreHealthRead(form, ['todos:read'], core);
    assert.equal(box(form.boxes, 'health:read').checked, false);
    assert.equal(box(form.boxes, 'health:read').disabled, false);
    assert.equal(api.healthReadGranted(['*'], core), true);
    assert.equal(api.healthReadGranted(['health:write'], core), true);
    assert.equal(api.healthReadGranted(['todos:read'], core), false);
    assert.equal(api.healthReadGranted(core.map((area) => area + ':write'), core), true);

    form.elements.access = { value: 'all', dataset: {}, addEventListener() {}, fire() {} };
    api.reflectHealthRead(form);
    assert.equal(box(form.boxes, 'health:read').checked, true);
    form.elements.access.value = 'reddit';
    api.reflectHealthRead(form);
    assert.equal(box(form.boxes, 'health:read').disabled, false);
});

test('filesystem scopes stay outside the read and write presets', () => {
    const api = require(path.join(root, 'public/assets/js/settings-agents.js'));
    const areas = ['metrics', 'pages', 'todos'];
    const reads = areas.map((area) => area + ':read');
    assert.equal(api.checksFor(reads.concat(['fs:write', 'agents:read']), areas, new Set()).read, true);
    assert.equal(api.checksFor(['*', 'fs:read', 'fs:write'], areas, new Set()).all, true);
    const form = scopeForm('fs-edit');
    box(form.boxes, 'fs:write').checked = true;
    box(form.boxes, 'agents:write').checked = true;
    assert.deepEqual(api.scopesFromEdit(form), ['agents:write', 'fs:write']);
});
