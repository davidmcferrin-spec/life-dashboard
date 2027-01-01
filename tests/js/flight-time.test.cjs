'use strict';

process.env.TZ = 'America/Chicago';

const assert = require('node:assert/strict');
const test = require('node:test');
const { flightTime } = require('./ld-water.cjs').load('oz');

test('a flight shows the airport time, and this device\'s time when it differs', () => {
    assert.equal(flightTime('2035-01-04T15:10:00-08:00', 'America/Los_Angeles'), '3:10 PM PST (5:10 PM CST your time)');
    assert.equal(flightTime('2035-01-04T21:05:00-06:00', 'America/Chicago'), '9:05 PM CST');
    // Knox, Indiana reads the same as Chicago, so it is said once.
    assert.equal(flightTime('2035-01-04T21:05:00-06:00', 'America/Indiana/Knox'), '9:05 PM CST');
});

test('another day is named, and an airport that is not known uses the stored offset', () => {
    assert.equal(flightTime('2035-07-04T23:30:00-07:00', 'America/Los_Angeles', '2035-07-04'), '11:30 PM PDT (Thu 1:30 AM CDT your time)');
    assert.equal(flightTime('2035-07-05T07:45:00-04:00', 'America/New_York', '2035-07-04'), 'Thu 7:45 AM EDT (6:45 AM CDT your time)');
    assert.equal(flightTime('2035-01-04T17:10:00-06:00', null), '5:10 PM GMT-06:00');
    assert.equal(flightTime(null, 'America/Chicago'), '');
});

test('a stored offset is the local time when the airport zone is not known', () => {
    assert.equal(flightTime('2035-01-04T15:10:00-08:00', null), '3:10 PM GMT-08:00 (5:10 PM CST your time)');
});
