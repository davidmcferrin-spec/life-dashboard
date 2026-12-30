(function (root) {
    'use strict';

    var DESTRUCTIVE = { off: 1, cycle: 1, reboot: 1, shutdown: 1 };
    var FULL = [
        { action: 'on', label: 'On' },
        { action: 'off', label: 'Off' },
        { action: 'cycle', label: 'Cycle' },
        { action: 'reboot', label: 'Reboot' },
        { action: 'shutdown', label: 'Shutdown' }
    ];
    var SWITCH = [
        { action: 'on', label: 'On' },
        { action: 'off', label: 'Off' },
        { action: 'cycle', label: 'Cycle' }
    ];
    var ROKU = [
        { action: 'on', label: 'On' },
        { action: 'off', label: 'Off' }
    ];

    function actionsFor(type) {
        if (type === 'roku' || type === 'samsung' || type === 'android_tv') {
            return ROKU;
        }
        if (type === 'plug' || type === 'outlet') {
            return SWITCH;
        }
        if (type === 'pdu') {
            return [];
        }
        return FULL;
    }

    function canWake(type) {
        return !type || type === 'device';
    }

    function destructive(action) {
        return Object.prototype.hasOwnProperty.call(DESTRUCTIVE, String(action || '').toLowerCase());
    }

    var SALVO_HOLD = { off: 1, cycle: 1, shutdown: 1 };

    function salvoNeedsConfirm(salvo) {
        var steps = salvo && salvo.steps;
        if (!Array.isArray(steps)) {
            return false;
        }
        return steps.some(function (step) {
            return Object.prototype.hasOwnProperty.call(SALVO_HOLD, String(step && step.action || '').toLowerCase());
        });
    }

    function salvoRunPath(slug) {
        return '/api/v1/wakehub/salvos/' + encodeURIComponent(slug) + '/run';
    }

    function salvoLine(payload) {
        var rows = payload && payload.results;
        if (!Array.isArray(rows) || !rows.length) {
            return payload && payload.stopped ? 'Stopped.' : 'Ran.';
        }
        return rows.map(function (row) {
            var label = row.name || row.kind || 'step';
            var action = row.action ? ' ' + row.action : '';
            if (row.ok === false) {
                return label + action + ' failed' + (row.detail ? ': ' + row.detail : '');
            }
            return label + action + ' ok';
        }).join(' · ');
    }

    function salvoConfirmCopy(name) {
        var label = name && String(name).trim() ? String(name).trim() : 'this salvo';
        return 'Run ' + label + '? It can turn machines off or cycle their power.';
    }

    function salvoEditUrl(url) {
        if (typeof url !== 'string' || !/^https?:\/\//i.test(url) || url.indexOf('@') !== -1) {
            return '';
        }
        return url.replace(/\/+$/, '') + '#/salvos';
    }

    function confirmCopy(name, action) {
        var machine = name && String(name).trim() ? String(name).trim() : 'this machine';
        if (action === 'off' || action === 'shutdown') {
            return 'Turn off ' + machine + '? This drops its power.';
        }
        if (action === 'cycle') {
            return 'Power-cycle ' + machine + '? It will turn off, then on.';
        }
        if (action === 'reboot') {
            return 'Reboot ' + machine + '? It will go down and come back.';
        }
        return 'Send ' + action + ' to ' + machine + '?';
    }

    function errorText(payload) {
        var code = payload && payload.code ? String(payload.code) : '';
        var message = payload && payload.error ? String(payload.error) : '';
        if (code === 'wakehub_unconfigured') {
            return message || 'Wake Hub is not configured. Save the base URL and token under Settings.';
        }
        if (code === 'wakehub_unreachable') {
            return message || 'Wake Hub is unreachable.';
        }
        if (code === 'wakehub_unauthorized') {
            return message || 'Wake Hub rejected the token.';
        }
        if (code === 'confirmation_required') {
            return message || 'That power action needs confirmation.';
        }
        if (code === 'wakehub_update') {
            return message || 'Update Wake Hub to use this.';
        }
        return message || 'Wake Hub did not answer.';
    }

    function isTv(type) {
        return type === 'roku' || type === 'samsung' || type === 'android_tv';
    }

    function remoteOffKey(kind, key) {
        var name = String(key || '');
        if (kind === 'roku') {
            return name === 'PowerOff' || name === 'Power';
        }
        if (kind === 'android_tv') {
            return name === 'Sleep' || name === 'KEYCODE_SLEEP';
        }
        if (kind === 'samsung') {
            return name === 'KEY_POWER' || name === 'KEY_POWEROFF';
        }
        return false;
    }

    function iconSrc(payload) {
        var type = payload && payload.content_type ? String(payload.content_type) : '';
        var data = payload && payload.data_base64 ? String(payload.data_base64) : '';
        var size = payload && typeof payload.size === 'number' ? payload.size : 0;
        if (!/^image\/(jpeg|jpg|png|gif|webp)$/.test(type) || !data || size > 262144) {
            return '';
        }
        return 'data:' + (type === 'image/jpg' ? 'image/jpeg' : type) + ';base64,' + data;
    }

    function nowApp(payload) {
        var app = payload && payload.app;
        if (app && typeof app === 'object') {
            return String(app.name || app.id || '');
        }
        return app ? String(app) : String((payload && (payload.name || payload.id)) || '');
    }

    function infoLine(payload) {
        return [payload.model || payload.model_name, payload.name, payload.software_version || payload.android_version, payload.manufacturer]
            .filter(Boolean)
            .map(String)
            .join(' · ');
    }

    function powerBody(deviceId, action, confirm, method) {
        var body = {
            action: action,
            confirm: destructive(action) ? confirm === true : false
        };
        if (method) {
            body.method = method;
        }
        return { device_id: deviceId, body: body };
    }

    function wattsText(value) {
        if (typeof value !== 'number' || !Number.isFinite(value)) {
            return '';
        }
        var n = value;
        var rounded = Math.round(n * 10) / 10;
        var text = Math.abs(rounded - Math.round(rounded)) < 0.05 ? String(Math.round(rounded)) : String(rounded);
        return text + ' W';
    }

    function firmwareText(source) {
        if (!source || !source.firmware_status) {
            return '';
        }
        if (source.firmware_status === 'reported') {
            var text = source.firmware || source.firmware_id;
            return text ? 'Firmware ' + text : 'Firmware not reported';
        }
        if (source.firmware_status === 'missing') {
            return 'Firmware not reported';
        }
        if (source.firmware_status === 'error') {
            return 'Firmware could not be read';
        }
        return 'Firmware not read yet';
    }

    function wattsAge(at, failed) {
        var stamp = '';
        if (at) {
            stamp = 'as of ' + String(at).replace('T', ' ').replace('+00:00', ' UTC').replace(/Z$/, ' UTC');
        }
        if (failed) {
            return stamp ? 'last read failed · ' + stamp : 'last read failed';
        }
        return stamp;
    }

    function plugFace(status) {
        var result = status && status.result ? status.result : (status || {});
        var face = { watts: '', age: '', failed: false, reach: '', firmware: '' };
        if (result && typeof result.power_w === 'number' && Number.isFinite(result.power_w)) {
            face.watts = wattsText(result.power_w);
            face.age = wattsAge(result.power_w_at, false);
        }
        if (status && status.state && status.state.label) {
            face.reach = status.state.label;
            face.level = status.state.level;
            face.detail = status.state.detail || '';
        } else if (result && result.on === true) {
            face.reach = 'On';
        } else if (result && result.on === false) {
            face.reach = 'Off';
        }
        // A Pill that only reads probes has nothing to turn on.
        face.output = !(result && result.controllable === false);
        face.firmware = firmwareText(result);
        return face;
    }

    var LIGHTS = { light: 'Light', rgb: 'Color', rgbw: 'Color', cct: 'White' };

    /** The channels of a light controller that can be dimmed or colored. */
    function lightChannels(result) {
        var rows = result && Array.isArray(result.channels) ? result.channels : [];
        return rows.filter(function (row) {
            return row && Object.prototype.hasOwnProperty.call(LIGHTS, row.component) && Number.isInteger(row.id);
        });
    }

    function lightLabel(channel) {
        return LIGHTS[channel.component] + ' ' + (channel.id + 1);
    }

    /** The settings one channel takes, with where each stands now. */
    function lightControls(channel) {
        var out = [];
        if (channel.component === 'rgb' || channel.component === 'rgbw') {
            out.push({ key: 'rgb', label: 'Color', type: 'color', value: rgbToHex(channel.rgb) });
        }
        out.push({ key: 'brightness', label: 'Brightness', type: 'range', min: 0, max: 100, value: channel.brightness });
        if (channel.component === 'rgbw') {
            out.push({ key: 'white', label: 'White', type: 'range', min: 0, max: 255, value: channel.white });
        }
        if (channel.component === 'cct') {
            var span = Array.isArray(channel.ct_range) && channel.ct_range[0] && channel.ct_range[1] ? channel.ct_range : [2700, 6500];
            out.push({ key: 'ct', label: 'Warmth (K)', type: 'range', min: span[0], max: span[1], value: channel.ct });
        }
        return out;
    }

    function rgbToHex(rgb) {
        if (!Array.isArray(rgb) || rgb.length !== 3) {
            return '#ffffff';
        }
        return '#' + rgb.map(function (part) {
            return Math.max(0, Math.min(255, Math.round(Number(part) || 0))).toString(16).padStart(2, '0');
        }).join('');
    }

    function lightBody(channel, key, value) {
        var body = { action: 'set', confirm: false, component: channel.component, channel: channel.id };
        body[key] = key === 'rgb'
            ? [1, 3, 5].map(function (at) { return parseInt(value.slice(at, at + 2), 16); })
            : Math.round(Number(value));
        return body;
    }

    // What to ask next: a PDU answers for its outlets, and a JetKVM is asked once per
    // visit because a status read can take the single console session it allows.
    function readsFor(devices, first) {
        return (devices || []).filter(function (device) {
            if (device.type === 'outlet' || device.enabled === false) {
                return false;
            }
            return first || device.type !== 'jetkvm';
        });
    }

    function stamp(date) {
        return date.toISOString().replace(/\.\d{3}Z$/, 'Z');
    }

    function powerLogQuery(range, now, custom) {
        var end = now && typeof now.getTime === 'function' ? new Date(now.getTime()) : new Date();
        var day = 86400000;
        var mode = range === 'week' || range === 'quarter' || range === 'older' || range === 'custom' ? range : 'day';
        if (mode === 'older') {
            return {
                since: '2000-01-01T00:00:00Z',
                until: stamp(new Date(end.getTime() - 90 * day)),
                limit: 2000,
                offset: 0,
                newest: true,
                range: 'older'
            };
        }
        if (mode === 'custom') {
            return {
                since: custom && custom.since ? custom.since : '',
                until: custom && custom.until ? custom.until : '',
                limit: 2000,
                offset: 0,
                newest: true,
                range: 'custom'
            };
        }
        var start = new Date(end.getTime());
        if (mode === 'week') {
            start = new Date(end.getTime() - 7 * day);
        } else if (mode === 'quarter') {
            start = new Date(end.getTime() - 90 * day);
        } else {
            start = new Date(end.getTime() - day);
        }
        return { since: stamp(start), until: stamp(end), limit: 2000, offset: 0, newest: true, range: mode };
    }

    function logPageContinues(log, limit, offset) {
        if (!log) {
            return false;
        }
        if (typeof log.has_more === 'boolean') {
            return log.has_more;
        }
        var points = Array.isArray(log.points) ? log.points.length : 0;
        var rollups = Array.isArray(log.rollups) ? log.rollups.length : 0;
        var start = typeof offset === 'number' ? offset : 0;
        if (typeof log.points_total === 'number' || typeof log.rollups_total === 'number') {
            var morePoints = typeof log.points_total === 'number' && start + points < log.points_total;
            var moreRollups = typeof log.rollups_total === 'number' && start + rollups < log.rollups_total;
            return morePoints || moreRollups;
        }
        return points === limit || rollups === limit;
    }

    function chartBuckets(rows, maxBars) {
        var series = (rows || []).filter(function (point) {
            return point && Number.isFinite(Number(point.mean_w));
        });
        var cap = maxBars > 0 ? maxBars : 96;
        if (!series.length) {
            return [];
        }
        var size = Math.ceil(series.length / cap);
        var out = [];
        var index = 0;
        while (index < series.length) {
            var slice = series.slice(index, index + size);
            var mean = 0;
            var high = null;
            slice.forEach(function (point) {
                var value = Number(point.mean_w);
                mean += value;
                var peak = point.high_w == null ? value : Number(point.high_w);
                if (Number.isFinite(peak)) {
                    high = high == null ? peak : Math.max(high, peak);
                }
            });
            out.push({
                mean_w: mean / slice.length,
                high_w: high,
                at: slice[0].at || '',
                until: slice[slice.length - 1].at || ''
            });
            index += size;
        }
        return out;
    }

    function rollupLine(log) {
        var rollups = log && Array.isArray(log.rollups) ? log.rollups : [];
        if (!rollups.length) {
            return '';
        }
        var last = rollups[rollups.length - 1];
        var hours = last.hours || (log && log.hours) || 3;
        var mean = last.mean_w != null ? last.mean_w : '';
        return hours + ' h mean ' + mean + ' W · high ' + last.high_w + ' W';
    }

    function encodeQuery(query) {
        return ['since', 'until', 'limit', 'offset', 'newest'].filter(function (key) {
            return query[key] != null && query[key] !== '';
        }).map(function (key) {
            return encodeURIComponent(key) + '=' + encodeURIComponent(String(query[key]));
        }).join('&');
    }

    function logUrl(id, query) {
        return '/api/v1/wakehub/devices/' + encodeURIComponent(id) + '/power-log?' + encodeQuery(query);
    }

    function nextLogQuery(query) {
        return {
            since: query.since,
            until: query.until,
            limit: query.limit,
            offset: (query.offset || 0) + query.limit,
            newest: true,
            range: query.range
        };
    }

    function logHeaderAge(device) {
        if (!device) {
            return '';
        }
        var reading = typeof device.power_w === 'number';
        if (reading || device.powerFailed) {
            return wattsAge(device.power_w_at, !!device.powerFailed);
        }
        return '';
    }

    root.WakeHubCard = {
        destructive: destructive,
        confirmCopy: confirmCopy,
        errorText: errorText,
        powerBody: powerBody,
        actionsFor: actionsFor,
        isTv: isTv,
        remoteOffKey: remoteOffKey,
        iconSrc: iconSrc,
        nowApp: nowApp,
        infoLine: infoLine,
        canWake: canWake,
        wattsText: wattsText,
        wattsAge: wattsAge,
        firmwareText: firmwareText,
        plugFace: plugFace,
        lightChannels: lightChannels,
        lightLabel: lightLabel,
        lightControls: lightControls,
        lightBody: lightBody,
        readsFor: readsFor,
        salvoNeedsConfirm: salvoNeedsConfirm,
        salvoRunPath: salvoRunPath,
        salvoLine: salvoLine,
        salvoConfirmCopy: salvoConfirmCopy,
        salvoEditUrl: salvoEditUrl,
        powerLogQuery: powerLogQuery,
        logPageContinues: logPageContinues,
        chartBuckets: chartBuckets,
        rollupLine: rollupLine,
        encodeQuery: encodeQuery,
        logUrl: logUrl,
        nextLogQuery: nextLogQuery,
        logHeaderAge: logHeaderAge
    };

    if (typeof document === 'undefined') {
        return;
    }

    function icon(name) {
        var tpl = document.getElementById('wake-ico-' + name);
        if (!tpl) {
            return '';
        }
        return tpl.innerHTML;
    }

    function csrf() {
        return root.getCsrfToken ? root.getCsrfToken() : '';
    }

    function esc(value) {
        return String(value == null ? '' : value)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;');
    }

    function reachLabel(value) {
        if (value === true) {
            return { cls: 'is-up', text: 'Up' };
        }
        if (value === false) {
            return { cls: 'is-down', text: 'Down' };
        }
        return { cls: 'is-unknown', text: 'Checking…' };
    }

    async function post(url, body) {
        var res = await fetch(url, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-CSRF-Token': csrf()
            },
            body: JSON.stringify(body)
        });
        var payload = {};
        try {
            payload = await res.json();
        } catch (err) {
            payload = {};
        }
        if (!res.ok) {
            var error = new Error(errorText(payload));
            error.payload = payload;
            throw error;
        }
        return payload;
    }

    async function runSalvo(slug) {
        return post(salvoRunPath(slug), { confirm: true });
    }

    root.WakeHubCard.runSalvo = runSalvo;

    function paintSalvos(host, payload) {
        var row = host.querySelector('[data-wake-salvos]');
        if (!row) {
            return;
        }
        var salvos = payload && payload.salvos || [];
        if (!salvos.length) {
            row.hidden = true;
            row.innerHTML = '';
            return;
        }
        var buttons = salvos.map(function (salvo) {
            var ask = salvoNeedsConfirm(salvo) ? ' data-ask="1"' : '';
            var label = salvo.name || salvo.slug;
            return '<button type="button" class="btn text-xs wake-hub-btn wake-salvo-btn" data-salvo="' + esc(salvo.slug) + '" data-name="' + esc(label) + '"' + ask + '>'
                + icon('play') + '<span>' + esc(label) + '</span></button>';
        }).join('');
        var edit = salvoEditUrl(payload.hub_url);
        if (edit) {
            buttons += '<a class="nav-link mono text-xs wake-salvo-edit" href="' + esc(edit) + '" target="_blank" rel="noopener">Edit salvos</a>';
        }
        row.innerHTML = buttons;
        row.hidden = false;
    }

    async function loadSalvos(host) {
        var row = host.querySelector('[data-wake-salvos]');
        if (!row) {
            return;
        }
        try {
            var res = await fetch('/api/v1/wakehub/salvos', { headers: { 'Accept': 'application/json' } });
            var payload = {};
            try {
                payload = await res.json();
            } catch (err) {
                payload = {};
            }
            if (!res.ok) {
                row.hidden = true;
                row.innerHTML = '';
                return;
            }
            paintSalvos(host, payload);
        } catch (err) {
            row.hidden = true;
            row.innerHTML = '';
        }
    }

    function paint(host, devices, note) {
        var status = host.querySelector('[data-wake-status]');
        var list = host.querySelector('[data-wake-list]');
        if (status && note != null) {
            status.textContent = note;
        }
        if (!list) {
            return;
        }
        if (!devices.length) {
            list.innerHTML = '';
            return;
        }
        // The alert sits outside the list, so a poll does not close a drawer or restore a dismissed error.
        var kept = {};
        var open = openDrawers.get(host);
        if (open) {
            open.forEach(function (id) {
                var drawer = host.querySelector('[data-wake-drawer="' + cssAttr(id) + '"]');
                if (drawer && drawer.childNodes && drawer.childNodes.length) {
                    kept[id] = drawer;
                    if (drawer.parentNode) {
                        drawer.parentNode.removeChild(drawer);
                    }
                }
            });
        }
        list.innerHTML = devices.map(function (device) {
            var reach = reachLabel(device.reachable);
            var disabled = device.enabled === false ? ' disabled' : '';
            var target = encodeURIComponent(device.id);
            var buttons = '';
            if (canWake(device.type)) {
                buttons += '<button type="button" class="btn text-xs wake-hub-btn" data-wake="' + esc(device.id) + '"' + disabled + '>'
                    + icon('play') + '<span>Wake</span></button>';
            }
            var output = device.type === 'plug' ? ' data-output' + (device.pill ? ' hidden' : '') : '';
            actionsFor(device.type).forEach(function (item) {
                buttons += '<button type="button" class="btn text-xs wake-hub-btn"' + output + ' data-power="' + item.action + '" data-device="' + esc(device.id) + '" data-name="' + esc(device.name) + '"' + disabled + '>'
                    + icon(item.action) + '<span>' + item.label + '</span></button>';
            });
            if (device.type === 'plug') {
                buttons += '<button type="button" class="btn text-xs wake-hub-btn" data-light="' + esc(device.id) + '" hidden>'
                    + icon('light') + '<span>Light</span></button>';
                buttons += '<button type="button" class="btn text-xs wake-hub-btn"' + output + ' data-power-log="' + esc(device.id) + '" data-name="' + esc(device.name) + '">'
                    + icon('log') + '<span>Power log</span></button>';
            }
            if (typeof host.hasAttribute === 'function' && host.hasAttribute('data-wake-remote') && isTv(device.type)) {
                buttons += '<button type="button" class="btn text-xs wake-hub-btn" data-remote="' + esc(device.id) + '" data-name="' + esc(device.name) + '" aria-expanded="' + (open && open.has(device.id) ? 'true' : 'false') + '"' + disabled + '>'
                    + icon('remote') + '<span>Remote</span></button>';
            }
            var firmware = device.type === 'plug' ? firmwareText(device) : '';
            var initialWatts = device.type === 'plug' && typeof device.power_w === 'number' ? wattsText(device.power_w) : '';
            var initialAge = initialWatts ? wattsAge(device.power_w_at, false) : '';
            return '<li class="wake-hub-row" data-id="' + esc(device.id) + '" data-target="' + esc(target) + '">'
                + '<span class="wake-dot ' + reach.cls + '" data-wake-dot title="' + reach.text + '"></span>'
                + '<span class="wake-hub-name"><span class="wake-hub-title">' + esc(device.name) + '</span>'
                + '<span class="wake-hub-host mono text-xs">' + esc(kindLabel(device.type)) + (device.host ? ' · ' + esc(device.host) : '') + '</span>'
                + (firmware ? '<span class="wake-hub-firmware mono text-xs" data-wake-firmware>' + esc(firmware) + '</span>' : '<span class="wake-hub-firmware mono text-xs" data-wake-firmware hidden></span>')
                + '</span>'
                + '<span class="wake-hub-meter">'
                + '<span class="wake-hub-watts mono text-xs" data-wake-watts' + (initialWatts ? '' : ' hidden') + '>' + esc(initialWatts) + '</span>'
                + '<span class="wake-hub-age mono text-xs" data-wake-age' + (device.power_w_at ? ' data-stamp="' + esc(device.power_w_at) + '"' : '') + (initialAge ? '' : ' hidden') + '>' + esc(initialAge) + '</span>'
                + '</span>'
                + '<span class="wake-hub-reach text-xs"><span data-wake-reach>' + (device.enabled === false ? 'Disabled' : reach.text) + '</span><span class="wake-hub-detail" data-wake-detail hidden></span></span>'
                + '<span class="wake-hub-actions">' + buttons + '</span>'
                + (typeof host.hasAttribute === 'function' && host.hasAttribute('data-wake-remote') && isTv(device.type)
                    ? '<div class="wake-remote" data-wake-drawer="' + esc(device.id) + '" hidden></div>'
                    : '')
                + '</li>';
        }).join('');
        restoreDrawers(host, kept);
    }

    async function load(host, note) {
        var status = host.querySelector('[data-wake-status]');
        try {
            var res = await fetch('/api/v1/wakehub/devices', { headers: { 'Accept': 'application/json' } });
            var payload = {};
            try {
                payload = await res.json();
            } catch (err) {
                payload = {};
            }
            if (!res.ok) {
                paint(host, [], errorText(payload));
                return;
            }
            var devices = payload.devices || [];
            listed.set(host, devices);
            var count = devices.length ? devices.length + (devices.length === 1 ? ' device' : ' devices') : 'No devices yet.';
            paint(host, devices, note || count);
            refreshPlugs(host);
            refreshStates(host, true);
            armPoll(host);
        } catch (err) {
            if (status) {
                status.textContent = 'Wake Hub is unreachable.';
            }
        }
    }

    var listed = new WeakMap();
    var polling = new WeakMap();
    var logModal = null;
    var logView = null;
    var logToken = 0;
    var LOG_RANGES = [
        { id: 'day', label: '24 hours' },
        { id: 'week', label: '7 days' },
        { id: 'quarter', label: '90 days' },
        { id: 'older', label: 'Older than 90 days' }
    ];

    function cssAttr(value) {
        if (typeof CSS !== 'undefined' && CSS.escape) {
            return CSS.escape(String(value));
        }
        return String(value).replace(/\\/g, '\\\\').replace(/"/g, '\\"');
    }

    function applyFace(row, face) {
        var watts = row.querySelector('[data-wake-watts]');
        var age = row.querySelector('[data-wake-age]');
        if (face.failed) {
            if (watts && watts.textContent.trim()) {
                watts.hidden = false;
            }
            if (age && (watts && watts.textContent.trim() || age.dataset.stamp)) {
                age.hidden = false;
                age.textContent = wattsAge(age.dataset.stamp || '', true);
            }
        } else if (watts) {
            if (face.watts) {
                watts.hidden = false;
                watts.textContent = face.watts;
                if (age) {
                    age.hidden = !face.age;
                    age.textContent = face.age;
                    if (face.stamp) {
                        age.dataset.stamp = face.stamp;
                    }
                }
            } else {
                watts.hidden = true;
                watts.textContent = '';
                if (age) {
                    age.hidden = true;
                    age.textContent = '';
                    delete age.dataset.stamp;
                }
            }
        }
        if (typeof face.output === 'boolean') {
            row.querySelectorAll('[data-output]').forEach(function (button) { button.hidden = !face.output; });
        }
        var firmware = row.querySelector('[data-wake-firmware]');
        if (firmware && face.firmware) {
            firmware.hidden = false;
            firmware.textContent = face.firmware;
        }
        if (!face.reach) {
            return;
        }
        var reach = row.querySelector('[data-wake-reach]');
        if (reach) {
            reach.textContent = face.reach;
        }
        var dot = row.querySelector('[data-wake-dot]');
        if (!dot) {
            return;
        }
        var level = face.level || (face.reach === 'On' ? 'up' : 'down');
        dot.classList.remove('is-up', 'is-down', 'is-unknown', 'is-warn');
        dot.classList.add('is-' + level);
        dot.title = face.reach;
        var detail = row.querySelector('[data-wake-detail]');
        if (detail) {
            detail.textContent = face.detail || '';
            detail.hidden = !face.detail;
        }
    }

    function rowOf(host, id) {
        var row = host.querySelector('[data-id="' + cssAttr(id) + '"]');
        return row && row.isConnected ? row : null;
    }

    function paintState(host, id, state) {
        var row = rowOf(host, id);
        if (row && state && state.label) {
            applyFace(row, { reach: state.label, level: state.level, detail: state.detail || '', firmware: '', watts: '', age: '' });
        }
    }

    async function readDevice(host, device) {
        try {
            var payload = await getJson('/api/v1/wakehub/devices/' + encodeURIComponent(device.id) + '/status');
            paintState(host, device.id, payload.state);
            (payload.outlets || []).forEach(function (outlet) {
                paintState(host, outlet.device_id, outlet.state);
            });
        } catch (err) {
            var missed = { level: 'unknown', label: 'No answer', detail: err && err.message ? err.message : '' };
            paintState(host, device.id, missed);
            if (device.type === 'pdu') {
                (listed.get(host) || []).forEach(function (row) {
                    if (row.type === 'outlet' && String(row.id).indexOf(device.id + ':') === 0) {
                        paintState(host, row.id, { level: 'unknown', label: 'No answer', detail: '' });
                    }
                });
            }
        }
    }

    // Four at a time: a machine that is off takes seconds to time out, and it must not hold up the rest.
    var LANES = 4;
    var reading = new WeakSet();

    async function refreshStates(host, first) {
        if (reading.has(host)) {
            return;
        }
        reading.add(host);
        var queue = readsFor(listed.get(host), first).filter(function (device) { return device.type !== 'plug'; });
        async function lane() {
            while (queue.length) {
                await readDevice(host, queue.shift());
            }
        }
        var lanes = [];
        for (var i = 0; i < LANES; i += 1) {
            lanes.push(lane());
        }
        await Promise.all(lanes);
        reading.delete(host);
    }

    async function readPlug(host, device) {
        try {
            var payload = await getJson('/api/v1/wakehub/devices/' + encodeURIComponent(device.id) + '/status');
            var row = host.querySelector('[data-id="' + cssAttr(device.id) + '"]');
            if (!row || !row.isConnected) {
                return;
            }
            var face = plugFace(payload);
            var result = payload.result || {};
            if (typeof result.power_w_at === 'string') {
                face.stamp = result.power_w_at;
            }
            applyFace(row, face);
            device.channels = lightChannels(result);
            var light = row.querySelector('[data-light]');
            if (light) {
                light.hidden = !device.channels.length;
            }
            if (result.firmware_status) {
                device.firmware = result.firmware || device.firmware || '';
                device.firmware_id = result.firmware_id || device.firmware_id || '';
                device.firmware_status = result.firmware_status;
            }
            device.powerFailed = false;
            if (typeof result.power_w === 'number') {
                device.power_w = result.power_w;
                device.power_w_at = typeof result.power_w_at === 'string' ? result.power_w_at : '';
            } else {
                device.power_w = null;
                device.power_w_at = '';
            }
            paintLogLive();
        } catch (err) {
            // A missed status read leaves the last watts on the row and the dialog open.
            device.powerFailed = true;
            var missed = host.querySelector('[data-id="' + cssAttr(device.id) + '"]');
            if (missed && missed.isConnected) {
                applyFace(missed, { failed: true, watts: '', age: '', reach: 'No answer', level: 'unknown', detail: err && err.message ? err.message : '', firmware: '' });
            }
            paintLogLive();
        }
    }

    function refreshPlugs(host) {
        var devices = listed.get(host) || [];
        devices.forEach(function (device) {
            if (device.type === 'plug') {
                readPlug(host, device);
            }
        });
    }

    function armPoll(host) {
        if (polling.has(host)) {
            return;
        }
        var ticks = 0;
        polling.set(host, setInterval(function () {
            if (document.hidden) {
                return;
            }
            refreshPlugs(host);
            ticks += 1;
            if (ticks % 6 === 0) {
                refreshStates(host, false);
            }
        }, 10000));
    }

    async function getJson(url) {
        var res = await fetch(url, { headers: { 'Accept': 'application/json' } });
        var payload = {};
        try {
            payload = await res.json();
        } catch (err) {
            payload = {};
        }
        if (!res.ok) {
            throw new Error(errorText(payload));
        }
        return payload;
    }

    var lightModal = null;
    var lightView = null;

    function ensureLight() {
        if (lightModal) {
            return;
        }
        lightModal = document.createElement('div');
        lightModal.className = 'app-modal hidden';
        lightModal.setAttribute('role', 'dialog');
        lightModal.setAttribute('aria-modal', 'true');
        lightModal.setAttribute('aria-labelledby', 'wake-light-title');
        lightModal.innerHTML = '<div class="app-modal-backdrop" data-close aria-hidden="true"></div>'
            + '<div class="app-modal-panel surface">'
            + '<div class="flex items-center justify-between gap-2 mb-3">'
            + '<h3 id="wake-light-title" class="section-title text-sm"></h3>'
            + '<button type="button" class="app-modal-close" data-close aria-label="Close">×</button>'
            + '</div>'
            + '<p class="text-xs" data-light-status role="status"></p>'
            + '<div data-light-channels></div></div>';
        lightModal.addEventListener('click', onLightClick);
        lightModal.addEventListener('change', onLightChange);
        document.body.appendChild(lightModal);
    }

    function paintLight() {
        var box = lightModal.querySelector('[data-light-channels]');
        box.innerHTML = (lightView.device.channels || []).map(function (channel, index) {
            return '<fieldset class="wake-light" data-channel="' + index + '"><legend>' + esc(lightLabel(channel)) + '</legend>'
                + '<button type="button" class="btn text-xs" data-light-power>' + (channel.on ? 'Turn off' : 'Turn on') + '</button>'
                + lightControls(channel).map(function (one) {
                    var range = one.type === 'range' ? ' min="' + esc(one.min) + '" max="' + esc(one.max) + '"' : '';
                    return '<label>' + esc(one.label) + '<input type="' + one.type + '" data-light-key="' + one.key + '"' + range
                        + ' value="' + esc(one.value == null ? one.max : one.value) + '"></label>';
                }).join('') + '</fieldset>';
        }).join('');
    }

    async function sendLight(body) {
        var view = lightView;
        var status = lightModal.querySelector('[data-light-status]');
        status.textContent = 'Sending…';
        try {
            await post('/api/v1/wakehub/devices/' + encodeURIComponent(view.device.id) + '/power', body);
            await readPlug(view.host, view.device);
            status.textContent = '';
        } catch (err) {
            status.textContent = err && err.message ? err.message : 'Wake Hub did not answer.';
        }
        if (view === lightView) {
            paintLight();
        }
    }

    function openLight(host, id) {
        var device = (listed.get(host) || []).find(function (item) { return item.id === id; });
        if (!device) {
            return;
        }
        ensureLight();
        lightView = { host: host, device: device };
        lightModal.querySelector('#wake-light-title').textContent = device.name;
        lightModal.querySelector('[data-light-status]').textContent = '';
        paintLight();
        lightModal.classList.remove('hidden');
        document.body.classList.add('app-modal-open');
    }

    function lightOf(node) {
        return lightView.device.channels[Number(node.closest('[data-channel]').dataset.channel)];
    }

    function onLightClick(event) {
        if (event.target.closest('[data-close]')) {
            lightModal.classList.add('hidden');
            if (!document.querySelector('.app-modal:not(.hidden)')) {
                document.body.classList.remove('app-modal-open');
            }
            return;
        }
        var button = event.target.closest('[data-light-power]');
        if (button) {
            var channel = lightOf(button);
            button.disabled = true;
            // Turning a light off drops no machine's power, so the button is the confirmation.
            sendLight({ action: channel.on ? 'off' : 'on', confirm: channel.on === true, component: channel.component, channel: channel.id });
        }
    }

    function onLightChange(event) {
        var key = event.target.dataset.lightKey;
        if (key) {
            sendLight(lightBody(lightOf(event.target), key, event.target.value));
        }
    }

    async function readLog(id, query) {
        return getJson(logUrl(id, query));
    }

    root.WakeHubCard.readLog = readLog;

    function ensureLog() {
        if (logModal) {
            return logModal;
        }
        var titleId = 'wake-log-title';
        logModal = document.createElement('div');
        logModal.className = 'app-modal hidden';
        logModal.setAttribute('role', 'dialog');
        logModal.setAttribute('aria-modal', 'true');
        logModal.setAttribute('aria-labelledby', titleId);
        logModal.innerHTML = '<div class="app-modal-backdrop" data-close aria-hidden="true"></div>'
            + '<div class="app-modal-panel surface ld-modal-wide">'
            + '<div class="flex items-center justify-between gap-2 mb-3">'
            + '<h3 id="' + titleId + '" class="section-title text-sm" data-log-title>Power log</h3>'
            + '<button type="button" class="app-modal-close" data-close aria-label="Close">×</button>'
            + '</div>'
            + '<p class="mono text-xs" data-log-live hidden></p>'
            + '<p class="mono text-xs wake-hub-age" data-log-age></p>'
            + '<p class="mono text-xs wake-hub-firmware" data-log-firmware></p>'
            + '<div class="wake-log-ranges" data-log-ranges></div>'
            + '<div class="wake-log-custom" data-log-custom hidden>'
            + '<label class="mono text-xs">From <input class="input" type="datetime-local" data-log-since></label>'
            + '<label class="mono text-xs">Until <input class="input" type="datetime-local" data-log-until></label>'
            + '<button type="button" class="btn text-xs" data-log-apply>Show range</button>'
            + '</div>'
            + '<p class="mono text-xs" data-log-status></p>'
            + '<p class="mono text-xs" data-log-caption></p>'
            + '<p class="mono text-xs" data-log-count></p>'
            + '<div class="wake-log-chart" data-log-chart></div>'
            + '<div class="wake-log-table-wrap"><table class="wake-log-table"><thead><tr><th>Time (UTC)</th><th>Mean</th><th>High</th><th>Window</th></tr></thead><tbody data-log-rows></tbody></table></div>'
            + '<button type="button" class="btn text-xs" data-log-more hidden>More</button>'
            + '</div>';
        var ranges = logModal.querySelector('[data-log-ranges]');
        LOG_RANGES.forEach(function (item) {
            var button = document.createElement('button');
            button.type = 'button';
            button.className = 'btn text-xs';
            button.dataset.logRange = item.id;
            button.textContent = item.label;
            ranges.appendChild(button);
        });
        var custom = document.createElement('button');
        custom.type = 'button';
        custom.className = 'btn text-xs';
        custom.dataset.logRange = 'custom';
        custom.textContent = 'Custom';
        ranges.appendChild(custom);
        logModal.addEventListener('click', onLogClick);
        document.body.appendChild(logModal);
        return logModal;
    }

    function closeLog() {
        if (!logModal) {
            return;
        }
        logModal.classList.add('hidden');
        if (!document.querySelector('.app-modal:not(.hidden)')) {
            document.body.classList.remove('app-modal-open');
        }
    }

    function markRange(range) {
        logModal.querySelectorAll('[data-log-range]').forEach(function (button) {
            button.classList.toggle('is-on', button.dataset.logRange === range);
        });
    }

    function paintBars(chart, rows) {
        chart.textContent = '';
        var buckets = chartBuckets(rows, 96);
        if (!buckets.length) {
            var empty = document.createElement('p');
            empty.className = 'wake-log-empty text-xs';
            empty.textContent = 'No power log yet.';
            chart.appendChild(empty);
            return;
        }
        var max = 0;
        buckets.forEach(function (bucket) {
            if (bucket.mean_w > max) {
                max = bucket.mean_w;
            }
        });
        buckets.forEach(function (bucket) {
            var bar = document.createElement('div');
            bar.className = 'wake-log-bar';
            var pct = max > 0 ? Math.max(4, (bucket.mean_w / max) * 100) : 4;
            bar.style.height = pct + '%';
            var high = bucket.high_w == null ? '' : ' · high ' + wattsText(bucket.high_w);
            bar.title = wattsText(bucket.mean_w) + high + (bucket.at ? ' · ' + bucket.at : '');
            chart.appendChild(bar);
        });
    }

    function historyRows(log) {
        var minutes = log.minutes || 5;
        var hours = log.hours || 3;
        var rows = (log.points || []).map(function (point) {
            return { at: point.at, mean_w: point.mean_w, high_w: point.high_w, window: minutes + ' min' };
        });
        (log.rollups || []).forEach(function (point) {
            rows.push({
                at: point.at,
                mean_w: point.mean_w,
                high_w: point.high_w,
                window: (point.hours || hours) + ' h'
            });
        });
        rows.sort(function (a, b) {
            return String(a.at).localeCompare(String(b.at));
        });
        return rows;
    }

    function paintLog(log, query, append) {
        var rows = historyRows(log);
        logView.rows = append ? (logView.rows || []).concat(rows) : rows;
        logView.rows.sort(function (a, b) {
            return String(a.at).localeCompare(String(b.at));
        });
        paintLogLive();
        logModal.querySelector('[data-log-firmware]').textContent = firmwareText(logView.device);
        logModal.querySelector('[data-log-caption]').textContent = (log.timezone || 'UTC') + ' · ' + (log.minutes || 5) + ' min, then ' + (log.hours || 3) + ' h windows';
        logModal.querySelector('[data-log-custom]').hidden = query.range !== 'custom';
        var shownPoints = (query.offset || 0) + (log.points || []).length;
        var shownRollups = (query.offset || 0) + (log.rollups || []).length;
        if (typeof log.points_total === 'number') {
            shownPoints = Math.min(shownPoints, log.points_total);
        }
        if (typeof log.rollups_total === 'number') {
            shownRollups = Math.min(shownRollups, log.rollups_total);
        }
        var count = logModal.querySelector('[data-log-count]');
        if (typeof log.points_total === 'number' || typeof log.rollups_total === 'number') {
            count.textContent = shownPoints + ' of ' + (log.points_total == null ? '?' : log.points_total)
                + ' five-minute points · ' + shownRollups + ' of ' + (log.rollups_total == null ? '?' : log.rollups_total)
                + ' longer windows';
        } else {
            count.textContent = logView.rows.length ? logView.rows.length + ' rows in this page' : '';
        }
        paintBars(logModal.querySelector('[data-log-chart]'), logView.rows);
        var body = logModal.querySelector('[data-log-rows]');
        body.textContent = '';
        if (!logView.rows.length) {
            var empty = document.createElement('tr');
            var cell = document.createElement('td');
            cell.colSpan = 4;
            cell.textContent = 'No samples in this range.';
            empty.appendChild(cell);
            body.appendChild(empty);
        } else {
            logView.rows.forEach(function (row) {
                var tr = document.createElement('tr');
                [row.at, row.mean_w, row.high_w, row.window].forEach(function (value) {
                    var td = document.createElement('td');
                    td.textContent = value == null ? '' : String(value);
                    tr.appendChild(td);
                });
                body.appendChild(tr);
            });
        }
        var more = logModal.querySelector('[data-log-more]');
        more.hidden = !logPageContinues(log, query.limit, query.offset || 0);
        logView.page = log;
    }

    function paintLogLive() {
        if (!logModal || !logView) {
            return;
        }
        var live = logModal.querySelector('[data-log-live]');
        var age = logModal.querySelector('[data-log-age]');
        var device = logView.device;
        var reading = device && typeof device.power_w === 'number';
        if (live) {
            live.hidden = !reading;
            live.textContent = reading ? wattsText(device.power_w) : '';
        }
        if (age) {
            age.textContent = logHeaderAge(device);
        }
    }

    function customBounds() {
        var sinceInput = logModal.querySelector('[data-log-since]');
        var untilInput = logModal.querySelector('[data-log-until]');
        function bound(input) {
            if (!input || !input.value) {
                return '';
            }
            var when = new Date(input.value);
            return Number.isNaN(when.getTime()) ? '' : stamp(when);
        }
        return powerLogQuery('custom', new Date(), { since: bound(sinceInput), until: bound(untilInput) });
    }

    async function showRange(range, append) {
        if (!logView) {
            return;
        }
        var token = ++logToken;
        var query;
        if (append && logView.query) {
            query = nextLogQuery(logView.query);
        } else if (range === 'custom') {
            query = customBounds();
            if (!query.since && !query.until) {
                markRange('custom');
                logModal.querySelector('[data-log-custom]').hidden = false;
                logModal.querySelector('[data-log-status]').textContent = 'Enter a start or an end.';
                return;
            }
        } else {
            query = powerLogQuery(range, new Date());
        }
        logView.range = query.range;
        logView.query = query;
        markRange(query.range);
        var status = logModal.querySelector('[data-log-status]');
        status.textContent = 'Loading…';
        try {
            var log = await readLog(logView.id, query);
            if (token !== logToken) {
                return;
            }
            paintLog(log, query, append);
            status.textContent = '';
        } catch (err) {
            if (token !== logToken) {
                return;
            }
            status.textContent = err && err.message ? err.message : 'Wake Hub did not answer.';
        }
    }

    function openLog(host, id, name) {
        var modal = ensureLog();
        var devices = listed.get(host) || [];
        var device = null;
        devices.forEach(function (item) {
            if (item.id === id) {
                device = item;
            }
        });
        logView = {
            host: host,
            id: id,
            query: null,
            device: device || { id: id, name: name, type: 'plug' }
        };
        modal.querySelector('[data-log-title]').textContent = name || logView.device.name || 'Plug';
        modal.classList.remove('hidden');
        document.body.classList.add('app-modal-open');
        showRange('day');
    }

    function onLogClick(event) {
        if (event.target.closest('[data-close]')) {
            closeLog();
            return;
        }
        var range = event.target.closest('[data-log-range]');
        if (range && logView) {
            if (range.dataset.logRange === 'custom') {
                markRange('custom');
                logModal.querySelector('[data-log-custom]').hidden = false;
                return;
            }
            showRange(range.dataset.logRange, false);
            return;
        }
        if (event.target.closest('[data-log-apply]')) {
            showRange('custom', false);
            return;
        }
        if (event.target.closest('[data-log-more]')) {
            showRange(logView && logView.range, true);
        }
    }

    async function onSalvo(host, button) {
        if (button.disabled || button.dataset.busy === '1') {
            return;
        }
        var status = host.querySelector('[data-wake-status]');
        if (button.dataset.ask === '1') {
            var ask = root.AppModal && root.AppModal.confirm;
            if (!ask) {
                if (status) {
                    status.textContent = 'Confirmation is not available.';
                }
                return;
            }
            var ok = await ask({
                title: 'Run salvo',
                message: salvoConfirmCopy(button.dataset.name),
                confirmLabel: 'Run',
                danger: true
            });
            if (!ok) {
                if (status) {
                    status.textContent = 'Not sent.';
                }
                return;
            }
        }
        button.dataset.busy = '1';
        try {
            if (status) {
                status.textContent = 'Running ' + (button.dataset.name || 'salvo') + '…';
            }
            var result = await runSalvo(button.dataset.salvo);
            if (status) {
                status.textContent = salvoLine(result);
            }
        } catch (err) {
            if (status) {
                status.textContent = err && err.message ? err.message : 'Wake Hub did not answer.';
            }
        } finally {
            if (button.isConnected !== false) {
                button.dataset.busy = '';
            }
        }
    }

    async function onClick(event) {
        var dismiss = event.target && typeof event.target.closest === 'function'
            ? event.target.closest('[data-wake-error-dismiss]')
            : null;
        if (dismiss) {
            dismissWakeError();
            return;
        }
        if (await onRemote(event)) {
            return;
        }
        var wake = event.target.closest('[data-wake]');
        var power = event.target.closest('[data-power]');
        var history = event.target.closest('[data-power-log]');
        var salvo = event.target.closest('[data-salvo]');
        var host = event.target.closest('[data-wake-hub]');
        var light = event.target.closest('[data-light]');
        if (light && host) {
            openLight(host, light.dataset.light);
            return;
        }
        if (history && host) {
            openLog(host, history.dataset.powerLog, history.dataset.name);
            return;
        }
        if (salvo && host) {
            await onSalvo(host, salvo);
            return;
        }
        if (!host || (!wake && !power)) {
            return;
        }
        var button = wake || power;
        if (button.disabled || button.dataset.busy === '1') {
            return;
        }
        var status = host.querySelector('[data-wake-status]');
        button.dataset.busy = '1';
        try {
            if (wake) {
                if (status) {
                    status.textContent = 'Sending wake…';
                }
                await post('/api/v1/wakehub/devices/' + encodeURIComponent(wake.dataset.wake) + '/wake', {});
                clearWakeError(wake.dataset.wake);
                await load(host, 'Wake sent.');
                return;
            } else {
                var action = power.dataset.power;
                var confirm = false;
                if (destructive(action)) {
                    var ask = root.AppModal && root.AppModal.confirm;
                    if (!ask) {
                        if (status) {
                            status.textContent = 'Confirmation is not available.';
                        }
                        return;
                    }
                    var ok = await ask({
                        title: 'Confirm power',
                        message: confirmCopy(power.dataset.name, action),
                        confirmLabel: action.charAt(0).toUpperCase() + action.slice(1),
                        danger: true
                    });
                    if (!ok) {
                        if (status) {
                            status.textContent = 'Not sent.';
                        }
                        return;
                    }
                    confirm = true;
                }
                var packed = powerBody(Number(power.dataset.device), action, confirm);
                if (status) {
                    status.textContent = 'Sending ' + action + '…';
                }
                await post('/api/v1/wakehub/devices/' + encodeURIComponent(power.dataset.device) + '/power', packed.body);
                clearWakeError(power.dataset.device);
                await load(host, action + ' sent.');
                return;
            }
        } catch (err) {
            showWakeError(err, wake ? wake.dataset.wake : power.dataset.device);
        } finally {
            if (button.isConnected) {
                button.dataset.busy = '';
            }
        }
    }

    var wakeErrorFor = '';

    function wakeErrorLine() {
        return document.querySelector('[data-wake-error]');
    }

    function hideWakeError() {
        var line = wakeErrorLine();
        var text = line && line.querySelector('[data-wake-error-text]');
        if (text) {
            text.textContent = '';
        } else if (line) {
            line.textContent = '';
        }
        if (!line) {
            return;
        }
        line.hidden = true;
        if (line.classList && typeof line.classList.add === 'function') {
            line.classList.add('hidden');
        }
        wakeErrorFor = '';
    }

    function showWakeError(err, deviceId) {
        var text = err && err.message ? err.message : 'Wake Hub did not answer.';
        var line = wakeErrorLine();
        var copy = line && line.querySelector('[data-wake-error-text]');
        wakeErrorFor = deviceId == null ? '' : String(deviceId);
        if (copy) {
            copy.textContent = text;
        } else if (line) {
            line.textContent = text;
        }
        if (line) {
            line.hidden = false;
            if (line.classList && typeof line.classList.remove === 'function') {
                line.classList.remove('hidden');
            }
            return;
        }
        var banner = document.querySelector('[data-wake-status]');
        if (banner) {
            banner.textContent = text;
        }
    }

    function clearWakeError(deviceId) {
        if (deviceId == null || String(deviceId) === '' || String(deviceId) !== wakeErrorFor) {
            return;
        }
        hideWakeError();
    }

    function dismissWakeError() {
        hideWakeError();
    }

    var openDrawers = new WeakMap();
    root.WakeHubCard.paint = paint;
    root.WakeHubCard.listed = listed;
    root.WakeHubCard.openDrawers = openDrawers;
    root.WakeHubCard.showWakeError = showWakeError;
    root.WakeHubCard.clearWakeError = clearWakeError;
    root.WakeHubCard.dismissWakeError = dismissWakeError;

    function restoreDrawers(host, kept) {
        var open = openDrawers.get(host);
        if (!open) {
            return;
        }
        kept = kept || {};
        open.forEach(function (id) {
            var drawer = host.querySelector('[data-wake-drawer="' + cssAttr(id) + '"]');
            if (!drawer) {
                return;
            }
            if (kept[id]) {
                if (drawer.parentNode) {
                    drawer.parentNode.replaceChild(kept[id], drawer);
                }
                kept[id].hidden = false;
                return;
            }
            drawer.hidden = false;
            fillDrawer(host, id, drawer);
        });
    }

    /** What a person reads for a kind of device. */
    function kindLabel(type) {
        return {
            roku: 'Roku', samsung: 'Samsung TV', android_tv: 'Android TV', amt: 'Intel AMT', pdu: 'PDU', outlet: 'Outlet',
            plug: 'Smart plug', jetkvm: 'JetKVM', ups: 'UPS', device: 'Computer'
        }[type] || type || 'Device';
    }

    /** The keys of each remote, by where they sit on it. */
    var REMOTES = {
        roku: {
            back: 'Back', home: 'Home', power: 'Power', up: 'Up', left: 'Left', ok: 'Select', right: 'Right', down: 'Down',
            quieter: 'VolumeDown', mute: 'VolumeMute', louder: 'VolumeUp', earlier: 'ChannelDown', later: 'ChannelUp',
            rewind: 'Rev', play: 'Play', forward: 'Fwd'
        },
        android_tv: {
            back: 'Back', home: 'Home', power: 'Sleep', up: 'Up', left: 'Left', ok: 'Select', right: 'Right', down: 'Down',
            quieter: 'VolumeDown', mute: 'VolumeMute', louder: 'VolumeUp', earlier: 'ChannelDown', later: 'ChannelUp',
            rewind: 'Rewind', play: 'PlayPause', forward: 'FastForward'
        },
        samsung: {
            back: 'KEY_RETURN', home: 'KEY_HOME', power: 'KEY_POWER', up: 'KEY_UP', left: 'KEY_LEFT', ok: 'KEY_ENTER', right: 'KEY_RIGHT', down: 'KEY_DOWN',
            quieter: 'KEY_VOLDOWN', mute: 'KEY_MUTE', louder: 'KEY_VOLUP', earlier: 'KEY_CHDOWN', later: 'KEY_CHUP',
            rewind: 'KEY_REWIND', play: 'KEY_PLAY', pause: 'KEY_PAUSE', forward: 'KEY_FF'
        }
    };
    var KEY_LABELS = {
        back: 'Back', home: 'Home', power: 'Power', up: 'Up', left: 'Left', ok: 'OK', right: 'Right', down: 'Down',
        quieter: 'Volume down', mute: 'Mute', louder: 'Volume up', earlier: 'Channel down', later: 'Channel up',
        rewind: 'Rewind', play: 'Play or pause', pause: 'Pause', forward: 'Fast forward'
    };
    root.WakeHubCard.remotes = REMOTES;
    root.WakeHubCard.kindLabel = kindLabel;

    function make(tag, className, text) {
        var node = document.createElement(tag);
        if (className) {
            node.className = className;
        }
        if (text) {
            node.textContent = text;
        }
        return node;
    }

    function keyButton(device, spot) {
        var name = spot === 'play' && REMOTES[device.type].pause ? 'Play' : KEY_LABELS[spot];
        var button = make('button', 'btn wake-key wake-key-' + spot);
        button.type = 'button';
        button.dataset.remoteKey = REMOTES[device.type][spot];
        button.dataset.device = device.id;
        button.dataset.kind = device.type;
        button.setAttribute('aria-label', name);
        button.title = name;
        var picture = spot === 'ok' ? '' : icon('key-' + spot);
        if (picture) {
            button.innerHTML = picture;
        } else {
            button.textContent = name;
        }
        return button;
    }

    function keyRow(device, spots, label) {
        var row = make('div', 'wake-remote-keys');
        row.setAttribute('role', 'group');
        row.setAttribute('aria-label', label);
        spots.forEach(function (spot) {
            if (spot === 'channel') {
                row.appendChild(make('span', '', 'Channel'));
            } else if (REMOTES[device.type][spot]) {
                row.appendChild(keyButton(device, spot));
            }
        });
        return row;
    }

    /** One labelled field, or two, and its button. what is the data-remote- name that onRemoteSubmit reads. */
    function remoteForm(what, id, fields, label) {
        var form = make('form', 'wake-remote-form');
        form.dataset[what] = id;
        fields.forEach(function (field) {
            var wrap = make('label', '');
            wrap.appendChild(make('span', '', field.label));
            var input = make('input', 'input');
            input.type = 'text';
            input.name = field.name;
            input.required = true;
            input.autocomplete = 'off';
            if (field.max) {
                input.maxLength = field.max;
            }
            if (field.hint) {
                input.placeholder = field.hint;
            }
            wrap.appendChild(input);
            form.appendChild(wrap);
        });
        var send = make('button', 'btn', label);
        send.type = 'submit';
        form.appendChild(send);
        return form;
    }

    function fillDrawer(host, id, drawer) {
        var devices = listed.get(host) || [];
        var device = devices.filter(function (row) { return String(row.id) === String(id); })[0];
        if (!device || !REMOTES[device.type]) {
            return;
        }
        var roku = device.type === 'roku';
        var android = device.type === 'android_tv';
        drawer.replaceChildren();

        var pad = make('div', 'wake-remote-pad');
        pad.appendChild(keyRow(device, ['back', 'home', 'power'], 'Back, home, and power'));
        var arrows = keyRow(device, ['up', 'left', 'ok', 'right', 'down'], 'Arrows');
        arrows.className = 'wake-remote-dpad';
        pad.appendChild(arrows);
        pad.appendChild(keyRow(device, ['quieter', 'mute', 'louder'], 'Volume'));
        pad.appendChild(keyRow(device, ['rewind', 'play', 'pause', 'forward'], 'Playback'));
        pad.appendChild(keyRow(device, ['earlier', 'channel', 'later'], 'Channel'));
        drawer.appendChild(pad);

        var side = make('div', 'wake-remote-side');
        if (roku) {
            var now = make('p', 'wake-remote-now');
            now.dataset.remoteNow = id;
            side.appendChild(now);
            loadNow(device, now);
        }
        if (roku || android) {
            var apps = make('div', 'wake-remote-apps');
            apps.dataset.remoteApps = id;
            apps.setAttribute('role', 'group');
            apps.setAttribute('aria-label', 'Apps');
            side.appendChild(apps);
            loadApps(device, apps);
        }
        var forms = make('div', 'wake-remote-forms');
        if (roku || android) {
            forms.appendChild(remoteForm('remoteText', id, [{ name: 'text', label: 'Type on the TV', max: 200 }], 'Type'));
        }
        if (roku) {
            forms.appendChild(remoteForm('remoteSearch', id, [{ name: 'keyword', label: 'Search the Roku', max: 80, hint: 'A movie, show, or person' }], 'Search'));
        }
        forms.appendChild(remoteForm('remoteTune', id, [{ name: 'channel', label: 'Go to channel', hint: '5.1' }], 'Tune'));
        side.appendChild(forms);
        var said = make('p', 'wake-remote-said');
        said.dataset.remoteSaid = id;
        said.setAttribute('role', 'status');
        side.appendChild(said);
        side.appendChild(moreBox(device));
        drawer.appendChild(side);
    }

    /** What is set up once or rarely used stays folded. */
    function moreBox(device) {
        var id = device.id;
        var more = make('details', 'wake-remote-more');
        more.appendChild(make('summary', '', device.type === 'roku' ? 'More' : 'Pairing and more'));
        var forms = make('div', 'wake-remote-forms');
        if (device.type !== 'samsung') {
            var launch = remoteForm('remoteLaunch', id, [{ name: 'app', label: 'Open an app by id or name' }], 'Open');
            launch.dataset.kind = device.type;
            forms.appendChild(launch);
        }
        if (device.type === 'roku') {
            forms.appendChild(remoteForm('remoteInstall', id, [{ name: 'app_id', label: 'Install a channel by its id' }], 'Install'));
            forms.appendChild(remoteForm('remoteInput', id, [{ name: 'param', label: 'Input name' }, { name: 'value', label: 'Value' }], 'Send'));
        } else {
            var pair = make('button', 'btn', device.type === 'samsung' ? 'Pair with the TV' : 'Pair over ADB');
            pair.type = 'button';
            pair.dataset.remotePair = id;
            var first = make('div', 'wake-remote-keys');
            first.appendChild(pair);
            if (device.type === 'android_tv') {
                var start = make('button', 'btn', 'Show a pairing code');
                start.type = 'button';
                start.dataset.remoteStart = id;
                first.appendChild(start);
            }
            forms.appendChild(first);
            if (device.type === 'android_tv') {
                forms.appendChild(remoteForm('remoteCode', id, [{ name: 'code', label: 'Code on the TV', max: 6 }], 'Finish pairing'));
            }
        }
        more.appendChild(forms);
        if (device.type !== 'samsung') {
            var info = make('p', 'wake-remote-info');
            info.dataset.remoteInfo = id;
            more.appendChild(info);
            loadInfo(device, info);
        }
        return more;
    }

    var icons = new Map();

    /** A Roku can have a hundred apps, and each picture is its own call to the TV. Only one that is in view is read, once. */
    function watchIcons(device, box) {
        if (device.type !== 'roku' || typeof IntersectionObserver === 'undefined') {
            return;
        }
        var watch = new IntersectionObserver(function (seen) {
            seen.forEach(function (one) {
                if (!one.isIntersecting) {
                    return;
                }
                watch.unobserve(one.target);
                var appId = one.target.dataset.app;
                var key = device.id + ' ' + appId;
                if (!icons.has(key)) {
                    icons.set(key, getJson('/api/v1/wakehub/devices/' + encodeURIComponent(device.id) + '/icon?app_id=' + encodeURIComponent(appId)).then(iconSrc).catch(function () {
                        icons.delete(key);
                        return '';
                    }));
                }
                icons.get(key).then(function (src) {
                    if (src) {
                        var img = make('img', '');
                        img.alt = '';
                        img.src = src;
                        one.target.insertBefore(img, one.target.firstChild);
                    }
                });
            });
        }, { root: box });
        Array.prototype.forEach.call(box.children, function (one) { watch.observe(one); });
    }

    async function loadApps(device, box) {
        try {
            var payload = await getJson('/api/v1/wakehub/devices/' + encodeURIComponent(device.id) + '/apps');
            box.replaceChildren();
            (payload.apps || []).forEach(function (app) {
                var appId = app.id || app.app_id || app.package || '';
                var button = make('button', 'btn wake-remote-app');
                button.type = 'button';
                button.dataset.remoteLaunchApp = device.id;
                button.dataset.kind = device.type;
                button.dataset.app = appId;
                button.appendChild(make('span', '', app.name || appId));
                box.appendChild(button);
            });
            watchIcons(device, box);
        } catch (err) {
            box.textContent = err && err.message ? err.message : 'Update Wake Hub to use this.';
        }
    }

    /** What is on, in one line. A Roku that is not a TV has no channel, which is not a fault. */
    async function loadNow(device, line) {
        var base = '/api/v1/wakehub/devices/' + encodeURIComponent(device.id);
        var missed = '';
        var ask = function (path) {
            return getJson(base + path).catch(function (err) {
                missed = missed || (err && err.message ? err.message : '');
                return null;
            });
        };
        var got = await Promise.all([ask('/active-app'), ask('/media'), ask('/channels')]);
        var active = got[2] && got[2].active && typeof got[2].active === 'object' ? got[2].active : {};
        var state = got[1] && typeof got[1].state === 'string' ? got[1].state : '';
        var bits = [
            got[0] ? nowApp(got[0]) : '',
            { play: 'Playing', pause: 'Paused', buffer: 'Loading' }[state] || '',
            [active.number, active.name].filter(Boolean).map(String).join(' ')
        ].filter(Boolean);
        line.textContent = bits.length ? 'On now: ' + bits.join(' · ') : (got[0] ? '' : missed);
    }

    async function loadInfo(device, line) {
        try {
            var payload = await getJson('/api/v1/wakehub/devices/' + encodeURIComponent(device.id) + '/device-info');
            line.textContent = infoLine(payload);
        } catch (err) {
            line.textContent = err && err.message ? err.message : '';
        }
    }

    async function sendRemoteKey(deviceId, kind, key) {
        var confirm = false;
        if (remoteOffKey(kind, key)) {
            var ask = root.AppModal && root.AppModal.confirm;
            if (!ask) {
                showWakeError(new Error('Confirmation is not available.'), deviceId);
                return;
            }
            var ok = await ask({
                title: 'Press Power?',
                message: 'This can turn the TV off.',
                confirmLabel: 'Press Power',
                danger: true
            });
            if (!ok) {
                return;
            }
            confirm = true;
        }
        await post('/api/v1/wakehub/devices/' + encodeURIComponent(deviceId) + '/key', { key: key, confirm: confirm });
        clearWakeError(deviceId);
    }

    async function onRemote(event) {
        var host = event.target.closest('[data-wake-hub]');
        if (!host || typeof host.hasAttribute !== 'function' || !host.hasAttribute('data-wake-remote')) {
            return false;
        }
        var toggle = event.target.closest('[data-remote]');
        if (toggle) {
            var id = toggle.dataset.remote;
            var drawer = host.querySelector('[data-wake-drawer="' + cssAttr(id) + '"]');
            if (!drawer) {
                return true;
            }
            var open = openDrawers.get(host) || new Set();
            if (drawer.hidden) {
                drawer.hidden = false;
                toggle.setAttribute('aria-expanded', 'true');
                open.add(id);
                fillDrawer(host, id, drawer);
            } else {
                drawer.hidden = true;
                toggle.setAttribute('aria-expanded', 'false');
                open.delete(id);
            }
            openDrawers.set(host, open);
            return true;
        }
        var keyBtn = event.target.closest('[data-remote-key]');
        if (keyBtn) {
            try {
                await sendRemoteKey(keyBtn.dataset.device, keyBtn.dataset.kind, keyBtn.dataset.remoteKey);
            } catch (err) {
                showWakeError(err, keyBtn.dataset.device);
            }
            return true;
        }
        var launchApp = event.target.closest('[data-remote-launch-app]');
        if (launchApp) {
            try {
                var body = launchApp.dataset.kind === 'roku' ? { app_id: launchApp.dataset.app } : { app: launchApp.dataset.app };
                await post('/api/v1/wakehub/devices/' + encodeURIComponent(launchApp.dataset.remoteLaunchApp) + '/launch', body);
                clearWakeError(launchApp.dataset.remoteLaunchApp);
            } catch (err) {
                showWakeError(err, launchApp.dataset.remoteLaunchApp);
            }
            return true;
        }
        var pair = event.target.closest('[data-remote-pair]');
        if (pair) {
            try {
                await post('/api/v1/wakehub/devices/' + encodeURIComponent(pair.dataset.remotePair) + '/pair', {});
                clearWakeError(pair.dataset.remotePair);
            } catch (err) {
                showWakeError(err, pair.dataset.remotePair);
            }
            return true;
        }
        var start = event.target.closest('[data-remote-start]');
        if (start) {
            try {
                await post('/api/v1/wakehub/devices/' + encodeURIComponent(start.dataset.remoteStart) + '/remote-pair', {});
                clearWakeError(start.dataset.remoteStart);
            } catch (err) {
                showWakeError(err, start.dataset.remoteStart);
            }
            return true;
        }
        return false;
    }

    /** Each form of the remote: where it goes, what it sends, and what it says when that worked. */
    var FORMS = {
        remoteText: ['text', function (form) { return { text: form.text.value }; }, 'Typed.'],
        remoteLaunch: ['launch', function (form) { return form.dataset.kind === 'roku' ? { app_id: form.app.value } : { app: form.app.value }; }, 'Opened.'],
        remoteSearch: ['search', function (form) { return { keyword: form.keyword.value }; }, 'Searching.'],
        remoteInstall: ['install', function (form) { return { app_id: form.app_id.value }; }, 'Its page is open on the Roku.'],
        remoteInput: ['input', function (form) {
            var params = {};
            params[form.param.value] = form.value.value;
            return { params: params };
        }, 'Sent.'],
        remoteCode: ['remote-pair', function (form) { return { code: form.code.value }; }, 'Paired.'],
        remoteTune: ['tune', function (form) { return { channel: form.channel.value }; }, 'Tuned.']
    };

    async function onRemoteSubmit(event) {
        var form = event.target;
        if (!(form instanceof HTMLFormElement)) {
            return;
        }
        var host = form.closest('[data-wake-hub]');
        if (!host || typeof host.hasAttribute !== 'function' || !host.hasAttribute('data-wake-remote')) {
            return;
        }
        event.preventDefault();
        var what = Object.keys(FORMS).filter(function (one) { return form.dataset[one]; })[0];
        if (!what) {
            return;
        }
        var deviceId = form.dataset[what];
        var drawer = form.closest('[data-wake-drawer]');
        var said = drawer && drawer.querySelector('[data-remote-said]');
        var send = form.querySelector('[type="submit"]');
        if (said) {
            said.textContent = '';
        }
        send.disabled = true;
        try {
            await post('/api/v1/wakehub/devices/' + encodeURIComponent(deviceId) + '/' + FORMS[what][0], FORMS[what][1](form));
            clearWakeError(deviceId);
            form.reset();
            if (said) {
                said.textContent = FORMS[what][2];
            }
        } catch (err) {
            showWakeError(err, deviceId);
        } finally {
            send.disabled = false;
        }
    }

    function boot() {
        var hosts = document.querySelectorAll('[data-wake-hub]');
        if (!hosts.length) {
            return;
        }
        hosts.forEach(function (host) {
            load(host);
            loadSalvos(host);
        });
        document.addEventListener('click', onClick);
        document.addEventListener('submit', onRemoteSubmit);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', boot);
    } else {
        boot();
    }
}(typeof globalThis !== 'undefined' ? globalThis : this));
