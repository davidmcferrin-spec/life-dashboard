/**
 * alarm-sound.js — the tones behind the Clock alarm and the timers.
 *
 * chime, bell, and builtin are made here, so an alarm needs no download. "mine" and
 * "library:<id>" are uploaded files. play() rejects when the browser blocks sound
 * until the page has been clicked.
 */
'use strict';

const AlarmSound = (function () {
    const TAU = Math.PI * 2;

    function strike(out, rate, at, freq, length, level, partials) {
        const start = Math.floor(at * rate);
        const end = Math.min(out.length, start + Math.floor(length * rate));
        for (let i = start; i < end; i++) {
            const t = (i - start) / rate;
            // A few milliseconds of fade-in removes the click.
            const attack = Math.min(1, t / 0.006);
            let v = 0;
            partials.forEach(function (p) {
                v += p[1] * Math.sin(TAU * freq * p[0] * t) * Math.exp(-t * p[2] / length);
            });
            out[i] += v * level * attack;
        }
    }

    /** One loop of a tone as samples from -1 to 1. */
    function samples(name, rate) {
        if (name === 'bell') {
            // A kitchen timer: a quick rattle, then a rest.
            const out = new Float32Array(Math.floor(rate * 2.4));
            for (let i = 0; i < 18; i++) {
                strike(out, rate, i * 0.075, i % 2 ? 2350 : 2480, 0.32, 0.16, [[1, 1, 6], [2.76, 0.45, 9], [5.4, 0.2, 14]]);
            }
            return out;
        }
        if (name === 'builtin') {
            const out = new Float32Array(Math.floor(rate * 1));
            for (let i = 0; i < out.length; i++) {
                const t = i / rate;
                const on = t < 0.5 ? Math.min(1, t / 0.004, (0.5 - t) / 0.004) : 0;
                out[i] = (Math.sin(TAU * 880 * t) >= 0 ? 1 : -1) * 0.15 * on;
            }
            return out;
        }
        const out = new Float32Array(Math.floor(rate * 3.2));
        [[0, 659.25], [0.28, 783.99], [0.56, 1046.5], [0.98, 783.99]].forEach(function (note) {
            strike(out, rate, note[0], note[1], 1.9, 0.26, [[1, 1, 4], [2, 0.32, 6], [3.01, 0.12, 9]]);
        });
        return out;
    }

    function url(sound) {
        if (sound === 'custom' || sound === 'mine') return '/api/clock/alarm-sound/mine';
        if (typeof sound === 'string' && sound.indexOf('library:') === 0) {
            return '/api/clock/alarm-sound/' + encodeURIComponent(sound.slice(8));
        }
        return null;
    }

    let ctx = null;
    let source = null;
    let audio = null;
    let turn = 0;

    function context() {
        if (!ctx) ctx = new (window.AudioContext || window.webkitAudioContext)();
        return ctx;
    }

    function wake() {
        const c = context();
        if (c.state === 'running') return Promise.resolve(c);
        // resume() can wait forever when the page was never clicked.
        return Promise.race([
            c.resume(),
            new Promise(function (done) { setTimeout(done, 400); }),
        ]).then(function () {
            if (c.state !== 'running') throw new Error('blocked');
            return c;
        });
    }

    function stop() {
        turn++;
        if (source) {
            try { source.stop(); } catch (e) { /* already stopped */ }
            source = null;
        }
        if (audio) {
            audio.pause();
            audio = null;
        }
    }

    function playTone(name, mine) {
        return wake().then(function (c) {
            if (mine !== turn) return;
            const data = samples(name, c.sampleRate);
            const buffer = c.createBuffer(1, data.length, c.sampleRate);
            buffer.getChannelData(0).set(data);
            source = c.createBufferSource();
            source.buffer = buffer;
            source.loop = true;
            source.connect(c.destination);
            source.start();
        });
    }

    /** Loop a sound until stop(). */
    function play(sound) {
        stop();
        const mine = turn;
        if (sound === 'none') return Promise.resolve();
        const file = url(sound);
        if (!file) return playTone(sound || 'builtin', mine);
        const el = new Audio(file);
        el.loop = true;
        audio = el;
        return el.play().catch(function (err) {
            if (mine !== turn) return undefined;
            audio = null;
            if (err && err.name === 'NotAllowedError') throw err;
            // An uploaded file that was removed still has to make a noise.
            return playTone('builtin', mine);
        });
    }

    return { play, stop, unlock: wake, samples, url };
})();

if (typeof window !== 'undefined') window.AlarmSound = AlarmSound;
if (typeof module !== 'undefined') module.exports = AlarmSound;
