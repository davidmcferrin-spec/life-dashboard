'use strict';

const assert = require('node:assert/strict');
const test = require('node:test');
const keys = require('../../public/assets/js/privacy.js');

test('Alt+P works by the physical key and leaves other shortcuts alone', () => {
    const press = (extra) => keys.isHotKey({ altKey: true, ctrlKey: false, metaKey: false, shiftKey: false, code: 'KeyP', key: 'π', ...extra });
    assert.equal(press({}), true);
    for (const extra of [{ altKey: false }, { ctrlKey: true }, { metaKey: true }, { shiftKey: true }, { code: 'KeyO' }]) {
        assert.equal(press(extra), false, JSON.stringify(extra));
    }
});

test('a settings save changes what is hidden', () => {
    assert.deepEqual(keys.fromSettings({ theme: 'dark', privacy_money: true, privacy_calls: false, privacy_health: true }), ['money', 'health']);
});

test('the panels left share the columns the hidden ones used', () => {
    assert.deepEqual(keys.fill([4, 2], 6), [4, 2]);
    assert.deepEqual(keys.fill([4, 2, 2], 6), [4, 2, 6]);
    assert.deepEqual(keys.fill([4, 2, 2, 2], 6), [4, 2, 3, 3]);
    assert.deepEqual(keys.fill([4, 4], 6), [6, 6]);
    assert.deepEqual(keys.fill([], 6), []);
});

test('the widgets left close up without overlapping or changing size', () => {
    const items = [
        { id: 1, x: 6, y: 0, w: 6, h: 4 },
        { id: 2, x: 0, y: 10, w: 6, h: 2 },
        { id: 3, x: 0, y: 14, w: 12, h: 3 },
    ];
    const placed = keys.pack(items, 12);
    assert.deepEqual(placed, [
        { id: 1, x: 0, y: 0, w: 6, h: 4 },
        { id: 2, x: 6, y: 0, w: 6, h: 2 },
        { id: 3, x: 0, y: 4, w: 12, h: 3 },
    ]);
    assert.equal(items[0].x, 6);
});

test('the greeting counts only the rows still on the page', () => {
    assert.deepEqual([0, 1, 3].map(keys.needsLine), ['', 'One thing needs you.', '3 things need you.']);
});
