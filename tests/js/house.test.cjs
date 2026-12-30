'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const House = require('../../public/assets/js/house.js');

const one = (entity_id, state, more) => Object.assign({ entity_id, name: entity_id, state }, more);

test('a state is said in words', () => {
    assert.equal(House.words(one('binary_sensor.den', 'on', { class: 'occupancy' })), 'Occupied');
    assert.equal(House.words(one('sensor.den', '71.5', { unit: '°F' })), '71.5 °F');
    assert.equal(House.words(one('sensor.den', '40', { unit: '%' })), '40%');
    assert.equal(House.words(one('lock.front', 'locked')), 'Locked');
    assert.equal(House.words(one('lock.front', 'unavailable')), 'Not answering');
    assert.equal(House.words(one('scene.movie', 'unknown')), 'Never run');
});

test('a row offers the one action that makes sense now', () => {
    assert.deepEqual(House.quick(one('lock.front', 'locked')), ['Unlock', 'unlock']);
    assert.deepEqual(House.quick(one('lock.front', 'unlocked')), ['Lock', 'lock']);
    assert.deepEqual(House.quick(one('cover.garage', 'closed')), ['Open', 'open_cover']);
    assert.deepEqual(House.quick(one('light.den', 'off')), ['Turn on', 'turn_on']);
    assert.deepEqual(House.quick(one('button.restart', 'unknown')), ['Press', 'press']);
    assert.equal(House.quick(one('light.den', 'unavailable')), null);
    assert.equal(House.quick(one('sensor.den', '4')), null);
});

test('the summary says who is where in words', () => {
    assert.equal(House.summary({ people: [one('person.ada', 'not_home', { name: 'Ada' })], travel: [one('input_boolean.travel', 'off', { name: 'Travel Mode' })] }), 'Ada: Away · Travel Mode: Off');
    assert.equal(House.summary({}), '');
});

test('devices are found and grouped by room, with no room last', () => {
    const all = [one('light.a', 'on', { area: '' }), one('light.b', 'off', { area: 'Office' }), one('sensor.c', '1', { area: 'Den' })];
    assert.deepEqual(House.shown(all, '', 'control').map((x) => x.entity_id), ['light.a', 'light.b']);
    assert.deepEqual(House.shown(all, 'office', '').map((x) => x.entity_id), ['light.b']);
    assert.deepEqual(House.rooms(all).map((x) => x[0]), ['Den', 'Office', 'No room']);
    assert.equal(House.count([one('light.a', 'unavailable')]), '1 device, 1 not answering');
});
