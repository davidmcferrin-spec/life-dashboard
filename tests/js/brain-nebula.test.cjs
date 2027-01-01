const test = require('node:test');
const assert = require('node:assert/strict');
const N = require('../../public/assets/js/brain-nebula.js');

const tree = [
    { id: 1, name: '01 Home', children: [{ id: 3, name: 'Garden', children: [{ id: 4, name: 'Seeds', children: [] }] }] },
    { id: 2, name: '2026', children: [] },
];
function vault(count) {
    const nodes = [];
    for (let i = 1; i <= count; i += 1) nodes.push({ id: i, title: 'Page ' + i, folder_id: [1, 2, 3, 4, null][i % 5] });
    return nodes;
}
const ready = (w = 1000, h = 600) => {
    const cam = N.camera(w, h);
    for (let i = 0; i < 400; i += 1) cam.step(50, new Set(), { still: false });
    cam.update();
    return cam;
};

test('a top folder is one nebula, and its number is left off', () => {
    const map = N.layout(vault(20), [], tree);
    assert.deepEqual(map.groups.map((g) => [g.name, g.n]), [['Home', 12], ['2026', 4], ['No folder', 4]]);
    assert.deepEqual(map.groups[0].subs.map((s) => [s.name, s.n]), [['Garden', 8]]);
    assert.equal(N.plainName('04 Travel'), 'Travel');
    assert.equal(N.plainName('04'), '04');
    const twins = [{ id: 1, name: '01 Notes', children: [] }, { id: 2, name: 'Notes', children: [] }];
    assert.deepEqual(N.layout(vault(7), [], twins).groups.map((g) => g.name), ['01 Notes', 'Notes', 'No folder']);
});

test('the same vault gives the same picture, and nebulas stay apart and inside', () => {
    const nodes = vault(400);
    const a = N.layout(nodes, [], tree);
    const b = N.layout(nodes.slice().reverse(), [], tree);
    a.pages.forEach((page) => assert.deepEqual(page.p, b.byId.get(page.id).p));
    a.pages.forEach((page) => {
        assert.ok(N.len(N.sub(page.p, page.f.p)) <= page.f.r * 1.01);
        assert.ok(N.len(page.p) < 1.5);
        assert.ok(page.p.every(Number.isFinite));
    });
    for (let i = 0; i < a.groups.length; i += 1) {
        for (let j = i + 1; j < a.groups.length; j += 1) {
            assert.ok(N.len(N.sub(a.groups[i].p, a.groups[j].p)) > (a.groups[i].r + a.groups[j].r) * 0.9);
        }
    }
});

test('a new page leaves the other folders nearly where they were', () => {
    const before = N.layout(vault(40), [], tree);
    const after = N.layout(vault(41), [], tree);
    after.groups.forEach((g, i) => {
        assert.equal(g.key, before.groups[i].key);
        assert.ok(N.len(N.sub(g.p, before.groups[i].p)) < 0.08);
    });
});

test('an empty vault and an unknown folder do not break the layout', () => {
    assert.deepEqual(N.layout([], [], []).pages, []);
    assert.equal(N.layout([{ id: 1, title: '', folder_id: 99 }], [], []).groups[0].name, 'No folder');
});

test('links are drawn once, and both directions are kept', () => {
    const map = N.layout(vault(5), [{ from: 1, to: 2 }, { from: 2, to: 1 }, { from: 1, to: 2 }, { from: 3, to: 3 }, { from: 1, to: 77 }, { from: 1, to: 3 }], tree);
    assert.equal(map.links.length, 2);
    assert.equal(map.links[0].both, true);
    assert.equal(map.links[1].both, false);
    assert.equal(map.byId.get(1).l.length, 2);
    const link = map.links[0];
    N.along(link, 0).forEach((v, i) => assert.ok(Math.abs(v - link.a.p[i]) < 1e-9));
    N.along(link, 0, true).forEach((v, i) => assert.ok(Math.abs(v - link.b.p[i]) < 1e-9));
});

test('dragging moves the near side with the hand', () => {
    const cam = ready();
    const near = N.add(cam.eye, cam.axes.f, cam.now.d - 0.6);
    const was = cam.project(near);
    cam.turn(60, 0);
    for (let i = 0; i < 200; i += 1) cam.step(50, new Set());
    cam.update();
    assert.ok(cam.project(near)[0] > was[0]);
    const level = cam.project(near);
    cam.turn(0, 60);
    for (let i = 0; i < 200; i += 1) cam.step(50, new Set());
    cam.update();
    assert.ok(cam.project(near)[1] > level[1]);
});

test('what is under the pointer stays there while zooming', () => {
    const cam = ready();
    const { r, u } = cam.axes;
    const target = N.add(N.add(cam.now.t, r, 0.4), u, 0.2);
    const [x, y] = cam.project(target);
    cam.zoom(0.5, x, y);
    for (let i = 0; i < 200; i += 1) cam.step(50, new Set());
    cam.update();
    const at = cam.project(target);
    assert.ok(Math.abs(at[0] - x) < 1 && Math.abs(at[1] - y) < 1);
});

test('keys fly, the edge holds, and home comes back the short way', () => {
    const cam = ready();
    const from = [...cam.goal.t];
    assert.equal(cam.step(50, new Set(['w'])), true);
    assert.ok(N.len(N.sub(cam.goal.t, from)) > 0);
    for (let i = 0; i < 900; i += 1) cam.step(50, new Set(['d', 'shift']));
    assert.ok(N.len(cam.goal.t) < 2.3);
    cam.turn(5000, 0);
    const turned = cam.goal.yaw;
    cam.home();
    assert.ok(Math.abs(cam.goal.yaw - turned) <= Math.PI + 1e-6);
    for (let i = 0; i < 400; i += 1) cam.step(50, new Set());
    assert.equal(cam.step(50, new Set()), false);
});

const row = (id, more) => ({ id, page_id: 5, area: '', verb: 'read', actor: 'ai', source: 'Claude', at: '2026-01-01 10:00:0' + (id % 10), ...more });

test('opening the page does not set off what happened before', () => {
    const take = N.inbox();
    assert.deepEqual(take([row(3), row(2), row(1)]), []);
    assert.deepEqual(take([row(3)]), []);
    assert.deepEqual(take([row(9, { page_id: 6 }), row(4), row(3)]).map((r) => r.id), [4, 9]);
    const quiet = N.inbox();
    quiet([]);
    assert.equal(quiet([row(1)]).length, 1);
});

test('the two rows of one write count once, under the name of the key', () => {
    const both = N.once([row(1, { verb: 'write', source: 'Agent' }), row(2, { verb: 'write' })]);
    assert.deepEqual(both.map((r) => r.source), ['Claude']);
    assert.equal(N.once([row(1), row(2, { source: 'Grok' })]).length, 2);
    assert.equal(N.once([row(1), row(9)]).length, 2);
    assert.equal(N.once([row(1), row(2, { actor: 'user', source: 'You' })]).length, 2);
});

test('a server time without a zone is UTC', () => {
    assert.equal(N.stamp('2026-01-02 03:04:05'), Date.UTC(2026, 0, 2, 3, 4, 5));
    assert.equal(N.stamp('2026-01-02 03:04:05.123456'), Date.UTC(2026, 0, 2, 3, 4, 5, 123));
    assert.ok(Number.isNaN(N.stamp('')));
});

test('a replay is neither endless nor a blur', () => {
    assert.equal(N.replayGap(2), 1500);
    assert.equal(N.replayGap(100), 400);
    assert.equal(N.replayGap(500), 220);
});

test('the start of a page drops its title and ends at a paragraph', () => {
    assert.deepEqual(N.excerpt('# Plan\n\nText', 'plan'), { text: 'Text', more: false });
    assert.deepEqual(N.excerpt('# Other\n\nText', 'Plan'), { text: '# Other\n\nText', more: false });
    const cut = N.excerpt('a'.repeat(50) + '\n\n' + 'b '.repeat(50), '', 70);
    assert.deepEqual(cut, { text: 'a'.repeat(50), more: true });
    const code = N.excerpt('```\n' + 'line\n'.repeat(60) + '```', '', 100);
    assert.equal((code.text.match(/```/g) || []).length, 2);
});

test('search puts a title that starts with the words first', () => {
    const pages = [{ title: 'My garden' }, { title: 'Garden shed' }, { title: 'Car' }];
    assert.deepEqual(N.search(pages, ' gard').map((p) => p.title), ['Garden shed', 'My garden']);
    assert.deepEqual(N.search(pages, ' '), []);
});

test('the page reads the events under the name the server gives them', () => {
    const fs = require('node:fs');
    const path = require('node:path');
    const read = (file) => fs.readFileSync(path.join(__dirname, '../..', file), 'utf8');
    const route = read('src/Api/V1/ExtendedApi.php');
    assert.match(route.slice(route.indexOf("'/api/v1/pages/graph/access'")).slice(0, 200), /'events'/);
    assert.match(read('public/assets/js/brain-space.js'), /res\.events/);
});
