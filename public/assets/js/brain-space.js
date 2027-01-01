/**
 * The Brain page. Draws the vault as a brain of stars with WebGL, flies the camera, and fires a
 * page's links when it is read or written. BrainNebula does the arithmetic.
 */
'use strict';

(function () {
    const box = document.getElementById('brain-space');
    const N = window.BrainNebula;
    if (!box || !N || !window.LD) return;

    const { api, esc } = window.LD;
    const { add, sub, len, lerp, clamp } = N;
    const $ = (id) => document.getElementById(id);
    const glass = $('brain-gl');
    const sky = $('brain-sky');
    const pen = sky.getContext('2d');
    const side = $('brain-side');
    const note = $('brain-note');
    const calm = window.matchMedia('(prefers-reduced-motion: reduce)');
    const still = () => calm.matches;

    const READ = [0.38, 0.84, 1];
    const WRITE = [1, 0.71, 0.34];
    const HUES = [[0.45, 0.72, 1], [0.55, 0.5, 1], [0.3, 0.85, 0.95], [0.95, 0.5, 0.82], [0.5, 0.62, 1], [1, 0.62, 0.55],
        [0.35, 0.9, 0.75], [0.75, 0.52, 1], [0.95, 0.55, 0.95], [0.4, 0.8, 1], [0.62, 0.6, 1], [0.9, 0.45, 0.65]];
    const PULSES = 160;
    const FIRED_LINKS = 40;
    const LOOK_MS = 5000;

    const cam = N.camera(Math.max(1, box.clientWidth), Math.max(1, box.clientHeight));
    let map = { groups: [], pages: [], links: [], byId: new Map(), size: 1 };
    let sel = null;
    let group = null;
    let over = null;
    let folders = [];
    let moving = 0;
    const agents = new Map();
    const pulses = [];
    const rings = [];
    const log = [];

    /* ---- picture ---- */

    /** Points are x y z size r g b a kind. Kind 0 is a star, kind 1 is haze. */
    function put(list, p, size, c, a, kind) {
        list.push(p[0], p[1], p[2], size, c[0], c[1], c[2], a, kind || 0);
    }

    /** The outline: two folded halves, the lower lobes, and the stem. */
    function brainDust() {
        const rnd = N.random(7);
        const out = [];
        const lobes = [];
        [-1, 1].forEach((s) => {
            lobes.push({ c: [s * 0.25, 0.13, -0.02], r: [0.55, 0.6, 1.02], flat: 0.225, w: 1.15, s });
            lobes.push({ c: [s * 0.4, -0.28, 0.18], r: [0.33, 0.27, 0.58], w: 0.42, s });
            lobes.push({ c: [s * 0.22, -0.46, -0.64], r: [0.32, 0.23, 0.3], w: 0.34, s, back: true });
        });
        const wide = (e, x) => (e.flat && x * e.s < 0 ? e.flat : e.r[0]);
        const inside = (p, e) => len([(p[0] - e.c[0]) / wide(e, p[0] - e.c[0]), (p[1] - e.c[1]) / e.r[1], (p[2] - e.c[2]) / e.r[2]]);
        const ripple = (p) => Math.sin(p[0] * 5.1 + Math.sin(p[1] * 4.3) * 1.7)
            + Math.sin(p[1] * 6.2 + Math.sin(p[2] * 4.9) * 1.6) + Math.sin(p[2] * 5.6 + Math.sin(p[0] * 5.7) * 1.5);
        for (let made = 0, tries = 0; made < 19000 && tries < 400000; tries += 1) {
            let pick = rnd() * 3.82;
            const e = lobes.find((lobe) => (pick -= lobe.w) <= 0) || lobes[0];
            const u = rnd() * 2 - 1;
            const turn = rnd() * 6.2832;
            const s = Math.sqrt(1 - u * u);
            const d = [Math.cos(turn) * s, u, Math.sin(turn) * s];
            const p = [e.c[0] + d[0] * wide(e, d[0]), e.c[1] + d[1] * e.r[1], e.c[2] + d[2] * e.r[2]];
            if (p[0] * e.s < 0.025 || lobes.some((q) => q !== e && inside(p, q) < 0.97)) continue;
            const fold = Math.abs(Math.sin(e.back ? p[1] * 42 : ripple(p) * 2.6));
            if (rnd() > Math.pow(1 - fold, 2.2) + 0.05) continue;
            const o = 1 - fold * 0.03 + rnd() * 0.012;
            const mix = clamp((p[2] + 1) / 2, 0, 1);
            put(out, e.c.map((c, i) => c + (p[i] - c) * o), 0.0075 + rnd() * 0.006, [lerp(0.62, 0.3, mix), lerp(0.42, 0.68, mix), 1], 0.2 + rnd() * 0.3);
            made += 1;
        }
        for (let i = 0; i < 650; i += 1) {
            const t = rnd();
            const turn = rnd() * 6.28;
            const r = 0.1 - 0.03 * t;
            put(out, [Math.cos(turn) * r, -0.42 - t * 0.62, -0.3 - t * 0.14 + Math.sin(turn) * r], 0.008, [0.45, 0.55, 1], 0.28 * (1 - t * 0.8));
        }
        for (let i = 0; i < 900; i += 1) {
            const p = N.onBall(rnd() * 900, 900).map((v) => v * (9 + rnd() * 6));
            put(out, p, 0.03 + rnd() * 0.03, [0.7, 0.8, 1], 0.35 + rnd() * 0.4);
        }
        return new Float32Array(out);
    }

    /** The soft cloud and small stars of each folder. */
    function nebulaDust() {
        const out = [];
        const many = Math.round(clamp(2200 / Math.max(1, map.groups.length), 40, 170));
        map.groups.forEach((g) => {
            const rnd = N.random(g.seed + 99);
            const spread = () => (rnd() + rnd() + rnd() + rnd() + rnd() - 2.5) / 1.1;
            for (let i = 0; i < 34; i += 1) {
                put(out, add(g.p, [spread() * g.r * 0.62, spread() * g.r * 0.5, spread() * g.r * 0.62]), g.r * (1.1 + rnd() * 0.9), g.c, 0.05, 1);
            }
            for (let i = 0; i < many; i += 1) {
                put(out, add(g.p, [spread() * g.r * 0.8, spread() * g.r * 0.7, spread() * g.r * 0.8]), 0.004 + rnd() * 0.007, g.c.map((v) => lerp(v, 1, 0.35)), 0.35 + rnd() * 0.4);
            }
        });
        return new Float32Array(out);
    }

    let gl = null;
    let draw = null;
    let linesStale = true;

    function startGl() {
        gl = glass.getContext('webgl', { antialias: true, alpha: false });
        if (!gl) return false;
        const program = (vertex, fragment) => {
            const p = gl.createProgram();
            [[gl.VERTEX_SHADER, vertex], [gl.FRAGMENT_SHADER, fragment]].forEach(([type, text]) => {
                const shader = gl.createShader(type);
                gl.shaderSource(shader, text);
                gl.compileShader(shader);
                gl.attachShader(p, shader);
            });
            gl.linkProgram(p);
            if (!gl.getProgramParameter(p, gl.LINK_STATUS)) throw new Error(gl.getProgramInfoLog(p) || 'The brain shader did not link.');
            return p;
        };
        try {
            draw = {
                points: program(
                    'attribute vec4 p;attribute vec4 c;attribute float k;uniform mat4 m;uniform float h;uniform float cap;uniform float dim;varying vec4 v;varying float vk;'
                    + 'void main(){gl_Position=m*vec4(p.xyz,1.);float w=max(gl_Position.w,.001);float s=p.w*h/w;gl_PointSize=clamp(s,1.6,cap);'
                    + 'float near=smoothstep(.03,k>.5?.5:.12,w);v=vec4(c.rgb,c.a*near*(k>.5?1.:clamp(s/1.6,.25,1.)*dim));vk=k;}',
                    'precision mediump float;varying vec4 v;varying float vk;void main(){vec2 d=gl_PointCoord-.5;float r=length(d)*2.;if(r>1.)discard;'
                    + 'float a=vk>.5?pow(1.-r,2.)*.9:exp(-r*r*5.)+smoothstep(.32,.0,r)*.7;'
                    + 'vec3 c=vk>.5?v.rgb:mix(v.rgb,vec3(1.),smoothstep(.4,.0,r)*.55);gl_FragColor=vec4(c*a*v.a,1.);}'
                ),
                lines: program(
                    'attribute vec3 p;attribute vec4 c;uniform mat4 m;varying vec4 v;void main(){gl_Position=m*vec4(p,1.);v=c;v.a*=smoothstep(.02,.2,gl_Position.w);}',
                    'precision mediump float;varying vec4 v;void main(){gl_FragColor=vec4(v.rgb*v.a,1.);}'
                ),
                brain: store(brainDust()),
                nebulas: store(nebulaDust()),
                live: store(null),
                links: store(null),
                cap: Math.min(900, gl.getParameter(gl.ALIASED_POINT_SIZE_RANGE)[1]),
            };
        } catch (err) {
            console.error('brain: ' + err.message);
            return false;
        }
        gl.enable(gl.BLEND);
        gl.blendFunc(gl.ONE, gl.ONE);
        linesStale = true;
        return true;
    }

    function store(data) {
        const held = { id: gl.createBuffer(), size: 0 };
        if (data) fill(held, data, gl.STATIC_DRAW);
        return held;
    }

    function fill(held, data, use) {
        gl.bindBuffer(gl.ARRAY_BUFFER, held.id);
        gl.bufferData(gl.ARRAY_BUFFER, data, use);
        held.size = data.length;
    }

    function drawPoints(held, dim) {
        const p = draw.points;
        bind(p, held, 9, [['p', 4, 0], ['c', 4, 4], ['k', 1, 8]]);
        gl.uniform1f(gl.getUniformLocation(p, 'h'), glass.height / N.TAN / 2);
        gl.uniform1f(gl.getUniformLocation(p, 'cap'), draw.cap);
        gl.uniform1f(gl.getUniformLocation(p, 'dim'), dim);
        gl.drawArrays(gl.POINTS, 0, held.size / 9);
    }

    function bind(program, held, stride, parts) {
        gl.useProgram(program);
        gl.bindBuffer(gl.ARRAY_BUFFER, held.id);
        for (let i = 0; i < 4; i += 1) gl.disableVertexAttribArray(i);
        parts.forEach(([name, size, at]) => {
            const spot = gl.getAttribLocation(program, name);
            gl.enableVertexAttribArray(spot);
            gl.vertexAttribPointer(spot, size, gl.FLOAT, false, stride * 4, at * 4);
        });
        gl.uniformMatrix4fv(gl.getUniformLocation(program, 'm'), false, cam.matrix);
    }

    /** The lines change only with the selection or the vault, so they are not rebuilt each frame. */
    function paintLinks() {
        const out = [];
        map.links.forEach((link) => {
            const on = sel && (link.a === sel || link.b === sel);
            const near = !sel && group && (link.a.f === group || link.b.f === group);
            const a = on ? 0.75 : (sel ? 0.05 : (near ? 0.3 : 0.13));
            const c = on ? [0.6, 0.82, 1] : link.a.f.c;
            const steps = link.a.f === link.b.f ? 1 : 14;
            let from = link.a.p;
            for (let i = 1; i <= steps; i += 1) {
                const to = N.along(link, i / steps);
                out.push(from[0], from[1], from[2], c[0], c[1], c[2], a, to[0], to[1], to[2], c[0], c[1], c[2], a);
                from = to;
            }
        });
        fill(draw.links, new Float32Array(out), gl.DYNAMIC_DRAW);
        linesStale = false;
    }

    const neighbors = () => new Set(sel ? sel.l.map((link) => (link.a === sel ? link.b : link.a)) : []);

    /** Page stars, the sparks on their way, and the rings. Answers true while something fires. */
    function paintLive(now, dt) {
        const out = [];
        const near = neighbors();
        let firing = false;
        map.pages.forEach((page) => {
            const dim = sel && page !== sel && !near.has(page) ? 0.4 : 1;
            const twinkle = still() ? 1 : 0.9 + 0.1 * Math.sin(now * 0.0016 + page.ph);
            const size = (0.02 + Math.sqrt(Math.min(40, page.l.length)) * 0.0065) * map.size;
            page.glow *= Math.exp(-dt / 1500);
            if (page.glow < 0.01) page.glow = 0;
            const g = page.glow;
            if (g) firing = true;
            const hot = page.write ? WRITE : READ;
            const c = page.f.c.map((v, i) => lerp(v, hot[i], Math.min(1, g * 1.6)));
            put(out, page.p, size * (1 + g * 0.6) * (page === sel ? 1.5 : 1), c, 0.95 * dim * twinkle);
            put(out, page.p, size * (3.2 + g * 2.2), c, (0.12 + g * 0.55) * dim, 1);
            if (page === over || page === sel) put(out, page.p, size * 5, [0.7, 0.88, 1], 0.4, 1);
        });
        const scale = clamp(cam.now.d / 2.4, 0.3, 1.1);
        for (let i = pulses.length - 1; i >= 0; i -= 1) {
            const pulse = pulses[i];
            const t = (now - pulse.t) / pulse.d;
            if (t > 1.35) {
                pulses.splice(i, 1);
                continue;
            }
            firing = true;
            if (t < 0) continue;
            const c = pulse.write ? WRITE : READ;
            const tail = pulse.path ? 64 : 42;
            for (let j = 0; j < tail; j += 1) {
                const at = t - j / tail * (pulse.path ? 0.6 : 0.38);
                if (at < 0 || at > 1) continue;
                const fade = Math.pow(1 - j / tail, 1.8);
                const jitter = j ? 0.007 * scale * Math.sin(j * 2.1 + now * 0.045) : 0;
                const p = N.along(pulse.link, at, pulse.back);
                put(out, [p[0] + jitter, p[1] + jitter * Math.cos(j * 1.7), p[2] - jitter], ((j ? 0.013 : 0.04) + fade * 0.01) * scale, c, fade * (pulse.path ? 1 : 0.85));
                if (!j) put(out, p, 0.17 * scale, c, 0.55, 1);
            }
            if (t > 1) put(out, N.along(pulse.link, 1, pulse.back), 0.15 * scale, c, (1.35 - t) * 1.8, 1);
        }
        for (let i = rings.length - 1; i >= 0; i -= 1) {
            const ring = rings[i];
            const t = (now - ring.t) / 1500;
            if (t > 1) {
                rings.splice(i, 1);
                continue;
            }
            firing = true;
            const c = ring.write ? WRITE : READ;
            const size = still() ? 0.07 : 0.03 + 0.15 * (1 - Math.pow(1 - t, 2));
            for (let j = 0; j < 56; j += 1) {
                const turn = j / 56 * 6.2832;
                // A write has small points on its ring, so the two differ without color.
                const r = size * (ring.write && j % 7 === 0 ? 1.22 : 1);
                put(out, add(add(ring.page.p, cam.axes.r, Math.cos(turn) * r), cam.axes.u, Math.sin(turn) * r), 0.0085, c, (1 - t) * 0.9);
            }
        }
        fill(draw.live, new Float32Array(out), gl.DYNAMIC_DRAW);
        return firing;
    }

    /* ---- names: always upright, one size, and never on top of each other ---- */

    const shown = new Map();
    let spots = [];
    const family = getComputedStyle(box).fontFamily || 'system-ui, sans-serif';

    function font(c) {
        if (c.big) return '600 15px ' + family;
        if (c.agent) return '600 12px ' + family;
        return (c.page && c.page === sel ? '600 14px ' : '500 13px ') + family;
    }

    function covered() {
        const at = box.getBoundingClientRect();
        return ['brain-crumb', 'brain-seek', 'brain-follow', 'brain-replay', 'brain-note', 'brain-side', 'brain-feed', 'brain-keys'].map((id) => {
            const r = $(id).getBoundingClientRect();
            return [r.left - at.left, r.top - at.top, r.width, r.height];
        }).filter((r) => r[2] > 0);
    }

    function wanted(now) {
        const list = [];
        const near = neighbors();
        const away = cam.now.d > 1.6;
        map.groups.forEach((g) => {
            const top = cam.project(add(g.p, cam.axes.u, g.r * 0.95));
            if (!top || len(sub(cam.eye, g.p)) < g.r * 1.7) return;
            list.push({ key: 'f' + g.key, text: g.name, x: top[0], y: top[1], rank: (away ? -60 : (g === group ? 0 : 100)) + top[2], big: true, mid: cam.project(g.p), group: g, a: clamp(1.35 - (top[2] - cam.now.d + 0.9) * 0.28, 0.62, 1) });
            if (g === group && !away) {
                g.subs.forEach((s, i) => {
                    const q = cam.project(add(s.p, cam.axes.u, s.r));
                    if (q) list.push({ key: 's' + g.key + ':' + i, text: s.name, x: q[0], y: q[1], rank: 5 + q[2], big: true, soft: true, a: 0.8 });
                });
            }
        });
        map.pages.forEach((page) => {
            const q = cam.project(page.p);
            page.q = q;
            if (!q || q[0] < -50 || q[0] > cam.w + 50 || q[1] < -20 || q[1] > cam.h + 20) return;
            let rank = null;
            let a = 1;
            if (page === sel) rank = -20;
            else if (page === over) rank = -19;
            else if (page.glow > 0.12) rank = -5 + q[2];
            else if (near.has(page)) rank = -10 + q[2] * 0.1;
            else if (page.f === group && q[2] < 2.4) rank = 20 + q[2];
            else if (!away && q[2] < 1.15) {
                rank = 200 + q[2];
                a = clamp((1.15 - q[2]) * 3.5, 0.5, 0.9);
            }
            if (rank !== null) list.push({ key: 'p' + page.id, text: short(page.title), x: q[0], y: q[1], rank, page, a });
        });
        agents.forEach((agent, name) => {
            if (!agent.page.q || now - agent.t > 5000) return;
            list.push({ key: 'a' + name, text: name + (agent.write ? ' writing' : ' reading'), x: agent.page.q[0], y: agent.page.q[1] - 24, rank: -30, agent, a: 1 });
        });
        return list.sort((a, b) => a.rank - b.rank);
    }

    const short = (text) => (text.length > 44 ? text.slice(0, 42).trimEnd() + '…' : text);

    /** Answers true while a name is still fading in or out. */
    function paintNames(now) {
        const dpr = Math.min(2, window.devicePixelRatio || 1);
        pen.setTransform(dpr, 0, 0, dpr, 0, 0);
        pen.clearRect(0, 0, cam.w, cam.h);
        const taken = covered();
        const live = new Set();
        let fading = false;
        spots = [];
        wanted(now).forEach((c) => {
            pen.font = font(c);
            const w = pen.measureText(c.text).width;
            const h = c.big ? 20 : 18;
            let places;
            if (c.big) {
                places = [[c.x - w / 2, c.y - h], [c.x - w / 2, c.y - h - 20], [c.x + 8, c.y - h], [c.x - w - 8, c.y - h], [c.x + 24, c.y + 20], [c.x - w - 24, c.y + 20]];
                if (c.mid) places.splice(4, 0, [c.mid[0] - w / 2, 2 * c.mid[1] - c.y + 4]);
            } else if (c.agent) places = [[c.x - w / 2, c.y - h], [c.x - w / 2, c.y + 40]];
            else places = [[c.x + 12, c.y - 9], [c.x - 12 - w, c.y - 9], [c.x - w / 2, c.y + 11]];
            const spot = places.find((o) => o[0] >= 4 && o[0] + w <= cam.w - 4
                && !taken.some((t) => o[0] < t[0] + t[2] + 6 && o[0] + w + 6 > t[0] && o[1] < t[1] + t[3] + 2 && o[1] + h + 2 > t[1]));
            if (!spot) return;
            const place = [spot[0], spot[1], w, h];
            taken.push(place);
            live.add(c.key);
            const name = shown.get(c.key) || { a: 0 };
            if (Math.abs(c.a - name.a) > 0.02) fading = true;
            name.a = lerp(name.a, c.a, still() ? 1 : 0.14);
            name.c = c;
            name.at = place;
            shown.set(c.key, name);
        });
        shown.forEach((name, key) => {
            if (!live.has(key)) {
                fading = true;
                name.a *= still() ? 0 : 0.82;
                if (name.a < 0.03) {
                    shown.delete(key);
                    return;
                }
            }
            const c = name.c;
            pen.globalAlpha = name.a;
            pen.font = font(c);
            pen.lineJoin = 'round';
            pen.lineWidth = 4;
            pen.strokeStyle = 'rgba(4,7,22,.88)';
            pen.strokeText(c.text, name.at[0], name.at[1] + 14);
            if (c.agent) pen.fillStyle = c.agent.write ? '#ffc67d' : '#8fe2ff';
            else pen.fillStyle = (c.big && !c.soft) || c.page === sel || c.page === over ? '#fff' : '#dbe5ff';
            pen.fillText(c.text, name.at[0], name.at[1] + 14);
            if (live.has(key) && !c.agent && !c.soft) spots.push({ at: name.at, c });
        });
        pen.globalAlpha = 1;
        return fading;
    }

    /* ---- frames ---- */

    const held = new Set();
    let drag = null;
    let touched = false;
    let before = 0;
    let running = false;
    let busy = true;

    function wake() {
        busy = true;
        if (running || !gl || !draw || document.hidden) return;
        running = true;
        before = 0;
        requestAnimationFrame(frame);
    }

    function frame(now) {
        if (document.hidden || !draw) {
            running = false;
            return;
        }
        // Nothing but twinkling: half the frames are enough, and none at all with reduced motion.
        if (!busy && before && now - before < 31) {
            requestAnimationFrame(frame);
            return;
        }
        const dt = before ? Math.min(50, now - before) : 16;
        before = now;
        if (!touched && !still() && !drag) cam.goal.yaw += 0.00007 * dt;
        const flying = cam.step(dt, held, { dragging: Boolean(drag), still: still() });
        const settling = drift(dt);
        cam.update();

        const dpr = Math.min(2, window.devicePixelRatio || 1);
        const w = Math.round(cam.w * dpr);
        const h = Math.round(cam.h * dpr);
        [glass, sky].forEach((canvas) => {
            if (canvas.width !== w || canvas.height !== h) {
                canvas.width = w;
                canvas.height = h;
            }
        });
        gl.viewport(0, 0, w, h);
        gl.clearColor(0.018, 0.028, 0.085, 1);
        gl.clear(gl.COLOR_BUFFER_BIT);
        if (linesStale) paintLinks();
        const dim = clamp((cam.now.d - 0.3) / 1.5, 0.22, 1);
        drawPoints(draw.brain, dim);
        drawPoints(draw.nebulas, dim);
        bind(draw.lines, draw.links, 7, [['p', 3, 0], ['c', 4, 3]]);
        gl.drawArrays(gl.LINES, 0, draw.links.size / 7);
        const firing = paintLive(now, dt);
        drawPoints(draw.live, 1);
        const fading = paintNames(now);

        busy = flying || firing || fading || settling || held.size > 0 || Boolean(drag);
        if (!busy && still()) {
            running = false;
            return;
        }
        requestAnimationFrame(frame);
    }

    /** After a change in the vault, pages glide to their new place. */
    function drift(dt) {
        if (moving <= 0) return false;
        moving -= dt;
        const k = moving <= 0 || still() ? 1 : 1 - Math.exp(-dt / 220);
        map.pages.forEach((page) => { page.p = page.p.map((v, i) => lerp(v, page.to[i], k)); });
        map.links.forEach(N.bend);
        linesStale = true;
        return true;
    }

    function fit() {
        cam.resize(Math.max(1, box.clientWidth), Math.max(1, box.clientHeight));
        wake();
    }

    /* ---- where you are ---- */

    function pathLine() {
        let html = '<button type="button" data-go="home">Whole brain</button>';
        if (group) html += '<span aria-hidden="true">›</span><button type="button" data-go="folder">' + esc(group.name) + '</button>';
        if (sel) html += '<span aria-hidden="true">›</span><button type="button" data-go="page">' + esc(sel.title) + '</button>';
        $('brain-crumb').innerHTML = html;
        box.classList.toggle('has-page', Boolean(sel));
        const url = new URL(location.href);
        if (sel) url.searchParams.set('page', String(sel.id));
        else url.searchParams.delete('page');
        history.replaceState(null, '', url);
        linesStale = true;
        wake();
    }

    function pick(page, move) {
        const same = sel === page;
        sel = page;
        group = page.f;
        touched = true;
        if (move !== false) cam.fly(page.to, 0.62);
        pathLine();
        if (!same || side.hidden) showPage(page);
    }

    function pickFolder(g) {
        sel = null;
        group = g;
        touched = true;
        cam.fly(g.p, g.r * 3.4 + 0.25);
        side.hidden = true;
        pathLine();
    }

    function goHome() {
        sel = null;
        group = null;
        side.hidden = true;
        cam.home();
        pathLine();
    }

    function back() {
        if (sel) pickFolder(sel.f);
        else goHome();
    }

    /* ---- the page beside the brain ---- */

    const when = (text) => {
        const at = new Date(N.stamp(text));
        if (Number.isNaN(at.getTime())) return '';
        const clock = at.toLocaleTimeString(undefined, { hour: 'numeric', minute: '2-digit' });
        if (at.toDateString() === new Date().toDateString()) return clock;
        const day = { month: 'short', day: 'numeric' };
        if (at.getFullYear() !== new Date().getFullYear()) return at.toLocaleDateString(undefined, { ...day, year: 'numeric' });
        return at.toLocaleDateString(undefined, day) + ', ' + clock;
    };
    const pageRow = (page) => `<button type="button" class="brain-about-row" data-page="${page.id}"><span>${esc(page.title)}</span><small>${esc(page.f.name)}</small></button>`;

    function section(title, rows) {
        return rows.length ? '<h3>' + title + '</h3>' + rows.join('') : '';
    }

    function showPage(page) {
        const to = page.l.filter((link) => link.a === page || link.both).map((link) => (link.a === page ? link.b : link.a));
        const from = page.l.filter((link) => link.b === page || link.both).map((link) => (link.a === page ? link.b : link.a));
        side.innerHTML = `<button type="button" class="brain-about-close" aria-label="Close">×</button>
            <small>${esc(page.f.name)}</small><h2>${esc(page.title)}</h2>
            <div id="brain-about-text" class="km"><p>Loading.</p></div>
            <div id="brain-about-history"></div>
            ${section('Links to', to.map(pageRow))}${section('Linked from', from.map(pageRow))}
            <a class="brain-about-open" href="/brain?page=${page.id}">Open in Vault</a>`;
        side.hidden = false;
        side.scrollTop = 0;
        readPage(page);
    }

    function readPage(page) {
        api.get('/pages/' + page.id).then((res) => {
            if (sel !== page) return;
            const full = res.page || {};
            const part = N.excerpt(full.body, full.title);
            const known = map.pages.map((p) => ({ id: p.id, title: p.title }));
            $('brain-about-text').innerHTML = part.text
                ? window.BrainMarkdown.render(part.text, known) + (part.more ? '<p class="brain-about-more">There is more in the Vault.</p>' : '')
                : '<p>This page is empty.</p>';
            const rows = (full.revisions || []).slice(0, 3).map((rev) =>
                `<div class="brain-about-row"><span>${esc(rev.edited_by || 'Version ' + rev.version)}</span><small>${esc(when(rev.created_at))}</small></div>`);
            if (!rows.length && full.updated_at) rows.push(`<div class="brain-about-row"><span>${esc(full.last_editor || 'Updated')}</span><small>${esc(when(full.updated_at))}</small></div>`);
            $('brain-about-history').innerHTML = section('Changed by', rows);
        }).catch((err) => {
            if (sel === page) $('brain-about-text').innerHTML = '<p>' + esc(err.message || 'This page did not load.') + '</p>';
        });
    }

    /* ---- reads and writes ---- */

    let following = false;
    let lastFlight = 0;
    let replay = null;

    function fire(event) {
        const page = map.byId.get(event.page_id);
        const write = event.verb === 'write';
        if (!page) return;
        const now = performance.now();
        page.glow = 1;
        page.write = write;
        rings.push({ page, write, t: now });
        const ai = event.actor === 'ai';
        const last = agents.get(event.source);
        if (!still()) {
            if (ai && last && last.page !== page && map.byId.get(last.page.id) === last.page) {
                const mid = add(last.page.p, page.p).map((v) => v / 2);
                pulses.push({ link: { a: last.page, b: page, m: [mid[0] * 0.7, mid[1] + 0.12, mid[2] * 0.8] }, back: false, t: now, d: 900, write, path: true });
            }
            page.l.slice(0, FIRED_LINKS).forEach((link, i) => {
                pulses.push({ link, back: link.b === page, t: now + 650 + i * 70, d: 900 + (i * 137) % 500, write });
            });
            if (pulses.length > PULSES) pulses.splice(0, pulses.length - PULSES);
        }
        if (ai) {
            agents.set(event.source, { page, t: now, write });
            // In a fast run of pages the camera skips some, so it never jerks.
            if (following && now - lastFlight > 1300) {
                lastFlight = now;
                sel = null;
                group = page.f;
                touched = true;
                side.hidden = true;
                cam.fly(page.to, 1.05);
                pathLine();
            }
        }
        wake();
    }

    function record(event) {
        if (event.page_id && !map.byId.has(event.page_id)) return;
        log.unshift(event);
        log.length = Math.min(log.length, 5);
        const feed = $('brain-feed');
        feed.hidden = false;
        $('brain-feed-rows').innerHTML = log.map((row) => {
            const page = map.byId.get(row.page_id);
            const write = row.verb === 'write';
            const text = `<i class="${write ? 'is-write' : 'is-read'}" aria-hidden="true"></i><span>${esc(row.source)} ${write ? 'changed' : 'read'} ${esc(page ? page.title : row.area)}</span><small>${esc(when(row.at))}</small>`;
            return page ? `<button type="button" data-page="${page.id}">${text}</button>` : `<div>${text}</div>`;
        }).join('');
    }

    const fresh = N.inbox();
    let looking = false;
    let again = false;

    function look() {
        if (document.hidden) return Promise.resolve();
        if (looking) {
            again = true;
            return Promise.resolve();
        }
        looking = true;
        return api.get('/pages/graph/access?limit=40').then((res) => {
            const signals = res.events || [];
            const first = log.length === 0;
            const events = fresh(signals);
            if (first && !events.length) N.once(signals.slice(0, 12).reverse()).slice(-5).forEach(record);
            events.forEach((event, i) => {
                record(event);
                if (!replay) setTimeout(() => fire(event), i * 350);
            });
        }).catch(() => { /* The next look tries again. */ }).then(() => {
            looking = false;
            if (again) {
                again = false;
                return look();
            }
            return undefined;
        });
    }

    function tell(text) {
        note.hidden = !text;
        note.textContent = text || '';
        wake();
    }

    function stopReplay(text) {
        if (replay) clearTimeout(replay.timer);
        replay = null;
        $('brain-replay').textContent = 'Replay today';
        $('brain-replay').setAttribute('aria-pressed', 'false');
        tell(text || '');
    }

    function startReplay() {
        const mine = { timer: null };
        replay = mine;
        $('brain-replay').textContent = 'Stop replay';
        $('brain-replay').setAttribute('aria-pressed', 'true');
        tell('Loading today.');
        api.get('/pages/graph/access?today=1&limit=500').then((res) => {
            if (replay !== mine) return;
            const events = N.once((res.events || []).slice().reverse()).filter((event) => map.byId.has(event.page_id));
            if (!events.length) {
                stopReplay('No page was read or changed today.');
                return;
            }
            agents.clear();
            const gap = N.replayGap(events.length);
            let at = 0;
            (function next() {
                if (replay !== mine) return;
                if (at >= events.length) {
                    stopReplay('That was today: ' + events.length + (events.length === 1 ? ' event.' : ' events.'));
                    return;
                }
                const event = events[at];
                at += 1;
                tell(new Date(N.stamp(event.at)).toLocaleTimeString(undefined, { hour: 'numeric', minute: '2-digit' }) + ', ' + event.source + (event.verb === 'write' ? ' changed ' : ' read ') + map.byId.get(event.page_id).title);
                fire(event);
                mine.timer = setTimeout(next, at === events.length ? 2500 : gap);
            })();
        }).catch((err) => {
            if (replay === mine) stopReplay(err.message || 'Today did not load.');
        });
    }

    /* ---- the vault ---- */

    function take(graph) {
        const old = map;
        const next = N.layout(graph.nodes || [], graph.edges || [], folders);
        next.groups.forEach((g) => { g.c = HUES[g.i % HUES.length]; });
        next.pages.forEach((page) => {
            const was = old.byId.get(page.id);
            page.to = page.p;
            if (was) {
                page.p = was.p;
                page.glow = was.glow;
                page.write = was.write;
            }
        });
        next.links.forEach(N.bend);
        map = next;
        if (old.pages.length) moving = 1400;
        agents.forEach((agent, name) => {
            const page = map.byId.get(agent.page.id);
            if (page) agent.page = page;
            else agents.delete(name);
        });
        pulses.length = 0;
        rings.forEach((ring) => { ring.page = map.byId.get(ring.page.id) || ring.page; });
        over = null;
        group = group ? map.groups.find((g) => g.key === group.key) || null : null;
        const was = sel;
        sel = sel ? map.byId.get(sel.id) || null : null;
        if (was && !sel) side.hidden = true;
        if (draw) fill(draw.nebulas, nebulaDust(), gl.STATIC_DRAW);
        linesStale = true;
        pathLine();
        // What you are reading is not pulled from under you unless this very page changed.
        if (was && sel && graphStamp.get(sel.id) !== stamps(graph).get(sel.id)) showPage(sel);
        graphStamp = stamps(graph);
    }

    const stamps = (graph) => new Map((graph.nodes || []).map((node) => [node.id, node.updated_at + '|' + node.title]));
    let graphStamp = new Map();

    function load() {
        return Promise.all([api.get('/pages/graph'), api.get('/pages/folders')]).then(([graph, tree]) => {
            folders = tree.folders || [];
            take(graph);
        });
    }

    let loadTimer = null;
    function loadSoon() {
        clearTimeout(loadTimer);
        loadTimer = setTimeout(() => load().catch(() => { /* The picture on screen stays. */ }), 1200);
    }

    /* ---- hands ---- */

    function under(x, y) {
        const name = spots.find((o) => x > o.at[0] - 5 && x < o.at[0] + o.at[2] + 5 && y > o.at[1] - 4 && y < o.at[1] + o.at[3] + 4);
        if (name) return name.c;
        let best = null;
        let gap = 20;
        map.pages.forEach((page) => {
            if (!page.q) return;
            const far = Math.hypot(page.q[0] - x, page.q[1] - y) + page.q[2] * 1.5;
            if (far < gap) {
                gap = far;
                best = page;
            }
        });
        return best ? { page: best } : null;
    }

    const place = (event) => {
        const at = box.getBoundingClientRect();
        return [event.clientX - at.left, event.clientY - at.top];
    };
    const fingers = new Map();
    let pinch = null;

    function pinchNow() {
        const [a, b] = [...fingers.values()];
        return { d: Math.hypot(a[0] - b[0], a[1] - b[1]), x: (a[0] + b[0]) / 2, y: (a[1] + b[1]) / 2 };
    }

    sky.addEventListener('pointerdown', (event) => {
        sky.setPointerCapture(event.pointerId);
        sky.focus({ preventScroll: true });
        const [x, y] = place(event);
        fingers.set(event.pointerId, [x, y]);
        touched = true;
        cam.spin = [0, 0];
        if (fingers.size === 1) drag = { x, y, fromX: x, fromY: y, slide: event.button === 2 || event.button === 1 || event.shiftKey, moved: false, t: performance.now() };
        else if (fingers.size === 2) {
            pinch = pinchNow();
            if (drag) drag.moved = true;
        }
        wake();
    });
    sky.addEventListener('pointermove', (event) => {
        const [x, y] = place(event);
        if (!fingers.has(event.pointerId)) {
            const found = under(x, y);
            const page = (found && found.page) || null;
            sky.classList.toggle('is-over', Boolean(found));
            if (page !== over) {
                over = page;
                wake();
            }
            return;
        }
        fingers.set(event.pointerId, [x, y]);
        wake();
        if (fingers.size === 2 && pinch) {
            const next = pinchNow();
            cam.zoom(pinch.d / Math.max(next.d, 1), next.x, next.y);
            cam.slide(next.x - pinch.x, next.y - pinch.y);
            pinch = next;
            return;
        }
        if (!drag) return;
        if (!drag.moved && Math.hypot(x - drag.fromX, y - drag.fromY) < 5) return;
        const dx = x - drag.x;
        const dy = y - drag.y;
        const now = performance.now();
        const dt = Math.max(8, now - drag.t);
        Object.assign(drag, { moved: true, x, y, t: now });
        sky.classList.add('is-dragging');
        if (drag.slide) cam.slide(dx, dy);
        else {
            cam.turn(dx, dy);
            cam.spin = [lerp(cam.spin[0], dx * 0.0052 / dt, 0.5), lerp(cam.spin[1], dy * 0.0045 / dt, 0.5)];
        }
    });
    function release(event) {
        if (!fingers.delete(event.pointerId)) return;
        if (fingers.size < 2) pinch = null;
        if (drag && !drag.moved && !drag.slide && event.type === 'pointerup') {
            const found = under(...place(event));
            if (found && found.page) pick(found.page);
            else if (found && found.group) pickFolder(found.group);
        }
        if (still() || (drag && (drag.slide || performance.now() - drag.t > 90))) cam.spin = [0, 0];
        if (fingers.size === 0) {
            drag = null;
            sky.classList.remove('is-dragging');
        } else {
            const [x, y] = [...fingers.values()][0];
            drag = { x, y, fromX: x, fromY: y, slide: false, moved: true, t: performance.now() };
        }
        wake();
    }
    sky.addEventListener('pointerup', release);
    sky.addEventListener('pointercancel', release);
    sky.addEventListener('pointerleave', () => {
        if (!over) return;
        over = null;
        wake();
    });
    sky.addEventListener('contextmenu', (event) => event.preventDefault());
    sky.addEventListener('wheel', (event) => {
        event.preventDefault();
        const size = event.deltaMode === 1 ? 18 : (event.deltaMode === 2 ? 200 : 1);
        // A trackpad pinch arrives as a wheel with Ctrl, in much smaller steps.
        const amount = clamp(event.deltaY * size * (event.ctrlKey ? 5 : 1), -160, 160);
        touched = true;
        cam.zoom(Math.exp(amount * 0.0016), ...place(event));
        wake();
    }, { passive: false });

    const KEYS = ['w', 'a', 's', 'd', 'q', 'e', 'shift', 'arrowup', 'arrowdown', 'arrowleft', 'arrowright'];
    document.addEventListener('keydown', (event) => {
        const on = event.target;
        if (event.ctrlKey || event.metaKey || event.altKey || (on !== document.body && !box.contains(on))) return;
        if (on === search) return;
        if (event.key === 'Escape') {
            back();
            return;
        }
        if (event.key === '/') {
            event.preventDefault();
            search.focus();
            return;
        }
        if (event.key === '+' || event.key === '=' || event.key === '-') {
            touched = true;
            cam.zoom(event.key === '-' ? 1.25 : 0.8, cam.w / 2, cam.h / 2);
            wake();
            return;
        }
        // Arrow keys still scroll the page beside the brain.
        const key = event.key.toLowerCase();
        if (!KEYS.includes(key) || (on !== sky && on !== document.body)) return;
        if (key.startsWith('arrow')) event.preventDefault();
        held.add(key);
        touched = true;
        wake();
    });
    document.addEventListener('keyup', (event) => held.delete(event.key.toLowerCase()));
    window.addEventListener('blur', () => held.clear());

    /* ---- controls ---- */

    const search = $('brain-search');
    const found = $('brain-found');
    function clearSearch() {
        search.value = '';
        found.innerHTML = '';
    }
    search.addEventListener('input', () => {
        const rows = N.search(map.pages, search.value);
        found.innerHTML = rows.map((page) => `<li><button type="button" data-page="${page.id}"><span>${esc(page.title)}</span><small>${esc(page.f.name)}</small></button></li>`).join('')
            || (search.value.trim() ? '<li class="brain-found-none">No page has that in its title.</li>' : '');
    });
    $('brain-seek').addEventListener('keydown', (event) => {
        const rows = [...found.querySelectorAll('button')];
        if (event.key === 'Escape') {
            event.stopPropagation();
            clearSearch();
            sky.focus();
        } else if (event.key === 'Enter' && event.target === search) {
            if (rows[0]) rows[0].click();
        } else if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
            event.preventDefault();
            const at = rows.indexOf(document.activeElement) + (event.key === 'ArrowDown' ? 1 : -1);
            (rows[at] || search).focus();
        }
    });

    box.addEventListener('click', (event) => {
        const on = event.target.closest('[data-page],[data-go],.brain-about-close');
        if (!on) return;
        if (on.dataset.page) {
            if (on.tagName === 'A' && (event.ctrlKey || event.metaKey || event.shiftKey)) return;
            event.preventDefault();
            const page = map.byId.get(Number(on.dataset.page));
            if (!page) return;
            clearSearch();
            setFollow(false);
            pick(page);
        } else if (on.dataset.go === 'home') goHome();
        else if (on.dataset.go === 'folder') pickFolder(group);
        else if (on.dataset.go === 'page') pick(sel);
        else back();
        if (!box.contains(document.activeElement) || document.activeElement === document.body) sky.focus({ preventScroll: true });
    });

    function setFollow(on) {
        following = on;
        $('brain-follow').setAttribute('aria-pressed', on ? 'true' : 'false');
        lastFlight = 0;
    }
    $('brain-follow').addEventListener('click', () => {
        setFollow(!following);
        if (!following) goHome();
        else tell('The view goes to each page an AI reads or changes.');
        if (following) setTimeout(() => { if (!replay) tell(''); }, 4000);
    });
    $('brain-replay').addEventListener('click', () => (replay ? stopReplay() : startReplay()));

    /* ---- start ---- */

    let live = false;
    let soon = null;
    window.addEventListener('lifedash:status', (event) => { live = Boolean(event.detail && event.detail.live); });
    window.addEventListener('lifedash:event', (event) => {
        const table = event.detail && event.detail.table;
        if (table === 'audit_events') {
            // One read or write is two rows, a moment apart.
            clearTimeout(soon);
            soon = setTimeout(look, 250);
        } else if (table === 'pages') loadSoon();
    });
    window.addEventListener('lifedash:poll', loadSoon);
    setInterval(() => { if (!live) look(); }, LOOK_MS);
    document.addEventListener('visibilitychange', () => {
        if (document.hidden) return;
        wake();
        look();
    });
    calm.addEventListener('change', wake);
    glass.addEventListener('webglcontextlost', (event) => {
        event.preventDefault();
        draw = null;
    });
    glass.addEventListener('webglcontextrestored', () => {
        if (startGl()) wake();
    });

    if (!startGl()) {
        box.classList.add('is-flat');
        $('brain-none').hidden = false;
        return;
    }
    new ResizeObserver(fit).observe(box);
    pathLineFirst();

    function pathLineFirst() {
        const ask = Number(new URLSearchParams(location.search).get('page')) || 0;
        load().then(() => {
            const page = map.byId.get(ask);
            if (page) pick(page);
            else if (ask) tell('That page is not in the vault.');
            else if (!map.pages.length) tell('The vault has no pages yet.');
            return look();
        }).catch((err) => tell(err.message || 'The vault did not load.'));
        wake();
    }
})();
