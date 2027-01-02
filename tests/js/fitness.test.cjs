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
    const nav = fs.readFileSync(path.join(root, 'src/Shell/NavMap.php'), 'utf8');
    const render = fs.readFileSync(path.join(root, 'public/assets/js/lifedash-renderers.js'), 'utf8');
    assert.match(page, /id="fitness-app"/);
    assert.match(page, /id="fitness-error"/);
    assert.doesNotMatch(page, /fitness-error-dialog/);
    assert.match(page, /lifedash-realtime\.js/);
    assert.match(page, /id="fitness-program-form"/);
    assert.match(page, /id="fitness-cycle-form"/);
    assert.match(page, /id="fitness-benchmark-form"/);
    assert.match(page, /id="fitness-flag-form"/);
    assert.match(page, /id="fitness-workout-form"/);
    assert.match(page, /id="fitness-provenance"/);
    assert.match(nav, /\['label' => 'Fitness', 'href' => '\/fitness', 'icon' => 'activity'\]/);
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
    assert.equal(Object.hasOwn(again, 'protein_g'), false);
    assert.equal(Object.hasOwn(again, 'notes'), false);
    form.notes.value = '';
    const cleared = page.logPayload(form, saved);
    assert.equal(cleared.notes, null);
    assert.equal(Object.hasOwn(cleared, 'protein_g'), false);
});

test('unchanged prefilled sleep_hours is left out of the payload', () => {
    const sandbox = {
        window: {},
        document: { getElementById() { return null; } },
    };
    vm.runInNewContext(script, sandbox);
    const page = sandbox.window.FitnessPage;
    const saved = {
        date: '2026-12-08',
        move: 'unknown',
        fuel: 'unknown',
        recover: 'unknown',
        sleep_hours: 8,
        hrv_ms: 40,
        session_done: 'yes',
    };
    const form = fakeForm({});
    page.fillLog(form, saved);
    form.move.value = 'yes';
    const payload = page.logPayload(form, saved);
    assert.equal(payload.move, 'yes');
    assert.equal(Object.hasOwn(payload, 'sleep_hours'), false);
    assert.equal(Object.hasOwn(payload, 'hrv_ms'), false);
    assert.equal(Object.hasOwn(payload, 'session_done'), false);
});

test('background reload skips a dirty program, benchmark, flag, or profile form', () => {
    const sandbox = {
        window: {},
        document: { getElementById() { return null; } },
    };
    vm.runInNewContext(script, sandbox);
    const page = sandbox.window.FitnessPage;
    assert.equal(page.skipFill(true, true), true);
    assert.equal(page.skipFill(true, false), false);
    assert.equal(page.skipFill(false, true), false);
    const src = script;
    assert.match(src, /programDirty/);
    assert.match(src, /benchmarkDirty/);
    assert.match(src, /flagDirty/);
    assert.match(src, /profileDirty/);
    assert.match(src, /skipFill\(keepForms, programDirty\)/);
    assert.match(src, /skipFill\(keepForms, benchmarkDirty\)/);
    assert.match(src, /skipFill\(keepForms, flagDirty\)/);
    assert.match(src, /skipFill\(keepForms, profileDirty\)/);
});

test('benchmark payload sends only changed fields', () => {
    const sandbox = {
        window: {},
        document: { getElementById() { return null; } },
    };
    vm.runInNewContext(script, sandbox);
    const page = sandbox.window.FitnessPage;
    const form = {
        which: { value: 'day1' },
        date: { value: '2026-12-08' },
        pushups: { value: '20' },
        pushup_version: { value: 'floor' },
        sit_to_stand: { value: '18' },
        plank_sec: { value: '45' },
        mile_time: { value: '' },
        mile_avg_hr: { value: '' },
        lift_name: { value: '' },
        lift_load: { value: '' },
        lift_reps: { value: '' },
    };
    const saved = {
        date: '2026-12-08',
        pushups: 12,
        pushup_version: 'floor',
        sit_to_stand: 18,
        plank_sec: 45,
    };
    page.fillBenchmark(form, saved);
    assert.equal(form.pushups.value, '12');
    assert.equal(form.sit_to_stand.value, '18');
    assert.equal(form.plank_sec.value, '45');
    form.pushups.value = '20';
    const payload = page.benchmarkPayload(form, saved);
    assert.equal(payload.pushups, 20);
    assert.equal(Object.hasOwn(payload, 'sit_to_stand'), false);
    assert.equal(Object.hasOwn(payload, 'plank_sec'), false);
    assert.equal(Object.hasOwn(payload, 'pushup_version'), false);
});

test('each number names the app it came from, and one with no value is left out', () => {
    const sandbox = { window: {}, document: { getElementById() { return null; } } };
    vm.runInNewContext(script, sandbox);
    const page = sandbox.window.FitnessPage;
    const day = { weight: 176.37, protein_g: 42, steps: null, sources: { weight: 'Withings', protein_g: 'Typed in' } };
    const rows = page.numbers(day, 'lb', 150).map((one) => [one.value, one.from].join('|'));
    assert.equal(rows.sort().join(';'), '176.4 lb|Withings;42 of 150 g|Typed in');
    assert.equal(page.sourceLines(day).length, 2);
    assert.equal(page.numbers(null).length, 0);
});
