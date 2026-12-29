'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const view = require('../../public/assets/js/shopping.js');

const items = [
    { id: 1, list_id: 1, name: 'milk', category: 'Dairy', bought: false, quantity: 1, unit: null },
    { id: 2, list_id: 1, name: 'rice', category: 'Pantry', bought: true, quantity: 2, unit: 'lb' },
    { id: 3, list_id: 2, name: 'tape', category: 'Other', bought: false, quantity: 1, unit: null },
];

test('a bought item stays in its aisle while it can be undone, then moves', () => {
    const held = view.split(items, 0, new Set([2]), ['Dairy', 'Pantry', 'Other']);
    assert.ok(JSON.stringify(held.groups).includes('rice'));
    const later = view.split(items, 0, new Set(), ['Dairy', 'Pantry', 'Other']);
    assert.equal(JSON.stringify(later.groups).includes('rice'), false);
    assert.equal(later.bought.length, 1);
    assert.equal(later.open, 2);
    assert.equal(view.split(items, 2, new Set(), ['Other']).open, 1);
});

test('Home reads its panels in the background and never reloads the page', () => {
    const js = fs.readFileSync(path.join(__dirname, '../../public/assets/js/home-briefing.js'), 'utf8');
    assert.match(js, /\/api\/v1\/home\/briefing\?view=1/);
    assert.match(js, /data-live/);
    assert.match(js, /visibilitychange/);
    assert.equal(js.includes('location.reload'), false);
});
