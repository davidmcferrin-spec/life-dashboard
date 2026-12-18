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
    assert.equal(desk.githubPath(''), '/repos/github');
    assert.equal(desk.githubPath(' life '), '/repos/github?q=life');
    assert.equal(desk.visibilityLabel({ visibility: 'private', private: true }), 'Private');
    assert.equal(desk.visibilityLabel({ visibility: 'public' }), 'Public');
    assert.equal(desk.visibilityLabel({ visibility: 'internal' }), 'Private');
    const lists = desk.fileLists({ staged: ['a.txt'], unstaged: [], untracked: ['.env'] });
    assert.equal(lists[0][1][0], 'a.txt');
    assert.equal(script.includes('<svg'), false);
    assert.equal(script.includes('window.confirm'), false);
    assert.equal(script.includes('window.alert'), false);
    assert.match(script, /setInterval\(load, 4000\)/);
    assert.match(script, /\/repos\/github/);
    assert.match(script, /\/delete/);
    assert.match(script, /\/move/);
    assert.match(script, /data-delete-modal/);
    assert.match(script, /confirm: true/);
    assert.match(script, /event\.key !== 'Escape'/);
    const clonedNote = script.indexOf("githubNote.textContent = 'Cloned ");
    const refreshAfterClone = script.indexOf('return loadGithub();');
    assert.ok(refreshAfterClone !== -1 && clonedNote > refreshAfterClone);
    assert.equal(script.includes('window.confirm'), false);
    assert.match(script, /data-built/);
    assert.match(script, /refresh\(article, name\)/);
});

test('GitHub token help points at fine-grained and classic token pages', () => {
    const help = fs.readFileSync(path.join(root, 'templates/partials/github-token-help.php'), 'utf8');
    const repos = fs.readFileSync(path.join(root, 'templates/repos.php'), 'utf8');
    const settings = fs.readFileSync(path.join(root, 'templates/settings/agents.php'), 'utf8');
    assert.match(help, /https:\/\/github.com\/settings\/personal-access-tokens\/new/);
    assert.match(help, /https:\/\/github.com\/settings\/tokens/);
    assert.match(help, /target="_blank"/);
    assert.match(help, /rel="noopener noreferrer"/);
    assert.match(help, /Contents: Read and write for the selected repositories/);
    assert.match(help, /external-link\.svg/);
    assert.equal(help.includes('<svg'), false);
    assert.match(repos, /github-token-help\.php/);
    assert.match(repos, /token_set/);
    assert.match(repos, /\/settings\/agents#github-repos/);
    assert.match(settings, /id="github-repos"/);
    assert.match(settings, /name="root"/);
    assert.match(settings, /\/srv\/dev\/sandbox/);
    assert.match(repos, /data-repo-root/);
    assert.match(repos, /data-delete-modal/);
    assert.match(repos, /data-move-modal/);
    assert.match(repos, /data-github/);
    assert.equal(repos.includes('<svg'), false);
    assert.match(settings, /github-token-help\.php/);
});
