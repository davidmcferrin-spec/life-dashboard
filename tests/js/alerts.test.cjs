'use strict';

const assert = require('node:assert/strict');
const test = require('node:test');
const view = require('../../public/assets/js/alerts.js');

const rule = { enabled: true, readable: true, state: 'ok', test: 'above', condition: 'over 30 °C', for_minutes: 0 };

test('the chip says how a rule stands, and an unreadable one is never Normal', () => {
    assert.deepEqual(view.status(rule), ['Normal', 'ok']);
    assert.deepEqual(view.status({ ...rule, state: 'firing' }), ['Alert', 'bad']);
    assert.equal(view.status({ ...rule, readable: false })[0], 'No reading');
    assert.equal(view.status({ ...rule, enabled: false, state: 'firing' })[0], 'Off');
    assert.equal(view.status({ ...rule, state: 'new' })[0], 'Not checked yet');
});

test('the condition reads as a sentence', () => {
    assert.equal(view.condition(rule), 'over 30 °C');
    assert.equal(view.condition({ ...rule, for_minutes: 10 }), 'over 30 °C for 10 min');
    assert.equal(view.condition({ ...rule, for_minutes: 240 }), 'over 30 °C for 4 h');
});

test('a name written from the rule is not said twice', () => {
    const named = { ...rule, name: 'Rack temperature over 30 °C', reading_label: 'Rack temperature', now: '25 °C' };
    assert.equal(view.detail(named), 'now 25 °C');
    assert.equal(view.detail({ ...named, name: 'Too warm' }), 'Rack temperature over 30 °C · now 25 °C');
});

test('a state is never over or under, and temperatures convert both ways', () => {
    assert.deepEqual(view.tests({ choices: ['On', 'Off'] }).map((pair) => pair[0]), ['is', 'silent']);
    assert.deepEqual(view.tests({ choices: [] }).map((pair) => pair[0]), ['above', 'below', 'silent']);
    assert.equal(view.convert(30, '°C', '°F'), 86);
    assert.equal(view.convert(86, '°F', '°C'), 30);
    assert.equal(view.convert(5, 'W', 'W'), 5);
});

test('phone choices keep their headings, and alerts off does not mute the rest', () => {
    const choices = [{ key: 'rule:1', group: 'Your alerts' }, { key: 'wake:hub|disk', group: 'Wake Hub itself' }, { key: 'rule:2', group: 'Your alerts' }];
    assert.deepEqual(view.groups(choices).map(([name, rows]) => [name, rows.length]), [['Your alerts', 2], ['Wake Hub itself', 1]]);
    assert.equal(view.muted({ key: 'wake:hub|disk' }, false), true);
    assert.equal(view.muted({ key: 'kind:reminder' }, false), false);
    assert.equal(view.muted({ key: 'rule:1' }, true), false);
});

test('an alert that goes nowhere says so', () => {
    const one = { key: 'wake:a', detail: 'Over 40 °F', level: 'off', web: false, pod: false };
    assert.equal(view.note(one, true), 'Over 40 °F · Goes nowhere');
    assert.equal(view.note({ ...one, pod: true }, true), 'Over 40 °F');
    assert.equal(view.note({ ...one, level: 'notify' }, true), 'Over 40 °F');
    // Alerts are off for the phone, so the phone does not count.
    assert.equal(view.note({ ...one, level: 'notify' }, false), 'Over 40 °F · Goes nowhere');
});
