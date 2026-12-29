/**
 * bowel.js — the bowel log: one tap saves a type at the present time, and the rest is added to that entry.
 */
'use strict';

const BowelView = (function () {
    const TYPES = {
        1: 'Hard lumps', 2: 'Lumpy', 3: 'Cracked', 4: 'Smooth and soft', 5: 'Soft pieces', 6: 'Mushy', 7: 'Watery',
    };
    const TAGS = { strained: 'Strained', urgent: 'Urgent', incomplete: 'Incomplete', smelly: 'Smelly', blood: 'Blood' };
    const SHAPES = {
        1: '<circle cx="6" cy="8" r="3"/><circle cx="16" cy="6" r="3"/><circle cx="26" cy="8" r="3"/><circle cx="11" cy="15" r="3"/><circle cx="21" cy="15" r="3"/>',
        2: '<path d="M5 10a4 4 0 0 1 6-3.4 4 4 0 0 1 5 0 4 4 0 0 1 5 0A4 4 0 1 1 21 14a4 4 0 0 1-5 0 4 4 0 0 1-5 0A4 4 0 0 1 5 10z"/>',
        3: '<rect x="3" y="5" width="26" height="10" rx="5"/><path class="cut" d="M10 5l1.5 4M16 15l-1.5-4M22 5l-1.5 4"/>',
        4: '<path d="M7 14.5C3 14.500 3 8 7 8c5 0 6-3 12-3 9 0 11 6 7 7-3 .8-5-1-9 0-4 1.200-6 2.500-10 2.500z"/>',
        5: '<rect x="3" y="4" width="10" height="6" rx="3"/><rect x="18" y="3" width="11" height="6" rx="3"/><rect x="9" y="12" width="12" height="6" rx="3"/>',
        6: '<path d="M5 14c-3-1-2-5 1-5 0-4 5-5 7-3 2-3 7-3 8 0 4-1 6 3 4 5 3 1 2 5-1 5-3 1-5-1-7 0-3 1-5 1-7 0-2 0-4 0-5-2z"/>',
        7: '<path class="line" d="M3 6c3-3 5-3 8 0s6 3 9 0 5-3 9 0M3 11c3-3 5-3 8 0s6 3 9 0 5-3 9 0M3 16c3-3 5-3 8 0s6 3 9 0 5-3 9 0"/>',
    };

    function icon(type) {
        return '<svg viewBox="0 0 32 20" aria-hidden="true">' + SHAPES[type] + '</svg>';
    }

    /** "14 h", "1 day", "2.4 days" */
    function since(days) {
        if (days === null || days === undefined) return ['None yet', ''];
        if (days * 24 < 1) return ['Under 1', 'h'];
        if (days < 1) return [String(Math.round(days * 24)), 'h'];
        const shown = Math.round(days * 10) / 10;
        return [String(shown), shown === 1 ? 'day' : 'days'];
    }

    function shift(day, delta) {
        const date = new Date(day + 'T12:00:00Z');
        date.setUTCDate(date.getUTCDate() + delta);
        return date.toISOString().slice(0, 10);
    }

    function dayName(day, options) {
        return new Date(day + 'T12:00:00Z').toLocaleDateString('en-US', Object.assign({ timeZone: 'UTC' }, options || { month: 'short', day: 'numeric' }));
    }

    function between(from, to) {
        return Math.round((Date.parse(to + 'T12:00:00Z') - Date.parse(from + 'T12:00:00Z')) / 86400000);
    }

    /** What to draw, in pixels. Entries that share a day and a type sit side by side. */
    function layout(data, width) {
        const box = { left: 58, right: 10, top: 24, bottom: 24, row: 26 };
        const days = between(data.from, data.to) + 1;
        const step = (width - box.left - box.right) / days;
        const x = function (day) { return box.left + (between(data.from, day) + .5) * step; };
        const y = function (type) { return box.top + (type - .5) * box.row; };
        const groups = {};
        data.entries.slice().reverse().forEach(function (entry) {
            const key = entry.date + '|' + entry.bristol_type;
            (groups[key] = groups[key] || []).push(entry);
        });
        const dots = [];
        Object.keys(groups).forEach(function (key) {
            const group = groups[key];
            const apart = Math.min(9, step / group.length);
            group.forEach(function (entry, i) {
                dots.push({ entry: entry, x: x(entry.date) + (i - (group.length - 1) / 2) * apart, y: y(entry.bristol_type), blood: entry.tags.indexOf('blood') >= 0 });
            });
        });
        const every = Math.max(1, Math.ceil(56 / step));
        const ticks = [];
        for (let i = days - 1; i >= 0; i -= every) ticks.push({ x: x(shift(data.from, i)), label: dayName(shift(data.from, i)) });
        return {
            width: width, height: box.top + 7 * box.row + box.bottom, left: box.left, right: width - box.right, top: box.top, bottom: box.top + 7 * box.row,
            usual: { y: y(3) - box.row / 2, height: 3 * box.row },
            rows: [1, 2, 3, 4, 5, 6, 7].map(function (type) { return { type: type, y: y(type) }; }),
            gaps: data.gaps.map(function (gap) {
                return { x: x(gap.from) - step / 2, width: (between(gap.from, gap.to) + 1) * step, days: gap.days };
            }),
            dots: dots, ticks: ticks,
        };
    }

    /** A local time for a datetime-local field, from the server's own local time. */
    function field(iso) { return iso.slice(0, 16); }

    return { TYPES: TYPES, TAGS: TAGS, icon: icon, since: since, layout: layout, field: field, dayName: dayName, shift: shift };
})();

if (typeof module !== 'undefined') module.exports = BowelView;

if (typeof document !== 'undefined') (function () {
    const app = document.getElementById('bowel-app');
    if (!app) return;
    const V = BowelView;
    const esc = window.LD.esc;
    const api = window.LD.api;
    const $ = function (id) { return document.getElementById(id); };
    const errorLine = $('bowel-error');
    const form = $('bowel-details');
    const REFRESH_MS = 60000;
    let data = null;
    let current = null;
    let busy = false;

    function fail(err) { window.GlassShell.fail(errorLine, err); }

    function typeButtons() {
        $('bowel-types').innerHTML = Object.keys(V.TYPES).map(function (type) {
            return '<button type="button" data-type="' + type + '" aria-pressed="' + (current !== null && current.bristol_type === Number(type)) + '">'
                + V.icon(type) + '<b>' + type + '</b><span>' + esc(V.TYPES[type]) + '</span></button>';
        }).join('');
    }

    function paintEditor(said) {
        typeButtons();
        form.hidden = current === null;
        $('bowel-done').hidden = current === null;
        $('bowel-log-title').textContent = current === null ? 'Log now' : 'Entry';
        if (current === null) return;
        $('bowel-saved').textContent = (said ? said + ': ' : '') + 'type ' + current.bristol_type + ', ' + V.dayName(current.date) + ' at ' + current.time;
        $('bowel-tags').innerHTML = Object.keys(V.TAGS).map(function (tag) {
            return '<button type="button" class="g-btn" data-tag="' + tag + '" aria-pressed="' + (current.tags.indexOf(tag) >= 0) + '">' + V.TAGS[tag] + '</button>';
        }).join('');
        if (document.activeElement !== form.logged_at) form.logged_at.value = V.field(current.logged_at);
        if (document.activeElement !== form.notes) form.notes.value = current.notes || '';
    }

    function tile(name, value, unit) {
        app.querySelector('[data-tile="' + name + '"]').innerHTML = '<b>' + esc(value) + '</b>' + (unit ? '<small>' + esc(unit) + '</small>' : '');
    }

    function paintSummary(sum) {
        const since = V.since(sum.days_since_last);
        tile('since', since[0], since[1]);
        app.querySelector('[data-tile="since"]').nextElementSibling.textContent = sum.last ? V.dayName(sum.last.date, { weekday: 'short', month: 'short', day: 'numeric' }) + ' at ' + sum.last.time : '';
        tile('count', String(sum.count), sum.count === 1 ? 'time' : 'times');
        tile('average', sum.average_type === null ? '—' : String(sum.average_type), '');
        $('bowel-flags').innerHTML = sum.flags.map(function (flag) {
            return '<p class="bowel-flag" role="note">' + esc(flag.text) + '</p>';
        }).join('');
    }

    function said(entry) {
        const tags = entry.tags.map(function (tag) { return V.TAGS[tag]; }).join(', ');
        return V.dayName(entry.date) + ', ' + entry.time + '. Type ' + entry.bristol_type + ', ' + V.TYPES[entry.bristol_type].toLowerCase() + (tags ? '. ' + tags : '') + '.';
    }

    function paintChart() {
        const box = $('bowel-chart');
        const c = V.layout(data, Math.max(280, box.clientWidth));
        const names = { 1: '1 Hard', 4: '4 Smooth', 7: '7 Watery' };
        box.innerHTML = '<svg width="' + c.width + '" height="' + c.height + '" role="group" aria-label="Bristol type by day">'
            + '<rect class="usual" x="' + c.left + '" y="' + c.usual.y + '" width="' + (c.right - c.left) + '" height="' + c.usual.height + '"/>'
            + c.gaps.map(function (gap) {
                return '<g class="gap"><rect x="' + gap.x.toFixed(1) + '" y="' + c.top + '" width="' + gap.width.toFixed(1) + '" height="' + (c.bottom - c.top) + '" rx="4"/>'
                    + '<text x="' + (gap.x + gap.width / 2).toFixed(1) + '" y="' + (c.top - 8) + '" text-anchor="middle">' + gap.days + ' days</text></g>';
            }).join('')
            + c.rows.map(function (row) {
                return '<line x1="' + c.left + '" x2="' + c.right + '" y1="' + row.y + '" y2="' + row.y + '"/><text x="0" y="' + (row.y + 4) + '">' + (names[row.type] || row.type) + '</text>';
            }).join('')
            + c.ticks.map(function (tick) { return '<text x="' + tick.x.toFixed(1) + '" y="' + (c.bottom + 18) + '" text-anchor="middle">' + tick.label + '</text>'; }).join('')
            + c.dots.map(function (dot) {
                return '<g class="dot' + (dot.blood ? ' blood' : '') + '" data-entry="' + dot.entry.id + '" tabindex="0" role="button" aria-label="' + esc(said(dot.entry)) + '">'
                    + '<circle class="hit" cx="' + dot.x.toFixed(1) + '" cy="' + dot.y + '" r="13"/><circle cx="' + dot.x.toFixed(1) + '" cy="' + dot.y + '" r="5"/></g>';
            }).join('') + '</svg><div class="bowel-tip" hidden></div>'
            + (data.entries.length ? '' : '<p class="g-empty">Nothing logged in the last 30 days.</p>');
    }

    function paintList() {
        $('bowel-list').innerHTML = data.entries.length ? data.entries.map(function (entry) {
            const tags = entry.tags.map(function (tag) { return '<span class="g-chip' + (tag === 'blood' ? ' warn' : '') + '">' + V.TAGS[tag] + '</span>'; }).join('');
            return '<button type="button" class="bowel-row" data-entry="' + entry.id + '">' + V.icon(entry.bristol_type)
                + '<span><b>Type ' + entry.bristol_type + '</b> ' + esc(entry.type_label) + (entry.notes ? '<small>' + esc(entry.notes) + '</small>' : '') + '</span>'
                + '<span class="g-tags">' + tags + '</span><time>' + V.dayName(entry.date) + ', ' + esc(entry.time) + '</time></button>';
        }).join('') : '<p class="g-empty">Nothing logged in the last 30 days.</p>';
    }

    function load() {
        return Promise.all([api.get('/health/bowel'), api.get('/health/bowel/summary?days=7')]).then(function (parts) {
            data = parts[0];
            paintSummary(parts[1]);
            paintChart();
            paintList();
        }).catch(fail);
    }

    /** Every change saves at once, so there is no form to forget. */
    function save(work, text) {
        if (busy) return Promise.resolve();
        busy = true;
        app.setAttribute('aria-busy', 'true');
        errorLine.classList.add('hidden');
        return work().then(function (answer) {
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
        return save(function () { return api.post('/health/bowel/' + id + '/update', fields); }, 'Saved');
    }

    $('bowel-types').addEventListener('click', function (event) {
        const button = event.target.closest('[data-type]');
        if (!button) return;
        const type = Number(button.getAttribute('data-type'));
        if (current === null) save(function () { return api.post('/health/bowel', { bristol_type: type }); }, 'Saved');
        else change({ bristol_type: type });
    });
    $('bowel-tags').addEventListener('click', function (event) {
        const button = event.target.closest('[data-tag]');
        if (!button) return;
        const tag = button.getAttribute('data-tag');
        const on = current.tags.indexOf(tag) >= 0;
        change({ tags: on ? current.tags.filter(function (other) { return other !== tag; }) : current.tags.concat(tag) });
    });
    form.addEventListener('submit', function (event) { event.preventDefault(); });
    form.logged_at.addEventListener('change', function () { if (form.logged_at.value) change({ logged_at: form.logged_at.value }); });
    form.notes.addEventListener('change', function () { change({ notes: form.notes.value }); });
    $('bowel-remove').addEventListener('click', function () {
        const id = current.id;
        save(function () { return api.post('/health/bowel/' + id + '/delete', {}); }, '');
    });
    $('bowel-done').addEventListener('click', function () { current = null; paintEditor(''); });

    function open(node) {
        const id = Number(node.getAttribute('data-entry'));
        current = data.entries.find(function (entry) { return entry.id === id; }) || null;
        paintEditor('');
        $('bowel-log-title').scrollIntoView({ block: 'center', behavior: 'smooth' });
    }
    $('bowel-list').addEventListener('click', function (event) {
        const row = event.target.closest('[data-entry]');
        if (row) open(row);
    });
    const chart = $('bowel-chart');
    chart.addEventListener('click', function (event) {
        const dot = event.target.closest('[data-entry]');
        if (dot) open(dot);
    });
    chart.addEventListener('keydown', function (event) {
        const dot = event.target.closest('[data-entry]');
        if (dot && (event.key === 'Enter' || event.key === ' ')) { event.preventDefault(); open(dot); }
    });
    function tip(event) {
        const box = chart.querySelector('.bowel-tip');
        const dot = event.target.closest && event.target.closest('[data-entry]');
        if (!box) return;
        box.hidden = !dot;
        if (!dot) return;
        box.textContent = dot.getAttribute('aria-label');
        const at = dot.lastElementChild;
        box.style.left = Math.min(Math.max(Number(at.getAttribute('cx')), 90), chart.clientWidth - 90) + 'px';
        box.style.top = Number(at.getAttribute('cy')) - 12 + 'px';
    }
    ['mouseover', 'mouseleave', 'focusin', 'focusout'].forEach(function (name) { chart.addEventListener(name, tip); });

    let width = 0;
    window.addEventListener('resize', function () {
        if (data && chart.clientWidth !== width) { width = chart.clientWidth; paintChart(); }
    });
    // A tap on the phone or a message to the assistant shows here too.
    setInterval(function () { if (!document.hidden && !busy) load(); }, REFRESH_MS);
    document.addEventListener('visibilitychange', function () { if (!document.hidden && !busy) load(); });

    paintEditor('');
    load();
})();
