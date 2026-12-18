'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');

const root = path.join(__dirname, '..', '..');
const { FilesystemRows, FilesystemBrowser } = require(path.join(root, 'public/assets/js/settings-agents.js'));

function dataKey(name) {
    return name.replace(/^data-/, '').replace(/-([a-z])/g, (_, letter) => letter.toUpperCase());
}

function matches(node, selector) {
    const attr = selector.match(/^\[([^\]]+)\]$/);
    if (!attr) return node.tag === selector;
    const body = attr[1];
    const eq = body.indexOf('=');
    if (eq === -1) return Object.prototype.hasOwnProperty.call(node.attrs, body);
    const name = body.slice(0, eq);
    const expected = body.slice(eq + 1).replace(/^"|"$/g, '');
    return node.attrs[name] === expected;
}

function walk(node, visit, enterTemplate) {
    const kids = node.tag === 'template' && node.content && !enterTemplate ? [] : node.children;
    kids.forEach((child) => {
        visit(child);
        if (child.tag === 'template') return;
        walk(child, visit, enterTemplate);
    });
}

function queryAll(node, selector) {
    const parts = selector.trim().split(/\s+/);
    let current = [node];
    parts.forEach((part) => {
        const next = [];
        current.forEach((start) => {
            walk(start, (child) => {
                if (matches(child, part)) next.push(child);
            }, start.tag === 'template');
        });
        current = next;
    });
    return current;
}

function el(tag) {
    const node = {
        tag,
        attrs: {},
        dataset: {},
        children: [],
        parentNode: null,
        value: '',
        disabled: false,
        textContent: '',
        listeners: {},
        content: null,
        setAttribute(name, value) {
            this.attrs[name] = String(value);
            if (name.startsWith('data-')) this.dataset[dataKey(name)] = String(value);
        },
        appendChild(child) {
            child.parentNode = this;
            this.children.push(child);
            return child;
        },
        remove() {
            if (!this.parentNode) return;
            this.parentNode.children = this.parentNode.children.filter((child) => child !== this);
            this.parentNode = null;
        },
        querySelectorAll(selector) {
            return queryAll(this, selector);
        },
        querySelector(selector) {
            return queryAll(this, selector)[0] || null;
        },
        closest(selector) {
            let current = this;
            while (current) {
                if (matches(current, selector)) return current;
                current = current.parentNode;
            }
            return null;
        },
        contains(other) {
            let current = other;
            while (current) {
                if (current === this) return true;
                current = current.parentNode;
            }
            return false;
        },
        addEventListener(type, fn) {
            (this.listeners[type] ||= []).push(fn);
        },
        cloneNode() {
            const copy = el(this.tag);
            Object.keys(this.attrs).forEach((name) => copy.setAttribute(name, this.attrs[name]));
            copy.value = this.value;
            copy.disabled = this.disabled;
            copy.textContent = this.textContent;
            this.children.forEach((child) => copy.appendChild(child.cloneNode()));
            if (this.content) copy.content = this.content.cloneNode();
            return copy;
        },
        focus() {
            this.focused = true;
        },
        click() {
            const event = { target: this, preventDefault() {} };
            let current = this;
            while (current) {
                (current.listeners.click || []).forEach((fn) => fn(event));
                current = current.parentNode;
            }
        },
    };
    if (tag === 'template') node.content = el('fragment');
    return node;
}

function field(row, key) {
    return row.querySelector('[data-fs-field="' + key + '"]');
}

function buildForm(count) {
    const form = el('form');
    form.setAttribute('data-fs-max', '20');
    const list = el('div');
    list.setAttribute('data-fs-rows', '');
    for (let i = 0; i < count; i += 1) {
        list.appendChild(sampleRow('dir' + i, '/srv/dev/dir' + i, i === 0 ? '1' : '0'));
    }
    form.appendChild(list);
    const template = el('template');
    template.setAttribute('data-fs-template', '');
    template.content.appendChild(sampleRow('', '', '0'));
    form.appendChild(template);
    const add = el('button');
    add.setAttribute('data-fs-add', '');
    form.appendChild(add);
    const countEl = el('p');
    countEl.setAttribute('data-fs-count', '');
    form.appendChild(countEl);
    return form;
}

function sampleRow(name, directory, write) {
    const row = el('div');
    row.setAttribute('data-fs-row', '');
    const nameInput = el('input');
    nameInput.setAttribute('data-fs-field', 'name');
    nameInput.value = name;
    const pathInput = el('input');
    pathInput.setAttribute('data-fs-field', 'path');
    pathInput.value = directory;
    const select = el('select');
    select.setAttribute('data-fs-field', 'write');
    select.value = write;
    const remove = el('button');
    remove.setAttribute('data-fs-remove', '');
    row.appendChild(nameInput);
    row.appendChild(pathInput);
    row.appendChild(select);
    row.appendChild(remove);
    return row;
}

test('the settings script keeps row changes out of inline markup', () => {
    const script = fs.readFileSync(path.join(root, 'public/assets/js/settings-agents.js'), 'utf8');
    const start = script.indexOf('const FilesystemRows');
    const end = script.indexOf('if (typeof module');
    const body = script.slice(start, end);
    assert.equal(body.includes('innerHTML'), false);
    assert.equal(body.includes('onclick'), false);
    assert.equal(script.includes("document.getElementById('filesystem-form')"), true);
});

test('add directory appends rows until the cap and then stops', () => {
    const form = buildForm(1);
    FilesystemRows.bind(form);
    assert.equal(form.querySelector('[data-fs-count]').textContent, '1 / 20');
    assert.equal(form.querySelector('[data-fs-add]').disabled, false);
    field(FilesystemRows.rows(form)[0], 'name').value = 'kept';

    for (let i = 0; i < 19; i += 1) {
        form.querySelector('[data-fs-add]').click();
    }
    assert.equal(FilesystemRows.rows(form).length, 20);
    assert.equal(form.querySelector('[data-fs-count]').textContent, '20 / 20');
    assert.equal(form.querySelector('[data-fs-add]').disabled, true);
    assert.equal(field(FilesystemRows.rows(form)[0], 'name').value, 'kept');
    assert.equal(FilesystemRows.addRow(form), false);
    assert.equal(FilesystemRows.rows(form).length, 20);
    const last = FilesystemRows.rows(form)[19];
    assert.equal(field(last, 'name').name, 'roots[19][name]');
    assert.equal(field(last, 'path').name, 'roots[19][path]');
    assert.equal(field(last, 'write').name, 'roots[19][write]');
    assert.equal(field(last, 'name').value, '');
    assert.equal(field(last, 'name').focused, true);
});

test('removing a row drops it and the last row comes back blank', () => {
    const form = buildForm(2);
    FilesystemRows.bind(form);
    const second = FilesystemRows.rows(form)[1];
    field(second, 'name').value = 'notes';
    second.querySelector('[data-fs-remove]').click();
    assert.equal(FilesystemRows.rows(form).length, 1);
    assert.equal(field(FilesystemRows.rows(form)[0], 'name').value, 'dir0');
    assert.equal(field(FilesystemRows.rows(form)[0], 'name').name, 'roots[0][name]');
    assert.equal(form.querySelector('[data-fs-add]').disabled, false);
    assert.equal(form.querySelector('[data-fs-count]').textContent, '1 / 20');

    FilesystemRows.rows(form)[0].querySelector('[data-fs-remove]').click();
    assert.equal(FilesystemRows.rows(form).length, 1);
    assert.equal(field(FilesystemRows.rows(form)[0], 'name').value, '');
    assert.equal(field(FilesystemRows.rows(form)[0], 'path').value, '');
    assert.equal(form.querySelector('[data-fs-add]').disabled, false);
    assert.equal(form.querySelector('[data-fs-count]').textContent, '1 / 20');
});

test('a chosen folder fills the path and names an empty row', () => {
    assert.equal(FilesystemBrowser.defaultName('/'), 'root');
    assert.equal(FilesystemBrowser.defaultName('/mnt/My Disk'), 'MyDisk');
    assert.equal(FilesystemBrowser.defaultName('/srv/dev/life-dashboard/'), 'life-dashboard');
    const row = sampleRow('kept', '', '0');
    FilesystemBrowser.applyPath(row, '/mnt/data/sandbox');
    assert.equal(field(row, 'path').value, '/mnt/data/sandbox');
    assert.equal(field(row, 'name').value, 'kept');
    const blank = sampleRow('', '', '0');
    FilesystemBrowser.applyPath(blank, '/');
    assert.equal(field(blank, 'path').value, '/');
    assert.equal(field(blank, 'name').value, 'root');
});

test('removing one row at the cap turns Add directory back on', () => {
    const form = buildForm(20);
    FilesystemRows.bind(form);
    assert.equal(form.querySelector('[data-fs-add]').disabled, true);
    FilesystemRows.rows(form)[3].querySelector('[data-fs-remove]').click();
    assert.equal(FilesystemRows.rows(form).length, 19);
    assert.equal(form.querySelector('[data-fs-add]').disabled, false);
    assert.equal(form.querySelector('[data-fs-count]').textContent, '19 / 20');
    assert.equal(field(FilesystemRows.rows(form)[3], 'name').value, 'dir4');
    assert.equal(FilesystemRows.addRow(form), true);
    assert.equal(form.querySelector('[data-fs-add]').disabled, true);
    assert.equal(form.querySelector('[data-fs-count]').textContent, '20 / 20');
});
