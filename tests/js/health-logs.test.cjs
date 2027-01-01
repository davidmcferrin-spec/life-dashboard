'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const root = path.join(__dirname, '..', '..');
const { water } = require('./ld-water.cjs');
const script = fs.readFileSync(path.join(root, 'public/assets/js/health.js'), 'utf8');

function node(extra) {
    const listeners = {};
    return Object.assign({
        textContent: '',
        innerHTML: '',
        hidden: false,
        value: '',
        dataset: {},
        checked: false,
        max: '',
        placeholder: '',
        classList: { add() {}, remove() {}, toggle() {}, contains() { return false; } },
        addEventListener(type, fn) { listeners[type] = fn; },
        reset() {},
        querySelector() { return extra && extra.dialog ? extra.dialog : null; },
        querySelectorAll() { return []; },
        setAttribute() {},
        closest() { return null; },
        focus() { this.focused = true; },
        getAttribute() { return null; },
        listeners,
    }, extra || {});
}

function steps(done) {
    return [
        { key: 'token', label: 'Bridge token', done: done[0], detail: 'token' },
        { key: 'bridge', label: 'Health Connect bridge', done: done[1], detail: 'bridge' },
        { key: 'last_sync', label: 'Last sync', done: done[2], detail: 'sync' },
        { key: 'permission', label: 'Health Connect permission', done: done[3], detail: 'permission' },
    ];
}

function boot(options) {
    const ids = [
        'health-app', 'health-hero', 'health-metrics', 'health-mid', 'health-bottom',
        'health-sources', 'health-range', 'health-day-modal', 'health-day-title',
        'health-day-when', 'health-day-body', 'health-day-mode', 'health-day-hidden', 'health-error-modal',
        'health-error-copy', 'health-error-dismiss', 'health-error-retry', 'health-settings',
        'health-settings-form', 'health-set-units', 'health-set-ranges', 'health-set-steps',
        'health-set-sleep', 'health-set-water', 'health-set-water-unit', 'health-set-water-name', 'health-set-stale', 'health-bridge-status',
        'health-bp-form', 'health-body-form', 'health-workout-form', 'health-meal-form',
        'health-glucose-form', 'health-sleep-night-form', 'health-log-error',
        'health-med-form', 'health-appt-form', 'health-sync', 'health-setup',
        'health-mindfulness', 'health-strava', 'health-workouts', 'health-meals',
        'health-meds', 'health-appts', 'health-weight-input', 'glass-banner',
    ];
    const dialog = node();
    const nodes = {};
    ids.forEach((id) => { nodes[id] = node(id === 'health-day-modal' ? { dialog } : {}); });
    nodes['health-day-modal'].querySelector = function (sel) {
        return sel === '[role="dialog"]' ? dialog : null;
    };
    const document = {
        activeElement: null,
        body: { classList: { add() {}, remove() {}, contains() { return true; } } },
        getElementById(id) { return nodes[id] || node(); },
        querySelector() { return null; },
        querySelectorAll() { return []; },
        addEventListener(type, fn) { document.listeners[type] = fn; },
        listeners: {},
    };
    const posts = [];
    const gets = [];
    const pending = [];
    const sandbox = {
        document,
        FormData: function (form) {
            this.get = function (name) { return form && form.values ? form.values[name] : ''; };
        },
        window: {
            LD: {
                water,
                esc: (value) => String(value == null ? '' : value),
                api: {
                    get(path) {
                        gets.push(path);
                        if (options && options.get) return options.get(path, pending);
                        if (String(path).indexOf('/health/board?') === 0) {
                            return Promise.resolve({
                                cards: [], rings: [], readings: [], day_list: { days: [] },
                                display: { units: 'imperial' },
                            });
                        }
                        if (String(path).indexOf('/health/summary') === 0) {
                            return Promise.resolve(options && options.summary ? options.summary : {
                                checklist: { steps: steps([false, false, false, false]) },
                                mindfulness: [{ title: 'Sit', duration_min: 10, started_at: '2026-12-28T12:00:00Z' }],
                                week: { rides: 1, runs: 0, walks: 0, hikes: 0, distance_m: 1609 },
                                activities: [{ title: 'Morning ride', sport: 'Ride', distance_m: 1609 }],
                                empty: {},
                            });
                        }
                        if (String(path).indexOf('/health/workouts') === 0) {
                            return Promise.resolve({ workouts: [{ title: 'Walk', minutes: 20, authority: 'manual' }] });
                        }
                        if (String(path).indexOf('/health/meal-log') === 0) {
                            return Promise.resolve({ meals: [{ meal_type: 'lunch', description: 'Soup', date: '2026-12-28', eaten_out: false }] });
                        }
                        if (String(path).indexOf('/health/medications') === 0) {
                            return Promise.resolve({ medications: [{ name: 'Aspirin', dose: '81 mg', schedule: 'daily' }] });
                        }
                        if (String(path).indexOf('/health/appointments') === 0) {
                            return Promise.resolve({ appointments: [{ provider: 'Clinic', starts_at: '2026-12-30 09:00:00' }] });
                        }
                        return Promise.resolve({ cards: [], weekday: 'MONDAY', date_label: 'Dec 28, 2026' });
                    },
                    post(path, body) {
                        posts.push({ path, body });
                        return Promise.resolve({});
                    },
                },
            },
        },
    };
    sandbox.window.document = document;
    vm.runInNewContext(script, sandbox);
    return { nodes, page: sandbox.window.HealthPage, posts, gets, pending, document, dialog };
}

test('logs and connections paint setup, mindfulness, strava, workouts, meals, meds, and appointments', async () => {
    const { nodes, page } = boot();
    await new Promise((resolve) => setTimeout(resolve, 0));
    await new Promise((resolve) => setTimeout(resolve, 0));
    assert.equal(page.setupCardVisible({ checklist: { steps: steps([true, true, true, true]) } }), false);
    assert.equal(nodes['health-setup'].hidden, false);
    assert.match(nodes['health-setup'].innerHTML, /Bridge token/);
    assert.match(nodes['health-mindfulness'].innerHTML, /Sit/);
    assert.match(nodes['health-strava'].innerHTML, /Morning ride/);
    assert.match(nodes['health-workouts'].innerHTML, /Walk/);
    assert.match(nodes['health-meals'].innerHTML, /Soup/);
    assert.match(nodes['health-meds'].innerHTML, /Aspirin/);
    assert.match(nodes['health-appts'].innerHTML, /Clinic/);
});

test('restored log forms and Open Wearables sync post to the health API', async () => {
    const { nodes, posts } = boot();
    await new Promise((resolve) => setTimeout(resolve, 0));
    nodes['health-workout-form'].listeners.submit({
        preventDefault() {},
        target: { values: { title: 'Row', minutes: '30', note: '', start: '', end: '', type: 'rowing', distance_m: '2000', calories: '180', source: 'manual', origin_pkg: 'com.example.watch' }, reset() {} },
    });
    nodes['health-glucose-form'].listeners.submit({
        preventDefault() {},
        target: { values: { mg_dl: '95', context: 'fasting' }, reset() {} },
    });
    nodes['health-sleep-night-form'].listeners.submit({
        preventDefault() {},
        target: { values: { day: '2026-12-30', snore_min: '18', apnea_ahi: '6.5' }, reset() {} },
    });
    nodes['health-meal-form'].listeners.submit({
        preventDefault() {},
        target: { values: { meal_type: 'dinner', description: 'Rice', eaten_out: '', place: '', cost: '' }, reset() {} },
    });
    nodes['health-med-form'].listeners.submit({
        preventDefault() {},
        target: { values: { name: 'Vitamin D', dose: '', schedule: '' }, reset() {} },
    });
    nodes['health-appt-form'].listeners.submit({
        preventDefault() {},
        target: { values: { provider: 'Dentist', starts_at: '2026-12-31T09:00', specialty: '', location: '' }, reset() {} },
    });
    nodes['health-sync'].listeners.click();
    await new Promise((resolve) => setTimeout(resolve, 0));
    assert.deepEqual(posts.map((row) => row.path), [
        '/health/workouts',
        '/health/glucose',
        '/health/sleep-nights',
        '/health/meal-log',
        '/health/medications',
        '/health/appointments',
        '/health/sync',
    ]);
    assert.equal(posts[0].body.type, 'rowing');
    assert.equal(posts[0].body.distance_m, 2000);
    assert.equal(posts[0].body.source, 'manual');
    assert.equal(posts[0].body.origin_pkg, 'com.example.watch');
    assert.equal(posts[1].body.context, 'fasting');
    assert.equal(posts[2].body.snore_min, 18);
});

test('day modal ignores a stale response and restores focus', async () => {
    const resolvers = [];
    const { nodes, page, document, dialog } = boot({
        get(path) {
            if (String(path).indexOf('/health/board/day/') === 0) {
                return new Promise((resolve) => { resolvers.push({ path, resolve }); });
            }
            if (String(path).indexOf('/health/board?') === 0) {
                return Promise.resolve({ cards: [], rings: [], readings: [], day_list: { days: [] }, display: { units: 'imperial' } });
            }
            return Promise.resolve({});
        },
    });
    await new Promise((resolve) => setTimeout(resolve, 0));
    const row = node();
    row.getAttribute = () => '2026-12-26';
    page.openDayModal('2026-12-26', row);
    page.openDayModal('2026-12-27', row);
    assert.equal(dialog.focused, true);
    resolvers[0].resolve({ cards: [{ metric: 'steps', label: 'Steps', display: '1111', status_label: 'Low', tone: 'warn', series: [] }], weekday: 'SATURDAY', date_label: 'Dec 26, 2026' });
    resolvers[1].resolve({ cards: [{ metric: 'steps', label: 'Steps', display: '2222', status_label: 'Low', tone: 'warn', series: [] }], weekday: 'SUNDAY', date_label: 'Dec 27, 2026' });
    await new Promise((resolve) => setTimeout(resolve, 0));
    assert.match(nodes['health-day-body'].innerHTML, /2222/);
    assert.doesNotMatch(nodes['health-day-body'].innerHTML, /1111/);
    page.closeDayModal();
    assert.equal(nodes['health-day-modal'].hidden, true);
    assert.equal(row.focused, true);
    assert.equal(document.activeElement, null);
});
