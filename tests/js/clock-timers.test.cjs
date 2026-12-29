'use strict';

const assert = require('node:assert/strict');
const test = require('node:test');
const math = require('../../public/assets/js/timers.js');
const sound = require('../../public/assets/js/alarm-sound.js');

const base = { id: 1, mode: 'down', duration_seconds: 300, state: 'running', started_at: 0, ends_at: 300000, finished_at: null, ring_seconds: 60, remaining_seconds: 300, elapsed_seconds: null };

test('clock and length read like a timer', () => {
    assert.equal(math.clock(299), '4:59');
    assert.equal(math.clock(3661), '1:01:01');
    assert.equal(math.length(90), '1 min 30 s');
});

test('a running countdown ends by itself between reads', () => {
    assert.equal(math.view(base, 60000).text, '4:00');
    assert.equal(math.view(base, 150000).part, 0.5);
    const done = math.view(base, 301000);
    assert.deepEqual([done.state, done.ringing, done.text], ['done', true, '0:00']);
    assert.equal(math.view(base, 400000).ringing, false);
});

test('a stopwatch and a paused timer hold their own time', () => {
    const up = { ...base, mode: 'up', duration_seconds: null, ends_at: null, started_at: 1000 };
    assert.equal(math.view(up, 76000).text, '1:15');
    assert.equal(math.view({ ...base, state: 'paused', remaining_seconds: 42 }, 9e9).text, '0:42');
});

test('the top bar shows a finished timer, then the next to end, then a stopwatch', () => {
    const up = { ...base, id: 2, mode: 'up', duration_seconds: null, ends_at: null };
    const later = { ...base, id: 3, ends_at: 900000 };
    assert.equal(math.lead([up, later, base], 1000).timer.id, 1);
    assert.equal(math.lead([up, later], 1000).timer.id, 3);
    assert.equal(math.lead([up, later, base], 300001).timer.id, 1);
    assert.equal(math.lead([{ ...base, state: 'idle' }], 0), null);
});

test('one tab holds the sound until it goes quiet', () => {
    assert.equal(math.mayRing(null, 'a', 1000), true);
    assert.equal(math.mayRing({ tab: 'b', at: 1000 }, 'a', 2000), false);
    assert.equal(math.mayRing({ tab: 'a', at: 1000 }, 'a', 2000), true);
    assert.equal(math.mayRing({ tab: 'b', at: 1000 }, 'a', 9000), true);
});

test('built-in tones are real sound inside the range', () => {
    for (const name of ['chime', 'bell', 'builtin']) {
        const data = sound.samples(name, 8000);
        assert.ok(data.length > 1000, name);
        let peak = 0;
        for (const v of data) peak = Math.max(peak, Math.abs(v));
        assert.ok(peak > 0.05 && peak <= 1, name + ' ' + peak);
    }
});

test('a ring is checked often, so a dismissal elsewhere is heard', () => {
    assert.equal(math.pace(true, false, true, true), 2000);
    assert.equal(math.pace(false, false, false, false), 5000);
    assert.equal(math.pace(false, true, false, true), 30000);
    // A hidden tab still hears about a timer started on the phone.
    assert.equal(math.pace(false, false, true, false), 30000);
});
