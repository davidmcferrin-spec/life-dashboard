/**
 * automations.js — the Rules page: when this happens, do that. Also the places, and where the person and the car are.
 */
'use strict';

const RuleView = (function () {
    const DAYS = [['', 'Every day'], ['1,2,3,4,5', 'Weekdays'], ['6,7', 'Weekends'], ['1', 'Mondays'], ['2', 'Tuesdays'], ['3', 'Wednesdays'], ['4', 'Thursdays'], ['5', 'Fridays'], ['6', 'Saturdays'], ['7', 'Sundays']];
    const VERBS = { turn_on: 'Turn on', turn_off: 'Turn off', lock: 'Lock', close_cover: 'Close' };

    /** The rule in one sentence: when, only if, then what. */
    function sentence(rule) {
        const only = rule.only.length ? ', only if ' + rule.only.join(' and ') : '';
        const wait = rule.wait_minutes ? ', after ' + rule.wait_minutes + ' minutes' : '';
        return 'When ' + rule.when + wait + only + ', ' + rule.does.join(', then ') + '.';
    }

    function status(rule) {
        if (!rule.enabled) return ['Off', 'neutral'];
        if (rule.waiting) return ['Waiting', 'warn'];
        if (rule.last_run && !rule.last_run.ok) return ['Failed', 'bad'];
        return ['On', 'ok'];
    }

    function days(text) {
        return text === '' ? [] : text.split(',').map(Number);
    }

    /** What the form says, as the API takes it. actions is a list already built. */
    function body(f, actions) {
        const [first, second] = f.kind.split(' ');
        const trigger = second ? { kind: second, who: first, place_id: Number(f.place_id) }
            : first === 'time' ? { kind: 'time', at: f.at, days: days(f.trigger_days) }
            : first === 'state' ? { kind: 'state', entity_id: f.sensor || '', is: f.sensor_is || '' } : { kind: first, alert_id: Number(f.alert_id) };
        const conditions = { where: [] };
        [['me', f.where_me], ['car', f.where_car]].forEach(function ([who, value]) {
            if (value) conditions.where.push({ who: who, there: value[0] === '+', place_id: Number(value.slice(1)) });
        });
        if (f.if_sensor) conditions.state = { entity_id: f.if_sensor, is: f.if_is };
        if (first !== 'time') Object.assign(conditions, { after: f.after, before: f.before, days: days(f.days) });
        return { name: f.name, trigger: trigger, conditions: conditions, actions: actions, wait_minutes: first === 'time' ? 0 : Number(f.wait_minutes) };
    }

    /** The other way round, for editing. */
    function fields(rule) {
        const t = rule.trigger;
        const only = rule.conditions.state || {};
        const where = (who) => (rule.conditions.where || []).filter((one) => one.who === who).map((one) => (one.there ? '+' : '-') + one.place_id)[0] || '';
        return {
            kind: t.who ? t.who + ' ' + t.kind : t.kind, place_id: String(t.place_id || ''), alert_id: String(t.alert_id || ''), at: t.at || '', trigger_days: (t.days || []).join(','),
            sensor: t.entity_id || '', sensor_is: t.is || '', if_sensor: only.entity_id || '', if_is: only.is || '',
            where_me: where('me'), where_car: where('car'), after: rule.conditions.after || '', before: rule.conditions.before || '', days: (rule.conditions.days || []).join(','),
            wait_minutes: String(rule.wait_minutes), name: rule.name,
        };
    }

    /** Which parts of the form a trigger uses. */
    function parts(kind) {
        if (kind === 'time') return ['time'];
        return [kind.startsWith('alert') ? 'alert' : kind === 'state' ? 'state' : 'place', 'wait', 'window'];
    }

    function count(rules) {
        if (!rules.length) return 'Nothing runs by itself yet.';
        const on = rules.filter((one) => one.enabled).length;
        return on + ' on' + (rules.length > on ? ', ' + (rules.length - on) + ' off' : '');
    }

    /** A page may save a rule with values its menus do not list, such as one an assistant made. */
    function extra(pairs, value, label) {
        return value === '' || pairs.some((pair) => pair[0] === value) ? pairs : pairs.concat([[value, label || value]]);
    }

    const SIZES = [100, 200, 400, 800, 1609, 3219, 8047, 16093, 24140, 32187, 80467, 160934];

    /** Miles first, then meters or kilometers. */
    function distance(meters) {
        const miles = meters / 1609.344;
        const m = Number(miles.toFixed(miles < 1 ? 2 : 1));
        const metric = meters >= 1000 ? Number((meters / 1000).toFixed(meters < 10000 ? 1 : 0)) + ' km' : meters + ' m';
        return m + (m === 1 ? ' mile (' : ' miles (') + metric + ')';
    }

    return { DAYS, VERBS, SIZES, distance, sentence, status, body, fields, parts, count, extra };
})();

(function () {
    if (typeof document === 'undefined' || !document.getElementById('rules-app')) return;
    const V = RuleView;
    const $ = (id) => document.getElementById(id);
    const api = window.LD.api;
    const errorLine = $('rules-error');
    const ruleForm = $('rule-form');
    const placeForm = $('place-form');
    const sourceForm = $('source-form');
    const actionList = $('rule-actions');
    let state = { rules: [], places: [], people: [], settings: {}, can_control: false };
    let options = null;
    let rule = null;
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
        if (!await window.AppModal.confirm({ title: 'Run "' + one.name + '" now?', message: 'It will ' + one.does.join(', then ') + '. The Only if part is not checked.', confirmLabel: 'Run' })) return;
        post('/automations/' + one.id + '/run', { confirm: true });
    }

    function draw(runs) {
        $('rules-count').textContent = V.count(state.rules);
        fill($('rules-list'), state.rules.map(function (one) {
            const [word, color] = V.status(one);
            const last = one.last_run ? ' Last ran ' + when(one.last_run.at) + '.' : '';
            return row(one.name, V.sentence(one) + last, [
                el('span', 'g-chip ' + color, word),
                button('Run', 'Run ' + one.name + ' now', () => run(one)),
                button(one.enabled ? 'Turn off' : 'Turn on', (one.enabled ? 'Turn off ' : 'Turn on ') + one.name, () => post('/automations/' + one.id, { enabled: !one.enabled })),
                button('Edit', 'Edit ' + one.name, () => openRule(one)),
            ]);
        }), state.places.length ? 'Pick New rule. For example: when the car leaves Home, turn the lights off.' : 'Add Home under Places first. Then a rule can act when you or the car come and go.');
        fill($('who-list'), state.people.map(function (one) {
            const detail = !one.known ? 'Not known. Pick Settings to connect it.'
                : (one.place === 'Away' && one.near ? 'Near ' + one.near + '. ' : '') + (one.also.length ? 'Also in ' + one.also.join(', ') + '. ' : '') + 'Since ' + when(one.since) + ', last seen ' + when(one.seen_at);
            return row(one.who === 'me' ? 'Me' : 'The car', detail, one.known ? [el('span', 'g-chip ' + (one.place === 'Away' ? 'neutral' : 'ok'), one.place)] : []);
        }), '');
        fill($('places-list'), state.places.map((one) => row(one.name, 'Within ' + V.distance(one.radius_m), [button('Edit', 'Edit ' + one.name, () => openPlace(one))])), 'No places yet.');
        fill($('runs-list'), runs.map(function (one) {
            const failed = one.results.filter((part) => !part.ok);
            const text = failed.length ? failed.map((part) => part.does + ': ' + part.error).join(' ') : one.results.map((part) => part.does).join(', then ');
            return row(one.name, one.why + '. ' + text.charAt(0).toUpperCase() + text.slice(1), [el('small', 'doc-date', when(one.at)), el('span', 'g-chip ' + (one.ok ? 'ok' : 'bad'), one.ok ? 'Done' : 'Failed')]);
        }), 'Nothing has run yet.');
    }

    function read() {
        const mine = ++turn;
        return Promise.all([api.get('/automations'), api.get('/location/now'), api.get('/automations/runs?limit=15')]).then(function ([rules, now, runs]) {
            if (mine !== turn) return;
            errorLine.classList.add('hidden');
            state = Object.assign({ rules: rules.automations }, now);
            draw(runs.runs);
        }).catch(function (err) { if (mine === turn) fail(err); });
    }

    function actionRow(action) {
        const node = el('div', 'rule-action');
        const what = el('select', 'input');
        const which = el('select', 'input');
        const text = el('input', 'input');
        const service = el('select', 'input');
        const boxes = el('div', 'rule-ways');
        what.setAttribute('aria-label', 'What to do');
        which.setAttribute('aria-label', 'Which one');
        service.setAttribute('aria-label', 'Do what to it');
        text.maxLength = 160;
        const kinds = [['notify', 'Tell me'], ['todo', 'Add a todo']];
        const old = action || { do: 'notify', web: true, phone: true };
        if (options.salvos.length || old.do === 'salvo') kinds.push(['salvo', 'Run a Wake Hub salvo']);
        if (options.entities.length || old.do === 'home') kinds.push(['home', 'Control Home Assistant']);
        menu(what, kinds, old.do);
        [['web', 'Dashboard'], ['phone', 'Phone'], ['pod', 'Voice pod'], ['urgent', 'Pop up on the phone']].forEach(function ([key, label]) {
            const wrap = el('label', 'check');
            const input = el('input');
            input.type = 'checkbox';
            input.dataset.way = key;
            input.checked = old[key] === true;
            wrap.append(input, ' ' + label);
            boxes.append(wrap);
        });
        text.value = old.title || '';
        function services() {
            const one = options.entities.find((entity) => entity.id === which.value);
            const list = one ? one.services : [old.service];
            menu(service, list.map((key) => [key, V.VERBS[key] || key]), old.service);
        }
        function shape() {
            const kind = what.value;
            text.hidden = kind !== 'notify' && kind !== 'todo';
            text.placeholder = kind === 'todo' ? 'What to do' : 'What to say';
            text.setAttribute('aria-label', text.placeholder);
            boxes.hidden = kind !== 'notify';
            which.hidden = kind !== 'salvo' && kind !== 'home';
            service.hidden = kind !== 'home';
            if (kind === 'salvo') menu(which, V.extra(options.salvos.map((one) => [one.slug, one.name]), old.slug || ''), old.slug);
            if (kind === 'home') { menu(which, V.extra(options.entities.map((one) => [one.id, one.name]), old.entity_id || '', old.name), old.entity_id); services(); }
        }
        what.addEventListener('change', shape);
        which.addEventListener('change', function () { if (what.value === 'home') services(); });
        const remove = button('Remove', 'Remove this action', function () { node.remove(); shut(); });
        node.append(what, which, service, text, boxes, remove);
        node.read = function () {
            if (what.value === 'salvo') return { do: 'salvo', slug: which.value };
            if (what.value === 'home') return { do: 'home', entity_id: which.value, service: service.value, name: which.selectedOptions.length ? which.selectedOptions[0].textContent : '' };
            const out = { do: what.value, title: text.value };
            if (what.value === 'notify') boxes.querySelectorAll('input').forEach((input) => { out[input.dataset.way] = input.checked; });
            return out;
        };
        shape();
        return node;
    }

    /** A rule needs one action, and six is the most. */
    function shut() {
        const rows = actionList.children;
        Array.from(rows).forEach((node) => { node.querySelector(':scope > .btn').hidden = rows.length === 1; });
        $('action-add').hidden = rows.length >= 6;
    }

    /** The states one sensor can be in, or only the saved one when Home Assistant does not list it. */
    function says(which, what, value) {
        const f = ruleForm.elements;
        const one = options.sensors.find((sensor) => sensor.id === f[which].value);
        menu(f[what], V.extra((one ? one.choices : []).map((word) => [word, word]), one ? '' : value), value);
        if (which === 'if_sensor') $('if-is').hidden = f.if_sensor.value === '';
    }

    /** Sensors for the trigger and for Only if. Without any, neither is offered. */
    function sensors(one, start) {
        const f = ruleForm.elements;
        const list = options.sensors.map((sensor) => [sensor.id, sensor.name]);
        const only = one && one.conditions.state;
        menu(f.sensor, V.extra(list, start.sensor || '', one && one.trigger.name), start.sensor);
        menu(f.if_sensor, V.extra([['', 'Any']].concat(list), start.if_sensor || '', only && only.name), start.if_sensor);
        says('sensor', 'sensor_is', start.sensor_is || '');
        says('if_sensor', 'if_is', start.if_is || '');
        const choice = f.kind.querySelector('[value="state"]');
        choice.hidden = choice.disabled = f.sensor.options.length === 0;
        $('if-sensor').hidden = f.if_sensor.options.length === 1;
    }

    function shapeRule() {
        const parts = V.parts(ruleForm.elements.kind.value);
        ruleForm.querySelectorAll('[data-for]').forEach((node) => { node.hidden = !parts.includes(node.dataset.for); });
    }

    function openRule(one) {
        api.get('/automations/options').then(function (next) {
            options = next;
            rule = one;
            ruleForm.reset();
            const f = ruleForm.elements;
            const start = one ? V.fields(one) : { kind: options.places.length ? 'me leave' : 'time', wait_minutes: '0' };
            const spots = options.places.map((spot) => [String(spot.id), spot.name]);
            const there = [['', 'Anywhere']];
            spots.forEach(([id, name]) => there.push(['+' + id, 'At ' + name], ['-' + id, 'Not at ' + name]));
            menu(f.place_id, spots);
            menu(f.alert_id, options.alerts.map((alert) => [String(alert.id), alert.name]));
            sensors(one, start);
            menu(f.where_me, there);
            menu(f.where_car, there);
            const spell = (value) => (value || '').split(',').map((day) => ['', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'][Number(day)]).join(', ');
            menu(f.trigger_days, V.extra(V.DAYS, start.trigger_days || '', spell(start.trigger_days)));
            menu(f.days, V.extra(V.DAYS, start.days || '', spell(start.days)));
            f.wait_minutes.querySelectorAll('[data-extra]').forEach((node) => node.remove());
            if (!Array.from(f.wait_minutes.options).some((node) => node.value === start.wait_minutes)) {
                const own = new Option(start.wait_minutes + ' minutes', start.wait_minutes);
                own.dataset.extra = '';
                f.wait_minutes.append(own);
            }
            Object.keys(start).forEach((key) => { if (start[key] !== '') f[key].value = start[key]; });
            actionList.replaceChildren.apply(actionList, (one ? one.actions : [null]).map(actionRow));
            $('rule-modal-title').textContent = one ? 'Edit rule' : 'New rule';
            $('rule-delete').hidden = !one;
            shapeRule();
            shut();
            GlassShell.openModal('rule-modal');
        }).catch(fail);
    }

    /** A size the list lacks, such as one an assistant saved, is put in its place. */
    function size(meters) {
        const all = V.SIZES.includes(meters) ? V.SIZES : V.SIZES.concat(meters).sort((a, b) => a - b);
        menu(placeForm.elements.radius_m, all.map((one) => [String(one), V.distance(one)]), String(meters));
    }

    let cities = [];
    let looking = 0;
    placeForm.elements.where.addEventListener('input', function () {
        const text = this.value.trim();
        const mine = ++looking;
        const picked = cities.find((one) => one.label === text);
        if (picked) {
            size(picked.radius_m);
            if (!placeForm.elements.name.value.trim()) placeForm.elements.name.value = picked.name;
            return;
        }
        // Coordinates and links are not looked up.
        if (text.length < 2 || !/^\p{L}/u.test(text) || text.includes('://')) return;
        setTimeout(function () {
            if (mine !== looking) return;
            api.get('/location/cities?q=' + encodeURIComponent(text)).then(function (found) {
                if (mine !== looking) return;
                cities = found.cities;
                const list = $('city-list');
                list.replaceChildren.apply(list, cities.map((one) => new Option('', one.label)));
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
        f.here.disabled = state.people.every((person) => person.who !== 'me' || person.point_at === null);
        size(one ? one.radius_m : 200);
        GlassShell.openModal('place-modal');
    }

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
            ['person_entity', 'car_entity'].forEach((key) => menu(f[key], V.extra([['', note]].concat(list.map((one) => [one.id, one.name + ' (' + one.id + ')'])), s[key]), s[key]));
        }
        entities([], 'Not used');
        GlassShell.openModal('source-modal');
        if (state.can_control) {
            api.get('/location/entities').then((found) => entities(found.entities, found.answered ? 'Not used' : 'Not used (Home Assistant did not answer)')).catch(fail);
        }
    }

    function submit(form, modal, path, body) {
        const save = form.querySelector('[type="submit"]');
        save.disabled = true;
        api.post(path, body).then(function () {
            GlassShell.closeModal(modal);
            return read();
        }).catch(fail).finally(function () { save.disabled = false; });
    }

    ruleForm.elements.kind.addEventListener('change', shapeRule);
    ruleForm.elements.sensor.addEventListener('change', () => says('sensor', 'sensor_is', ''));
    ruleForm.elements.if_sensor.addEventListener('change', () => says('if_sensor', 'if_is', ''));
    ruleForm.addEventListener('submit', function (event) {
        event.preventDefault();
        submit(ruleForm, 'rule-modal', '/automations' + (rule ? '/' + rule.id : ''), V.body(Object.fromEntries(new FormData(ruleForm)), Array.from(actionList.children).map((node) => node.read())));
    });
    placeForm.elements.here.addEventListener('change', function () { placeForm.elements.where.disabled = this.checked; });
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
        if (state.can_control) Object.assign(body, { person_entity: f.person_entity.value, car_entity: f.car_entity.value });
        submit(sourceForm, 'source-modal', '/location/settings', body);
    });
    $('rule-delete').addEventListener('click', async function () {
        if (!await window.AppModal.confirm({ title: 'Delete "' + rule.name + '"?', message: 'It stops running, and its history goes with it.', confirmLabel: 'Delete', danger: true })) return;
        submit(ruleForm, 'rule-modal', '/automations/' + rule.id + '/delete', { confirm: true });
    });
    $('place-delete').addEventListener('click', async function () {
        if (!await window.AppModal.confirm({ title: 'Delete ' + place.name + '?', message: 'Rules can no longer use it.', confirmLabel: 'Delete', danger: true })) return;
        submit(placeForm, 'place-modal', '/location/places/' + place.id + '/delete', { confirm: true });
    });
    $('source-forget').addEventListener('click', async function () {
        if (!await window.AppModal.confirm({ title: 'Delete location history?', message: 'Every point from the phone and Home Assistant is deleted for good. Places, flights, and hotels stay.', confirmLabel: 'Delete', danger: true })) return;
        submit(sourceForm, 'source-modal', '/location/forget', { confirm: true });
    });
    $('action-add').addEventListener('click', function () { actionList.append(actionRow(null)); shut(); });
    $('rule-new').addEventListener('click', () => openRule(null));
    $('place-new').addEventListener('click', () => openPlace(null));
    $('source-open').addEventListener('click', openSource);
    read();
    document.addEventListener('visibilitychange', function () { if (!document.hidden) read(); });
})();

if (typeof module !== 'undefined') module.exports = RuleView;
