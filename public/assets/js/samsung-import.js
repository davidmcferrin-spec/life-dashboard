/**
 * samsung-import.js — reads a Samsung Health export (Settings → Health) in the browser and sends the
 * dashboard's own metrics to /health/ingest. The file is never uploaded: it is larger than most proxies
 * allow, and most of it is nothing the dashboard shows.
 */
'use strict';

const SamsungImport = (function () {
    const BATCH = 400;
    const NOT_AN_EXPORT = 'This is not a Samsung Health export. Look for the zip of the folder that Download personal data makes.';
    const EXERCISES = {
        1001: 'walking', 1002: 'running', 9001: 'pilates', 9002: 'yoga', 11007: 'biking', 13001: 'hiking', 14001: 'swimming',
        15002: 'strength_training', 15003: 'biking_stationary', 15004: 'rowing_machine', 15005: 'running_treadmill', 15006: 'elliptical',
    };
    const STAGES = { 40001: 'awake', 40002: 'light', 40003: 'deep', 40004: 'rem' };
    const NAMES = {
        steps: 'Steps', distance: 'Distance', active_calories: 'Active calories', total_calories: 'Total calories', floors_climbed: 'Floors',
        sleep: 'Sleep', heart_rate: 'Heart rate, one row a day', hrv: 'HRV', oxygen_saturation: 'Blood oxygen', skin_temperature: 'Skin temperature',
        weight: 'Weight', body_fat: 'Body fat', lean_body_mass: 'Lean mass', body_water: 'Body water', bmr: 'BMR', height: 'Height',
        blood_pressure: 'Blood pressure', blood_glucose: 'Blood glucose', exercise: 'Workouts', hydration: 'Water',
    };

    // ---- The zip ---------------------------------------------------------------------------------------------

    async function view(file, from, to) {
        return new DataView(await file.slice(from, to).arrayBuffer());
    }

    /** Every file in the zip, by its full name. An export has more than 65,535 files, so the 64-bit tables matter. */
    async function open(file) {
        const from = Math.max(0, file.size - 65557);
        const tail = await view(file, from, file.size);
        let at = tail.byteLength - 22;
        while (at >= 0 && tail.getUint32(at, true) !== 0x06054b50) at--;
        if (at < 0) throw new Error(NOT_AN_EXPORT);
        let size = tail.getUint32(at + 12, true);
        let start = tail.getUint32(at + 16, true);
        if (at >= 20 && tail.getUint32(at - 20, true) === 0x07064b50) {
            const where = Number(tail.getBigUint64(at - 12, true));
            const wide = await view(file, where, where + 56);
            size = Number(wide.getBigUint64(40, true));
            start = Number(wide.getBigUint64(48, true));
        }
        const list = await view(file, start, start + size);
        const text = new TextDecoder();
        const entries = new Map();
        for (let i = 0; i + 46 <= list.byteLength && list.getUint32(i, true) === 0x02014b50;) {
            const name = list.getUint16(i + 28, true);
            const extra = list.getUint16(i + 30, true);
            const entry = { file, method: list.getUint16(i + 10, true), packed: list.getUint32(i + 20, true), offset: list.getUint32(i + 42, true) };
            const full = list.getUint32(i + 24, true);
            const wide = 0xffffffff;
            for (let e = i + 46 + name; e + 4 <= i + 46 + name + extra; e += 4 + list.getUint16(e + 2, true)) {
                if (list.getUint16(e, true) !== 1) continue;
                let part = e + 4 + (full === wide ? 8 : 0);
                if (entry.packed === wide) { entry.packed = Number(list.getBigUint64(part, true)); part += 8; }
                if (entry.offset === wide) entry.offset = Number(list.getBigUint64(part, true));
            }
            entries.set(text.decode(new Uint8Array(list.buffer, i + 46, name)), entry);
            i += 46 + name + extra + list.getUint16(i + 32, true);
        }
        return entries;
    }

    async function read(entry) {
        const head = await view(entry.file, entry.offset, entry.offset + 30);
        const start = entry.offset + 30 + head.getUint16(26, true) + head.getUint16(28, true);
        const body = entry.file.slice(start, start + entry.packed);
        if (entry.method === 0) return body.text();
        if (entry.method !== 8) throw new Error('This zip is packed in a way that a browser cannot read. Zip the folder again.');
        return new Response(body.stream().pipeThrough(new DecompressionStream('deflate-raw'))).text();
    }

    // ---- The tables ------------------------------------------------------------------------------------------

    function cells(line) {
        if (!line.includes('"')) return line.split(',');
        const out = [];
        let cell = '';
        let quoted = false;
        for (let i = 0; i < line.length; i++) {
            const c = line[i];
            if (c === '"') {
                if (quoted && line[i + 1] === '"') { cell += c; i++; } else quoted = !quoted;
            } else if (c === ',' && !quoted) { out.push(cell); cell = ''; } else cell += c;
        }
        out.push(cell);
        return out;
    }

    /** The first line names the table and the second one the columns. A column can carry the table's name in front. */
    function* rows(text) {
        let at = text.indexOf('\n') + 1;
        let columns = null;
        while (at > 0 && at < text.length) {
            let end = text.indexOf('\n', at);
            // A line break inside quotes belongs to the cell, such as a note of two lines.
            while (end !== -1 && (text.slice(at, end).split('"').length - 1) % 2) end = text.indexOf('\n', end + 1);
            const line = text.slice(at, end === -1 ? text.length : end).replace(/\r$/, '');
            at = end === -1 ? text.length : end + 1;
            if (line === '') continue;
            const cell = cells(line);
            if (!columns) {
                columns = cell.map((name) => name.slice(name.lastIndexOf('.') + 1));
                continue;
            }
            const row = {};
            columns.forEach((name, i) => { if (name && cell[i] !== undefined && cell[i] !== '') row[name] = cell[i]; });
            yield row;
        }
    }

    const number = (value) => (value === undefined ? NaN : Number(value));
    const round = (value) => Math.round(value * 1000) / 1000;

    /** Times are UTC. An older export has them as milliseconds. */
    function time(value) {
        if (value === undefined) return NaN;
        return /^\d{9,}$/.test(value) ? Number(value) : Date.parse(value.replace(' ', 'T') + 'Z');
    }

    /** UTC-0600 in minutes. */
    function offset(row, at) {
        const m = /([+-])(\d{2}):?(\d{2})$/.exec(row.time_offset || '');
        return m ? (m[1] === '-' ? -1 : 1) * (Number(m[2]) * 60 + Number(m[3])) : -new Date(at).getTimezoneOffset();
    }

    const iso = (at) => new Date(at).toISOString().slice(0, 19) + 'Z';
    const dayOf = (at, minutes) => new Date(at + minutes * 60000).toISOString().slice(0, 10);

    /** One number for a day. The day is already the person's own, so it is kept as it is written. */
    function daily(type, id, day, values) {
        const start = Date.parse(day + 'T00:00:00Z');
        return { day, record: { type, id: id + '-' + day, start: iso(start), end: iso(start + 86400000), zone_offset_minutes: 0, ...values } };
    }

    /** One reading at its own time. */
    function reading(type, row, at, values, end) {
        const minutes = offset(row, at);
        const record = { type, id: row.datauuid, start: iso(at), zone_offset_minutes: minutes, ...values };
        if (end) record.end = iso(end);
        return { day: dayOf(end && type === 'sleep' ? end : at, minutes), record };
    }

    // Each reads one table. What the server would refuse for the whole batch is left out here.
    const TABLES = {
        // Samsung keeps a row for each device and rows for all of them together (-2), more than one after a new phone.
        'com.samsung.shealth.step_daily_trend': function (all) {
            const days = new Map();
            for (const row of all) {
                if (row.source_type !== '-2') continue;
                const day = iso(time(row.day_time)).slice(0, 10);
                if (!days.has(day) || number(row.count) > number(days.get(day).count)) days.set(day, row);
            }
            const out = [];
            days.forEach(function (row, day) {
                const count = number(row.count);
                if (count > 0 && count <= 200000) out.push(daily('steps', 'steps', day, { count }));
                if (number(row.distance) > 0) out.push(daily('distance', 'distance', day, { meters: round(number(row.distance)) }));
            });
            return out;
        },
        'com.samsung.shealth.calories_burned.details': function (all) {
            const days = new Map();
            for (const row of all) {
                const day = iso(time(row.day_time)).slice(0, 10);
                if (!days.has(day) || number(row.active_calorie) > number(days.get(day).active_calorie)) days.set(day, row);
            }
            const out = [];
            days.forEach(function (row, day) {
                const active = number(row.active_calorie);
                // Without activity nothing was worn or carried, and the rest is only what Samsung expects.
                if (!(active > 0)) return;
                out.push(daily('active_calories', 'active', day, { kcal: round(active) }));
                out.push(daily('total_calories', 'total', day, { kcal: round(active + (number(row.rest_calorie) || 0) + (number(row.tef_calorie) || 0)) }));
            });
            return out;
        },
        'com.samsung.health.floors_climbed': function (all) {
            const days = new Map();
            for (const row of all) {
                const at = time(row.start_time);
                const day = dayOf(at, offset(row, at));
                days.set(day, (days.get(day) || 0) + (number(row.floor) || 0));
            }
            return [...days].filter(([, floors]) => floors > 0).map(([day, floors]) => daily('floors_climbed', 'floors', day, { floors }));
        },
        'com.samsung.shealth.tracker.heart_rate': function (all) {
            const days = new Map();
            for (const row of all) {
                const bpm = number(row.heart_rate);
                if (!(bpm >= 20 && bpm <= 250)) continue;
                const at = time(row.start_time);
                const day = dayOf(at, offset(row, at));
                const sum = days.get(day) || { total: 0, samples: 0, min: bpm, max: bpm };
                sum.total += bpm;
                sum.samples++;
                // A single reading has 0 for its lowest and highest.
                const low = number(row.min);
                const high = number(row.max);
                sum.min = Math.min(sum.min, bpm, low >= 20 ? low : bpm);
                sum.max = Math.max(sum.max, bpm, high <= 250 ? high : bpm);
                days.set(day, sum);
            }
            return [...days].map(([day, sum]) => daily('heart_rate', 'heart', day, { mean: round(sum.total / sum.samples), min: sum.min, max: sum.max, samples: Math.min(5000, sum.samples) }));
        },
        'com.samsung.shealth.sleep': function (all, stages) {
            const out = [];
            for (const row of all) {
                const start = time(row.start_time);
                const end = time(row.end_time);
                if (!(end > start && end - start <= 36 * 3600000)) continue;
                // A night can have thousands of short stages. The server adds each kind up, so it gets the sums.
                const sums = Object.entries(stages.get(row.datauuid) || {}).filter(([, ms]) => ms > 0)
                    .map(([stage, ms]) => ({ stage, start: iso(start), end: iso(start + Math.min(ms, end - start)) }));
                out.push(reading('sleep', row, start, { stages: sums }, end));
            }
            return out;
        },
        'com.samsung.shealth.exercise': function (all) {
            const list = [];
            for (const row of all) {
                const start = time(row.start_time);
                const end = time(row.end_time);
                if (end > start && end - start <= 86400000) list.push({ row, start, end });
            }
            // The watch, the phone, and another app can each have the same walk. The longest one is kept.
            list.sort((a, b) => (b.end - b.start) - (a.end - a.start) || a.start - b.start);
            const kept = [];
            list.forEach(function (one) {
                const same = kept.some((other) => 2 * (Math.min(one.end, other.end) - Math.max(one.start, other.start)) >= one.end - one.start);
                if (!same) kept.push(one);
            });
            return kept.map(({ row, start, end }) => {
                const type = EXERCISES[row.exercise_type] || 'other_workout';
                const title = type.replace(/_/g, ' ').replace(/^./, (c) => c.toUpperCase());
                return reading('exercise', row, start, { exercise_type: type, title }, end);
            });
        },
        'com.samsung.health.weight': function (all) {
            const out = [];
            const more = { body_fat: ['body_fat', 'percent', 1, 75], fat_free_mass: ['lean_body_mass', 'kg', 10, 250], total_body_water: ['body_water', 'kg', 5, 150], basal_metabolic_rate: ['bmr', 'kcal', 500, 5000] };
            for (const row of all) {
                const at = time(row.start_time);
                const kg = number(row.weight);
                if (kg >= 20 && kg <= 400) out.push(reading('weight', row, at, { kg }));
                Object.entries(more).forEach(function ([column, [type, field, low, high]]) {
                    const value = number(row[column]);
                    if (value >= low && value <= high) out.push(reading(type, row, at, { [field]: value }));
                });
            }
            return out;
        },
        'com.samsung.health.height': (all) => [...all].map((row) => reading('height', row, time(row.start_time), { cm: number(row.height) })),
        'com.samsung.shealth.tracker.oxygen_saturation': (all) => [...all].filter((row) => number(row.spo2) >= 50)
            .map((row) => reading('oxygen_saturation', row, time(row.end_time || row.start_time), { percent: number(row.spo2) })),
        'com.samsung.health.skin_temperature': (all) => [...all].filter((row) => number(row.baseline) > 0)
            .map((row) => reading('skin_temperature', row, time(row.end_time || row.start_time), { delta_c: round(number(row.temperature) - number(row.baseline)), baseline_c: round(number(row.baseline)) })),
        'com.samsung.shealth.blood_pressure': (all) => [...all].filter((row) => number(row.systolic) > number(row.diastolic))
            .map((row) => {
                const extra = { systolic: number(row.systolic), diastolic: number(row.diastolic) };
                const pulse = number(row.pulse) || number(row.heart_rate);
                if (pulse >= 20 && pulse <= 250) extra.pulse = pulse;
                return reading('blood_pressure', row, time(row.start_time), extra);
            }),
        'com.samsung.shealth.blood_glucose': (all) => [...all].filter((row) => number(row.glucose) > 0)
            .map((row) => reading('blood_glucose', row, time(row.start_time), { mmol: number(row.glucose) })),
        'com.samsung.health.water_intake': (all) => [...all].filter((row) => number(row.amount) > 0)
            .map((row) => reading('hydration', row, time(row.start_time), { ml: number(row.amount) })),
    };

    /** The values of an hour are in a file of their own. A day gets the average of its night. */
    async function hrv(all, json) {
        const days = new Map();
        for (const row of all) {
            const entry = json.get(row.binning_data);
            if (!entry) continue;
            const at = time(row.end_time || row.start_time);
            const day = dayOf(at, offset(row, at));
            const sum = days.get(day) || { total: 0, count: 0 };
            JSON.parse(await read(entry)).forEach(function (one) {
                if (one.rmssd > 0) { sum.total += one.rmssd; sum.count++; }
            });
            days.set(day, sum);
        }
        return [...days].filter(([, sum]) => sum.count > 0).map(([day, sum]) => daily('hrv', 'hrv', day, { ms: round(sum.total / sum.count) }));
    }

    /**
     * All that the dashboard can use from an export, the oldest day first.
     * Returns { records, found: [{ name, count, from }], from, to }.
     */
    async function collect(file, say) {
        const entries = await open(file);
        const tables = new Map();
        const json = new Map();
        entries.forEach(function (entry, path) {
            const name = path.slice(path.lastIndexOf('/') + 1);
            if (name.endsWith('.csv')) tables.set(name.replace(/(\.\d+)?\.csv$/, ''), entry);
            else if (path.includes('/com.samsung.health.hrv/')) json.set(name, entry);
        });
        if (![...tables.keys()].some((name) => name.startsWith('com.samsung.'))) throw new Error(NOT_AN_EXPORT);

        const stages = new Map();
        if (tables.has('com.samsung.health.sleep_stage')) {
            for (const row of rows(await read(tables.get('com.samsung.health.sleep_stage')))) {
                const stage = STAGES[row.stage];
                if (!stage) continue;
                const night = stages.get(row.sleep_id) || {};
                night[stage] = (night[stage] || 0) + (time(row.end_time) - time(row.start_time));
                stages.set(row.sleep_id, night);
            }
        }
        const list = [];
        const names = Object.keys(TABLES).filter((name) => tables.has(name));
        for (let i = 0; i < names.length; i++) {
            say((i + 1) / (names.length + 1));
            list.push(...TABLES[names[i]](rows(await read(tables.get(names[i]))), stages));
        }
        if (tables.has('com.samsung.health.hrv')) list.push(...await hrv(rows(await read(tables.get('com.samsung.health.hrv'))), json));

        const good = list.filter((one) => one.record.id && /^\d{4}-\d{2}-\d{2}$/.test(one.day));
        good.sort((a, b) => (a.day < b.day ? -1 : a.day > b.day ? 1 : 0));
        const found = Object.entries(NAMES).map(function ([type, name]) {
            const mine = good.filter((one) => one.record.type === type);
            return { name, count: mine.length, from: mine.length ? mine[0].day : '' };
        }).filter((one) => one.count > 0);
        if (found.length === 0) throw new Error('This export has nothing that the dashboard shows.');
        return { records: good.map((one) => one.record), found, from: good[0].day, to: good[good.length - 1].day };
    }

    /** Sends them in order. post answers with what the server said. A batch that fails stops it, and starting again is safe. */
    async function send(records, post, say) {
        const total = { sent: 0, covered: 0, rejected: 0 };
        for (let i = 0; i < records.length; i += BATCH) {
            const batch = records.slice(i, i + BATCH);
            const answer = await post({ source: 'samsung_health', records: batch });
            total.sent += batch.length;
            total.covered += answer.covered || 0;
            total.rejected += answer.rejected || 0;
            say(total.sent / records.length);
        }
        return total;
    }

    return { open, read, rows, collect, send };
})();

(function () {
    const app = typeof document === 'undefined' ? null : document.getElementById('samsung-import');
    if (!app) return;
    const pick = document.getElementById('samsung-file');
    const list = document.getElementById('samsung-found');
    const go = document.getElementById('samsung-go');
    const bar = document.getElementById('samsung-bar');
    const line = document.getElementById('samsung-line');
    const error = document.getElementById('samsung-error');
    let export_ = null;
    let busy = false;

    const count = (n) => n.toLocaleString('en-US');
    const day = (value) => new Date(value + 'T12:00:00').toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' });
    function step(share, text) {
        bar.hidden = false;
        bar.value = share;
        line.textContent = text;
    }
    async function run(work) {
        busy = true;
        pick.disabled = go.disabled = true;
        error.textContent = '';
        try {
            await work();
        } catch (err) {
            line.textContent = '';
            error.textContent = err.message;
        }
        bar.hidden = true;
        busy = false;
        pick.disabled = go.disabled = false;
    }

    pick.addEventListener('change', function () {
        if (!pick.files[0]) return;
        list.replaceChildren();
        list.hidden = go.hidden = true;
        run(async function () {
            export_ = await SamsungImport.collect(pick.files[0], (share) => step(share, 'Reading the export on this device.'));
            export_.found.forEach(function (one) {
                const item = document.createElement('li');
                item.textContent = one.name + ': ' + count(one.count) + ', from ' + day(one.from);
                list.append(item);
            });
            line.textContent = 'Found ' + day(export_.from) + ' to ' + day(export_.to) + '. Nothing is sent yet.';
            list.hidden = go.hidden = false;
        });
    });

    go.addEventListener('click', function () {
        run(async function () {
            const total = await SamsungImport.send(export_.records, (body) => window.LD.api.post('/health/ingest', body),
                (share) => step(share, 'Importing, ' + Math.floor(share * 100) + '%. Keep this page open.'));
            line.textContent = 'Imported ' + count(total.sent - total.covered - total.rejected) + ' records.'
                + (total.covered ? ' The phone app already had ' + count(total.covered) + ' of them, and those stay as they were.' : '')
                + (total.rejected ? ' ' + count(total.rejected) + ' had a value that cannot be right and were left out.' : '');
        }).then(function () {
            if (error.textContent) error.textContent += ' What was sent is kept. Import again to finish it.';
        });
    });

    window.addEventListener('beforeunload', function (event) {
        if (busy && export_) event.preventDefault();
    });
})();

if (typeof module !== 'undefined') module.exports = SamsungImport;
