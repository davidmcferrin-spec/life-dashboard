/**
 * pick-list.js — pick one thing from a long list. The list sits in the form under its field and never floats over it:
 * scroll it, or type to narrow it. The editor on the Automations page and the forms beside it use it.
 */
'use strict';

const PickList = (function () {
    const PAGE = 80;
    let count = 0;
    const escapes = new WeakMap();

    // A modal closes on Escape before the field hears of it, so the field is asked first, from the window.
    if (typeof window !== 'undefined') {
        window.addEventListener('keydown', function (event) {
            const own = event.key === 'Escape' ? escapes.get(event.target) : null;
            if (!own || !own()) return;
            event.preventDefault();
            event.stopImmediatePropagation();
        }, true);
    }

    function el(tag, className, text) {
        const node = document.createElement(tag);
        if (className) node.className = className;
        if (text !== undefined) node.textContent = text;
        return node;
    }

    /**
     * The items that have every typed word somewhere. Inside a group, a name that starts with what was typed comes first.
     * An item is { id, text, group, note }: note is what it reads now, and group is the heading it stands under.
     */
    function match(items, typed) {
        const text = typed.trim().toLowerCase();
        if (text === '') return items;
        const words = text.split(/\s+/);
        const groups = new Map();
        items.forEach(function (one) {
            const name = one.text.toLowerCase();
            const all = [name, one.id.toLowerCase(), (one.group || '').toLowerCase()].join(' ');
            if (!words.every((word) => all.includes(word))) return;
            const rank = name.startsWith(text) ? 0 : words.every((word) => name.includes(word)) ? 1 : 2;
            if (!groups.has(one.group)) groups.set(one.group, [[], [], []]);
            groups.get(one.group)[rank].push(one);
        });
        return Array.from(groups.values()).flat(2);
    }

    /**
     * A list under an input that already exists. show(items) draws it, and the arrow keys and Enter work from the input.
     * onPick gets the item. onEscape says whether it used the key, and otherwise Escape does what it does elsewhere.
     */
    function attach(input, onPick, onEscape) {
        const list = el('ul', 'pick-options');
        list.id = 'pick-options-' + (++count);
        list.setAttribute('role', 'listbox');
        list.setAttribute('aria-label', 'Matches');
        // It is reached with the arrow keys from the input, not with Tab.
        list.tabIndex = -1;
        input.setAttribute('role', 'combobox');
        input.setAttribute('aria-autocomplete', 'list');
        input.setAttribute('aria-controls', list.id);
        input.autocomplete = 'off';
        let items = [];
        let rows = [];
        let at = -1;
        let chosen;

        function mark(next) {
            if (rows[at]) rows[at].classList.remove('is-at');
            at = next;
            const row = rows[at];
            if (!row) { input.removeAttribute('aria-activedescendant'); return; }
            row.classList.add('is-at');
            input.setAttribute('aria-activedescendant', row.id);
            // Only the list scrolls, never the form around it.
            const top = row.offsetTop - list.offsetTop;
            if (top < list.scrollTop) list.scrollTop = top;
            else if (top + row.offsetHeight > list.scrollTop + list.clientHeight) list.scrollTop = top + row.offsetHeight - list.clientHeight;
        }

        /** A house has thousands of entities, so they are drawn as the list is scrolled. */
        function more() {
            const from = rows.length;
            items.slice(from, from + PAGE).forEach(function (one, i) {
                if (one.group && one.group !== (items[from + i - 1] || {}).group) {
                    const head = el('li', 'pick-group', one.group);
                    head.setAttribute('role', 'presentation');
                    list.append(head);
                }
                const row = el('li', 'pick-option');
                row.id = list.id + '-' + (from + i);
                row.setAttribute('role', 'option');
                row.setAttribute('aria-selected', String(one.id === chosen));
                const about = el('span', 'pick-about');
                about.append(el('b', '', one.text));
                if (one.about) about.append(el('small', '', one.about));
                row.append(about);
                if (one.note) row.append(el('span', 'pick-note', one.note));
                row.addEventListener('click', () => onPick(one));
                rows.push(row);
                list.append(row);
            });
        }

        function show(next, value) {
            items = next;
            rows = [];
            chosen = value;
            list.replaceChildren();
            list.scrollTop = 0;
            list.hidden = items.length === 0;
            input.setAttribute('aria-expanded', String(items.length > 0));
            more();
            mark(-1);
        }

        list.addEventListener('scroll', function () {
            if (rows.length < items.length && list.scrollTop + list.clientHeight > list.scrollHeight - 200) more();
        });
        // A press on the list leaves the cursor in the field.
        list.addEventListener('mousedown', (event) => event.preventDefault());
        input.addEventListener('keydown', function (event) {
            if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
                if (!items.length) return;
                event.preventDefault();
                if (event.key === 'ArrowDown' && at + 1 >= rows.length) more();
                mark(Math.max(0, Math.min(rows.length - 1, at + (event.key === 'ArrowDown' ? 1 : -1))));
            } else if (event.key === 'Enter') {
                // Enter picks. It never saves the form from here.
                event.preventDefault();
                const one = items[at] || (items.length === 1 ? items[0] : null);
                if (one) onPick(one);
            }
        });
        if (onEscape) escapes.set(input, onEscape);
        show([]);
        return { list: list, show: show };
    }

    /**
     * A field that shows what is picked, with Change, or the list to pick from when nothing is.
     *
     * label, items, value; onPick(item); free(text) makes an item of typed text that is not in the list, or null;
     * none when an item with an empty id stands for nothing; onCancel for a list that only opens for a moment.
     */
    function create(spec) {
        const node = el('div', 'pick' + (spec.wide === false ? '' : ' wide'));
        let value = spec.value || '';
        node.dataset.value = value;

        function closed(focus) {
            const one = spec.items.find((item) => item.id === value) || { id: value, text: spec.name || value, about: 'Not in the list now' };
            const box = el('div', 'pick-chosen');
            const about = el('span', 'pick-about');
            about.append(el('b', '', one.text));
            if (one.about && one.about !== one.text) about.append(el('small', '', one.about));
            box.append(about);
            if (one.note) box.append(el('span', 'pick-note', one.note));
            const change = el('button', 'btn', 'Change');
            change.type = 'button';
            change.setAttribute('aria-label', 'Change ' + spec.label + ', now ' + one.text);
            change.addEventListener('click', () => opened(true));
            box.append(change);
            node.replaceChildren(el('span', 'pick-label', spec.label), box);
            if (focus) change.focus();
        }

        function opened(focus) {
            const input = el('input', 'input');
            input.type = 'text';
            input.spellcheck = false;
            input.placeholder = spec.hint || 'Type to narrow the list';
            input.setAttribute('aria-label', spec.label);
            const said = el('p', 'pick-said');
            said.setAttribute('role', 'status');
            const parts = attach(input, function (one) {
                value = one.id;
                node.dataset.value = value;
                if (!spec.onCancel) closed(true);
                spec.onPick(one);
            }, function () {
                if (input.value) { input.value = ''; draw(); return true; }
                if (spec.onCancel) { spec.onCancel(); return true; }
                if (value || spec.none) { closed(true); return true; }
                return false;
            });
            const draw = function () {
                const found = match(spec.items, input.value);
                const own = input.value.trim() && spec.free && !found.some((one) => one.id === input.value.trim()) ? spec.free(input.value.trim()) : null;
                parts.show(own ? found.concat([own]) : found, value);
                said.textContent = found.length || own ? (input.value.trim() ? found.length + ' of ' + spec.items.length : spec.items.length + ' to pick from') : spec.items.length ? 'Nothing matches.' : 'Nothing to pick from.';
            };
            input.addEventListener('input', draw);
            node.replaceChildren(el('span', 'pick-label', spec.label), input, parts.list, said);
            draw();
            if (focus) input.focus();
        }

        if ((value || spec.none) && !spec.onCancel) closed(false); else opened(false);
        return node;
    }

    return { match: match, attach: attach, create: create };
})();

if (typeof module !== 'undefined') module.exports = PickList;
