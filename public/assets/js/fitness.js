'use strict';

(function () {
    const LOG_TEXT = ['session_type', 'session_done', 'floor_day', 'top_set', 'bedtime_hit', 'notes'];
    const LOG_NUM = ['zone2_min', 'mobility_min', 'protein_g', 'steps', 'sleep_hours', 'readiness_1to5', 'recovery_pct', 'hrv_ms', 'rhr_bpm', 'weight'];

    const FitnessPage = {
        splitList(value) {
            return String(value || '').split(',').map((part) => part.trim()).filter(Boolean);
        },
        weekLabel(day) {
            if (day <= 7) return 'Week 1';
            if (day <= 14) return 'Week 2';
            if (day <= 21) return 'Week 3';
            if (day <= 28) return 'Week 4';
            return 'Results';
        },
        squareClass(square) {
            if (square === 'green') return 'fitness-square is-green';
            if (square === 'yellow') return 'fitness-square is-yellow';
            return 'fitness-square';
        },
        fillLog(form, day) {
            const row = day || {};
            form.move.value = row.move || 'unknown';
            form.fuel.value = row.fuel || 'unknown';
            form.recover.value = row.recover || 'unknown';
            LOG_TEXT.forEach((key) => {
                form[key].value = row[key] == null ? '' : String(row[key]);
            });
            LOG_NUM.forEach((key) => {
                form[key].value = row[key] == null ? '' : String(row[key]);
            });
        },
        logPayload(form, saved) {
            const prior = saved || {};
            const body = {
                date: form.date.value,
                move: form.move.value,
                fuel: form.fuel.value,
                recover: form.recover.value,
            };
            LOG_TEXT.forEach((key) => {
                const next = form[key].value;
                if (next !== '') {
                    body[key] = next;
                } else if (prior[key] != null && prior[key] !== '') {
                    body[key] = null;
                }
            });
            LOG_NUM.forEach((key) => {
                const next = form[key].value;
                if (next !== '') {
                    body[key] = Number(next);
                } else if (prior[key] != null && prior[key] !== '') {
                    body[key] = null;
                }
            });
            return body;
        },
        provenanceLines(provenance) {
            const src = provenance || {};
            return Object.keys(src).map((key) => key + ': ' + src[key]);
        },
    };
    window.FitnessPage = FitnessPage;

    const root = document.getElementById('fitness-app');
    if (!root || !window.LD) return;

    const errorEl = document.getElementById('fitness-error');
    const dialog = document.getElementById('fitness-error-dialog');
    const dialogText = document.getElementById('fitness-error-text');
    let savedDay = {};
    let logDirty = false;
    let profileDirty = false;
    let programDays = [];

    function showError(message) {
        const text = message || 'Something went wrong.';
        if (errorEl) {
            errorEl.textContent = text;
            errorEl.classList.remove('hidden');
        }
        if (dialog && dialogText) {
            dialogText.textContent = text;
            dialog.hidden = false;
            dialog.classList.remove('hidden');
        }
        if (window.DashboardToast) window.DashboardToast.show(text, 'error');
    }

    function clearError() {
        if (errorEl) {
            errorEl.textContent = '';
            errorEl.classList.add('hidden');
        }
        if (dialog) {
            dialog.hidden = true;
            dialog.classList.add('hidden');
        }
    }

    if (dialog) {
        dialog.querySelectorAll('[data-fitness-dismiss]').forEach((btn) => {
            btn.addEventListener('click', clearError);
        });
    }

    function toastOk(message) {
        if (window.DashboardToast) window.DashboardToast.show(message, 'ok');
    }

    function numOrNull(value) {
        return value === '' ? null : Number(value);
    }

    function renderToday(today) {
        const el = document.getElementById('fitness-today');
        const session = today.session || {};
        const daily = today.daily3 || {};
        el.innerHTML = '<p class="platform-kicker">Today</p>'
            + '<p class="platform-score">' + LD.esc(today.challenge_day ? ('Day ' + today.challenge_day) : 'No cycle') + '</p>'
            + '<p>' + LD.esc(session.session_text || 'Save a profile with a Day 1 date to start a cycle.') + '</p>'
            + '<p class="platform-meta">Floor: ' + LD.esc(today.floor || '10 minute walk') + '</p>'
            + '<p class="platform-meta">Focus: ' + LD.esc(today.focus || '') + '</p>'
            + '<p class="platform-meta">Daily 3: move ' + LD.esc(daily.move || 'unknown')
            + ', fuel ' + LD.esc(daily.fuel || 'unknown')
            + ', recover ' + LD.esc(daily.recover || 'unknown') + '</p>'
            + '<p class="platform-meta">Readiness: ' + LD.esc(today.readiness == null ? '—' : String(today.readiness)) + '</p>'
            + (today.milestone ? '<p class="platform-meta">Milestone day</p>' : '');
    }

    function renderGrid(grid) {
        const el = document.getElementById('fitness-grid');
        const rows = grid.rows || [];
        let html = '<p class="platform-kicker">Grid</p>'
            + '<p class="platform-meta">Streak ' + LD.esc(String(grid.streak || 0))
            + (grid.warning ? ' · one blank day is a warning' : '') + '</p>';
        rows.forEach((row) => {
            html += '<div class="fitness-grid">';
            row.forEach((cell) => {
                html += '<span class="' + FitnessPage.squareClass(cell.square) + '" title="'
                    + LD.esc((cell.date || '') + ' ' + (cell.square || 'blank')) + '"></span>';
            });
            html += '</div>';
        });
        el.innerHTML = html;
    }

    function renderProgram(program) {
        const el = document.getElementById('fitness-program');
        programDays = program.days || [];
        let html = '<p class="platform-kicker">Program</p>';
        let week = '';
        programDays.forEach((day) => {
            const label = FitnessPage.weekLabel(day.day);
            if (label !== week) {
                week = label;
                html += '<p class="fitness-week platform-meta">' + LD.esc(label) + '</p>';
            }
            html += '<button type="button" class="platform-row fitness-day-pick" data-day="' + LD.esc(String(day.day)) + '"><span>Day '
                + LD.esc(String(day.day)) + ' · ' + LD.esc(day.session_type) + '</span><span>'
                + LD.esc(day.session_text) + '</span></button>';
        });
        html += '<p class="platform-kicker">Change log</p>';
        (program.changes || []).forEach((change) => {
            html += '<p class="fitness-change">' + LD.esc(change.changed_on + ': ' + change.reason) + '</p>';
        });
        if (!(program.changes || []).length) {
            html += '<p class="platform-meta">No edits yet.</p>';
        }
        el.innerHTML = html;
        el.querySelectorAll('[data-day]').forEach((btn) => {
            btn.addEventListener('click', () => fillProgramDay(Number(btn.getAttribute('data-day'))));
        });
    }

    function fillProgramDay(dayNum) {
        const form = document.getElementById('fitness-program-form');
        const day = programDays.find((row) => Number(row.day) === dayNum);
        if (!form || !day) return;
        form.day.value = String(day.day);
        form.session_type.value = day.session_type || 'walk';
        form.session_text.value = day.session_text || '';
        form.floor_text.value = day.floor_text || '10 minute walk';
        form.focus_text.value = day.focus_text || '';
    }

    function renderBenchmarks(data) {
        const el = document.getElementById('fitness-benchmarks');
        const cmp = data.comparison;
        let html = '<p class="platform-kicker">Benchmarks</p>';
        html += '<p class="platform-meta">Day 1 vs Day 29</p>';
        if (!cmp) {
            html += '<p class="platform-meta">Save both tests to compare.</p>';
        } else {
            ['pushups', 'sit_to_stand', 'plank_sec', 'mile_avg_hr'].forEach((key) => {
                const row = cmp[key] || {};
                html += '<div class="platform-row"><span>' + LD.esc(key) + '</span><span>'
                    + LD.esc(String(row.day1 ?? '—')) + ' → ' + LD.esc(String(row.day29 ?? '—')) + '</span></div>';
            });
        }
        el.innerHTML = html;
    }

    function renderTrends(trends) {
        const el = document.getElementById('fitness-trends');
        let html = '<p class="platform-kicker">Trends</p>';
        ['sleep', 'hrv', 'resting_hr', 'readiness', 'weight', 'protein', 'steps', 'sessions', 'zone2_min'].forEach((key) => {
            const row = trends[key] || {};
            const avg28 = row.avg_7_only ? '7-day only' : (row.avg_28 == null ? '—' : row.avg_28);
            html += '<div class="platform-row"><span>' + LD.esc(key) + '</span><span>7d '
                + LD.esc(row.avg_7 == null ? '—' : String(row.avg_7))
                + ' · 28d ' + LD.esc(String(avg28))
                + ' · ' + LD.esc(row.direction || '—') + '</span></div>';
        });
        el.innerHTML = html;
    }

    function renderFlags(data) {
        const el = document.getElementById('fitness-flags');
        let html = '<p class="platform-kicker">Coach flags</p>';
        (data.flags || []).forEach((flag) => {
            html += '<p class="fitness-change">' + LD.esc(flag.day + ' ' + flag.slot + ' ' + flag.status + ' · ' + flag.topic + ': ' + flag.gist) + '</p>';
        });
        if (!(data.flags || []).length) {
            html += '<p class="platform-meta">No flags yet.</p>';
        }
        el.innerHTML = html;
    }

    function renderProvenance(day) {
        const el = document.getElementById('fitness-provenance');
        const lines = FitnessPage.provenanceLines(day && day.provenance);
        el.innerHTML = '<p class="platform-kicker">Sources</p>'
            + (lines.length
                ? lines.map((line) => '<p class="platform-meta">' + LD.esc(line) + '</p>').join('')
                : '<p class="platform-meta">No prefilled values yet.</p>');
    }

    function fillProfile(profile) {
        const form = document.getElementById('fitness-profile-form');
        form.goals.value = (profile.goals || []).join(', ');
        form.experience.value = profile.experience || '';
        form.equipment.value = (profile.equipment || []).join(', ');
        form.days_per_week.value = profile.days_per_week || '';
        form.session_min.value = profile.session_min || '';
        form.preferred_time.value = profile.preferred_time || '';
        form.units.value = profile.units || 'lb';
        form.height.value = profile.height || '';
        form.weight.value = profile.weight || '';
        form.restrictions.value = ((profile.food || {}).restrictions || []).join(', ');
        form.prep_day.value = (profile.food || {}).prep_day || '';
        form.protein_mode.value = (profile.food || {}).protein_mode || '';
        form.protein_target_g.value = (profile.food || {}).protein_target_g || '';
        form.grocery_budget.value = (profile.budget || {}).amount || '';
        form.wearable.value = profile.wearable || '';
        form.bedtime.value = profile.bedtime || '';
        form.wake.value = profile.wake || '';
        form.morning_messages.value = profile.morning_messages || 'on_change';
        form.start_date.value = profile.start_date || '';
        form.limits.value = (profile.limits || []).join(', ');
        form.safety_screen.value = profile.safety_screen || '';
    }

    async function loadDay(date) {
        const form = document.getElementById('fitness-log-form');
        if (!form.date.value) form.date.value = date;
        const want = form.date.value || date;
        const packed = await LD.api.get('/fitness/days?from=' + encodeURIComponent(want) + '&to=' + encodeURIComponent(want));
        savedDay = (packed.days && packed.days[0]) || { date: want };
        if (!logDirty) {
            FitnessPage.fillLog(form, savedDay);
            form.date.value = want;
        }
        renderProvenance(savedDay);
    }

    async function load(keepForms) {
        clearError();
        try {
            const [today, grid, program, benchmarks, trends, profile, flags] = await Promise.all([
                LD.api.get('/fitness/today'),
                LD.api.get('/fitness/grid'),
                LD.api.get('/fitness/program'),
                LD.api.get('/fitness/benchmarks'),
                LD.api.get('/fitness/trends'),
                LD.api.get('/fitness/profile'),
                LD.api.get('/fitness/flags'),
            ]);
            renderToday(today);
            renderGrid(grid);
            renderProgram(program);
            renderBenchmarks(benchmarks);
            renderTrends(trends);
            renderFlags(flags);
            if (!keepForms || !profileDirty) {
                fillProfile(profile.profile || {});
                profileDirty = false;
            }
            const logForm = document.getElementById('fitness-log-form');
            if (!logForm.date.value) logForm.date.value = today.date;
            if (!keepForms || !logDirty) {
                logDirty = false;
                await loadDay(today.date);
            }
            const flagForm = document.getElementById('fitness-flag-form');
            if (!flagForm.date.value) flagForm.date.value = today.date;
            if (programDays[0]) fillProgramDay(Number(document.getElementById('fitness-program-form').day.value || 1));
        } catch (err) {
            showError(err.message);
        }
    }

    document.getElementById('fitness-log-form').addEventListener('input', () => { logDirty = true; });
    document.getElementById('fitness-profile-form').addEventListener('input', () => { profileDirty = true; });
    document.getElementById('fitness-log-form').date.addEventListener('change', async () => {
        logDirty = false;
        try {
            await loadDay(document.getElementById('fitness-log-form').date.value);
        } catch (err) {
            showError(err.message);
        }
    });

    document.getElementById('fitness-profile-form').addEventListener('submit', async (event) => {
        event.preventDefault();
        const form = event.target;
        try {
            await LD.api.post('/fitness/profile', {
                goals: FitnessPage.splitList(form.goals.value).slice(0, 2),
                experience: form.experience.value || null,
                equipment: FitnessPage.splitList(form.equipment.value),
                days_per_week: form.days_per_week.value ? Number(form.days_per_week.value) : null,
                session_min: form.session_min.value ? Number(form.session_min.value) : null,
                preferred_time: form.preferred_time.value || null,
                units: form.units.value,
                height: form.height.value ? Number(form.height.value) : null,
                weight: form.weight.value ? Number(form.weight.value) : null,
                food: {
                    restrictions: FitnessPage.splitList(form.restrictions.value),
                    prep_day: form.prep_day.value || null,
                    protein_mode: form.protein_mode.value || null,
                    protein_target_g: form.protein_target_g.value ? Number(form.protein_target_g.value) : null,
                },
                grocery_budget: form.grocery_budget.value ? Number(form.grocery_budget.value) : null,
                wearable: form.wearable.value || null,
                bedtime: form.bedtime.value || null,
                wake: form.wake.value || null,
                morning_messages: form.morning_messages.value,
                start_date: form.start_date.value || null,
                limits: FitnessPage.splitList(form.limits.value),
                safety_screen: form.safety_screen.value || null,
            });
            toastOk('Profile saved.');
            profileDirty = false;
            await load();
        } catch (err) {
            showError(err.message);
        }
    });

    document.getElementById('fitness-log-form').addEventListener('submit', async (event) => {
        event.preventDefault();
        const form = event.target;
        try {
            await LD.api.post('/fitness/log', FitnessPage.logPayload(form, savedDay));
            toastOk('Day saved.');
            logDirty = false;
            await load();
        } catch (err) {
            showError(err.message);
        }
    });

    document.getElementById('fitness-program-form').addEventListener('submit', async (event) => {
        event.preventDefault();
        const form = event.target;
        try {
            await LD.api.post('/fitness/program/change', {
                reason: form.reason.value,
                days: [{
                    day: Number(form.day.value),
                    session_type: form.session_type.value,
                    session_text: form.session_text.value,
                    floor_text: form.floor_text.value,
                    focus_text: form.focus_text.value,
                }],
            });
            toastOk('Program updated.');
            await load();
        } catch (err) {
            showError(err.message);
        }
    });

    document.getElementById('fitness-cycle-form').addEventListener('submit', async (event) => {
        event.preventDefault();
        const form = event.target;
        try {
            await LD.api.post('/fitness/program/cycle', { start_date: form.start_date.value });
            toastOk('Cycle started.');
            await load();
        } catch (err) {
            showError(err.message);
        }
    });

    document.getElementById('fitness-benchmark-form').addEventListener('submit', async (event) => {
        event.preventDefault();
        const form = event.target;
        try {
            await LD.api.post('/fitness/benchmarks', {
                which: form.which.value,
                date: form.date.value || null,
                pushups: numOrNull(form.pushups.value),
                pushup_version: form.pushup_version.value || null,
                sit_to_stand: numOrNull(form.sit_to_stand.value),
                plank_sec: numOrNull(form.plank_sec.value),
                mile_time: form.mile_time.value || null,
                mile_avg_hr: numOrNull(form.mile_avg_hr.value),
                lift_name: form.lift_name.value || null,
                lift_load: numOrNull(form.lift_load.value),
                lift_reps: numOrNull(form.lift_reps.value),
            });
            toastOk('Benchmark saved.');
            await load();
        } catch (err) {
            showError(err.message);
        }
    });

    document.getElementById('fitness-flag-form').addEventListener('submit', async (event) => {
        event.preventDefault();
        const form = event.target;
        try {
            await LD.api.post('/fitness/flags', {
                date: form.date.value,
                slot: form.slot.value,
                topic: form.topic.value,
                status: form.status.value,
                gist: form.gist.value,
            });
            toastOk('Flag saved.');
            await load();
        } catch (err) {
            showError(err.message);
        }
    });

    document.getElementById('fitness-topic-form').addEventListener('submit', async (event) => {
        event.preventDefault();
        const form = event.target;
        try {
            const data = await LD.api.get('/fitness/flags?recent_topic=' + encodeURIComponent(form.recent_topic.value)
                + '&days=' + encodeURIComponent(form.days.value || '3'));
            const sent = data.recent && data.recent.sent;
            document.getElementById('fitness-topic-result').textContent = sent
                ? 'That topic was sent in the last ' + (data.recent.days || 3) + ' days.'
                : 'That topic was not sent in the last ' + ((data.recent && data.recent.days) || 3) + ' days.';
        } catch (err) {
            showError(err.message);
        }
    });

    document.getElementById('fitness-workout-form').addEventListener('submit', async (event) => {
        event.preventDefault();
        const form = event.target;
        const action = (event.submitter && event.submitter.value) || 'check';
        const id = form.workout_id.value;
        try {
            const data = action === 'mark'
                ? await LD.api.post('/fitness/workouts/seen', { workout_id: id })
                : await LD.api.get('/fitness/workouts/seen?workout_id=' + encodeURIComponent(id));
            document.getElementById('fitness-workout-result').textContent = data.seen
                ? 'That workout is already handled.'
                : 'That workout is not handled yet.';
            if (action === 'mark') toastOk('Workout marked handled.');
        } catch (err) {
            showError(err.message);
        }
    });

    function fitnessTable(table) {
        return String(table || '').indexOf('fitness_') === 0;
    }

    window.addEventListener('lifedash:event', (event) => {
        if (fitnessTable(event.detail && event.detail.table)) load(true);
    });
    window.addEventListener('lifedash:poll', () => { load(true); });
    window.addEventListener('lifedash:resync', () => { load(true); });

    load();
})();
