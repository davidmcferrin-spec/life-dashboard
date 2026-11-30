'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const root = path.join(__dirname, '..', '..');
const script = fs.readFileSync(path.join(root, 'public/assets/js/wake-hub.js'), 'utf8');

function load() {
    const sandbox = { console };
    sandbox.globalThis = sandbox;
    vm.runInNewContext(script, sandbox);
    return sandbox.WakeHubCard;
}

test('destructive power needs an explicit confirm', () => {
    const card = load();
    for (const action of ['off', 'cycle', 'reboot', 'shutdown']) {
        assert.equal(card.destructive(action), true, action);
        const packed = card.powerBody(4, action, false);
        assert.equal(packed.body.confirm, false);
        assert.equal(packed.body.action, action);
    }
    const sent = card.powerBody(4, 'off', true, 'pdu');
    assert.equal(sent.body.confirm, true);
    assert.equal(sent.body.method, 'pdu');
    const on = card.powerBody(4, 'on', false);
    assert.equal(on.body.confirm, false);
    assert.equal(card.destructive('on'), false);
});

test('confirm copy names the machine and the action', () => {
    const card = load();
    assert.match(card.confirmCopy('Office', 'off'), /Turn off Office/);
    assert.match(card.confirmCopy('Office', 'shutdown'), /Turn off Office/);
    assert.match(card.confirmCopy('Office', 'cycle'), /Power-cycle Office/);
    assert.match(card.confirmCopy('Office', 'reboot'), /Reboot Office/);
    assert.match(card.confirmCopy('', 'off'), /this machine/);
});

test('each hub type gets the actions that type accepts', () => {
    const card = load();
    assert.equal(card.canWake('device'), true);
    assert.equal(card.canWake('roku'), false);
    assert.equal(card.actionsFor('roku').map((item) => item.action).join(','), 'on,off');
    assert.equal(card.actionsFor('plug').map((item) => item.action).join(','), 'on,off,cycle');
    assert.equal(card.actionsFor('outlet').map((item) => item.action).join(','), 'on,off,cycle');
    assert.equal(card.actionsFor('pdu').length, 0);
    assert.equal(card.actionsFor('amt').some((item) => item.action === 'shutdown'), true);
});

test('errors name an unconfigured or unreachable hub', () => {
    const card = load();
    assert.match(card.errorText({ code: 'wakehub_unconfigured', error: 'Wake Hub is not configured.' }), /not configured/);
    assert.match(card.errorText({ code: 'wakehub_unreachable', error: 'Wake Hub is unreachable at http://hub.lan:9000.' }), /unreachable/);
    assert.match(card.errorText({ code: 'wakehub_unauthorized', error: 'Wake Hub rejected the token.' }), /rejected the token/);
    assert.match(card.errorText({ code: 'confirmation_required', error: 'off can turn a machine off or cycle its power. Set confirm to true to send it.' }), /Set confirm to true/);
    assert.equal(script.includes('window.confirm'), false);
    assert.equal(script.includes('AppModal'), true);
    assert.equal(script.includes('Bearer'), false);
    assert.equal(script.includes('<svg'), false);
});

test('plug watts and the power log window follow the hub', () => {
    const card = load();
    assert.equal(card.wattsText(12.5), '12.5 W');
    assert.equal(card.wattsText(12), '12 W');
    assert.equal(card.wattsText(0), '0 W');
    assert.equal(card.wattsText(null), '');
    const face = card.plugFace({
        result: { on: true, power_w: 12.5, firmware: '1.2.3', firmware_status: 'reported' }
    });
    assert.equal(face.watts, '12.5 W');
    assert.equal(face.reach, 'On');
    assert.equal(face.firmware, 'Firmware 1.2.3');
    const aged = card.plugFace({
        result: { power_w: 12.5, power_w_at: '2026-11-30T03:00:00Z' }
    });
    assert.equal(aged.age, 'as of 2026-11-30 03:00:00 UTC');
    assert.equal(card.wattsAge('2026-11-30T03:00:00+00:00', true), 'last read failed · as of 2026-11-30 03:00:00 UTC');
    assert.equal(card.wattsAge('', true), 'last read failed');
    assert.equal(card.firmwareText({ firmware_status: 'missing' }), 'Firmware not reported');
    assert.equal(card.firmwareText({ firmware_status: '' }), '');
    assert.equal(card.plugFace({ result: { on: false, power_w: null } }).watts, '');

    const now = new Date('2026-11-30T03:00:00Z');
    const day = card.powerLogQuery('day', now);
    assert.equal(day.since, '2026-11-29T03:00:00Z');
    assert.equal(day.until, '2026-11-30T03:00:00Z');
    assert.equal(day.limit, 2000);
    assert.equal(day.offset, 0);
    assert.equal(day.newest, true);
    const week = card.powerLogQuery('week', now);
    assert.equal(week.since, '2026-11-23T03:00:00Z');
    assert.equal(week.limit, 2000);
    const quarter = card.powerLogQuery('quarter', now);
    assert.equal(quarter.limit, 2000);
    assert.equal(quarter.since, '2026-09-01T03:00:00Z');
    const older = card.powerLogQuery('older', now);
    assert.equal(older.since, '2000-01-01T00:00:00Z');
    assert.equal(older.until, '2026-09-01T03:00:00Z');
    const custom = card.powerLogQuery('custom', now, { since: '2026-11-01T00:00:00Z', until: '2026-11-02T00:00:00Z' });
    assert.equal(custom.since, '2026-11-01T00:00:00Z');
    assert.equal(custom.until, '2026-11-02T00:00:00Z');

    const query = card.encodeQuery(day);
    assert.match(query, /since=/);
    assert.match(query, /until=/);
    assert.match(query, /limit=2000/);
    assert.match(query, /offset=0/);
    assert.match(query, /newest=true/);
    assert.equal(query.includes('newest=1'), false);
    assert.equal(card.logPageContinues({ points: new Array(2000), rollups: [], has_more: true }, 2000, 0), true);
    assert.equal(card.logPageContinues({ points: new Array(12), rollups: [], has_more: false }, 2000, 0), false);
    assert.equal(card.logPageContinues({ points: new Array(2000), rollups: [], points_total: 2500, rollups_total: 0 }, 2000, 0), true);
    assert.equal(card.logPageContinues({ points: new Array(500), rollups: [], points_total: 500, rollups_total: 0 }, 2000, 0), false);
    assert.equal(card.logPageContinues({ points: new Array(10), rollups: [] }, 2000, 0), false);

    const buckets = card.chartBuckets([
        { at: '2026-11-29T00:00:00Z', mean_w: 10, high_w: 12 },
        { at: '2026-11-29T00:05:00Z', mean_w: 30, high_w: 30 }
    ], 1);
    assert.equal(buckets.length, 1);
    assert.equal(buckets[0].mean_w, 20);
    assert.equal(buckets[0].high_w, 30);
    assert.equal(card.rollupLine({
        hours: 3,
        rollups: [{ at: '2020-01-01T00:00:00Z', mean_w: 40, high_w: 40, hours: 3 }]
    }), '3 h mean 40 W · high 40 W');
    assert.equal(card.logHeaderAge({
        power_w: 12.5,
        power_w_at: '2026-11-30T03:00:00Z',
        powerFailed: true
    }), 'last read failed · as of 2026-11-30 03:00:00 UTC');
});

function loadPage() {
    const calls = [];
    const sandbox = {
        console,
        document: {
            readyState: 'complete',
            querySelectorAll() { return []; },
            addEventListener() {},
            getElementById() { return null; },
        },
        fetch(url) {
            calls.push(String(url));
            return Promise.resolve({
                ok: true,
                json: async () => ({ points: [], rollups: [], has_more: false }),
            });
        },
    };
    sandbox.globalThis = sandbox;
    vm.runInNewContext(script, sandbox);
    return { card: sandbox.WakeHubCard, calls };
}

test('readLog fetches the newest page for history and more', async () => {
    const { card, calls } = loadPage();
    assert.equal(typeof card.readLog, 'function');
    const now = new Date('2026-11-30T03:00:00Z');
    for (const range of ['day', 'week', 'quarter', 'older']) {
        const firstQuery = card.powerLogQuery(range, now);
        await card.readLog('plug:2', firstQuery);
        const first = calls[calls.length - 1];
        assert.match(first, /\/power-log\?/);
        assert.match(first, /newest=true/);
        assert.match(first, /offset=0/);
        assert.match(first, /limit=2000/);
        assert.match(first, new RegExp('since=' + encodeURIComponent(firstQuery.since)));
        assert.match(first, new RegExp('until=' + encodeURIComponent(firstQuery.until)));
        assert.equal(first.includes('newest=1'), false);
        const moreQuery = card.nextLogQuery(firstQuery);
        await card.readLog('plug:2', moreQuery);
        const more = calls[calls.length - 1];
        assert.equal(moreQuery.since, firstQuery.since);
        assert.equal(moreQuery.until, firstQuery.until);
        assert.equal(moreQuery.limit, firstQuery.limit);
        assert.equal(moreQuery.offset, firstQuery.offset + firstQuery.limit);
        assert.match(more, /newest=true/);
        assert.match(more, /offset=2000/);
        assert.equal(more.includes('newest=1'), false);
    }
});
