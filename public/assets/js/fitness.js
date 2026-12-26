'use strict';

(function () {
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
    };
    window.FitnessPage = FitnessPage;

    const root = document.getElementById('fitness-app');
    if (!root || !window.LD) return;

    const errorEl = document.getElementById('fitness-error');
    const dialog = document.getElementById('fitness-error-dialog');
    const dialogText = document.getElementById('fitness-error-text');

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
        const days = program.days || [];
        let html = '<p class="platform-kicker">Program</p>';
        let week = '';
        days.forEach((day) => {
            const label = FitnessPage.weekLabel(day.day);
            if (label !== week) {
                week = label;
                html += '<p class="fitness-week platform-meta">' + LD.esc(label) + '</p>';
            }
            html += '<div class="platform-row"><span>Day ' + LD.esc(String(day.day)) + ' · '
                + LD.esc(day.session_type) + '</span><span>' + LD.esc(day.session_text) + '</span></div>';
        });
        html += '<p class="platform-kicker">Change log</p>';
        (program.changes || []).forEach((change) => {
            html += '<p class="fitness-change">' + LD.esc(change.changed_on + ': ' + change.reason) + '</p>';
        });
        if (!(program.changes || []).length) {
            html += '<p class="platform-meta">No edits yet.</p>';
        }
        el.innerHTML = html;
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

    function fillLog(daily) {
        const form = document.getElementById('fitness-log-form');
        form.move.value = daily.move || 'unknown';
        form.fuel.value = daily.fuel || 'unknown';
        form.recover.value = daily.recover || 'unknown';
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

    async function load() {
        clearError();
        try {
            const [today, grid, program, benchmarks, trends, profile] = await Promise.all([
                LD.api.get('/fitness/today'),
                LD.api.get('/fitness/grid'),
                LD.api.get('/fitness/program'),
                LD.api.get('/fitness/benchmarks'),
                LD.api.get('/fitness/trends'),
                LD.api.get('/fitness/profile'),
            ]);
            renderToday(today);
            renderGrid(grid);
            renderProgram(program);
            renderBenchmarks(benchmarks);
            renderTrends(trends);
            fillProfile(profile.profile || {});
            fillLog(today.daily3 || {});
        } catch (err) {
            showError(err.message);
        }
    }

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
            await load();
        } catch (err) {
            showError(err.message);
        }
    });

    document.getElementById('fitness-log-form').addEventListener('submit', async (event) => {
        event.preventDefault();
        const form = event.target;
        try {
            await LD.api.post('/fitness/log', {
                move: form.move.value,
                fuel: form.fuel.value,
                recover: form.recover.value,
                protein_g: form.protein_g.value ? Number(form.protein_g.value) : null,
                notes: form.notes.value || null,
            });
            toastOk('Day saved.');
            await load();
        } catch (err) {
            showError(err.message);
        }
    });

    load();
})();
