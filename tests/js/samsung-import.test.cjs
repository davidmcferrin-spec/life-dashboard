'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const zlib = require('node:zlib');
const Samsung = require('../../public/assets/js/samsung-import.js');

/** A zip of name: text. wide writes the 64-bit tables that an export with more than 65,535 files has. */
function zip(files, wide = false) {
    const parts = [];
    const list = [];
    let offset = 0;
    Object.entries(files).forEach(function ([name, text], i) {
        const path = Buffer.from(name);
        const raw = Buffer.from(text);
        // Both ways of storing a file.
        const body = i % 2 ? raw : zlib.deflateRawSync(raw);
        const head = Buffer.alloc(30);
        head.writeUInt32LE(0x04034b50, 0);
        head.writeUInt16LE(i % 2 ? 0 : 8, 8);
        head.writeUInt16LE(path.length, 26);
        const row = Buffer.alloc(46);
        row.writeUInt32LE(0x02014b50, 0);
        row.writeUInt16LE(i % 2 ? 0 : 8, 10);
        row.writeUInt32LE(wide ? 0xffffffff : body.length, 20);
        row.writeUInt32LE(wide ? 0xffffffff : raw.length, 24);
        row.writeUInt16LE(path.length, 28);
        row.writeUInt32LE(wide ? 0xffffffff : offset, 42);
        const extra = Buffer.alloc(wide ? 28 : 0);
        if (wide) {
            row.writeUInt16LE(28, 30);
            extra.writeUInt16LE(1, 0);
            extra.writeUInt16LE(24, 2);
            extra.writeBigUInt64LE(BigInt(raw.length), 4);
            extra.writeBigUInt64LE(BigInt(body.length), 12);
            extra.writeBigUInt64LE(BigInt(offset), 20);
        }
        parts.push(head, path, body);
        list.push(row, path, extra);
        offset += 30 + path.length + body.length;
    });
    const table = Buffer.concat(list);
    const end = Buffer.alloc(22);
    end.writeUInt32LE(0x06054b50, 0);
    end.writeUInt32LE(wide ? 0xffffffff : table.length, 12);
    end.writeUInt32LE(wide ? 0xffffffff : offset, 16);
    const more = [];
    if (wide) {
        const full = Buffer.alloc(56);
        full.writeUInt32LE(0x06064b50, 0);
        full.writeBigUInt64LE(BigInt(table.length), 40);
        full.writeBigUInt64LE(BigInt(offset), 48);
        const where = Buffer.alloc(20);
        where.writeUInt32LE(0x07064b50, 0);
        where.writeBigUInt64LE(BigInt(offset + table.length), 8);
        more.push(full, where);
    }
    return new Blob([...parts, table, ...more, end]);
}

const table = (name, columns, ...rows) => [`Samsung Health/x/com.samsung.${name}.20260102.csv`, [`com.samsung.${name},1,1`, columns.join(','), ...rows.map((row) => row.join(',') + ',')].join('\r\n') + '\r\n'];
const SLEEP = ['com.samsung.health.sleep.start_time', 'com.samsung.health.sleep.end_time', 'com.samsung.health.sleep.time_offset', 'com.samsung.health.sleep.datauuid'];
const files = Object.fromEntries([
    table('shealth.step_daily_trend', ['source_type', 'count', 'distance', 'day_time'],
        ['0', '900', '700', '2020-01-01 00:00:00.000'], ['-2', '1000', '800.5', '2020-01-01 00:00:00.000'], ['-2', '1500', '1200', '2020-01-01 00:00:00.000'],
        ['-2', '400', '300', '1577923200000']),
    table('shealth.sleep', SLEEP, ['2020-01-01 05:00:00.000', '2020-01-01 13:00:00.000', 'UTC-0600', 'night'], ['2020-01-01 05:00:00.000', '2020-01-04 13:00:00.000', 'UTC-0600', 'broken']),
    table('health.sleep_stage', ['sleep_id', 'stage', 'start_time', 'end_time'],
        ['night', '40003', '2020-01-01 06:00:00.000', '2020-01-01 06:30:00.000'], ['night', '40003', '2020-01-01 07:00:00.000', '2020-01-01 07:30:00.000'], ['night', '40001', '2020-01-01 07:30:00.000', '2020-01-01 07:31:00.000']),
    table('shealth.tracker.heart_rate', ['com.samsung.health.heart_rate.heart_rate', 'com.samsung.health.heart_rate.min', 'com.samsung.health.heart_rate.max', 'com.samsung.health.heart_rate.start_time', 'com.samsung.health.heart_rate.time_offset'],
        ['60.0', '0.0', '0.0', '2020-01-02 03:00:00.000', 'UTC-0600'], ['80.0', '55', '120', '2020-01-02 04:00:00.000', 'UTC-0600'], ['0', '', '', '2020-01-02 04:00:00.000', 'UTC-0600']),
    table('shealth.exercise', ['title', 'com.samsung.health.exercise.exercise_type', 'com.samsung.health.exercise.start_time', 'com.samsung.health.exercise.end_time', 'com.samsung.health.exercise.time_offset', 'com.samsung.health.exercise.datauuid'],
        ['"a, ""b""\nc"', '1001', '2020-01-01 18:00:00.000', '2020-01-01 19:00:00.000', 'UTC-0600', 'long'], ['', '1001', '2020-01-01 18:10:00.000', '2020-01-01 18:40:00.000', 'UTC-0600', 'same'], ['', '99999', '2020-01-01 20:00:00.000', '2020-01-01 20:20:00.000', 'UTC-0600', 'odd']),
    table('health.weight', ['weight', 'body_fat', 'start_time', 'time_offset', 'datauuid'], ['80.5', '20', '2020-01-01 13:00:00.000', 'UTC-0600', 'w'], ['0', '0', '2020-01-01 13:00:00.000', 'UTC-0600', 'none']),
    table('health.hrv', ['binning_data', 'end_time', 'time_offset'], ['h.binning_data.json', '2020-01-01 13:00:00.000', 'UTC-0600'], ['gone.json', '2020-01-01 13:00:00.000', 'UTC-0600']),
    ['Samsung Health/x/jsons/com.samsung.health.hrv/h/h.binning_data.json', JSON.stringify([{ rmssd: 30 }, { rmssd: 40 }, { rmssd: 0 }])],
    table('shealth.stress', ['score'], ['5']),
    table('shealth.blood_pressure', ['systolic', 'diastolic', 'pulse', 'start_time', 'time_offset', 'datauuid'],
        ['140', '90', '', '2020-01-01 13:00:00.000', 'UTC-0600', 'bp-none'],
        ['138', '88', '71', '2020-01-01 14:00:00.000', 'UTC-0600', 'bp-pulse']),
]);

for (const wide of [false, true]) {
    test('an export becomes the records that the dashboard takes, ' + (wide ? '64' : '32') + '-bit zip', async function () {
        const got = await Samsung.collect(zip(files, wide), () => {});
        const by = (type) => got.records.filter((one) => one.type === type);
        assert.deepEqual(by('steps').map((one) => [one.id, one.count, one.start, one.end]), [
            ['steps-2020-01-01', 1500, '2020-01-01T00:00:00Z', '2020-01-02T00:00:00Z'], ['steps-2020-01-02', 400, '2020-01-02T00:00:00Z', '2020-01-03T00:00:00Z'],
        ]);
        assert.deepEqual(by('sleep'), [{
            type: 'sleep', id: 'night', start: '2020-01-01T05:00:00Z', end: '2020-01-01T13:00:00Z', zone_offset_minutes: -360,
            stages: [{ stage: 'deep', start: '2020-01-01T05:00:00Z', end: '2020-01-01T06:00:00Z' }, { stage: 'awake', start: '2020-01-01T05:00:00Z', end: '2020-01-01T05:01:00Z' }],
        }]);
        // 03:00 UTC is still the day before in the zone it was measured in.
        assert.deepEqual(by('heart_rate').map((one) => [one.id, one.mean, one.min, one.max, one.samples]), [['heart-2020-01-01', 70, 55, 120, 2]]);
        assert.deepEqual(by('exercise').map((one) => [one.id, one.title]), [['long', 'Walking'], ['odd', 'Other workout']]);
        assert.deepEqual([by('weight').length, by('body_fat')[0].percent, by('hrv')[0].ms], [1, 20, 35]);
        assert.deepEqual(by('blood_pressure').map((one) => [one.id, one.systolic, one.diastolic, one.pulse ?? null]), [
            ['bp-none', 140, 90, null], ['bp-pulse', 138, 88, 71],
        ]);
        assert.deepEqual([got.from, got.to], ['2020-01-01', '2020-01-02']);
        assert.deepEqual(got.found[0], { name: 'Steps', count: 2, from: '2020-01-01' });
    });
}

test('another file says what to look for', async function () {
    await assert.rejects(Samsung.collect(new Blob(['not a zip']), () => {}), /not a Samsung Health export/);
    await assert.rejects(Samsung.collect(zip({ 'SamsungHealthMonitor/Sleep/EventLog.txt': 'x' }), () => {}), /not a Samsung Health export/);
    await assert.rejects(Samsung.collect(zip(Object.fromEntries([table('shealth.stress', ['score'], ['5'])])), () => {}), /nothing that the dashboard shows/);
});

test('records go in batches and the answers are added up', async function () {
    const sizes = [];
    const total = await Samsung.send(Array.from({ length: 900 }, (_, id) => ({ id })), async function (body) {
        assert.equal(body.source, 'samsung_health');
        sizes.push(body.records.length);
        return { covered: 2, rejected: 1 };
    }, () => {});
    assert.deepEqual([sizes, total], [[400, 400, 100], { sent: 900, covered: 6, rejected: 3 }]);
});
