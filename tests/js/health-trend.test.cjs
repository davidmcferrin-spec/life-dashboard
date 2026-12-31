'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const Trend = require('../../public/assets/js/health-trend.js');

test('the scale uses round steps that cover every value', function () {
    assert.deepEqual(Trend.ticks(0, 9321, false), [0, 2000, 4000, 6000, 8000, 10000]);
    // Minutes go in whole hours.
    assert.deepEqual(Trend.ticks(0, 470, true), [0, 120, 240, 360, 480]);
    for (const [low, high] of [[180.2, 183.9], [-1.2, 0.8], [98, 98], [0, 0], [0, 0.4], [36.5, 36.6]]) {
        const steps = Trend.ticks(low, high, false);
        assert.ok(steps.length >= 1 && steps.length <= 8, String(steps));
        assert.ok(steps[0] <= low && steps[steps.length - 1] >= high, String(steps));
    }
});

test('a line stops where nothing was recorded for a long time', function () {
    const at = (from) => ({ from });
    assert.deepEqual(Trend.runs([at('2020-01-01'), at('2020-03-01'), at('2021-06-01')], 'month').map((run) => run.length), [2, 1]);
    assert.deepEqual(Trend.runs([], 'day'), []);
});

test('marks fit the room and buckets have names', function () {
    assert.deepEqual(Trend.marks('2018-03-24', '2026-12-31', 5).map((one) => one[1]), ['2019', '2021', '2023', '2025']);
    assert.equal(Trend.marks('2026-01-01', '2026-12-31', 20).length, 11);
    assert.deepEqual(Trend.marks('2026-12-01', '2026-12-07', 20).map((one) => one[1])[6], 'Dec 7');
    assert.equal(Trend.when({ from: '2020-02-01' }, 'month'), 'Feb 2020');
    assert.equal(Trend.when({ from: '2020-02-03' }, 'week'), 'Week of Feb 3, 2020');
});
