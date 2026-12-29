'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const root = path.join(__dirname, '..', '..');
const { water } = require('./ld-water.cjs');
const script = fs.readFileSync(path.join(root, 'public/assets/js/health.js'), 'utf8');

function node() {
    return {
        textContent: '',
        innerHTML: '',
        hidden: false,
        value: '',
        dataset: {},
        checked: false,
        classList: { add() {}, remove() {}, toggle() {}, contains() { return false; } },
        addEventListener() {},
        reset() {},
        querySelector() { return null; },
        querySelectorAll() { return []; },
        setAttribute() {},
    };
}

test('board payload paints latest cards, reminders, and a visible banner on error', async () => {
    const ids = [
        'health-app', 'health-hero', 'health-metrics', 'health-mid', 'health-bottom',
        'health-sources', 'health-range', 'health-day-modal', 'health-day-title',
        'health-day-body', 'health-day-mode', 'health-error-modal', 'health-error-copy',
        'health-error-dismiss', 'health-error-retry', 'health-settings', 'health-settings-form',
        'health-set-units', 'health-set-ranges', 'health-set-steps', 'health-set-sleep',
        'health-set-water', 'health-set-water-unit', 'health-set-water-name', 'health-set-stale', 'health-bridge-status', 'health-bp-form',
        'health-body-form', 'glass-banner',
    ];
    const nodes = {};
    ids.forEach((id) => { nodes[id] = node(); });
    const document = {
        body: { classList: { contains() { return true; } } },
        getElementById(id) { return nodes[id] || node(); },
        querySelector() { return null; },
        querySelectorAll() { return []; },
        addEventListener() {},
    };
    const board = {
        verdict: { when: 'Monday, December 28, 2026', title: 'Health today.', sentence: 'Take it easy today.', chips: [] },
        rings: [],
        readings: [],
        cards: [{ metric: 'glucose', label: 'Glucose', icon: 'droplet', display: '122', unit: 'mg/dL', status_label: 'Prediabetes range', tone: 'warn', note: 'ADA fasting scale; fasting unknown', delta: 'Only reading stored', as_of_label: 'Today', series: [] }],
        reminders: [{ title: 'Walk 10,000 steps', detail: '1,665 so far today', done: false, pill: '17%', tone: 'warn' }],
        sleep: { nights: [], average_label: '—', last_label: '—' },
        bp: null,
        week: { days: [] },
        day_list: { days: [] },
        sources: 'Blood pressure: AHA/ACC',
        display: { units: 'imperial', ranges_source: 'cited', goal_steps: 10000, goal_sleep_hours: 7, goal_water_ml: 2500, show_stale: true },
        bridge: { connected: true, last_sync: '2026-12-28T18:07:00Z', last_sync_label: 'Last sync 12:07 PM CT', last_error: 'Phone sync failed' },
    };
    const sandbox = {
        document,
        FormData: function () { this.get = function () { return ''; }; },
        window: {
            LD: {
                water,
                esc: (value) => String(value == null ? '' : value),
                api: {
                    get() { return Promise.resolve(board); },
                    post() { return Promise.resolve({}); },
                },
            },
        },
    };
    sandbox.window.document = document;
    vm.runInNewContext(script, sandbox);
    await new Promise((resolve) => setTimeout(resolve, 0));
    assert.match(nodes['health-metrics'].innerHTML, /Glucose/);
    assert.match(nodes['health-metrics'].innerHTML, /Prediabetes range/);
    assert.match(nodes['health-metrics'].innerHTML, /Walk 10,000 steps/);
    assert.equal(nodes['glass-banner'].hidden, false);
    assert.match(nodes['glass-banner'].innerHTML, /Phone sync failed/);
});
