'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const Calendar = require('../../public/assets/js/calendar.js');
const Documents = require('../../public/assets/js/documents.js');

const event = (title, first, last, start, end) => ({
    title, first_day: first, last_day: last, all_day: !start, starts_at: start ? first + 'T' + start + ':00-06:00' : null, ends_at: end ? last + 'T' + end + ':00-06:00' : null,
});

test('an event over several days is on each day that is shown', () => {
    const trip = event('Trip', '2027-01-02', '2027-01-05', '18:00', '09:00');
    const days = Calendar.days([event('Lunch', '2027-01-04', '2027-01-04', '12:00', '13:00'), trip, event('Holiday', '2027-01-04', '2027-01-04')], '2027-01-04', '2027-01-31');
    assert.deepEqual(days.map(([day, list]) => [day, list.map((one) => one.title)]), [['2027-01-04', ['Trip', 'Holiday', 'Lunch']], ['2027-01-05', ['Trip']]]);
    assert.equal(Calendar.time(trip, '2027-01-02'), 'From 6:00 PM');
    assert.equal(Calendar.time(trip, '2027-01-04'), 'All day');
    assert.equal(Calendar.time(trip, '2027-01-05'), 'Until 9:00 AM');
});

test('times and days read as a person says them', () => {
    assert.equal(Calendar.time(event('A', '2027-01-04', '2027-01-04', '00:05', '12:30'), '2027-01-04'), '12:05 AM to 12:30 PM');
    assert.equal(Calendar.time(event('A', '2027-01-04', '2027-01-04', '09:00', '09:00'), '2027-01-04'), '9:00 AM');
    assert.equal(Calendar.dayName('2027-01-01', '2026-12-31'), 'Tomorrow');
    assert.match(Calendar.dayName('2027-01-05', '2026-12-31'), /Tuesday, Jan 5, 2027/);
    assert.equal(Calendar.shift('2027-03-14', 1), '2027-03-15');
});

test('documents are grouped by what needs doing first', () => {
    const paper = (name, state) => ({ name, state, kind_label: 'Warranty', owner: '', place: 'Drawer' });
    const list = [paper('Fridge', 'ok'), paper('Tag', 'expired')];
    assert.deepEqual(Documents.groups(list).map((group) => group[1]), ['Expired', 'Good for now']);
    assert.equal(Documents.detail(list[0]), 'Warranty · Kept in Drawer');
    assert.equal(Documents.count({ documents: list, expired: 1, soon: 0 }), '2 documents, 1 expired');
    assert.equal(Documents.count({ documents: [], expired: 0, soon: 0 }), 'Nothing logged yet.');
});
