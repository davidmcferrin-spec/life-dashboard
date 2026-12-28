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

    function lastOf(rows) {
        return rows && rows.length ? rows[rows.length - 1] : null;
    }

    function series(rows, pick) {
        if (!rows || !rows.length) return '';
        return rows.slice(-14).map(function (row) {
            return '<div class="platform-row"><span>' + esc(row.day) + '</span><span>' + esc(pick(row)) + '</span></div>';
        }).join('');
    }

    function stageBar(night) {
        if (!night) return '';
        const parts = [['deep', night.deep], ['light', night.light], ['rem', night.rem], ['awake', night.awake]];
        const total = parts.reduce(function (sum, part) { return sum + (Number(part[1]) || 0); }, 0);
        if (!total) return '';
        return '<div class="health-stage" role="img" aria-label="Sleep stages">' + parts.map(function (part) {
            return part[1] ? '<i class="' + part[0] + '" style="width:' + ((Number(part[1]) / total) * 100).toFixed(1) + '%"></i>' : '';
        }).join('') + '</div>';
    }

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

    window.HealthPage = { setupCardVisible: setupCardVisible, bridgeError: bridgeError, paintMetrics: paintMetrics, paintMindfulness: paintMindfulness };

    function paintSummary(summary) {
        const empty = (summary && summary.empty) || {};
        const steps = (summary && summary.steps) || [];
        const sleep = (summary && summary.sleep) || [];
        const hr = (summary && summary.resting_hr) || [];
        const weight = (summary && summary.weight) || [];
        const step = lastOf(steps);
        const night = lastOf(sleep);
        const beat = lastOf(hr);
        const mass = lastOf(weight);
        document.getElementById('health-steps').innerHTML = '<p class="platform-kicker">Steps</p>'
            + (step ? '<p class="platform-score">' + esc(String(Math.round(step.value))) + '</p>' + series(steps, function (row) { return String(Math.round(row.value)); })
                : '<p class="platform-meta">' + esc(empty.steps || '') + '</p>');
        document.getElementById('health-sleep').innerHTML = '<p class="platform-kicker">Sleep</p>'
            + (night ? '<p class="platform-score">' + esc(String(Math.round(night.minutes))) + '</p><p class="platform-meta">minutes</p>' + stageBar(night) + series(sleep, function (row) { return Math.round(row.minutes) + ' min'; })
                : '<p class="platform-meta">' + esc(empty.sleep || '') + '</p>');
        document.getElementById('health-hr').innerHTML = '<p class="platform-kicker">Resting heart rate</p>'
            + (beat ? '<p class="platform-score">' + esc(String(Math.round(beat.value))) + '</p>' + series(hr, function (row) { return String(Math.round(row.value)); })
                : '<p class="platform-meta">' + esc(empty.resting_hr || '') + '</p>');
        document.getElementById('health-weight').innerHTML = '<p class="platform-kicker">Weight</p>'
            + (mass ? '<p class="platform-score">' + esc(String(mass.lb)) + '</p><p class="platform-meta">pounds</p>' + series(weight, function (row) { return row.lb + ' lb'; })
                : '<p class="platform-meta">' + esc(empty.weight || '') + '</p>');
        const week = (summary && summary.week) || {};
        const activities = (summary && summary.activities) || [];
        const anyWeek = week.rides || week.runs || week.walks || week.hikes || week.other || week.distance_m;
        const miles = week.distance_m ? (week.distance_m / 1609.344).toFixed(1) + ' mi' : '';
        const counts = anyWeek ? [week.rides + ' rides', week.runs + ' runs', week.walks + ' walks', week.hikes + ' hikes', miles].filter(Boolean).join(' · ') : '';
        const list = activities.length
            ? activities.map(function (row) {
                const dist = row.distance_m ? (row.distance_m / 1609.344).toFixed(1) + ' mi' : '';
                const hrText = row.avg_hr ? Math.round(row.avg_hr) + ' bpm' : '';
                return '<div class="platform-row"><span>' + esc(row.title) + '</span><span>' + esc([row.sport, dist, hrText].filter(Boolean).join(' · ')) + '</span></div>';
            }).join('')
            : '<p class="platform-meta">' + esc(empty.activities || '') + '</p>';
        document.getElementById('health-strava').innerHTML = '<p class="platform-kicker">Strava this week</p>'
            + (counts ? '<p class="platform-meta">' + esc(counts) + '</p>' : '') + list;
        paintMetrics(summary);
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
        return metricLabels[name] || String(name || '').replace(/_/g, ' ');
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
        const card = document.getElementById('health-metrics');
        if (!card) return;
        const metrics = (summary && summary.metrics) || {};
        const rows = [];
        Object.keys(metrics).forEach(function (name) {
            const seriesRows = metrics[name];
            if (!seriesRows || !seriesRows.length) return;
            const last = seriesRows[seriesRows.length - 1];
            if (!last || last.value === null || last.value === undefined || last.value === '') return;
            const unitName = last.unit || metricUnits[name] || '';
            const unit = unitName ? ' ' + unitName : '';
            rows.push(line(metricLabel(name), String(last.value) + unit));
        });
        if (!rows.length) {
            card.hidden = true;
            card.innerHTML = '';
            return;
        }
        card.hidden = false;
        card.innerHTML = '<p class="platform-kicker">Other metrics</p>' + rows.join('');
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
        ]).then(function (parts) {
            error.classList.add('hidden');
            paint(parts[0], parts[1], parts[2]);
            paintMeals(parts[3]);
            paintPressure(parts[4]);
            paintMeds(parts[5]);
            paintAppointments(parts[6]);
            paintSummary(parts[7]);
            paintSetup(parts[7]);
        }).catch(showError);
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
