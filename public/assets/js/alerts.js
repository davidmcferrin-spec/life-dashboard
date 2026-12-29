/**
 * alerts.js — the Alerts page: what each rule watches, how it stands, and the form to change one.
 */
'use strict';

const AlertView = (function () {
    /** The chip and its color for one rule. */
    function status(rule) {
        if (!rule.enabled) return ['Off', 'neutral'];
        if (!rule.readable && rule.test !== 'silent') return ['No reading', 'stale'];
        if (rule.state === 'firing') return ['Alert', 'bad'];
        if (rule.state === 'pending') return ['Watching', 'warn'];
        return rule.state === 'new' ? ['Not checked yet', 'neutral'] : ['Normal', 'ok'];
    }

    /** "over 30 °C for 10 min" */
    function condition(rule) {
        const minutes = rule.for_minutes;
        const span = minutes >= 60 && minutes % 60 === 0 ? minutes / 60 + ' h' : minutes + ' min';
        return rule.condition + (minutes > 0 ? ' for ' + span : '');
    }

    function convert(value, from, to) {
        if (from === '°C' && to === '°F') return value * 9 / 5 + 32;
        if (from === '°F' && to === '°C') return (value - 32) * 5 / 9;
        return value;
    }

    /** The tests that make sense for a reading. A state is never over or under. */
    function tests(reading) {
        return reading && reading.choices.length
            ? [['is', 'Changes to'], ['silent', 'Stops answering']]
            : [['above', 'Goes over'], ['below', 'Goes under'], ['silent', 'Stops answering']];
    }

    /** The line under the name. A name written from the rule already says the rule. */
    function detail(rule) {
        const said = rule.reading_label + ' ' + condition(rule);
        return [said === rule.name ? '' : said, rule.now ? 'now ' + rule.now : ''].filter(Boolean).join(' · ');
    }

    const LEVELS = { off: 'Phone: off', notify: 'Phone: notify', popup: 'Phone: pop up' };

    /** The choices under their headings, in the order they came. */
    function groups(choices) {
        const out = new Map();
        choices.forEach(function (one) {
            if (!out.has(one.group)) out.set(one.group, []);
            out.get(one.group).push(one);
        });
        return Array.from(out);
    }

    /** With alerts off for the phone, only what is not an alert can still reach it. */
    function muted(choice, alertsOn) { return !alertsOn && !choice.key.startsWith('kind:'); }

    /** What the row says under its name. One that goes nowhere should not look like it is on. */
    function note(choice, alertsOn) {
        const phone = choice.level !== 'off' && !muted(choice, alertsOn);
        const nowhere = !choice.web && !choice.pod && !phone;
        return [choice.detail, nowhere ? 'Goes nowhere' : ''].filter(Boolean).join(' · ');
    }

    return { note, status, condition, convert, tests, detail, groups, muted, LEVELS };
})();

(function () {
    if (typeof document === 'undefined') return;
    const list = document.getElementById('alerts-list');
    if (!list) return;
    const POLL_MS = 60000;
    const api = window.LD.api;
    const errorLine = document.getElementById('alerts-error');
    const count = document.getElementById('alerts-count');
    const form = document.getElementById('alert-form');
    const nowLine = document.getElementById('alert-now');
    const remove = document.getElementById('alert-delete');
    const field = form.elements;
    let rules = [];
    let readings = null;
    let editing = null;
    let turn = 0;
    const phoneList = document.getElementById('phone-list');
    const phoneAll = document.getElementById('phone-all');
    let phoneTurn = 0;

    function el(tag, className, text) {
        const node = document.createElement(tag);
        if (className) node.className = className;
        if (text !== undefined) node.textContent = text;
        return node;
    }

    function options(select, pairs, value) {
        select.replaceChildren.apply(select, pairs.map(([key, label]) => new Option(label, key)));
        if (value !== undefined && value !== null && pairs.some((pair) => pair[0] === String(value))) select.value = String(value);
    }

    function draw() {
        const on = rules.filter((rule) => rule.enabled);
        const firing = on.filter((rule) => rule.state === 'firing').length;
        count.textContent = rules.length === 0 ? 'Nothing is watched yet.'
            : on.length + ' on, ' + (firing ? firing + ' alerting now' : 'none alerting');
        if (rules.length === 0) {
            list.replaceChildren(el('p', 'g-empty', 'Watch a temperature, a wattage, or anything Wake Hub and the uptime checks can read. Pick New alert to start.'));
            return;
        }
        list.replaceChildren.apply(list, rules.map(function (rule) {
            const row = el('div', 'g-row');
            const about = el('div');
            const [word, color] = AlertView.status(rule);
            about.append(el('b', '', rule.name), el('small', '', AlertView.detail(rule)));
            const end = el('div', 'end alert-end');
            const flip = el('button', 'btn', rule.enabled ? 'Turn off' : 'Turn on');
            const edit = el('button', 'btn', 'Edit');
            flip.type = edit.type = 'button';
            flip.setAttribute('aria-label', flip.textContent + ' ' + rule.name);
            edit.setAttribute('aria-label', 'Edit ' + rule.name);
            flip.addEventListener('click', function () {
                flip.disabled = true;
                save('/alerts/' + rule.id, { enabled: !rule.enabled });
            });
            edit.addEventListener('click', function () { open(rule); });
            end.append(el('span', 'g-chip ' + color, word), flip, edit);
            row.append(about, end);
            return row;
        }));
    }

    function drawPhone(data) {
        phoneAll.checked = data.alerts_on;
        phoneAll.disabled = false;
        const rows = [];
        AlertView.groups(data.choices).forEach(function ([name, choices]) {
            rows.push(el('h3', 'phone-group', name));
            choices.forEach(function (choice) {
                const row = el('div', 'g-row');
                const about = el('div');
                about.append(el('b', '', choice.label));
                const said = AlertView.note(choice, data.alerts_on);
                if (said) about.append(el('small', '', said));
                const end = el('div', 'end alert-end');
                if (choice.active) end.append(el('span', 'g-chip bad', 'Alert'));
                [['web', 'Web'], ['pod', 'Pod']].forEach(function ([channel, name]) {
                    const label = el('label', 'phone-check');
                    const box = el('input');
                    box.type = 'checkbox';
                    box.checked = choice[channel];
                    box.dataset.key = choice.key;
                    box.dataset.set = channel;
                    box.setAttribute('aria-label', name + ', ' + choice.label);
                    label.append(box, name);
                    end.append(label);
                });
                const select = el('select', 'input');
                select.setAttribute('aria-label', 'Phone, ' + choice.label);
                select.dataset.set = 'level';
                options(select, choice.levels.map((level) => [level, AlertView.LEVELS[level]]), choice.level);
                select.dataset.key = choice.key;
                select.disabled = AlertView.muted(choice, data.alerts_on);
                end.append(select);
                row.append(about, end);
                rows.push(row);
            });
        });
        const held = phoneList.contains(document.activeElement) ? document.activeElement.dataset : null;
        const back = held && { key: held.key, set: held.set };
        phoneList.replaceChildren.apply(phoneList, rows);
        if (back) Array.from(phoneList.querySelectorAll('[data-key]')).find((one) => one.dataset.key === back.key && one.dataset.set === back.set)?.focus();
    }

    function readPhone() {
        const mine = ++phoneTurn;
        return api.get('/alerts/phone').then(function (data) { if (mine === phoneTurn) drawPhone(data); })
            .catch(function (err) { if (mine === phoneTurn) GlassShell.fail(errorLine, err); });
    }

    function savePhone(body) {
        const mine = ++phoneTurn;
        return api.post('/alerts/phone', body).then(function (data) {
            errorLine.classList.add('hidden');
            if (mine === phoneTurn) drawPhone(data);
        }).catch(function (err) {
            // Put back what is really saved.
            return readPhone().then(function () { GlassShell.fail(errorLine, err); });
        });
    }

    function read() {
        const mine = ++turn;
        // Not under a hand that is choosing.
        if (!phoneList.contains(document.activeElement)) readPhone();
        return api.get('/alerts').then(function (data) {
            if (mine !== turn) return;
            rules = data.alerts;
            errorLine.classList.add('hidden');
            draw();
        }).catch(function (err) { if (mine === turn) GlassShell.fail(errorLine, err); });
    }

    function save(path, body) {
        turn += 1;
        return api.post(path, body).then(read, function (err) {
            GlassShell.fail(errorLine, err);
            draw();
            throw err;
        }).catch(function () { return false; });
    }

    function picked() { return (readings || []).find((one) => one.key === field.reading.value) || null; }

    function shape() {
        const one = picked();
        const test = field.test.value;
        form.querySelectorAll('[data-for]').forEach(function (label) {
            const uses = label.dataset.for.split(' ');
            const number = test === 'above' || test === 'below';
            label.hidden = !(uses.includes(test) || (uses.includes('unit') && number && one && one.unit === '°C'));
        });
        document.getElementById('alert-limit').textContent = one && one.unit && one.unit !== '°C' ? 'Limit (' + one.unit + ')' : 'Limit';
        remove.hidden = !editing;
    }

    /** Fill in what the picked reading allows, and show what it says now. */
    function pick(rule) {
        const one = picked();
        options(field.test, AlertView.tests(one), rule ? rule.test : field.test.value);
        options(field.want, (one ? one.choices : []).map((name) => [name, name]), rule ? rule.want : field.want.value);
        shape();
        nowLine.textContent = one ? 'Reading it…' : '';
        if (!one) return;
        api.get('/alerts/reading?key=' + encodeURIComponent(one.key)).then(function (now) {
            if (field.reading.value !== one.key) return;
            nowLine.dataset.value = now.value === null ? '' : String(now.value);
            nowLine.dataset.text = now.text;
            say();
        }).catch(function () { if (field.reading.value === one.key) nowLine.textContent = 'It could not be read just now.'; });
    }

    function say() {
        const one = picked();
        const value = nowLine.dataset.value;
        if (!one) return;
        if (one.unit === '°C' && value) nowLine.textContent = 'Now ' + Math.round(AlertView.convert(Number(value), '°C', field.unit.value) * 10) / 10 + ' ' + field.unit.value;
        else nowLine.textContent = nowLine.dataset.text ? 'Now ' + nowLine.dataset.text : 'It is not answering right now.';
    }

    function open(rule) {
        editing = rule || null;
        form.reset();
        delete nowLine.dataset.value;
        delete nowLine.dataset.text;
        nowLine.textContent = '';
        document.getElementById('alert-modal-title').textContent = rule ? 'Edit alert' : 'New alert';
        field.reading.replaceChildren(new Option('Loading…', ''));
        field.web.checked = rule ? rule.web : true;
        field.phone.checked = rule ? rule.phone : true;
        field.pod.checked = rule ? rule.pod : false;
        field.urgent.checked = rule ? rule.urgent : false;
        field.tell_clear.checked = rule ? rule.tell_clear : true;
        field.unit.value = rule && rule.unit === '°C' ? '°C' : (rule && rule.unit === '°F') || navigator.language === 'en-US' ? '°F' : '°C';
        if (rule) {
            field.name.value = rule.name;
            field.threshold.value = rule.threshold === null ? '' : rule.threshold;
            ['for_minutes', 'repeat_minutes'].forEach(function (key) {
                // A tool can save a length the list does not have.
                field[key].querySelectorAll('[data-extra]').forEach((option) => option.remove());
                if (!Array.from(field[key].options).some((option) => option.value === String(rule[key]))) {
                    const extra = new Option(rule[key] + ' minutes', String(rule[key]));
                    extra.dataset.extra = '';
                    field[key].append(extra);
                }
                field[key].value = String(rule[key]);
            });
        }
        shape();
        GlassShell.openModal('alert-modal');
        api.get('/alerts/readings').then(function (data) {
            if (editing !== (rule || null)) return;
            readings = data.readings;
            const groups = new Map();
            readings.forEach(function (one) {
                if (!groups.has(one.group)) groups.set(one.group, []);
                groups.get(one.group).push(new Option(one.subject + ': ' + one.label, one.key));
            });
            field.reading.replaceChildren(new Option(readings.length ? 'Pick a reading' : 'Nothing to watch yet', ''));
            groups.forEach(function (rows, name) {
                const group = el('optgroup');
                group.label = name;
                group.append.apply(group, rows);
                field.reading.append(group);
            });
            if (rule && !picked()) {
                if (!readings.some((one) => one.key === rule.reading)) field.reading.append(new Option(rule.reading_label + ' (not found now)', rule.reading));
                field.reading.value = rule.reading;
            }
            if (rule && !picked()) {
                // Its source is away. The rest of the rule can still be changed.
                options(field.test, [[rule.test, rule.test === 'silent' ? 'Stops answering' : rule.condition]], rule.test);
                shape();
                nowLine.textContent = 'It is not answering right now.';
            } else {
                pick(rule);
            }
            if (data.problems.length) GlassShell.fail(errorLine, new Error(data.problems.join(' ')));
        }).catch(function (err) { GlassShell.fail(errorLine, err); });
    }

    form.addEventListener('submit', function (event) {
        event.preventDefault();
        const one = picked();
        const test = field.test.value;
        const body = {
            name: field.name.value.trim(), for_minutes: Number(field.for_minutes.value), repeat_minutes: Number(field.repeat_minutes.value),
            web: field.web.checked, phone: field.phone.checked, pod: field.pod.checked, urgent: field.urgent.checked, tell_clear: field.tell_clear.checked,
        };
        if (test === 'above' || test === 'below') body.threshold = field.threshold.value === '' ? null : Number(field.threshold.value);
        if (one || !editing) {
            body.reading = field.reading.value;
            body.test = test;
            if (test === 'is') body.want = field.want.value;
            if (one && one.unit === '°C') body.unit = field.unit.value;
        }
        const button = form.querySelector('[type="submit"]');
        button.disabled = true;
        turn += 1;
        api.post(editing ? '/alerts/' + editing.id : '/alerts', body).then(function () {
            GlassShell.closeModal('alert-modal');
            return read();
        }).catch(function (err) { GlassShell.fail(errorLine, err); }).finally(function () { button.disabled = false; });
    });

    remove.addEventListener('click', async function () {
        const rule = editing;
        if (!rule || !await window.AppModal.confirm({ title: 'Delete ' + rule.name + '?', message: 'It stops being checked. Notifications it already sent stay.', confirmLabel: 'Delete', danger: true })) return;
        api.post('/alerts/' + rule.id + '/delete', { confirm: true }).then(function () {
            GlassShell.closeModal('alert-modal');
            return read();
        }).catch(function (err) { GlassShell.fail(errorLine, err); });
    });

    document.getElementById('alerts-new').addEventListener('click', function () { open(null); });
    document.getElementById('alerts-check').addEventListener('click', function (event) {
        const button = event.currentTarget;
        button.disabled = true;
        save('/alerts/check', {}).finally(function () { button.disabled = false; });
    });
    phoneAll.addEventListener('change', function () { savePhone({ alerts_on: phoneAll.checked }); });
    phoneList.addEventListener('change', function (event) {
        const input = event.target;
        savePhone({ key: input.dataset.key, [input.dataset.set]: input.type === 'checkbox' ? input.checked : input.value });
    });
    const push = document.getElementById('push-form');
    function savePush() {
        const f = push.elements;
        return api.post('/alerts/push', { url: f.url.value, topic: f.topic.value, token: f.token.value, details: f.details.checked, enabled: f.enabled.checked });
    }
    function pushBusy(on) {
        if (on) push.querySelector('.g-form-error').hidden = true;
        push.querySelectorAll('.g-form-actions .btn-primary, #push-test').forEach(function (button) { button.disabled = on; }); }
    document.getElementById('push-open').addEventListener('click', function () {
        api.get('/alerts/push').then(function (saved) {
            push.reset();
            const f = push.elements;
            f.url.value = saved.url;
            f.topic.value = saved.topic;
            f.token.placeholder = saved.token_hint ? 'Saved: ' + saved.token_hint : 'Optional';
            f.details.checked = saved.details;
            f.enabled.checked = saved.enabled;
            GlassShell.openModal('push-modal');
        }).catch(function (err) { GlassShell.fail(errorLine, err); });
    });
    push.addEventListener('submit', function (event) {
        event.preventDefault();
        pushBusy(true);
        savePush().then(function () { GlassShell.closeModal('push-modal'); })
            .catch(function (err) { GlassShell.fail(errorLine, err); }).finally(function () { pushBusy(false); });
    });
    document.getElementById('push-test').addEventListener('click', function (event) {
        const button = event.currentTarget;
        pushBusy(true);
        savePush().then(function () { return api.post('/alerts/push/test', {}); }).then(function () {
            button.textContent = 'Sent. Look at your phone';
            setTimeout(function () { button.textContent = 'Save and test'; }, 5000);
        }).catch(function (err) { GlassShell.fail(errorLine, err); }).finally(function () { pushBusy(false); });
    });
    field.reading.addEventListener('change', function () { pick(null); });
    field.test.addEventListener('change', shape);
    field.unit.addEventListener('change', say);
    read();
    setInterval(function () { if (!document.hidden) read(); }, POLL_MS);
    document.addEventListener('visibilitychange', function () { if (!document.hidden) read(); });
})();

if (typeof module !== 'undefined') module.exports = AlertView;
