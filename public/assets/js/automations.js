/**
 * automations.js — the Automations page: the list, what waits for a yes, the blocks, what ran, the places, and
 * where the person and the car are. The editor is automation-editor.js.
 */
'use strict';

const AutomationView = (function () {
    const RUNS = { done: ['Done', 'ok'], failed: ['Failed', 'bad'], stopped: ['Stopped', 'neutral'], waiting: ['Waiting', 'warn'], asking: ['Asking you', 'warn'], ready: ['Running', 'warn'] };

    /** One automation in a sentence: when, only if, then what. */
    function sentence(one) {
        const does = one.does.join(', then ');
        const start = one.when.length ? 'When ' + one.when.join(', or ') + (one.only ? ', only if ' + one.only : '') + ': ' : 'Run by hand: ';
        return start + does + '.';
    }

    function status(one) {
        if (!one.enabled) return ['Off', 'neutral'];
        const run = one.last_run ? one.last_run.status : '';
        if (run === 'waiting' || run === 'asking' || run === 'ready' || run === 'failed') return RUNS[run];
        return ['On', 'ok'];
    }

    function count(all, live) {
        if (!all.length) return 'Nothing runs by itself yet.';
        const on = all.filter((one) => one.enabled).length;
        const heard = live.home ? 'Home Assistant is heard at once.' : live.running ? 'Times and places are checked every few seconds.' : 'Checked every 2 minutes.';
        return on + ' on' + (all.length > on ? ', ' + (all.length - on) + ' off' : '') + '. ' + heard;
    }

    /** One step of a run in words. */
    function part(one) {
        const text = one.does.charAt(0).toUpperCase() + one.does.slice(1);
        return text + (one.ok ? (one.note ? ': ' + one.note.toLowerCase() : '') : ': ' + one.error);
    }

    const SIZES = [100, 200, 400, 800, 1609, 3219, 8047, 16093, 24140, 32187, 80467, 160934];

    /** Miles first, then meters or kilometers. */
    function distance(meters) {
        const miles = meters / 1609.344;
        const m = Number(miles.toFixed(miles < 1 ? 2 : 1));
        const metric = meters >= 1000 ? Number((meters / 1000).toFixed(meters < 10000 ? 1 : 0)) + ' km' : meters + ' m';
        return m + (m === 1 ? ' mile (' : ' miles (') + metric + ')';
    }

    return { RUNS, SIZES, distance, sentence, status, count, part };
})();

(function () {
    if (typeof document === 'undefined' || !document.getElementById('rules-app')) return;
    const V = AutomationView;
    const $ = (id) => document.getElementById(id);
    const api = window.LD.api;
    const errorLine = $('rules-error');
    const ruleForm = $('rule-form');
    const placeForm = $('place-form');
    const sourceForm = $('source-form');
    let state = { rules: [], blocks: [], asks: [], places: [], people: [], settings: {}, can_control: false };
    let rule = null;
    let isBlock = false;
    let place = null;
    let turn = 0;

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

    function menu(select, pairs, value) {
        select.replaceChildren.apply(select, pairs.map(([key, label]) => new Option(label, key)));
        if (value !== undefined && pairs.some((pair) => pair[0] === value)) select.value = value;
    }

    function fill(node, rows, empty) {
        node.replaceChildren.apply(node, rows.length ? rows : [el('p', 'g-empty', empty)]);
    }

    function row(title, detail, ends) {
        const node = el('div', 'g-row');
        const about = el('div');
        about.append(el('b', '', title));
        if (detail) about.append(el('small', '', detail));
        const end = el('div', 'end alert-end');
        end.append.apply(end, ends);
        node.append(about, end);
        return node;
    }

    function when(stamp) {
        const at = new Date(stamp);
        const zone = $('rules-app').dataset.timezone;
        const day = (time) => time.toLocaleDateString('en-US', { timeZone: zone });
        return at.toLocaleString('en-US', Object.assign({ timeZone: zone, hour: 'numeric', minute: '2-digit' }, day(at) === day(new Date()) ? {} : { month: 'short', day: 'numeric' }));
    }

    function fail(err) { GlassShell.fail(errorLine, err); }

    function post(path, body) {
        return api.post(path, body).then(read).catch(fail);
    }

    async function run(one) {
        if (!await window.AppModal.confirm({ title: 'Run "' + one.name + '" now?', message: 'It will ' + one.does.join(', then ') + '. You are saying yes to every step, and Only if is not checked.', confirmLabel: 'Run' })) return;
        post('/automations/' + one.id + '/run', { confirm: true });
    }

    function draw(runs) {
        $('rules-count').textContent = V.count(state.rules, state.live);
        $('asks').hidden = state.asks.length === 0;
        fill($('asks-list'), state.asks.map((one) => row('OK to ' + one.says + '?', one.name + '. ' + one.why + '. No answer by ' + when(one.expires_at) + ' means no.', [
            button('Yes', 'Yes, ' + one.says, () => post('/automations/asks/' + one.id, { yes: true }), 'btn-primary'),
            button('No', 'No, do not ' + one.says, () => post('/automations/asks/' + one.id, { yes: false })),
        ])), '');
        fill($('rules-list'), state.rules.map(function (one) {
            const [word, color] = V.status(one);
            const last = one.last_run ? ' Last ran ' + when(one.last_run.at) + '.' : '';
            return row(one.name, V.sentence(one) + last, (one.on_phone ? [el('span', 'g-chip neutral', 'On the phone')] : []).concat([
                el('span', 'g-chip ' + color, word),
                button('Run', 'Run ' + one.name + ' now', () => run(one)),
                button(one.enabled ? 'Turn off' : 'Turn on', (one.enabled ? 'Turn off ' : 'Turn on ') + one.name, () => post('/automations/' + one.id, { enabled: !one.enabled })),
                button('Edit', 'Edit ' + one.name, () => openRule(one, false)),
            ]));
        }), state.places.length ? 'Pick New automation. For example: when the car leaves Home, turn the lights off.' : 'Add Home under Places first. Then an automation can act when you or the car come and go.');
        fill($('blocks-list'), state.blocks.map((one) => row(one.name, one.about || one.does.join(', then ') + '.', [button('Edit', 'Edit ' + one.name, () => openRule(one, true))])), 'A block is steps under one name that any automation can use.');
        fill($('who-list'), state.people.map(function (one) {
            const arrived = one.arrived_at ? 'Arrived ' + when(one.arrived_at) : 'Tracking started ' + when(one.tracking_started_at || one.since);
            const detail = !one.known ? 'Not known. Pick Settings to connect it.'
                : (one.place === 'Away' && one.near ? 'Near ' + one.near + '. ' : '') + (one.also.length ? 'Also in ' + one.also.join(', ') + '. ' : '') + arrived + ', last seen ' + when(one.seen_at);
            return row(one.who === 'me' ? 'Me' : (one.who === 'them' ? 'The other person' : 'The car'), detail, one.known ? [el('span', 'g-chip ' + (one.place === 'Away' ? 'neutral' : 'ok'), one.place)] : []);
        }), '');
        fill($('places-list'), state.places.map((one) => row(one.name, 'Within ' + V.distance(one.radius_m), [button('Edit', 'Edit ' + one.name, () => openPlace(one))])), 'No places yet.');
        const opened = new Set(Array.from($('runs-list').querySelectorAll('details[open]'), (node) => node.dataset.id));
        fill($('runs-list'), runs.map(function (one) {
            const [word, color] = V.RUNS[one.status];
            const node = el('details', 'auto-run');
            const head = el('summary');
            node.dataset.id = String(one.id);
            node.open = opened.has(node.dataset.id);
            const end = [el('small', 'doc-date', when(one.at)), el('span', 'g-chip ' + color, word)];
            const failed = one.results.find((step) => !step.ok);
            head.append(row(one.name, one.why + '.' + (failed ? ' ' + V.part(failed) : one.until ? ' Until ' + when(one.until) + '.' : ''), end));
            const steps = el('ol');
            steps.append.apply(steps, one.results.length ? one.results.map((step) => el('li', step.ok ? '' : 'bad', V.part(step))) : [el('li', '', 'Nothing yet.')]);
            node.append(head, steps);
            if (one.until) node.append(button('Stop it', 'Stop this run of ' + one.name, () => post('/automations/runs/' + one.id + '/stop', {})));
            return node;
        }), 'Nothing has run yet.');
    }

    function read() {
        const mine = ++turn;
        return Promise.all([api.get('/automations'), api.get('/location/now'), api.get('/automations/runs?limit=15')]).then(function ([rules, now, runs]) {
            if (mine !== turn) return;
            errorLine.classList.add('hidden');
            state = Object.assign({ rules: rules.automations, blocks: rules.blocks, asks: rules.asks, live: rules.live }, now);
            draw(runs.runs);
        }).catch(function (err) { if (mine === turn) fail(err); });
    }

    function openRule(one, asBlock) {
        api.get('/automations/options').then(function (options) {
            rule = one;
            isBlock = asBlock;
            ruleForm.reset();
            const f = ruleForm.elements;
            const draft = AutomationEditor.start($('rule-editor'), options, one, asBlock);
            ['name', 'about', 'again', 'cooldown_minutes', 'ask_minutes'].forEach(function (key) {
                if (f[key].tagName === 'SELECT') Array.from(f[key].options).filter((node) => node.dataset.extra).forEach((node) => node.remove());
                if (f[key].tagName === 'SELECT' && !Array.from(f[key].options).some((node) => node.value === draft[key])) {
                    const own = new Option(draft[key] + ' minutes', draft[key]);
                    own.dataset.extra = '1';
                    f[key].append(own);
                }
                f[key].value = draft[key];
                f[key].oninput = f[key].onchange = () => { draft[key] = f[key].value; };
            });
            f.on_phone.checked = draft.on_phone;
            f.on_phone.onchange = () => { draft.on_phone = f.on_phone.checked; };
            ruleForm.querySelectorAll('[data-rule]').forEach((node) => { node.hidden = asBlock; });
            ruleForm.querySelectorAll('[data-block]').forEach((node) => { node.hidden = !asBlock; });
            f.new_hook.closest('label').hidden = asBlock || !one || !one.triggers.some((trigger) => trigger.kind === 'webhook');
            $('rule-problems').textContent = options.problems.join(' ');
            $('rule-test').replaceChildren();
            $('rule-modal-title').textContent = (one ? 'Edit ' : 'New ') + (asBlock ? 'block' : 'automation');
            $('rule-delete').hidden = !one;
            GlassShell.openModal('rule-modal');
        }).catch(fail);
    }

    /** What it would do now, step by step. */
    function rehearse() {
        const node = $('rule-test');
        node.replaceChildren(el('li', '', 'Trying…'));
        api.post('/automations/test', Object.assign(AutomationEditor.body(), isBlock ? { triggers: [], only_if: null } : {})).then(function (found) {
            const said = (is) => is === null ? 'not known' : is ? 'yes' : 'no';
            const lines = found.only_if ? [el('li', '', 'Only if ' + found.only_if.says + ': ' + said(found.only_if.is))] : [];
            found.path.forEach((one) => lines.push(el('li', '', (one.kind === 'if' ? 'If ' : one.kind === 'until' ? 'Wait until ' : '') + one.says + (one.kind === 'if' || one.kind === 'until' ? ': ' + said(one.is) : '') + (one.asks ? ' (asks you first)' : ''))));
            node.replaceChildren.apply(node, lines);
        }).catch(function (err) { node.replaceChildren(); fail(err); });
    }

    function saveRule() {
        const body = AutomationEditor.body();
        const f = ruleForm.elements;
        if (!isBlock && f.new_hook.checked) body.new_hook = true;
        submit(ruleForm, 'rule-modal', (isBlock ? '/automations/blocks' : '/automations') + (rule ? '/' + rule.id : ''), body, function (saved) {
            if (!saved.hook) return;
            $('hook-address').value = location.origin + saved.hook;
            GlassShell.openModal('hook-modal');
        });
    }

    /** A size the list lacks, such as one an assistant saved, is put in its place. */
    function size(meters) {
        const all = V.SIZES.includes(meters) ? V.SIZES : V.SIZES.concat(meters).sort((a, b) => a - b);
        menu(placeForm.elements.radius_m, all.map((one) => [String(one), V.distance(one)]), String(meters));
    }

    let looking = 0;
    const where = placeForm.elements.where;
    const found = PickList.attach(where, function (one) {
        looking++;
        where.value = one.text;
        size(one.radius_m);
        if (!placeForm.elements.name.value.trim()) placeForm.elements.name.value = one.name;
        found.show([]);
    }, function () {
        const open = !found.list.hidden;
        found.show([]);
        return open;
    });
    where.closest('label').after(found.list);
    where.addEventListener('input', function () {
        const text = where.value.trim();
        const mine = ++looking;
        // Coordinates and links are not looked up.
        if (text.length < 2 || !/^\p{L}/u.test(text) || text.includes('://')) { found.show([]); return; }
        setTimeout(function () {
            if (mine !== looking) return;
            api.get('/location/cities?q=' + encodeURIComponent(text)).then(function (answer) {
                if (mine === looking) found.show(answer.cities.map((one) => ({ id: one.label, text: one.label, name: one.name, radius_m: one.radius_m })));
            }).catch(() => {});
        }, 200);
    });

    function openPlace(one) {
        place = one;
        placeForm.reset();
        const f = placeForm.elements;
        $('place-modal-title').textContent = one ? 'Edit place' : 'Add place';
        $('place-delete').hidden = !one;
        f.name.value = one ? one.name : '';
        f.kind.value = one ? one.kind : state.places.some((other) => other.kind === 'home') ? 'office' : 'home';
        f.where.value = one ? one.latitude + ', ' + one.longitude : '';
        f.where.disabled = false;
        looking++;
        found.show([]);
        f.here.disabled = state.people.every((person) => person.who !== 'me' || person.point_at === null);
        size(one ? one.radius_m : 200);
        GlassShell.openModal('place-modal');
    }

    const sources = { person_entity: '', car_entity: '', partner_entity: '' };

    function openSource() {
        const f = sourceForm.elements;
        const s = state.settings;
        const keep = String(s.keep_days);
        f.keep_days.querySelectorAll('[data-extra]').forEach((node) => node.remove());
        if (!Array.from(f.keep_days.options).some((node) => node.value === keep)) {
            const own = new Option(keep + ' days', keep);
            own.dataset.extra = '';
            f.keep_days.append(own);
        }
        f.keep_days.value = keep;
        sourceForm.querySelectorAll('[data-admin]').forEach((node) => { node.hidden = !state.can_control; });
        function entities(list, note) {
            const items = [{ id: '', text: note }].concat(AutomationDraft.things(list));
            [['person_entity', 'Me, in Home Assistant'], ['car_entity', 'The car, in Home Assistant'], ['partner_entity', 'The other person, in Home Assistant']].forEach(function ([key, label]) {
                sources[key] = s[key];
                $('source-' + key).replaceChildren(PickList.create({ label: label, items: items, value: s[key], none: true, onPick: function (one) { sources[key] = one.id; } }));
            });
        }
        entities([], 'Not used');
        GlassShell.openModal('source-modal');
        if (state.can_control) {
            api.get('/location/entities').then((found) => entities(found.entities, found.answered ? 'Not used' : 'Not used (Home Assistant did not answer)')).catch(fail);
        }
    }

    function submit(form, modal, path, body, then) {
        const save = form.querySelector('[type="submit"]');
        save.disabled = true;
        api.post(path, body).then(function (saved) {
            GlassShell.closeModal(modal);
            if (then) then(saved);
            return read();
        }).catch(fail).finally(function () { save.disabled = false; });
    }

    ruleForm.addEventListener('submit', function (event) { event.preventDefault(); saveRule(); });
    // A click beside the form would throw away what was built.
    $('rule-modal').querySelector('.app-modal-backdrop').removeAttribute('data-close');
    placeForm.elements.here.addEventListener('change', function () { where.disabled = this.checked; looking++; found.show([]); });
    placeForm.addEventListener('submit', function (event) {
        event.preventDefault();
        const f = placeForm.elements;
        const body = { name: f.name.value, kind: f.kind.value, radius_m: Number(f.radius_m.value) };
        if (f.here.checked) body.here = true; else body.where = f.where.value;
        submit(placeForm, 'place-modal', '/location/places' + (place ? '/' + place.id : ''), body);
    });
    sourceForm.addEventListener('submit', function (event) {
        event.preventDefault();
        const f = sourceForm.elements;
        const body = { keep_days: Number(f.keep_days.value) };
        if (state.can_control) Object.assign(body, sources);
        submit(sourceForm, 'source-modal', '/location/settings', body);
    });
    $('rule-delete').addEventListener('click', async function () {
        if (!await window.AppModal.confirm({ title: 'Delete "' + rule.name + '"?', message: isBlock ? 'It is gone for good.' : 'It stops running, and its history goes with it.', confirmLabel: 'Delete', danger: true })) return;
        submit(ruleForm, 'rule-modal', (isBlock ? '/automations/blocks/' : '/automations/') + rule.id + '/delete', { confirm: true });
    });
    $('place-delete').addEventListener('click', async function () {
        if (!await window.AppModal.confirm({ title: 'Delete ' + place.name + '?', message: 'Automations can no longer use it.', confirmLabel: 'Delete', danger: true })) return;
        submit(placeForm, 'place-modal', '/location/places/' + place.id + '/delete', { confirm: true });
    });
    $('source-forget').addEventListener('click', async function () {
        if (!await window.AppModal.confirm({ title: 'Delete location history?', message: 'Every point from the phone and Home Assistant is deleted for good. Places, flights, and hotels stay.', confirmLabel: 'Delete', danger: true })) return;
        submit(sourceForm, 'source-modal', '/location/forget', { confirm: true });
    });
    $('rule-try').addEventListener('click', rehearse);
    $('hook-copy').addEventListener('click', function () {
        $('hook-address').select();
        navigator.clipboard?.writeText($('hook-address').value).then(() => { this.textContent = 'Copied'; }).catch(() => {});
    });
    $('rule-new').addEventListener('click', () => openRule(null, false));
    $('block-new').addEventListener('click', () => openRule(null, true));
    $('place-new').addEventListener('click', () => openPlace(null));
    $('source-open').addEventListener('click', openSource);
    read();
    document.addEventListener('visibilitychange', function () { if (!document.hidden) read(); });
    setInterval(function () { if (!document.hidden) read(); }, 15000);
})();

if (typeof module !== 'undefined') module.exports = AutomationView;
