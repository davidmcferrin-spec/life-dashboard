/**
 * clock-timers.js — the timer cards, the quick buttons, and the timer form on /clock.
 * timers.js holds the timers and rings them.
 */
'use strict';

(function () {
    const list = document.getElementById('timer-list');
    const form = document.getElementById('timer-form');
    const strip = document.getElementById('clock-running');
    const errorLine = document.getElementById('timer-error');
    if (!list || !form || !window.Timers) return;

    const T = window.Timers;
    const math = T.math;
    let editing = null;
    let sounds = null;
    let previewOff = 0;

    function el(tag, className, text) {
        const node = document.createElement(tag);
        if (className) node.className = className;
        if (text !== undefined) node.textContent = text;
        return node;
    }

    function fail(err) { window.GlassShell.fail(errorLine, err); }

    function clearError() {
        errorLine.classList.add('hidden');
        form.querySelector('.g-form-error').hidden = true;
    }

    function wallTime(hhmm) {
        const parts = hhmm.split(':').map(Number);
        return new Date(2000, 0, 1, parts[0], parts[1]).toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' });
    }

    function soundName(id) {
        const option = Array.from(form.elements.sound.options).find((o) => o.value === id);
        return option ? option.textContent : 'Uploaded sound';
    }

    function about(t) {
        const kind = t.mode === 'until' ? 'Until ' + wallTime(t.until_time)
            : t.mode === 'up' ? (t.duration_seconds ? 'Counts up to ' + math.length(t.duration_seconds) : 'Counts up')
            : math.length(t.duration_seconds);
        const where = [t.ring_pod ? 'pod' : '', t.ring_phone ? 'phone' : ''].filter(Boolean).join(' and ');
        const bits = [kind];
        // A stopwatch with no end never rings.
        if (t.mode !== 'up' || t.duration_seconds) bits.push(soundName(t.sound) + (where ? ', also ' + where : ''));
        return bits.join(' · ');
    }

    function button(label, verb, primary) {
        const b = el('button', primary ? 'btn-primary' : 'btn', label);
        b.type = 'button';
        b.dataset.do = verb;
        return b;
    }

    function actions(t, state) {
        if (state === 'done') return [button('Dismiss', 'stop', true), button('Snooze ' + t.snooze_minutes + ' min', 'snooze')];
        if (state === 'running') {
            const out = t.mode === 'until' ? [] : [button('Pause', 'pause', true)];
            if (t.mode === 'down') out.push(button('+1 min', 'extend'));
            out.push(button(t.mode === 'up' && !t.keep ? 'Clear' : 'Stop', 'stop'));
            return out;
        }
        if (state === 'paused') return [button('Resume', 'start', true), button('Reset', 'stop')];
        return [button('Start', 'start', true), button('Edit', 'edit')];
    }

    function cardFor(t) {
        const v = math.view(t, T.now());
        const card = el('article', 'timer-card is-' + v.state);
        card.dataset.id = String(t.id);
        card.dataset.state = v.state;
        const head = el('div', 'timer-card-head');
        head.append(el('strong', '', t.name));
        const chip = { running: ['Running', 'info'], paused: ['Paused', ''], done: ['Finished', 'warn'] }[v.state];
        if (chip) head.append(el('span', 'g-chip ' + chip[1], chip[0]));
        const time = el('div', 'timer-card-time');
        time.dataset.time = '1';
        const bar = el('div', 'g-bar');
        bar.append(el('i'));
        const row = el('div', 'timer-card-actions');
        row.append(...actions(t, v.state));
        if (v.state !== 'idle') row.append(button('Edit', 'edit'));
        card.append(head, time, bar, el('small', '', about(t)), row);
        paintTime(card, t, v);
        return card;
    }

    function shown(t, v) { return v.text || wallTime(t.until_time); }

    function paintTime(card, t, v) {
        const time = card.querySelector('[data-time]');
        const text = shown(t, v);
        if (time.textContent !== text) time.textContent = text;
        const bar = card.querySelector('.g-bar');
        bar.hidden = v.part === null || v.state === 'idle';
        if (!bar.hidden) bar.firstChild.style.width = (v.part * 100).toFixed(1) + '%';
    }

    function paintStrip(timers) {
        const live = timers.map((t) => ({ t, v: math.view(t, T.now()) })).filter((x) => x.v.state !== 'idle');
        strip.hidden = !live.length;
        while (strip.children.length > live.length) strip.lastChild.remove();
        live.forEach(function (x, i) {
            let node = strip.children[i];
            if (!node) {
                node = el('div', 'clock-run');
                node.append(el('small'), el('b'));
                strip.append(node);
            }
            node.classList.toggle('is-done', x.v.state === 'done');
            const name = x.t.name + (x.v.state === 'paused' ? ', paused' : x.v.state === 'done' ? ', finished' : '');
            if (node.firstChild.textContent !== name) node.firstChild.textContent = name;
            if (node.lastChild.textContent !== shown(x.t, x.v)) node.lastChild.textContent = shown(x.t, x.v);
        });
    }

    function paint(timers) {
        const focused = document.activeElement && list.contains(document.activeElement) ? document.activeElement : null;
        const back = focused ? [focused.closest('[data-id]')?.dataset.id, focused.dataset.do] : null;
        list.replaceChildren(...(timers.length ? timers.map(cardFor) : [el('p', 'g-empty', 'No timers yet. Start a quick one above, or make one with its own name and sound.')]));
        if (back) {
            const card = list.querySelector('[data-id="' + back[0] + '"]');
            const again = card && (card.querySelector('[data-do="' + back[1] + '"]') || card.querySelector('button'));
            if (again) again.focus();
        }
        paintStrip(timers);
    }

    function onTick(timers) {
        let turned = false;
        timers.forEach(function (t) {
            const card = list.querySelector('[data-id="' + t.id + '"]');
            if (!card) return;
            const v = math.view(t, T.now());
            if (v.state !== card.dataset.state) turned = true;
            else paintTime(card, t, v);
        });
        if (turned) paint(timers);
        else paintStrip(timers);
    }

    function find(id) { return T.all().find((t) => t.id === Number(id)); }

    list.addEventListener('click', function (event) {
        const b = event.target.closest('[data-do]');
        if (!b) return;
        const t = find(b.closest('[data-id]').dataset.id);
        if (!t) return;
        clearError();
        if (b.dataset.do === 'edit') {
            open(t);
            return;
        }
        b.disabled = true;
        T.act(t.id, b.dataset.do, b.dataset.do === 'extend' ? { seconds: 60 } : {}).catch(fail).finally(() => { b.disabled = false; });
    });

    document.getElementById('timer-quick').addEventListener('click', function (event) {
        const b = event.target.closest('[data-quick]');
        if (!b) return;
        clearError();
        const up = b.dataset.quick === 'up';
        b.disabled = true;
        T.create({
            name: b.dataset.name || '',
            mode: up ? 'up' : 'down',
            duration_seconds: up ? null : Number(b.dataset.quick),
            keep: false,
            start: true,
        }).catch(fail).finally(() => { b.disabled = false; });
    });

    /* Form */
    function showMode() {
        const mode = form.elements.mode.value;
        form.querySelectorAll('[data-for]').forEach((node) => { node.hidden = !node.dataset.for.split(' ').includes(mode); });
        form.querySelector('[data-length-label]').textContent = mode === 'up' ? 'Ring after (leave empty for a plain stopwatch)' : 'Length';
    }

    function loadSounds() {
        if (sounds) return sounds;
        sounds = T.sounds().then(function (data) {
            (data.uploads || []).forEach(function (s) {
                const o = el('option', '', s.label);
                o.value = s.id;
                form.elements.sound.append(o);
            });
            paint(T.all());
        }).catch(function () { sounds = null; });
        return sounds;
    }

    function open(t) {
        editing = t || null;
        const f = form.elements;
        form.reset();
        clearError();
        const length = t && t.duration_seconds ? t.duration_seconds : null;
        document.getElementById('timer-modal-title').textContent = t ? 'Edit timer' : 'New timer';
        document.getElementById('timer-delete').classList.toggle('hidden', !t);
        if (t) {
            f.name.value = t.name;
            f.mode.value = t.mode;
            f.until_time.value = t.until_time || '';
            f.ring_seconds.value = t.ring_seconds;
            f.snooze_minutes.value = t.snooze_minutes;
            ['notify', 'ring_pod', 'ring_phone', 'keep'].forEach((key) => { f[key].checked = t[key]; });
            if (length) {
                f.h.value = Math.floor(length / 3600) || '';
                f.m.value = Math.floor((length % 3600) / 60) || '';
                f.s.value = length % 60 || '';
            }
        }
        // The length of a running timer changes with +1 min, not here.
        const live = !!t && (t.state === 'running' || t.state === 'paused');
        [f.mode, f.h, f.m, f.s, f.until_time].forEach((input) => { input.disabled = live; });
        form.querySelector('button[value="start"]').hidden = live;
        form.querySelector('button[value="start"]').classList.toggle('hidden', live);
        showMode();
        loadSounds().then(function () { if (t) f.sound.value = t.sound; });
        if (t) f.sound.value = t.sound;
        window.GlassShell.openModal('timer-modal');
        f.name.focus();
    }

    function fields() {
        const f = form.elements;
        const out = {
            name: f.name.value.trim(),
            sound: f.sound.value,
            ring_seconds: Number(f.ring_seconds.value),
            snooze_minutes: Number(f.snooze_minutes.value),
            notify: f.notify.checked,
            ring_pod: f.ring_pod.checked,
            ring_phone: f.ring_phone.checked,
            keep: f.keep.checked,
        };
        if (!f.mode.disabled) {
            const total = Number(f.h.value || 0) * 3600 + Number(f.m.value || 0) * 60 + Number(f.s.value || 0);
            out.mode = f.mode.value;
            out.duration_seconds = out.mode === 'until' || !total ? null : total;
            out.until_time = out.mode === 'until' ? f.until_time.value : null;
        }
        return out;
    }

    form.addEventListener('submit', function (event) {
        event.preventDefault();
        clearError();
        const start = event.submitter && event.submitter.value === 'start';
        const buttons = form.querySelectorAll('button[type="submit"]');
        buttons.forEach((b) => { b.disabled = true; });
        const body = fields();
        const work = editing
            ? T.save(editing.id, body).then((r) => (start ? T.act(r.timer.id, 'start') : r))
            : T.create(Object.assign(body, { start: !!start }));
        work.then(function () { window.GlassShell.closeModal('timer-modal'); }).catch(fail)
            .finally(() => buttons.forEach((b) => { b.disabled = false; }));
    });
    form.elements.mode.addEventListener('change', showMode);

    document.getElementById('timer-new').addEventListener('click', () => open(null));
    document.getElementById('timer-delete').addEventListener('click', async function () {
        const t = editing;
        if (!t) return;
        const ok = await window.AppModal.confirm({ title: 'Delete timer', message: 'Delete ' + t.name + '?', confirmLabel: 'Delete', danger: true });
        if (!ok) return;
        T.act(t.id, 'delete').then(() => window.GlassShell.closeModal('timer-modal')).catch(fail);
    });
    document.getElementById('timer-preview').addEventListener('click', function () {
        clearTimeout(previewOff);
        window.AlarmSound.play(form.elements.sound.value).then(function () {
            previewOff = setTimeout(window.AlarmSound.stop, 4000);
        }).catch(() => fail(new Error('The browser blocked the sound. Click Listen again.')));
    });

    const note = document.getElementById('timer-permission');
    function askNote() { note.hidden = !(window.isSecureContext && 'Notification' in window && Notification.permission === 'default'); }
    document.getElementById('timer-allow').addEventListener('click', () => Notification.requestPermission().then(askNote));
    askNote();

    T.on(paint, onTick);
    loadSounds();
})();
