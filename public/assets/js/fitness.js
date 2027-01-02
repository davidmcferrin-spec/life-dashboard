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
        sameValue(left, right) {
            if ((left == null || left === '') && (right == null || right === '')) return true;
            if (left !== '' && right !== '' && !Number.isNaN(Number(left)) && !Number.isNaN(Number(right))) {
                return Number(left) === Number(right);
            }
            return String(left) === String(right);
        },
        changedField(next, prior, numeric) {
            if (next !== '') {
                if (this.sameValue(next, prior)) return undefined;
                return numeric ? Number(next) : next;
            }
            if (prior != null && prior !== '') return null;
            return undefined;
        },
        logPayload(form, saved) {
            const prior = saved || {};
            const body = { date: form.date.value };
            ['move', 'fuel', 'recover'].forEach((key) => {
                const next = this.changedField(form[key].value, prior[key] || 'unknown', false);
                if (next !== undefined) body[key] = next;
            });
            LOG_TEXT.forEach((key) => {
                const next = this.changedField(form[key].value, prior[key], false);
                if (next !== undefined) body[key] = next;
            });
            LOG_NUM.forEach((key) => {
                const next = this.changedField(form[key].value, prior[key], true);
                if (next !== undefined) body[key] = next;
            });
            return body;
        },
        fillBenchmark(form, row) {
            const saved = row || {};
            form.date.value = saved.date || '';
            form.pushups.value = saved.pushups == null ? '' : String(saved.pushups);
            form.pushup_version.value = saved.pushup_version || '';
            form.sit_to_stand.value = saved.sit_to_stand == null ? '' : String(saved.sit_to_stand);
            form.plank_sec.value = saved.plank_sec == null ? '' : String(saved.plank_sec);
            form.mile_time.value = saved.mile_time || '';
            form.mile_avg_hr.value = saved.mile_avg_hr == null ? '' : String(saved.mile_avg_hr);
            const lift = saved.lift || {};
            form.lift_name.value = saved.lift_name || lift.name || '';
            form.lift_load.value = saved.lift_load == null ? (lift.load == null ? '' : String(lift.load)) : String(saved.lift_load);
            form.lift_reps.value = saved.lift_reps == null ? (lift.reps == null ? '' : String(lift.reps)) : String(saved.lift_reps);
        },
        benchmarkPayload(form, saved) {
            const prior = saved || {};
            const lift = prior.lift || {};
            const body = { which: form.which.value };
            const fields = {
                date: [form.date.value, prior.date, false],
                pushups: [form.pushups.value, prior.pushups, true],
                pushup_version: [form.pushup_version.value, prior.pushup_version, false],
                sit_to_stand: [form.sit_to_stand.value, prior.sit_to_stand, true],
                plank_sec: [form.plank_sec.value, prior.plank_sec, true],
                mile_time: [form.mile_time.value, prior.mile_time, false],
                mile_avg_hr: [form.mile_avg_hr.value, prior.mile_avg_hr, true],
                lift_name: [form.lift_name.value, prior.lift_name || lift.name, false],
                lift_load: [form.lift_load.value, prior.lift_load == null ? lift.load : prior.lift_load, true],
                lift_reps: [form.lift_reps.value, prior.lift_reps == null ? lift.reps : prior.lift_reps, true],
            };
            Object.keys(fields).forEach((key) => {
                const next = this.changedField(fields[key][0], fields[key][1], fields[key][2]);
                if (next !== undefined) body[key] = next;
            });
            return body;
        },
        skipFill(keepForms, dirty) {
            return Boolean(keepForms && dirty);
        },
        names: { sleep_hours: 'Sleep', hrv_ms: 'HRV', rhr_bpm: 'Resting heart rate', steps: 'Steps', weight: 'Weight', protein_g: 'Protein' },
        /** The day's numbers Health holds, each with the app it came from. */
        numbers(day, units, proteinTarget) {
            const log = day || {};
            const from = log.sources || {};
            const end = { sleep_hours: ' h', hrv_ms: ' ms', rhr_bpm: ' bpm', steps: '', weight: ' ' + (units || 'lb'), protein_g: ' g' };
            return Object.keys(this.names).filter((key) => log[key] !== null && log[key] !== undefined && log[key] !== '').map((key) => ({
                label: this.names[key],
                value: Number(log[key]).toLocaleString('en-US', { maximumFractionDigits: 1 })
                    + (key === 'protein_g' && proteinTarget ? ' of ' + proteinTarget : '') + end[key],
                from: from[key] || '',
            }));
        },
        sourceLines(day) {
            const from = (day && day.sources) || {};
            return Object.keys(this.names).filter((key) => from[key]).map((key) => this.names[key] + ': ' + from[key]);
        },
    };
    window.FitnessPage = FitnessPage;

    const root = document.getElementById('fitness-app');
    if (!root || !window.LD) return;

    const errorEl = document.getElementById('fitness-error');
    let savedDay = {};
    let savedBenchmarks = { day1: null, day29: null };
    let logDirty = false;
    let profileDirty = false;
    let programDirty = false;
    let benchmarkDirty = false;
    let flagDirty = false;
    let cycleDirty = false;
    let programDays = [];

    function showError(err) {
        window.GlassShell.fail(errorEl, err);
    }

    function clearError() {
        errorEl.textContent = '';
        errorEl.classList.add('hidden');
    }

    function word(value) {
        const text = String(value || '').replace(/_/g, ' ');
        return text.charAt(0).toUpperCase() + text.slice(1);
    }

    function row(label, value) {
        return '<div class="g-row"><div>' + LD.esc(label) + '</div><span class="end">' + LD.esc(value) + '</span></div>';
    }

    /** A save closes its form and says so. */
    function toastOk(message) {
        document.querySelectorAll('.g-form-modal:not(.hidden)').forEach(function (modal) {
            const line = modal.querySelector('.g-form-error');
            if (line) line.hidden = true;
            window.GlassShell.closeModal(modal.id);
        });
        window.GlassShell.banner(message, 'ok');
    }

    function renderToday(today) {
        const el = document.getElementById('fitness-today');
        const session = today.session || {};
        const daily = today.daily3 || {};
        const tone = { yes: ' ok', no: ' bad' };
        const numbers = FitnessPage.numbers(today.log, today.units, today.protein_target_g);
        const list = !numbers.length ? '' : '<h3 class="g-sub">Numbers</h3><div class="g-home-list">' + numbers.map((one) =>
            '<div class="g-row"><div>' + LD.esc(one.label) + (one.from ? '<small>' + LD.esc(one.from) + '</small>' : '') + '</div><span class="end">' + LD.esc(one.value) + '</span></div>').join('') + '</div>';
        if (!today.challenge_day) {
            el.innerHTML = '<div class="g-empty">No cycle is running. Pick a start date to get a 30-day plan.<br><button type="button" class="g-btn" data-modal-open="fitness-cycle-modal">Start a cycle</button></div>' + list;
            return;
        }
        el.innerHTML = '<p class="g-big">Day ' + LD.esc(today.challenge_day) + '</p>'
            + '<p>' + LD.esc(session.session_text || 'Nothing planned.') + '</p>'
            + '<p class="g-cap">At least: ' + LD.esc(today.floor || '10 minute walk') + (today.focus ? '. Focus: ' + LD.esc(today.focus) : '') + '</p>'
            + '<div class="g-actions">' + ['move', 'fuel', 'recover'].map((key) => '<span class="g-chip' + (tone[daily[key]] || '') + '">' + word(key) + ': '
                + LD.esc({ yes: 'done', no: 'missed' }[daily[key]] || 'not logged') + '</span>').join('')
            + (today.readiness == null ? '' : '<span class="g-chip info">Readiness ' + LD.esc(today.readiness) + '</span>')
            + (today.milestone ? '<span class="g-chip info">Milestone day</span>' : '') + '</div>' + list;
    }

    function renderGrid(grid) {
        const el = document.getElementById('fitness-grid');
        const rows = grid.rows || [];
        let html = '<p class="g-cap">' + LD.esc(String(grid.streak || 0)) + (Number(grid.streak) === 1 ? ' day' : ' days') + ' in a row'
            + (grid.warning ? '. Yesterday is blank, so log today to keep it.' : '') + '</p>';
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

    function sessionName(type) {
        return type === 'zone2' ? 'Zone 2' : word(type);
    }

    function renderProgram(program) {
        const el = document.getElementById('fitness-program');
        programDays = program.days || [];
        let html = '';
        let week = '';
        programDays.forEach((day) => {
            const label = FitnessPage.weekLabel(day.day);
            if (label !== week) {
                week = label;
                html += '<p class="fitness-week platform-meta">' + LD.esc(label) + '</p>';
            }
            html += '<button type="button" class="platform-row fitness-day-pick" data-day="' + LD.esc(String(day.day)) + '"><span>Day '
                + LD.esc(String(day.day)) + ', ' + LD.esc(sessionName(day.session_type)) + '</span><span>'
                + LD.esc(day.session_text) + '</span></button>';
        });
        html += '<h3 class="g-sub">Changes</h3>';
        (program.changes || []).forEach((change) => {
            html += '<p class="fitness-change">' + LD.esc(change.changed_on + ': ' + change.reason) + '</p>';
        });
        if (!(program.changes || []).length) {
            html += '<p class="platform-meta">No edits yet.</p>';
        }
        if (!programDays.length) html = '<p class="g-empty">Start a cycle to fill this in.</p>';
        el.innerHTML = html;
        el.querySelectorAll('[data-day]').forEach((btn) => {
            btn.addEventListener('click', () => {
                fillProgramDay(Number(btn.getAttribute('data-day')));
                window.GlassShell.openModal('fitness-program-modal');
            });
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
        programDirty = false;
    }

    function fillBenchmarkForm() {
        const form = document.getElementById('fitness-benchmark-form');
        FitnessPage.fillBenchmark(form, savedBenchmarks[form.which.value] || {});
        benchmarkDirty = false;
    }

    function renderBenchmarks(data) {
        const el = document.getElementById('fitness-benchmarks');
        const cmp = data.comparison;
        const names = { pushups: 'Pushups', sit_to_stand: 'Sit to stand in 60 s', plank_sec: 'Plank, seconds', mile_avg_hr: 'Mile average heart rate' };
        const html = !cmp ? '<p class="g-empty">Save both tests to compare them.</p>' : '<div class="g-home-list">' + Object.keys(names).map((key) => {
            const pair = cmp[key] || {};
            return row(names[key], (pair.day1 ?? '—') + ' then ' + (pair.day29 ?? '—'));
        }).join('') + '</div>';
        el.innerHTML = html;
    }

    function renderTrends(trends) {
        const el = document.getElementById('fitness-trends');
        const names = {
            sleep: 'Sleep', hrv: 'HRV', resting_hr: 'Resting heart rate', readiness: 'Readiness', weight: 'Weight',
            protein: 'Protein', steps: 'Steps', sessions: 'Sessions', zone2_min: 'Zone 2 minutes',
        };
        const known = Object.keys(names).filter((key) => trends[key] && trends[key].avg_7 != null);
        const html = !known.length ? '<p class="g-empty">Averages show here once a few days are logged.</p>' : '<div class="g-table-wrap"><table class="g-table"><thead><tr><th>Average</th><th>7 days</th><th>28 days</th><th>Trend</th></tr></thead><tbody>'
            + known.map((key) => {
                const item = trends[key];
                return '<tr><td>' + names[key] + ((item.from || []).length ? '<small>' + LD.esc(item.from.slice(0, 2).join(', ')) + '</small>' : '') + '</td><td>' + LD.esc(LD.fmt.number(item.avg_7)) + '</td><td>' + (item.avg_7_only || item.avg_28 == null ? '—' : LD.esc(LD.fmt.number(item.avg_28))) + '</td><td>' + LD.esc(word(item.direction) || '—') + '</td></tr>';
            }).join('') + '</tbody></table></div>';
        el.innerHTML = html;
    }

    function renderFlags(data) {
        const el = document.getElementById('fitness-flags');
        const html = '<div class="g-home-list">' + ((data.flags || []).map((flag) => '<div class="g-row"><div><b>' + LD.esc(flag.topic) + '</b><small>' + LD.esc(LD.fmt.monthDay(flag.day) + ', ' + flag.slot)
            + '</small><p class="g-row-note">' + LD.esc(flag.gist) + '</p></div><span class="g-chip' + (flag.status === 'held' ? ' warn' : '') + '">' + LD.esc(word(flag.status)) + '</span></div>').join('') || '<p class="g-empty">Nothing from the coach yet.</p>') + '</div>';
        el.innerHTML = html;
    }

    function renderProvenance(day) {
        const el = document.getElementById('fitness-provenance');
        const lines = FitnessPage.sourceLines(day);
        el.innerHTML = '<h3 class="g-sub">Where the filled-in values came from</h3>'
            + (lines.length
                ? lines.map((line) => '<p class="platform-meta">' + LD.esc(line) + '</p>').join('')
                : '<p class="platform-meta">Nothing is filled in for this day yet.</p>');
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
            savedBenchmarks = { day1: benchmarks.day1, day29: benchmarks.day29 };
            renderTrends(trends);
            renderFlags(flags);
            if (!FitnessPage.skipFill(keepForms, profileDirty)) {
                fillProfile(profile.profile || {});
                profileDirty = false;
            }
            const logForm = document.getElementById('fitness-log-form');
            if (!logForm.date.value) logForm.date.value = today.date;
            if (!FitnessPage.skipFill(keepForms, logDirty)) {
                logDirty = false;
                await loadDay(today.date);
            }
            const flagForm = document.getElementById('fitness-flag-form');
            if (!FitnessPage.skipFill(keepForms, flagDirty) && !flagForm.date.value) {
                flagForm.date.value = today.date;
            }
            if (programDays[0] && !FitnessPage.skipFill(keepForms, programDirty)) {
                fillProgramDay(Number(document.getElementById('fitness-program-form').day.value || 1));
            }
            if (!FitnessPage.skipFill(keepForms, benchmarkDirty)) {
                fillBenchmarkForm();
            }
        } catch (err) {
            showError(err);
        }
    }

    document.getElementById('fitness-log-form').addEventListener('input', () => { logDirty = true; });
    document.getElementById('fitness-profile-form').addEventListener('input', () => { profileDirty = true; });
    document.getElementById('fitness-program-form').addEventListener('input', () => { programDirty = true; });
    document.getElementById('fitness-benchmark-form').addEventListener('input', () => { benchmarkDirty = true; });
    document.getElementById('fitness-flag-form').addEventListener('input', () => { flagDirty = true; });
    document.getElementById('fitness-cycle-form').addEventListener('input', () => { cycleDirty = true; });
    document.getElementById('fitness-benchmark-form').which.addEventListener('change', () => {
        fillBenchmarkForm();
    });
    document.getElementById('fitness-log-form').date.addEventListener('change', async () => {
        logDirty = false;
        try {
            await loadDay(document.getElementById('fitness-log-form').date.value);
        } catch (err) {
            showError(err);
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
            showError(err);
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
            showError(err);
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
            programDirty = false;
            await load();
        } catch (err) {
            showError(err);
        }
    });

    document.getElementById('fitness-cycle-form').addEventListener('submit', async (event) => {
        event.preventDefault();
        const form = event.target;
        try {
            await LD.api.post('/fitness/program/cycle', { start_date: form.start_date.value });
            toastOk('Cycle started.');
            cycleDirty = false;
            await load();
        } catch (err) {
            showError(err);
        }
    });

    document.getElementById('fitness-benchmark-form').addEventListener('submit', async (event) => {
        event.preventDefault();
        const form = event.target;
        try {
            await LD.api.post('/fitness/benchmarks', FitnessPage.benchmarkPayload(form, savedBenchmarks[form.which.value] || {}));
            toastOk('Benchmark saved.');
            benchmarkDirty = false;
            await load();
        } catch (err) {
            showError(err);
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
            flagDirty = false;
            form.topic.value = '';
            form.gist.value = '';
            await load();
        } catch (err) {
            showError(err);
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
            showError(err);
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
            showError(err);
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
