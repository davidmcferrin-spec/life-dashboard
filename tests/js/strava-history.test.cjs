'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const Strava = require('../../public/assets/js/strava-history.js');

test('history goes on until there is nothing older, and after a limit from the same place', async function () {
    const answers = [
        { activities: 200, from: '2024-01-01 10:00:00', before: 500, done: false, held: false },
        { activities: 51, from: '2020-01-01 10:00:00', before: 300, done: false, held: true },
        { activities: 1, from: '2020-01-01 10:00:00', before: 300, done: true, held: false },
    ];
    const asked = [];
    const post = async function (body) { asked.push(body); return answers[asked.length - 1]; };
    const at = { count: 0, from: null };
    assert.equal(await Strava.run(at, post, () => {}), 'held');
    assert.equal(await Strava.run(at, post, () => {}), 'done');
    assert.deepEqual(asked, [{}, { before: 500 }, { before: 300 }]);
    assert.deepEqual([at.count, at.from], [250, '2020-01-01 10:00:00']);
});
