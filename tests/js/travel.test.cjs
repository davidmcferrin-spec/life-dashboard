'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');

const root = path.join(__dirname, '..', '..');
const { nextStep, minutesText, whenText } = require('../../public/assets/js/travel.js');

const flight = {
    ident: 'AA100', leave_at: '2027-01-04T12:30:00-06:00', departs_at: '2027-01-04T14:30:00-06:00', arrives_at: '2027-01-04T18:30:00-06:00',
};
const at = (text) => Date.parse(text);

test('the travel day counts down to leaving, then departure, then landing', () => {
    assert.equal(nextStep([flight], at('2027-01-04T11:48:00-06:00')).text, 'Leave in 42 min');
    const late = nextStep([flight], at('2027-01-04T13:00:00-06:00'));
    assert.equal(late.text, 'Departs in 1 h 30 min');
    assert.equal(late.late, true);
    assert.equal(nextStep([flight], at('2027-01-04T15:30:00-06:00')).text, 'Lands in 3 h');
    assert.equal(nextStep([flight], at('2027-01-04T19:00:00-06:00')), null);
    assert.equal(nextStep([flight], at('2027-01-01T12:00:00-06:00')), null);
    assert.equal(nextStep([], 0), null);
});

test('times read as words', () => {
    assert.equal(minutesText(60), '1 h');
    assert.equal(minutesText(-3), '0 min');
    assert.equal(whenText(0), 'today');
    assert.equal(whenText(1), 'tomorrow');
    assert.equal(whenText(-2), 'under way');
});

test('the saved copy covers Travel only and leaves on sign-out', () => {
    const worker = fs.readFileSync(path.join(root, 'public/sw-travel.js'), 'utf8');
    const page = fs.readFileSync(path.join(root, 'public/assets/js/travel.js'), 'utf8');
    const shell = fs.readFileSync(path.join(root, 'public/assets/js/glass-shell.js'), 'utf8');
    assert.match(page, /register\('\/sw-travel\.js', \{ scope: '\/trips' \}\)/);
    assert.match(worker, /response\.status === 401/);
    const name = /const CACHE = '([^']+)'/.exec(worker)[1];
    assert.ok(shell.includes("caches.delete('" + name + "')"));
});

test('the trip form sends lodging and confirmation', () => {
    const page = fs.readFileSync(path.join(root, 'templates/trips.php'), 'utf8');
    const js = fs.readFileSync(path.join(root, 'public/assets/js/travel.js'), 'utf8');
    for (const name of ['confirmation', 'address', 'check_in', 'check_out']) {
        assert.match(page, new RegExp('name="' + name + '"'));
        assert.match(js, new RegExp(name));
    }
});
