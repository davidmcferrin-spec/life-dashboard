'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const root = path.join(__dirname, '..', '..');
const script = fs.readFileSync(path.join(root, 'public/assets/js/repos.js'), 'utf8');

function load() {
    const sandbox = { console };
    sandbox.globalThis = sandbox;
    vm.runInNewContext(script, sandbox);
    return sandbox.RepoDesk;
}

test('push sends confirm true and the page does not draw its own icons', () => {
    const desk = load();
    assert.equal(JSON.stringify(desk.pushBody(true)), JSON.stringify({ confirm: true }));
    assert.equal(JSON.stringify(desk.pushBody(false)), JSON.stringify({ confirm: false }));
    assert.equal(desk.pushBody('true').confirm, false);
    const lists = desk.fileLists({ staged: ['a.txt'], unstaged: [], untracked: ['.env'] });
    assert.equal(lists[0][1][0], 'a.txt');
    assert.equal(script.includes('<svg'), false);
    assert.equal(script.includes('window.confirm'), false);
    assert.equal(script.includes('window.alert'), false);
    assert.match(script, /setInterval\(load, 4000\)/);
    assert.match(script, /data-built/);
    assert.match(script, /refresh\(article, name\)/);
});
