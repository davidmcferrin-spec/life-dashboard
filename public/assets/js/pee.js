/**
 * pee.js — the pee log: one tap saves the present time, and the rest is added to that entry.
 */
'use strict';

const PeeView = (function () {
    const COLORS = { 1: 'Clear', 2: 'Pale yellow', 3: 'Yellow', 4: 'Dark yellow', 5: 'Brown', 6: 'Pink or red' };
    const AMOUNTS = { small: 'Small', medium: 'Medium', large: 'Large' };
    const TAGS = { urgent: 'Urgent', pain: 'Pain', blood: 'Blood' };

    /** "35 min", "4.5 h" */
    function hours(value) {
        if (value === null || value === undefined) return ['—', ''];
        if (value < 1) return [String(Math.round(value * 60)), 'min'];
        return [String(value), 'h'];
    }

    function dayName(day, options) {
        return new Date(day + 'T12:00:00Z').toLocaleDateString('en-US', Object.assign({ timeZone: 'UTC' }, options || { month: 'short', day: 'numeric' }));
    }

    function said(entry) {
        const tags = (entry.tags || []).map(function (tag) { return TAGS[tag]; });
        return [entry.color ? COLORS[entry.color] : '', entry.amount ? AMOUNTS[entry.amount] : ''].concat(tags).filter(Boolean).join(', ');
    }

    /** Two charts over the same days: trips above, water below. Each has its own scale and its own zero. */
    function layout(days, width) {
        const box = { left: 44, right: 10, top: 12, trips: 130, apart: 30, water: 64, bottom: 24 };
        const step = (width - box.left - box.right) / days.length;
        const bar = Math.max(3, Math.min(22, step - 2));
        const most = Math.max(4, Math.max.apply(null, days.map(function (day) { return day.count; })));
        const drank = Math.max(1000, Math.max.apply(null, days.map(function (day) { return day.water_ml || 0; })));
        const floor = box.top + box.trips;
        const base = floor + box.apart + box.water;
        const unit = box.trips / most;
        const every = Math.max(1, Math.ceil(56 / step));
        const ticks = [];
        for (let i = days.length - 1; i >= 0; i -= every) ticks.push({ x: box.left + (i + .5) * step, label: dayName(days[i].date) });
        return {
            width: width, height: base + box.bottom, left: box.left, right: width - box.right, top: box.top, floor: floor, base: base, waterTop: floor + box.apart,
            most: most, drank: drank, ticks: ticks, step: step,
            bars: days.map(function (day, i) {
                const low = (day.count - day.night) * unit;
                const high = day.night * unit;
                const apart = low > 0 && high > 0 ? 2 : 0;
                return {
                    day: day, x: box.left + (i + .5) * step - bar / 2, width: bar, at: box.left + i * step,
                    light: { y: floor - low, height: low }, dark: { y: floor - low - high, height: Math.max(0, high - apart) },
                    water: { y: base - (day.water_ml || 0) / drank * box.water, height: (day.water_ml || 0) / drank * box.water },
                };
            }),
        };
    }

    return { COLORS: COLORS, AMOUNTS: AMOUNTS, TAGS: TAGS, hours: hours, dayName: dayName, said: said, layout: layout };
})();

if (typeof module !== 'undefined') module.exports = PeeView;

if (typeof document !== 'undefined') (function () {
    const app = document.getElementById('pee-app');
    if (!app) return;
    const V = PeeView;
    const esc = window.LD.esc;
    const api = window.LD.api;
    const water = window.LD.water;
    const unit = water.unit();
    const $ = function (id) { return document.getElementById(id); };
    const errorLine = $('pee-error');
    const form = $('pee-details');
    const chart = $('pee-chart');
    const REFRESH_MS = 60000;
    let data = null;
    let current = null;
    let busy = false;
    let width = 0;

    function fail(err) { window.GlassShell.fail(errorLine, err); }

    function choices(list, name, on) {
        return Object.keys(list).map(function (key) {
            return '<button type="button" class="g-btn" data-' + name + '="' + key + '" aria-pressed="' + on(key) + '">' + esc(list[key]) + '</button>';
        }).join('');
    }

    function paintEditor(text) {
        form.hidden = current === null;
        $('pee-now').hidden = current !== null;
        $('pee-done').hidden = current === null;
        $('pee-log-title').textContent = current === null ? 'Log now' : 'Entry';
        if (current === null) return;
        $('pee-saved').textContent = (text ? text + ': ' : '') + V.dayName(current.date) + ' at ' + current.time;
        $('pee-colors').innerHTML = Object.keys(V.COLORS).map(function (color) {
            return '<button type="button" data-color="' + color + '" aria-pressed="' + (current.color === Number(color)) + '"><i class="pee-dot c' + color + '"></i><span>' + V.COLORS[color] + '</span></button>';
        }).join('');
        $('pee-amounts').innerHTML = choices(V.AMOUNTS, 'amount', function (key) { return current.amount === key; });
        $('pee-tags').innerHTML = choices(V.TAGS, 'tag', function (key) { return current.tags.indexOf(key) >= 0; });
        if (document.activeElement !== form.logged_at) form.logged_at.value = current.logged_at.slice(0, 16);
        if (document.activeElement !== form.notes) form.notes.value = current.notes || '';
    }

    function tile(name, value, small, note) {
        const node = app.querySelector('[data-tile="' + name + '"]');
        node.innerHTML = '<b>' + esc(value) + '</b>' + (small ? '<small>' + esc(small) + '</small>' : '');
        if (note !== undefined) node.nextElementSibling.textContent = note;
    }

    function paintSummary(sum) {
        const since = V.hours(sum.hours_since_last);
        tile('today', String(sum.today), sum.today === 1 ? 'time' : 'times', sum.last ? (sum.hours_since_last < 0.1 ? 'Last one just now' : 'Last one ' + since.join(' ') + ' ago') : 'None yet');
        tile('night', String(sum.last_night), sum.last_night === 1 ? 'time' : 'times', sum.average_per_night === null ? '' : 'Usually ' + sum.average_per_night);
        tile('average', sum.average_per_day === null ? '—' : String(sum.average_per_day), '', sum.days_logged ? 'Over ' + sum.days_logged + (sum.days_logged === 1 ? ' full day' : ' full days') : 'After the first full day');
        const gap = V.hours(sum.longest_gap_hours);
        tile('gap', gap[0], gap[1]);
        $('pee-flags').innerHTML = sum.flags.map(function (flag) { return '<p class="bowel-flag" role="note">' + esc(flag.text) + '</p>'; }).join('');
    }

    function drank(ml) { return water.amount(ml, unit) + ' ' + water.label(unit); }

    function paintChart() {
        const c = V.layout(data.days, Math.max(280, chart.clientWidth));
        const rect = function (name, bar, part) {
            return part.height > 0 ? '<rect class="' + name + '" x="' + bar.x.toFixed(1) + '" y="' + part.y.toFixed(1) + '" width="' + bar.width.toFixed(1) + '" height="' + part.height.toFixed(1) + '" rx="2"/>' : '';
        };
        const line = function (y, text) { return '<line x1="' + c.left + '" x2="' + c.right + '" y1="' + y + '" y2="' + y + '"/><text x="0" y="' + (y + 4) + '">' + esc(text) + '</text>'; };
        chart.innerHTML = '<svg width="' + c.width + '" height="' + c.height + '" role="group" aria-label="Trips and water by day">'
            + line(c.top, String(c.most)) + line(c.floor, '0') + line(c.waterTop, drank(c.drank)) + line(c.base, '0')
            + c.bars.map(function (bar) {
                const day = bar.day;
                const text = V.dayName(day.date) + ': ' + day.count + (day.count === 1 ? ' trip' : ' trips') + (day.night ? ', ' + day.night + ' at night' : '')
                    + (day.longest_gap_hours !== null ? '. Longest wait ' + V.hours(day.longest_gap_hours).join(' ') : '') + (day.water_ml !== null ? '. Water ' + drank(day.water_ml) : '');
                return '<g class="bar" tabindex="0" role="img" aria-label="' + esc(text) + '">'
                    + '<rect class="hit" x="' + bar.at.toFixed(1) + '" y="' + c.top + '" width="' + c.step.toFixed(1) + '" height="' + (c.base - c.top) + '"/>'
                    + rect('day', bar, bar.light) + rect('night', bar, bar.dark) + rect('water', bar, bar.water) + '</g>';
            }).join('')
            + c.ticks.map(function (tick) { return '<text x="' + tick.x.toFixed(1) + '" y="' + (c.base + 18) + '" text-anchor="middle">' + tick.label + '</text>'; }).join('')
            + '</svg><div class="bowel-tip" hidden></div>';
    }

    function paintList() {
        $('pee-list').innerHTML = data.entries.length ? data.entries.map(function (entry) {
            const tags = entry.tags.map(function (tag) { return '<span class="g-chip' + (tag === 'urgent' ? '' : ' warn') + '">' + V.TAGS[tag] + '</span>'; }).join('');
            const what = [entry.color_label, entry.amount ? V.AMOUNTS[entry.amount] : ''].filter(Boolean).join(', ');
            return '<button type="button" class="bowel-row" data-entry="' + entry.id + '"><i class="pee-dot c' + (entry.color || 0) + '"></i>'
                + '<span><b>' + esc(entry.time) + '</b> ' + esc(what) + (entry.notes ? '<small>' + esc(entry.notes) + '</small>' : '') + '</span>'
                + '<span class="g-tags">' + (entry.night ? '<span class="g-chip">Night</span>' : '') + tags + '</span><time>' + V.dayName(entry.date) + '</time></button>';
        }).join('') : '<p class="g-empty">Nothing logged in the last 30 days.</p>';
    }

    function load() {
        return Promise.all([api.get('/health/pee'), api.get('/health/pee/summary?days=7')]).then(function (parts) {
            data = parts[0];
            paintSummary(parts[1]);
            paintChart();
            paintList();
        }).catch(fail);
    }

    /** Every change saves at once, so there is no form to forget. */
    function save(work, text) {
        if (busy) return;
        busy = true;
        app.setAttribute('aria-busy', 'true');
        errorLine.classList.add('hidden');
        work().then(function (answer) {
            current = answer.entry || null;
            paintEditor(text);
            return load();
        }).catch(function (err) {
            fail(err);
            paintEditor('');
        }).then(function () {
            busy = false;
            app.removeAttribute('aria-busy');
        });
    }

    function change(fields) {
        const id = current.id;
        save(function () { return api.post('/health/pee/' + id + '/update', fields); }, 'Saved');
    }

    /** A second tap on the picked one clears it. */
    function pick(box, name, field, read) {
        $(box).addEventListener('click', function (event) {
            const button = event.target.closest('[data-' + name + ']');
            if (!button) return;
            const value = read(button.getAttribute('data-' + name));
            change({ [field]: current[field] === value ? null : value });
        });
    }

    $('pee-now').addEventListener('click', function () { save(function () { return api.post('/health/pee', {}); }, 'Saved'); });
    pick('pee-colors', 'color', 'color', Number);
    pick('pee-amounts', 'amount', 'amount', String);
    $('pee-tags').addEventListener('click', function (event) {
        const button = event.target.closest('[data-tag]');
        if (!button) return;
        const tag = button.getAttribute('data-tag');
        change({ tags: current.tags.indexOf(tag) >= 0 ? current.tags.filter(function (other) { return other !== tag; }) : current.tags.concat(tag) });
    });
    form.addEventListener('submit', function (event) { event.preventDefault(); });
    form.logged_at.addEventListener('change', function () { if (form.logged_at.value) change({ logged_at: form.logged_at.value }); });
    form.notes.addEventListener('change', function () { change({ notes: form.notes.value }); });
    $('pee-remove').addEventListener('click', function () {
        const id = current.id;
        save(function () { return api.post('/health/pee/' + id + '/delete', {}); }, '');
    });
    $('pee-done').addEventListener('click', function () { current = null; paintEditor(''); });
    $('pee-list').addEventListener('click', function (event) {
        const row = event.target.closest('[data-entry]');
        if (!row) return;
        const id = Number(row.getAttribute('data-entry'));
        current = data.entries.find(function (entry) { return entry.id === id; }) || null;
        paintEditor('');
        $('pee-log-title').scrollIntoView({ block: 'center', behavior: 'smooth' });
    });

    function tip(event) {
        const box = chart.querySelector('.bowel-tip');
        const bar = event.target.closest && event.target.closest('.bar');
        if (!box) return;
        box.hidden = !bar || event.type === 'mouseleave' || event.type === 'focusout';
        if (box.hidden) return;
        box.textContent = bar.getAttribute('aria-label');
        const hit = bar.firstElementChild;
        box.style.left = Math.min(Math.max(Number(hit.getAttribute('x')) + Number(hit.getAttribute('width')) / 2, 110), chart.clientWidth - 110) + 'px';
        box.style.top = '40px';
    }
    ['mouseover', 'mouseleave', 'focusin', 'focusout'].forEach(function (name) { chart.addEventListener(name, tip); });
    window.addEventListener('resize', function () {
        if (data && chart.clientWidth !== width) { width = chart.clientWidth; paintChart(); }
    });
    // A tap on the phone or a message to the assistant shows here too.
    setInterval(function () { if (!document.hidden && !busy) load(); }, REFRESH_MS);
    document.addEventListener('visibilitychange', function () { if (!document.hidden && !busy) load(); });

    paintEditor('');
    load();
})();
