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
