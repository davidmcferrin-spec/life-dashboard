'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const root = path.join(__dirname, '..', '..');
const script = fs.readFileSync(path.join(root, 'public/assets/js/fitness.js'), 'utf8');

test('fitness page helpers split lists, weeks, and square classes', () => {
    const sandbox = {
        window: {},
        document: { getElementById() { return null; } },
    };
    vm.runInNewContext(script, sandbox);
    const page = sandbox.window.FitnessPage;
    assert.equal(page.splitList('a, b, ,c').join(','), 'a,b,c');
    assert.equal(page.weekLabel(1), 'Week 1');
    assert.equal(page.weekLabel(14), 'Week 2');
    assert.equal(page.weekLabel(30), 'Results');
    assert.equal(page.squareClass('green'), 'fitness-square is-green');
    assert.equal(page.squareClass('yellow'), 'fitness-square is-yellow');
    assert.equal(page.squareClass('blank'), 'fitness-square');
});

test('fitness page and widget use css squares and lucide activity, not drawn icons', () => {
    const page = fs.readFileSync(path.join(root, 'templates/fitness.php'), 'utf8');
    const nav = fs.readFileSync(path.join(root, 'templates/partials/app-shell-open.php'), 'utf8');
    const render = fs.readFileSync(path.join(root, 'public/assets/js/lifedash-renderers.js'), 'utf8');
    assert.match(page, /id="fitness-app"/);
    assert.match(page, /id="fitness-error-dialog"/);
    assert.match(page, /lifedash-realtime\.js/);
    assert.match(page, /id="fitness-program-form"/);
    assert.match(page, /id="fitness-cycle-form"/);
    assert.match(page, /id="fitness-benchmark-form"/);
    assert.match(page, /id="fitness-flag-form"/);
    assert.match(page, /id="fitness-workout-form"/);
    assert.match(page, /id="fitness-provenance"/);
    assert.match(nav, /\['Fitness', '\/fitness', 'activity'\]/);
    assert.match(render, /function fitness\(ctx\)/);
    assert.doesNotMatch(page, /<svg/);
    assert.equal(fs.existsSync(path.join(root, 'public/assets/vendor/lucide/activity.svg')), true);
    assert.equal(fs.existsSync(path.join(root, 'public/assets/vendor/lucide/check.svg')), true);
});

function fakeForm(values) {
    const form = { date: { value: values.date || '2026-12-08' } };
    ['move', 'fuel', 'recover', 'session_type', 'session_done', 'floor_day', 'top_set', 'bedtime_hit', 'notes',
        'zone2_min', 'mobility_min', 'protein_g', 'steps', 'sleep_hours', 'readiness_1to5', 'recovery_pct',
        'hrv_ms', 'rhr_bpm', 'weight'].forEach((key) => {
        form[key] = { value: values[key] == null ? '' : String(values[key]) };
    });
    return form;
}

test('saved protein and notes survive a reload and a second save', () => {
    const sandbox = {
        window: {},
        document: { getElementById() { return null; } },
    };
    vm.runInNewContext(script, sandbox);
    const page = sandbox.window.FitnessPage;
    const saved = { date: '2026-12-08', move: 'yes', fuel: 'yes', recover: 'yes', protein_g: 140, notes: 'kept' };
    const form = fakeForm({});
    page.fillLog(form, saved);
    assert.equal(form.protein_g.value, '140');
    assert.equal(form.notes.value, 'kept');
    const again = page.logPayload(form, saved);
    assert.equal(again.protein_g, 140);
    assert.equal(again.notes, 'kept');
    form.notes.value = '';
    const cleared = page.logPayload(form, saved);
    assert.equal(cleared.notes, null);
    assert.equal(cleared.protein_g, 140);
});
