/**
 * automation-editor.js — builds an automation or a block: what sets it off, only if, and the steps, which branch
 * at each if. The draft is a plain object. A field writes into it, and adding, moving, or removing draws it again.
 */
'use strict';

const AutomationDraft = (function () {
    const GROUPS = ['all', 'any', 'none'];

    /** A condition as the editor holds it: always one group at the top, with none for not any. */
    function open(when) {
        const inner = function (one) {
            if (one.kind === 'all' || one.kind === 'any') return { kind: one.kind, of: one.of.map(inner) };
            if (one.kind === 'not') {
                const of = one.of[0];
                return { kind: 'none', of: (of.kind === 'any' ? of.of : [of]).map(inner) };
            }
            return Object.assign({}, one);
        };
        if (!when) return { kind: 'all', of: [] };
        const top = inner(when);
        return GROUPS.includes(top.kind) ? top : { kind: 'all', of: [top] };
    }

    /** And as the server takes it. An empty one is null. */
    function close(group) {
        if (!GROUPS.includes(group.kind)) return group;
        const of = group.of.map(close).filter((one) => one !== null);
        if (!of.length) return null;
        if (group.kind === 'none') return { kind: 'not', of: [of.length === 1 ? of[0] : { kind: 'any', of: of }] };
        return of.length === 1 ? of[0] : { kind: group.kind, of: of };
    }

    function walk(steps, turn) {
        return (steps || []).map(function (step) {
            const out = Object.assign({}, step);
            if (step.do === 'if') {
                out.cases = step.cases.map((one) => ({ when: turn(one.when), steps: walk(one.steps, turn) }));
                if (step.else && step.else.length) out.else = walk(step.else, turn); else delete out.else;
            }
            if (step.do === 'until' || (step.do === 'repeat' && step.when)) out.when = turn(step.when);
            if (step.do === 'repeat') out.steps = walk(step.steps, turn);
            return out;
        });
    }

    function read(saved) {
        const one = saved || {};
        return {
            name: one.name || '', about: one.about || '', triggers: (one.triggers || []).map((t) => Object.assign({}, t)), only_if: open(one.only_if), steps: walk(one.steps, open),
            again: one.again || 'skip', cooldown_minutes: one.cooldown_minutes === undefined ? '' : String(one.cooldown_minutes), ask_minutes: String(one.ask_minutes || 60), on_phone: one.on_phone === true,
        };
    }

    function body(draft, block) {
        const steps = walk(draft.steps, close);
        if (block) return { name: draft.name, about: draft.about, steps: steps };
        const out = { name: draft.name, triggers: draft.triggers, only_if: close(draft.only_if), steps: steps, again: draft.again, ask_minutes: Number(draft.ask_minutes), on_phone: draft.on_phone };
        if (draft.cooldown_minutes !== '') out.cooldown_minutes = Number(draft.cooldown_minutes);
        return out;
    }

    /** "brightness_pct: 40" on each line, as names and values. Text that is not JSON stays text. */
    function data(lines) {
        const out = {};
        String(lines).split('\n').forEach(function (line) {
            const at = line.indexOf(':');
            const key = line.slice(0, at).trim();
            if (at < 1 || !key) return;
            const text = line.slice(at + 1).trim();
            try { out[key] = JSON.parse(text); } catch (e) { out[key] = text; }
        });
        return out;
    }

    function lines(values) {
        return Object.entries(values || {}).map(function ([key, value]) {
            let plain = typeof value === 'string';
            // Text that would be read back as something else keeps its quotes.
            if (plain) { try { JSON.parse(value); plain = false; } catch (e) { /* plain text */ } }
            return key + ': ' + (plain ? value : JSON.stringify(value));
        }).join('\n');
    }

    /** The names a text can use, from what came before it and what always is. */
    function names(steps) {
        const out = [];
        (steps || []).forEach(function (step) {
            if (step.do === 'ai') out.push((step.save_as || 'ai') + '.text');
            else if (step.save_as) out.push(step.save_as);
            if (step.cases) step.cases.forEach((one) => out.push.apply(out, names(one.steps)));
            out.push.apply(out, names(step.else));
            out.push.apply(out, names(step.do === 'repeat' ? step.steps : []));
        });
        return Array.from(new Set(out));
    }

    /** Seconds as the biggest whole unit, and back. */
    function span(seconds) {
        const unit = [86400, 3600, 60].find((size) => seconds >= size && seconds % size === 0) || 1;
        return [seconds / unit, unit];
    }

    return { open, close, read, body, data, lines, names, span };
})();

const AutomationEditor = (function () {
    const D = AutomationDraft;
    const DAYS = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];
    const TRIGGERS = [
        ['arrive', 'Someone arrives'], ['leave', 'Someone leaves'], ['reading', 'A sensor, device, or reading'], ['time', 'A time of day'], ['sun', 'Sunrise or sunset'], ['every', 'Every so often'],
        ['alert', 'An alert'], ['calendar', 'A calendar event'], ['timer', 'A timer finishes'], ['webhook', 'A web address is called'], ['event', 'A Home Assistant event'],
    ];
    const CONDITIONS = [
        ['place', 'Where someone is'], ['reading', 'A sensor, device, or reading'], ['between', 'The time of day'], ['days', 'The day of the week'], ['sun', 'Day or night, by the sun'],
        ['alert', 'An alert'], ['compare', 'A value from this run'], ['group', 'A group of conditions'],
    ];
    const LOGIC = [['if', 'If, or else'], ['wait', 'Wait'], ['until', 'Wait until'], ['repeat', 'Repeat'], ['block', 'Use a block'], ['stop', 'Stop here']];
    const OPS = [['is', 'is'], ['is_not', 'is not'], ['over', 'is over'], ['under', 'is under']];
    const WHO = [['me', 'I'], ['car', 'The car']];

    let options;
    let draft;
    let block = false;
    let root;
    let readings;
    let entities;

    function el(tag, className, text) {
        const node = document.createElement(tag);
        if (className) node.className = className;
        if (text !== undefined) node.textContent = text;
        return node;
    }

    function button(text, label, run, className) {
        const node = el('button', className || 'btn', text);
        node.type = 'button';
        node.setAttribute('aria-label', label);
        node.addEventListener('click', run);
        return node;
    }

    function field(label, input, wide) {
        const node = el('label', wide ? 'wide' : '');
        node.append(label, input);
        return node;
    }

    /** A menu that writes into one key. A saved value it does not list is kept, unless keep is false. */
    function pick(on, key, pairs, start, then, keep) {
        const node = el('select', 'input');
        const value = String(on[key] === undefined ? start : on[key]);
        const number = pairs.length > 0 && pairs.every((pair) => typeof pair[0] === 'number');
        if (keep !== false && value !== '' && !pairs.some((pair) => String(pair[0]) === value)) pairs = pairs.concat([[value, on.name || value]]);
        node.append.apply(node, pairs.map(([id, text]) => new Option(text, id)));
        node.value = value;
        const write = () => { on[key] = number ? Number(node.value) : node.value; };
        write();
        node.addEventListener('change', function () { write(); if (then) then(); });
        return node;
    }

    function type(on, key, start, more) {
        const node = el(more && more.long ? 'textarea' : 'input', 'input');
        if (more && more.long) node.rows = 3;
        if (more && more.type) node.type = more.type;
        if (more && more.placeholder) node.placeholder = more.placeholder;
        node.value = on[key] === undefined ? start : on[key];
        const write = () => { on[key] = more && more.type === 'number' && node.value !== '' ? Number(node.value) : node.value; };
        write();
        node.addEventListener('input', write);
        return node;
    }

    function check(on, key, start, label) {
        const wrap = el('label', 'check');
        const node = el('input');
        node.type = 'checkbox';
        node.checked = on[key] === undefined ? start : on[key] === true;
        on[key] = node.checked;
        node.addEventListener('change', () => { on[key] = node.checked; });
        wrap.append(node, ' ' + label);
        return wrap;
    }

    /** Type a part of the name and pick. list is a Map of label to item, and what is typed as an id works too. */
    function search(list, id, value, chosen) {
        const node = el('input', 'input');
        node.setAttribute('list', id);
        node.autocomplete = 'off';
        node.placeholder = 'Type a part of the name';
        const known = Array.from(list).find((pair) => pair[1].id === value);
        node.value = known ? known[0] : value || '';
        node.addEventListener('change', () => chosen(list.get(node.value) || { id: node.value.trim() }));
        return node;
    }

    function days(on) {
        const node = el('div', 'auto-days wide');
        if (!Array.isArray(on.days)) on.days = [];
        node.setAttribute('role', 'group');
        node.setAttribute('aria-label', 'Days. None picked is every day');
        DAYS.forEach(function (name, i) {
            const one = button(name, name, function () {
                on.days = on.days.includes(i + 1) ? on.days.filter((day) => day !== i + 1) : on.days.concat(i + 1).sort();
                one.setAttribute('aria-pressed', String(on.days.includes(i + 1)));
            });
            one.setAttribute('aria-pressed', String(on.days.includes(i + 1)));
            node.append(one);
        });
        return node;
    }

    function duration(on, key, start) {
        const node = el('div', 'auto-span');
        const [size, unit] = D.span(on[key] === undefined ? start : on[key]);
        const part = { n: size, unit: unit };
        const write = () => { on[key] = Math.round(Number(part.n) * Number(part.unit)); };
        const n = type(part, 'n', size, { type: 'number' });
        n.min = 1;
        n.setAttribute('aria-label', 'How long');
        const units = pick(part, 'unit', [[1, 'seconds'], [60, 'minutes'], [3600, 'hours'], [86400, 'days']], unit);
        units.setAttribute('aria-label', 'Unit');
        node.append(n, units);
        node.addEventListener('input', write);
        node.addEventListener('change', write);
        write();
        return node;
    }

    /** What a reading is, and what it is compared with. */
    function reading(on, changes) {
        const box = el('div', 'auto-fields wide');
        const draw = function () {
            const item = Array.from(readings.values()).find((one) => one.id === on.key);
            const what = search(readings, 'auto-readings', on.key, function (one) {
                on.key = one.id;
                on.name = one.name || '';
                on.unit = one.unit || '';
                // What fits one reading rarely fits the next.
                delete on.op;
                delete on.value;
                draw();
            });
            const parts = [field('What', what, true)];
            const choices = item ? item.choices : [];
            const ops = choices.length ? OPS.slice(0, 2) : OPS;
            parts.push(field('Test', pick(on, 'op', changes ? ops.concat([['changes', 'changes']]) : ops, choices.length ? 'is' : 'over', draw)));
            if (on.op !== 'changes') {
                parts.push(field(item && item.unit ? 'This (' + item.unit + ')' : 'This', choices.length ? pick(on, 'value', choices.map((word) => [word, word]), choices[0]) : type(on, 'value', '')));
            }
            if (item && item.now) parts.push(el('p', 'wide g-row-note', 'Now: ' + item.now));
            box.replaceChildren.apply(box, parts);
        };
        draw();
        return box;
    }

    function place(on) {
        return pick(on, 'place_id', options.places.map((one) => [one.id, one.name]), options.places.length ? options.places[0].id : '');
    }

    function alarm(on) {
        return pick(on, 'alert_id', options.alerts.map((one) => [one.id, one.name]), options.alerts.length ? options.alerts[0].id : '');
    }

    /** true and false as a menu. */
    function either(on, key, yes, no) {
        const part = { v: on[key] === false ? 'no' : 'yes' };
        on[key] = part.v === 'yes';
        return pick(part, 'v', [['yes', yes], ['no', no]], 'yes', () => { on[key] = part.v === 'yes'; });
    }

    function lasting(on) {
        if (on.for_minutes === undefined) on.for_minutes = 0;
        return field('For at least, in minutes', type(on, 'for_minutes', 0, { type: 'number' }));
    }

    /** Minutes before or after something. Before is stored as a minus. */
    function beside(on, key, what) {
        const node = el('div', 'auto-span');
        const saved = Number(on[key]) || 0;
        const part = { n: String(Math.abs(saved)), side: saved > 0 ? 'after' : 'before' };
        const write = () => { on[key] = Math.abs(Math.round(Number(part.n) || 0)) * (part.side === 'before' ? -1 : 1) || 0; };
        const n = type(part, 'n', '0', { type: 'number' });
        n.min = 0;
        n.max = 240;
        n.setAttribute('aria-label', 'Minutes before or after ' + what);
        const side = pick(part, 'side', [['before', 'before ' + what], ['after', 'after ' + what]], 'before');
        side.setAttribute('aria-label', 'Before or after ' + what);
        node.append(n, side);
        node.addEventListener('input', write);
        node.addEventListener('change', write);
        write();
        return node;
    }

    function sunToday() {
        return el('p', 'wide g-row-note', options.sun ? 'Today at Home the sun rises at ' + options.sun.rise + ' and sets at ' + options.sun.set + '.' : 'Add Home under Places first. Sunrise and sunset are worked out for it.');
    }

    /** Day or night, with its start and its end in the order they come. */
    function sun(on) {
        const box = el('div', 'auto-fields wide');
        const draw = function () {
            const which = pick(on, 'is', [['down', 'Night, from sunset to sunrise'], ['up', 'Day, from sunrise to sunset']], 'down', draw);
            const rise = beside(on, 'sunrise_offset', 'sunrise');
            const set = beside(on, 'sunset_offset', 'sunset');
            const order = on.is === 'up' ? [rise, set] : [set, rise];
            box.replaceChildren(field('It is', which, true), field('Starts, in minutes', order[0]), field('Ends, in minutes', order[1]), sunToday());
        };
        draw();
        return box;
    }

    function triggerFields(on) {
        switch (on.kind) {
            case 'arrive':
            case 'leave': return [field('Who', pick(on, 'who', WHO, 'me')), field('Place', place(on)), lasting(on)];
            case 'reading': return [reading(on, true)].concat(on.op === 'changes' ? [] : [lasting(on)]);
            case 'time': return [field('Time', type(on, 'at', '08:00', { type: 'time' })), days(on)];
            case 'sun': return [field('When the sun', pick(on, 'is', [['rise', 'Rises'], ['set', 'Sets']], 'set')), field('Minutes', beside(on, 'offset_minutes', 'it')), sunToday(), days(on)];
            case 'every': return [field('Every, in minutes', type(on, 'minutes', 60, { type: 'number' }))];
            case 'alert': return [field('Alert', alarm(on)), field('When it', either(on, 'on', 'Starts', 'Is over')), lasting(on)];
            case 'calendar': return [field('Title has (blank is any)', type(on, 'match', '')), field('Minutes before it starts', type(on, 'before_minutes', 0, { type: 'number' }))];
            case 'timer': return [field('Name has (blank is any)', type(on, 'match', ''), true)];
            case 'webhook': return [el('p', 'wide g-row-note', 'You get the address once, when you save. Anything that can reach the dashboard can call it with POST.')];
            default: {
                const part = { text: D.lines(on.data) };
                on.data = D.data(part.text);
                const node = type(part, 'text', '', { long: true, placeholder: 'One on each line, such as tag_id: abc' });
                node.addEventListener('input', () => { on.data = D.data(part.text); });
                return [field('Event', type(on, 'type', '', { placeholder: 'tag_scanned' }), true), field('Only with these values', node, true)];
            }
        }
    }

    function conditionFields(on) {
        switch (on.kind) {
            case 'place': return [field('Who', pick(on, 'who', [['me', 'I am'], ['car', 'The car is']], 'me')), field('There or not', either(on, 'there', 'At', 'Not at')), field('Place', place(on), true)];
            case 'reading': return [reading(on, false)];
            case 'between': return [field('After', type(on, 'after', '08:00', { type: 'time' })), field('Before', type(on, 'before', '20:00', { type: 'time' }))];
            case 'days': return [days(on)];
            case 'sun': return [sun(on)];
            case 'alert': return [field('Alert', alarm(on)), field('State', either(on, 'on', 'On', 'Not on'))];
            default: return [
                field('Value', pick(on, 'left', ['trigger.value', 'trigger.name'].concat(D.names(draft.steps)).map((name) => [name, name]), 'trigger.value')),
                field('Test', pick(on, 'op', OPS.concat([['contains', 'contains']]), 'is')), field('This', type(on, 'value', ''), true),
            ];
        }
    }

    /** A menu that adds one of its kinds and then shows its own label again. */
    function adder(label, groups, add) {
        const node = el('select', 'input auto-add');
        node.setAttribute('aria-label', label);
        node.append(new Option(label, ''));
        groups.forEach(function ([title, pairs]) {
            const into = title ? el('optgroup') : node;
            if (title) { into.label = title; node.append(into); }
            into.append.apply(into, pairs.map(([id, text]) => new Option(text, id)));
        });
        node.addEventListener('change', function () { if (node.value) { add(node.value); render(); } });
        return node;
    }

    function group(on) {
        const node = el('div', 'auto-group');
        const head = pick(on, 'kind', [['all', 'All of these'], ['any', 'Any of these'], ['none', 'None of these']], 'all');
        head.setAttribute('aria-label', 'How the conditions count together');
        head.hidden = on.of.length === 0 || (on.of.length === 1 && on.kind === 'all');
        node.append(head);
        on.of.forEach(function (one, i) {
            const row = el('div', 'auto-condition');
            if (one.of) row.append(group(one));
            else {
                const fields = el('div', 'auto-fields');
                fields.append.apply(fields, conditionFields(one));
                row.append(fields);
            }
            row.append(button('Remove', 'Remove this condition', function () { on.of.splice(i, 1); render(); }));
            node.append(row);
        });
        node.append(adder('Add a condition', [['', CONDITIONS.filter((pair) => (pair[0] !== 'place' || options.places.length) && (pair[0] !== 'alert' || options.alerts.length))]], function (kind) {
            on.of.push(kind === 'group' ? { kind: 'any', of: [] } : { kind: kind });
        }));
        return node;
    }

    function label(kind) {
        const logic = LOGIC.find((pair) => pair[0] === kind);
        const action = options.actions.find((one) => one.do === kind);
        return logic ? logic[1] : action ? action.label : kind;
    }

    /** Text that can hold a value, and a menu that puts one in. */
    function text(on, spec) {
        const wrap = el('div', 'auto-text wide');
        const input = type(on, spec.key, '', { long: spec.type === 'long' });
        const names = ['trigger.value', 'trigger.name', 'now.time', 'now.date', 'now.day'].concat(D.names(draft.steps));
        const put = function (name) {
            const at = input.selectionStart === null ? input.value.length : input.selectionStart;
            input.value = input.value.slice(0, at) + '{' + name + '}' + input.value.slice(input.selectionEnd === null ? at : input.selectionEnd);
            input.dispatchEvent(new Event('input'));
        };
        const live = search(readings, 'auto-readings', '', function (one) { if (one.id) { put(one.id); live.hidden = true; live.value = ''; input.focus(); } });
        live.hidden = true;
        live.setAttribute('aria-label', 'Reading to put in');
        const menu = el('select', 'input auto-add');
        menu.setAttribute('aria-label', 'Put a value in ' + spec.label);
        menu.append(new Option('Put a value in', ''), new Option('A reading, as it is then', 'reading'));
        menu.append.apply(menu, names.map((name) => new Option(name, name)));
        menu.addEventListener('change', function () {
            if (menu.value === 'reading') { live.hidden = false; live.focus(); } else if (menu.value) put(menu.value);
            menu.value = '';
        });
        wrap.append(field(spec.label, input), menu, live);
        return wrap;
    }

    function named(on, key, list, keep) {
        const pairs = list.map((one) => [one.id, one.name]);
        if (keep === false && !on[key]) pairs.unshift(['', 'Pick a TV']);
        const node = pick(on, key, pairs, keep === false ? '' : (pairs.length ? pairs[0][0] : ''), write, keep);
        function write() { if (key !== 'slug') on.name = node.selectedOptions.length && node.value ? node.selectedOptions[0].textContent : ''; }
        write();
        return node;
    }

    function actionFields(on) {
        const action = options.actions.find((one) => one.do === on.do);
        if (!action) return [el('p', 'wide g-row-note', 'This step cannot be changed here.')];
        const ways = el('div', 'auto-ways wide');
        const out = [];
        action.fields.forEach(function (spec) {
            switch (spec.type) {
                case 'text':
                case 'long':
                    if (on.do === 'tv_tune' && spec.key === 'channel') {
                        const tv = options.targets.find((one) => one.id === on.target);
                        if (!tv || tv.type === 'roku') {
                            delete on.channel;
                            break;
                        }
                    }
                    out.push(text(on, spec));
                    break;
                case 'number': out.push(field(spec.label, type(on, spec.key, '', { type: typeof on[spec.key] === 'string' && on[spec.key].includes('{') ? 'text' : 'number' }))); break;
                case 'on':
                case 'off': ways.append(check(on, spec.key, spec.type === 'on', spec.label)); break;
                case 'choice': out.push(field(spec.label, pick(on, spec.key, Object.entries(spec.choices), Object.keys(spec.choices)[0]))); break;
                case 'salvo': out.push(field(spec.label, named(on, spec.key, options.salvos), true)); break;
                case 'target': {
                    let list = options.targets;
                    if (on.do === 'tv_tune') {
                        list = list.filter((one) => one.type === 'android_tv' || one.type === 'samsung');
                        const saved = list.find((one) => one.id === on[spec.key]);
                        if (on[spec.key] && !saved) {
                            delete on[spec.key];
                            delete on.name;
                            delete on.channel;
                            delete on.app;
                        }
                    }
                    out.push(field(spec.label, named(on, spec.key, list, on.do !== 'tv_tune')));
                    break;
                }
                case 'container': out.push(field(spec.label, named(on, spec.key, options.containers))); break;
                case 'vm': out.push(field(spec.label, named(on, spec.key, options.vms))); break;
                case 'entity': out.push(field(spec.label, search(entities, 'auto-entities', on.entity_id, function (one) {
                    on.entity_id = one.id;
                    on.name = one.name || '';
                    delete on.service;
                    render();
                }), true)); break;
                case 'service': {
                    const domain = (on.entity_id || '').split('.')[0];
                    const own = (domain ? [domain, 'homeassistant'] : Object.keys(options.services)).flatMap((one) => (options.services[one] || []).map((name) => [one + '.' + name, (one === domain ? '' : one + ': ') + name.replaceAll('_', ' ')]));
                    out.push(field(spec.label, pick(on, 'service', own, own.length ? (own.find((pair) => pair[0].endsWith('.turn_on')) || own[0])[0] : ''), true));
                    break;
                }
                case 'data': {
                    const part = { text: D.lines(on.data) };
                    const node = type(part, 'text', '', { long: true, placeholder: on.do === 'home' ? 'One on each line, such as brightness_pct: 40' : 'One on each line, such as title: Call back' });
                    node.addEventListener('input', () => { on.data = D.data(part.text); });
                    out.push(field(spec.label + ' (optional)', node, true));
                    break;
                }
                case 'path': out.push(field(spec.label, type(on, 'path', '', { placeholder: '/api/v1/todos/items' }), true)); break;
                default: out.push(field(spec.label, type(on, spec.key, '')));
            }
        });
        if (ways.children.length) out.push(ways);
        if (action.asks) {
            const just = check(on, 'just_do', false, 'Just do it, without asking me first');
            just.classList.add('wide');
            out.push(just);
        }
        if (on.do === 'home' || String(on.do || '').startsWith('ha_')) {
            const yes = check(on, 'confirm', false, 'I confirm this Home Assistant action');
            yes.classList.add('wide');
            out.push(yes);
        }
        return out;
    }

    function branch(title, steps, remove) {
        const node = el('div', 'auto-branch');
        const head = el('div', 'auto-branch-head');
        head.append(el('b', '', title));
        if (remove) head.append(remove);
        node.append(head);
        return [node, () => node.append(flow(steps))];
    }

    function logicFields(on) {
        switch (on.do) {
            case 'wait': return [duration(on, 'seconds', 300)];
            case 'until': return [group(on.when), field('For at most', duration(on, 'seconds', 3600)), field('Then', pick(on, 'then', [['stop', 'Stop'], ['go_on', 'Go on anyway']], 'stop'))];
            case 'repeat': {
                const kind = { v: on.when ? 'while' : 'times' };
                const part = pick(kind, 'v', [['times', 'A number of times'], ['while', 'While something is so']], kind.v, function () {
                    if (kind.v === 'while') on.when = D.open(null); else delete on.when;
                    render();
                });
                return [field('Repeat', part), field(on.when ? 'At most, times' : 'Times', type(on, 'times', 2, { type: 'number' }))].concat(on.when ? [group(on.when)] : [], flow(on.steps));
            }
            case 'block': {
                const pairs = options.blocks.map((one) => [one.id, one.name]);
                const part = { text: D.lines(on.with) };
                const node = type(part, 'text', '', { long: true, placeholder: 'One on each line, such as room: Den. The block reads it as {with.room}' });
                node.addEventListener('input', () => { on.with = D.data(part.text); });
                return [field('Block', pick(on, 'block_id', pairs, pairs.length ? pairs[0][0] : ''), true), field('Values for it (optional)', node, true)];
            }
            case 'if': {
                const out = [];
                on.cases.forEach(function (one, i) {
                    const [node, rest] = branch(i ? 'Or else, if' : 'If', one.steps, i ? button('Remove', 'Remove this branch', function () { on.cases.splice(i, 1); render(); }) : null);
                    node.append(group(one.when), el('b', 'auto-then', 'Then'));
                    rest();
                    out.push(node);
                });
                if (on.else) {
                    const [node, rest] = branch('Otherwise', on.else, button('Remove', 'Remove otherwise', function () { delete on.else; render(); }));
                    rest();
                    out.push(node);
                }
                const more = el('div', 'auto-ways');
                if (on.cases.length < 10) more.append(button('Add or else, if', 'Add another branch', function () { on.cases.push({ when: D.open(null), steps: [] }); render(); }));
                if (!on.else) more.append(button('Add otherwise', 'Add what to do otherwise', function () { on.else = []; render(); }));
                out.push(more);
                return out;
            }
            default: return [];
        }
    }

    function blank(kind) {
        return { if: { do: 'if', cases: [{ when: D.open(null), steps: [] }] }, until: { do: 'until', when: D.open(null) }, repeat: { do: 'repeat', times: 2, steps: [] } }[kind] || { do: kind };
    }

    function card(title, list, i, parts, wide) {
        const node = el('section', 'auto-card');
        const head = el('div', 'auto-card-head');
        const move = function (to) { const one = list.splice(i, 1)[0]; list.splice(to, 0, one); render(); };
        head.append(el('b', '', title));
        if (i > 0) head.append(button('Up', 'Move ' + title + ' up', () => move(i - 1)));
        if (i < list.length - 1) head.append(button('Down', 'Move ' + title + ' down', () => move(i + 1)));
        head.append(button('Remove', 'Remove ' + title, function () { list.splice(i, 1); render(); }));
        const fields = el('div', wide ? 'auto-branches' : 'auto-fields');
        fields.append.apply(fields, parts);
        node.append(head, fields);
        return node;
    }

    function flow(steps) {
        const node = el('div', 'auto-flow');
        steps.forEach(function (one, i) {
            const logic = LOGIC.some((pair) => pair[0] === one.do);
            node.append(card(label(one.do), steps, i, logic ? logicFields(one) : actionFields(one), one.do === 'if' || one.do === 'repeat' || one.do === 'until'));
        });
        const sources = { salvo: options.salvos, wake: options.targets, docker: options.containers, vm: options.vms, home: options.entities };
        node.append(adder('Add a step', [
            ['Do', options.actions.filter((one) => one.can && (!sources[one.do] || sources[one.do].length)).map((one) => [one.do, one.label])],
            ['Decide', LOGIC.filter((pair) => pair[0] !== 'block' || options.blocks.length)],
        ], (kind) => steps.push(blank(kind))));
        return node;
    }

    function part(title, node, note) {
        const wrap = el('section', 'auto-part');
        wrap.append(el('h3', '', title));
        if (note) wrap.append(el('p', 'g-row-note', note));
        wrap.append(node);
        return wrap;
    }

    function render() {
        const scroller = root.closest('.app-modal-panel');
        const top = scroller ? scroller.scrollTop : 0;
        const parts = [];
        if (!block) {
            const when = el('div', 'auto-flow');
            draft.triggers.forEach((one, i) => when.append(card(TRIGGERS.find((pair) => pair[0] === one.kind)[1], draft.triggers, i, triggerFields(one))));
            when.append(adder('Add what sets it off', [['', TRIGGERS.filter((pair) => (!['arrive', 'leave'].includes(pair[0]) || options.places.length) && (pair[0] !== 'alert' || options.alerts.length) && (pair[0] !== 'event' || options.entities.length))]], (kind) => draft.triggers.push({ kind: kind })));
            parts.push(part('When any of these happens', when, draft.triggers.length ? '' : 'With none, it only runs when you or an assistant runs it.'), part('Only if', group(draft.only_if)));
        }
        parts.push(part('Do', flow(draft.steps)));
        root.replaceChildren.apply(root, parts);
        if (scroller) scroller.scrollTop = top;
    }

    function list(id, items) {
        let node = document.getElementById(id);
        if (!node) { node = el('datalist'); node.id = id; document.body.append(node); }
        const map = new Map();
        items.forEach(function (one) {
            const text = map.has(one.text) ? one.text + ' (' + one.id + ')' : one.text;
            map.set(text, one);
        });
        node.replaceChildren.apply(node, Array.from(map.keys(), (text) => new Option('', text)));
        return map;
    }

    /** Draw the editor for one automation or block. Null is a new one. */
    function start(node, choices, saved, isBlock) {
        root = node;
        options = choices;
        block = isBlock;
        draft = D.read(saved);
        const seen = new Set();
        const all = options.entities.map((one) => ({ id: 'ha|' + one.id + '|state', text: one.name, name: one.name, unit: one.unit, choices: one.choices, now: one.now }))
            .concat(options.readings.map((one) => ({ id: one.key, text: [one.subject || one.group, one.label].join(': '), name: [one.subject, one.label].filter(Boolean).join(' '), unit: one.unit, choices: one.choices || [] })))
            .filter((one) => !seen.has(one.id) && seen.add(one.id));
        readings = list('auto-readings', all);
        entities = list('auto-entities', options.entities.map((one) => ({ id: one.id, text: one.name, name: one.name })));
        render();
        return draft;
    }

    return { start: start, body: () => D.body(draft, block) };
})();

if (typeof module !== 'undefined') module.exports = AutomationDraft;
