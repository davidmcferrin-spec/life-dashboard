/**
 * house.js — the House page: Home Assistant's devices by room, what each one can do, and its details.
 */
'use strict';

const HouseView = (function () {
    const CONTROL = ['light', 'switch', 'fan', 'lock', 'cover', 'valve', 'climate', 'humidifier', 'water_heater', 'media_player', 'vacuum', 'lawn_mower',
        'alarm_control_panel', 'siren', 'camera', 'scene', 'script', 'button', 'input_boolean', 'input_button', 'input_select', 'input_number', 'select', 'number'];
    const SENSOR = ['sensor', 'binary_sensor', 'weather', 'person', 'device_tracker'];
    const ONOFF = ['light', 'switch', 'fan', 'input_boolean', 'media_player', 'humidifier', 'siren'];
    const RUN = { scene: 'turn_on', script: 'turn_on', button: 'press', input_button: 'press' };
    const WORDS = { on: 'On', off: 'Off', not_home: 'Away', unavailable: 'Not answering', unknown: 'Unknown' };
    const PAIRS = {
        occupancy: ['Occupied', 'Empty'], motion: ['Motion', 'No motion'], presence: ['Home', 'Away'], door: ['Open', 'Closed'], garage_door: ['Open', 'Closed'], window: ['Open', 'Closed'],
        opening: ['Open', 'Closed'], moisture: ['Wet', 'Dry'], smoke: ['Smoke', 'Clear'], gas: ['Gas', 'Clear'], problem: ['Problem', 'OK'], connectivity: ['Connected', 'Disconnected'], battery: ['Low', 'OK'],
    };

    function domain(one) { return one.entity_id.split('.')[0]; }

    function when(iso) {
        const date = new Date(iso);
        return isNaN(date) ? '' : date.toLocaleString('en-US', { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' });
    }

    /** What a state is called. A scene or a button only knows when it last ran. */
    function words(one) {
        const kind = domain(one);
        if (one.state in WORDS && one.state.startsWith('un')) return kind in RUN ? 'Never run' : WORDS[one.state];
        const pair = kind === 'binary_sensor' ? PAIRS[one.class] : null;
        if (pair && (one.state === 'on' || one.state === 'off')) return pair[one.state === 'on' ? 0 : 1];
        if (one.unit) return one.state + (one.unit === '%' ? '' : ' ') + one.unit;
        if (/^\d{4}-\d\d-\d\dT/.test(one.state)) return when(one.state);
        return WORDS[one.state] || one.state.charAt(0).toUpperCase() + one.state.slice(1).replace(/_/g, ' ');
    }

    /** The one button a row carries: [label, service], or null. */
    function quick(one) {
        const kind = domain(one);
        if (one.state === 'unavailable') return null;
        if (kind in RUN) return [kind.endsWith('button') ? 'Press' : 'Run', RUN[kind]];
        if (kind === 'lock') return one.state === 'locked' ? ['Unlock', 'unlock'] : ['Lock', 'lock'];
        if (kind === 'cover' || kind === 'valve') return one.state === 'closed' ? ['Open', 'open_' + kind] : ['Close', 'close_' + kind];
        if (ONOFF.includes(kind)) return one.state === 'off' ? ['Turn on', 'turn_on'] : ['Turn off', 'turn_off'];
        return null;
    }

    function shown(states, find, kind) {
        const text = find.trim().toLowerCase();
        const kinds = kind === 'control' ? CONTROL : kind === 'sensor' ? SENSOR : null;
        return states.filter((one) => (!kinds || kinds.includes(domain(one)))
            && (!text || (one.name + ' ' + one.entity_id + ' ' + (one.area || '')).toLowerCase().includes(text)));
    }

    /** [room, devices] by name, with what has no room last. */
    function rooms(states) {
        const map = new Map();
        states.forEach(function (one) {
            const room = one.area || '';
            if (!map.has(room)) map.set(room, []);
            map.get(room).push(one);
        });
        return Array.from(map).sort((a, b) => (a[0] === '') - (b[0] === '') || a[0].localeCompare(b[0])).map(([room, list]) => [room || 'No room', list]);
    }

    function count(states) {
        const quiet = states.filter((one) => one.state === 'unavailable').length;
        return states.length + (states.length === 1 ? ' device' : ' devices') + (quiet ? ', ' + quiet + ' not answering' : '');
    }

    /** "turn_on" is Turn on. */
    function title(service) { return service.charAt(0).toUpperCase() + service.slice(1).replace(/_/g, ' '); }

    return { domain, when, words, quick, shown, rooms, count, title };
})();

(function () {
    if (typeof document === 'undefined' || !document.getElementById('house-app')) return;
    const MOST = 60;
    const $ = (id) => document.getElementById(id);
    const api = window.LD.api;
    const errorLine = $('house-error');
    const form = $('house-form');
    const open = new Set();
    let states = [];
    let current = null;
    let services = {};
    let turn = 0;
    let drawn = '';

    function el(tag, className, text) {
        const node = document.createElement(tag);
        if (className) node.className = className;
        if (text !== undefined) node.textContent = text;
        return node;
    }

    function button(label, name, run) {
        const node = el('button', 'btn', label);
        node.type = 'button';
        node.setAttribute('aria-label', label + ': ' + name);
        node.addEventListener('click', function () { run(node); });
        return node;
    }

    function row(one) {
        const node = el('div', 'g-row');
        const about = el('div');
        about.append(el('b', '', one.name), el('small', '', HouseView.words(one)));
        const end = el('div', 'end alert-end');
        const quick = HouseView.quick(one);
        if (quick) {
            end.append(button(quick[0], one.name, function (node) {
                node.disabled = true;
                act(one, quick[1], {}).catch(function (err) { GlassShell.fail(errorLine, err); }).finally(function () { node.disabled = false; });
            }));
        }
        end.append(button('Details', one.name, function () { details(one); }));
        node.append(about, end);
        return node;
    }

    function draw() {
        const list = HouseView.shown(states, $('house-find').value, $('house-kind').value);
        const next = JSON.stringify([list.map((one) => [one.entity_id, one.name, one.state, one.area]), Array.from(open)]);
        $('house-count').textContent = states.length ? HouseView.count(list) : 'Nothing to show yet.';
        // An unchanged list is left alone, so focus and scrolling stay where they are.
        if (next === drawn) return;
        drawn = next;
        const panels = HouseView.rooms(list).map(function ([room, devices]) {
            const panel = el('section', 'g-panel');
            const head = el('header', 'g-panel-head');
            head.append(el('h2', 'g-panel-title', room), el('small', '', String(devices.length)));
            const body = el('div', 'g-home-list');
            const all = open.has(room);
            body.append.apply(body, (all ? devices : devices.slice(0, MOST)).map(row));
            if (!all && devices.length > MOST) body.append(button('Show all ' + devices.length, room, function () { open.add(room); draw(); }));
            panel.append(head, body);
            return panel;
        });
        if (panels.length === 0) {
            const panel = el('section', 'g-panel');
            panel.append(el('p', 'g-empty', states.length ? 'Nothing matches.' : 'Nothing came back from Home Assistant.'));
            panels.push(panel);
        }
        $('house-rooms').replaceChildren.apply($('house-rooms'), panels);
    }

    function read() {
        const mine = ++turn;
        return Promise.all([
            api.get('/homeassistant/states?areas=1&limit=5000'),
            api.get('/homeassistant/summary').catch(function () { return null; }),
        ]).then(function (pair) {
            if (mine !== turn) return;
            errorLine.classList.add('hidden');
            states = pair[0].states;
            const sum = pair[1];
            const line = $('house-summary');
            if (sum && line) {
                const people = (sum.people || []).map(function (one) { return one.name + ' ' + one.state; }).join(', ');
                const travel = (sum.travel || []).map(function (one) { return one.name + ' ' + one.state; }).join(', ');
                line.textContent = [people, travel, sum.entity_count ? sum.entity_count + ' entities' : ''].filter(Boolean).join(' · ');
            }
            draw();
        }).catch(function (err) {
            if (mine !== turn) return;
            if (!states.length) $('house-count').textContent = 'Not connected.';
            GlassShell.fail(errorLine, err);
        });
    }

    /** The server says which calls need a yes. It is asked for here, then the call is sent again. */
    async function act(one, service, data) {
        const body = { domain: HouseView.domain(one), service: service, data: Object.assign({}, data, { entity_id: one.entity_id }) };
        try {
            await api.post('/homeassistant/call', body);
        } catch (err) {
            if (!err.fields || !err.fields.confirm) throw err;
            const ok = await window.AppModal.confirm({ title: HouseView.title(service) + ': ' + one.name + '?', message: 'This happens at the house right away.', confirmLabel: HouseView.title(service) });
            if (!ok) return false;
            await api.post('/homeassistant/call', Object.assign(body, { confirm: true }));
        }
        read();
        // A device takes a moment to report back.
        setTimeout(read, 2000);
        return true;
    }

    function help() {
        const service = services[form.elements.service.value] || {};
        const fields = Object.keys(service.fields || {}).filter((name) => name !== 'code');
        $('house-options').hidden = fields.length === 0;
        $('house-help').textContent = [service.description, fields.length ? 'Options: ' + fields.join(', ') + '.' : ''].filter(Boolean).join(' ');
    }

    function details(one) {
        const kind = HouseView.domain(one);
        const still = () => current === one;
        current = one;
        services = {};
        form.reset();
        form.hidden = true;
        $('house-code').hidden = true;
        $('house-picture').hidden = true;
        $('house-modal-title').textContent = one.name;
        $('house-state').textContent = HouseView.words(one) + (one.changed ? ', since ' + HouseView.when(one.changed) : '') + ' · ' + one.entity_id;
        $('house-history').replaceChildren(el('p', 'g-empty', 'Loading…'));
        $('house-facts').replaceChildren();
        GlassShell.openModal('house-modal');
        const id = encodeURIComponent(one.entity_id);
        api.get('/homeassistant/state?entity_id=' + id).then(function (data) {
            if (!still()) return;
            const facts = data.states[0].attributes || {};
            $('house-code').hidden = !(facts.code_format && ['lock', 'alarm_control_panel'].includes(kind));
            Object.keys(facts).forEach(function (key) {
                // A picture's address can carry a token.
                if (key === 'entity_picture' || key === 'access_token') return;
                $('house-facts').append(el('dt', '', key.replace(/_/g, ' ')), el('dd', '', typeof facts[key] === 'object' ? JSON.stringify(facts[key]) : String(facts[key])));
            });
        }).catch(function (err) { if (still()) GlassShell.fail(errorLine, err); });
        api.get('/homeassistant/services?domain=' + kind).then(function (data) {
            if (!still()) return;
            services = data.services;
            const quick = HouseView.quick(one);
            form.elements.service.replaceChildren.apply(form.elements.service, Object.keys(services).filter((name) => name !== 'reload').map((name) => new Option(services[name].name || HouseView.title(name), name)));
            if (quick && services[quick[1]]) form.elements.service.value = quick[1];
            form.hidden = form.elements.service.options.length === 0;
            help();
        }).catch(function (err) {
            // A sensor has no services, which is not a fault.
            if (still() && err.status !== 404) GlassShell.fail(errorLine, err);
        });
        api.get('/homeassistant/history?entity_id=' + id).then(function (data) {
            if (!still()) return;
            const points = data.history.length ? data.history[0].points.slice(-20).reverse() : [];
            $('house-history').replaceChildren.apply($('house-history'), points.length ? points.map(function (point) {
                const node = el('div', 'g-row');
                node.append(el('span', '', HouseView.words(Object.assign({}, one, { state: point.state }))), el('small', 'end', HouseView.when(point.at)));
                return node;
            }) : [el('p', 'g-empty', 'No changes kept.')]);
        }).catch(function () { if (still()) $('house-history').replaceChildren(el('p', 'g-empty', 'Its history could not be read.')); });
        if (kind === 'camera') {
            api.get('/homeassistant/camera?entity_id=' + id).then(function (data) {
                if (!still()) return;
                $('house-picture').src = 'data:' + data.image.type + ';base64,' + data.image.data;
                $('house-picture').alt = one.name + ' now';
                $('house-picture').hidden = false;
            }).catch(function (err) { if (still()) GlassShell.fail(errorLine, err); });
        }
    }

    form.addEventListener('submit', function (event) {
        event.preventDefault();
        const send = form.querySelector('[type="submit"]');
        let data = {};
        try {
            const text = $('house-options').hidden ? '' : form.elements.data.value.trim();
            if (text) data = JSON.parse(text);
            if (data === null || typeof data !== 'object' || Array.isArray(data)) throw new SyntaxError('not an object');
        } catch (err) {
            GlassShell.fail(errorLine, new Error('Options must be JSON, such as {"brightness_pct": 40}.'));
            return;
        }
        if (form.elements.code.value) data.code = form.elements.code.value;
        send.disabled = true;
        act(current, form.elements.service.value, data).then(function (done) { if (done) GlassShell.closeModal('house-modal'); })
            .catch(function (err) { GlassShell.fail(errorLine, err); }).finally(function () { send.disabled = false; });
    });
    form.elements.service.addEventListener('change', help);
    $('house-find').addEventListener('input', draw);
    $('house-kind').addEventListener('change', draw);
    read();
    setInterval(function () { if (!document.hidden) read(); }, 15000);
    document.addEventListener('visibilitychange', function () { if (!document.hidden) read(); });
})();

if (typeof module !== 'undefined') module.exports = HouseView;
