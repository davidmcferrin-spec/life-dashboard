'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const Backup = require('../../public/assets/js/settings-backups.js');

test('the last backup is said plainly', () => {
    const last = { at: '2026-12-29T08:32:47Z', ok: true, offsite: false, message: '' };
    assert.equal(Backup.line({ last: null, running: false }, false), 'No backup has run on this server yet.');
    assert.equal(Backup.line({ last, running: true }, true), 'A backup is running now.');
    assert.match(Backup.line({ last, running: false }, false), /^Last backup worked, Dec 29.*It is on this server only\.$/);
    assert.match(Backup.line({ last: { ...last, offsite: true }, running: false }, false), /It was copied off this server\.$/);
    assert.match(Backup.line({ last: { ...last, ok: false, message: 'the copy failed' }, running: false }, false), /^The last backup failed.*: the copy failed\.$/);
});
