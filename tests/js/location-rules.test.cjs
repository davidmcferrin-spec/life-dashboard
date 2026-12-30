'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const Map = require('../../public/assets/js/travel-map.js');
const Rules = require('../../public/assets/js/automations.js');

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

test('a rule reads as a sentence', () => {
    const rule = { enabled: true, when: 'the car leaves Home', only: ['I am not at Home'], does: ['turn off Kitchen', 'tell me "Bye"'], wait_minutes: 10 };
    assert.equal(Rules.sentence(rule), 'When the car leaves Home, after 10 minutes, only if I am not at Home, turn off Kitchen, then tell me "Bye".');
    assert.equal(Rules.status(rule)[0], 'On');
    assert.equal(Rules.status({ ...rule, last_run: { ok: false } })[0], 'Failed');
    assert.equal(Rules.status({ ...rule, enabled: false })[0], 'Off');
});

test('the form and the rule say the same thing both ways', () => {
    const rules = [
        { trigger: { kind: 'leave', who: 'car', place_id: 3 }, conditions: { where: [{ who: 'me', there: false, place_id: 3 }], after: '08:00', before: '17:00', days: [1, 2] }, wait_minutes: 5 },
        { trigger: { kind: 'alert_on', alert_id: 9 }, conditions: { where: [], after: '', before: '', days: [] }, wait_minutes: 0 },
        { trigger: { kind: 'state', entity_id: 'binary_sensor.den', is: 'Empty' }, conditions: { where: [], state: { entity_id: 'lock.front', is: 'Locked' }, after: '', before: '', days: [] }, wait_minutes: 5 },
        { trigger: { kind: 'time', at: '17:30', days: [6, 7] }, conditions: { where: [{ who: 'car', there: true, place_id: 1 }] }, wait_minutes: 0 },
    ];
    rules.forEach((rule) => assert.deepEqual(Rules.body(Rules.fields({ ...rule, name: 'N' }), []), { ...rule, name: 'N', actions: [] }));
    assert.deepEqual(Rules.parts('time'), ['time']);
    assert.deepEqual(Rules.parts('state'), ['state', 'wait', 'window']);
    assert.deepEqual(Rules.parts('car leave'), ['place', 'wait', 'window']);
    assert.deepEqual(Rules.extra([['a', 'A']], 'b', 'B'), [['a', 'A'], ['b', 'B']]);
});

test('a distance is said in miles, then meters', () => {
    assert.deepEqual([100, 400, 800, 1609, 16093, 24140, 160934, 3000].map(Rules.distance), [
        '0.06 miles (100 m)', '0.25 miles (400 m)', '0.5 miles (800 m)', '1 mile (1.6 km)', '10 miles (16 km)', '15 miles (24 km)', '100 miles (161 km)', '1.9 miles (3 km)',
    ]);
});
