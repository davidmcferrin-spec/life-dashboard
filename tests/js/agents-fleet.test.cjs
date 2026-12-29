'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const script = fs.readFileSync(path.join(__dirname, '..', '..', 'public/assets/js/agents-fleet.js'), 'utf8');

function element(tag) {
    const el = {
        tag,
        id: '',
        className: '',
        textContent: '',
        value: '',
        hidden: false,
        open: false,
        type: '',
        name: '',
        dataset: {},
        children: [],
        parent: null,
        listeners: {},
        classList: {
            add() {},
            remove() {},
        },
        appendChild(child) {
            child.parent = el;
            el.children.push(child);
            return child;
        },
        insertBefore(child) {
            child.parent = el;
            el.children.unshift(child);
            return child;
        },
        remove() {
            if (!el.parent) return;
            el.parent.children = el.parent.children.filter((item) => item !== el);
            el.parent = null;
        },
        addEventListener(type, fn) {
            el.listeners[type] = fn;
        },
        querySelector(selector) {
            return walk(el, selector)[0] || null;
        },
        querySelectorAll(selector) {
            return walk(el, selector);
        },
    };
    return el;
}

function matches(el, selector) {
    if (selector.startsWith('[data-job="')) {
        const id = selector.slice('[data-job="'.length, -2);
        return el.dataset.job === id;
    }
    if (selector === '[data-job]') return Boolean(el.dataset.job);
    if (selector.startsWith('[data-field="')) {
        const name = selector.slice('[data-field="'.length, -2);
        return el.dataset.field === name;
    }
    if (selector === '[data-approve]') return Boolean(el.dataset.approve);
    if (selector === '[data-reject]') return Boolean(el.dataset.reject);
    if (selector === '[data-empty]') return el.dataset.empty === '1';
    if (selector === 'input[name="confirm"]') return el.tag === 'input' && el.name === 'confirm';
    if (selector === 'details.agents-diff-wrap') return el.tag === 'details' && el.className === 'agents-diff-wrap';
    if (selector === 'details.agents-tests-wrap') return el.tag === 'details' && el.className === 'agents-tests-wrap';
    if (selector === 'details.agents-output-wrap') return el.tag === 'details' && el.className === 'agents-output-wrap';
    if (selector === 'pre') return el.tag === 'pre';
    return false;
}

function walk(el, selector) {
    const found = [];
    for (const child of el.children || []) {
        if (matches(child, selector)) found.push(child);
        found.push(...walk(child, selector));
    }
    return found;
}

test('agents poll patches a job and keeps the approval checkbox and an open diff', async () => {
    const ids = {};
    const document = {
        hidden: false,
        listeners: {},
        createElement: element,
        createTextNode(text) {
            return { tag: 'text', textContent: text, children: [], dataset: {} };
        },
        getElementById(id) {
            return ids[id];
        },
        addEventListener(type, fn) {
            document.listeners[type] = fn;
        },
    };
    for (const id of ['agents-app', 'agents-error', 'agents-opencode', 'agents-ollama', 'agents-hermes', 'agents-access', 'agents-totals', 'agents-runs', 'agents-job-list', 'agents-repo', 'agents-queue', 'agents-send', 'agents-poll', 'agents-stop', 'agents-ask', 'agents-output']) {
        ids[id] = element(id === 'agents-queue' || id === 'agents-send' || id === 'agents-ask' ? 'form' : 'div');
        ids[id].id = id;
    }
    ids['agents-repo'].tag = 'select';
    let jobs = [{
        id: 7,
        kind: 'review',
        title: 'First pass',
        status: 'pending_approval',
        model: 'ollama/lifedash-coder',
        diff: 'diff --git a/a b/a',
        tests: '',
        output: 'Wrote hello.c',
        error: '',
        repo: 'demo',
    }];
    const gets = [];
    let interval = null;
    const window = {
        LD: {
            esc: (value) => String(value),
            api: {
                get(url) {
                    gets.push(url);
                    if (url === '/agents/status') {
                        return Promise.resolve({ opencode: { repos: [{ name: 'demo', path: '/srv/dev/demo' }] }, concurrency: { running: 0, limit: 1 } });
                    }
                    if (url === '/agents/activity') {
                        return Promise.resolve({ totals: { span: 'all_time', runs: 1, total_tokens: 4, cost_usd: '0.000000' }, runs: [] });
                    }
                    if (url === '/agents/opencode/jobs') return Promise.resolve({ jobs });
                    return Promise.resolve({});
                },
                post() {
                    return Promise.resolve({});
                },
            },
        },
        setInterval(fn) {
            interval = fn;
            return 1;
        },
        clearInterval() {
            interval = null;
        },
    };
    vm.runInNewContext(script, { document, window });
    await new Promise((resolve) => setImmediate(resolve));
    const article = ids['agents-job-list'].querySelector('[data-job="7"]');
    const box = article.querySelector('input[name="confirm"]');
    const diff = article.querySelector('details.agents-diff-wrap');
    box.checked = true;
    diff.open = true;
    jobs = [{ ...jobs[0], status: 'pending_approval', diff: 'diff --git a/a b/a\n+line', output: 'Wrote hello.c\nagain' }];
    document.hidden = true;
    interval();
    await new Promise((resolve) => setImmediate(resolve));
    assert.equal(box.checked, true);
    assert.equal(diff.open, true);
    assert.equal(gets.filter((url) => url === '/agents/opencode/jobs').length, 1);
    document.hidden = false;
    interval();
    await new Promise((resolve) => setImmediate(resolve));
    assert.equal(box.checked, true);
    assert.equal(diff.open, true);
    assert.equal(diff.querySelector('pre').textContent, 'diff --git a/a b/a\n+line');
    assert.equal(article.querySelector('details.agents-output-wrap').querySelector('pre').textContent, 'Wrote hello.c\nagain');
    assert.equal(article.querySelector('[data-field="status"]').textContent, 'pending_approval');
    assert.match(ids['agents-totals'].textContent, /^All time:/);
    assert.equal(document.hidden, false);
});

test('agents status names the LAN web UI port', async () => {
    const ids = {};
    const document = {
        hidden: true,
        listeners: {},
        createElement: element,
        createTextNode(text) {
            return { tag: 'text', textContent: text, children: [], dataset: {} };
        },
        getElementById(id) {
            return ids[id];
        },
        addEventListener() {},
    };
    for (const id of ['agents-app', 'agents-error', 'agents-opencode', 'agents-ollama', 'agents-hermes', 'agents-access', 'agents-totals', 'agents-runs', 'agents-job-list', 'agents-repo', 'agents-queue', 'agents-send', 'agents-poll', 'agents-stop', 'agents-ask', 'agents-output']) {
        ids[id] = element('div');
        ids[id].id = id;
    }
    ids['agents-repo'].tag = 'select';
    const window = {
        LD: {
            esc: (value) => String(value),
            api: {
                get(url) {
                    if (url === '/agents/status') {
                        return Promise.resolve({
                            opencode: { server: { port: 4100, url: 'http://127.0.0.1:4100' }, repos: [] },
                            ollama: {},
                            hermes: { gateway: {}, sessions: [] },
                            concurrency: { running: 0, limit: 1 },
                            access: { detail: 'OpenCode web UI listens on 0.0.0.0 port 4096 with basic auth.' },
                        });
                    }
                    if (url === '/agents/activity') return Promise.resolve({ totals: {}, runs: [] });
                    if (url === '/agents/opencode/jobs') return Promise.resolve({ jobs: [] });
                    return Promise.resolve({});
                },
                post() { return Promise.resolve({}); },
            },
        },
        setInterval() { return 1; },
        clearInterval() {},
    };
    vm.runInNewContext(script, { document, window });
    await new Promise((resolve) => setImmediate(resolve));
    // The card says what is running. How to reach the web UI is in the note under it.
    assert.match(ids['agents-opencode'].innerHTML, /Running 0 of 1 on this machine/);
    assert.equal(ids['agents-opencode'].innerHTML.includes('4100'), false);
    assert.equal(ids['agents-opencode'].innerHTML.includes('127.0.0.1'), false);
    assert.match(ids['agents-access'].textContent, /port 4096/);
});

test('the queue worker starts from the saved default and later polls leave it', async () => {
    const ids = {};
    const document = {
        hidden: true,
        listeners: {},
        createElement: element,
        createTextNode(text) {
            return { tag: 'text', textContent: text, children: [], dataset: {} };
        },
        getElementById(id) {
            return ids[id];
        },
        addEventListener(type, fn) {
            document.listeners[type] = fn;
        },
    };
    for (const id of ['agents-app', 'agents-error', 'agents-opencode', 'agents-ollama', 'agents-hermes', 'agents-access', 'agents-totals', 'agents-runs', 'agents-job-list', 'agents-repo', 'agents-backend', 'agents-queue', 'agents-send', 'agents-poll', 'agents-stop', 'agents-ask', 'agents-output']) {
        ids[id] = element('div');
        ids[id].id = id;
    }
    ids['agents-repo'].tag = 'select';
    ids['agents-backend'].tag = 'select';
    ids['agents-backend'].value = 'opencode';
    let backend = 'claude';
    const window = {
        LD: {
            esc: (value) => String(value),
            api: {
                get(url) {
                    if (url === '/agents/status') {
                        return Promise.resolve({
                            opencode: { backend, repos: [] },
                            ollama: {},
                            hermes: { gateway: {}, sessions: [] },
                            concurrency: { running: 0, limit: 1 },
                        });
                    }
                    if (url === '/agents/activity') return Promise.resolve({ totals: {}, runs: [] });
                    if (url === '/agents/opencode/jobs') return Promise.resolve({ jobs: [] });
                    return Promise.resolve({});
                },
                post() { return Promise.resolve({}); },
            },
        },
        setInterval() { return 1; },
        clearInterval() {},
    };
    vm.runInNewContext(script, { document, window });
    await new Promise((resolve) => setImmediate(resolve));
    assert.equal(ids['agents-backend'].value, 'claude');
    ids['agents-backend'].value = 'grok';
    backend = 'opencode';
    document.hidden = false;
    document.listeners.visibilitychange();
    await new Promise((resolve) => setImmediate(resolve));
    assert.equal(ids['agents-backend'].value, 'grok');
});
