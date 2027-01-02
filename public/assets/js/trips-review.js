/**
 * Trip duplicate dry run, merge apply, hide, and purge.
 */
'use strict';

(function () {
    const { api, esc } = window.LD;
    const Review = window.Review;
    const root = document.getElementById('trips-review-body');
    const errorEl = document.getElementById('trips-review-error');
    if (!root || !api || !Review) return;
    const icon = (name) => '<span class="g-ic" style="--g-icon:url(/assets/vendor/lucide/' + name + '.svg)" aria-hidden="true"></span>';
    const skip = {};
    let plan = null;
    let tab = 'duplicates';
    let removing = null;
    let purge = false;

    function showError(err) { Review.fail(errorEl, err); }

    function clearError() {
        errorEl.textContent = '';
        errorEl.classList.add('hidden');
    }

    function refresh(background) {
        if (tab === 'duplicates') load(background);
        else paintLists(background);
    }

    function dayLabel(value) {
        if (!value) return '';
        const day = new Date(String(value).slice(0, 10) + 'T12:00:00');
        if (Number.isNaN(day.getTime())) return String(value);
        return day.toLocaleDateString([], { month: 'short', day: 'numeric', year: 'numeric' });
    }

    function dates(trip) {
        if (!trip.start_date && !trip.end_date) return 'Not set';
        if (trip.start_date && trip.end_date && trip.start_date !== trip.end_date) {
            return dayLabel(trip.start_date) + ' to ' + dayLabel(trip.end_date);
        }
        return dayLabel(trip.start_date || trip.end_date);
    }

    function lodging(trip) {
        return trip.address ? trip.address : 'Not set';
    }

    function field(label, value, cls) {
        return '<dt>' + label + '</dt><dd class="' + (cls || '') + '">' + esc(value) + '</dd>';
    }

    function load(background) {
        api.post('/trips/dedupe', { dry_run: true }).then(function (data) {
            plan = data;
            if (!background) clearError();
            paint();
        }).catch(showError);
    }

    function paint() {
        if (tab !== 'duplicates') {
            paintLists();
            return;
        }
        const groups = (plan && plan.trips) || [];
        const flights = (plan && plan.flights) || [];
        const selected = groups.filter((group) => !skip[group.confirmation]);
        const hide = selected.reduce((n, group) => n + (group.drop_ids || []).length, 0);
        const flightHide = flights.reduce((n, group) => n + ((group.drop_ids || group.hide || []).length || 0), 0);
        root.innerHTML = '<div class="rv-head"><div><h1 class="g-page-title">Trip duplicates</h1>'
            + '<p class="g-page-sub">Dry run. Trips that share a confirmation number. Nothing changes until you apply.</p></div>'
            + '<div class="rv-head-actions"><div class="rv-seg" id="trip-tabs">'
            + '<button type="button" data-tab="upcoming">Upcoming</button><button type="button" data-tab="past">Past</button>'
            + '<button type="button" data-tab="hidden">Hidden</button><button type="button" class="on" data-tab="duplicates">Duplicates</button></div>'
            + '<a class="g-btn" href="/trips">' + icon('plus') + ' New trip</a></div></div>'
            + '<div class="rv-banner">' + icon('info') + '<div><b>Dry run only.</b> Duplicates are hidden, not deleted, and can be restored from Hidden.</div></div>'
            + '<section class="rv-summary"><div class="rv-stat"><small>Duplicate groups</small><b>' + groups.length + '</b></div>'
            + '<div class="rv-stat bad"><small>Trips to hide</small><b>' + hide + '</b></div>'
            + '<div class="rv-stat warn"><small>Details differ</small><b>' + groups.filter((g) => (g.differs || []).some((d) => d.length)).length + '</b></div>'
            + '<div class="rv-stat"><small>Flight watches to hide</small><b>' + flightHide + '</b></div></section>'
            + (groups.length ? '<div class="rv-trip-groups">' + groups.map(groupCard).join('') + '</div>' : '<p class="rv-empty">No trips share a confirmation number.</p>')
            + '<div class="rv-applybar"><span class="rv-muted">' + Review.count(selected.length, 'group') + ' selected, ' + Review.count(hide, 'trip') + ' to hide</span>'
            + '<span class="rv-spacer"></span><button type="button" class="g-btn" id="trip-cancel">Cancel</button>'
            + '<button type="button" class="g-btn primary" id="trip-apply"' + (selected.length ? '' : ' disabled') + '>Apply selected</button></div>';
        bind();
    }

    function groupCard(group) {
        const keep = group.keep || {};
        const drops = group.drop || [];
        const ignored = !!skip[group.confirmation];
        return '<section class="g-panel"><div class="g-panel-head">' + icon('map-pin')
            + '<h2 class="g-panel-title">Confirmation ' + esc(group.confirmation) + '</h2>'
            + '<span class="sub">' + Review.count(drops.length + 1, 'trip') + ' share this confirmation</span>'
            + '<span class="rv-spacer"></span><span class="rv-toggle">'
            + '<button type="button" data-skip="' + esc(group.confirmation) + '" data-on="0" class="' + (!ignored ? 'on' : '') + '">Apply</button>'
            + '<button type="button" data-skip="' + esc(group.confirmation) + '" data-on="1" class="' + (ignored ? 'on ign' : '') + '">Skip</button></span></div>'
            + drops.map(function (drop, index) {
                return tripPair(keep, drop, (group.differs && group.differs[index]) || [], ignored);
            }).join('')
            + '</section>';
    }

    function tripPair(keep, drop, differs, ignored) {
        const mark = (key) => differs.indexOf(key) !== -1 ? 'diff' : '';
        const adds = (keepVal, dropVal) => (!keepVal && dropVal ? 'adds' : '');
        return '<div class="rv-trip-pair"><div class="rv-trip keep"><h4>' + esc(keep.name) + ' <span class="g-chip ok">Keep, oldest</span></h4><dl>'
            + field('Destination', keep.destination || 'Not set', mark('destination'))
            + field('Dates', dates(keep), mark('start_date') || mark('end_date'))
            + field('Status', keep.status || '', mark('status'))
            + field('Lodging', lodging(keep), mark('address'))
            + field('Stays linked', String(keep.stay_count || 0))
            + field('Flights', Review.count(keep.flight_count || 0, 'flight watch', 'flight watches'))
            + field('Tags', (keep.tags || []).join(', ') || 'None', mark('tags'))
            + field('Packing page', keep.page_title || 'None')
            + '</dl></div><div class="rv-merge">' + icon('arrow-left-right') + '</div>'
            + '<div class="rv-trip drop"><h4>' + esc(drop.name) + ' <span class="g-chip ' + (ignored ? 'neutral' : 'bad') + '">' + (ignored ? 'Skipped' : 'Hide duplicate') + '</span>'
            + ' <button type="button" class="g-btn" data-remove="' + drop.id + '" data-name="' + esc(drop.name) + '">Remove</button></h4><dl>'
            + field('Destination', drop.destination || 'Not set', mark('destination'))
            + field('Dates', dates(drop), mark('start_date') || mark('end_date'))
            + field('Status', drop.status || '', mark('status'))
            + field('Lodging', lodging(drop), adds(keep.address, drop.address) || mark('address'))
            + field('Stays linked', String(drop.stay_count || 0), drop.stay_count ? 'adds' : '')
            + field('Flights', Review.count(drop.flight_count || 0, 'flight watch', 'flight watches'))
            + field('Tags', (drop.tags || []).join(', ') || 'None', adds((keep.tags || []).join(), (drop.tags || []).join()) || mark('tags'))
            + field('Packing page', drop.page_title || 'None')
            + '</dl></div></div>'
            + '<div class="rv-result">' + icon(differs.length ? 'triangle-alert' : 'check') + '<div><b>' + (ignored ? 'Skipped:' : (differs.length ? 'Details differ:' : 'After:')) + '</b> '
            + (ignored
                ? 'Left unchanged.'
                : esc(keep.name) + ' stays visible. Empty lodging, stays, and tags fill from the duplicate. Differing fields stay as they are on the kept trip. '
                    + esc(drop.name) + ' is hidden and can be restored.'
                    + (differs.length ? ' Differing fields: ' + differs.join(', ') + '.' : ''))
            + '</div></div>';
    }

    function paintLists(background) {
        const q = tab === 'hidden' ? '?include_hidden=1' : (tab === 'upcoming' ? '?upcoming=1' : '');
        api.get('/trips' + q).then(function (data) {
            let trips = data.trips || [];
            if (tab === 'hidden') trips = trips.filter((trip) => trip.hidden);
            if (tab === 'past') trips = trips.filter((trip) => trip.status === 'done' || (trip.end_date && trip.end_date < new Date().toISOString().slice(0, 10)));
            root.innerHTML = '<div class="rv-head"><div><h1 class="g-page-title">Trip duplicates</h1></div>'
                + '<div class="rv-head-actions"><div class="rv-seg" id="trip-tabs">'
                + ['upcoming', 'past', 'hidden', 'duplicates'].map((name) => '<button type="button" data-tab="' + name + '" class="' + (tab === name ? 'on' : '') + '">' + name.charAt(0).toUpperCase() + name.slice(1) + '</button>').join('')
                + '</div></div></div>'
                + (trips.length ? '<section class="g-panel">' + trips.map(function (trip) {
                    return '<div class="g-row"><div><b>' + esc(trip.name) + '</b><small>' + esc(trip.destination || '') + '</small></div>'
                        + '<span class="end">' + (trip.hidden
                            ? '<button type="button" class="g-btn" data-restore="' + trip.id + '">Restore</button>'
                            : '<button type="button" class="g-btn" data-remove="' + trip.id + '" data-name="' + esc(trip.name) + '">Remove</button>')
                        + '</span></div>';
                }).join('') + '</section>' : '<p class="rv-empty">No trips in this list.</p>');
            if (!background) clearError();
            bind();
        }).catch(showError);
    }

    function bind() {
        const tabs = document.getElementById('trip-tabs');
        if (tabs) tabs.onclick = function (event) {
            const button = event.target.closest('button[data-tab]');
            if (!button) return;
            tab = button.dataset.tab;
            if (tab === 'duplicates') paint();
            else paintLists();
        };
        root.querySelectorAll('[data-skip]').forEach(function (button) {
            button.onclick = function () {
                if (button.dataset.on === '1') skip[button.dataset.skip] = true;
                else delete skip[button.dataset.skip];
                paint();
            };
        });
        root.querySelectorAll('[data-remove]').forEach(function (button) {
            button.onclick = function () { openRemove(Number(button.dataset.remove), button.dataset.name); };
        });
        root.querySelectorAll('[data-restore]').forEach(function (button) {
            button.onclick = function () {
                api.post('/trips/' + button.dataset.restore, { restore: true }).then(paintLists).catch(showError);
            };
        });
        const apply = document.getElementById('trip-apply');
        if (apply) apply.onclick = function () {
            api.post('/trips/dedupe', { dry_run: false, confirm: true, skip: Object.keys(skip) }).then(load).catch(showError);
        };
        const cancel = document.getElementById('trip-cancel');
        if (cancel) cancel.onclick = function () { location.href = '/trips'; };
    }

    function openRemove(id, name) {
        removing = { id: id, name: name };
        purge = false;
        document.getElementById('rm-title').innerHTML = icon('triangle-alert') + ' Remove trip: ' + esc(name);
        document.getElementById('trip-hide-opt').classList.add('on');
        document.getElementById('trip-purge-opt').classList.remove('on');
        document.getElementById('trip-purge-type').hidden = true;
        document.getElementById('trip-purge-name').textContent = name;
        document.getElementById('trip-purge-typed').value = '';
        document.getElementById('trip-purge-copy').textContent = 'Deletes the trip for good. Stays, shopping items and handoffs are unlinked, not deleted. This cannot be undone.';
        document.getElementById('trip-remove-go').textContent = 'Hide trip';
        document.getElementById('trip-remove-go').className = 'g-btn primary';
        document.getElementById('trip-remove-go').disabled = false;
        document.getElementById('trip-remove-error').classList.add('hidden');
        document.getElementById('trip-remove-modal').hidden = false;
        api.get('/trips/' + id).then(function (data) {
            const trip = data.trip || data;
            const stays = trip.stay_count || 0;
            const shop = (trip.shopping_items || []).length;
            const hands = (trip.handoffs || []).length;
            document.getElementById('trip-purge-copy').textContent = 'Deletes the trip for good. Its ' + stays + ' stay' + (stays === 1 ? '' : 's')
                + ', ' + shop + ' shopping item' + (shop === 1 ? '' : 's') + ' and ' + hands + ' handoff' + (hands === 1 ? '' : 's')
                + ' are unlinked, not deleted. This cannot be undone.';
        }).catch(function () {});
    }

    document.getElementById('trip-hide-opt').onclick = function () {
        purge = false;
        this.classList.add('on');
        document.getElementById('trip-purge-opt').classList.remove('on');
        document.getElementById('trip-purge-type').hidden = true;
        document.getElementById('trip-remove-go').textContent = 'Hide trip';
        document.getElementById('trip-remove-go').className = 'g-btn primary';
        document.getElementById('trip-remove-go').disabled = false;
    };
    document.getElementById('trip-purge-opt').onclick = function () {
        purge = true;
        this.classList.add('on');
        document.getElementById('trip-hide-opt').classList.remove('on');
        document.getElementById('trip-purge-type').hidden = false;
        document.getElementById('trip-remove-go').textContent = 'Purge trip';
        document.getElementById('trip-remove-go').className = 'g-btn danger solid';
        document.getElementById('trip-remove-go').disabled = !Review.purgeReady(document.getElementById('trip-purge-typed').value, removing && removing.name);
    };
    document.getElementById('trip-purge-typed').addEventListener('input', function () {
        document.getElementById('trip-remove-go').disabled = purge && !Review.purgeReady(this.value, removing && removing.name);
    });
    document.getElementById('trip-remove-cancel').onclick = function () {
        document.getElementById('trip-remove-modal').hidden = true;
    };
    document.getElementById('trip-remove-go').onclick = function () {
        if (!removing) return;
        if (purge && !Review.purgeReady(document.getElementById('trip-purge-typed').value, removing.name)) return;
        const body = { confirm: true, purge: purge };
        if (purge) body.confirm_name = document.getElementById('trip-purge-typed').value;
        api.post('/trips/' + removing.id + '/delete', body).then(function () {
            document.getElementById('trip-remove-modal').hidden = true;
            if (tab === 'duplicates') load();
            else paintLists();
        }).catch(function (err) { Review.fail(document.getElementById('trip-remove-error'), err); });
    };

    let tripTimer = null;
    function refreshSoon() {
        clearTimeout(tripTimer);
        tripTimer = setTimeout(function () { refresh(true); }, 250);
    }
    window.addEventListener('lifedash:poll', refreshSoon);
    window.addEventListener('lifedash:event', function (event) {
        const table = event.detail && event.detail.table;
        if (table === 'trips' || table === 'travel_stays' || table === 'user_flight_watches') refreshSoon();
    });

    load();
})();
