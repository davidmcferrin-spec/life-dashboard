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

test('a drawer save error stays in the open form', function () {
    assert.match(close, /id="tool-settings-error"[^>]*role="alert"/);
    assert.match(js, /tool-settings-error/);
    assert.match(js, /line\.hidden = false/);
});

test('reopening the drawer clears the last save error', function () {
    const start = js.indexOf('    function openDrawer() {');
    const source = js.slice(start, js.indexOf('    function closeDrawer() {', start));
    assert.match(source, /tool-settings-error/);
    assert.match(source, /line\.hidden = true/);
    assert.match(source, /line\.textContent = ''/);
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

function failure(openForm) {
    const start = js.indexOf('    /** The error line of the open dialog');
    const source = js.slice(start, js.indexOf('    window.GlassShell = {', start));
    const inserted = [];
    const buttons = {};
    const form = {
        querySelector: function (selector) {
            if (selector === '[type="submit"]') return { parentElement: buttons };
            return openForm === 'with line' ? line : null;
        },
        insertBefore: function (node, before) { inserted.push([node, before]); }
    };
    buttons.parentElement = form;
    const line = { textContent: '', hidden: true };
    const document = {
        addEventListener: function () {},
        querySelector: function (selector) { return openForm && selector === '.app-modal:not(.hidden) form' ? form : null; },
        createElement: function () { return { setAttribute: function (name, value) { this[name] = value; } }; }
    };
    const fail = new Function('document', source + 'return showFailure;')(document);
    const shown = new Set(['hidden']);
    const page = { textContent: '', hidden: true, classList: { remove: function (name) { shown.delete(name); } } };
    return { fail: fail, page: page, shown: shown, line: line, inserted: inserted, buttons: buttons };
}

test('a page error shows on the page when no form is open', function () {
    const run = failure(null);
    run.fail(run.page, { message: 'The list did not load.' });
    assert.equal(run.page.textContent, 'The list did not load.');
    assert.equal(run.page.hidden, false);
    assert.equal(run.shown.has('hidden'), false);
});

test('an error shows in the open form and not behind it', function () {
    const run = failure('with line');
    run.fail(run.page, { message: 'Refused.', fields: { name: 'Name is taken.' } });
    assert.equal(run.line.textContent, 'Name is taken.');
    assert.equal(run.line.hidden, false);
    assert.equal(run.page.textContent, '');
});

test('a dialog with no error line gets one above its buttons', function () {
    const run = failure('without line');
    run.fail(run.page, { message: 'Enter a quantity above zero.' });
    assert.equal(run.inserted.length, 1);
    assert.equal(run.inserted[0][0].textContent, 'Enter a quantity above zero.');
    assert.equal(run.inserted[0][0].role, 'alert');
    assert.equal(run.inserted[0][1], run.buttons);
});

test('every page error line stays in view and goes through one function', function () {
    const css = fs.readFileSync(path.join(root, 'public/assets/css/glass.css'), 'utf8');
    assert.match(css, /\.ld-error\[role="alert"\] \{\s*position: sticky; top: 8px; bottom: 8px;/);
    const pages = [];
    (function walk(dir) {
        fs.readdirSync(dir, { withFileTypes: true }).forEach(function (entry) {
            const file = path.join(dir, entry.name);
            if (entry.isDirectory()) walk(file);
            else if (entry.name.endsWith('.php')) pages.push(file);
        });
    })(path.join(root, 'templates'));
    pages.forEach(function (file) {
        (fs.readFileSync(file, 'utf8').match(/<p id="[^"]*" class="ld-error[^>]*>/g) || []).forEach(function (tag) {
            assert.match(tag, /role="alert"/, path.relative(root, file) + ' ' + tag);
        });
    });
    ['audit', 'boards', 'digest', 'pantry', 'settings-pantry', 'travel'].forEach(function (name) {
        assert.match(fs.readFileSync(path.join(root, 'public/assets/js/' + name + '.js'), 'utf8'), /GlassShell\.fail\(/, name);
    });
});
