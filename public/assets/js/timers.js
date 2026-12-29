/**
 * timers.js — timers on every signed-in page.
 *
 * The server owns the finish times. This keeps a copy, counts down between reads, shows
 * the nearest timer in the top bar, and rings when one ends. One tab makes the sound.
 */
'use strict';

const TimerMath = (function () {
    function pad(n) { return String(n).padStart(2, '0'); }

    /** 299 → 4:59, 3661 → 1:01:01 */
    function clock(seconds) {
        const s = Math.max(0, Math.floor(seconds));
        const h = Math.floor(s / 3600);
        const m = Math.floor((s % 3600) / 60);
        return h > 0 ? h + ':' + pad(m) + ':' + pad(s % 60) : m + ':' + pad(s % 60);
    }

    /** 90 → 1 min 30 s */
    function length(seconds) {
        const h = Math.floor(seconds / 3600);
        const m = Math.floor((seconds % 3600) / 60);
        const s = seconds % 60;
        return [h ? h + ' h' : '', m ? m + ' min' : '', s ? s + ' s' : ''].filter(Boolean).join(' ') || '0 s';
    }

    /** What a timer shows at one moment. now is server time in ms. */
    function view(t, now) {
        const total = t.duration_seconds ? t.duration_seconds * 1000 : null;
        let state = t.state;
        const finished = state === 'done' ? t.finished_at : t.ends_at;
        if (state === 'running' && t.ends_at !== null && now >= t.ends_at) state = 'done';
        const ringing = state === 'done' && finished !== null && now - finished < t.ring_seconds * 1000;
        let seconds = 0;
        let part = null;
        if (t.mode === 'up') {
            const ms = state === 'running' ? now - t.started_at
                : state === 'done' ? finished - t.started_at
                : (t.elapsed_seconds || 0) * 1000;
            seconds = Math.floor(Math.max(0, ms) / 1000);
            part = total ? Math.min(1, ms / total) : null;
        } else if (state === 'running') {
            const left = Math.max(0, t.ends_at - now);
            seconds = Math.ceil(left / 1000);
            const span = t.mode === 'until' ? t.ends_at - t.started_at : total;
            part = span ? Math.max(0, Math.min(1, 1 - left / span)) : null;
        } else if (state !== 'done') {
            seconds = t.remaining_seconds || 0;
            part = total && state === 'paused' ? 1 - (seconds * 1000) / total : 0;
        } else {
            part = 1;
        }
        return { state, ringing, seconds, part, finished, text: t.mode === 'until' && state === 'idle' ? '' : clock(seconds) };
    }

    /** The one timer worth the top bar: a finished one, then the next to end, then a stopwatch. */
    function lead(timers, now) {
        let best = null;
        let rank = Infinity;
        timers.forEach(function (t) {
            const v = view(t, now);
            let r = Infinity;
            if (v.state === 'done') r = -1;
            else if (v.state === 'running') r = t.mode === 'up' ? 1e15 : t.ends_at;
            if (r < rank) {
                rank = r;
                best = { timer: t, view: v };
            }
        });
        return best;
    }

    /** One tab holds the sound for a timer. A holder that went quiet for 4 seconds has lost it. */
    function mayRing(lease, tab, now) {
        return !lease || lease.tab === tab || now - lease.at > 4000;
    }

    /**
     * Milliseconds between reads. A ring is checked often, because any device can dismiss it.
     * With the live socket up, a read is only a safety net.
     */
    function pace(ringing, running, hidden, live) {
        if (ringing) return 2000;
        if (hidden) return running ? 15000 : 30000;
        return live ? 30000 : 5000;
    }

    return { clock, length, view, lead, mayRing, pace };
})();

(function () {
    if (typeof window === 'undefined' || !document.querySelector) return;
    if (document.documentElement.getAttribute('data-theme-local') === '1') return;

    const tab = Math.random().toString(36).slice(2);
    const listeners = [];
    const seen = {};
    // Rings answered here. They go quiet at the tap, before the server has replied.
    const quiet = {};
    const notes = {};
    let live = false;
    let timers = [];
    let offset = 0;
    let loaded = false;
    let lastRead = 0;
    let reading = null;
    let ringing = '';
    let blocked = false;
    let channel = null;

    function now() { return Date.now() + offset; }

    function request(method, path, body) {
        const opts = { method, credentials: 'same-origin', headers: { Accept: 'application/json' } };
        if (method !== 'GET') {
            opts.headers['Content-Type'] = 'application/json';
            opts.headers['X-CSRF-Token'] = window.getCsrfToken ? window.getCsrfToken() : '';
            opts.body = JSON.stringify(body || {});
        }
        return fetch('/api/v1/timers' + path, opts).then(function (res) {
            return res.json().catch(function () { return {}; }).then(function (data) {
                if (!res.ok) {
                    const err = new Error(data.error || 'The timer did not change.');
                    err.fields = data.fields || {};
                    err.status = res.status;
                    throw err;
                }
                return data;
            });
        });
    }

    function read() {
        if (reading) return reading;
        lastRead = Date.now();
        const asked = Date.now();
        reading = request('GET', '').then(function (data) {
            // The server stamped its clock about halfway through the round trip.
            offset = data.server_now - (asked + Date.now()) / 2;
            timers = data.timers || [];
            loaded = true;
            tick();
            listeners.forEach(function (fn) { fn(timers); });
            bell();
        }).catch(function () {
            // Keep counting from the last copy. The next read tries again.
        }).finally(function () { reading = null; });
        return reading;
    }

    // The bell in the top bar follows a timer that finished or was dismissed.
    let rung = '';
    function bell() {
        const mark = timers.filter(function (t) { return t.state === 'done'; }).map(key).join('|');
        if (mark === rung) return;
        rung = mark;
        document.dispatchEvent(new CustomEvent('lifedash:notifications-changed'));
    }

    function changed(result) {
        if (channel) channel.postMessage('changed');
        const wait = reading || Promise.resolve();
        return wait.then(read).then(function () { return result; });
    }

    function act(id, verb, body) {
        const t = timers.find(function (row) { return row.id === id; });
        const ring = t && (verb === 'stop' || verb === 'snooze') ? key(t) : '';
        if (ring) {
            quiet[ring] = true;
            tick();
        }
        return request('POST', '/' + id + '/' + verb, body).then(changed, function (err) {
            // A snooze that did not happen must ring again. A dismissal stays quiet here.
            // Another device may have changed this timer first, so the page reads what is true now.
            if (ring && verb === 'snooze') delete quiet[ring];
            return changed().then(function () {
                const after = timers.find(function (row) { return row.id === id; });
                const over = err.status === 404 || (ring && err.status === 422 && (!after || key(after) !== ring));
                throw over ? new Error('That timer was already dismissed on another device.') : err;
            });
        });
    }

    /* Top bar */
    function paintChip() {
        const chip = document.getElementById('glass-timer');
        if (!chip) return;
        const top = TimerMath.lead(timers, now());
        chip.hidden = !top;
        if (!top) return;
        const done = top.view.state === 'done';
        const text = done ? top.timer.name + ' finished' : top.view.text;
        const label = document.getElementById('glass-timer-text');
        if (label.textContent !== text) label.textContent = text;
        chip.classList.toggle('is-done', done);
        chip.title = top.timer.name;
        chip.setAttribute('aria-label', top.timer.name + (done ? ' finished' : ''));
    }

    /* Ringing */
    function key(t) { return t.id + ':' + (t.finished_at || t.ends_at); }

    function takeLease(id) {
        const name = 'timer.ring.' + id;
        try {
            const held = JSON.parse(localStorage.getItem(name) || 'null');
            if (!TimerMath.mayRing(held, tab, Date.now())) return false;
            localStorage.setItem(name, JSON.stringify({ tab, at: Date.now() }));
        } catch (e) { /* no storage, so this tab rings */ }
        return true;
    }

    function dropLease(id) {
        try { localStorage.removeItem('timer.ring.' + id); } catch (e) { /* nothing held */ }
    }

    function overlay() {
        let el = document.getElementById('timer-ring');
        if (!el) {
            el = document.createElement('div');
            el.id = 'timer-ring';
            el.className = 'g-alarm';
            el.setAttribute('role', 'alertdialog');
            el.setAttribute('aria-label', 'Timer finished');
            el.addEventListener('click', function (event) {
                if (event.target.closest('[data-ring-sound]')) {
                    blocked = false;
                    ringing = '';
                    window.AlarmSound.unlock().then(tick, tick);
                    return;
                }
                const button = event.target.closest('[data-ring]');
                if (!button) return;
                const id = Number(button.getAttribute('data-id'));
                button.disabled = true;
                act(id, button.getAttribute('data-ring')).catch(function (err) {
                    button.disabled = false;
                    if (window.DashboardToast) window.DashboardToast.show(err.message, 'error');
                });
            });
        }
        // Only the full-screen element and what is inside it can be seen.
        const host = document.fullscreenElement || document.body;
        if (el.parentNode !== host) host.appendChild(el);
        return el;
    }

    function paintRing(list) {
        const el = document.getElementById('timer-ring');
        if (!list.length) {
            if (el) el.remove();
            return;
        }
        const box = overlay();
        const mark = list.map(key).join('|') + (blocked ? '!' : '');
        if (box.dataset.mark === mark) return;
        box.dataset.mark = mark;
        box.replaceChildren();
        list.forEach(function (t) {
            const card = document.createElement('div');
            card.className = 'g-alarm-card';
            const name = document.createElement('strong');
            name.textContent = t.name;
            const sub = document.createElement('span');
            sub.textContent = 'Finished';
            const row = document.createElement('div');
            row.className = 'g-alarm-actions';
            [['snooze', 'Snooze ' + t.snooze_minutes + ' min', 'btn'], ['stop', 'Dismiss', 'btn-primary']].forEach(function (b) {
                const button = document.createElement('button');
                button.type = 'button';
                button.className = b[2];
                button.dataset.ring = b[0];
                button.dataset.id = String(t.id);
                button.textContent = b[1];
                row.append(button);
            });
            card.append(name, sub, row);
            box.append(card);
        });
        if (blocked) {
            const sound = document.createElement('button');
            sound.type = 'button';
            sound.className = 'btn';
            sound.dataset.ringSound = '1';
            sound.textContent = 'Turn on sound';
            box.append(sound);
        }
    }

    function alertOnce(t) {
        if (!t.notify || !document.hidden || !('Notification' in window) || Notification.permission !== 'granted') return;
        try {
            const note = new Notification(t.name + ' finished', { tag: 'timer-' + key(t), icon: '/assets/img/favicon.svg' });
            note.onclick = function () { window.focus(); note.close(); };
            notes[key(t)] = note;
        } catch (e) { /* some phones allow this only from a service worker */ }
    }

    /** Dismissed or snoozed anywhere: the browser's own notification goes too. */
    function closeNotes(at) {
        Object.keys(notes).forEach(function (k) {
            const waiting = timers.some(function (t) { return key(t) === k && !quiet[k] && TimerMath.view(t, at).state === 'done'; });
            if (waiting) return;
            notes[k].close();
            delete notes[k];
        });
    }

    function tick() {
        const at = now();
        const calling = [];
        let settle = false;
        timers.forEach(function (t) {
            const v = TimerMath.view(t, at);
            if (v.state === 'done' && t.state === 'running' && !seen[key(t)]) {
                seen[key(t)] = true;
                settle = true;
            }
            if (v.ringing && !quiet[key(t)]) calling.push(t);
        });
        paintChip();
        paintRing(calling);
        const mine = calling.filter(function (t) { return takeLease(t.id); });
        const loud = mine.find(function (t) { return t.sound !== 'none'; });
        const want = loud ? key(loud) : '';
        if (want !== ringing) {
            ringing = want;
            if (!want) {
                window.AlarmSound.stop();
                blocked = false;
            } else {
                window.AlarmSound.play(loud.sound).then(function () { blocked = false; }, function () {
                    blocked = true;
                    paintRing(calling);
                });
            }
        }
        mine.forEach(function (t) {
            if (seen['note:' + key(t)]) return;
            seen['note:' + key(t)] = true;
            alertOnce(t);
        });
        closeNotes(at);
        listeners.forEach(function (fn) { if (fn.tick) fn.tick(timers, at); });
        const running = timers.some(function (t) { return t.state === 'running'; });
        if (settle || Date.now() - lastRead > TimerMath.pace(calling.length > 0, running, document.hidden, live)) read();
    }

    window.Timers = {
        math: TimerMath,
        now,
        read,
        act,
        create: function (fields) { return request('POST', '', fields).then(changed); },
        save: function (id, fields) { return request('POST', '/' + id, fields).then(changed); },
        sounds: function () { return request('GET', '/sounds'); },
        all: function () { return timers; },
        ready: function () { return loaded; },
        on: function (paint, onTick) {
            paint.tick = onTick;
            listeners.push(paint);
            if (loaded) paint(timers);
        },
    };

    function start() {
        if (typeof BroadcastChannel !== 'undefined') {
            channel = new BroadcastChannel('dashboard-timers');
            channel.onmessage = function () { read(); };
        }
        document.addEventListener('visibilitychange', function () { if (!document.hidden) read(); });
        window.addEventListener('lifedash:status', function (event) { live = !!event.detail.live; });
        window.addEventListener('lifedash:event', function (event) {
            // A read on its way may have missed this change.
            if (event.detail && event.detail.table === 'timers') (reading || Promise.resolve()).then(read);
        });
        window.addEventListener('lifedash:resync', function () { read(); });
        document.addEventListener('fullscreenchange', function () { if (document.getElementById('timer-ring')) overlay(); });
        // The first click lets a later alarm make a sound.
        document.addEventListener('pointerdown', function () {
            window.AlarmSound.unlock().catch(function () {});
        }, { once: true });
        window.addEventListener('pagehide', function () { if (ringing) dropLease(ringing.split(':')[0]); });
        read();
        let worker = null;
        try {
            worker = new Worker('/assets/js/timer-tick.js');
            worker.onmessage = tick;
            worker.onerror = function () { worker.terminate(); setInterval(tick, 500); };
        } catch (e) {
            setInterval(tick, 500);
        }
    }

    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start);
    else start();
})();

if (typeof module !== 'undefined') module.exports = TimerMath;
