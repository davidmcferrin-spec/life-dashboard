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

test('a settings save changes what is covered', () => {
    assert.deepEqual(keys.fromSettings({ theme: 'dark', privacy_money: true, privacy_calls: false, privacy_health: true }), ['money', 'health']);
});
