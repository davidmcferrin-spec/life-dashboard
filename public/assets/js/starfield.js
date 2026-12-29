/**
 * starfield.js — a slow star field with nebula clouds.
 *
 * Sky.mount(host, options) draws into any element. The dashboard backdrop uses it in
 * dark mode when the setting is on, and the Clock page uses it on black.
 * Everything drifts over minutes. Reduced motion gets one still frame.
 */
'use strict';

const Sky = (function () {
    // Few frames are enough at this speed, and a clock may stay on screen all night.
    const FRAME_MS = 1000 / 24;
    const CLOUD_PX = 480;

    const CLOUDS = [
        { x: 0.22, y: 0.30, span: 0.95, spin: 0.0022, sway: 0.030, period: 210, alpha: 0.55, tints: [[92, 58, 168], [52, 72, 176], [150, 62, 140]] },
        { x: 0.78, y: 0.62, span: 1.05, spin: -0.0017, sway: 0.036, period: 260, alpha: 0.50, tints: [[24, 98, 150], [30, 130, 138], [58, 70, 170]] },
        { x: 0.55, y: 0.88, span: 0.80, spin: 0.0014, sway: 0.026, period: 320, alpha: 0.40, tints: [[150, 56, 96], [98, 50, 140], [168, 92, 72]] },
    ];

    function random(seed) {
        let a = seed >>> 0;
        return function () {
            a = (a + 0x6D2B79F5) >>> 0;
            let t = Math.imul(a ^ (a >>> 15), 1 | a);
            t = (t + Math.imul(t ^ (t >>> 7), 61 | t)) ^ t;
            return ((t ^ (t >>> 14)) >>> 0) / 4294967296;
        };
    }

    function makeStars(count, rand) {
        const stars = [];
        for (let i = 0; i < count; i++) {
            const depth = rand();
            const bright = rand() < 0.05;
            stars.push({
                x: rand(),
                y: rand(),
                size: bright ? 1.5 : 0.35 + depth * 0.75,
                base: bright ? 0.9 : 0.22 + rand() * 0.42,
                // Pixels a second. The nearest star crosses a wide screen in about half an hour.
                speed: 0.12 + depth * 0.85,
                phase: rand() * Math.PI * 2,
                rate: 0.12 + rand() * 0.28,
                tint: rand() < 0.16 ? '255,226,196' : (rand() < 0.3 ? '198,216,255' : '255,255,255'),
            });
        }
        return stars;
    }

    /** One cloud, painted once: soft puffs strung along a bent line, so it reads as gas and not as a disc. */
    function paintCloud(doc, cloud, rand) {
        const el = doc.createElement('canvas');
        el.width = CLOUD_PX;
        el.height = CLOUD_PX;
        const c = el.getContext('2d');
        if (!c) return el;
        c.globalCompositeOperation = 'lighter';
        const bend = (rand() - 0.5) * 1.6;
        for (let i = 0; i < 90; i++) {
            const along = (rand() + rand()) / 2 - 0.5;
            const off = (rand() + rand() + rand()) / 3 - 0.5;
            const x = CLOUD_PX * (0.5 + along * 0.72);
            const y = CLOUD_PX * (0.5 + along * along * bend + off * 0.42);
            const r = CLOUD_PX * (0.05 + rand() * 0.15);
            const edge = Math.min(x - r, y - r, CLOUD_PX - x - r, CLOUD_PX - y - r);
            if (edge < 0) continue;
            const tint = cloud.tints[Math.floor(rand() * cloud.tints.length)];
            const a = 0.02 + rand() * 0.045;
            const g = c.createRadialGradient(x, y, 0, x, y, r);
            g.addColorStop(0, 'rgba(' + tint.join(',') + ',' + a.toFixed(3) + ')');
            g.addColorStop(1, 'rgba(' + tint.join(',') + ',0)');
            c.fillStyle = g;
            c.fillRect(x - r, y - r, r * 2, r * 2);
        }
        return el;
    }

    /**
     * @param {HTMLElement} host an element that fills the area to paint
     * @param {{base?: string|null, seed?: number}} [options] base is the fill behind the stars; null leaves the page showing
     * @returns {{stop: function(): void}}
     */
    function mount(host, options) {
        const opts = options || {};
        const doc = host.ownerDocument;
        const view = doc.defaultView;
        const still = view.matchMedia('(prefers-reduced-motion: reduce)');
        const canvas = doc.createElement('canvas');
        canvas.className = 'sky-canvas';
        canvas.setAttribute('aria-hidden', 'true');
        host.prepend(canvas);
        const ctx = canvas.getContext('2d');
        if (!ctx) {
            canvas.remove();
            return { stop: function () {} };
        }
        const rand = random(opts.seed || 20260);
        let width = 0;
        let height = 0;
        let stars = [];
        const clouds = CLOUDS.map(function (cloud) {
            return { spec: cloud, image: paintCloud(doc, cloud, rand), turn: rand() * Math.PI * 2 };
        });
        let frame = 0;
        let last = 0;
        let elapsed = 0;
        let stopped = false;

        function draw() {
            const t = elapsed / 1000;
            ctx.globalCompositeOperation = 'source-over';
            ctx.globalAlpha = 1;
            if (opts.base) {
                ctx.fillStyle = opts.base;
                ctx.fillRect(0, 0, width, height);
            } else {
                ctx.clearRect(0, 0, width, height);
            }
            ctx.globalCompositeOperation = 'lighter';
            const reach = Math.max(width, height);
            clouds.forEach(function (cloud) {
                const s = cloud.spec;
                const swing = (t / s.period) * Math.PI * 2;
                const size = s.span * reach;
                ctx.save();
                ctx.translate((s.x + Math.sin(swing) * s.sway) * width, (s.y + Math.cos(swing * 0.8) * s.sway) * height);
                ctx.rotate(cloud.turn + t * s.spin);
                ctx.globalAlpha = s.alpha * (0.88 + 0.12 * Math.sin(swing * 1.7));
                ctx.drawImage(cloud.image, -size / 2, -size / 2, size, size);
                ctx.restore();
            });
            ctx.globalCompositeOperation = 'source-over';
            ctx.globalAlpha = 1;
            stars.forEach(function (star) {
                const x = (star.x * width + t * star.speed) % width;
                const glow = star.base * (0.82 + 0.18 * Math.sin(t * star.rate + star.phase));
                ctx.fillStyle = 'rgba(' + star.tint + ',' + glow.toFixed(3) + ')';
                ctx.beginPath();
                ctx.arc(x, star.y * height, star.size, 0, Math.PI * 2);
                ctx.fill();
            });
        }

        function resize() {
            const box = host.getBoundingClientRect();
            const w = Math.max(1, Math.round(box.width));
            const h = Math.max(1, Math.round(box.height));
            if (w === width && h === height) return;
            width = w;
            height = h;
            const scale = Math.min(view.devicePixelRatio || 1, 2);
            canvas.width = Math.round(w * scale);
            canvas.height = Math.round(h * scale);
            ctx.setTransform(scale, 0, 0, scale, 0, 0);
            const count = Math.max(90, Math.min(520, Math.round((w * h) / 4200)));
            if (stars.length !== count) stars = makeStars(count, random((opts.seed || 20260) + 1));
            draw();
        }

        function step(now) {
            frame = 0;
            if (stopped) return;
            if (!last) last = now;
            const gap = now - last;
            if (gap >= FRAME_MS) {
                // A tab that slept resumes where it was instead of jumping.
                elapsed += Math.min(gap, 200);
                last = now;
                draw();
            }
            frame = view.requestAnimationFrame(step);
        }

        function run() {
            if (stopped || frame || doc.hidden || still.matches) return;
            last = 0;
            frame = view.requestAnimationFrame(step);
        }

        function rest() {
            if (frame) view.cancelAnimationFrame(frame);
            frame = 0;
        }

        function onVisible() {
            if (doc.hidden) rest();
            else run();
        }

        function onMotion() {
            rest();
            run();
        }

        const watcher = view.ResizeObserver ? new view.ResizeObserver(resize) : null;
        if (watcher) watcher.observe(host);
        else view.addEventListener('resize', resize);
        doc.addEventListener('visibilitychange', onVisible);
        still.addEventListener('change', onMotion);
        resize();
        run();

        return {
            stop: function () {
                stopped = true;
                rest();
                if (watcher) watcher.disconnect();
                else view.removeEventListener('resize', resize);
                doc.removeEventListener('visibilitychange', onVisible);
                still.removeEventListener('change', onMotion);
                canvas.remove();
            },
        };
    }

    return { mount, makeStars, random };
})();

(function () {
    if (typeof window === 'undefined') return;
    window.Sky = Sky;
    let backdrop = null;

    function sync() {
        const root = document.documentElement;
        const host = document.querySelector('body.glass-shell .g-bg');
        // The Clock page has its own background choice.
        const wanted = !!host && root.getAttribute('data-starfield-pref') === '1'
            && root.getAttribute('data-theme') === 'dark'
            && document.body.dataset.page !== 'clock';
        if (wanted && !backdrop) {
            backdrop = Sky.mount(host, { base: null });
        } else if (!wanted && backdrop) {
            backdrop.stop();
            backdrop = null;
        }
    }

    window.DashboardStarfield = {
        syncStarfield: sync,
        setStarfieldPref: function (on) {
            document.documentElement.toggleAttribute('data-starfield-pref', false);
            if (on) document.documentElement.setAttribute('data-starfield-pref', '1');
            sync();
        },
    };
    document.addEventListener('dashboard:theme-applied', sync);
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', sync);
    else sync();
})();

if (typeof module !== 'undefined') module.exports = Sky;
