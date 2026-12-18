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
    const clonedNote = script.indexOf('githubNote.textContent = githubCloneNote');
    const refreshAfterClone = script.indexOf('return loadGithub();');
    assert.ok(refreshAfterClone !== -1 && clonedNote > refreshAfterClone);
    assert.equal(desk.manualCloneNote({ path: ' /srv/dev/sandbox/demo ' }), 'Cloned to /srv/dev/sandbox/demo.');
    assert.equal(desk.manualCloneNote({}), 'Cloned.');
    assert.equal(desk.manualCloneNote({ path: '   ' }), 'Cloned.');
    assert.equal(
        desk.githubCloneNote({ owner: 'davidmcferrin-spec', name: 'demo' }, { path: '/srv/dev/sandbox/demo' }),
        'Cloned davidmcferrin-spec/demo to /srv/dev/sandbox/demo.'
    );
    assert.equal(desk.githubCloneNote({ owner: 'davidmcferrin-spec', name: 'demo' }, null), 'Cloned davidmcferrin-spec/demo.');
    assert.equal(desk.localPath({ path: '/srv/dev/sandbox/demo' }), '/srv/dev/sandbox/demo');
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

test('local cards show the checkout path and both clone notes use the returned path', async () => {
    const css = fs.readFileSync(path.join(root, 'public/assets/css/repos.css'), 'utf8');
    assert.match(css, /\.repo-path \{[^}]*ui-monospace/);
    assert.match(css, /\.repo-path \{[^}]*overflow-wrap: anywhere/);
    assert.match(css, /\.repo-path\[hidden\] \{[^}]*display: none/);
    assert.match(css, /\.repo-card-row \.repo-card-head \{[^}]*min-width: 0/);

    let clonePath = '/srv/dev/sandbox/dash';
    const posts = [];
    const repos = [
        {
            name: 'life-dashboard',
            path: '/srv/dev/sandbox/life-dashboard',
            branch: 'main',
            dirty: false,
            head: 'abc123',
            remote: 'https://github.com/davidmcferrin-spec/life-dashboard.git',
        },
        { name: 'a&b', path: '/srv/dev/sandbox/a&b', branch: 'main', dirty: true },
        { name: 'missing', branch: 'main', dirty: false },
    ];
    const api = {
        get(url) {
            if (url === '/repos') return Promise.resolve({ repos });
            if (String(url).startsWith('/repos/github')) {
                return Promise.resolve({
                    repos: [{ owner: 'davidmcferrin-spec', name: 'demo', full_name: 'davidmcferrin-spec/demo', cloned: false }],
                });
            }
            return Promise.resolve({ name: 'life-dashboard', path: '/srv/dev/sandbox/life-dashboard', branch: 'main', dirty: false, staged: [], unstaged: [], untracked: [] });
        },
        post(url, body) {
            posts.push({ url, body });
            const result = { owner: body.owner, repo: body.repo, name: body.name || body.repo };
            if (clonePath) result.path = clonePath;
            return Promise.resolve(result);
        },
    };
    const page = bootRepos(api);
    await flush();
    const cards = page.list.children.map((card) => card.innerHTML);
    assert.equal(cards.length, 3);
    assert.match(cards[0], /class="repo-path" data-path>\/srv\/dev\/sandbox\/life-dashboard</);
    assert.match(cards[1], /class="repo-path" data-path>\/srv\/dev\/sandbox\/a&amp;b</);
    assert.match(cards[2], /class="repo-path" data-path hidden>/);
    assert.equal(cards[1].includes('/srv/dev/sandbox/a&b<'), false);

    page.form.repo.value = 'life-dashboard';
    page.form.name.value = 'dash';
    page.form.listeners.submit({ preventDefault() {}, currentTarget: page.form });
    await flush();
    assert.equal(page.cloneNote.textContent, 'Cloned to /srv/dev/sandbox/dash.');

    clonePath = '';
    page.form.listeners.submit({ preventDefault() {}, currentTarget: page.form });
    await flush();
    assert.equal(page.cloneNote.textContent, 'Cloned.');

    clonePath = '/srv/dev/sandbox/demo';
    const githubCard = page.githubList.children[0];
    githubCard.cloneButton.listeners.click();
    await flush();
    assert.equal(page.githubNote.textContent, 'Cloned davidmcferrin-spec/demo to /srv/dev/sandbox/demo.');

    clonePath = '';
    page.githubList.children[0].cloneButton.listeners.click();
    await flush();
    assert.equal(page.githubNote.textContent, 'Cloned davidmcferrin-spec/demo.');
    assert.equal(posts.length, 4);
});

function flush() {
    return new Promise((resolve) => setTimeout(resolve, 0));
}

function bootRepos(api) {
    const list = collection();
    const githubList = collection();
    const cloneNote = { textContent: '' };
    const githubNote = { textContent: 'Loading GitHub repositories…' };
    const listNote = { textContent: '' };
    const form = {
        owner: { value: 'davidmcferrin-spec' },
        repo: { value: '' },
        name: { value: '' },
        add_to_allowlist: { checked: false },
        listeners: {},
        addEventListener(type, fn) { this.listeners[type] = fn; },
    };
    const githubQuery = { value: '', addEventListener() {} };
    const githubRefresh = { disabled: false, addEventListener() {} };
    const page = {
        getAttribute(name) { return name === 'data-repo-root' ? '/srv/dev/sandbox' : null; },
        querySelector(sel) {
            const nodes = {
                '[data-list]': list,
                '[data-list-note]': listNote,
                '[data-clone-note]': cloneNote,
                '[data-github-list]': githubList,
                '[data-github-note]': githubNote,
                '[data-github-q]': githubQuery,
                '[data-github-refresh]': githubRefresh,
                '[data-clone]': form,
            };
            return nodes[sel] || null;
        },
        querySelectorAll() { return []; },
    };
    const button = () => ({ disabled: false, addEventListener() {} });
    const modal = (extra) => ({
        classList: { add() {}, remove() {}, contains() { return true; } },
        addEventListener() {},
        querySelector() { return Object.assign(button(), extra || {}); },
    });
    const document = {
        body: { classList: { add() {}, remove() {} } },
        addEventListener() {},
        querySelector(sel) {
            if (sel === '[data-repos]') return page;
            if (sel === '[data-delete-modal]') return modal();
            if (sel === '[data-move-modal]') return modal({ addEventListener() {}, querySelector() { return { disabled: false }; } });
            return null;
        },
    };
    const sandbox = {
        document,
        console,
        fetch() { return Promise.resolve({ ok: false, text() { return Promise.resolve(''); } }); },
        setInterval() { return 0; },
        clearTimeout() {},
        setTimeout() { return 0; },
        CSS: { escape(value) { return String(value); } },
        LD: { api },
    };
    sandbox.window = sandbox;
    sandbox.globalThis = sandbox;
    sandbox.document = document;
    sandbox.document.createElement = () => article();
    vm.runInNewContext(script, sandbox);
    return { list, githubList, cloneNote, githubNote, form };
}

function collection() {
    const node = { children: [] };
    node.appendChild = (child) => {
        node.children.push(child);
        return child;
    };
    node.querySelector = (sel) => {
        const match = /\[data-repo="([^"]+)"\]/.exec(sel);
        if (!match) return null;
        return node.children.find((child) => child.getAttribute('data-repo') === match[1]) || null;
    };
    node.querySelectorAll = (sel) => (sel === '[data-repo]' ? node.children.slice() : []);
    let html = '';
    Object.defineProperty(node, 'innerHTML', {
        get() { return html; },
        set(value) {
            html = String(value);
            node.children = [];
        },
    });
    return node;
}

function article() {
    const node = {
        className: '',
        attrs: {},
        classList: { toggle() {}, add() {}, remove() {} },
        setAttribute(key, value) { this.attrs[key] = String(value); },
        getAttribute(key) { return Object.prototype.hasOwnProperty.call(this.attrs, key) ? this.attrs[key] : null; },
        querySelector(sel) {
            if (sel === '[data-github-clone]') {
                if (!String(this.innerHTML).includes('data-github-clone')) return null;
                if (!this.cloneButton) this.cloneButton = { disabled: false, listeners: {}, addEventListener(type, fn) { this.listeners[type] = fn; } };
                return this.cloneButton;
            }
            if (!this.stubs) this.stubs = {};
            if (!this.stubs[sel]) {
                this.stubs[sel] = {
                    hidden: false,
                    textContent: '',
                    innerHTML: '',
                    disabled: false,
                    classList: { toggle() {}, add() {}, remove() {} },
                    setAttribute() {},
                    getAttribute() { return null; },
                    addEventListener() {},
                    querySelector() { return { disabled: false, addEventListener() {} }; },
                };
            }
            return this.stubs[sel];
        },
    };
    let html = '';
    Object.defineProperty(node, 'innerHTML', {
        get() { return html; },
        set(value) { html = String(value); },
    });
    return node;
}
