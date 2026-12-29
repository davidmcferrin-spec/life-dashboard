/**
 * shopping.js — the Shopping page. Items sit under their aisle, a checked item
 * waits a few seconds in case it was a wrong tap, then moves to Bought.
 */
'use strict';

const ShopView = (function () {
    /** "2 lb", or nothing for a plain single item. */
    function amount(item) {
        return item.quantity === 1 && !item.unit ? '' : (Number(item.quantity) + ' ' + (item.unit || '')).trim();
    }

    function isLater(item) { return String(item.order_wave || '').trim().toLowerCase() === 'deferred'; }

    /**
     * Split the items into aisles, the later pile, and what is bought.
     * holding has the ids checked moments ago, which keep their place.
     */
    function split(items, listId, holding, aisles) {
        const mine = items.filter((item) => !listId || item.list_id === listId);
        const later = [];
        const bought = [];
        const groups = new Map(aisles.map((name) => [name, []]));
        mine.forEach(function (item) {
            if (item.bought && !holding.has(item.id)) bought.push(item);
            else if (isLater(item)) later.push(item);
            else {
                if (!groups.has(item.category)) groups.set(item.category, []);
                groups.get(item.category).push(item);
            }
        });
        groups.forEach((rows) => rows.sort((a, b) => a.name.localeCompare(b.name) || a.id - b.id));
        bought.sort((a, b) => String(b.bought_at).localeCompare(String(a.bought_at)));
        return { groups: Array.from(groups).filter((g) => g[1].length), later, bought, open: mine.filter((i) => !i.bought && !isLater(i)).length };
    }

    return { amount, split, isLater };
})();

(function () {
    if (typeof document === 'undefined') return;
    const app = document.getElementById('shopping-app');
    if (!app) return;
    const HOLD_MS = 3000;
    const api = window.LD.api;
    const errorLine = document.getElementById('shop-error');
    const groupsBox = document.getElementById('shop-groups');
    const later = document.getElementById('shop-later');
    const boughtBox = document.getElementById('shop-bought');
    const add = document.getElementById('shop-add');
    const itemForm = document.getElementById('shop-item-form');
    const aisles = Array.from(itemForm.elements.category.options, (o) => o.value);
    const holding = new Map();
    let lists = [];
    let items = [];
    let listId = Number(new URLSearchParams(location.search).get('list')) || 0;
    let editing = null;
    let turn = 0;

    function el(tag, className, text) {
        const node = document.createElement(tag);
        if (className) node.className = className;
        if (text !== undefined) node.textContent = text;
        return node;
    }

    function fail(err) { window.GlassShell.fail(errorLine, err); }

    function clearError() {
        errorLine.classList.add('hidden');
        document.querySelectorAll('#shopping-app .g-form-error').forEach((line) => { line.hidden = true; });
    }

    function load() {
        const mine = ++turn;
        return Promise.all([api.get('/shopping/lists'), api.get('/shopping/items?include_bought=1&include_deferred=1')]).then(function (all) {
            if (mine !== turn) return;
            lists = all[0].lists;
            items = all[1].items;
            if (listId && !lists.some((l) => l.id === listId)) listId = 0;
            paint();
        }).catch(fail);
    }

    function row(item) {
        const node = el('div', 'g-row shop-row' + (item.bought ? ' done' : ''));
        node.dataset.id = String(item.id);
        const tick = el('button', 'g-tick');
        tick.type = 'button';
        tick.setAttribute('aria-pressed', item.bought ? 'true' : 'false');
        tick.setAttribute('aria-label', (item.bought ? 'Put back ' : 'Bought ') + item.name);
        tick.innerHTML = '<span class="g-ic s14" style="--g-icon:url(/assets/vendor/lucide/check.svg)" aria-hidden="true"></span>';
        const main = el('button', 'shop-open');
        main.type = 'button';
        main.append(el('b', '', item.name));
        const due = item.needed_by ? 'by ' + new Date(item.needed_by + 'T12:00').toLocaleDateString([], { month: 'short', day: 'numeric' }) : '';
        const about = [item.store, due, item.notes].filter(Boolean).join(' · ');
        if (about) main.append(el('small', '', about));
        const list = listId ? '' : (lists.find((l) => l.id === item.list_id) || {}).name;
        node.append(tick, main, el('small', '', [ShopView.amount(item), list].filter(Boolean).join(' · ')));
        return node;
    }

    function fold(box, rows) {
        box.hidden = !rows.length;
        box.querySelector('summary span').textContent = String(rows.length);
        box.querySelector('.g-home-list').replaceChildren(...rows.map(row));
    }

    function options(select, value) {
        select.replaceChildren(...lists.map(function (list) {
            const o = el('option', '', list.name);
            o.value = String(list.id);
            return o;
        }));
        select.value = String(value);
    }

    function paint() {
        const active = document.activeElement;
        const at = active && app.contains(active) && active.closest('[data-id]') ? [active.closest('[data-id]').dataset.id, active.className] : null;
        const view = ShopView.split(items, listId, holding, aisles);
        document.getElementById('shop-count').textContent = view.open ? view.open + ' to buy' : 'Nothing to buy';
        const nav = document.getElementById('shop-lists');
        nav.replaceChildren(...[{ id: 0, name: 'All', open_count: null }].concat(lists).map(function (list) {
            const b = el('button', list.id === listId ? 'on' : '', list.name + (list.open_count ? ' ' + list.open_count : ''));
            b.type = 'button';
            b.dataset.list = String(list.id);
            b.setAttribute('aria-pressed', list.id === listId ? 'true' : 'false');
            return b;
        }));
        nav.hidden = lists.length < 2;
        document.getElementById('shop-list-menu').hidden = !listId && lists.length > 1;
        const chosen = Number(add.elements.list_id.value);
        options(add.elements.list_id, listId || (lists.some((l) => l.id === chosen) ? chosen : (lists[0] || {}).id));
        add.elements.list_id.hidden = !!listId || lists.length < 2;
        groupsBox.replaceChildren(...(view.groups.length ? view.groups.map(function (g) {
            const box = el('section', 'g-panel');
            const head = el('div', 'g-panel-head');
            head.append(el('h2', 'g-panel-title', g[0]));
            const body = el('div', 'g-home-list');
            body.append(...g[1].map(row));
            box.append(head, body);
            return box;
        }) : [el('p', 'g-empty', 'Nothing to buy. Add the first item above.')]));
        fold(later, view.later);
        fold(boughtBox, view.bought);
        if (at) {
            const back = app.querySelector('[data-id="' + at[0] + '"] .' + at[1].split(' ')[0]);
            if (back) back.focus();
        }
    }

    function check(id, bought, tick) {
        const item = items.find((i) => i.id === id);
        tick.disabled = true;
        clearError();
        api.post('/shopping/items/' + id + '/check', { bought }).then(function (data) {
            clearTimeout(holding.get(id));
            holding.delete(id);
            if (!bought) {
                // Putting one back can join it with the same item already on the list.
                return load();
            }
            Object.assign(item, data.item);
            const list = lists.find((l) => l.id === item.list_id);
            if (list && list.open_count > 0 && !ShopView.isLater(item)) list.open_count -= 1;
            holding.set(id, setTimeout(function () {
                holding.delete(id);
                load();
            }, HOLD_MS));
            paint();
            return undefined;
        }).catch(function (err) {
            tick.disabled = false;
            fail(err);
        });
    }

    function edit(item) {
        editing = item;
        clearError();
        const f = itemForm.elements;
        options(f.list_id, item.list_id);
        ['name', 'quantity', 'unit', 'store', 'needed_by', 'notes', 'category'].forEach((key) => { f[key].value = item[key] == null ? '' : item[key]; });
        f.later.checked = ShopView.isLater(item);
        window.GlassShell.openModal('shop-item');
        f.name.focus();
    }

    app.addEventListener('click', function (event) {
        const line = event.target.closest('.shop-row');
        if (line) {
            const id = Number(line.dataset.id);
            const tick = event.target.closest('.g-tick');
            if (tick) check(id, tick.getAttribute('aria-pressed') !== 'true', tick);
            else if (event.target.closest('.shop-open')) edit(items.find((i) => i.id === id));
            return;
        }
        const pick = event.target.closest('[data-list]');
        if (pick) {
            listId = Number(pick.dataset.list);
            history.replaceState(null, '', listId ? '/shopping?list=' + listId : '/shopping');
            paint();
        }
    });

    function working(form, work) {
        const button = form.querySelector('[type="submit"]');
        clearError();
        button.disabled = true;
        return work().catch(fail).finally(() => { button.disabled = false; });
    }

    add.addEventListener('submit', function (event) {
        event.preventDefault();
        const text = add.elements.text.value.trim();
        if (!text) return;
        working(add, () => api.post('/shopping/items', { list_id: Number(add.elements.list_id.value), text }).then(function () {
            add.elements.text.value = '';
            add.elements.text.focus();
            return load();
        }));
    });

    itemForm.addEventListener('submit', function (event) {
        event.preventDefault();
        const f = itemForm.elements;
        const body = {
            name: f.name.value, quantity: Number(f.quantity.value), unit: f.unit.value, store: f.store.value,
            needed_by: f.needed_by.value, notes: f.notes.value, category: f.category.value, list_id: Number(f.list_id.value),
        };
        // Other waves are set by an assistant. The box only moves an item in and out of "later".
        if (f.later.checked !== ShopView.isLater(editing)) body.order_wave = f.later.checked ? 'deferred' : '';
        working(itemForm, () => api.post('/shopping/items/' + editing.id, body).then(function () {
            window.GlassShell.closeModal('shop-item');
            return load();
        }));
    });

    document.getElementById('shop-remove').addEventListener('click', function () {
        clearError();
        api.post('/shopping/items/' + editing.id + '/delete', {}).then(function () {
            window.GlassShell.closeModal('shop-item');
            return load();
        }).catch(fail);
    });

    document.getElementById('shop-list-form').addEventListener('submit', function (event) {
        event.preventDefault();
        const form = event.target;
        working(form, () => api.post('/shopping/lists', { name: form.elements.name.value }).then(function (data) {
            listId = data.list.id;
            form.reset();
            window.GlassShell.closeModal('shop-new-list');
            return load();
        }));
    });

    function current() { return lists.find((l) => l.id === (listId || (lists[0] || {}).id)); }

    document.getElementById('shop-rename').addEventListener('click', function () {
        document.getElementById('shop-list-menu').open = false;
        clearError();
        document.getElementById('shop-rename-form').elements.name.value = current().name;
        window.GlassShell.openModal('shop-rename-list');
    });

    document.getElementById('shop-rename-form').addEventListener('submit', function (event) {
        event.preventDefault();
        const form = event.target;
        working(form, () => api.post('/shopping/lists/' + current().id, { name: form.elements.name.value }).then(function () {
            window.GlassShell.closeModal('shop-rename-list');
            return load();
        }));
    });

    document.getElementById('shop-delete-list').addEventListener('click', async function () {
        document.getElementById('shop-list-menu').open = false;
        const list = current();
        const open = items.filter((i) => i.list_id === list.id && !i.bought).length;
        const ok = await window.AppModal.confirm({
            title: 'Delete list',
            message: 'Delete ' + list.name + (open ? ' and the ' + open + (open === 1 ? ' item' : ' items') + ' still on it?' : '?'),
            confirmLabel: 'Delete',
            danger: true,
        });
        if (!ok) return;
        clearError();
        api.post('/shopping/lists/' + list.id + '/delete', { confirm: true }).then(function () {
            listId = 0;
            return load();
        }).catch(fail);
    });

    document.getElementById('shop-clear').addEventListener('click', function () {
        clearError();
        api.post(listId ? '/shopping/lists/' + listId + '/clear-bought' : '/shopping/clear-bought', {}).then(load).catch(fail);
    });

    // A change made by an assistant, the pantry, or another device shows up here.
    let soon = 0;
    function refresh() {
        clearTimeout(soon);
        // An item that was just checked keeps its few seconds.
        soon = setTimeout(function () { if (!holding.size) load(); }, 400);
    }
    window.addEventListener('lifedash:event', function (event) {
        const table = (event.detail || {}).table;
        if (table === 'shopping_items' || table === 'shopping_lists') refresh();
    });
    window.addEventListener('lifedash:poll', refresh);
    window.addEventListener('lifedash:resync', refresh);
    load();
})();

if (typeof module !== 'undefined') module.exports = ShopView;
