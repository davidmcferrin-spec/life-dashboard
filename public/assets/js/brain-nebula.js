/**
 * The Brain page's arithmetic: where every page sits, the camera, and which events are new.
 * Nothing here touches the page or WebGL, so all of it is tested in Node.
 *
 * A top-level vault folder is one nebula. Its subfolders are smaller groups inside it.
 * The same vault always gives the same picture.
 */
(function (root, factory) {
    const api = factory();
    if (typeof module !== 'undefined' && module.exports) module.exports = api;
    if (root) root.BrainNebula = api;
})(typeof window !== 'undefined' ? window : null, function () {
    const lerp = (a, b, t) => a + (b - a) * t;
    const clamp = (v, low, high) => Math.max(low, Math.min(high, v));
    const add = (a, b, k = 1) => [a[0] + b[0] * k, a[1] + b[1] * k, a[2] + b[2] * k];
    const sub = (a, b) => add(a, b, -1);
    const len = (a) => Math.hypot(a[0], a[1], a[2]);
    const dot = (a, b) => a[0] * b[0] + a[1] * b[1] + a[2] * b[2];

    /** A repeatable stream of numbers from 0 to 1. */
    function random(seed) {
        let state = (Math.imul(seed, 2654435761) ^ 0x9e3779b9) >>> 0;
        return () => {
            state = (Math.imul(state, 1664525) + 1013904223) >>> 0;
            return state / 4294967296;
        };
    }

    /** One of n points spread evenly over a ball's surface. */
    function onBall(i, n) {
        const y = 1 - 2 * (i + 0.5) / n;
        const s = Math.sqrt(Math.max(0, 1 - y * y));
        return [Math.cos(i * 2.39996) * s, y, Math.sin(i * 2.39996) * s];
    }

    /** "04 Travel" is a way to sort folders. The brain shows "Travel". */
    function plainName(name) {
        const text = String(name || '').trim();
        return text.replace(/^\d+[\s._-]+(?=\S)/, '') || text;
    }

    /** Each folder id, with the top folder and the second-level folder it is in. */
    function homes(tree) {
        const out = new Map();
        (function walk(rows, top, second) {
            (rows || []).forEach((row) => {
                const above = top || row;
                const inner = top ? (second || row) : null;
                out.set(Number(row.id), { top: above, second: inner });
                walk(row.children, above, inner);
            });
        })(tree, null, null);
        return out;
    }

    const LIMIT = 0.075;

    /** Nebula centers stay in their own half of the brain and push each other apart. */
    function settle(groups) {
        const volume = groups.reduce((sum, g) => sum + g.r ** 3, 0);
        const scale = Math.min(1, Math.cbrt(LIMIT / Math.max(volume, 1e-9)));
        const rows = Math.max(1, Math.ceil(groups.length / 2));
        groups.forEach((g, i) => {
            const rnd = random(g.seed);
            g.r *= scale;
            g.side = i % 2 ? 1 : -1;
            const along = rows === 1 ? 0 : (i >> 1) / (rows - 1) - 0.5;
            // High and low by turns, and the other way round in the other half, so none hides another.
            const high = ((i >> 1) + i) % 2 === 0;
            g.p = [g.side * (0.3 + rnd() * 0.16), 0.1 + (high ? 0.27 : -0.25) + (rnd() - 0.5) * 0.12, along * 1.55];
        });
        for (let round = 0; round < 500; round += 1) {
            for (let i = 0; i < groups.length; i += 1) {
                for (let j = i + 1; j < groups.length; j += 1) {
                    const a = groups[i];
                    const b = groups[j];
                    const way = sub(b.p, a.p);
                    const apart = len(way) || 0.01;
                    const push = (a.r + b.r) * 1.12 - apart;
                    if (push > 0) {
                        a.p = add(a.p, way, -push / apart * 0.35);
                        b.p = add(b.p, way, push / apart * 0.35);
                    }
                }
                const g = groups[i];
                const at = [(g.p[0] - g.side * 0.4) / 0.25, (g.p[1] - 0.1) / 0.42, g.p[2] / 0.82];
                const out = len(at);
                if (out > 1) g.p = [g.side * 0.4 + at[0] / out * 0.25, 0.1 + at[1] / out * 0.42, at[2] / out * 0.82];
            }
        }
    }

    /**
     * @param nodes [{id, title, folder_id}]
     * @param edges [{from, to}]
     * @param tree the nested folder list from /pages/folders
     */
    function layout(nodes, edges, tree) {
        const home = homes(tree);
        const byKey = new Map();
        nodes.forEach((node) => {
            const at = node.folder_id == null ? null : home.get(Number(node.folder_id));
            const key = at ? Number(at.top.id) : 0;
            if (!byKey.has(key)) byKey.set(key, { key, name: at ? plainName(at.top.name) : 'No folder', full: at ? String(at.top.name) : 'No folder', seed: key + 1, subs: new Map(), n: 0 });
            const group = byKey.get(key);
            const inner = at && at.second ? Number(at.second.id) : 0;
            if (!group.subs.has(inner)) group.subs.set(inner, { key: inner, name: inner ? plainName(at.second.name) : '', nodes: [] });
            group.subs.get(inner).nodes.push(node);
            group.n += 1;
        });
        // Folders go by id, so a new page never moves a folder to the other side.
        const groups = [...byKey.values()].sort((a, b) => (a.key || Infinity) - (b.key || Infinity));
        // Two folders that differ only by their number keep it.
        const names = groups.map((g) => g.name);
        groups.forEach((g) => { if (names.filter((name) => name === g.name).length > 1) g.name = g.full; });
        groups.forEach((g, i) => { g.i = i; g.r = 0.07 + 0.033 * Math.sqrt(g.n); });
        settle(groups);

        const pages = [];
        groups.forEach((g) => {
            const subs = [...g.subs.values()].sort((a, b) => a.key - b.key);
            g.subs = subs.map((s, i) => {
                const alone = subs.length === 1;
                const share = Math.cbrt(s.nodes.length / g.n);
                const r = alone ? g.r : g.r * clamp(share * 0.62, 0.2, 0.62);
                const p = alone ? g.p : add(g.p, onBall(i, subs.length), (g.r - r) * 0.95);
                s.nodes.sort((a, b) => a.id - b.id).forEach((node, j) => {
                    const rnd = random(Number(node.id));
                    pages.push({
                        id: Number(node.id),
                        title: String(node.title || 'Untitled'),
                        f: g,
                        p: add(p, onBall(j, s.nodes.length), r * (0.55 + 0.4 * rnd())),
                        ph: rnd() * 6.28,
                        l: [],
                        glow: 0,
                        write: false,
                    });
                });
                return { name: s.name, p, r, n: s.nodes.length };
            }).filter((s) => s.name !== '');
        });

        const byId = new Map(pages.map((page) => [page.id, page]));
        const drawn = new Map();
        const links = [];
        (edges || []).forEach((edge) => {
            const a = byId.get(Number(edge.from));
            const b = byId.get(Number(edge.to));
            if (!a || !b || a === b || drawn.has(a.id + '>' + b.id)) return;
            // Two pages that link to each other are one line, with both directions kept.
            const back = drawn.get(b.id + '>' + a.id);
            if (back) {
                back.both = true;
                return;
            }
            const link = { a, b, both: false };
            drawn.set(a.id + '>' + b.id, link);
            links.push(link);
            a.l.push(link);
            b.l.push(link);
        });
        links.forEach(bend);
        return { groups, pages, links, byId, size: clamp(Math.cbrt(110 / Math.max(1, pages.length)), 0.5, 1) };
    }

    /** A link inside a folder is straight. One between folders arches over. */
    function bend(link) {
        const mid = add(link.a.p, link.b.p).map((v) => v / 2);
        const far = len(sub(link.a.p, link.b.p));
        link.m = link.a.f === link.b.f ? mid : [mid[0] * 0.8, mid[1] + far * 0.16, mid[2] * 0.92];
        return link;
    }

    function along(link, t, backward) {
        const at = backward ? 1 - t : t;
        const u = 1 - at;
        return [0, 1, 2].map((i) => u * u * link.a.p[i] + 2 * u * at * link.m[i] + at * at * link.b.p[i]);
    }

    /* Camera. It always looks at a point in front of it, and eases toward its goal. */
    const TAN = 0.4663; // half of a 50 degree view
    const HOME = { t: [0, -0.02, 0], yaw: -1.02, pitch: 0.26, d: 2.35 };
    const NEAREST = 0.22;
    const FARTHEST = 7;

    function axes(c) {
        const cy = Math.cos(c.yaw);
        const sy = Math.sin(c.yaw);
        const cp = Math.cos(c.pitch);
        const sp = Math.sin(c.pitch);
        return { f: [sy * cp, -sp, -cy * cp], r: [cy, 0, sy], u: [sy * sp, cp, -cy * sp] };
    }

    function camera(width, height) {
        const cam = {
            w: width,
            h: height,
            now: { t: [...HOME.t], yaw: HOME.yaw - 0.5, pitch: 0.35, d: 5.5 },
            goal: { t: [...HOME.t], yaw: HOME.yaw, pitch: HOME.pitch, d: HOME.d },
            spin: [0, 0],
            matrix: null,
        };
        const goal = cam.goal;
        cam.homeDistance = () => HOME.d * Math.max(1, 0.92 * cam.h / cam.w, cam.w < 760 ? 1.25 : 1);
        goal.d = cam.homeDistance();

        cam.update = () => {
            const { f, r, u } = axes(cam.now);
            const eye = add(cam.now.t, f, -cam.now.d);
            const a = cam.h / (TAN * cam.w);
            const b = 1 / TAN;
            const c = (60 + 0.02) / (0.02 - 60);
            const d = 2 * 60 * 0.02 / (0.02 - 60);
            cam.eye = eye;
            cam.axes = { f, r, u };
            cam.matrix = new Float32Array([
                a * r[0], b * u[0], -c * f[0], f[0],
                a * r[1], b * u[1], -c * f[1], f[1],
                a * r[2], b * u[2], -c * f[2], f[2],
                -a * dot(r, eye), -b * dot(u, eye), c * dot(f, eye) + d, -dot(f, eye),
            ]);
        };
        /** Where a point lands on the screen, and how far away it is. Null when it is behind. */
        cam.project = (p) => {
            const m = cam.matrix;
            const w = m[3] * p[0] + m[7] * p[1] + m[11] * p[2] + m[15];
            if (w < 0.04) return null;
            return [
                ((m[0] * p[0] + m[4] * p[1] + m[8] * p[2] + m[12]) / w * 0.5 + 0.5) * cam.w,
                (0.5 - (m[1] * p[0] + m[5] * p[1] + m[9] * p[2] + m[13]) / w * 0.5) * cam.h,
                w,
            ];
        };
        /** The brain turns with the hand: the side facing you follows the pointer. */
        cam.turn = (dx, dy) => {
            goal.yaw += dx * 0.0052;
            goal.pitch = clamp(goal.pitch + dy * 0.0045, -1.35, 1.35);
        };
        cam.slide = (dx, dy) => {
            const scale = goal.d * TAN * 2 / cam.h;
            const at = axes(goal);
            goal.t = add(add(goal.t, at.r, -dx * scale), at.u, dy * scale);
        };
        /** What is under the pointer stays under it. At the nearest point it flies on through. */
        cam.zoom = (k, x, y) => {
            const next = clamp(goal.d * k, NEAREST, FARTHEST);
            const at = axes(goal);
            const half = goal.d * TAN;
            const part = 1 - next / goal.d;
            goal.t = add(goal.t, at.r, (x / cam.w * 2 - 1) * half * cam.w / cam.h * part);
            goal.t = add(goal.t, at.u, (1 - y / cam.h * 2) * half * part);
            if (goal.d * k < NEAREST) goal.t = add(goal.t, at.f, 0.05);
            goal.d = next;
        };
        cam.fly = (target, distance) => {
            goal.t = [...target];
            goal.d = distance;
            cam.spin = [0, 0];
        };
        cam.home = () => {
            cam.fly(HOME.t, cam.homeDistance());
            goal.pitch = HOME.pitch;
            goal.yaw = HOME.yaw + Math.round((goal.yaw - HOME.yaw) / (Math.PI * 2)) * Math.PI * 2;
        };
        cam.resize = (w, h) => {
            const atHome = Math.abs(goal.d - cam.homeDistance()) < 0.001;
            cam.w = w;
            cam.h = h;
            if (atHome) goal.d = cam.homeDistance();
        };
        /** One step. held is the set of keys down. Answers true while anything still moves. */
        cam.step = (dt, held, opts) => {
            const o = opts || {};
            const s = dt / 1000;
            const key = (a, b) => (held && (held.has(a) || held.has(b)) ? 1 : 0);
            const ahead = key('w', 'arrowup') - key('s', 'arrowdown');
            const side = key('d', 'arrowright') - key('a', 'arrowleft');
            const up = key('e') - key('q');
            if (ahead || side || up) {
                const speed = goal.d * 0.75 * s * (key('shift') ? 2.6 : 1);
                const at = axes(goal);
                goal.t = add(add(add(goal.t, at.f, ahead * Math.max(speed, 0.35 * s)), at.r, side * speed), at.u, up * speed);
            }
            const far = len(goal.t);
            if (far > 2.2) goal.t = goal.t.map((v) => v * 2.2 / far);
            if (!o.dragging) {
                goal.yaw += cam.spin[0] * dt;
                goal.pitch = clamp(goal.pitch + cam.spin[1] * dt, -1.35, 1.35);
                const fade = Math.exp(-dt / 260);
                cam.spin = [cam.spin[0] * fade, cam.spin[1] * fade];
            }
            const move = o.still ? 1 : 1 - Math.exp(-dt / (o.dragging ? 45 : 230));
            const turn = o.still ? 1 : 1 - Math.exp(-dt / (o.dragging ? 35 : 120));
            const now = cam.now;
            const gap = len(sub(goal.t, now.t)) + Math.abs(goal.d - now.d) + Math.abs(goal.yaw - now.yaw) + Math.abs(goal.pitch - now.pitch);
            now.t = now.t.map((v, i) => lerp(v, goal.t[i], move));
            now.d = lerp(now.d, goal.d, move);
            now.yaw = lerp(now.yaw, goal.yaw, turn);
            now.pitch = lerp(now.pitch, goal.pitch, turn);
            return gap > 0.0005 || Boolean(ahead || side || up);
        };
        return cam;
    }

    /* Events */

    /**
     * Keeps the events that have not been shown, oldest first. The first look only learns
     * where the list ends, so opening the page does not set off what happened before.
     */
    function inbox() {
        let last = null;
        return (signals) => {
            const rows = (signals || []).slice().sort((a, b) => a.id - b.id);
            const first = last === null;
            const fresh = first ? [] : rows.filter((row) => row.id > last);
            last = rows.reduce((top, row) => Math.max(top, row.id), last === null ? 0 : last);
            return once(fresh);
        };
    }

    /** One read or write is two rows in the log: the page's, and the key's. The named one is kept. */
    function once(rows) {
        const out = [];
        rows.forEach((row) => {
            const at = stamp(row.at);
            const twin = out.findIndex((o) => o.page_id === row.page_id && o.area === row.area && o.verb === row.verb
                && o.actor === row.actor && Math.abs(stamp(o.at) - at) <= 2000
                && (o.source === row.source || o.source === 'Agent' || row.source === 'Agent'));
            if (twin < 0) out.push(row);
            else if (out[twin].source === 'Agent') out[twin] = row;
        });
        return out;
    }

    /** The server sends UTC without a zone. */
    function stamp(text) {
        const raw = String(text || '').trim().replace(' ', 'T');
        return Date.parse(/(Z|[+-]\d\d:?\d\d)$/.test(raw) ? raw : raw + 'Z');
    }

    /** A whole day plays in about 40 seconds, and a quiet one does not drag. */
    function replayGap(count) {
        return clamp(40000 / Math.max(1, count), 220, 1500);
    }

    /** The start of a page's text, cut where a paragraph ends. Its own title is left off. */
    function excerpt(body, title, limit = 700) {
        let text = String(body || '').replace(/\r\n/g, '\n').replace(/^---\n[\s\S]*?\n---\n/, '').trim();
        const head = /^#\s+(.+)(?:\n|$)/.exec(text);
        if (head && head[1].trim().toLowerCase() === String(title || '').trim().toLowerCase()) text = text.slice(head[0].length).trim();
        if (text.length <= limit) return { text, more: false };
        const cut = text.lastIndexOf('\n\n', limit);
        const line = text.lastIndexOf('\n', limit);
        const word = text.lastIndexOf(' ', limit);
        let part = text.slice(0, cut > limit * 0.4 ? cut : (line > limit * 0.4 ? line : (word > 0 ? word : limit)));
        // A code block that was cut open is closed again.
        if ((part.match(/^\s*```/gm) || []).length % 2) part += '\n```';
        return { text: part, more: true };
    }

    /** Titles that start with the words come first. */
    function search(pages, words, limit = 7) {
        const q = String(words || '').trim().toLowerCase();
        if (!q) return [];
        return pages
            .map((page) => ({ page, at: page.title.toLowerCase().indexOf(q) }))
            .filter((row) => row.at >= 0)
            .sort((a, b) => (a.at === 0 ? 0 : 1) - (b.at === 0 ? 0 : 1) || a.page.title.localeCompare(b.page.title))
            .slice(0, limit)
            .map((row) => row.page);
    }

    return {
        add, sub, len, lerp, clamp, random, onBall, plainName, layout, bend, along, camera, axes,
        inbox, once, stamp, replayGap, excerpt, search, TAN,
    };
});
