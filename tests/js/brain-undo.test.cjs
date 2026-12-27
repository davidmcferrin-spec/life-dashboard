'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');
const undo = require('../../public/assets/js/brain-undo.js');
const blocks = require('../../public/assets/js/brain-blocks.js');

const root = path.join(__dirname, '..', '..');
const script = fs.readFileSync(path.join(root, 'public/assets/js/brain.js'), 'utf8');
const template = fs.readFileSync(path.join(root, 'templates/brain.php'), 'utf8');

function entry(title, body) {
    return { title, body, caret: { where: 'title', offset: title.length } };
}

test('typing coalesces until a pause, and a structural edit is its own step', () => {
    let now = 0;
    const stack = undo.create({ now: () => now, coalesceMs: 800, limit: 150 });
    stack.reset(entry('Home', 'Hello'));
    now = 10;
    stack.record(entry('Home', 'Hello!'), 'type');
    now = 20;
    stack.record(entry('Home', 'Hello!?'), 'type');
    assert.equal(stack.depth().undo, 1);
    now = 900;
    stack.record(entry('Home', 'Hello!? '), 'type');
    assert.equal(stack.depth().undo, 2);
    stack.record(entry('Home', 'Hello!?\n'), 'struct');
    assert.equal(stack.depth().undo, 3);
    assert.equal(stack.undo().body, 'Hello!? ');
    assert.equal(stack.undo().body, 'Hello!?');
    assert.equal(stack.undo().body, 'Hello');
    assert.equal(stack.canUndo(), false);
});

test('a new edit after undo clears redo, reset drops both stacks, and depth stays capped', () => {
    const stack = undo.create({ limit: 3, coalesceMs: 0 });
    stack.reset(entry('A', '1'));
    stack.record(entry('A', '2'), 'struct');
    stack.record(entry('A', '3'), 'struct');
    stack.record(entry('A', '4'), 'struct');
    stack.record(entry('A', '5'), 'struct');
    assert.equal(stack.depth().undo, 3);
    assert.equal(stack.undo().body, '4');
    assert.equal(stack.canRedo(), true);
    stack.record(entry('A', '4b'), 'struct');
    assert.equal(stack.canRedo(), false);
    stack.reset(entry('B', 'next'));
    assert.equal(stack.canUndo(), false);
    assert.equal(stack.canRedo(), false);
    assert.equal(stack.current().title, 'B');
});

test('the vault template ships undo and redo controls with vendored Lucide icons', () => {
    assert.match(template, /id="brain-undo"/);
    assert.match(template, /id="brain-redo"/);
    assert.match(template, /aria-label="Undo"/);
    assert.match(template, /aria-label="Redo"/);
    assert.match(template, /vendor\/lucide\/undo-2\.svg/);
    assert.match(template, /vendor\/lucide\/redo-2\.svg/);
    assert.match(template, /brain-undo\.js/);
    const redo = fs.readFileSync(path.join(root, 'public/assets/vendor/lucide/redo-2.svg'), 'utf8');
    assert.match(redo, /lucide-static v1\.61\.0 - ISC/);
    assert.match(redo, /class="lucide lucide-redo-2"/);
});

function camelData(name) {
    return name.replace(/-([a-z])/g, (_, letter) => letter.toUpperCase());
}

function matches(el, selector) {
    if (!selector) return false;
    if (selector.includes(',')) return selector.split(',').some((part) => matches(el, part.trim()));
    const parts = selector.match(/(\[[^\]]+\]|\.[A-Za-z0-9_-]+|#[A-Za-z0-9_-]+|[A-Za-z0-9_-]+)/g) || [];
    return parts.every((part) => {
        if (part.startsWith('.')) return el.classList.contains(part.slice(1));
        if (part.startsWith('#')) return el.id === part.slice(1);
        if (part.startsWith('[')) {
            const body = part.slice(1, -1);
            const eq = body.indexOf('=');
            if (eq === -1) return el.getAttribute(body) != null || (body.startsWith('data-') && el.dataset[camelData(body.slice(5))] != null);
            const name = body.slice(0, eq);
            const value = body.slice(eq + 1).replace(/^"/, '').replace(/"$/, '');
            if (name.startsWith('data-')) return String(el.dataset[camelData(name.slice(5))] || '') === value;
            return String(el.getAttribute(name) || '') === value;
        }
        return el.tag === part;
    });
}

function makeDom() {
    const state = { active: null };
    function make(tag) {
        const classes = new Set();
        const attrs = {};
        const dataset = {};
        const listeners = {};
        const el = {
            tag,
            id: '',
            hidden: false,
            value: '',
            textContent: '',
            disabled: false,
            readOnly: false,
            isContentEditable: false,
            spellcheck: true,
            children: [],
            parent: null,
            dataset,
            attrs,
            style: {},
            classList: {
                add(name) { classes.add(name); },
                remove(name) { classes.delete(name); },
                toggle(name, on) {
                    const force = on === undefined ? !classes.has(name) : Boolean(on);
                    if (force) classes.add(name);
                    else classes.delete(name);
                    return force;
                },
                contains(name) { return classes.has(name); },
            },
            setAttribute(name, value) {
                attrs[name] = String(value);
                if (name === 'id') el.id = String(value);
                if (name.startsWith('data-')) dataset[camelData(name.slice(5))] = String(value);
                if (name === 'contenteditable') {
                    el.isContentEditable = value !== 'false';
                }
            },
            getAttribute(name) {
                return Object.prototype.hasOwnProperty.call(attrs, name) ? attrs[name] : null;
            },
            addEventListener(type, fn) {
                (listeners[type] ||= []).push(fn);
            },
            dispatch(type, event) {
                const ev = event || {};
                if (!ev.target) ev.target = el;
                if (typeof ev.preventDefault !== 'function') ev.preventDefault = () => { ev.defaultPrevented = true; };
                return (listeners[type] || []).map((fn) => fn(ev));
            },
            focus() { state.active = el; },
            appendChild(child) {
                if (child && child.fragment) {
                    child.children.forEach((node) => el.appendChild(node));
                    child.children = [];
                    return child;
                }
                el.children.push(child);
                child.parent = el;
                return child;
            },
            contains(node) {
                let cur = node;
                while (cur) {
                    if (cur === el) return true;
                    cur = cur.parent;
                }
                return false;
            },
            closest(selector) {
                let node = el;
                while (node) {
                    if (matches(node, selector)) return node;
                    node = node.parent;
                }
                return null;
            },
            querySelector(selector) {
                return el.querySelectorAll(selector)[0] || null;
            },
            querySelectorAll(selector) {
                const found = [];
                const walk = (node) => {
                    (node.children || []).forEach((child) => {
                        if (matches(child, selector)) found.push(child);
                        walk(child);
                    });
                };
                walk(el);
                return found;
            },
        };
        Object.defineProperty(el, 'className', {
            get() { return Array.from(classes).join(' '); },
            set(value) {
                classes.clear();
                String(value || '').split(/\s+/).filter(Boolean).forEach((name) => classes.add(name));
            },
        });
        Object.defineProperty(el, 'contentEditable', {
            get() { return attrs.contenteditable || 'false'; },
            set(value) {
                attrs.contenteditable = String(value);
                el.isContentEditable = String(value) !== 'false';
            },
        });
        Object.defineProperty(el, 'textContent', {
            get() {
                if (el.children.length) return el.children.map((child) => child.textContent || '').join('');
                return el._text || '';
            },
            set(value) {
                el._text = String(value == null ? '' : value);
                el.children = [];
            },
        });
        return el;
    }

    const body = make('body');
    const document = {
        body,
        get activeElement() { return state.active; },
        createElement(tag) { return make(tag); },
        createDocumentFragment() {
            const frag = make('fragment');
            frag.fragment = true;
            return frag;
        },
        createRange() {
            return {
                setStart() {},
                collapse() {},
            };
        },
        addEventListener() {},
    };
    return { document, state, make };
}

test('block split and delete are structural edits the stack can reverse', () => {
    const previous = { document: global.document, window: global.window };
    const dom = makeDom();
    global.document = dom.document;
    global.window = {
        getSelection() { return null; },
    };
    try {
        const host = dom.make('div');
        const changes = [];
        const editor = blocks.mount(host, {
            onChange(markdown, meta) { changes.push({ markdown, kind: meta && meta.kind }); },
        });
        editor.load('Hello');
        const field = host.querySelector('[data-field="text"]');
        field.focus();
        host.dispatch('keydown', { key: 'Enter', target: field, preventDefault() {} });
        assert.equal(changes.at(-1).kind, 'struct');
        assert.match(editor.markdown(), /Hello/);
        const afterSplit = editor.markdown();
        const stack = undo.create({ coalesceMs: 0 });
        stack.reset({ title: 'Home', body: 'Hello' });
        stack.record({ title: 'Home', body: afterSplit }, 'struct');
        editor.load(stack.undo().body);
        assert.equal(editor.markdown(), 'Hello');
        editor.load(afterSplit);
        const empty = host.querySelectorAll('[data-field="text"]').find((node) => (node.textContent || '') === '');
        if (empty) {
            empty.focus();
            host.dispatch('keydown', { key: 'Backspace', target: empty, preventDefault() {} });
            assert.equal(changes.at(-1).kind, 'struct');
        }
        const typed = host.querySelector('[data-field="text"]');
        typed.textContent = 'Hello!';
        host.dispatch('input', { target: typed });
        assert.equal(changes.at(-1).kind, 'type');
    } finally {
        global.document = previous.document;
        global.window = previous.window;
    }
});

async function flush() {
    for (let i = 0; i < 8; i += 1) {
        await new Promise((resolve) => setImmediate(resolve));
    }
}

function element(dataset) {
    const listeners = {};
    const classes = new Set();
    return {
        hidden: false,
        value: '',
        textContent: '',
        innerHTML: '',
        readOnly: false,
        disabled: false,
        checked: false,
        dataset: dataset || {},
        style: {},
        attrs: {},
        classList: {
            add(name) { classes.add(name); },
            remove(name) { classes.delete(name); },
            toggle(name, on) {
                const force = on === undefined ? !classes.has(name) : Boolean(on);
                if (force) classes.add(name);
                else classes.delete(name);
                return force;
            },
            contains(name) { return classes.has(name); },
        },
        addEventListener(type, fn) {
            (listeners[type] ||= []).push(fn);
        },
        dispatch(type, event) {
            return Promise.all((listeners[type] || []).map((fn) => fn(event || {})));
        },
        setAttribute(name, value) {
            this.attrs[name] = value;
        },
        querySelector() { return null; },
        querySelectorAll() { return []; },
        focus() {},
        setSelectionRange() {},
    };
}

function page(id, title, body) {
    return {
        id,
        title,
        body,
        kind: 'note',
        slug: title.toLowerCase(),
        folder_id: null,
        updated_at: '2026-10-23T00:00:00Z',
        breadcrumbs: [],
        links: [],
        backlinks: [],
        revisions: [{ version: 2, created_at: '2026-10-01T00:00:00Z' }],
    };
}

function boot() {
    const store = {
        7: page(7, 'Home', '# Hello'),
        8: page(8, 'Trip', '# Trip'),
    };
    const posts = [];
    const nodes = {};
    const editBtn = element({ brainTab: 'edit' });
    const previewBtn = element({ brainTab: 'preview' });
    const shell = element({ openPage: '0' });
    const stage = element();
    const windowListeners = {};
    [
        'brain-tree', 'brain-title', 'brain-body', 'brain-preview', 'brain-kind', 'brain-status', 'brain-links',
        'brain-backlinks', 'brain-revs', 'brain-crumbs', 'brain-move', 'brain-redline', 'brain-redline-view',
        'brain-redline-summary', 'brain-rev-current', 'brain-rev-restore', 'brain-split', 'brain-new',
        'brain-search', 'brain-collapse', 'brain-note-menu', 'brain-note-panel', 'brain-icon-chevron',
        'brain-icon-folder', 'brain-icon-file', 'brain-icon-plus', 'brain-icon-ellipsis', 'brain-undo',
        'brain-redo', 'brain-blocks',
    ].forEach((id) => {
        nodes[id] = element();
        nodes[id].id = id;
        nodes[id].tagName = id === 'brain-body' ? 'TEXTAREA' : (id === 'brain-title' || id === 'brain-search' ? 'INPUT' : 'DIV');
        nodes[id].closest = function (selector) {
            if (selector.startsWith('#') && selector.slice(1) === id) return nodes[id];
            if (selector.split(',').some((part) => part.trim() === '#' + id)) return nodes[id];
            return null;
        };
    });
    nodes['brain-blocks'].hidden = true;
    let blockApi = null;
    const sandbox = {
        document: {
            activeElement: null,
            getElementById(id) {
                if (!nodes[id]) throw new Error('missing ' + id);
                return nodes[id];
            },
            querySelector(selector) {
                if (selector === '.brain-shell') return shell;
                if (selector === '.brain-stage') return stage;
                if (selector.startsWith('#')) return nodes[selector.slice(1)] || null;
                return null;
            },
            querySelectorAll(selector) {
                if (selector === '[data-brain-tab]') return [editBtn, previewBtn];
                return [];
            },
            body: element(),
            addEventListener() {},
        },
        localStorage: { getItem() { return null; }, setItem() {} },
        history: { replaceState() {} },
        BrainUndo: undo,
        BrainMarkdown: { render(raw) { return '<article>' + String(raw) + '</article>'; } },
        BrainBlocks: {
            mount(host, opts) {
                let markdown = '';
                blockApi = {
                    load(value) { markdown = String(value == null ? '' : value); },
                    markdown() { return markdown; },
                    setLocked() {},
                    caret() { return { index: 0, field: 'text', item: -1, offset: 0 }; },
                    restoreCaret() {},
                    type(value) {
                        markdown = value;
                        opts.onChange(markdown, { kind: 'type' });
                    },
                    struct(value) {
                        markdown = value;
                        opts.onChange(markdown, { kind: 'struct' });
                    },
                };
                return blockApi;
            },
        },
        DashboardEmpty: { html: () => '<p>empty</p>' },
        LD: {
            api: {
                async get(url) {
                    const rev = /^\/pages\/(\d+)\/revisions\/(\d+)$/.exec(url);
                    if (rev) {
                        return {
                            revision: { version: Number(rev[2]), title: 'Home draft', body: 'alpha line', created_at: '2026-10-01T00:00:00Z' },
                            diff: { html: 'diff', summary: 'changed' },
                        };
                    }
                    if (url === '/pages/folders') return { folders: [] };
                    if (url === '/pages' || url.startsWith('/pages?')) {
                        return { pages: Object.values(store).map((item) => ({ id: item.id, title: item.title, kind: item.kind, slug: item.slug, folder_id: item.folder_id, updated_at: item.updated_at })) };
                    }
                    if (url === '/pages/graph') return { nodes: [], edges: [] };
                    const found = /^\/pages\/(\d+)$/.exec(url);
                    if (found) return { page: store[Number(found[1])] };
                    throw new Error('GET ' + url);
                },
                async post(url, payload) {
                    posts.push({ url, payload });
                    const found = /^\/pages\/(\d+)\/update$/.exec(url);
                    if (found) {
                        const id = Number(found[1]);
                        const previousTitle = store[id].title;
                        let body = payload.body;
                        if (payload.title !== previousTitle) {
                            body = String(body).split('[[' + previousTitle + ']]').join('[[' + payload.title + ']]');
                        }
                        store[id] = { ...store[id], title: payload.title, body: body, kind: payload.kind };
                        return { page: store[id] };
                    }
                    const restore = /^\/pages\/(\d+)\/restore$/.exec(url);
                    if (restore) {
                        const id = Number(restore[1]);
                        store[id] = { ...store[id], title: 'Home draft', body: 'alpha line' };
                        return { page: store[id] };
                    }
                    throw new Error('POST ' + url);
                },
            },
            esc: (value) => String(value),
            fmt: { monthDay: (value) => String(value) },
        },
        addEventListener(type, fn) {
            (windowListeners[type] ||= []).push(fn);
        },
    };
    sandbox.window = sandbox;
    sandbox.globalThis = sandbox;
    const pending = [];
    let next = 1;
    sandbox.setTimeout = (fn) => {
        const id = next++;
        pending.push({ id, fn });
        return id;
    };
    sandbox.clearTimeout = (id) => {
        const index = pending.findIndex((item) => item.id === id);
        if (index >= 0) pending.splice(index, 1);
    };
    vm.runInNewContext(script, sandbox);
    return {
        posts,
        store,
        nodes,
        editBtn,
        title: nodes['brain-title'],
        body: nodes['brain-body'],
        undoBtn: nodes['brain-undo'],
        redoBtn: nodes['brain-redo'],
        revs: nodes['brain-revs'],
        search: nodes['brain-search'],
        blocksHost: nodes['brain-blocks'],
        editor() { return blockApi; },
        async drain() {
            while (pending.length) {
                const batch = pending.splice(0, pending.length);
                for (const item of batch) await item.fn();
            }
        },
        hotkey(partial) {
            const event = Object.assign({
                key: 'z',
                metaKey: false,
                ctrlKey: true,
                shiftKey: false,
                altKey: false,
                isComposing: false,
                target: nodes['brain-title'],
                preventDefault() { event.defaultPrevented = true; },
                defaultPrevented: false,
            }, partial);
            (windowListeners.keydown || []).forEach((fn) => fn(event));
            return event;
        },
        async open(id) {
            await nodes['brain-tree'].dispatch('click', {
                target: {
                    closest(selector) {
                        if (selector === '[data-id]') return { dataset: { id: String(id) } };
                        return null;
                    },
                },
            });
        },
    };
}

test('title typing coalesces, undo restores, and redo comes back until a new edit', async () => {
    const ui = boot();
    await flush();
    ui.title.value = 'Home note';
    await ui.title.dispatch('input');
    ui.title.value = 'Home notes';
    await ui.title.dispatch('input');
    assert.equal(ui.undoBtn.disabled, false);
    ui.hotkey({ key: 'z' });
    assert.equal(ui.title.value, 'Home');
    ui.hotkey({ key: 'z', shiftKey: true });
    assert.equal(ui.title.value, 'Home notes');
    ui.hotkey({ key: 'z' });
    ui.title.value = 'Cabin';
    await ui.title.dispatch('input');
    ui.hotkey({ key: 'y' });
    assert.equal(ui.title.value, 'Cabin');
    assert.equal(ui.redoBtn.disabled, true);
});

test('source markdown typing undoes, and a locked revision ignores undo', async () => {
    const ui = boot();
    await flush();
    ui.editBtn.dispatch('click');
    ui.body.value = '# Hello world';
    await ui.body.dispatch('input');
    ui.hotkey({ key: 'z', target: ui.body });
    assert.equal(ui.body.value, '# Hello');
    ui.body.value = '# Hello again';
    await ui.body.dispatch('input');
    await ui.revs.dispatch('click', {
        target: {
            closest(selector) {
                return selector === '[data-rev]' ? { dataset: { rev: '2' } } : null;
            },
        },
    });
    await flush();
    assert.equal(ui.title.readOnly, true);
    assert.equal(ui.undoBtn.disabled, true);
    const before = ui.body.value;
    ui.hotkey({ key: 'z', target: ui.body });
    assert.equal(ui.body.value, before);
});

test('undo and redo stay off unrelated fields and IME composition', async () => {
    const ui = boot();
    await flush();
    ui.title.value = 'Home note';
    await ui.title.dispatch('input');
    const searchEvent = ui.hotkey({ key: 'z', target: ui.search });
    assert.equal(searchEvent.defaultPrevented, false);
    assert.equal(ui.title.value, 'Home note');
    const composing = ui.hotkey({ key: 'z', isComposing: true });
    assert.equal(composing.defaultPrevented, false);
    assert.equal(ui.title.value, 'Home note');
});

test('structural block edits undo as one step, page switch and restore reset the stack', async () => {
    const ui = boot();
    await flush();
    ui.editBtn.dispatch('click');
    ui.blocksHost.hidden = false;
    ui.editor().struct('# Hello\n\nNext');
    assert.equal(ui.body.value, '# Hello\n\nNext');
    ui.hotkey({ key: 'z', target: ui.blocksHost });
    assert.equal(ui.body.value, '# Hello');
    ui.editor().type('# Hello!');
    await ui.open(8);
    await flush();
    assert.equal(ui.title.value, 'Trip');
    ui.hotkey({ key: 'z' });
    assert.equal(ui.title.value, 'Trip');
    assert.equal(ui.body.value, '# Trip');
    await ui.open(7);
    await flush();
    ui.title.value = 'Changed';
    await ui.title.dispatch('input');
    await ui.revs.dispatch('click', {
        target: {
            closest(selector) {
                return selector === '[data-rev]' ? { dataset: { rev: '2' } } : null;
            },
        },
    });
    await flush();
    await ui.nodes['brain-rev-restore'].dispatch('click');
    await flush();
    ui.hotkey({ key: 'z' });
    assert.equal(ui.title.value, 'Home draft');
});

test('undo autosaves the reverted page and a finished save keeps the stack', async () => {
    const ui = boot();
    await flush();
    ui.title.value = 'Home note';
    await ui.title.dispatch('input');
    await ui.drain();
    await flush();
    assert.equal(ui.posts.at(-1).payload.title, 'Home note');
    ui.hotkey({ key: 'z' });
    assert.equal(ui.title.value, 'Home');
    await ui.drain();
    await flush();
    assert.equal(ui.posts.at(-1).payload.title, 'Home');
    ui.hotkey({ key: 'z', shiftKey: true });
    assert.equal(ui.title.value, 'Home note');
});

test('find-and-replace on the open page records a server step that undo can reverse', async () => {
    const ui = boot();
    await flush();
    ui.editBtn.dispatch('click');
    ui.body.value = '# Hello world';
    await ui.body.dispatch('input');
    await ui.drain();
    await flush();
    ui.store[7] = Object.assign({}, ui.store[7], { body: '# Replaced' });
    await ui.open(7);
    await flush();
    assert.equal(ui.body.value, '# Replaced');
    ui.hotkey({ key: 'z', target: ui.body });
    assert.equal(ui.body.value, '# Hello world');
    ui.hotkey({ key: 'z', target: ui.body });
    assert.equal(ui.body.value, '# Hello');
});

test('a title rename that rewrites links stays in sync with the undo stack', async () => {
    const ui = boot();
    await flush();
    ui.editBtn.dispatch('click');
    ui.body.value = 'See [[Home]]';
    await ui.body.dispatch('input');
    await ui.drain();
    await flush();
    ui.title.value = 'House';
    await ui.title.dispatch('input');
    await ui.drain();
    await flush();
    assert.equal(ui.title.value, 'House');
    assert.equal(ui.body.value, 'See [[House]]');
    ui.body.value = 'See [[House]] now';
    await ui.body.dispatch('input');
    ui.hotkey({ key: 'z', target: ui.body });
    assert.equal(ui.title.value, 'House');
    assert.equal(ui.body.value, 'See [[House]]');
});
