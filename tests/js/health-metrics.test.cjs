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
        closest() { return null; },
    };
}

function boot() {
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
        body: { classList: { add() {}, remove() {}, contains() { return true; } } },
        getElementById(id) { return nodes[id] || node(); },
        querySelector() { return null; },
        querySelectorAll() { return []; },
        addEventListener() {},
    };
    const sandbox = {
        document,
        FormData: function () { this.get = function () { return ''; }; },
        window: {
            LD: {
                water,
                esc: (value) => String(value == null ? '' : value),
                api: {
                    get() { return Promise.resolve({ cards: [], rings: [], readings: [], day_list: { days: [] } }); },
                    post() { return Promise.resolve({}); },
                },
            },
        },
    };
    sandbox.window.document = document;
    vm.runInNewContext(script, sandbox);
    return { nodes, page: sandbox.window.HealthPage };
}

test('speed follows imperial mph and metric km/h', () => {
    const { page } = boot();
    assert.equal(page.formatMetric('speed', 0.581, 'm/s', { system: 'imperial' }), '1.3 mph');
    assert.equal(page.formatMetric('speed', 0.581, 'm/s', { weight: 'kg' }), '2.1 km/h');
    assert.equal(page.formatMetric('sleep', 382, 'min', { system: 'imperial' }), '6 h 22 min');
    assert.equal(page.dayLabel('2026-12-28', '2026-12-28'), 'Today');
});

test('health page template has the glass frames and lucide close', () => {
    const page = fs.readFileSync(path.join(root, 'templates/health.php'), 'utf8');
    assert.match(page, /id="health-metrics"/);
    assert.match(page, /id="health-day-modal"/);
    assert.match(page, /Recorded this day/);
    assert.match(page, /Last known as of this day/);
    assert.match(page, /glass-shell-open/);
    assert.match(page, /health-settings/);
    assert.match(page, /Logs and connections/);
    assert.match(page, /id="health-setup"/);
    assert.match(page, /id="health-mindfulness"/);
    assert.match(page, /id="health-strava"/);
    assert.match(page, /id="health-workouts"/);
    assert.match(page, /id="health-sync"/);
    assert.match(page, /id="health-workout-form"/);
    assert.match(page, /name="distance_m"/);
    assert.match(page, /name="source"/);
    assert.match(page, /name="origin_pkg"/);
    assert.match(page, /id="health-day-hidden"/);
    assert.match(page, /Show hidden/);
    assert.match(page, /id="health-glucose-form"/);
    assert.match(page, /id="health-sleep-night-form"/);
    assert.match(page, /id="health-log-error"/);
    assert.match(page, /id="health-meal-form"/);
    assert.match(page, /id="health-meals"/);
    assert.match(page, /id="health-med-form"/);
    assert.match(page, /id="health-appt-form"/);
    assert.doesNotMatch(page, /\$assetVer \+ 1/);
    const icon = fs.readFileSync(path.join(root, 'public/assets/vendor/lucide/heart-pulse.svg'), 'utf8');
    assert.match(icon, /lucide/);
});
