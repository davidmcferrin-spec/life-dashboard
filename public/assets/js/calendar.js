/**
 * calendar.js — the Calendar page: what is on each day across every saved calendar, and the calendars.
 */
'use strict';

const CalendarView = (function () {
    const SPAN = 30;

    /** A date string moved by whole days. Noon UTC, so no clock change can slip it. */
    function shift(day, by) {
        const at = new Date(day + 'T12:00:00Z');
        at.setUTCDate(at.getUTCDate() + by);
        return at.toISOString().slice(0, 10);
    }

    function dayName(day, today) {
        if (day === today) return 'Today';
        if (day === shift(today, 1)) return 'Tomorrow';
        const at = new Date(day + 'T12:00:00Z');
        const far = day.slice(0, 4) !== today.slice(0, 4);
        return at.toLocaleDateString('en-US', { timeZone: 'UTC', weekday: 'long', month: 'short', day: 'numeric', year: far ? 'numeric' : undefined });
    }

    /** "9:05 AM" from the time as the server wrote it, which is already this person's. */
    function clock(stamp) {
        const hour = Number(stamp.slice(11, 13));
        return (hour % 12 || 12) + ':' + stamp.slice(14, 16) + (hour < 12 ? ' AM' : ' PM');
    }

    /** The time of an event on one of its days. */
    function time(event, day) {
        if (event.all_day) return 'All day';
        if (event.first_day === event.last_day) return clock(event.starts_at) + (event.ends_at === event.starts_at ? '' : ' to ' + clock(event.ends_at));
        if (day === event.first_day) return 'From ' + clock(event.starts_at);
        return day === event.last_day ? 'Until ' + clock(event.ends_at) : 'All day';
    }

    /** Each day that has something, in order. An event over several days is on each of them. */
    function days(events, from, to) {
        const found = new Map();
        events.forEach(function (event) {
            const last = event.last_day < to ? event.last_day : to;
            for (let day = event.first_day > from ? event.first_day : from; day <= last; day = shift(day, 1)) {
                if (!found.has(day)) found.set(day, []);
                found.get(day).push(event);
            }
        });
        const rank = (event, day) => time(event, day) === 'All day' || day > event.first_day ? '' : event.starts_at;
        return Array.from(found).sort((a, b) => (a[0] < b[0] ? -1 : 1)).map(([day, list]) => [day, list.sort(function (a, b) {
            const x = rank(a, day);
            const y = rank(b, day);
            return x === y ? 0 : x < y ? -1 : 1;
        })]);
    }

    return { SPAN, shift, dayName, clock, time, days };
})();

(function () {
    if (typeof document === 'undefined' || !document.getElementById('calendar-app')) return;
    const POLL_MS = 300000;
    const NAMES = { blue: 'Blue', green: 'Green', amber: 'Amber', red: 'Red', purple: 'Purple', gray: 'Gray' };
    const $ = (id) => document.getElementById(id);
    const api = window.LD.api;
    const errorLine = $('cal-error');
    const form = $('cal-form');
    const field = form.elements;
    let sources = [];
    let from = null;
    let today = null;
    let editing = null;
    let turn = 0;

    function el(tag, className, text) {
        const node = document.createElement(tag);
        if (className) node.className = className;
        if (text !== undefined) node.textContent = text;
        return node;
    }

    function dot(color) { return el('i', 'cal-dot ' + color); }

    function drawDays(data) {
        const list = CalendarView.days(data.events, data.from, data.to);
        const short = (day) => new Date(day + 'T12:00:00Z').toLocaleDateString('en-US', { timeZone: 'UTC', month: 'short', day: 'numeric' });
        $('cal-range').textContent = short(data.from) + ' to ' + short(data.to) + (sources.length ? ', ' + data.events.length + (data.events.length === 1 ? ' event' : ' events') : '');
        if (list.length === 0) {
            $('cal-days').replaceChildren(el('p', 'g-empty', sources.length ? 'Nothing on these days.' : 'Add a calendar to see it here, in Coming up on Home, and in the morning brief. You can add as many as you like.'));
            return;
        }
        $('cal-days').replaceChildren.apply($('cal-days'), list.map(function ([day, events]) {
            const block = el('section', 'cal-day' + (day === today ? ' today' : ''));
            block.append(el('h2', '', CalendarView.dayName(day, today)));
            const rows = el('ul');
            events.forEach(function (event) {
                const row = el('li');
                const about = el('div');
                about.append(el('b', '', event.title));
                if (event.location) about.append(el('small', '', event.location));
                const mark = dot(event.color);
                mark.title = event.calendar;
                mark.setAttribute('role', 'img');
                mark.setAttribute('aria-label', event.calendar);
                row.append(el('time', '', CalendarView.time(event, day)), mark, about);
                rows.append(row);
            });
            block.append(rows);
            return block;
        }));
    }

    function drawSources() {
        $('cal-legend').replaceChildren.apply($('cal-legend'), sources.filter((one) => one.enabled).map(function (one) {
            const chip = el('span');
            chip.append(dot(one.color), one.name);
            return chip;
        }));
        $('cal-sources').replaceChildren.apply($('cal-sources'), sources.map(function (one) {
            const row = el('div', 'g-row');
            const about = el('div');
            const said = !one.enabled ? 'Off' : one.error || (one.events + (one.events === 1 ? ' event' : ' events') + (one.show_home ? '' : ', not on Home'));
            const name = el('b');
            name.append(dot(one.color), one.name);
            about.append(name, el('small', '', one.host + ' · ' + said));
            const edit = el('button', 'btn', 'Edit');
            edit.type = 'button';
            edit.setAttribute('aria-label', 'Edit ' + one.name);
            edit.addEventListener('click', function () { fill(one); });
            const end = el('div', 'end alert-end');
            if (one.enabled && one.error) end.append(el('span', 'g-chip bad', 'Not read'));
            end.append(edit);
            row.append(about, end);
            return row;
        }));
    }

    function read() {
        const mine = ++turn;
        return Promise.all([api.get('/calendar/sources'), api.get('/calendar/events' + (from ? '?from=' + from : ''))]).then(function ([saved, data]) {
            if (mine !== turn) return;
            sources = saved.calendars;
            if (from === null) today = data.from;
            errorLine.classList.add('hidden');
            drawSources();
            drawDays(data);
            if (data.problems.length) GlassShell.fail(errorLine, new Error(data.problems.join(' ')));
        }).catch(function (err) { if (mine === turn) GlassShell.fail(errorLine, err); });
    }

    function fill(one) {
        editing = one;
        form.reset();
        form.querySelector('.g-form-error').hidden = true;
        field.color.replaceChildren.apply(field.color, Object.keys(NAMES).map((key) => new Option(NAMES[key], key)));
        const used = sources.map((source) => source.color);
        field.color.value = one ? one.color : Object.keys(NAMES).find((key) => !used.includes(key)) || 'blue';
        field.name.value = one ? one.name : '';
        field.show_home.checked = one ? one.show_home : true;
        field.enabled.checked = one ? one.enabled : true;
        field.url.placeholder = one ? 'Leave blank to keep the saved address' : 'https://… or webcal://…';
        $('cal-form-title').textContent = one ? 'Edit ' + one.name : 'Add a calendar';
        $('cal-delete').hidden = !one;
        $('cal-cancel').textContent = one ? 'Add another instead' : 'Close';
    }

    function move(by) {
        from = CalendarView.shift(from || today, by);
        if (from === today) from = null;
        read();
    }

    form.addEventListener('submit', function (event) {
        event.preventDefault();
        const button = form.querySelector('[type="submit"]');
        const body = { name: field.name.value.trim(), color: field.color.value, show_home: field.show_home.checked, enabled: field.enabled.checked };
        if (field.url.value.trim()) body.url = field.url.value.trim();
        button.disabled = true;
        button.textContent = 'Reading it…';
        api.post(editing ? '/calendar/sources/' + editing.id : '/calendar/sources', body).then(function (answer) {
            return read().then(function () {
                // Saved, but it did not load: stay on it, so the address can be fixed.
                fill(answer.calendar.error ? answer.calendar : null);
                if (answer.calendar.error) GlassShell.fail(errorLine, new Error(answer.calendar.error));
            });
        }).catch(function (err) { GlassShell.fail(errorLine, err); }).finally(function () { button.disabled = false; button.textContent = 'Save'; });
    });
    $('cal-delete').addEventListener('click', async function () {
        const one = editing;
        if (!one || !await window.AppModal.confirm({ title: 'Remove ' + one.name + '?', message: 'It leaves this dashboard. The calendar itself is not changed.', confirmLabel: 'Remove', danger: true })) return;
        api.post('/calendar/sources/' + one.id + '/delete', { confirm: true }).then(read).then(function () { fill(null); }).catch(function (err) { GlassShell.fail(errorLine, err); });
    });
    $('cal-cancel').addEventListener('click', function () {
        if (editing) fill(null);
        else GlassShell.closeModal('cal-modal');
    });
    $('cal-manage').addEventListener('click', function () { fill(null); GlassShell.openModal('cal-modal'); });
    $('cal-back').addEventListener('click', function () { if (today) move(-CalendarView.SPAN); });
    $('cal-next').addEventListener('click', function () { if (today) move(CalendarView.SPAN); });
    $('cal-today').addEventListener('click', function () { from = null; read(); });
    read();
    setInterval(function () { if (!document.hidden) read(); }, POLL_MS);
    document.addEventListener('visibilitychange', function () { if (!document.hidden) read(); });
})();

if (typeof module !== 'undefined') module.exports = CalendarView;
