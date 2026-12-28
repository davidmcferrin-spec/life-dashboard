'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const root = path.join(__dirname, '..', '..');
const script = fs.readFileSync(path.join(root, 'public/assets/js/health.js'), 'utf8');

function boot() {
    const ids = [
        'health-app', 'health-error', 'health-hero', 'health-source', 'health-workouts',
        'health-meals', 'health-bp', 'health-meds', 'health-appts', 'health-setup',
        'health-steps', 'health-sleep', 'health-hr', 'health-weight', 'health-strava',
        'health-metrics', 'health-mindfulness', 'health-days', 'health-day-modal',
        'health-day-title', 'health-day-asof', 'health-day-body',
        'health-range', 'health-sync', 'health-workout-form', 'health-meal-form',
        'health-bp-form', 'health-med-form', 'health-appt-form', 'health-body-form',
    ];
    const nodes = {};
    ids.forEach((id) => {
        nodes[id] = {
            textContent: '',
            innerHTML: '',
            hidden: false,
            value: '',
            checked: false,
            classList: { add() {}, remove() {}, contains() { return false; } },
            addEventListener() {},
            reset() {},
            querySelector() { return null; },
            querySelectorAll() { return []; },
            setAttribute() {},
        };
    });
    const document = {
        body: { classList: { add() {}, remove() {} } },
        activeElement: null,
        getElementById(id) { return nodes[id] || null; },
        querySelector() { return null; },
    };
    const sandbox = {
        document,
        FormData: function () { this.get = function () { return ''; }; },
        window: {
            LD: {
                esc: (value) => String(value == null ? '' : value),
                api: {
                    get() { return Promise.resolve({}); },
                    post() { return Promise.resolve({}); },
                },
            },
        },
    };
    sandbox.window.document = document;
    vm.runInNewContext(script, sandbox);
    return { nodes, page: sandbox.window.HealthPage };
}

test('health numbers use grouping, sleep hours, and unit prefs', () => {
    const { page } = boot();
    const lb = { weight: 'lb', distance: 'mi' };
    const kg = { weight: 'kg', distance: 'km' };
    assert.equal(page.formatMetric('steps', 12345, 'count', lb), '12,345');
    assert.equal(page.formatMetric('sleep', 452, 'min', lb), '7 h 32 min');
    assert.equal(page.formatMetric('body', 180, 'lb', lb), '180.0 lb');
    assert.equal(page.formatMetric('body', 180, 'lb', kg), '81.6 kg');
    assert.equal(page.formatMetric('distance', 1609.344, 'm', lb), '1.00 mi');
    assert.equal(page.formatMetric('distance', 1609.344, 'm', kg), '1.61 km');
    assert.equal(page.formatMetric('elevation', 100, 'm', lb), '328 ft');
    assert.equal(page.formatMetric('elevation', 100, 'm', kg), '100 m');
    assert.equal(page.formatMetric('hydration', 1500, 'ml', lb), '1.50 L');
    assert.equal(page.dayLabel('2026-12-08', '2026-12-08'), 'Today');
});

test('latest stats group into body, heart, activity, sleep, and nutrition', () => {
    const { page } = boot();
    const groups = page.groupMetrics([
        { metric: 'body', value: 180, unit: 'lb', day: '2026-12-08' },
        { metric: 'resting_hr', value: 55, unit: 'bpm', day: '2026-12-08' },
        { metric: 'steps', value: 7000, unit: 'count', day: '2026-12-08' },
        { metric: 'sleep', value: 480, unit: 'min', day: '2026-12-08' },
        { metric: 'hydration', value: 750, unit: 'ml', day: '2026-12-08' },
        { metric: 'bp_sys', value: 118, unit: 'mmHg', day: '2026-12-08' },
        { metric: 'bp_dia', value: 76, unit: 'mmHg', day: '2026-12-08' },
    ]);
    assert.equal(groups.map((group) => group.name).join('|'), 'Body|Heart and vitals|Activity|Sleep|Nutrition and hydration');
    const heart = groups.find((group) => group.name === 'Heart and vitals');
    assert.equal(heart.items.some((item) => item.text === '118/76 mmHg'), true);
});

function bootModal(getImpl) {
    const listeners = {};
    function node(id) {
        const handlers = {};
        const el = {
            id,
            textContent: '',
            innerHTML: '',
            hidden: false,
            value: '',
            checked: false,
            disabled: false,
            offsetParent: {},
            classList: {
                names: new Set(id === 'health-day-modal' ? ['hidden'] : []),
                add(name) { this.names.add(name); },
                remove(name) { this.names.delete(name); },
                contains(name) { return this.names.has(name); },
            },
            addEventListener(type, fn) {
                handlers[type] = handlers[type] || [];
                handlers[type].push(fn);
            },
            dispatch(type, event) {
                (handlers[type] || []).forEach((fn) => fn(event));
            },
            reset() {},
            querySelector(sel) {
                if (sel === '[data-close].app-modal-close' || sel === 'button') return nodes.close;
                if (sel === '.health-day-list') return null;
                return null;
            },
            querySelectorAll() { return [nodes.asof, nodes.close]; },
            setAttribute() {},
            focus() { document.activeElement = el; },
            closest(sel) {
                if (sel === '[data-close]' && (id === 'close' || id === 'backdrop')) return el;
                if (sel === '[data-day]') return null;
                return null;
            },
            getAttribute() { return null; },
        };
        el._handlers = handlers;
        return el;
    }
    const ids = [
        'health-app', 'health-error', 'health-hero', 'health-source', 'health-workouts',
        'health-meals', 'health-bp', 'health-meds', 'health-appts', 'health-setup',
        'health-steps', 'health-sleep', 'health-hr', 'health-weight', 'health-strava',
        'health-metrics', 'health-mindfulness', 'health-days', 'health-day-modal',
        'health-day-title', 'health-day-asof', 'health-day-body',
        'health-range', 'health-sync', 'health-workout-form', 'health-meal-form',
        'health-bp-form', 'health-med-form', 'health-appt-form', 'health-body-form',
    ];
    const nodes = {};
    ids.forEach((id) => { nodes[id] = node(id); });
    nodes.close = node('close');
    nodes.backdrop = node('backdrop');
    nodes.asof = nodes['health-day-asof'];
    nodes.trigger = node('trigger');
    const document = {
        body: { classList: { add() {}, remove() {} } },
        activeElement: nodes.trigger,
        getElementById(id) { return nodes[id] || null; },
        querySelector() { return null; },
    };
    const sandbox = {
        document,
        FormData: function () { this.get = function () { return ''; }; },
        window: {
            LD: {
                esc: (value) => String(value == null ? '' : value),
                api: {
                    get: getImpl,
                    post() { return Promise.resolve({}); },
                },
            },
        },
    };
    sandbox.window.document = document;
    vm.runInNewContext(script, sandbox);
    return { nodes, document, page: sandbox.window.HealthPage };
}

test('day modal open, as-of toggle, escape, and backdrop keep focus', async () => {
    const pending = [];
    const { nodes, document, page } = bootModal((path) => {
        if (String(path).indexOf('/health/day/') !== 0) return Promise.resolve({});
        return new Promise((resolve) => {
            pending.push({ path, resolve });
        });
    });
    const opened = page.openDayModal('2026-12-08');
    assert.equal(document.activeElement, nodes.trigger);
    pending.shift().resolve({ today: '2026-12-08', recorded: [{ metric: 'steps', value: 6400, unit: 'count', day: '2026-12-08' }], as_of: [] });
    await opened;
    assert.equal(document.activeElement, nodes.close);
    assert.match(nodes['health-day-body'].innerHTML, /6,400/);

    nodes.asof.checked = true;
    nodes.asof.focus();
    nodes['health-day-modal'].dispatch('change', { target: nodes.asof });
    nodes.asof.dispatch('change', {});
    const stale = pending.shift();
    nodes.asof.checked = false;
    nodes.asof.dispatch('change', {});
    const fresh = pending.shift();
    fresh.resolve({ today: '2026-12-08', recorded: [{ metric: 'steps', value: 1000, unit: 'count', day: '2026-12-08' }], as_of: [] });
    await Promise.resolve();
    stale.resolve({ today: '2026-12-08', recorded: [{ metric: 'steps', value: 9999, unit: 'count', day: '2026-12-08' }], as_of: [{ metric: 'hrv', value: 40, unit: 'ms', day: '2026-12-07' }] });
    await Promise.resolve();
    await Promise.resolve();
    assert.equal(document.activeElement, nodes.asof);
    assert.match(nodes['health-day-body'].innerHTML, /1,000/);
    assert.doesNotMatch(nodes['health-day-body'].innerHTML, /9,999/);

    nodes['health-day-modal'].dispatch('keydown', { key: 'Escape', preventDefault() {} });
    assert.equal(nodes['health-day-modal'].classList.contains('hidden'), true);
    assert.equal(document.activeElement, nodes.trigger);

    const reopen = page.openDayModal('2026-12-08');
    pending.shift().resolve({ today: '2026-12-08', recorded: [], as_of: [] });
    await reopen;
    nodes['health-day-modal'].dispatch('click', { target: nodes.backdrop });
    assert.equal(nodes['health-day-modal'].classList.contains('hidden'), true);
    assert.equal(document.activeElement, nodes.trigger);
});

test('day modal does not focus close after it was closed during the fetch', async () => {
    const pending = [];
    const { nodes, document, page } = bootModal((path) => {
        if (String(path).indexOf('/health/day/') !== 0) return Promise.resolve({});
        return new Promise((resolve) => {
            pending.push({ path, resolve });
        });
    });
    const opened = page.openDayModal('2026-12-08');
    nodes['health-day-modal'].dispatch('keydown', { key: 'Escape', preventDefault() {} });
    assert.equal(nodes['health-day-modal'].classList.contains('hidden'), true);
    assert.equal(document.activeElement, nodes.trigger);
    pending.shift().resolve({ today: '2026-12-08', recorded: [{ metric: 'steps', value: 6400, unit: 'count', day: '2026-12-08' }], as_of: [] });
    await opened;
    assert.equal(document.activeElement, nodes.trigger);
    assert.equal(nodes['health-day-modal'].classList.contains('hidden'), true);
});

test('health page template has the day modal and lucide close', () => {
    const page = fs.readFileSync(path.join(root, 'templates/health.php'), 'utf8');
    assert.match(page, /id="health-metrics"/);
    assert.match(page, /id="health-days"/);
    assert.match(page, /id="health-day-modal"/);
    assert.match(page, /app-modal-close/);
    assert.match(page, /Show last known values/);
    assert.doesNotMatch(page, /\$assetVer \+ 1/);
});
