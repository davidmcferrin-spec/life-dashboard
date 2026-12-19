'use strict';

const assert = require('node:assert/strict');
const path = require('node:path');
const test = require('node:test');

function element(tag) {
    return {
        tag,
        attrs: {},
        hidden: false,
        classList: classList(),
        children: [],
        value: '',
        required: false,
        textContent: '',
        label: '',
        parentNode: null,
        setAttribute(name, value) {
            this.attrs[name] = String(value);
        },
        removeAttribute(name) {
            delete this.attrs[name];
        },
        getAttribute(name) {
            return Object.prototype.hasOwnProperty.call(this.attrs, name) ? this.attrs[name] : null;
        },
        appendChild(child) {
            child.parentNode = this;
            this.children.push(child);
            return child;
        },
        replaceChildren() {
            this.children = [];
        },
        querySelector(selector) {
            const name = selector.replace(/[\[\]"]/g, '').replace('data-', '');
            const want = name.replace(/-([a-z])/g, (_, letter) => letter.toUpperCase());
            return this.children.find((child) => child.role === want) || null;
        },
    };
}

function classList() {
    const set = new Set();
    return {
        add(name) { set.add(name); },
        remove(name) { set.delete(name); },
        toggle(name, on) { if (on) set.add(name); else set.delete(name); },
        contains(name) { return set.has(name); },
    };
}

const { OpenCodeModelField } = require(path.join(__dirname, '..', '..', 'public/assets/js/settings-agents.js'));
global.document = { createElement: element };

function field(saved) {
    const root = element('div');
    const select = element('select');
    select.role = 'opencodeModelSelect';
    select.hidden = true;
    select.classList.add('hidden');
    const text = element('input');
    text.role = 'opencodeModelText';
    text.attrs.name = 'model';
    text.value = saved;
    text.required = true;
    const note = element('p');
    note.role = 'opencodeModelsNote';
    root.appendChild(select);
    root.appendChild(text);
    root.appendChild(note);
    return root;
}

const providers = [
    { provider: 'ollama', models: ['ollama/lifedash-coder'] },
    { provider: 'anthropic', models: ['anthropic/claude-sonnet-4-5'] },
    { provider: 'xai', models: ['xai/grok-4'] },
    { provider: 'opencode', models: ['opencode/big-pickle'] },
];

test('live models group by provider and select the saved model', () => {
    const root = field('anthropic/claude-sonnet-4-5');
    const next = OpenCodeModelField.apply(root, { reachable: true, providers });
    assert.equal(next.mode, 'select');
    assert.deepEqual(next.groups.map((group) => group.provider), ['ollama', 'anthropic', 'xai', 'opencode']);
    const select = root.querySelector('[data-opencode-model-select]');
    const text = root.querySelector('[data-opencode-model-text]');
    assert.equal(select.getAttribute('name'), 'model');
    assert.equal(select.value, 'anthropic/claude-sonnet-4-5');
    assert.equal(text.getAttribute('name'), null);
    assert.equal(select.hidden, false);
    assert.equal(text.hidden, true);
    assert.equal(select.children.length, 4);
    assert.deepEqual(select.children.map((group) => group.label), ['ollama', 'anthropic', 'xai', 'opencode']);
});

test('an unreachable server keeps the typed model', () => {
    const root = field('ollama/lifedash-coder');
    const next = OpenCodeModelField.apply(root, {
        reachable: false,
        providers: [],
        detail: 'OpenCode is not answering on 127.0.0.1:4096.',
    });
    assert.equal(next.mode, 'fallback');
    assert.equal(next.reason, 'unreachable');
    const select = root.querySelector('[data-opencode-model-select]');
    const text = root.querySelector('[data-opencode-model-text]');
    assert.equal(text.getAttribute('name'), 'model');
    assert.equal(text.value, 'ollama/lifedash-coder');
    assert.equal(text.required, true);
    assert.equal(select.getAttribute('name'), null);
    assert.equal(select.hidden, true);
    assert.equal(root.querySelector('[data-opencode-models-note]').textContent, 'OpenCode is not answering on 127.0.0.1:4096.');
});

test('a saved model missing from the live list stays editable', () => {
    const root = field('ollama/custom-coder');
    const next = OpenCodeModelField.apply(root, { reachable: true, providers });
    assert.equal(next.mode, 'fallback');
    assert.equal(next.reason, 'missing');
    const select = root.querySelector('[data-opencode-model-select]');
    const text = root.querySelector('[data-opencode-model-text]');
    assert.equal(text.getAttribute('name'), 'model');
    assert.equal(text.value, 'ollama/custom-coder');
    assert.equal(select.getAttribute('name'), null);
    assert.equal(select.hidden, false);
    assert.equal(text.hidden, false);
    assert.match(root.querySelector('[data-opencode-models-note]').textContent, /not in the live list/);
});

test('an enabled auto router is listed above the providers', () => {
    const root = field('router/auto');
    const next = OpenCodeModelField.apply(root, { reachable: true, providers }, ['router/auto']);
    assert.equal(next.mode, 'select');
    assert.equal(next.groups[0].provider, 'routing');
    assert.deepEqual(next.groups[0].models, ['router/auto']);
    const select = root.querySelector('[data-opencode-model-select]');
    assert.equal(select.value, 'router/auto');
    assert.equal(select.children[0].label, 'routing');
});

test('an optional blank slot stays on Default', () => {
    const root = field('');
    root.setAttribute('data-model-optional', '1');
    root.setAttribute('data-model-name', 'model_quick');
    const next = OpenCodeModelField.apply(root, { reachable: true, providers }, ['router/auto']);
    assert.equal(next.mode, 'select');
    const select = root.querySelector('[data-opencode-model-select]');
    const text = root.querySelector('[data-opencode-model-text]');
    assert.equal(select.getAttribute('name'), 'model_quick');
    assert.equal(select.value, '');
    assert.equal(text.getAttribute('name'), null);
    assert.equal(select.children[0].textContent, 'Default');
});

test('a blank required model stays required when the server is down', () => {
    const root = field('');
    const next = OpenCodeModelField.apply(root, { reachable: false, providers: [], detail: 'down' });
    assert.equal(next.reason, 'unreachable');
    assert.equal(root.querySelector('[data-opencode-model-text]').required, true);
    assert.equal(root.querySelector('[data-opencode-model-text]').getAttribute('name'), 'model');
});

test('refresh and a plugin change keep an unsaved select choice', async () => {
    const root = field('ollama/lifedash-coder');
    const button = element('button');
    const plugin = element('select');
    plugin.value = 'none';
    const form = element('form');
    function listen(node) {
        node.listeners = {};
        node.addEventListener = (type, fn) => { node.listeners[type] = fn; };
    }
    listen(button);
    listen(plugin);
    const select = root.querySelector('[data-opencode-model-select]');
    listen(select);
    form.querySelector = (selector) => {
        if (selector === '[data-opencode-models-refresh]') return button;
        if (selector === '[data-opencode-router-plugin]') return plugin;
        return null;
    };
    form.querySelectorAll = (selector) => (selector === '[data-opencode-model-field]' ? [root] : []);
    root.closest = () => form;
    let loads = 0;
    OpenCodeModelField.bind(root, async () => {
        loads += 1;
        return { reachable: true, providers };
    });
    await new Promise((resolve) => setImmediate(resolve));
    assert.equal(select.value, 'ollama/lifedash-coder');
    select.value = 'xai/grok-4';
    select.listeners.change();
    assert.equal(root.querySelector('[data-opencode-model-text]').value, 'xai/grok-4');
    await button.listeners.click({ preventDefault() {} });
    assert.equal(select.value, 'xai/grok-4');
    plugin.value = 'opencode-auto-model';
    plugin.listeners.change();
    assert.equal(select.value, 'xai/grok-4');
    assert.equal(select.children[0].label, 'routing');
    assert.equal(loads, 2);
});
