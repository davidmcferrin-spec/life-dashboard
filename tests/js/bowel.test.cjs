'use strict';

const test = require('node:test');
const assert = require('node:assert');
const Bowel = require('../../public/assets/js/bowel.js');
const Drinks = require('../../public/assets/js/drinks.js');

test('time since the last one reads as hours, then days', () => {
    assert.deepEqual(Bowel.since(null), ['None yet', '']);
    assert.deepEqual(Bowel.since(0.6), ['14', 'h']);
    assert.deepEqual(Bowel.since(1), ['1', 'day']);
    assert.deepEqual(Bowel.since(3.36), ['3.4', 'days']);
});

test('the chart has a column per day, and entries that share a spot do not cover each other', () => {
    const entry = (id, date, type, tags) => ({ id, date, bristol_type: type, tags: tags || [] });
    const c = Bowel.layout({
        from: '2026-11-01', to: '2026-11-30', gaps: [{ from: '2026-11-10', to: '2026-11-12', days: 3 }],
        entries: [entry(3, '2026-11-30', 4, ['blood']), entry(2, '2026-11-09', 1), entry(1, '2026-11-09', 1)],
    }, 968);
    const step = (c.right - c.left) / 30;
    assert.equal(c.dots.length, 3);
    assert.notEqual(c.dots[0].x, c.dots[1].x);
    const last = c.dots.find((dot) => dot.entry.id === 3);
    assert.ok(last.blood && Math.abs(last.x - (c.right - step / 2)) < 0.01);
    assert.ok(Math.abs(c.gaps[0].width - 3 * step) < 0.01);
    assert.ok(Math.abs(c.gaps[0].x - (c.left + 9 * step)) < 0.01);
    assert.ok(c.dots.every((dot) => dot.y > c.top && dot.y < c.bottom));
    // Day names do not run into each other on a phone.
    const phone = Bowel.layout({ from: '2026-11-01', to: '2026-11-30', gaps: [], entries: [] }, 320);
    phone.ticks.slice(1).forEach((tick, i) => assert.ok(phone.ticks[i].x - tick.x >= 50));
});

test('the coffee note says what the next cup does', () => {
    const note = (coffees) => Drinks.coffee({ coffees, coffees_that_count: 2 });
    assert.match(note(0), /first 2 cups count/);
    assert.match(note(1), /One more cup counts/);
    assert.match(note(2), /do not count/);
});

test('AG1 shows one mark per day', () => {
    const days = Drinks.days({ from: '2026-11-29', days: 2, entries: [{ kind: 'ag1', date: '2026-11-30' }, { kind: 'coffee', date: '2026-11-29' }] });
    assert.deepEqual(days, [{ day: '2026-11-29', on: false }, { day: '2026-11-30', on: true }]);
    assert.equal(Drinks.steady({ days_taken: 21, streak: 4, usual_time: '7:15 AM' }, 30), 'Taken 21 of the last 30 days. 4 days in a row. Usually about 7:15 AM.');
});
