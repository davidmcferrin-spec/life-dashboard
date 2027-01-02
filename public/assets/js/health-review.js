/**
 * Workout duplicate review and hidden workout restore.
 */
'use strict';

(function () {
    const { api, esc } = window.LD;
    const Review = window.Review;
    if (!api || !Review) return;
    const icon = (name) => '<span class="g-ic" style="--g-icon:url(/assets/vendor/lucide/' + name + '.svg)" aria-hidden="true"></span>';
    const errorEl = document.getElementById('health-review-error');
    const dupRoot = document.getElementById('health-review-body');
    const hidRoot = document.getElementById('health-hidden-body');

    function showError(err) { Review.fail(errorEl, err); }

    function clearError() {
        if (!errorEl) return;
        errorEl.textContent = '';
        errorEl.classList.add('hidden');
    }

    function miles(meters) {
        if (meters === null || meters === undefined || meters === '') return 'No distance';
        return (Number(meters) / 1609.344).toFixed(1) + ' mi';
    }

    function when(start, end) {
        const a = start ? new Date(start) : null;
        const b = end ? new Date(end) : null;
        if (!a || Number.isNaN(a.getTime())) return '';
        const opts = { hour: 'numeric', minute: '2-digit' };
        return a.toLocaleTimeString([], opts) + (b && !Number.isNaN(b.getTime()) ? ' to ' + b.toLocaleTimeString([], opts) : '');
    }

    function minutesBefore(totals) {
        const stored = Number(totals.exercise_min_before || 0);
        const recorded = Number(totals.minutes_recorded || 0);
        return Math.round(recorded > stored ? recorded : stored);
    }

    function minutesAfter(totals) {
        return Math.round(Number(totals.exercise_min_after || totals.minutes_unique || 0));
    }

    function why(reason) {
        if (reason === 'contains') return 'Overlaps the kept workout, same time window';
        if (reason === 'exact') return 'Same session as the kept workout';
        return reason || '';
    }

    function dayOf(start) {
        const a = start ? new Date(start) : null;
        return a && !Number.isNaN(a.getTime()) ? a.toLocaleDateString([], { month: 'short', day: 'numeric', year: 'numeric' }) : '';
    }

    const skip = {};
    let plan = null;
    let filter = 'all';

    function loadDupes(background) {
        api.post('/health/workouts/dedupe', { dry_run: true }).then(function (data) {
            if (!background) clearError();
            paintDupes(data);
        }).catch(showError);
        if (background) return;
        api.get('/health/workouts/dedupe-settings').then(function (row) {
            const box = document.getElementById('health-set-dedupe');
            if (box) box.checked = !!row.auto;
        }).catch(function () {});
        api.get('/health/display').then(function (display) {
            const units = document.getElementById('health-set-units');
            const water = document.getElementById('health-set-water-unit');
            if (units) units.value = display.units || 'imperial';
            if (water) water.value = display.water_unit || 'oz';
        }).catch(function () {});
    }

    function clusterKey(cluster, index) {
        return String((cluster.kept_ids && cluster.kept_ids[0]) || index);
    }

    function paintDupes(data) {
        plan = data;
        const clusters = data.clusters || [];
        const totals = data.totals || {};
        const shown = clusters.map(function (cluster, index) {
            return { cluster: cluster, index: index };
        }).filter(function (row) {
            const key = clusterKey(row.cluster, row.index);
            const manual = (row.cluster.kept || []).some((item) => item.manual);
            if (filter === 'manual') return manual;
            if (filter === 'ignored') return !!skip[key];
            return true;
        });
        const selected = clusters.filter((cluster, index) => !skip[clusterKey(cluster, index)]);
        const hideCount = selected.reduce((n, cluster) => n + (cluster.hide || []).length, 0);
        dupRoot.innerHTML = '<div class="rv-head"><div><h1 class="g-page-title">Workout duplicates</h1>'
            + '<p class="g-page-sub">Dry run. Review each cluster before anything is hidden.</p></div>'
            + '<div class="rv-head-actions"><div class="rv-seg"><a class="on" href="/health/duplicates">Duplicates</a>'
            + '<a href="/health/hidden">Hidden workouts</a><a href="/health">All workouts</a></div>'
            + '<button type="button" class="g-btn" id="dedupe-again">' + icon('refresh-cw') + ' Run dry run again</button></div></div>'
            + '<div class="rv-banner">' + icon('info') + '<div><b>Dry run only.</b> Nothing has been hidden yet. Apply asks for confirmation.</div></div>'
            + '<section class="rv-summary rv-summary-5"><div class="rv-stat"><small>Clusters</small><b>' + clusters.length + '</b></div>'
            + '<div class="rv-stat bad"><small>Duplicates to hide</small><b>' + (totals.superseded_count || 0) + '</b></div>'
            + '<div class="rv-stat"><small>Exercise minutes before</small><b>' + minutesBefore(totals) + '</b></div>'
            + '<div class="rv-stat ok"><small>Exercise minutes after</small><b>' + minutesAfter(totals) + '</b></div>'
            + '<div class="rv-stat warn"><small>Manual workouts</small><b>' + (data.manual_kept || 0) + ' <span>always kept</span></b></div></section>'
            + '<div class="rv-between"><div class="rv-seg" id="dedupe-filter">'
            + '<button type="button" data-filter="all" class="' + (filter === 'all' ? 'on' : '') + '">All clusters</button>'
            + '<button type="button" data-filter="manual" class="' + (filter === 'manual' ? 'on' : '') + '">With manual</button>'
            + '<button type="button" data-filter="ignored" class="' + (filter === 'ignored' ? 'on' : '') + '">Ignored (' + Object.keys(skip).length + ')</button></div>'
            + '<span class="rv-muted">Showing ' + shown.length + ' of ' + Review.count(clusters.length, 'cluster') + '</span></div>'
            + (clusters.length ? '<div class="rv-clusters">' + shown.map(function (row) { return clusterCard(row.cluster, row.index); }).join('') + '</div>' : '<p class="rv-empty">No duplicate workouts to review.</p>')
            + '<div class="rv-applybar"><span class="rv-muted">' + Review.count(selected.length, 'cluster') + ' selected, ' + hideCount + ' to hide, ' + Object.keys(skip).length + ' ignored</span>'
            + '<span class="rv-spacer"></span><a class="g-btn" href="/health/hidden">' + icon('eye-off') + ' Hidden workouts</a>'
            + '<button type="button" class="g-btn primary" id="dedupe-apply"' + (hideCount ? '' : ' disabled') + '>Apply selected</button></div>';
        document.getElementById('dedupe-again').onclick = loadDupes;
        document.getElementById('dedupe-filter').onclick = function (event) {
            const button = event.target.closest('button[data-filter]');
            if (!button) return;
            filter = button.dataset.filter;
            paintDupes(plan);
        };
        document.getElementById('dedupe-apply').onclick = openApply;
        dupRoot.querySelectorAll('[data-skip]').forEach(function (button) {
            button.onclick = function () {
                const key = button.dataset.skip;
                if (button.dataset.on === '1') skip[key] = true;
                else delete skip[key];
                paintDupes(plan);
            };
        });
    }

    function clusterCard(cluster, index) {
        const key = clusterKey(cluster, index);
        const ignored = !!skip[key];
        const hide = cluster.hide || [];
        const kept = cluster.kept || [];
        const rows = kept.map(workoutRow.bind(null, true)).join('') + hide.map(workoutRow.bind(null, false)).join('');
        return '<section class="g-panel rv-cluster' + (ignored ? ' ignored' : '') + '"><div class="g-panel-head">' + icon('dumbbell')
            + '<h2 class="g-panel-title">Cluster ' + (index + 1) + '</h2><span class="sub">' + esc(dayOf((kept[0] || hide[0] || {}).started_at)) + '</span>'
            + '<span class="rv-spacer"></span><span class="g-chip bad">' + hide.length + ' to hide</span>'
            + '<span class="rv-toggle"><button type="button" data-skip="' + esc(key) + '" data-on="0" class="' + (!ignored ? 'on' : '') + '">Apply</button>'
            + '<button type="button" data-skip="' + esc(key) + '" data-on="1" class="' + (ignored ? 'on ign' : '') + '">Skip</button></span></div>'
            + rows + '<div class="rv-cluster-foot"><span class="rv-muted">'
            + (kept.some((row) => row.manual) ? 'Manual workout stays as entered.' : (ignored ? 'Ignored: both stay counted.' : ''))
            + '</span></div></section>';
    }

    function workoutRow(kept, row) {
        return '<div class="rv-wk ' + (kept ? 'keep' : 'hide') + '"><span class="role">' + (kept ? 'Keep' : 'Hide') + '</span><div>'
            + '<div class="title">' + esc(row.title) + ' <span class="rv-src ' + Review.sourceClass(row.from || row.authority) + '">' + esc(row.from || Review.sourceName(row.authority)) + '</span>'
            + (row.manual ? '<span class="g-chip warn rv-plain">Manual, always kept</span>' : '') + '</div>'
            + '<div class="meta">' + esc(when(row.started_at, row.ended_at)) + '</div>'
            + (row.reason && !row.manual ? '<div class="why">' + esc(why(row.reason)) + '</div>' : '')
            + '</div><div class="right">' + (row.minutes != null ? Math.round(row.minutes) + ' min' : '') + '<small>' + esc(miles(row.distance_m)) + '</small></div></div>';
    }

    function openApply() {
        const clusters = (plan && plan.clusters) || [];
        const selected = clusters.filter((cluster, index) => !skip[clusterKey(cluster, index)]);
        const hideCount = selected.reduce((n, cluster) => n + (cluster.hide || []).length, 0);
        const totals = (plan && plan.totals) || {};
        document.getElementById('apply-copy').textContent = 'This hides ' + Review.count(hideCount, 'duplicate workout') + ' in ' + Review.count(selected.length, 'cluster') + '. Nothing is deleted. Each hidden workout can be restored from Hidden workouts.';
        document.getElementById('apply-minutes').innerHTML = '<div><small>Exercise minutes before</small><b>' + minutesBefore(totals) + '</b></div>'
            + icon('arrow-right') + '<div><small>After</small><b>' + minutesAfter(totals) + '</b></div>';
        document.getElementById('apply-list').innerHTML = '<li>' + icon('check') + '<span>' + Review.count(selected.length, 'cluster') + ' applied, ' + Review.count(Object.keys(skip).length, 'ignored cluster') + ' left as is</span></li>'
            + '<li>' + icon('shield-check') + '<span>' + Review.count(plan.manual_kept || 0, 'manual workout') + ' always kept</span></li>';
        document.getElementById('apply-go').textContent = 'Hide ' + hideCount + ' duplicates';
        const applyError = document.getElementById('apply-error');
        applyError.textContent = '';
        applyError.classList.add('hidden');
        document.getElementById('dedupe-apply-modal').hidden = false;
    }

    function applyDupes() {
        const clusters = (plan && plan.clusters) || [];
        const skipIds = [];
        clusters.forEach(function (cluster, index) {
            if (!skip[clusterKey(cluster, index)]) return;
            (cluster.kept_ids || []).forEach((id) => skipIds.push(id));
            (cluster.hide || []).forEach((row) => skipIds.push(row.id));
        });
        api.post('/health/workouts/dedupe', { dry_run: false, confirm: true, skip: skipIds }).then(function () {
            document.getElementById('dedupe-apply-modal').hidden = true;
            location.href = '/health/hidden';
        }).catch(function (err) {
            Review.fail(document.getElementById('apply-error'), err);
        });
    }

    const hiddenState = { source: '', run: '', selected: {}, page: 0, sources: [] };

    function loadHidden(background) {
        const q = [];
        if (hiddenState.source) q.push('source=' + encodeURIComponent(hiddenState.source));
        if (hiddenState.run) q.push('run=' + encodeURIComponent(hiddenState.run));
        api.get('/health/workouts/hidden' + (q.length ? '?' + q.join('&') : '')).then(function (data) {
            if (!background) clearError();
            paintHidden(data);
        }).catch(showError);
    }

    function paintHidden(data) {
        const rows = data.workouts || [];
        const runs = data.runs || [];
        const selected = Object.keys(hiddenState.selected).filter((id) => hiddenState.selected[id]);
        const last = data.last_run;
        const pageSize = 20;
        const pages = Math.max(1, Math.ceil(rows.length / pageSize));
        if (hiddenState.page >= pages) hiddenState.page = pages - 1;
        const pageRows = rows.slice(hiddenState.page * pageSize, hiddenState.page * pageSize + pageSize);
        hidRoot.innerHTML = '<div class="rv-head"><div><h1 class="g-page-title">Hidden workouts</h1>'
            + '<p class="g-page-sub">Duplicates hidden by dedupe. Restoring brings the workout back with the same id and fields.</p></div>'
            + '<div class="rv-head-actions"><div class="rv-seg"><a href="/health/duplicates">Duplicates</a>'
            + '<a class="on" href="/health/hidden">Hidden workouts</a><a href="/health">All workouts</a></div></div></div>'
            + '<section class="rv-summary"><div class="rv-stat"><small>Hidden workouts</small><b>' + (data.hidden || 0) + '</b></div>'
            + '<div class="rv-stat"><small>Dedupe runs</small><b>' + (data.run_count || 0) + '</b></div>'
            + '<div class="rv-stat"><small>Last run</small><b style="font-size:18px">' + esc(last && last.started_at ? stampLabel(last.started_at) : 'None') + '</b></div>'
            + '<div class="rv-stat ok"><small>Restored so far</small><b>' + (data.restored || 0) + '</b></div></section>'
            + '<section class="g-panel"><div class="g-panel-head">' + icon('eye-off') + '<h2 class="g-panel-title">Hidden by dedupe</h2><span class="sub">Newest first</span>'
            + '</div><div class="rv-head-filters d-only"><div class="rv-seg" id="hidden-source"></div><div class="rv-seg" id="hidden-run"></div></div>'
            + ((selected.length || last) ? '<div class="rv-bulk"><span>' + (selected.length ? selected.length + ' selected' : 'Newest first') + '</span><span class="rv-spacer"></span>'
                + (selected.length ? '<button type="button" class="g-btn" id="restore-selected">Restore selected (' + selected.length + ')</button>' : '')
                + (last && last.hidden ? '<button type="button" class="g-btn" id="restore-run">' + icon('history') + ' Restore whole run: ' + esc(stampLabel(last.started_at)) + ' (' + last.hidden + ')</button>' : '')
                + '</div>' : '')
            + (rows.length ? hiddenTable(pageRows) + '<div class="rv-foot"><span class="rv-muted">Showing ' + pageRows.length + ' of ' + rows.length + ' hidden workouts</span><span class="rv-spacer"></span>'
                + '<button type="button" class="g-btn" id="hidden-prev"' + (hiddenState.page ? '' : ' disabled') + '>Previous</button>'
                + '<button type="button" class="g-btn" id="hidden-next"' + (hiddenState.page + 1 < pages ? '' : ' disabled') + '>Next</button></div>'
                : '<p class="rv-empty">No hidden workouts.</p>')
            + '</section>'
            + '<section class="g-panel rv-runs"><div class="g-panel-head">' + icon('history') + '<h2 class="g-panel-title">Dedupe runs</h2>'
            + '<span class="sub">Restore puts back every workout hidden by that run</span></div>'
            + (runs.length ? runsTable(runs) : '<p class="rv-empty">No dedupe runs yet.</p>') + '</section>';
        fillHiddenFilters(rows, runs);
        bindHidden(data);
    }

    function hiddenTable(rows) {
        return '<table class="rv-table rv-hidden-table"><thead><tr><th></th><th>Workout</th><th>Source</th><th>When</th><th class="num">Minutes</th><th class="num">Distance</th><th>Kept instead</th><th>Hidden by</th><th></th></tr></thead><tbody>'
            + rows.map(function (row) {
                const on = !!hiddenState.selected[row.id];
                return '<tr class="' + (on ? 'sel' : '') + '"><td><button type="button" class="rv-check' + (on ? ' on' : '') + '" data-pick="' + row.id + '"></button></td>'
                    + '<td><span class="rv-item">' + esc(row.title) + '</span></td>'
                    + '<td><span class="rv-src ' + Review.sourceClass(row.from || row.authority) + '">' + esc(row.from || Review.sourceName(row.authority)) + '</span></td>'
                    + '<td>' + esc(dayOf(row.started_at)) + '<div class="rv-muted">' + esc(when(row.started_at, row.ended_at)) + '</div></td>'
                    + '<td class="num">' + (row.minutes != null ? Math.round(row.minutes) + ' min' : '') + '</td>'
                    + '<td class="num">' + esc(row.distance_m ? miles(row.distance_m) : '-') + '</td>'
                    + '<td class="rv-2">' + esc(row.kept_title) + ', ' + esc(row.kept_from || Review.sourceName(row.kept_authority)) + '</td>'
                    + '<td class="rv-muted">' + esc(row.run || '') + '</td>'
                    + '<td><button type="button" class="g-btn" data-restore="' + row.id + '">' + icon('rotate-ccw') + ' Restore</button></td></tr>';
            }).join('') + '</tbody></table><div class="rv-mcards">' + rows.map(function (row) {
                const on = !!hiddenState.selected[row.id];
                return '<div class="rv-mcard' + (on ? ' sel' : '') + '"><div class="rv-between"><span class="rv-chips">'
                    + '<button type="button" class="rv-check' + (on ? ' on' : '') + '" data-pick="' + row.id + '"></button>'
                    + '<span class="rv-item">' + esc(row.title) + '</span>'
                    + '<span class="rv-src ' + Review.sourceClass(row.from || row.authority) + '">' + esc(row.from || Review.sourceName(row.authority)) + '</span></span>'
                    + '<button type="button" class="g-btn" data-restore="' + row.id + '">' + icon('rotate-ccw') + ' Restore</button></div>'
                    + '<div class="rv-muted">' + esc(dayOf(row.started_at)) + ', ' + esc(when(row.started_at, row.ended_at))
                    + (row.minutes != null ? ', ' + Math.round(row.minutes) + ' min' : '')
                    + (row.distance_m ? ', ' + esc(miles(row.distance_m)) : '') + '</div>'
                    + '<div class="rv-muted">Kept instead: ' + esc(row.kept_title) + ', ' + esc(row.kept_from || Review.sourceName(row.kept_authority)) + '</div></div>';
            }).join('') + '</div>';
    }

    function runsTable(runs) {
        return '<table class="rv-table rv-desk"><thead><tr><th>Run</th><th>When</th><th>Started by</th><th class="num">Hidden</th><th class="num">Restored since</th><th></th></tr></thead><tbody>'
            + runs.map(function (run) {
                return '<tr><td><span class="rv-item">' + esc(run.run) + '</span></td><td>' + esc(stampLabel(run.started_at)) + '</td>'
                    + '<td>' + esc(actorLabel(run.actor)) + '</td><td class="num">' + (run.hidden || 0) + '</td><td class="num">' + (run.restored || 0) + '</td>'
                    + '<td><button type="button" class="g-btn" data-restore-run="' + esc(run.run) + '"' + ((run.hidden || 0) ? '' : ' disabled') + '>' + icon('rotate-ccw') + ' Restore run</button></td></tr>';
            }).join('') + '</tbody></table><div class="rv-mcards">' + runs.map(function (run) {
                return '<div class="rv-mcard"><div class="rv-between"><span class="rv-item">' + esc(stampLabel(run.started_at) || 'Run') + '</span>'
                    + '<button type="button" class="g-btn" data-restore-run="' + esc(run.run) + '"' + ((run.hidden || 0) ? '' : ' disabled') + '>' + icon('rotate-ccw') + ' Restore run</button></div>'
                    + '<div class="rv-muted">' + esc(actorLabel(run.actor)) + ', ' + Review.count(run.hidden || 0, 'hidden workout') + '</div></div>';
            }).join('') + '</div>';
    }

    function stampLabel(value) {
        if (!value) return '';
        const at = new Date(String(value).replace(' ', 'T') + (String(value).indexOf('Z') === -1 && String(value).indexOf('+') === -1 ? 'Z' : ''));
        if (Number.isNaN(at.getTime())) return String(value);
        return at.toLocaleString([], { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' });
    }

    function actorLabel(actor) {
        if (actor === 'system') return 'Auto-dedupe after sync';
        if (!actor) return '';
        return actor;
    }

    function fillHiddenFilters(rows, runs) {
        const sources = [];
        rows.forEach(function (row) {
            if (hiddenState.sources.indexOf(row.authority) === -1) hiddenState.sources.push(row.authority);
        });
        hiddenState.sources.forEach(function (name) {
            if (sources.indexOf(name) === -1) sources.push(name);
        });
        const sourceBox = document.getElementById('hidden-source');
        const runBox = document.getElementById('hidden-run');
        if (sourceBox) {
            sourceBox.innerHTML = '<button type="button" data-source="" class="' + (hiddenState.source === '' ? 'on' : '') + '">All sources</button>'
                + sources.map((name) => '<button type="button" data-source="' + esc(name) + '" class="' + (hiddenState.source === name ? 'on' : '') + '">' + esc(Review.sourceName(name)) + '</button>').join('');
        }
        if (runBox) {
            runBox.innerHTML = '<button type="button" data-run="" class="' + (hiddenState.run === '' ? 'on' : '') + '">All runs</button>'
                + runs.map((run) => '<button type="button" data-run="' + esc(run.run) + '" class="' + (hiddenState.run === run.run ? 'on' : '') + '">' + esc(stampLabel(run.started_at) || 'Run') + '</button>').join('');
        }
    }

    function bindHidden(data) {
        hidRoot.onclick = function (event) {
            const pick = event.target.closest('[data-pick]');
            if (pick) {
                hiddenState.selected[pick.dataset.pick] = !hiddenState.selected[pick.dataset.pick];
                paintHidden(data);
                return;
            }
            const one = event.target.closest('[data-restore]');
            if (one) {
                api.post('/health/workouts/restore', { id: Number(one.dataset.restore) }).then(loadHidden).catch(showError);
                return;
            }
            const run = event.target.closest('[data-restore-run]');
            if (run) {
                api.post('/health/workouts/restore', { run: run.dataset.restoreRun }).then(loadHidden).catch(showError);
            }
        };
        const selectedBtn = document.getElementById('restore-selected');
        if (selectedBtn) {
            selectedBtn.onclick = function () {
                const ids = Object.keys(hiddenState.selected).filter((id) => hiddenState.selected[id]).map(Number);
                api.post('/health/workouts/restore', { ids: ids }).then(function () {
                    hiddenState.selected = {};
                    loadHidden();
                }).catch(showError);
            };
        }
        const runBtn = document.getElementById('restore-run');
        if (runBtn && data.last_run) {
            runBtn.onclick = function () {
                api.post('/health/workouts/restore', { run: data.last_run.run }).then(loadHidden).catch(showError);
            };
        }
        const sourceBox = document.getElementById('hidden-source');
        if (sourceBox) sourceBox.onclick = function (event) {
            const button = event.target.closest('button[data-source]');
            if (!button) return;
            hiddenState.source = button.dataset.source;
            hiddenState.page = 0;
            loadHidden();
        };
        const runBox = document.getElementById('hidden-run');
        if (runBox) runBox.onclick = function (event) {
            const button = event.target.closest('button[data-run]');
            if (!button) return;
            hiddenState.run = button.dataset.run;
            hiddenState.page = 0;
            loadHidden();
        };
        const prev = document.getElementById('hidden-prev');
        const next = document.getElementById('hidden-next');
        if (prev) prev.onclick = function () { hiddenState.page -= 1; paintHidden(data); };
        if (next) next.onclick = function () { hiddenState.page += 1; paintHidden(data); };
    }

    const settingsForm = document.getElementById('health-dedupe-settings');
    if (settingsForm) {
        document.querySelectorAll('[data-glass-settings], .g-settings-open').forEach(function (button) {
            button.addEventListener('click', function () {
                const drawer = document.getElementById('health-settings');
                if (drawer) drawer.hidden = false;
            });
        });
        const close = document.getElementById('health-settings-close');
        if (close) close.addEventListener('click', function () { document.getElementById('health-settings').hidden = true; });
        settingsForm.addEventListener('submit', function (event) {
            event.preventDefault();
            Promise.all([
                api.post('/health/display', {
                    units: document.getElementById('health-set-units').value,
                    water_unit: document.getElementById('health-set-water-unit').value,
                }),
                api.post('/health/workouts/dedupe-settings', { auto: document.getElementById('health-set-dedupe').checked }),
            ]).then(function () {
                document.getElementById('health-settings').hidden = true;
            }).catch(showError);
        });
    }
    const applyCancel = document.getElementById('apply-cancel');
    if (applyCancel) applyCancel.onclick = function () { document.getElementById('dedupe-apply-modal').hidden = true; };
    const applyGo = document.getElementById('apply-go');
    if (applyGo) applyGo.onclick = applyDupes;

    function refreshHealth() {
        if (dupRoot) loadDupes(true);
        if (hidRoot) loadHidden(true);
    }
    let healthTimer = null;
    function refreshHealthSoon() {
        clearTimeout(healthTimer);
        healthTimer = setTimeout(refreshHealth, 250);
    }
    window.addEventListener('lifedash:poll', refreshHealthSoon);
    window.addEventListener('lifedash:event', function (event) {
        const table = event.detail && event.detail.table;
        if (table === 'health_workouts' || table === 'health_points') refreshHealthSoon();
    });

    if (dupRoot) loadDupes();
    if (hidRoot) loadHidden();
})();
