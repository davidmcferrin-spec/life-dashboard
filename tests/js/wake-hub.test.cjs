'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const root = path.join(__dirname, '..', '..');
const script = fs.readFileSync(path.join(root, 'public/assets/js/wake-hub.js'), 'utf8');

function load() {
    const sandbox = { console };
    sandbox.globalThis = sandbox;
    vm.runInNewContext(script, sandbox);
    return sandbox.WakeHubCard;
}

test('destructive power needs an explicit confirm', () => {
    const card = load();
    for (const action of ['off', 'cycle', 'reboot', 'shutdown']) {
        assert.equal(card.destructive(action), true, action);
        const packed = card.powerBody(4, action, false);
        assert.equal(packed.body.confirm, false);
        assert.equal(packed.body.action, action);
    }
    const sent = card.powerBody(4, 'off', true, 'pdu');
    assert.equal(sent.body.confirm, true);
    assert.equal(sent.body.method, 'pdu');
    const on = card.powerBody(4, 'on', false);
    assert.equal(on.body.confirm, false);
    assert.equal(card.destructive('on'), false);
});

test('confirm copy names the machine and the action', () => {
    const card = load();
    assert.match(card.confirmCopy('Office', 'off'), /Turn off Office/);
    assert.match(card.confirmCopy('Office', 'shutdown'), /Turn off Office/);
    assert.match(card.confirmCopy('Office', 'cycle'), /Power-cycle Office/);
    assert.match(card.confirmCopy('Office', 'reboot'), /Reboot Office/);
    assert.match(card.confirmCopy('', 'off'), /this machine/);
});

test('each hub type gets the actions that type accepts', () => {
    const card = load();
    assert.equal(card.canWake('device'), true);
    assert.equal(card.canWake('roku'), false);
    assert.equal(card.actionsFor('roku').map((item) => item.action).join(','), 'on,off');
    assert.equal(card.actionsFor('samsung').map((item) => item.action).join(','), 'on,off');
    assert.equal(card.actionsFor('android_tv').map((item) => item.action).join(','), 'on,off');
    assert.equal(card.isTv('samsung'), true);
    assert.equal(card.remoteOffKey('roku', 'Power'), true);
    assert.equal(card.remoteOffKey('roku', 'Home'), false);
    assert.equal(card.remoteOffKey('samsung', 'KEY_POWER'), true);
    assert.equal(card.remoteOffKey('samsung', 'KEY_POWEROFF'), true);
    assert.equal(card.remoteOffKey('android_tv', 'Sleep'), true);
    assert.equal(card.actionsFor('plug').map((item) => item.action).join(','), 'on,off,cycle');
    assert.equal(card.actionsFor('outlet').map((item) => item.action).join(','), 'on,off,cycle');
    assert.equal(card.actionsFor('pdu').length, 0);
    assert.equal(card.actionsFor('amt').some((item) => item.action === 'shutdown'), true);
});

test('errors name an unconfigured or unreachable hub', () => {
    const card = load();
    assert.match(card.errorText({ code: 'wakehub_unconfigured', error: 'Wake Hub is not configured.' }), /not configured/);
    assert.match(card.errorText({ code: 'wakehub_unreachable', error: 'Wake Hub is unreachable at http://hub.lan:9000.' }), /unreachable/);
    assert.match(card.errorText({ code: 'wakehub_unauthorized', error: 'Wake Hub rejected the token.' }), /rejected the token/);
    assert.match(card.errorText({ code: 'confirmation_required', error: 'off can turn a machine off or cycle its power. Set confirm to true to send it.' }), /Set confirm to true/);
    assert.equal(card.errorText({ code: 'wakehub_update', error: 'Update Wake Hub to use this.' }), 'Update Wake Hub to use this.');
    assert.equal(script.includes('window.confirm'), false);
    assert.equal(script.includes('AppModal'), true);
    assert.equal(script.includes('Bearer'), false);
    assert.equal(script.includes('<svg'), false);
});

test('plug watts and the power log window follow the hub', () => {
    const card = load();
    assert.equal(card.wattsText(12.5), '12.5 W');
    assert.equal(card.wattsText(12), '12 W');
    assert.equal(card.wattsText(0), '0 W');
    assert.equal(card.wattsText(null), '');
    const face = card.plugFace({
        result: { on: true, power_w: 12.5, firmware: '1.2.3', firmware_status: 'reported' }
    });
    assert.equal(face.watts, '12.5 W');
    assert.equal(face.reach, 'On');
    assert.equal(face.firmware, 'Firmware 1.2.3');
    const aged = card.plugFace({
        result: { power_w: 12.5, power_w_at: '2026-11-30T03:00:00Z' }
    });
    assert.equal(aged.age, 'as of 2026-11-30 03:00:00 UTC');
    assert.equal(card.wattsAge('2026-11-30T03:00:00+00:00', true), 'last read failed · as of 2026-11-30 03:00:00 UTC');
    assert.equal(card.wattsAge('', true), 'last read failed');
    assert.equal(card.firmwareText({ firmware_status: 'missing' }), 'Firmware not reported');
    assert.equal(card.firmwareText({ firmware_status: '' }), '');
    assert.equal(card.plugFace({ result: { on: false, power_w: null } }).watts, '');

    const now = new Date('2026-11-30T03:00:00Z');
    const day = card.powerLogQuery('day', now);
    assert.equal(day.since, '2026-11-29T03:00:00Z');
    assert.equal(day.until, '2026-11-30T03:00:00Z');
    assert.equal(day.limit, 2000);
    assert.equal(day.offset, 0);
    assert.equal(day.newest, true);
    const week = card.powerLogQuery('week', now);
    assert.equal(week.since, '2026-11-23T03:00:00Z');
    assert.equal(week.limit, 2000);
    const quarter = card.powerLogQuery('quarter', now);
    assert.equal(quarter.limit, 2000);
    assert.equal(quarter.since, '2026-09-01T03:00:00Z');
    const older = card.powerLogQuery('older', now);
    assert.equal(older.since, '2000-01-01T00:00:00Z');
    assert.equal(older.until, '2026-09-01T03:00:00Z');
    const custom = card.powerLogQuery('custom', now, { since: '2026-11-01T00:00:00Z', until: '2026-11-02T00:00:00Z' });
    assert.equal(custom.since, '2026-11-01T00:00:00Z');
    assert.equal(custom.until, '2026-11-02T00:00:00Z');

    const query = card.encodeQuery(day);
    assert.match(query, /since=/);
    assert.match(query, /until=/);
    assert.match(query, /limit=2000/);
    assert.match(query, /offset=0/);
    assert.match(query, /newest=true/);
    assert.equal(query.includes('newest=1'), false);
    assert.equal(card.logPageContinues({ points: new Array(2000), rollups: [], has_more: true }, 2000, 0), true);
    assert.equal(card.logPageContinues({ points: new Array(12), rollups: [], has_more: false }, 2000, 0), false);
    assert.equal(card.logPageContinues({ points: new Array(2000), rollups: [], points_total: 2500, rollups_total: 0 }, 2000, 0), true);
    assert.equal(card.logPageContinues({ points: new Array(500), rollups: [], points_total: 500, rollups_total: 0 }, 2000, 0), false);
    assert.equal(card.logPageContinues({ points: new Array(10), rollups: [] }, 2000, 0), false);

    const buckets = card.chartBuckets([
        { at: '2026-11-29T00:00:00Z', mean_w: 10, high_w: 12 },
        { at: '2026-11-29T00:05:00Z', mean_w: 30, high_w: 30 }
    ], 1);
    assert.equal(buckets.length, 1);
    assert.equal(buckets[0].mean_w, 20);
    assert.equal(buckets[0].high_w, 30);
    assert.equal(card.rollupLine({
        hours: 3,
        rollups: [{ at: '2020-01-01T00:00:00Z', mean_w: 40, high_w: 40, hours: 3 }]
    }), '3 h mean 40 W · high 40 W');
    assert.equal(card.logHeaderAge({
        power_w: 12.5,
        power_w_at: '2026-11-30T03:00:00Z',
        powerFailed: true
    }), 'last read failed · as of 2026-11-30 03:00:00 UTC');
});

function loadPage() {
    const calls = [];
    const sandbox = {
        console,
        document: {
            readyState: 'complete',
            querySelectorAll() { return []; },
            addEventListener() {},
            getElementById() { return null; },
        },
        fetch(url) {
            calls.push(String(url));
            return Promise.resolve({
                ok: true,
                json: async () => ({ points: [], rollups: [], has_more: false }),
            });
        },
    };
    sandbox.globalThis = sandbox;
    vm.runInNewContext(script, sandbox);
    return { card: sandbox.WakeHubCard, calls };
}

test('salvo buttons run the hub slug and ask before power-off', async () => {
    const card = load();
    assert.equal(card.salvoNeedsConfirm({ steps: [{ action: 'wake' }, { action: 'on' }] }), false);
    assert.equal(card.salvoNeedsConfirm({ steps: [{ action: 'off' }] }), true);
    assert.equal(card.salvoNeedsConfirm({ steps: [{ action: 'cycle' }] }), true);
    assert.equal(card.salvoNeedsConfirm({ steps: [{ action: 'shutdown' }] }), true);
    assert.equal(card.salvoRunPath('evening'), '/api/v1/wakehub/salvos/evening/run');
    assert.equal(card.salvoEditUrl('http://hub.lan:9000/'), 'http://hub.lan:9000#/salvos');
    assert.equal(card.salvoEditUrl('http://user:secret@hub.lan:9000'), '');

    const calls = [];
    const status = { textContent: '' };
    const row = { hidden: true, innerHTML: '' };
    const list = { innerHTML: '' };
    const host = {
        querySelector(sel) {
            if (sel === '[data-wake-status]') return status;
            if (sel === '[data-wake-salvos]') return row;
            if (sel === '[data-wake-list]') return list;
            return null;
        },
    };
    const button = {
        dataset: { salvo: 'evening', name: 'Evening', ask: '1', busy: '' },
        disabled: false,
        isConnected: true,
        closest(sel) {
            if (sel === '[data-salvo]') return button;
            if (sel === '[data-wake-hub]') return host;
            return null;
        },
    };
    let click = null;
    let asked = 0;
    const sandbox = {
        console,
        document: {
            readyState: 'complete',
            hidden: true,
            querySelectorAll() { return [host]; },
            addEventListener(type, fn) { if (type === 'click') click = fn; },
            getElementById() { return { innerHTML: '' }; },
        },
        fetch(url, options) {
            calls.push({
                url: String(url),
                method: (options && options.method) || 'GET',
                body: options && options.body,
            });
            const path = String(url);
            const payload = path.endsWith('/salvos')
                ? { salvos: [{ slug: 'evening', name: 'Evening', steps: [{ action: 'off' }] }], hub_url: 'http://hub.lan:9000' }
                : { devices: [] };
            return Promise.resolve({ ok: true, json: async () => payload });
        },
        setInterval() { return 1; },
        AppModal: { confirm() { asked += 1; return Promise.resolve(false); } },
    };
    sandbox.globalThis = sandbox;
    vm.runInNewContext(script, sandbox);
    assert.equal(typeof click, 'function');
    await new Promise((resolve) => setImmediate(resolve));
    assert.equal(row.hidden, false);
    assert.match(row.innerHTML, /data-salvo="evening"/);
    assert.match(row.innerHTML, /data-ask="1"/);
    assert.match(row.innerHTML, /http:\/\/hub\.lan:9000#\/salvos/);
    await click({ target: button });
    assert.equal(asked, 1);
    assert.equal(calls.some((call) => call.method === 'POST'), false);
    assert.equal(status.textContent, 'Not sent.');

    sandbox.AppModal.confirm = () => {
        asked += 1;
        return Promise.resolve(true);
    };
    calls.length = 0;
    sandbox.fetch = (url, options) => {
        calls.push({
            url: String(url),
            method: (options && options.method) || 'GET',
            body: options && options.body,
        });
        return Promise.resolve({
            ok: true,
            json: async () => ({ results: [{ name: 'Lamp', action: 'off', ok: false, detail: 'plug refused' }] }),
        });
    };
    await click({ target: button });
    const run = calls.find((call) => call.method === 'POST');
    assert.equal(run.url, '/api/v1/wakehub/salvos/evening/run');
    assert.equal(JSON.parse(run.body).confirm, true);
    assert.match(status.textContent, /Lamp off failed: plug refused/);
});

test('readLog fetches the newest page for history and more', async () => {
    const { card, calls } = loadPage();
    assert.equal(typeof card.readLog, 'function');
    const now = new Date('2026-11-30T03:00:00Z');
    for (const range of ['day', 'week', 'quarter', 'older']) {
        const firstQuery = card.powerLogQuery(range, now);
        await card.readLog('plug:2', firstQuery);
        const first = calls[calls.length - 1];
        assert.match(first, /\/power-log\?/);
        assert.match(first, /newest=true/);
        assert.match(first, /offset=0/);
        assert.match(first, /limit=2000/);
        assert.match(first, new RegExp('since=' + encodeURIComponent(firstQuery.since)));
        assert.match(first, new RegExp('until=' + encodeURIComponent(firstQuery.until)));
        assert.equal(first.includes('newest=1'), false);
        const moreQuery = card.nextLogQuery(firstQuery);
        await card.readLog('plug:2', moreQuery);
        const more = calls[calls.length - 1];
        assert.equal(moreQuery.since, firstQuery.since);
        assert.equal(moreQuery.until, firstQuery.until);
        assert.equal(moreQuery.limit, firstQuery.limit);
        assert.equal(moreQuery.offset, firstQuery.offset + firstQuery.limit);
        assert.match(more, /newest=true/);
        assert.match(more, /offset=2000/);
        assert.equal(more.includes('newest=1'), false);
    }
});

test('a Pill that only reads probes has no output to switch', () => {
    const card = load();
    assert.equal(card.plugFace({ result: { on: false, controllable: false } }).output, false);
    assert.equal(card.plugFace({ result: { on: false } }).output, true);
});

test('a light channel offers what it can do and sends only what changed', () => {
    const card = load();
    const [rgbw, cct] = card.lightChannels({ channels: [
        { component: 'rgbw', id: 0, on: true, brightness: 40, rgb: [255, 0, 16], white: 5 },
        { component: 'cct', id: 1, ct: 3000, ct_range: null },
        { component: 'switch', id: 0 },
    ] });
    assert.equal(card.lightLabel(rgbw), 'Color 1');
    assert.equal(card.lightControls(rgbw).map((one) => one.key).join(','), 'rgb,brightness,white');
    assert.equal(card.lightControls(rgbw)[0].value, '#ff0010');
    assert.equal(card.lightControls(cct).map((one) => one.key).join(','), 'brightness,ct');
    assert.equal(JSON.stringify(card.lightBody(rgbw, 'rgb', '#0a0b0c')), '{"action":"set","confirm":false,"component":"rgbw","channel":0,"rgb":[10,11,12]}');
    assert.equal(card.lightBody(cct, 'ct', '4200').ct, 4200);
    assert.equal(card.lightChannels({}).length, 0);
});

test('app icons stay on the dashboard and reject a bad payload', () => {
    const card = load();
    const png = 'data:image/png;base64,iVBORw0KGgo=';
    assert.equal(card.iconSrc({ content_type: 'image/png', size: 12, data_base64: 'iVBORw0KGgo=' }), png);
    assert.equal(card.iconSrc({ content_type: 'text/html', size: 12, data_base64: 'abc' }), '');
    assert.equal(card.iconSrc({ content_type: 'image/png', size: 300000, data_base64: 'abc' }), '');
    assert.equal(card.nowApp({ app: { id: '12', name: 'News' } }), 'News');
    assert.equal(card.infoLine({ model: 'Q80', android_version: '12', manufacturer: 'Samsung' }), 'Q80 · 12 · Samsung');
    assert.equal(script.includes('textContent'), true);
    assert.equal(/innerHTML\s*=\s*[^;]*app\.name/.test(script), false);
    assert.equal(script.includes('data-wake-remote'), true);
    assert.equal(script.includes('data-wake-error'), true);
});

test('the remote drawer shows tune for Roku, Android TV, and Samsung', () => {
    const { document } = fakeDom();
    const sandbox = {
        console,
        document,
        fetch: async () => ({ ok: true, json: async () => ({}) }),
    };
    sandbox.globalThis = sandbox;
    vm.runInNewContext(script, sandbox);
    const card = sandbox.WakeHubCard;
    const host = document.createElement('div');
    host.setAttribute('data-wake-hub', '');
    host.setAttribute('data-wake-remote', '');
    const status = document.createElement('p');
    status.setAttribute('data-wake-status', '');
    const list = document.createElement('ul');
    list.setAttribute('data-wake-list', '');
    host.appendChild(status);
    host.appendChild(list);
    document.body.appendChild(host);
    const devices = [
        { id: 'roku:6', type: 'roku', name: 'Den', enabled: true, reachable: true },
        { id: 'samsung:2', type: 'samsung', name: 'Living', enabled: true, reachable: true },
        { id: 'android_tv:3', type: 'android_tv', name: 'Office', enabled: true, reachable: true },
    ];
    card.listed.set(host, devices);
    card.paint(host, devices, '3 devices');
    card.openDrawers.set(host, new Set(['roku:6', 'samsung:2', 'android_tv:3']));
    card.paint(host, devices, '3 devices');
    assert.ok(host.querySelector('[data-remote-tune="roku:6"]'));
    assert.ok(host.querySelector('[data-remote-tune="samsung:2"]'));
    assert.ok(host.querySelector('[data-remote-tune="android_tv:3"]'));
    // Each remote has only what its TV can do.
    assert.ok(host.querySelector('[data-remote-install="roku:6"]'));
    assert.ok(host.querySelector('[data-remote-text="android_tv:3"]'));
    assert.equal(host.querySelector('[data-remote-install="android_tv:3"]'), null);
    assert.equal(host.querySelector('[data-remote-text="samsung:2"]'), null);
    host.querySelectorAll('.wake-remote-form').forEach((form) => {
        form.querySelectorAll('label').forEach((label) => {
            assert.notEqual(label.querySelector('span').textContent, '');
            assert.equal(label.querySelector('input').className, 'input');
        });
    });
    host.querySelectorAll('[data-remote-key]').forEach((key) => assert.notEqual(key.getAttribute('aria-label'), null));
    for (const [kind, keys] of Object.entries(card.remotes)) {
        assert.equal(card.remoteOffKey(kind, keys.power), true, kind);
    }
    assert.equal(card.kindLabel('android_tv'), 'Android TV');
});

test('a tune error stays on the page alert line', () => {
    const card = fs.readFileSync(path.join(root, 'templates/partials/wake-hub-card.php'), 'utf8');
    assert.match(card, /id="wake-error"[^>]*role="alert"/);
    assert.match(card, /data-wake-error-dismiss[^>]*aria-label="Dismiss"/);
    assert.match(card, /lucide\/x\.svg/);
    assert.equal(script.includes('data-wake-error'), true);
    assert.equal(script.includes('data-wake-error-dismiss'), true);
});

function wakeAlertHost(document) {
    const host = document.createElement('div');
    host.setAttribute('data-wake-hub', '');
    host.setAttribute('data-wake-remote', '');
    const status = document.createElement('p');
    status.setAttribute('data-wake-status', '');
    const line = document.createElement('div');
    line.className = 'ld-error hidden';
    line.setAttribute('id', 'wake-error');
    line.setAttribute('role', 'alert');
    line.setAttribute('data-wake-error', '');
    line.hidden = true;
    const text = document.createElement('span');
    text.setAttribute('data-wake-error-text', '');
    const dismiss = document.createElement('button');
    dismiss.setAttribute('data-wake-error-dismiss', '');
    dismiss.setAttribute('aria-label', 'Dismiss');
    line.appendChild(text);
    line.appendChild(dismiss);
    const list = document.createElement('ul');
    list.setAttribute('data-wake-list', '');
    host.appendChild(status);
    host.appendChild(line);
    host.appendChild(list);
    document.body.appendChild(host);
    return host;
}

test('the Wake alert can be dismissed, cleared by that device, and survives a repaint', () => {
    const { document } = fakeDom();
    const sandbox = {
        console,
        document,
        fetch: async () => ({ ok: true, json: async () => ({}) }),
    };
    sandbox.globalThis = sandbox;
    vm.runInNewContext(script, sandbox);
    const card = sandbox.WakeHubCard;
    const host = wakeAlertHost(document);
    const line = host.querySelector('[data-wake-error]');
    const text = host.querySelector('[data-wake-error-text]');
    const devices = [
        { id: 'roku:6', type: 'roku', name: 'Den', enabled: true, reachable: true },
        { id: 'roku:7', type: 'roku', name: 'Office', enabled: true, reachable: true },
    ];
    card.listed.set(host, devices);
    card.paint(host, devices, '2 devices');

    card.showWakeError(new Error('This device cannot tune channels'), 'roku:6');
    assert.equal(line.hidden, false);
    assert.equal(text.textContent, 'This device cannot tune channels');
    card.dismissWakeError();
    assert.equal(line.hidden, true);
    assert.equal(text.textContent, '');

    card.showWakeError(new Error('This device cannot tune channels'), 'roku:6');
    card.clearWakeError('roku:6');
    assert.equal(line.hidden, true);

    card.showWakeError(new Error('This device cannot tune channels'), 'roku:6');
    card.clearWakeError('roku:7');
    assert.equal(line.hidden, false);
    assert.equal(text.textContent, 'This device cannot tune channels');

    const drawer = host.querySelector('[data-wake-drawer="roku:6"]');
    drawer.hidden = false;
    card.openDrawers.set(host, new Set(['roku:6']));
    drawer.replaceChildren();
    const form = document.createElement('form');
    form.dataset.remoteText = 'roku:6';
    const input = document.createElement('input');
    input.name = 'text';
    input.value = 'keep me';
    form.appendChild(input);
    drawer.appendChild(form);
    card.dismissWakeError();
    card.paint(host, devices, '2 devices');
    const again = host.querySelector('[data-wake-drawer="roku:6"]');
    assert.equal(again.hidden, false);
    assert.equal(again.querySelector('input').value, 'keep me');
    assert.equal(line.hidden, true);
    assert.equal(host.querySelector('[data-wake-error]'), line);
});

function fakeDom() {
    function El(tag) {
        this.tagName = String(tag).toUpperCase();
        this.children = [];
        this.childNodes = this.children;
        this.attrs = {};
        this.dataset = {};
        this.style = {};
        this.hidden = false;
        this.parentNode = null;
        this.className = '';
        this.textContent = '';
        this.value = '';
        this.name = '';
        this.type = '';
        this.listeners = {};
    }
    El.prototype.setAttribute = function (name, value) {
        this.attrs[name] = String(value);
        if (name.indexOf('data-') === 0) {
            const key = name.slice(5).replace(/-([a-z])/g, (_, c) => c.toUpperCase());
            this.dataset[key] = String(value);
        }
    };
    El.prototype.getAttribute = function (name) {
        return this.attrs[name] == null ? null : this.attrs[name];
    };
    El.prototype.hasAttribute = function (name) {
        return Object.prototype.hasOwnProperty.call(this.attrs, name);
    };
    El.prototype.appendChild = function (child) {
        child.parentNode = this;
        this.children.push(child);
        return child;
    };
    El.prototype.removeChild = function (child) {
        this.children = this.children.filter((one) => one !== child);
        this.childNodes = this.children;
        child.parentNode = null;
        return child;
    };
    El.prototype.replaceChild = function (next, prev) {
        const at = this.children.indexOf(prev);
        if (at >= 0) {
            next.parentNode = this;
            prev.parentNode = null;
            this.children[at] = next;
            this.childNodes = this.children;
        }
        return prev;
    };
    El.prototype.replaceChildren = function () {
        this.children.forEach((child) => { child.parentNode = null; });
        this.children = [];
        this.childNodes = this.children;
    };
    El.prototype.querySelector = function (sel) {
        return this.querySelectorAll(sel)[0] || null;
    };
    El.prototype.querySelectorAll = function (sel) {
        const out = [];
        const walk = (node) => {
            node.children.forEach((child) => {
                if (matches(child, sel)) {
                    out.push(child);
                }
                walk(child);
            });
        };
        walk(this);
        return out;
    };
    El.prototype.focus = function () {
        document.activeElement = this;
    };
    function matches(node, sel) {
        const attr = sel.match(/^\[([^=\]]+)(?:="([^"]*)")?\]$/);
        if (attr) {
            const name = attr[1];
            if (name.indexOf('data-') === 0) {
                const key = name.slice(5).replace(/-([a-z])/g, (_, c) => c.toUpperCase());
                if (attr[2] == null) {
                    return node.dataset[key] != null || node.hasAttribute(name);
                }
                return String(node.dataset[key] || node.getAttribute(name) || '') === attr[2];
            }
            return attr[2] == null ? node.hasAttribute(name) : node.getAttribute(name) === attr[2];
        }
        if (sel.charAt(0) === '.') {
            return (' ' + node.className + ' ').indexOf(' ' + sel.slice(1) + ' ') >= 0;
        }
        return node.tagName === sel.toUpperCase();
    }
    function parse(html, parent) {
        const re = /<(\/)?([a-z0-9]+)([^>]*)>/gi;
        let match;
        const stack = [parent];
        let last = 0;
        while ((match = re.exec(html))) {
            const text = html.slice(last, match.index);
            if (text && stack[stack.length - 1]) {
                stack[stack.length - 1].textContent += text;
            }
            last = re.lastIndex;
            if (match[1]) {
                stack.pop();
                continue;
            }
            const node = new El(match[2]);
            const attrs = match[3] || '';
            attrs.replace(/([a-z0-9:-]+)(?:="([^"]*)")?/gi, (_, name, value) => {
                if (name === 'class') {
                    node.className = value || '';
                } else if (name === 'hidden') {
                    node.hidden = true;
                    node.setAttribute('hidden', '');
                } else if (value != null) {
                    node.setAttribute(name, value);
                }
                return '';
            });
            stack[stack.length - 1].appendChild(node);
            if (!/^(input|br|img)$/i.test(match[2]) && !/\/>$/.test(match[0])) {
                stack.push(node);
            }
        }
    }
    const document = {
        readyState: 'complete',
        activeElement: null,
        body: null,
        createElement: (tag) => new El(tag),
        getElementById: () => null,
        querySelector: (sel) => document.body.querySelector(sel),
        querySelectorAll: (sel) => document.body.querySelectorAll(sel),
        addEventListener: () => {},
    };
    document.body = new El('body');
    Object.defineProperty(El.prototype, 'innerHTML', {
        set(html) {
            this.replaceChildren();
            parse(String(html), this);
        },
        get() {
            return '';
        },
    });
    return { document, El };
}

test('an open remote drawer keeps typed text and focus across a background refresh', () => {
    const { document } = fakeDom();
    const sandbox = {
        console,
        document,
        fetch: async () => ({ ok: true, json: async () => ({}) }),
    };
    sandbox.globalThis = sandbox;
    vm.runInNewContext(script, sandbox);
    const card = sandbox.WakeHubCard;
    const host = document.createElement('div');
    host.setAttribute('data-wake-hub', '');
    host.setAttribute('data-wake-remote', '');
    const status = document.createElement('p');
    status.setAttribute('data-wake-status', '');
    const list = document.createElement('ul');
    list.setAttribute('data-wake-list', '');
    host.appendChild(status);
    host.appendChild(list);
    document.body.appendChild(host);
    const devices = [{ id: 'roku:6', type: 'roku', name: 'Den', enabled: true, reachable: true }];
    card.listed.set(host, devices);
    card.paint(host, devices, '1 device');
    const drawer = host.querySelector('[data-wake-drawer="roku:6"]');
    drawer.hidden = false;
    card.openDrawers.set(host, new Set(['roku:6']));
    drawer.replaceChildren();
    const form = document.createElement('form');
    form.dataset.remoteText = 'roku:6';
    const input = document.createElement('input');
    input.name = 'text';
    input.value = 'hello there';
    form.appendChild(input);
    drawer.appendChild(form);
    input.focus();
    card.paint(host, devices, '1 device');
    const again = host.querySelector('[data-wake-drawer="roku:6"]');
    const kept = again.querySelector('input');
    assert.equal(again.hidden, false);
    assert.equal(kept.value, 'hello there');
    assert.equal(document.activeElement, kept);
});
