(function () {
    const root = document.getElementById('health-app');
    if (!root || !window.LD) return;
    const esc = window.LD.esc;
    const error = document.getElementById('health-error');

    function showError(err) {
        error.textContent = err && err.message ? err.message : 'Health did not load.';
        error.classList.remove('hidden');
    }

    function line(label, value) {
        if (value === null || value === undefined || value === '') return '';
        return '<div class="platform-row"><span>' + esc(label) + '</span><span>' + esc(value) + '</span></div>';
    }

    function paint(status, readiness, workouts) {
        const row = (readiness && readiness.row) || (status && status.latest) || null;
        const ow = (status && status.open_wearables) || {};
        const sync = (status && status.sync) || {};
        const score = row && row.readiness_score !== null && row.readiness_score !== undefined ? String(row.readiness_score) : '—';
        const confidence = row ? String(row.readiness_confidence) : '0';
        document.getElementById('health-hero').innerHTML =
            '<p class="platform-kicker">Readiness</p>' +
            '<p class="platform-score">' + esc(score) + '</p>' +
            '<p class="platform-meta">Confidence ' + esc(confidence) + (row && row.day ? ' · ' + esc(row.day) : '') + '</p>' +
            line('Sleep (min)', row && row.sleep_minutes) +
            line('Sleep source', row && row.sleep_authority) +
            line('HRV (ms)', row && row.hrv_ms) +
            line('HRV source', row && row.hrv_authority) +
            line('Steps', row && row.steps) +
            line('Steps source', row && row.steps_authority) +
            line('Resting HR', row && row.resting_hr);
        document.getElementById('health-source').innerHTML =
            '<p class="platform-kicker">Open Wearables</p>' +
            '<p class="platform-meta">' + (ow.configured ? 'Connected' : 'Not connected') + '</p>' +
            line('URL', ow.api_url) +
            line('User', ow.user_id) +
            line('Last sync', sync.last_at) +
            line('Last error', sync.last_error) +
            '<p class="platform-meta">Samsung Health and Health Connect are the primary path. Garmin, WHOOP, and Oura can be stored later. The API key stays in Settings.</p>';
        const list = (workouts && workouts.workouts) || [];
        document.getElementById('health-workouts').innerHTML = list.length
            ? list.map(function (item) {
                return '<div class="platform-row"><span>' + esc(item.title) + '</span><span>' + esc(item.minutes) + ' min · ' + esc(item.authority) + '</span></div>';
            }).join('')
            : '<p class="platform-meta">No workouts stored.</p>';
    }

    function paintMeals(payload) {
        const list = (payload && payload.meals) || [];
        document.getElementById('health-meals').innerHTML = list.length
            ? list.map(function (meal) {
                const where = meal.eaten_out ? (meal.place || 'Out') : (meal.place || 'At home');
                const cost = meal.cost === null || meal.cost === undefined ? '' : ' · $' + meal.cost;
                return '<div class="platform-row"><span>' + esc(meal.meal_type) + ' · ' + esc(meal.description) + '</span><span>' + esc(meal.date) + ' · ' + esc(where) + esc(cost) + '</span></div>';
            }).join('')
            : '<p class="platform-meta">No meals logged in this range.</p>';
    }

    function paintPressure(payload) {
        const rows = (payload && payload.readings) || [];
        const avg = (payload && payload.average) || {};
        const summary = avg.count
            ? '<p class="platform-meta">Average ' + esc(avg.systolic) + '/' + esc(avg.diastolic) + (avg.pulse ? ' · pulse ' + esc(avg.pulse) : '') + ' · ' + esc(avg.count) + '</p>'
            : '<p class="platform-meta">No readings in this range.</p>';
        const list = rows.slice(0, 5).map(function (row) {
            const pulse = row.pulse ? ' · ' + row.pulse : '';
            return '<div class="platform-row"><span>' + esc(row.systolic) + '/' + esc(row.diastolic) + esc(pulse) + '</span><span>' + esc(row.taken_at) + '</span></div>';
        }).join('');
        document.getElementById('health-bp').innerHTML = summary + list;
    }

    function paintMeds(payload) {
        const rows = (payload && payload.medications) || [];
        document.getElementById('health-meds').innerHTML = rows.length
            ? rows.map(function (row) {
                const detail = [row.dose, row.schedule].filter(Boolean).join(' · ');
                return '<div class="platform-row"><span>' + esc(row.name) + '</span><span>' + esc(detail) + '</span></div>';
            }).join('')
            : '<p class="platform-meta">No active medications.</p>';
    }

    function paintAppointments(payload) {
        const rows = (payload && payload.appointments) || [];
        document.getElementById('health-appts').innerHTML = rows.length
            ? rows.map(function (row) {
                const detail = [row.specialty, row.location].filter(Boolean).join(' · ');
                return '<div class="platform-row"><span>' + esc(row.provider) + (detail ? ' · ' + esc(detail) : '') + '</span><span>' + esc(row.starts_at) + '</span></div>';
            }).join('')
            : '<p class="platform-meta">No upcoming appointments.</p>';
    }

    let rangeDays = 30;
    let displayUnits = { weight: 'lb', distance: 'mi' };
    let dayCursor = null;
    let openDay = null;
    let lastFocus = null;
    let dayLoadSeq = 0;

    function bridgeError(summary) {
        const ingest = summary && summary.ingest;
        const last = ingest && ingest.last_error ? String(ingest.last_error) : '';
        if (last) return last;
        const reason = summary && summary.empty_reason ? String(summary.empty_reason) : '';
        return /permission|denied|not granted/i.test(reason) ? reason : '';
    }

    function setupComplete(steps) {
        return !!(steps && steps.length === 4 && steps.every(function (step) { return step.done === true; }));
    }

    function setupCardVisible(summary) {
        const steps = summary && summary.checklist && summary.checklist.steps;
        if (!steps || !steps.length) return false;
        return !setupComplete(steps) || bridgeError(summary) !== '';
    }

    function paintSetup(summary) {
        const card = document.getElementById('health-setup');
        const checklist = summary && summary.checklist;
        const steps = checklist && checklist.steps;
        if (!card || !setupCardVisible(summary)) {
            if (card) {
                card.hidden = true;
                card.innerHTML = '';
            }
            return;
        }
        card.hidden = false;
        const alert = bridgeError(summary) || summary.empty_reason || '';
        const reason = alert ? '<p class="platform-meta">' + esc(alert) + '</p>' : '';
        card.innerHTML = '<p class="platform-kicker">Bridge setup</p>' + reason + steps.map(function (step) {
            const mark = step.done ? 'done' : 'wait';
            const word = step.done ? 'Done' : 'Not yet';
            return '<div class="health-setup-step platform-row"><span>' + esc(step.label) + '</span><span class="' + mark + '">' + word + '</span></div>'
                + '<p class="platform-meta">' + esc(step.detail || '') + '</p>';
        }).join('');
    }

    window.HealthPage = {
        setupCardVisible: setupCardVisible,
        bridgeError: bridgeError,
        paintMetrics: paintMetrics,
        paintMindfulness: paintMindfulness,
        formatMetric: formatMetric,
        formatElevation: formatElevation,
        dayLabel: dayLabel,
        groupMetrics: groupMetrics,
        openDayModal: openDayModal,
        closeDayModal: closeDayModal,
        refreshDayBody: refreshDayBody,
    };

    function paintSummary(summary) {
        const empty = (summary && summary.empty) || {};
        const week = (summary && summary.week) || {};
        const activities = (summary && summary.activities) || [];
        const units = (summary && summary.units) || displayUnits;
        displayUnits = units;
        const anyWeek = week.rides || week.runs || week.walks || week.hikes || week.other || week.distance_m;
        const dist = week.distance_m ? formatDistance(week.distance_m, units) : '';
        const counts = anyWeek ? [week.rides + ' rides', week.runs + ' runs', week.walks + ' walks', week.hikes + ' hikes', dist].filter(Boolean).join(' · ') : '';
        const list = activities.length
            ? activities.map(function (row) {
                const rowDist = row.distance_m ? formatDistance(row.distance_m, units) : '';
                const hrText = row.avg_hr ? Math.round(row.avg_hr) + ' bpm' : '';
                return '<div class="platform-row"><span>' + esc(row.title) + '</span><span>' + esc([row.sport, rowDist, hrText].filter(Boolean).join(' · ')) + '</span></div>';
            }).join('')
            : '<p class="platform-meta">' + esc(empty.activities || '') + '</p>';
        document.getElementById('health-strava').innerHTML = '<p class="platform-kicker">Strava this week</p>'
            + (counts ? '<p class="platform-meta">' + esc(counts) + '</p>' : '') + list;
        paintMindfulness(summary);
    }

    const metricLabels = {
        body_fat: 'Body fat',
        lean_mass: 'Lean mass',
        bone_mass: 'Bone mass',
        body_water: 'Body water',
        bmr: 'BMR',
        height: 'Height',
        hrv: 'HRV',
        oxygen_sat: 'Oxygen saturation',
        resp_rate: 'Respiratory rate',
        bp_sys: 'Blood pressure (sys)',
        bp_dia: 'Blood pressure (dia)',
        body_temp: 'Body temperature',
        skin_temp: 'Skin temperature',
        basal_temp: 'Basal body temperature',
        vo2_max: 'VO2 max',
        active_kcal: 'Active calories',
        total_kcal: 'Total calories',
        distance: 'Distance',
        floors: 'Floors',
        hydration: 'Hydration',
        glucose: 'Glucose',
        nutrition_kcal: 'Nutrition',
        protein_g: 'Protein',
        carb_g: 'Carbs',
        fat_g: 'Fat',
        fiber_g: 'Fiber',
        sugar_g: 'Sugar',
        sodium_g: 'Sodium',
        elevation: 'Elevation',
        speed: 'Speed',
        power: 'Power',
        cycle_rpm: 'Cycling cadence',
        steps_cadence: 'Steps cadence',
        wheelchair: 'Wheelchair pushes',
        mindful_min: 'Mindful minutes',
        exercise_min: 'Exercise minutes',
    };
    const metricUnits = { hrv: 'ms' };

    function metricLabel(name) {
        if (name === 'steps') return 'Steps';
        if (name === 'sleep') return 'Sleep';
        if (name === 'body') return 'Weight';
        if (name === 'resting_hr') return 'Resting heart rate';
        if (name === 'hrv') return 'HRV';
        return metricLabels[name] || String(name || '').replace(/_/g, ' ');
    }

    const metricGroups = [
        ['Body', ['body', 'body_fat', 'lean_mass', 'bone_mass', 'body_water', 'bmr', 'height']],
        ['Heart and vitals', ['resting_hr', 'hrv', 'oxygen_sat', 'resp_rate', 'bp_sys', 'bp_dia', 'body_temp', 'skin_temp', 'basal_temp', 'vo2_max']],
        ['Activity', ['steps', 'exercise_min', 'distance', 'floors', 'active_kcal', 'total_kcal', 'elevation', 'speed', 'power', 'cycle_rpm', 'steps_cadence', 'wheelchair']],
        ['Sleep', ['sleep']],
        ['Nutrition and hydration', ['hydration', 'glucose', 'nutrition_kcal', 'protein_g', 'carb_g', 'fat_g', 'fiber_g', 'sugar_g', 'sodium_g', 'mindful_min']],
    ];

    function formatDistance(meters, units) {
        const n = Number(meters);
        if (!Number.isFinite(n)) return '';
        if ((units && units.distance) === 'km') return (n / 1000).toFixed(2) + ' km';
        return (n / 1609.344).toFixed(2) + ' mi';
    }

    function formatElevation(meters, units) {
        const n = Number(meters);
        if (!Number.isFinite(n)) return '';
        if ((units && units.distance) === 'km') return Math.round(n) + ' m';
        return Math.round(n * 3.280839895) + ' ft';
    }

    function formatMetric(metric, value, unit, units) {
        if (value === null || value === undefined || value === '') return '';
        const n = Number(value);
        if (!Number.isFinite(n)) return String(value);
        const prefs = units || displayUnits;
        if (metric === 'steps' || metric === 'floors' || metric === 'wheelchair') {
            return Math.round(n).toLocaleString('en-US');
        }
        if (metric === 'sleep' || metric === 'exercise_min' || metric === 'mindful_min') {
            const minutes = Math.round(n);
            const hours = Math.floor(minutes / 60);
            const rest = minutes % 60;
            if (hours && rest) return hours + ' h ' + rest + ' min';
            if (hours) return hours + ' h';
            return rest + ' min';
        }
        if (metric === 'body' || metric === 'lean_mass' || metric === 'bone_mass' || metric === 'body_water') {
            const storedKg = unit === 'kg' || (metric !== 'body' && unit !== 'lb');
            const lb = storedKg ? n * 2.2046226218 : n;
            if ((prefs.weight || 'lb') === 'kg') return (lb / 2.2046226218).toFixed(1) + ' kg';
            return lb.toFixed(1) + ' lb';
        }
        if (metric === 'distance') return formatDistance(n, prefs);
        if (metric === 'elevation') return formatElevation(n, prefs);
        if (metric === 'hydration') {
            if (n >= 1000) return (n / 1000).toFixed(2) + ' L';
            return Math.round(n).toLocaleString('en-US') + ' ml';
        }
        if (metric === 'resting_hr') return Math.round(n) + ' bpm';
        if (metric === 'hrv') return n.toFixed(1).replace(/\.0$/, '') + ' ms';
        if (metric === 'body_fat' || metric === 'oxygen_sat') return n.toFixed(1).replace(/\.0$/, '') + '%';
        if (metric === 'bp_sys' || metric === 'bp_dia') return Math.round(n) + ' mmHg';
        const digits = Math.abs(n) >= 100 || Number.isInteger(n) ? 0 : 1;
        const shown = digits ? n.toFixed(digits) : String(Math.round(n));
        const suffix = unit || metricUnits[metric] || '';
        return suffix ? shown + ' ' + suffix : shown;
    }

    function dayLabel(day, today) {
        if (!day) return '';
        if (today && day === today) return 'Today';
        const date = new Date(day + 'T12:00:00');
        if (Number.isNaN(date.getTime())) return day;
        return date.toLocaleDateString('en-US', { weekday: 'short', month: 'short', day: 'numeric' });
    }

    function groupMetrics(rows) {
        const by = {};
        (rows || []).forEach(function (row) {
            if (!row || row.value === null || row.value === undefined || row.value === '') return;
            by[row.metric] = row;
        });
        return metricGroups.map(function (group) {
            const items = [];
            if (group[0] === 'Heart and vitals' && by.bp_sys && by.bp_dia) {
                items.push({
                    metric: 'bp',
                    label: 'Blood pressure',
                    text: Math.round(by.bp_sys.value) + '/' + Math.round(by.bp_dia.value) + ' mmHg',
                    day: by.bp_sys.day,
                    as_of: by.bp_sys.as_of || by.bp_dia.as_of,
                });
            }
            group[1].forEach(function (metric) {
                if (metric === 'bp_sys' || metric === 'bp_dia') {
                    if (by.bp_sys && by.bp_dia) return;
                }
                const row = by[metric];
                if (!row) return;
                items.push({
                    metric: metric,
                    label: metricLabel(metric),
                    text: formatMetric(metric, row.value, row.unit, displayUnits),
                    day: row.day,
                    as_of: !!row.as_of,
                });
            });
            return { name: group[0], items: items };
        }).filter(function (group) { return group.items.length; });
    }

    function paintLatest(payload) {
        const card = document.getElementById('health-metrics');
        if (!card) return;
        displayUnits = (payload && payload.units) || displayUnits;
        const groups = groupMetrics((payload && payload.metrics) || []);
        if (!groups.length) {
            card.hidden = true;
            card.innerHTML = '';
            return;
        }
        card.hidden = false;
        card.innerHTML = '<p class="platform-kicker">Latest</p>' + groups.map(function (group) {
            return '<div class="health-group"><p class="platform-meta">' + esc(group.name) + '</p><div class="health-latest">'
                + group.items.map(function (item) {
                    return '<div class="health-stat"><span>' + esc(item.label) + '</span><strong>' + esc(item.text) + '</strong><span>'
                        + esc(dayLabel(item.day, payload.today)) + '</span></div>';
                }).join('') + '</div></div>';
        }).join('');
    }

    function daySummary(row, units) {
        const summary = (row && row.summary) || {};
        const bits = [];
        if (summary.steps) bits.push(formatMetric('steps', summary.steps.value, summary.steps.unit, units) + ' steps');
        if (summary.sleep) bits.push(formatMetric('sleep', summary.sleep.value, summary.sleep.unit, units));
        if (summary.body) bits.push(formatMetric('body', summary.body.value, summary.body.unit, units));
        if (!bits.length) bits.push((row.metric_count || 0) + ' metrics');
        return bits.join(' · ');
    }

    function paintDays(payload, append) {
        const card = document.getElementById('health-days');
        if (!card) return;
        displayUnits = (payload && payload.units) || displayUnits;
        const days = (payload && payload.days) || [];
        dayCursor = payload && payload.has_more ? payload.next_before : null;
        if (!days.length && !append) {
            card.hidden = true;
            card.innerHTML = '';
            return;
        }
        card.hidden = false;
        const rows = days.map(function (row) {
            return '<button type="button" class="platform-row health-day" data-day="' + esc(row.day) + '"><span>'
                + esc(dayLabel(row.day, payload.today)) + '</span><span>' + esc(daySummary(row, displayUnits)) + '</span></button>';
        }).join('');
        const more = dayCursor ? '<button type="button" class="btn health-more" id="health-days-more">Load more</button>' : '';
        if (append) {
            const list = card.querySelector('.health-day-list');
            const oldMore = document.getElementById('health-days-more');
            if (oldMore) oldMore.remove();
            if (list) list.insertAdjacentHTML('beforeend', rows);
            if (more) card.insertAdjacentHTML('beforeend', more);
            return;
        }
        card.innerHTML = '<p class="platform-kicker">Days</p><div class="health-day-list">' + rows + '</div>' + more;
    }

    function paintDayBody(payload) {
        const body = document.getElementById('health-day-body');
        if (!body) return;
        displayUnits = (payload && payload.units) || displayUnits;
        const recorded = groupMetrics(payload.recorded || []);
        const asOf = groupMetrics(payload.as_of || []);
        let html = recorded.length ? recorded.map(function (group) {
            return '<div class="health-group"><p class="platform-meta">' + esc(group.name) + '</p>'
                + group.items.map(function (item) { return line(item.label, item.text); }).join('') + '</div>';
        }).join('') : '<p class="platform-meta">No metrics recorded on this day.</p>';
        if (asOf.length) {
            html += '<div class="health-group"><p class="platform-kicker">Last known</p>' + asOf.map(function (group) {
                return '<p class="platform-meta">' + esc(group.name) + '</p>'
                    + group.items.map(function (item) {
                        return line(item.label, item.text + ' · ' + dayLabel(item.day, payload.today));
                    }).join('');
            }).join('') + '</div>';
        }
        const workouts = (payload && payload.workouts) || [];
        if (workouts.length) {
            html += '<div class="health-group"><p class="platform-kicker">Workouts</p>' + workouts.map(function (row) {
                const dist = row.distance_m ? formatDistance(row.distance_m, displayUnits) : '';
                return line(row.title || row.sport || 'Workout', [row.minutes ? Math.round(row.minutes) + ' min' : '', dist].filter(Boolean).join(' · '));
            }).join('') + '</div>';
        }
        const sessions = [].concat(payload.exercise || [], payload.mindfulness || []);
        if (sessions.length) {
            html += '<div class="health-group"><p class="platform-kicker">Sessions</p>' + sessions.map(function (row) {
                const title = row.title || row.exercise_type || row.session_type || 'Session';
                const minutes = row.duration_min == null ? '' : Math.round(row.duration_min) + ' min';
                return line(title, [minutes, localStamp(row.started_at)].filter(Boolean).join(' · '));
            }).join('') + '</div>';
        }
        body.innerHTML = html;
    }

    function modalFocusable(modal) {
        return Array.prototype.slice.call(modal.querySelectorAll('button, [href], input, select, textarea, [tabindex]:not([tabindex="-1"])'))
            .filter(function (node) { return !node.disabled && node.offsetParent !== null; });
    }

    function refreshDayBody() {
        const day = openDay;
        if (!day) return Promise.resolve();
        const asOf = document.getElementById('health-day-asof');
        const query = asOf && asOf.checked ? '?as_of=1' : '';
        const seq = ++dayLoadSeq;
        return window.LD.api.get('/health/day/' + day + query).then(function (payload) {
            if (seq !== dayLoadSeq || openDay !== day) return;
            paintDayBody(payload);
        }).catch(function (err) {
            if (seq !== dayLoadSeq || openDay !== day) return;
            showError(err);
        });
    }

    function openDayModal(day) {
        const modal = document.getElementById('health-day-modal');
        if (!modal || !day) return Promise.resolve();
        openDay = day;
        lastFocus = document.activeElement;
        const title = document.getElementById('health-day-title');
        if (title) title.textContent = dayLabel(day);
        modal.classList.remove('hidden');
        document.body.classList.add('app-modal-open');
        return refreshDayBody().then(function () {
            if (openDay !== day || modal.classList.contains('hidden')) return;
            const close = modal.querySelector('[data-close].app-modal-close') || modal.querySelector('button');
            if (close) close.focus();
        });
    }

    function closeDayModal() {
        const modal = document.getElementById('health-day-modal');
        if (!modal) return;
        dayLoadSeq += 1;
        modal.classList.add('hidden');
        openDay = null;
        if (!document.querySelector('.app-modal:not(.hidden)')) {
            document.body.classList.remove('app-modal-open');
        }
        if (lastFocus && lastFocus.focus) lastFocus.focus();
    }

    function localStamp(value) {
        if (!value) return '';
        const text = String(value);
        const iso = text.indexOf('T') >= 0 ? text : text.replace(' ', 'T') + 'Z';
        const date = new Date(iso);
        if (Number.isNaN(date.getTime())) return text;
        return date.toLocaleString();
    }

    function paintMetrics(summary) {
        const rows = [];
        const metrics = (summary && summary.metrics) || {};
        Object.keys(metrics).forEach(function (name) {
            const seriesRows = metrics[name];
            if (!seriesRows || !seriesRows.length) return;
            const last = seriesRows[seriesRows.length - 1];
            if (!last || last.value === null || last.value === undefined || last.value === '') return;
            rows.push({ metric: name, value: last.value, unit: last.unit || metricUnits[name] || '', day: last.day });
        });
        ['steps', 'sleep', 'resting_hr', 'weight'].forEach(function (name) {
            const seriesRows = (summary && summary[name === 'weight' ? 'weight' : name]) || [];
            const last = seriesRows.length ? seriesRows[seriesRows.length - 1] : null;
            if (!last) return;
            if (name === 'sleep') rows.push({ metric: 'sleep', value: last.minutes, unit: 'min', day: last.day });
            else if (name === 'weight') rows.push({ metric: 'body', value: last.lb, unit: 'lb', day: last.day });
            else rows.push({ metric: name, value: last.value, unit: '', day: last.day });
        });
        paintLatest({ today: summary && summary.to, units: (summary && summary.units) || displayUnits, metrics: rows });
    }

    function paintMindfulness(summary) {
        const card = document.getElementById('health-mindfulness');
        if (!card) return;
        const sessions = (summary && summary.mindfulness) || [];
        if (!sessions.length) {
            card.hidden = true;
            card.innerHTML = '';
            return;
        }
        card.hidden = false;
        card.innerHTML = '<p class="platform-kicker">Mindfulness</p>' + sessions.slice(0, 8).map(function (row) {
            const title = row.title || row.session_type || 'Session';
            const minutes = row.duration_min === null || row.duration_min === undefined ? '' : Math.round(row.duration_min) + ' min';
            return '<div class="platform-row"><span>' + esc(title) + '</span><span>' + esc([minutes, localStamp(row.started_at)].filter(Boolean).join(' · ')) + '</span></div>';
        }).join('');
    }

    function load() {
        return Promise.all([
            window.LD.api.get('/health/status'),
            window.LD.api.get('/health/readiness'),
            window.LD.api.get('/health/workouts'),
            window.LD.api.get('/health/meal-log'),
            window.LD.api.get('/health/blood-pressure'),
            window.LD.api.get('/health/medications?active=1'),
            window.LD.api.get('/health/appointments?upcoming=1'),
            window.LD.api.get('/health/summary?days=' + rangeDays),
            window.LD.api.get('/health/latest'),
            window.LD.api.get('/health/days?limit=30'),
        ]).then(function (parts) {
            error.classList.add('hidden');
            paint(parts[0], parts[1], parts[2]);
            paintMeals(parts[3]);
            paintPressure(parts[4]);
            paintMeds(parts[5]);
            paintAppointments(parts[6]);
            paintSummary(parts[7]);
            paintSetup(parts[7]);
            if (parts[8] && parts[8].metrics) paintLatest(parts[8]);
            else paintMetrics(parts[7]);
            paintDays(parts[9] || { days: [] });
        }).catch(showError);
    }

    const daysCard = document.getElementById('health-days');
    if (daysCard) {
        daysCard.addEventListener('click', function (event) {
            const more = event.target.closest('#health-days-more');
            if (more && dayCursor) {
                window.LD.api.get('/health/days?limit=30&before=' + encodeURIComponent(dayCursor)).then(function (payload) {
                    paintDays(payload, true);
                }).catch(showError);
                return;
            }
            const button = event.target.closest('[data-day]');
            if (button) openDayModal(button.getAttribute('data-day'));
        });
    }
    const dayModal = document.getElementById('health-day-modal');
    if (dayModal) {
        dayModal.addEventListener('click', function (event) {
            if (event.target.closest('[data-close]')) closeDayModal();
        });
        const asOf = document.getElementById('health-day-asof');
        if (asOf) {
            asOf.addEventListener('change', function () {
                if (openDay) refreshDayBody();
            });
        }
        dayModal.addEventListener('keydown', function (event) {
            if (event.key === 'Escape') {
                event.preventDefault();
                closeDayModal();
                return;
            }
            if (event.key !== 'Tab') return;
            const nodes = modalFocusable(dayModal);
            if (!nodes.length) return;
            const first = nodes[0];
            const last = nodes[nodes.length - 1];
            if (event.shiftKey && document.activeElement === first) {
                event.preventDefault();
                last.focus();
            } else if (!event.shiftKey && document.activeElement === last) {
                event.preventDefault();
                first.focus();
            }
        });
    }

    document.getElementById('health-range').addEventListener('click', function (event) {
        const button = event.target.closest('[data-days]');
        if (!button) return;
        rangeDays = Number(button.getAttribute('data-days')) || 30;
        load();
    });

    document.getElementById('health-sync').addEventListener('click', function () {
        window.LD.api.post('/health/sync', {}).then(load).catch(showError);
    });
    document.getElementById('health-workout-form').addEventListener('submit', function (event) {
        event.preventDefault();
        const data = new FormData(event.target);
        window.LD.api.post('/health/workouts', {
            title: data.get('title'),
            minutes: Number(data.get('minutes')),
            note: data.get('note') || undefined,
        }).then(function () { event.target.reset(); return load(); }).catch(showError);
    });
    document.getElementById('health-meal-form').addEventListener('submit', function (event) {
        event.preventDefault();
        const data = new FormData(event.target);
        const body = {
            meal_type: data.get('meal_type'),
            description: data.get('description'),
            eaten_out: data.get('eaten_out') === 'on',
        };
        if (data.get('place')) body.place = data.get('place');
        if (data.get('cost')) body.cost = Number(data.get('cost'));
        window.LD.api.post('/health/meal-log', body).then(function () {
            event.target.reset();
            return load();
        }).catch(showError);
    });
    document.getElementById('health-bp-form').addEventListener('submit', function (event) {
        event.preventDefault();
        const data = new FormData(event.target);
        const body = { systolic: Number(data.get('systolic')), diastolic: Number(data.get('diastolic')) };
        if (data.get('pulse')) body.pulse = Number(data.get('pulse'));
        window.LD.api.post('/health/blood-pressure', body).then(function () {
            event.target.reset();
            return load();
        }).catch(showError);
    });
    document.getElementById('health-med-form').addEventListener('submit', function (event) {
        event.preventDefault();
        const data = new FormData(event.target);
        const body = { name: data.get('name') };
        if (data.get('dose')) body.dose = data.get('dose');
        if (data.get('schedule')) body.schedule = data.get('schedule');
        window.LD.api.post('/health/medications', body).then(function () {
            event.target.reset();
            return load();
        }).catch(showError);
    });
    document.getElementById('health-appt-form').addEventListener('submit', function (event) {
        event.preventDefault();
        const data = new FormData(event.target);
        const body = {
            provider: data.get('provider'),
            starts_at: data.get('starts_at'),
        };
        if (data.get('specialty')) body.specialty = data.get('specialty');
        if (data.get('location')) body.location = data.get('location');
        window.LD.api.post('/health/appointments', body).then(function () {
            event.target.reset();
            return load();
        }).catch(showError);
    });
    document.getElementById('health-body-form').addEventListener('submit', function (event) {
        event.preventDefault();
        const data = new FormData(event.target);
        window.LD.api.post('/health/body', { weight_lb: Number(data.get('weight_lb')) }).then(function () {
            event.target.reset();
            return load();
        }).catch(showError);
    });
    load();
})();
