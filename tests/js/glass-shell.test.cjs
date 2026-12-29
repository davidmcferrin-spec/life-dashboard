'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');

const root = path.join(__dirname, '..', '..');
const js = fs.readFileSync(path.join(root, 'public/assets/js/glass-shell.js'), 'utf8');
const brief = fs.readFileSync(path.join(root, 'public/assets/js/home-briefing.js'), 'utf8');
const close = fs.readFileSync(path.join(root, 'templates/partials/glass-shell-close.php'), 'utf8');

test('drawer fields escape names and hide Save when empty', function () {
    assert.match(js, /escapeHtml\(field\.name\)/);
    assert.match(js, /save\.hidden = list\.length === 0/);
    const css = fs.readFileSync(path.join(root, 'public/assets/css/glass.css'), 'utf8');
    assert.match(css, /\.g-btn\[hidden\] \{ display: none !important; \}/);
    assert.match(js, /stopImmediatePropagation/);
    assert.match(js, /if \(!Object\.keys\(body\)\.length\) return;/);
});

test('palette ignores stale responses and failed actions use the banner', function () {
    assert.match(js, /paletteSeq/);
    assert.match(js, /AbortController/);
    assert.match(js, /if \(!result\.ok\)/);
    assert.match(js, /showBanner/);
});

test('dialogs trap focus and restore the trigger', function () {
    assert.match(close, /id="tool-settings"[^>]*role="dialog"/);
    assert.match(close, /aria-modal="true"/);
    assert.match(close, /aria-labelledby="tool-settings-title"/);
    assert.match(js, /trapTab/);
    assert.match(js, /restoreFocus/);
    assert.match(js, /event\.key !== 'Tab'/);
});

test('call returned refreshes the briefing in place', function () {
    assert.doesNotMatch(brief, /location\.reload/);
    assert.match(brief, /\/api\/v1\/home\/briefing/);
    assert.match(brief, /data-call-returned/);
    assert.match(brief, /data-live/);
});

test('the Health drawer is found even though it comes after this script', function () {
    assert.match(js, /function healthDrawer\(\) \{ return document\.getElementById\('health-settings'\); \}/);
    assert.doesNotMatch(js, /healthDrawer(?!\()/);
});
