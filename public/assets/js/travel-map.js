/**
 * travel-map.js — the Travel map: flights, hotels, and where the phone has been, on a map served from here.
 */
'use strict';

const TravelMapView = (function () {
    const RAD = Math.PI / 180;

    /** Tenths of a degree in Web Mercator, which is what world.json uses. */
    function project(latitude, longitude) {
        const lat = Math.max(-84, Math.min(84, latitude));
        return [longitude * 10, -Math.log(Math.tan(Math.PI / 4 + lat * RAD / 2)) / RAD * 10];
    }

    /** The great circle between two points as SVG path data. One that crosses the date line is cut in two. */
    function arc(a, b) {
        const p = [a, b].map((one) => [Math.cos(one.latitude * RAD) * Math.cos(one.longitude * RAD), Math.cos(one.latitude * RAD) * Math.sin(one.longitude * RAD), Math.sin(one.latitude * RAD)]);
        const angle = Math.acos(Math.max(-1, Math.min(1, p[0][0] * p[1][0] + p[0][1] * p[1][1] + p[0][2] * p[1][2])));
        if (angle < 1e-6) return '';
        const steps = Math.max(8, Math.ceil(angle / RAD / 3));
        let path = '';
        let last = null;
        for (let i = 0; i <= steps; i++) {
            const f = Math.sin((1 - i / steps) * angle) / Math.sin(angle);
            const g = Math.sin(i / steps * angle) / Math.sin(angle);
            const v = [0, 1, 2].map((k) => f * p[0][k] + g * p[1][k]);
            const at = project(Math.atan2(v[2], Math.hypot(v[0], v[1])) / RAD, Math.atan2(v[1], v[0]) / RAD);
            path += (last === null || Math.abs(at[0] - last[0]) > 1800 ? 'M' : 'L') + at[0].toFixed(1) + ' ' + at[1].toFixed(1);
            last = at;
        }
        return path;
    }

    /** The box around every point, no smaller than about 600 km, or the United States when there is nothing. */
    function bounds(points, ratio) {
        if (!points.length) return fit([-1250, -560, 600, 300], ratio);
        const xs = points.map((p) => p[0]);
        const ys = points.map((p) => p[1]);
        const left = Math.min.apply(null, xs);
        const top = Math.min.apply(null, ys);
        const w = Math.max(60, Math.max.apply(null, xs) - left);
        const h = Math.max(40, Math.max.apply(null, ys) - top);
        const midX = (left + Math.max.apply(null, xs)) / 2;
        const midY = (top + Math.max.apply(null, ys)) / 2;
        return fit([midX - w * 0.6, midY - h * 0.65, w * 1.2, h * 1.3], ratio);
    }

    /** Widen or heighten a box to the shape of the window, and keep it on the world. */
    function fit(box, ratio) {
        let [x, y, w, h] = box;
        if (w / h < ratio) { x -= (h * ratio - w) / 2; w = h * ratio; } else { y -= (w / ratio - h) / 2; h = w / ratio; }
        return clamp([x, y, w, h]);
    }

    function clamp(box) {
        let [x, y, w, h] = box;
        const ratio = w / h;
        w = Math.max(6, Math.min(3600, w));
        if (w / ratio > 2500) w = 2500 * ratio;
        h = w / ratio;
        return [Math.max(-1800, Math.min(1800 - w, x)), Math.max(-1700, Math.min(800 - h, y)), w, h];
    }

    /** Zoom by a factor and keep the point under the pointer where it is. */
    function zoom(box, factor, at) {
        const next = clamp([box[0], box[1], box[2] * factor, box[3] * factor]);
        const real = next[2] / box[2];
        return clamp([at[0] - (at[0] - box[0]) * real, at[1] - (at[1] - box[1]) * real, next[2], next[3]]);
    }

    /** One line for each pair of airports, whichever way it was flown. */
    function routes(flights) {
        const out = {};
        flights.forEach(function (one) {
            const key = [one.origin, one.dest].sort().join('-');
            (out[key] = out[key] || { ends: key.split('-'), times: 0 }).times++;
        });
        return Object.values(out);
    }

    function day(text) {
        return new Date(text + 'T12:00:00Z').toLocaleDateString('en-US', { timeZone: 'UTC', month: 'short', day: 'numeric', year: 'numeric' });
    }

    function plural(n, one, many) {
        return n.toLocaleString('en-US') + ' ' + (n === 1 ? one : many || one + 's');
    }

    function count(data) {
        const t = data.totals;
        const parts = [];
        if (t.flights) parts.push(plural(t.flights, 'flight'), plural(t.miles, 'mile'), plural(t.airports, 'airport'), plural(t.countries, 'country', 'countries'));
        if (t.nights) parts.push(plural(t.nights, 'hotel night'));
        return parts.join(', ') || (data.visited.length ? 'From your phone only so far.' : 'Nothing on the map yet.');
    }

    /** "HSV · Huntsville" picks an airport; the form sends its code. */
    function code(text) {
        const m = /^\s*([A-Za-z0-9]{3,4})\s*(?:·|$)/.exec(text);
        return m ? m[1].toUpperCase() : text.trim();
    }

    return { project, arc, bounds, fit, zoom, routes, day, plural, count, code };
})();

(function () {
    if (typeof document === 'undefined' || !document.getElementById('travel-map-app')) return;
    const V = TravelMapView;
    const NS = 'http://www.w3.org/2000/svg';
    const $ = (id) => document.getElementById(id);
    const api = window.LD.api;
    const errorLine = $('map-error');
    const svg = $('map');
    const tip = $('map-tip');
    const year = $('map-year');
    const flown = $('flown-form');
    const stay = $('stay-form');
    const base = document.createElementNS(NS, 'g');
    const marks = document.createElementNS(NS, 'g');
    let data = null;
    let box = V.bounds([], 2);
    let home = box;
    let touched = false;
    let editing = null;
    let turn = 0;

    function el(tag, className, text) {
        const node = document.createElement(tag);
        if (className) node.className = className;
        if (text !== undefined) node.textContent = text;
        return node;
    }

    function shape(tag, className, attributes) {
        const node = document.createElementNS(NS, tag);
        node.setAttribute('class', className);
        Object.keys(attributes).forEach((key) => node.setAttribute(key, attributes[key]));
        return node;
    }

    function ratio() {
        const size = svg.getBoundingClientRect();
        return size.height > 0 ? size.width / size.height : 2;
    }

    /** Markers keep their size on the screen, so each is scaled against the zoom. */
    function look() {
        svg.setAttribute('viewBox', box.map((n) => n.toFixed(2)).join(' '));
        const unit = box[2] / Math.max(1, svg.getBoundingClientRect().width);
        marks.querySelectorAll('[data-x]').forEach(function (node) {
            node.setAttribute('transform', 'translate(' + node.dataset.x + ' ' + node.dataset.y + ') scale(' + unit.toFixed(4) + ')');
        });
        svg.classList.toggle('near', box[2] < 1500);
        svg.classList.toggle('zoomed', box[2] < home[2] * 0.98);
    }

    function say(text) {
        tip.textContent = text;
        tip.hidden = !text;
    }

    function mark(className, at, text, child) {
        const [x, y] = V.project(at.latitude, at.longitude);
        const node = shape('g', 'map-mark ' + className, { 'data-x': x.toFixed(2), 'data-y': y.toFixed(2), tabindex: '0', role: 'img', 'aria-label': text });
        node.append(shape('circle', 'hit', { r: 14 }), child);
        ['pointerenter', 'focus', 'click'].forEach((name) => node.addEventListener(name, () => say(text)));
        node.addEventListener('pointerleave', (event) => { if (event.pointerType === 'mouse') say(''); });
        node.addEventListener('blur', () => say(''));
        return node;
    }

    function drawMap() {
        const on = {};
        document.querySelectorAll('[data-layer]').forEach((input) => { on[input.dataset.layer] = input.checked; });
        const airports = {};
        data.airports.forEach((one) => { airports[one.iata] = one; });
        const nodes = [];
        const points = [];
        if (on.phone) {
            data.visited.forEach(function (one) {
                points.push(V.project(one.latitude, one.longitude));
                nodes.push(mark('phone', one, (one.near ? 'Near ' + one.near : 'Phone') + ': ' + V.plural(one.days, 'day') + ', last on ' + V.day(one.last), shape('circle', 'dot', { r: Math.min(9, 3 + Math.sqrt(one.days)) })));
            });
        }
        if (on.flights) {
            V.routes(data.flights).forEach(function (route) {
                const [a, b] = route.ends.map((end) => airports[end]);
                if (a && b) nodes.push(shape('path', 'map-route', { d: V.arc(a, b), style: 'stroke-width:' + Math.min(4, 1.2 + Math.log2(route.times) * 0.7).toFixed(1) }));
            });
            data.airports.forEach(function (one) {
                points.push(V.project(one.latitude, one.longitude));
                const node = mark('flight', one, one.iata + ', ' + (one.city || one.name) + ': ' + V.plural(one.visits, 'time'), shape('circle', 'dot', { r: 4 }));
                const label = shape('text', 'map-label', { x: 7, y: 4 });
                label.textContent = one.iata;
                node.append(label);
                nodes.push(node);
            });
        }
        if (on.stays) {
            data.stays.filter((one) => one.latitude !== null).forEach(function (one) {
                points.push(V.project(one.latitude, one.longitude));
                nodes.push(mark('stay', one, one.name + (one.city ? ', ' + one.city : '') + ': ' + V.day(one.check_in) + ', ' + V.plural(one.nights, 'night'), shape('rect', 'dot', { x: -4.5, y: -4.5, width: 9, height: 9, rx: 1, transform: 'rotate(45)' })));
            });
        }
        marks.replaceChildren.apply(marks, nodes);
        home = V.bounds(points, ratio());
        if (!touched) box = home;
        look();
    }

    function row(title, detail, buttons) {
        const node = el('div', 'g-row');
        const about = el('div');
        about.append(el('b', '', title), el('small', '', detail));
        const end = el('div', 'end alert-end');
        buttons.forEach(function ([text, label, run]) {
            const button = el('button', 'btn', text);
            button.type = 'button';
            button.setAttribute('aria-label', label);
            button.addEventListener('click', run);
            end.append(button);
        });
        node.append(about, end);
        return node;
    }

    function drawLists() {
        $('map-count').textContent = V.count(data);
        const picked = year.value;
        year.replaceChildren(new Option('All years', ''));
        data.years.forEach((one) => year.append(new Option(one, one)));
        year.value = data.years.includes(Number(picked)) ? picked : '';
        const flights = $('map-flights');
        const stays = $('map-stays');
        flights.replaceChildren.apply(flights, data.flights.length ? data.flights.map((one) => row(
            one.origin + ' to ' + one.dest,
            [V.day(one.flown_on), one.ident, one.miles !== null && V.plural(one.miles, 'mile')].filter(Boolean).join(' · '),
            [['Delete', 'Delete the flight ' + one.origin + ' to ' + one.dest + ' on ' + V.day(one.flown_on), () => removeFlight(one)]]
        )) : [el('p', 'g-empty', 'No flights yet.')]);
        stays.replaceChildren.apply(stays, data.stays.length ? data.stays.map((one) => row(
            one.name,
            [one.city, V.day(one.check_in), V.plural(one.nights, 'night'), one.latitude === null && 'not on the map: add an airport or a spot'].filter(Boolean).join(' · '),
            [['Edit', 'Edit ' + one.name, () => openStay(one)]]
        )) : [el('p', 'g-empty', 'No hotels yet.')]);
    }

    function read() {
        const mine = ++turn;
        return api.get('/location/map' + (year.value ? '?year=' + year.value : '')).then(function (next) {
            if (mine !== turn) return;
            errorLine.classList.add('hidden');
            data = next;
            drawLists();
            drawMap();
        }).catch(function (err) { if (mine === turn) GlassShell.fail(errorLine, err); });
    }

    function openStay(one) {
        editing = one;
        stay.reset();
        $('stay-modal-title').textContent = one ? 'Edit hotel' : 'Add hotel';
        $('stay-delete').hidden = !one;
        if (one) {
            ['name', 'city', 'airport', 'check_in', 'check_out', 'notes', 'chain', 'confirmation', 'address', 'paid_amount', 'points_used', 'trip_id'].forEach((key) => { stay.elements[key].value = one[key] == null ? '' : one[key]; });
            stay.elements.where.value = one.placed_by === 'typed' ? one.latitude + ', ' + one.longitude : '';
        }
        GlassShell.openModal('stay-modal');
    }

    async function removeFlight(one) {
        if (!await window.AppModal.confirm({ title: 'Delete this flight?', message: one.origin + ' to ' + one.dest + ' on ' + V.day(one.flown_on) + ' leaves the map.', confirmLabel: 'Delete', danger: true })) return;
        api.post('/location/flown/' + one.id + '/delete', { confirm: true }).then(read).catch((err) => GlassShell.fail(errorLine, err));
    }

    function send(form, modal, path, body) {
        const button = form.querySelector('[type="submit"]');
        button.disabled = true;
        return api.post(path, body).then(function () {
            GlassShell.closeModal(modal);
            touched = false;
            return read();
        }).catch((err) => GlassShell.fail(errorLine, err)).finally(function () { button.disabled = false; });
    }

    flown.addEventListener('submit', function (event) {
        event.preventDefault();
        const f = flown.elements;
        send(flown, 'flight-modal', '/location/flown', { origin: V.code(f.origin.value), dest: V.code(f.dest.value), flown_on: f.flown_on.value, ident: f.ident.value });
    });
    stay.addEventListener('submit', function (event) {
        event.preventDefault();
        const body = {};
        ['name', 'city', 'check_in', 'check_out', 'where', 'notes', 'chain', 'confirmation', 'address', 'paid_amount', 'points_used', 'trip_id'].forEach((key) => { body[key] = stay.elements[key].value; });
        body.airport = V.code(stay.elements.airport.value);
        send(stay, 'stay-modal', '/location/stays' + (editing ? '/' + editing.id : ''), body);
    });
    $('stay-delete').addEventListener('click', async function () {
        const one = editing;
        if (!one || !await window.AppModal.confirm({ title: 'Delete ' + one.name + '?', message: 'This stay leaves the map.', confirmLabel: 'Delete', danger: true })) return;
        send(stay, 'stay-modal', '/location/stays/' + one.id + '/delete', { confirm: true });
    });
    $('map-add-stay').addEventListener('click', () => openStay(null));
    $('map-add-flight').addEventListener('click', function () { flown.reset(); GlassShell.openModal('flight-modal'); });
    year.addEventListener('change', function () { touched = false; read(); });
    document.querySelectorAll('[data-layer]').forEach((input) => input.addEventListener('change', () => { if (data) drawMap(); }));

    let looking = 0;
    document.querySelectorAll('[list="airport-list"]').forEach((input) => input.addEventListener('input', function () {
        const text = input.value.trim();
        const mine = ++looking;
        if (text.length < 2 || text.includes('·')) return;
        setTimeout(function () {
            if (mine !== looking) return;
            api.get('/location/airports?q=' + encodeURIComponent(text)).then(function (found) {
                if (mine !== looking) return;
                const list = $('airport-list');
                list.replaceChildren.apply(list, found.airports.map((one) => new Option('', one.iata + ' · ' + (one.city || one.name) + ' (' + one.name + ')')));
            }).catch(() => {});
        }, 200);
    }));

    function spot(event) {
        const size = svg.getBoundingClientRect();
        return [box[0] + (event.clientX - size.left) / size.width * box[2], box[1] + (event.clientY - size.top) / size.height * box[3]];
    }
    function move(next) { box = next; touched = true; look(); }
    document.querySelectorAll('[data-zoom]').forEach((button) => button.addEventListener('click', function () {
        if (button.dataset.zoom === 'fit') { box = home; touched = false; look(); return; }
        move(V.zoom(box, button.dataset.zoom === 'in' ? 0.6 : 1 / 0.6, [box[0] + box[2] / 2, box[1] + box[3] / 2]));
    }));
    svg.addEventListener('dblclick', (event) => move(V.zoom(box, 0.5, spot(event))));
    // A plain wheel scrolls the page. Ctrl, or a pinch on a trackpad, zooms.
    svg.addEventListener('wheel', function (event) {
        if (!event.ctrlKey && !event.metaKey) return;
        event.preventDefault();
        move(V.zoom(box, Math.exp(Math.max(-60, Math.min(60, event.deltaY)) * 0.01), spot(event)));
    }, { passive: false });
    const fingers = new Map();
    svg.addEventListener('pointerdown', (event) => { if (event.button === 0) fingers.set(event.pointerId, event); });
    window.addEventListener('pointermove', function (event) {
        const before = fingers.get(event.pointerId);
        if (!before) return;
        const size = svg.getBoundingClientRect();
        const others = Array.from(fingers.values()).filter((one) => one.pointerId !== event.pointerId);
        fingers.set(event.pointerId, event);
        if (others.length === 1) {
            const far = (one) => Math.max(20, Math.hypot(one.clientX - others[0].clientX, one.clientY - others[0].clientY));
            move(V.zoom(box, far(before) / far(event), spot({ clientX: (event.clientX + others[0].clientX) / 2, clientY: (event.clientY + others[0].clientY) / 2 })));
            return;
        }
        if (others.length === 0) move(V.fit([box[0] - (event.clientX - before.clientX) / size.width * box[2], box[1] - (event.clientY - before.clientY) / size.height * box[3], box[2], box[3]], box[2] / box[3]));
    });
    ['pointerup', 'pointercancel'].forEach((name) => window.addEventListener(name, (event) => fingers.delete(event.pointerId)));
    new ResizeObserver(function () {
        if (data) { home = V.fit(home, ratio()); box = touched ? V.fit(box, ratio()) : home; }
        look();
    }).observe(svg);

    svg.append(base, marks);
    look();
    fetch('/assets/geo/world.json?v=2').then((answer) => answer.ok ? answer.json() : Promise.reject(new Error('The map did not load.'))).then(function (world) {
        base.append(shape('path', 'map-land', { d: world.land }), shape('path', 'map-border', { d: world.borders }), shape('path', 'map-state', { d: world.states }));
    }).catch((err) => GlassShell.fail(errorLine, err));
    read();
})();

if (typeof module !== 'undefined') module.exports = TravelMapView;
