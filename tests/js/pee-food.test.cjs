'use strict';

const test = require('node:test');
const assert = require('node:assert');
const Pee = require('../../public/assets/js/pee.js');
const Food = require('../../public/assets/js/food-log.js');

test('trips and water sit over each other on the same days, each from its own zero', () => {
    const day = (date, count, night, water) => ({ date, count, night, water_ml: water, longest_gap_hours: null });
    const c = Pee.layout([day('2026-11-26', 6, 2, 2000), day('2026-11-27', 3, 0, null)], 654);
    const [first, second] = c.bars;
    assert.ok(Math.abs(first.light.y + first.light.height - c.floor) < 0.01);
    assert.ok(first.dark.y >= c.top - 0.01 && first.dark.y + first.dark.height < first.light.y, 'A gap between day and night.');
    assert.equal(second.dark.height, 0);
    assert.ok(Math.abs(first.water.y - c.waterTop) < 0.01 && second.water.height === 0);
    const phone = Pee.layout(Array.from({ length: 30 }, (_, i) => day('2026-11-' + String(i + 1).padStart(2, '0'), 0, 0, null)), 320);
    assert.ok(phone.bars.every((bar) => bar.width >= 3 && bar.light.height === 0));
});

test('a wait reads in minutes, then hours', () => {
    assert.deepEqual([Pee.hours(null), Pee.hours(0.5), Pee.hours(4.5)], [['—', ''], ['30', 'min'], ['4.5', 'h']]);
});

test('a meal and its day read as plain numbers', () => {
    assert.equal(Food.numbers({ kcal: 1610.4, protein_g: 42, fat_g: null }), '1,610 kcal, 42 g protein');
    const day = { total: { kcal: 900, protein_g: 80 }, estimated: { protein_g: 20 }, protein_target_g: 150 };
    assert.deepEqual(Food.dayTotal(day), { total: '900 kcal, 80 g protein', goal: '70 g protein to go', waiting: '20 g protein' });
    assert.equal(Food.dayTotal({ total: { protein_g: null }, estimated: null, protein_target_g: 150 }).goal, '');
    assert.equal(Food.glucose({ mg_dl: 118, minutes_after: 90, from: 'Keto-Mojo' }), '118 mg/dL after 1 h 30 min (Keto-Mojo)');
});

test('an estimate stays one until a number is changed', () => {
    const filled = { kcal: 610, protein_g: 42, from: 'ai', estimated: true };
    const same = { kcal: '610', protein_g: '42', carb_g: '', fat_g: '', fiber_g: '' };
    assert.deepEqual(Food.nutrition(same, filled), { kcal: 610, protein_g: 42, from: 'ai', estimated: true });
    assert.deepEqual(Food.nutrition(Object.assign({}, same, { kcal: '500' }), filled), { kcal: 500, protein_g: 42, from: 'typed', estimated: false });
    assert.equal(Food.nutrition({ kcal: '', protein_g: '', carb_g: '', fat_g: '', fiber_g: '' }, null), null);
});
