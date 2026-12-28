'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const root = path.join(__dirname, '..', '..');
const script = fs.readFileSync(path.join(root, 'public/assets/js/health.js'), 'utf8');

function steps(done) {
    return [
        { key: 'token', label: 'Bridge token', done: done[0], detail: 'token' },
        { key: 'bridge', label: 'Health Connect bridge', done: done[1], detail: 'bridge' },
        { key: 'last_sync', label: 'Last sync', done: done[2], detail: 'sync' },
        { key: 'permission', label: 'Health Connect permission', done: done[3], detail: 'permission' },
    ];
}

function element(extra) {
    const node = Object.assign({
        textContent: '',
        innerHTML: '',
        hidden: false,
        value: '',
        classList: { add() {}, remove() {} },
        addEventListener() {},
        reset() {},
    }, extra);
    return node;
}

function boot(summary) {
    const ids = [
        'health-app', 'health-error', 'health-hero', 'health-source', 'health-workouts',
        'health-meals', 'health-bp', 'health-meds', 'health-appts', 'health-setup',
        'health-steps', 'health-sleep', 'health-hr', 'health-weight', 'health-strava',
        'health-metrics', 'health-mindfulness',
        'health-range', 'health-sync', 'health-workout-form', 'health-meal-form',
        'health-bp-form', 'health-med-form', 'health-appt-form', 'health-body-form',
    ];
    const nodes = {};
    ids.forEach((id) => { nodes[id] = element({ hidden: id === 'health-setup' }); });
    const document = {
        getElementById(id) { return nodes[id] || null; },
    };
    const sandbox = {
        document,
        FormData: function () { this.get = function () { return ''; }; },
        window: {
            LD: {
                esc: (value) => String(value == null ? '' : value),
                api: {
                    get(path) {
                        if (String(path).indexOf('/health/summary') === 0) return Promise.resolve(summary);
                        return Promise.resolve({});
                    },
                    post() { return Promise.resolve({}); },
                },
            },
        },
    };
    sandbox.window.document = document;
    vm.runInNewContext(script, sandbox);
    return { nodes, page: sandbox.window.HealthPage };
}

test('bridge setup card hides when all four items are done', async () => {
    const summary = {
        checklist: { ready: true, steps: steps([true, true, true, true]) },
        ingest: { last_error: null },
        empty_reason: null,
        empty: {},
    };
    const { nodes, page } = boot(summary);
    await new Promise((resolve) => setTimeout(resolve, 0));
    assert.equal(page.setupCardVisible(summary), false);
    assert.equal(nodes['health-setup'].hidden, true);
    assert.equal(nodes['health-setup'].innerHTML, '');
});

test('bridge setup card stays when any item is not done', async () => {
    const summary = {
        checklist: { ready: false, steps: steps([true, true, false, true]) },
        ingest: { last_error: null },
        empty_reason: 'No bridge data received yet.',
        empty: {},
    };
    const { nodes, page } = boot(summary);
    await new Promise((resolve) => setTimeout(resolve, 0));
    assert.equal(page.setupCardVisible(summary), true);
    assert.equal(nodes['health-setup'].hidden, false);
    assert.match(nodes['health-setup'].innerHTML, /Bridge setup/);
    assert.match(nodes['health-setup'].innerHTML, /Last sync/);
    assert.match(nodes['health-setup'].innerHTML, /Not yet/);
});

test('bridge setup card stays when a bridge error is active', async () => {
    const summary = {
        checklist: { ready: true, steps: steps([true, true, true, true]) },
        ingest: { last_error: 'Health Connect permission denied' },
        empty_reason: 'Health Connect permission is missing. Health Connect permission denied',
        empty: {},
    };
    const { nodes, page } = boot(summary);
    await new Promise((resolve) => setTimeout(resolve, 0));
    assert.equal(page.setupCardVisible(summary), true);
    assert.equal(nodes['health-setup'].hidden, false);
    assert.match(nodes['health-setup'].innerHTML, /permission denied/);
});

test('health page paints metrics that have values and recent mindfulness', async () => {
    const summary = {
        checklist: { ready: true, steps: steps([true, true, true, true]) },
        ingest: { last_error: null },
        empty_reason: null,
        empty: {},
        metrics: {
            glucose: [{ day: '2026-12-08', value: 101, unit: 'mg/dL' }],
            hrv: [{ day: '2026-12-08', value: 48 }],
            body_fat: [{ day: '2026-12-08', value: 18.2, unit: '%' }],
            bp_sys: [{ day: '2026-12-08', value: 118, unit: 'mmHg' }],
            vo2_max: [{ day: '2026-12-08', value: 44.5, unit: 'ml/kg/min' }],
        },
        mindfulness: [
            { title: 'Sit', session_type: 'meditation', duration_min: 12, started_at: '2026-12-08 21:00:00' },
        ],
    };
    const { nodes } = boot(summary);
    await new Promise((resolve) => setTimeout(resolve, 0));
    assert.equal(nodes['health-metrics'].hidden, false);
    assert.match(nodes['health-metrics'].innerHTML, /Glucose/);
    assert.match(nodes['health-metrics'].innerHTML, /101/);
    assert.match(nodes['health-metrics'].innerHTML, /Body fat/);
    assert.match(nodes['health-metrics'].innerHTML, /HRV/);
    assert.match(nodes['health-metrics'].innerHTML, /48 ms/);
    assert.match(nodes['health-metrics'].innerHTML, /Blood pressure \(sys\)/);
    assert.match(nodes['health-metrics'].innerHTML, /VO2 max/);
    assert.equal(nodes['health-mindfulness'].hidden, false);
    assert.match(nodes['health-mindfulness'].innerHTML, /Sit/);
    assert.match(nodes['health-mindfulness'].innerHTML, /12 min/);
    assert.doesNotMatch(nodes['health-mindfulness'].innerHTML, /2026-12-08 21:00:00/);
});
