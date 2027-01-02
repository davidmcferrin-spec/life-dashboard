(function () {
    'use strict';
    const root = document.getElementById('health-app');
    if (!root || !window.LD) return;

    const esc = window.LD.esc;
    let rangeDays = 1;
    let board = null;
    let dayCursor = null;
    let dayRows = [];
    let openDay = null;
    let dayAsOf = false;
    let dayShowHidden = false;
    let dayLoadSeq = 0;
    let lastFocus = null;

    const toneColor = { ok: '#3ddc97', warn: '#f5c451', bad: '#ff6b7d', stale: '#c9a6ff', neutral: '#9fb3d1', mid: '#ffaa5a' };

    function icon(name) {
        return '<span class="g-ic" style="--g-icon:url(/assets/vendor/lucide/' + esc(name) + '.svg)" aria-hidden="true"></span>';
    }

    function chip(text, tone) {
        return '<span class="g-chip ' + esc(tone || 'neutral') + '">' + esc(text) + '</span>';
    }

    function panelHead(ic, title, sub) {
        return '<div class="g-panel-head">' + icon(ic) + '<span class="g-panel-title">' + esc(title) + '</span>'
            + (sub ? '<span class="sub">' + esc(sub) + '</span>' : '')
            + '<span class="g-panel-actions"><button type="button" data-glass-settings title="Panel settings">' + icon('sliders-horizontal') + '</button></span></div>';
    }

    function spark(series) {
        if (!series || series.length < 2) return '';
        const w = 84, h = 32, p = 3;
        const ys = series.map(function (d) { return Number(d.value); });
        const minY = Math.min.apply(null, ys);
        const maxY = Math.max.apply(null, ys);
        const pts = series.map(function (d, i) {
            const x = p + (i / Math.max(1, series.length - 1)) * (w - 2 * p);
            const y = h - p - ((Number(d.value) - minY) / Math.max(1e-9, maxY - minY)) * (h - 2 * p);
            return [x, y];
        });
        let path = 'M' + pts[0][0].toFixed(1) + ' ' + pts[0][1].toFixed(1);
        for (let i = 0; i < pts.length - 1; i++) {
            const cx = (pts[i][0] + pts[i + 1][0]) / 2;
            path += ' C' + cx.toFixed(1) + ' ' + pts[i][1].toFixed(1) + ' ' + cx.toFixed(1) + ' ' + pts[i + 1][1].toFixed(1) + ' ' + pts[i + 1][0].toFixed(1) + ' ' + pts[i + 1][1].toFixed(1);
        }
        const col = 'rgba(214,226,246,.78)';
        const last = pts[pts.length - 1];
        return '<svg class="spark" viewBox="0 0 ' + w + ' ' + h + '" preserveAspectRatio="none"><path d="' + path + ' L' + last[0].toFixed(1) + ' ' + h + ' L' + pts[0][0].toFixed(1) + ' ' + h + ' Z" fill="rgba(214,226,246,.18)"/><path d="' + path + '" fill="none" stroke="' + col + '" stroke-width="1.6"/></svg>';
    }

    function bar(spec) {
        if (!spec) return '';
        if (spec.kind === 'goal') {
            const pct = spec.goal ? Math.max(0, Math.min(100, (spec.value / spec.goal) * 100)) : 0;
            return '<div class="goal"><i style="width:' + pct.toFixed(1) + '%"></i></div>';
        }
        const span = spec.max - spec.min;
        const parts = (spec.segments || []).map(function (s) {
            const width = ((Math.min(s.to, spec.max) - Math.max(s.from, spec.min)) / span) * 100;
            return '<i style="width:' + width.toFixed(2) + '%;background:' + (toneColor[s.tone] || toneColor.neutral) + '"></i>';
        }).join('');
        const pos = Math.max(0, Math.min(100, ((spec.value - spec.min) / span) * 100));
        return '<div class="range">' + parts + '<span class="mk" style="left:' + pos.toFixed(1) + '%"></span></div>';
    }

    function metricCard(card) {
        return '<article class="g-metric t-' + esc(card.tone || 'neutral') + '">'
            + '<div class="mc-top"><span class="mc-ico">' + icon(card.icon || 'activity') + '</span><span class="mc-label">' + esc(card.label) + '</span>' + chip(card.status_label, card.tone) + '</div>'
            + '<div class="mc-val"><b>' + esc(card.display) + '</b>' + (card.unit ? '<small>' + esc(card.unit) + '</small>' : '') + '</div>'
            + '<div class="mc-mid"><div class="left">' + bar(card.bar) + '<div class="mc-note">' + esc(card.note || '') + '</div></div>' + spark(card.series) + '</div>'
            + '<div class="mc-foot"><span>' + esc(card.delta || '') + '</span><span>' + esc([card.from, card.as_of_label].filter(Boolean).join(' · ')) + '</span></div>'
            + '</article>';
    }

    function ring(item) {
        const r = 38, c = 2 * Math.PI * r;
        const off = c * (1 - Math.max(0, Math.min(1, item.pct || 0)));
        return '<div class="g-ring-stat"><div class="g-ring"><svg viewBox="0 0 92 92"><circle cx="46" cy="46" r="' + r + '" style="stroke:rgb(var(--tint) / .10)" stroke-width="7" fill="none"/><circle cx="46" cy="46" r="' + r + '" style="stroke:var(--ring)" stroke-width="7" fill="none" stroke-linecap="round" stroke-dasharray="' + c.toFixed(2) + '" stroke-dashoffset="' + off.toFixed(2) + '"/></svg><div class="c"><b>' + esc(item.value) + '</b><small>' + esc(item.sub) + '</small></div></div><div class="lbl">' + esc(item.label) + '</div><div class="dl' + (item.delta_tone === 'warn' ? ' warn' : '') + '">' + esc(item.delta) + '</div></div>';
    }

    function showBanner(message, retry) {
        const slot = document.getElementById('glass-banner');
        if (!slot) return;
        slot.hidden = false;
        slot.innerHTML = '<div class="g-alert">' + icon('triangle-alert') + '<div class="msg">' + esc(message) + '</div>'
            + (retry ? '<button type="button" class="g-btn" id="health-banner-retry">Try again</button>' : '') + '</div>';
        const btn = document.getElementById('health-banner-retry');
        if (btn) btn.addEventListener('click', load);
    }

    function showLogError(err) {
        const message = err && err.message ? err.message : String(err || '');
        const line = document.getElementById('health-log-error');
        if (window.GlassShell && typeof window.GlassShell.fail === 'function') {
            window.GlassShell.fail(line, err && err.message ? err : { message: message });
        } else if (line) {
            line.textContent = message;
        }
        showBanner(message, false);
    }

    function showModal(message) {
        const modal = document.getElementById('health-error-modal');
        const copy = document.getElementById('health-error-copy');
        if (copy && message) copy.textContent = message;
        if (modal) modal.hidden = false;
    }

    function hideErrors() {
        const slot = document.getElementById('glass-banner');
        if (slot) { slot.hidden = true; slot.innerHTML = ''; }
        const modal = document.getElementById('health-error-modal');
        if (modal) modal.hidden = true;
    }

    function paintHero(data) {
        const v = data.verdict || {};
        const chips = (v.chips || []).map(function (c) { return chip(c.text, c.tone); }).join('');
        const readings = (data.readings || []).map(function (card) {
            return '<div class="g-row">' + icon(card.icon) + '<span>' + esc(card.label) + '</span><span>' + esc(card.display) + (card.unit ? ' ' + esc(card.unit) : '') + '</span>' + chip(card.status_label, card.tone) + '</div>';
        }).join('');
        document.getElementById('health-hero').innerHTML =
            '<div class="g-panel health-verdict"><div class="when">' + icon('calendar-days') + '<span>' + esc(v.when || '') + '</span><span>·</span><span>Today so far</span></div>'
            + '<h2>' + esc(v.title || 'Health today.') + '</h2><p>' + esc(v.sentence || '') + '</p><div class="health-chips">' + chips + '</div></div>'
            + '<div class="g-panel">' + panelHead('gauge', 'Today at a glance') + '<div class="health-rings">' + (data.rings || []).map(ring).join('') + '</div></div>'
            + '<div class="g-panel">' + panelHead('activity', "Today's readings") + readings + '</div>';
    }

    function paintReminders(list) {
        return (list || []).map(function (row) {
            return '<div class="rem-row"><span class="chk' + (row.done ? ' done' : '') + '">' + (row.done ? icon('check') : '') + '</span><div><div>' + esc(row.title) + '</div><div class="mc-note">' + esc(row.detail) + '</div></div>' + chip(row.pill, row.tone) + '</div>';
        }).join('');
    }

    function paintSleep(sleep) {
        const nights = (sleep && sleep.nights) || [];
        const max = Math.max.apply(null, nights.map(function (n) { return n.minutes || 0; }).concat([1]));
        const bars = nights.map(function (n) {
            const deep = ((n.deep || 0) / max) * 100;
            const rem = ((n.rem || 0) / max) * 100;
            const light = ((n.light || Math.max(0, (n.minutes || 0) - (n.deep || 0) - (n.rem || 0))) / max) * 100;
            return '<span title="' + esc(n.day) + '"><i style="height:' + deep.toFixed(1) + '%;background:#7aa2ff"></i><i style="height:' + rem.toFixed(1) + '%;background:#c9a6ff"></i><i style="height:' + light.toFixed(1) + '%;background:rgba(214,226,246,.55)"></i></span>';
        }).join('');
        const last = sleep && sleep.last;
        const lastNight = last && sleep.today && (last.day === sleep.today || last.day === shiftDay(sleep.today, -1));
        return '<div class="g-panel">' + panelHead('moon', 'Sleep', 'Stored nights, last 30 days')
            + '<div class="g-panel-body"><div class="chart-stats"><div><b>' + esc((sleep && sleep.average_label) || '—') + '</b><small>Average, 30 stored nights</small></div>'
            + '<div><b>' + esc((sleep && sleep.deep_label) || '—') + '</b><small>Average deep sleep</small></div>'
            + '<div><b>' + esc((sleep && sleep.last_label) || '—') + '</b><small>' + (lastNight || !last ? 'Last night' : esc(last.day)) + '</small></div></div>'
            + '<div class="sleep-bars">' + bars + '</div>'
            + '<div class="legend"><span><i style="background:#7aa2ff"></i>Deep</span><span><i style="background:rgba(214,226,246,.55)"></i>Light</span><span><i style="background:#c9a6ff"></i>REM</span></div></div></div>';
    }

    function shiftDay(day, delta) {
        const date = new Date(day + 'T12:00:00');
        date.setDate(date.getDate() + delta);
        return date.toISOString().slice(0, 10);
    }

    function bpTrack(min, max, value, stops) {
        const span = max - min;
        const parts = stops.map(function (s) {
            return '<i style="width:' + (((s.to - s.from) / span) * 100).toFixed(2) + '%;background:' + s.color + '"></i>';
        }).join('');
        const pos = Math.max(0, Math.min(100, ((value - min) / span) * 100));
        return '<div class="bp-track">' + parts + '<span class="mk" style="left:' + pos.toFixed(1) + '%"></span></div>';
    }

    function paintBp(bp) {
        if (!bp) {
            return '<div class="g-panel">' + panelHead('heart-pulse', 'Blood pressure') + '<div class="g-panel-body mc-note">No blood pressure stored.</div></div>';
        }
        return '<div class="g-panel">' + panelHead('heart-pulse', 'Blood pressure', bp.as_of_label)
            + '<div class="g-panel-body"><div class="bp-read"><b>' + esc(bp.display) + '</b><small>mmHg</small>' + chip(bp.status_label, bp.tone) + '</div>'
            + '<p class="mc-note">' + esc(bp.note || '') + (bp.from ? ' · ' + esc(bp.from) : '') + '</p>'
            + '<div class="bp-scale"><div class="bp-line"><span>Sys</span>' + bpTrack(80, 180, bp.systolic, [
                { from: 80, to: 120, color: 'rgba(61,220,151,.75)' },
                { from: 120, to: 130, color: 'rgba(245,196,81,.75)' },
                { from: 130, to: 140, color: 'rgba(255,170,90,.75)' },
                { from: 140, to: 180, color: 'rgba(255,107,125,.8)' },
            ]) + '</div><div class="bp-ticks"><span></span><span>80</span><span>120</span><span>130</span><span>140</span><span>180</span></div>'
            + '<div class="bp-line"><span>Dia</span>' + bpTrack(50, 120, bp.diastolic, [
                { from: 50, to: 80, color: 'rgba(61,220,151,.75)' },
                { from: 80, to: 90, color: 'rgba(245,196,81,.75)' },
                { from: 90, to: 120, color: 'rgba(255,107,125,.8)' },
            ]) + '</div><div class="bp-ticks"><span></span><span>50</span><span>80</span><span>90</span><span>120</span></div>'
            + '<div class="legend"><span><i style="background:#3ddc97"></i>Normal</span><span><i style="background:#f5c451"></i>Elevated</span><span><i style="background:#ffaa5a"></i>Stage 1</span><span><i style="background:#ff6b7d"></i>Stage 2</span></div></div></div></div>';
    }

    function paintWeek(week) {
        const days = (week && week.days) || [];
        const heads = days.map(function (d) { return '<th>' + esc((d.label || '').slice(0, 1)) + '</th>'; }).join('');
        function row(label, key) {
            return '<tr><td>' + esc(label) + '</td>' + days.map(function (d) {
                const cls = d[key] || 'none';
                return '<td><span class="hdot ' + esc(cls) + '"></span></td>';
            }).join('') + '</tr>';
        }
        const span = week && week.from && week.to
            ? new Date(week.from + 'T12:00:00').toLocaleString('en-US', { month: 'short', day: 'numeric' }) + ' to ' + Number(week.to.slice(8))
            : '';
        return '<div class="g-panel">' + panelHead('calendar-days', 'This week', span)
            + '<div class="g-panel-body"><table class="habit"><thead><tr><th></th>' + heads + '</tr></thead><tbody>'
            + row('Steps ' + ((board && board.display && board.display.goal_steps) ? Number(board.display.goal_steps).toLocaleString() : '10,000'), 'steps')
            + row('Sleep ' + ((board && board.display && board.display.goal_sleep_hours) ? board.display.goal_sleep_hours : 7) + ' h+', 'sleep')
            + row('Water logged', 'water') + row('BP logged', 'bp') + row('Workout', 'workout')
            + '</tbody></table><div class="legend habit-legend"><span><i class="hdot met"></i>Goal met</span><span><i class="hdot logged"></i>Logged</span><span><i class="hdot miss"></i>Missed</span><span><i class="hdot none"></i>No data</span></div></div></div>';
    }

    function paintDays(payload, append) {
        const rows = (payload && payload.days) || [];
        dayRows = append ? dayRows.concat(rows) : rows;
        dayCursor = payload && payload.next_before;
        const body = dayRows.map(function (row) {
            const dots = (row.dots || []).map(function (tone) {
                return '<i style="background:' + (toneColor[tone] || toneColor.neutral) + '"></i>';
            }).join('');
            return '<tr data-day="' + esc(row.day) + '" tabindex="0"><td>' + esc(row.label) + (row.today ? '<span class="g-tag">Today</span>' : '') + '</td>'
                + '<td class="' + (row.steps ? '' : 'na') + '">' + esc(row.steps || '—') + '</td>'
                + '<td class="' + (row.sleep ? '' : 'na') + '">' + esc(row.sleep || '—') + '</td>'
                + '<td class="' + (row.weight ? '' : 'na') + '">' + esc(row.weight || '—') + '</td>'
                + '<td class="' + (row.bp ? '' : 'na') + '">' + esc(row.bp || '—') + '</td>'
                + '<td class="' + (row.glucose ? '' : 'na') + '">' + esc(row.glucose || '—') + '</td>'
                + '<td><span class="sdots">' + dots + icon('chevron-right') + '</span></td></tr>';
        }).join('');
        const mobile = dayRows.map(function (row) {
            return '<div class="m-day" data-day="' + esc(row.day) + '" tabindex="0"><div>' + esc(row.label) + (row.today ? '<span class="g-tag">Today</span>' : '') + '</div><span class="sdots">'
                + (row.dots || []).map(function (tone) { return '<i style="background:' + (toneColor[tone] || toneColor.neutral) + '"></i>'; }).join('')
                + icon('chevron-right') + '</span><div class="vals">'
                + (row.steps ? '<span>Steps ' + esc(row.steps) + '</span>' : '')
                + (row.sleep ? '<span>Sleep ' + esc(row.sleep) + '</span>' : '')
                + (row.bp ? '<span>BP ' + esc(row.bp) + '</span>' : '')
                + (row.weight ? '<span>Weight ' + esc(row.weight) + '</span>' : '')
                + (row.glucose ? '<span>Glucose ' + esc(row.glucose) + '</span>' : '')
                + '</div></div>';
        }).join('');
        const more = payload && payload.has_more ? '<div class="g-days-foot"><button type="button" id="health-days-more">Load more</button></div>' : '';
        return '<div class="g-panel" id="health-days">' + panelHead('calendar-days', 'Days', 'Newest first. Select a day to open its stats.')
            + '<table class="g-days"><thead><tr><th>Date</th><th>Steps</th><th>Sleep</th><th>Weight</th><th>Blood pressure</th><th>Glucose</th><th>Status</th></tr></thead><tbody>' + body + '</tbody></table>'
            + mobile + more + '</div>';
    }

    function fillSettings(display, bridge) {
        if (!display) return;
        document.getElementById('health-set-units').value = display.units || 'imperial';
        document.getElementById('health-set-ranges').value = display.ranges_source || 'cited';
        document.getElementById('health-set-steps').value = display.goal_steps || 10000;
        document.getElementById('health-set-sleep').value = display.goal_sleep_hours || 7;
        const goalUnit = display.water_unit || 'oz';
        const goal = document.getElementById('health-set-water');
        goal.value = window.LD.water.amount(display.goal_water_ml || 2500, goalUnit);
        // The number stays in this unit even if another one is picked before saving.
        goal.dataset.unit = goalUnit;
        document.getElementById('health-set-water-name').textContent = window.LD.water.label(goalUnit);
        document.getElementById('health-set-water-unit').value = goalUnit;
        document.getElementById('health-set-stale').checked = !!display.show_stale;
        window.LD.api.get('/health/workouts/dedupe-settings').then(function (row) {
            const box = document.getElementById('health-set-dedupe');
            if (box) box.checked = !!row.auto;
        }).catch(function () {});
        const box = document.getElementById('health-bridge-status');
        const connected = bridge && bridge.connected;
        box.innerHTML = '<span class="dot" style="background:' + (connected ? 'var(--ok)' : 'var(--warn)') + '"></span><div>'
            + (connected ? 'Connected' : 'Not connected')
            + '<small>' + esc((bridge && (bridge.last_sync_label || bridge.empty_reason)) || 'No sync yet') + '</small></div>';
        const weight = document.getElementById('health-weight-input');
        if (weight) {
            const metric = display.units === 'metric';
            weight.placeholder = metric ? 'Weight, kilograms' : 'Weight, pounds';
            weight.max = metric ? '680' : '1500';
        }
    }

    function paint(data) {
        board = data;
        paintHero(data);
        document.getElementById('health-metrics').innerHTML = (data.cards || []).map(metricCard).join('')
            + '<div class="g-panel health-reminders">' + panelHead('list-checks', 'Health reminders', 'Today') + paintReminders(data.reminders) + '</div>';
        document.getElementById('health-mid').innerHTML = paintSleep(data.sleep) + paintBp(data.bp) + paintWeek(data.week);
        document.getElementById('health-bottom').innerHTML = paintDays(data.day_list || { days: [] });
        document.getElementById('health-sources').innerHTML = '<b>RANGE SOURCES</b> ' + esc(data.sources || '');
        fillSettings(data.display, data.bridge);
        if (data.bridge && data.bridge.last_error) {
            showBanner('Health data could not be refreshed. ' + data.bridge.last_error, true);
        }
        document.querySelectorAll('[data-glass-settings]').forEach(function (button) {
            button.addEventListener('click', function () {
                const drawer = document.getElementById('health-settings');
                if (drawer) drawer.hidden = false;
            });
        });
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
        const reason = alert ? '<p class="mc-note">' + esc(alert) + '</p>' : '';
        card.innerHTML = panelHead('activity', 'Bridge setup') + '<div class="g-panel-body">' + reason + steps.map(function (step) {
            const word = step.done ? 'Done' : 'Not yet';
            const detail = step.key === 'last_sync' && step.done ? localStamp(step.detail) : (step.detail || '');
            return '<div class="g-row"><span>' + esc(step.label) + '</span><span>' + word + '</span></div>'
                + '<p class="mc-note">' + esc(detail) + '</p>';
        }).join('') + '</div>';
    }

    function localStamp(value) {
        if (!value) return '';
        const text = String(value);
        const iso = text.indexOf('T') >= 0 ? text : text.replace(' ', 'T') + 'Z';
        const date = new Date(iso);
        if (Number.isNaN(date.getTime())) return text;
        return date.toLocaleString();
    }

    function paintMindfulness(summary) {
        const card = document.getElementById('health-mindfulness');
        if (!card) return;
        const sessions = (summary && summary.mindfulness) || [];
        const empty = (summary && summary.empty && summary.empty.mindfulness) || 'No mindfulness sessions in this range.';
        card.innerHTML = panelHead('brain', 'Mindfulness') + '<div class="g-panel-body">'
            + (sessions.length
                ? sessions.slice(0, 8).map(function (row) {
                    const title = row.title || row.session_type || 'Session';
                    const minutes = row.duration_min === null || row.duration_min === undefined ? '' : Math.round(row.duration_min) + ' min';
                    return '<div class="g-row"><span>' + esc(title) + '</span><span>' + esc([minutes, localStamp(row.started_at)].filter(Boolean).join(' · ')) + '</span></div>';
                }).join('')
                : '<p class="mc-note">' + esc(empty) + '</p>')
            + '</div>';
    }

    function formatDistance(meters, units) {
        const n = Number(meters);
        if (!Number.isFinite(n)) return '';
        const metric = units && (units.system === 'metric' || units.weight === 'kg' || units.distance === 'km');
        return metric ? (n / 1000).toFixed(2) + ' km' : (n / 1609.344).toFixed(2) + ' mi';
    }

    /** The day it was where it was recorded. */
    function localDay(row) {
        const at = Date.parse(String(row.started_at).replace(' ', 'T') + 'Z') + (row.zone_offset_minutes || 0) * 60000;
        return Number.isNaN(at) ? '' : new Date(at).toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric', timeZone: 'UTC' });
    }

    function paintSummary(summary) {
        const empty = (summary && summary.empty) || {};
        const week = (summary && summary.week) || {};
        const activities = (summary && summary.activities) || [];
        const units = (summary && summary.units) || (board && board.units) || {};
        const anyWeek = week.rides || week.runs || week.walks || week.hikes || week.other || week.distance_m;
        const dist = week.distance_m ? formatDistance(week.distance_m, units) : '';
        const counts = anyWeek ? [week.rides + ' rides', week.runs + ' runs', week.walks + ' walks', week.hikes + ' hikes', dist].filter(Boolean).join(' · ') : '';
        const list = activities.length
            ? activities.map(function (row) {
                const rowDist = row.distance_m ? formatDistance(row.distance_m, units) : '';
                const hrText = row.avg_hr ? Math.round(row.avg_hr) + ' bpm' : '';
                return '<div class="g-row"><span>' + esc(row.title) + '</span><span>' + esc([localDay(row), row.sport, rowDist, hrText].filter(Boolean).join(' · ')) + '</span></div>';
            }).join('')
            : '<p class="mc-note">' + esc((rangeDays !== 365 && rangeDays !== 0 && empty.activities) || 'No Strava activities in this range.') + '</p>';
        const card = document.getElementById('health-strava');
        if (card) {
            card.innerHTML = panelHead('activity', 'Strava') + '<div class="g-panel-body">'
                + (counts ? '<p class="mc-note">This week: ' + esc(counts) + '</p>' : '') + list + '</div>';
        }
        paintMindfulness(summary);
        paintSetup(summary);
    }

    function paintWorkouts(payload) {
        const list = (payload && payload.workouts) || [];
        const box = document.getElementById('health-workouts');
        if (!box) return;
        box.innerHTML = list.length
            ? list.map(function (item) {
                return '<div class="g-row"><span>' + esc(item.title) + '</span><span>' + esc([item.minutes + ' min', item.from].filter(Boolean).join(' · ')) + '</span></div>';
            }).join('')
            : '<p class="mc-note">No workouts stored.</p>';
    }

    function paintMeals(payload) {
        const list = (payload && payload.meals) || [];
        const box = document.getElementById('health-meals');
        if (!box) return;
        box.innerHTML = list.length
            ? list.map(function (meal) {
                const where = meal.eaten_out ? (meal.place || 'Out') : (meal.place || 'At home');
                const cost = meal.cost === null || meal.cost === undefined ? '' : ' · $' + meal.cost;
                return '<div class="g-row"><span>' + esc(meal.meal_type) + ' · ' + esc(meal.description) + '</span><span>' + esc(meal.date) + ' · ' + esc(where) + esc(cost) + '</span></div>';
            }).join('')
            : '<p class="mc-note">No meals logged in this range.</p>';
    }

    function paintMeds(payload) {
        const rows = (payload && payload.medications) || [];
        const box = document.getElementById('health-meds');
        if (!box) return;
        box.innerHTML = rows.length
            ? rows.map(function (row) {
                const detail = [row.dose, row.schedule].filter(Boolean).join(' · ');
                return '<div class="g-row"><span>' + esc(row.name) + '</span><span>' + esc(detail) + '</span></div>';
            }).join('')
            : '<p class="mc-note">No active medications.</p>';
    }

    function paintAppointments(payload) {
        const rows = (payload && payload.appointments) || [];
        const box = document.getElementById('health-appts');
        if (!box) return;
        box.innerHTML = rows.length
            ? rows.map(function (row) {
                const detail = [row.specialty, row.location].filter(Boolean).join(' · ');
                return '<div class="g-row"><span>' + esc(row.provider) + (detail ? ' · ' + esc(detail) : '') + '</span><span>' + esc(row.starts_at) + '</span></div>';
            }).join('')
            : '<p class="mc-note">No upcoming appointments.</p>';
    }

    function loadLogs() {
        const long = rangeDays === 365 || rangeDays === 0;
        return Promise.all([
            window.LD.api.get('/health/summary?days=' + (long ? 90 : rangeDays === 1 ? 7 : rangeDays)),
            window.LD.api.get('/health/workouts'),
            window.LD.api.get('/health/meal-log'),
            window.LD.api.get('/health/medications?active=1'),
            window.LD.api.get('/health/appointments?upcoming=1'),
            long ? window.LD.api.get('/strava/activities?limit=50&days=' + rangeDays) : null,
        ]).then(function (parts) {
            if (parts[5]) parts[0].activities = parts[5].activities;
            paintSummary(parts[0] || {});
            paintWorkouts(parts[1] || {});
            paintMeals(parts[2] || {});
            paintMeds(parts[3] || {});
            paintAppointments(parts[4] || {});
        });
    }

    function load() {
        hideErrors();
        if (window.HealthTrend) window.HealthTrend.show(rangeDays);
        return window.LD.api.get('/health/board?days=' + rangeDays).then(function (data) {
            paint(data);
            return loadLogs();
        }).catch(function (err) {
            const detail = err && err.message ? err.message : 'Health data could not be refreshed.';
            const banner = 'Health data could not be refreshed. ' + detail;
            showBanner(banner, true);
            showModal('The dashboard could not load the latest health store. Values already on screen may be out of date. Try again, or dismiss and keep the values already shown.');
        });
    }

    function hideButton(row) {
        if (!row || !row.id) return '';
        if (row.hidden) {
            return '<button type="button" class="g-iconbtn" data-restore="' + esc(row.id) + '" aria-label="Restore">' + icon('rotate-ccw') + '</button>';
        }
        return '<button type="button" class="g-iconbtn" data-hide="' + esc(row.id) + '" aria-label="Hide">' + icon('eye-off') + '</button>';
    }

    /** The readings a day lists one by one. Two apps that sent the same one show here as two rows. */
    const READING_ICONS = { glucose: 'droplet', weight: 'scale', blood_pressure: 'heart-pulse', snore: 'moon', apnea: 'moon' };

    function readingTime(row) {
        const at = Date.parse(String(row.started_at).replace(' ', 'T') + 'Z') + (row.zone_offset_minutes || 0) * 60000;
        return Number.isNaN(at) ? '' : new Date(at).toLocaleTimeString('en-US', { hour: 'numeric', minute: '2-digit', timeZone: 'UTC' });
    }

    function readingLabel(row) {
        const kind = row.kind || '';
        if (row.text) return row.text;
        if (kind === 'glucose') {
            return (row.value != null ? row.value + ' mg/dL' : 'Glucose') + (row.context ? ' · ' + String(row.context).replace(/_/g, ' ') : '');
        }
        if (kind === 'snore') return (row.value != null ? row.value + ' min snoring' : 'Snoring');
        if (kind === 'apnea') return (row.value != null ? row.value + ' events/h' : 'Apnea');
        if (kind === 'exercise') return (row.value != null ? row.value + ' min' : 'Exercise');
        if (kind === 'mindfulness') return (row.value != null ? row.value + ' min' : 'Mindfulness');
        return (row.value != null ? String(row.value) : kind);
    }

    function paintDay(payload) {
        const cards = (payload.cards || []).map(metricCard).join('');
        const exerciseByStart = {};
        (payload.exercise || []).forEach(function (row) {
            if (row.started_at) exerciseByStart[row.started_at] = row;
        });
        const workouts = (payload.workouts || []).map(function (row) {
            const sample = exerciseByStart[row.started_at] || {};
            return '<div class="g-row">' + icon('timer') + '<span>' + esc(row.title || row.exercise_type || 'Workout') + '</span><span>' + esc([(row.minutes || row.duration_min || '') + ' min', row.from].filter(Boolean).join(' · ')) + '</span>' + hideButton(sample) + '</div>';
        }).join('');
        const hiddenExercise = (payload.exercise || []).filter(function (row) { return row.hidden; }).map(function (row) {
            return '<div class="g-row">' + icon('timer') + '<span>' + esc(row.title || row.exercise_type || 'Workout') + ' · hidden</span><span>' + esc(row.duration_min || '') + ' min</span>' + hideButton(row) + '</div>';
        }).join('');
        const workoutRows = (workouts + hiddenExercise) || '<p class="mc-note">No workouts stored.</p>';
        const mind = (payload.mindfulness || []).map(function (row) {
            return '<div class="g-row">' + icon('moon') + '<span>' + esc(row.title || 'Mindfulness') + (row.hidden ? ' · hidden' : '') + '</span><span>' + esc(row.duration_min || '') + '</span>' + hideButton(row) + '</div>';
        }).join('') || '<p class="mc-note">No mindfulness sessions</p>';
        const extras = (payload.readings || []).filter(function (row) {
            return Object.prototype.hasOwnProperty.call(READING_ICONS, row.kind);
        }).map(function (row) {
            return '<div class="g-row">' + icon(READING_ICONS[row.kind]) + '<span>' + esc(readingLabel(row)) + (row.hidden ? ' · hidden' : '') + '</span><span>' + esc([readingTime(row), row.from].filter(Boolean).join(' · ')) + '</span>' + hideButton(row) + '</div>';
        }).join('');
        document.getElementById('health-day-body').innerHTML =
            '<div class="health-metrics">' + cards + '</div>'
            + extras
            + '<div class="modal-split"><div class="g-panel">' + panelHead('timer', 'Workouts') + '<div class="g-panel-body">' + workoutRows + '</div></div>'
            + '<div class="g-panel">' + panelHead('brain', 'Mindfulness') + '<div class="g-panel-body">' + mind + '</div></div></div>';
    }

    function closeDayModal() {
        const modal = document.getElementById('health-day-modal');
        if (!modal) return;
        dayLoadSeq += 1;
        modal.hidden = true;
        openDay = null;
        if (lastFocus && lastFocus.focus) lastFocus.focus();
        lastFocus = null;
    }

    function openDayModal(day, opener) {
        openDay = day;
        dayAsOf = false;
        dayShowHidden = false;
        lastFocus = opener || document.activeElement;
        const modal = document.getElementById('health-day-modal');
        modal.hidden = false;
        document.getElementById('health-day-title').textContent = day;
        document.querySelectorAll('#health-day-mode button').forEach(function (btn) {
            btn.classList.toggle('on', btn.getAttribute('data-asof') === '0');
        });
        const hiddenToggle = document.getElementById('health-day-hidden');
        if (hiddenToggle) hiddenToggle.checked = false;
        const dialog = modal.querySelector('[role="dialog"]');
        if (dialog && dialog.focus) dialog.focus();
        return refreshDay();
    }

    function refreshDay() {
        const day = openDay;
        if (!day) return Promise.resolve();
        const seq = ++dayLoadSeq;
        const asOf = dayAsOf;
        return window.LD.api.get('/health/board/day/' + encodeURIComponent(day) + '?as_of=' + (asOf ? '1' : '0') + (dayShowHidden ? '&include_hidden=1' : '')).then(function (payload) {
            if (seq !== dayLoadSeq || openDay !== day) return;
            document.getElementById('health-day-when').textContent = payload.weekday || '';
            document.getElementById('health-day-title').textContent = payload.date_label || day;
            const hint = document.querySelector('#health-day-modal .hint');
            if (hint) {
                hint.textContent = 'Last known adds the newest value on or before ' + (payload.date_label || day) + ', with the date it was recorded.';
            }
            paintDay(payload);
        }).catch(function (err) {
            if (seq !== dayLoadSeq || openDay !== day) return;
            showBanner(err && err.message ? err.message : 'Could not load that day.', true);
        });
    }

    document.getElementById('health-range').addEventListener('click', function (event) {
        const button = event.target.closest('[data-days]');
        if (!button) return;
        rangeDays = Number(button.getAttribute('data-days'));
        document.querySelectorAll('#health-range button').forEach(function (btn) {
            btn.classList.toggle('on', btn === button);
        });
        load();
    });

    document.getElementById('health-bottom').addEventListener('click', function (event) {
        const more = event.target.closest('#health-days-more');
        if (more && dayCursor) {
            window.LD.api.get('/health/board/days?limit=12&before=' + encodeURIComponent(dayCursor)).then(function (payload) {
                document.getElementById('health-bottom').innerHTML = paintDays(payload, true);
            }).catch(function (err) { showBanner(err.message, true); });
            return;
        }
        const row = event.target.closest('[data-day]');
        if (row) openDayModal(row.getAttribute('data-day'), row);
    });

    document.getElementById('health-bottom').addEventListener('keydown', function (event) {
        if (event.key !== 'Enter' && event.key !== ' ') return;
        const row = event.target.closest('[data-day]');
        if (!row) return;
        event.preventDefault();
        openDayModal(row.getAttribute('data-day'), row);
    });

    document.getElementById('health-day-modal').addEventListener('click', function (event) {
        if (event.target.closest('[data-close]') || event.target.id === 'health-day-modal') {
            closeDayModal();
        }
        const mode = event.target.closest('[data-asof]');
        if (mode) {
            dayAsOf = mode.getAttribute('data-asof') === '1';
            document.querySelectorAll('#health-day-mode button').forEach(function (btn) {
                btn.classList.toggle('on', btn === mode);
            });
            refreshDay();
        }
    });

    const hiddenToggle = document.getElementById('health-day-hidden');
    if (hiddenToggle) {
        hiddenToggle.addEventListener('change', function () {
            dayShowHidden = hiddenToggle.checked;
            refreshDay();
        });
    }

    document.getElementById('health-day-modal').addEventListener('click', function (event) {
        const hide = event.target.closest('[data-hide]');
        if (hide) {
            window.LD.api.post('/health/readings/hide', { id: Number(hide.getAttribute('data-hide')) }).then(function () {
                return refreshDay();
            }).catch(function (err) { showLogError(err); });
        }
        const restore = event.target.closest('[data-restore]');
        if (restore) {
            window.LD.api.post('/health/readings/restore', { id: Number(restore.getAttribute('data-restore')) }).then(function () {
                return refreshDay();
            }).catch(function (err) { showLogError(err); });
        }
    });

    document.addEventListener('keydown', function (event) {
        if (event.key !== 'Escape') return;
        const modal = document.getElementById('health-day-modal');
        if (modal && !modal.hidden) closeDayModal();
    });

    document.getElementById('health-error-dismiss').addEventListener('click', function () {
        document.getElementById('health-error-modal').hidden = true;
    });
    document.getElementById('health-error-retry').addEventListener('click', load);

    document.getElementById('health-settings-form').addEventListener('submit', function (event) {
        event.preventDefault();
        const dedupe = document.getElementById('health-set-dedupe');
        Promise.all([
            window.LD.api.post('/health/display', {
                units: document.getElementById('health-set-units').value,
                ranges_source: document.getElementById('health-set-ranges').value,
                goal_steps: Number(document.getElementById('health-set-steps').value),
                goal_sleep_hours: Number(document.getElementById('health-set-sleep').value),
                water_unit: document.getElementById('health-set-water-unit').value,
                goal_water: Number(document.getElementById('health-set-water').value),
                goal_water_unit: document.getElementById('health-set-water').dataset.unit,
                show_stale: document.getElementById('health-set-stale').checked,
            }),
            dedupe ? window.LD.api.post('/health/workouts/dedupe-settings', { auto: dedupe.checked }) : Promise.resolve(),
        ]).then(function () {
            document.getElementById('health-settings').hidden = true;
            load();
        }).catch(function (err) { showBanner(err.message, false); });
    });

    function bindForm(id, build) {
        const form = document.getElementById(id);
        if (!form) return;
        form.addEventListener('submit', function (event) {
            event.preventDefault();
            window.LD.api.post(build.path, build.body(new FormData(event.target))).then(function () {
                event.target.reset();
                return load();
            }).catch(function (err) { showLogError(err); });
        });
    }

    bindForm('health-bp-form', {
        path: '/health/blood-pressure',
        body: function (data) {
            const body = { systolic: Number(data.get('systolic')), diastolic: Number(data.get('diastolic')) };
            if (data.get('pulse')) body.pulse = Number(data.get('pulse'));
            return body;
        },
    });
    bindForm('health-body-form', {
        path: '/health/body',
        body: function (data) {
            const raw = Number(data.get('weight'));
            const metric = board && board.display && board.display.units === 'metric';
            return { weight_lb: metric ? raw * 2.2046226218 : raw };
        },
    });
    bindForm('health-workout-form', {
        path: '/health/workouts',
        body: function (data) {
            const body = { title: data.get('title'), minutes: Number(data.get('minutes')) };
            if (data.get('note')) body.note = data.get('note');
            if (data.get('start')) body.start = data.get('start');
            if (data.get('end')) body.end = data.get('end');
            if (data.get('type')) body.type = data.get('type');
            if (data.get('distance_m')) body.distance_m = Number(data.get('distance_m'));
            if (data.get('calories')) body.calories = Number(data.get('calories'));
            if (data.get('source')) body.source = data.get('source');
            if (data.get('origin_pkg')) body.origin_pkg = data.get('origin_pkg');
            return body;
        },
    });
    bindForm('health-glucose-form', {
        path: '/health/glucose',
        body: function (data) {
            return { mg_dl: Number(data.get('mg_dl')), context: data.get('context') || 'random' };
        },
    });
    bindForm('health-sleep-night-form', {
        path: '/health/sleep-nights',
        body: function (data) {
            const body = { day: data.get('day') };
            if (data.get('snore_min')) body.snore_min = Number(data.get('snore_min'));
            if (data.get('apnea_ahi')) body.apnea_ahi = Number(data.get('apnea_ahi'));
            return body;
        },
    });
    bindForm('health-meal-form', {
        path: '/health/meal-log',
        body: function (data) {
            const body = {
                meal_type: data.get('meal_type'),
                description: data.get('description'),
                eaten_out: data.get('eaten_out') === 'on',
            };
            if (data.get('place')) body.place = data.get('place');
            if (data.get('cost')) body.cost = Number(data.get('cost'));
            return body;
        },
    });
    bindForm('health-med-form', {
        path: '/health/medications',
        body: function (data) {
            const body = { name: data.get('name') };
            if (data.get('dose')) body.dose = data.get('dose');
            if (data.get('schedule')) body.schedule = data.get('schedule');
            return body;
        },
    });
    bindForm('health-appt-form', {
        path: '/health/appointments',
        body: function (data) {
            const body = { provider: data.get('provider'), starts_at: data.get('starts_at') };
            if (data.get('specialty')) body.specialty = data.get('specialty');
            if (data.get('location')) body.location = data.get('location');
            return body;
        },
    });

    const sync = document.getElementById('health-sync');
    if (sync) {
        sync.addEventListener('click', function () {
            window.LD.api.post('/health/sync', {}).then(load).catch(function (err) { showBanner(err.message, false); });
        });
    }

    window.HealthPage = {
        formatMetric: function (metric, value, unit, units) {
            const n = Number(value);
            if (!Number.isFinite(n)) return '';
            const system = units && (units.system || (units.weight === 'kg' ? 'metric' : 'imperial'));
            if (metric === 'speed') {
                const shown = system === 'metric' ? n * 3.6 : n * 2.2369362920544;
                return shown.toFixed(1) + ' ' + (system === 'metric' ? 'km/h' : 'mph');
            }
            if (metric === 'sleep') {
                const minutes = Math.round(n);
                const hours = Math.floor(minutes / 60);
                const rest = minutes % 60;
                if (hours && rest) return hours + ' h ' + rest + ' min';
                if (hours) return hours + ' h';
                return rest + ' min';
            }
            return String(value);
        },
        dayLabel: function (day, today) { return day === today ? 'Today' : day; },
        setupCardVisible: setupCardVisible,
        bridgeError: bridgeError,
        openDayModal: openDayModal,
        closeDayModal: closeDayModal,
        refreshDay: refreshDay,
        load: load,
    };

    load();
})();
