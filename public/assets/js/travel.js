/**
 * Travel: the next trip with its flights and packing list, the other trips, and
 * the switch for leaving home. On the day of a trip the next step comes first.
 * The last answer is kept on this device, so the page works without signal.
 */
'use strict';

(function (root) {
    const STATUS = { idea: 'Idea', planning: 'Planning', booked: 'Booked', done: 'Done' };

    function minutesText(minutes) {
        const total = Math.max(0, Math.round(minutes));
        if (total < 60) return total + ' min';
        const hours = Math.floor(total / 60);
        const rest = total % 60;
        return hours + ' h' + (rest ? ' ' + rest + ' min' : '');
    }

    /** The one thing to do next on a travel day, or null when no flight is within a day. */
    function nextStep(flights, nowMs) {
        const flight = (flights || []).find(function (row) {
            const end = Date.parse(row.arrives_at || row.departs_at);
            return end > nowMs;
        });
        if (!flight) return null;
        const leave = Date.parse(flight.leave_at);
        const departs = Date.parse(flight.departs_at);
        if (leave - nowMs > 24 * 3600000) return null;
        if (nowMs < leave) return { flight: flight, text: 'Leave in ' + minutesText((leave - nowMs) / 60000), late: false };
        if (nowMs < departs) return { flight: flight, text: 'Departs in ' + minutesText((departs - nowMs) / 60000), late: true };
        return { flight: flight, text: flight.arrives_at ? 'Lands in ' + minutesText((Date.parse(flight.arrives_at) - nowMs) / 60000) : 'In the air', late: false };
    }

    function whenText(days) {
        if (days < 0) return 'under way';
        if (days === 0) return 'today';
        if (days === 1) return 'tomorrow';
        return 'in ' + days + ' days';
    }

    if (typeof module !== 'undefined' && module.exports) {
        module.exports = { nextStep: nextStep, minutesText: minutesText, whenText: whenText };
        return;
    }

    const app = document.getElementById('trips-app');
    if (!app || !root.LD) return;
    const { api, esc, fmt } = root.LD;
    const el = function (id) { return document.getElementById(id); };
    const error = el('board-error');
    const form = el('trip-create');
    const formError = form.querySelector('.g-form-error');
    let board = null;
    let offline = false;

    function showError(err) {
        window.GlassShell.fail(error, err);
    }

    function clearError() {
        error.textContent = '';
        error.classList.add('hidden');
    }

    /** In the time of the airport it leaves from, which is where the person is by then. */
    function leaves(flight, iso) {
        return root.LD.flightTime(iso, flight.departs_zone, flight.departs_at.slice(0, 10));
    }

    function lands(flight) {
        return root.LD.flightTime(flight.arrives_at, flight.arrives_zone, flight.departs_at.slice(0, 10));
    }

    function dates(trip) {
        if (!trip.start_date) return 'No dates yet';
        return fmt.monthDay(trip.start_date) + (trip.end_date && trip.end_date !== trip.start_date ? ' to ' + fmt.monthDay(trip.end_date) : '');
    }

    function step(when, title, detail, end) {
        return '<div class="g-row"><span class="when">' + esc(when) + '</span><div><b>' + title + '</b>' + (detail ? '<small>' + esc(detail) + '</small>' : '') + '</div>' + (end || '') + '</div>';
    }

    function route(flight) {
        return [flight.from, flight.to].filter(Boolean).join(' to ');
    }

    function paintNext() {
        const trip = board.next;
        const page = el('travel-page');
        page.hidden = !trip || !trip.url;
        if (!trip) {
            el('travel-next').innerHTML = '<div class="g-empty">No trip has dates yet.<br><button type="button" class="g-btn" data-modal-open="trip-modal">Plan a trip</button></div>';
            return;
        }
        if (trip.url) page.href = trip.url;
        const rows = trip.flights.map(function (flight) {
            const id = '<a href="' + esc(flight.url) + '" target="_blank" rel="noopener">' + esc(flight.ident) + '</a> ' + esc(route(flight));
            return { html: step(fmt.monthDay(flight.departs_at.slice(0, 10)) + ', ' + leaves(flight, flight.departs_at), id, 'Leave home or hotel by ' + leaves(flight, flight.leave_at) + (flight.arrives_at ? ', lands ' + lands(flight) : ''), '<span class="g-chip info">' + esc(flight.status || 'Scheduled') + '</span>') };
        });
        el('travel-next').innerHTML = '<div class="g-trip-head"><div><p class="g-trip-name">' + esc(trip.name) + '</p><p class="g-cap">'
            + esc([trip.destination, dates(trip), whenText(trip.days_until)].filter(Boolean).join(', ')) + '</p></div>'
            + '<div class="g-actions"><span class="g-chip">' + esc(STATUS[trip.status] || trip.status) + '</span><button type="button" class="g-btn" data-edit="' + trip.id + '">Edit</button></div></div>'
            + '<div class="g-home-list">' + (rows.map(function (row) { return row.html; }).join('')
                || '<p class="g-empty">No watched flights between these dates. <a href="/flights">Add a flight</a></p>') + '</div>'
            + (trip.notes ? '<p class="g-trip-notes">' + esc(trip.notes) + '</p>' : '');
    }

    function paintPacking() {
        const trip = board.next;
        const items = trip ? trip.packing : [];
        const done = items.filter(function (item) { return item.done; }).length;
        el('travel-pack-count').textContent = items.length ? done + ' of ' + items.length : '';
        if (!trip) {
            el('travel-pack').innerHTML = '<p class="g-empty">Shows the list for your next trip.</p>';
            return;
        }
        el('travel-pack').innerHTML = '<div class="g-home-list">' + items.map(function (item, index) {
            return '<label class="g-row' + (item.done ? ' done' : '') + '"><input type="checkbox" data-pack="' + index + '"' + (item.done ? ' checked' : '') + (offline ? ' disabled' : '') + '><div>' + esc(item.text) + '</div></label>';
        }).join('') + '</div>' + (offline ? '' : '<form id="pack-add" class="g-inline-form"><input class="input" name="add" maxlength="200" aria-label="Add something to pack" placeholder="Add something" required><button class="g-btn" type="submit">Add</button></form>');
    }

    function paintOthers() {
        const rows = board.later.concat(board.ideas).map(function (trip) { return [trip, false]; }).concat(board.past.map(function (trip) { return [trip, true]; }));
        el('trip-list').innerHTML = rows.map(function (pair) {
            const trip = pair[0];
            return '<div class="g-row" id="trip-' + trip.id + '"><div><b>' + (trip.url ? '<a href="' + esc(trip.url) + '">' + esc(trip.name) + '</a>' : esc(trip.name)) + '</b><small>'
                + esc([trip.destination, dates(trip)].filter(Boolean).join(', ')) + '</small></div><span class="g-chip">' + (pair[1] ? 'Past' : esc(STATUS[trip.status] || trip.status))
                + '</span><button type="button" class="g-btn" data-edit="' + trip.id + '">Edit</button></div>';
        }).join('') || '<p class="g-empty">Later trips and ideas show here.</p>';
    }

    function paintDay() {
        const trip = board.next;
        const next = trip ? nextStep(trip.flights, Date.now()) : null;
        const box = el('travel-day');
        if (!next) {
            box.innerHTML = '';
            return;
        }
        const left = trip.packing.filter(function (item) { return !item.done; }).length;
        const flight = next.flight;
        box.innerHTML = '<section class="g-panel g-travel-day" aria-label="Next step"><div class="g-panel-body"><p class="g-big' + (next.late ? ' neg' : '') + '">' + esc(next.text) + '</p><p class="g-cap">'
            + esc(flight.ident + (route(flight) ? ', ' + route(flight) : '')) + '</p><dl class="g-tiles"><div><dt>Leave by</dt><dd>' + esc(leaves(flight, flight.leave_at)) + '</dd></div><div><dt>Departs</dt><dd>'
            + esc(leaves(flight, flight.departs_at)) + '</dd></div><div><dt>Still to pack</dt><dd>' + left + '</dd></div></dl></div></section>';
    }

    function paintSaved(at) {
        const note = el('travel-saved');
        note.hidden = !offline;
        if (offline) note.textContent = 'No signal. This is the copy saved on this device' + (at ? ' at ' + new Date(at).toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' }) : '') + '.';
    }

    function paint() {
        paintDay();
        paintNext();
        paintPacking();
        paintOthers();
    }

    async function load() {
        try {
            const response = await fetch('/api/v1/trips/travel', { credentials: 'same-origin', headers: { Accept: 'application/json' } });
            const data = await response.json();
            if (response.status === 401) { window.location.href = '/login'; return; }
            if (!response.ok) throw new Error(data.error || 'Trips did not load.');
            board = data;
            const at = response.headers.get('Date');
            offline = !navigator.onLine;
            paintSaved(at ? new Date(at).toISOString() : null);
            clearError();
            paint();
        } catch (err) {
            showError(err instanceof TypeError ? { message: 'No signal, and no saved copy on this device yet.' } : err);
        }
    }

    async function loadAway() {
        const box = el('travel-away');
        try {
            const data = await api.get('/wakehub/salvos');
            const wanted = board ? board.settings.away_salvo : '';
            const salvo = (data.salvos || []).find(function (row) { return row.slug === wanted || row.name === wanted; });
            if (!salvo) {
                box.innerHTML = '<p class="g-empty">' + (wanted ? 'The away scene “' + esc(wanted) + '” is not in Wake Hub.' : 'Pick the Wake Hub scene that shuts the house down, and it gets a button here.') + '</p><div class="g-actions"><button type="button" class="g-btn" id="away-settings">Choose a scene</button></div>';
                return;
            }
            box.innerHTML = '<p>Run “' + esc(salvo.name || salvo.slug) + '” when you leave.</p><div class="g-actions"><button type="button" class="g-btn primary" id="away-run" data-slug="' + esc(salvo.slug) + '" data-name="' + esc(salvo.name || salvo.slug) + '">Leave home</button></div>';
        } catch (err) {
            box.innerHTML = '<p class="g-empty">' + esc(offline ? 'Needs signal.' : (err.message || 'Wake Hub did not answer.')) + '</p>';
        }
    }

    function edit(trip) {
        form.reset();
        formError.hidden = true;
        form.elements.id.value = trip ? trip.id : '';
        el('trip-modal-title').textContent = trip ? 'Edit trip' : 'New trip';
        el('trip-template').hidden = !!(trip && trip.page_id);
        if (trip) {
            ['name', 'destination', 'start_date', 'end_date', 'status', 'notes', 'address', 'check_in', 'check_out', 'confirmation'].forEach(function (key) { form.elements[key].value = trip[key] || ''; });
            form.elements.tags.value = (trip.tags || []).join(', ');
        }
    }

    app.addEventListener('click', async function (event) {
        const editButton = event.target.closest('[data-edit]');
        if (editButton) {
            const all = [board.next].concat(board.later, board.ideas, board.past).filter(Boolean);
            edit(all.find(function (trip) { return trip.id === Number(editButton.dataset.edit); }));
            root.GlassShell.openModal('trip-modal');
            return;
        }
        if (event.target.closest('[data-modal-open="trip-modal"]')) edit(null);
        if (event.target.closest('#away-settings')) {
            const open = document.querySelector('.g-settings-open');
            if (open) open.click();
        }
        const run = event.target.closest('#away-run');
        if (run) {
            const ok = await root.AppModal.confirm({ title: 'Leave home', message: 'This runs “' + run.dataset.name + '” in Wake Hub now.', confirmLabel: 'Run it' });
            if (!ok) return;
            run.disabled = true;
            try {
                await api.post('/wakehub/salvos/' + encodeURIComponent(run.dataset.slug) + '/run', { confirm: true });
                root.GlassShell.banner(run.dataset.name + ' started.', 'ok');
            } catch (err) { showError(err); }
            run.disabled = false;
        }
    });

    app.addEventListener('change', async function (event) {
        const box = event.target.closest('[data-pack]');
        if (!box) return;
        const item = board.next.packing[Number(box.dataset.pack)];
        box.disabled = true;
        try {
            const data = await api.post('/trips/' + board.next.id + '/packing', { line: item.line, text: item.text, done: box.checked });
            board.next.packing = data.packing;
            clearError();
        } catch (err) {
            showError(err);
            if (err.status === 409) { await load(); return; }
        }
        paintPacking();
        paintDay();
    });

    app.addEventListener('submit', async function (event) {
        if (event.target.id === 'pack-add') {
            event.preventDefault();
            try {
                const data = await api.post('/trips/' + board.next.id + '/packing', { add: event.target.elements.add.value });
                board.next.packing = data.packing;
                if (data.url) board.next.url = data.url;
                clearError();
                paint();
                document.querySelector('#pack-add input').focus();
            } catch (err) { showError(err); }
            return;
        }
        if (event.target !== form) return;
        event.preventDefault();
        const field = form.elements;
        const body = {
            name: field.name.value,
            destination: field.destination.value,
            status: field.status.value,
            start_date: field.start_date.value || null,
            end_date: field.end_date.value || null,
            tags: field.tags.value.split(',').map(function (tag) { return tag.trim(); }).filter(Boolean),
            notes: field.notes.value,
            confirmation: field.confirmation.value,
            address: field.address.value,
            check_in: field.check_in.value || null,
            check_out: field.check_out.value || null,
        };
        if (!el('trip-template').hidden && field.template.checked) body.template = true;
        try {
            await api.post('/trips' + (field.id.value ? '/' + field.id.value : ''), body);
            root.GlassShell.closeModal('trip-modal');
            load();
        } catch (err) {
            formError.textContent = Object.values(err.fields || {})[0] || err.message;
            formError.hidden = false;
        }
    });

    document.addEventListener('lifedash:tool-settings', function () { load().then(loadAway); });
    window.addEventListener('online', load);
    window.addEventListener('offline', load);
    setInterval(function () { if (board) paintDay(); }, 30000);
    load().then(loadAway);
    if ('serviceWorker' in navigator) navigator.serviceWorker.register('/sw-travel.js', { scope: '/trips' }).catch(function () { /* The page still works online. */ });
})(typeof window !== 'undefined' ? window : globalThis);
