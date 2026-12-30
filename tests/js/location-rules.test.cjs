'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const Map = require('../../public/assets/js/travel-map.js');
const Rules = require('../../public/assets/js/automations.js');
const Draft = require('../../public/assets/js/automation-editor.js');

test('the map projects and draws flights', () => {
    assert.deepEqual(Map.project(0, 10).map(Math.round), [100, 0]);
    assert.ok(Map.project(45, 0)[1] < 0);
    const near = Map.arc({ latitude: 34.6, longitude: -86.8 }, { latitude: 36.1, longitude: -86.7 });
    assert.equal(near.match(/M/g).length, 1);
    const pacific = Map.arc({ latitude: 34, longitude: -118 }, { latitude: 35.5, longitude: 139.8 });
    assert.equal(pacific.match(/M/g).length, 2);
    assert.equal(Map.arc({ latitude: 1, longitude: 1 }, { latitude: 1, longitude: 1 }), '');
});

test('the window keeps its shape and stays on the world', () => {
    for (const points of [[], [[-860, -390]], [[-1200, -400], [1300, 300]]]) {
        const [x, y, w, h] = Map.bounds(points, 2);
        assert.ok(Math.abs(w / h - 2) < 1e-9);
        assert.ok(x >= -1800 && x + w <= 1800.001 && y >= -1700);
        points.forEach((p) => assert.ok(p[0] >= x && p[0] <= x + w && p[1] >= y && p[1] <= y + h));
    }
    const box = [-900, -500, 200, 100];
    const next = Map.zoom(box, 0.5, [-850, -475]);
    assert.deepEqual(next, [-875, -487.5, 100, 50]);
    let out = box;
    for (let i = 0; i < 20; i++) out = Map.zoom(out, 2, [0, 0]);
    assert.ok(out[2] <= 3600 && out[3] <= 2500);
});

test('there and back is one line, and counts read as words', () => {
    assert.deepEqual(Map.routes([{ origin: 'HSV', dest: 'BNA' }, { origin: 'BNA', dest: 'HSV' }]), [{ ends: ['BNA', 'HSV'], times: 2 }]);
    const totals = { flights: 1, miles: 1200, airports: 2, countries: 1, nights: 0 };
    assert.equal(Map.count({ totals, visited: [] }), '1 flight, 1,200 miles, 2 airports, 1 country');
    assert.equal(Map.count({ totals: { flights: 0, nights: 0 }, visited: [] }), 'Nothing on the map yet.');
    assert.equal(Map.code('BNA · Nashville (Nashville Intl)'), 'BNA');
    assert.equal(Map.code(' hsv '), 'HSV');
    assert.equal(Map.code('Nashville'), 'Nashville');
});

test('an automation reads as a sentence', () => {
    const one = { enabled: true, when: ['the car leaves Home', 'it is 5:30 PM'], only: 'I am not at Home', does: ['turn off Kitchen', 'tell me "Bye"'] };
    assert.equal(Rules.sentence(one), 'When the car leaves Home, or it is 5:30 PM, only if I am not at Home: turn off Kitchen, then tell me "Bye".');
    assert.equal(Rules.sentence({ ...one, when: [], only: null }), 'Run by hand: turn off Kitchen, then tell me "Bye".');
    assert.equal(Rules.status(one)[0], 'On');
    assert.equal(Rules.status({ ...one, last_run: { status: 'failed' } })[0], 'Failed');
    assert.equal(Rules.status({ ...one, last_run: { status: 'asking' } })[0], 'Asking you');
    assert.equal(Rules.status({ ...one, enabled: false })[0], 'Off');
    assert.equal(Rules.part({ does: 'if Den is Empty', ok: true, note: 'no' }), 'If Den is Empty: no');
    assert.equal(Rules.part({ does: 'lock Front door', ok: false, error: 'It did not answer.' }), 'Lock Front door: It did not answer.');
});

test('the editor gives back what was saved', () => {
    const day = { kind: 'days', days: [1] };
    const sun = { kind: 'sun', is: 'up' };
    const act = { do: 'salvo', slug: 'x', just_do: true };
    const saved = {
        name: 'N', triggers: [{ kind: 'time', at: '08:00', days: [] }], again: 'restart', cooldown_minutes: 5, ask_minutes: 15, on_phone: true,
        only_if: { kind: 'any', of: [day, { kind: 'not', of: [{ kind: 'any', of: [sun, day] }] }] },
        steps: [
            { do: 'if', cases: [{ when: day, steps: [act] }, { when: { kind: 'not', of: [sun] }, steps: [{ do: 'until', when: sun, seconds: 60, then: 'stop' }] }], else: [{ do: 'repeat', times: 3, when: sun, steps: [act] }] },
            { do: 'wait', seconds: 90 },
        ],
    };
    assert.deepEqual(Draft.body(Draft.read(saved), false), saved);
    assert.deepEqual(Draft.body(Draft.read(saved), true), { name: 'N', about: '', steps: saved.steps });
    const blank = Draft.body(Draft.read(null), false);
    assert.deepEqual([blank.only_if, blank.steps, 'cooldown_minutes' in blank], [null, [], false]);
    assert.equal(Draft.close({ kind: 'all', of: [{ kind: 'any', of: [] }] }), null);
});

test('settings are typed as lines, and lengths in their biggest unit', () => {
    const data = { brightness_pct: 40, effect: 'slow fade', rgb_color: [1, 2, 3], code_like: '40', on: true };
    assert.deepEqual(Draft.data(Draft.lines(data)), data);
    assert.deepEqual(Draft.data('\nnothing here\ntitle: Call: back\n'), { title: 'Call: back' });
    assert.deepEqual([90, 120, 7200, 86400].map(Draft.span), [[90, 1], [2, 60], [2, 3600], [1, 86400]]);
    assert.deepEqual(Draft.names([{ do: 'ai' }, { do: 'if', cases: [{ steps: [{ do: 'api', save_as: 'todos' }] }] }]), ['ai.text', 'todos']);
});

test('tune offers Roku, Android TV, and Samsung, and keeps the Channel field', () => {
    const src = require('node:fs').readFileSync(require('node:path').join(__dirname, '..', '..', 'public/assets/js/automation-editor.js'), 'utf8');
    assert.equal(src.includes("on.do === 'tv_tune'"), true);
    assert.equal(src.includes("one.type === 'roku' || one.type === 'android_tv' || one.type === 'samsung'"), true);
    assert.equal(src.includes("tv.type === 'roku'"), false);
    assert.equal(src.includes('delete on.channel'), false);
    assert.equal(src.includes("named(on, spec.key, list, on.do !== 'tv_tune')"), true);
    assert.equal(src.includes("pairs.unshift(['', 'Pick a TV'])"), true);
});

test('a distance is said in miles, then meters', () => {
    assert.deepEqual([100, 400, 800, 1609, 16093, 24140, 160934, 3000].map(Rules.distance), [
        '0.06 miles (100 m)', '0.25 miles (400 m)', '0.5 miles (800 m)', '1 mile (1.6 km)', '10 miles (16 km)', '15 miles (24 km)', '100 miles (161 km)', '1.9 miles (3 km)',
    ]);
});
