/**
 * lifedash-api.js — /api/v1 client + shared formatting helpers.
 *
 * Exposes window.LD = { api, esc, fmt, water, flightTime, status, debounce }.
 * All mutating calls send the CSRF header (csrf.js). Errors are thrown as
 * LD.ApiError with .status and .fields (422 field map) so callers can show them.
 */
'use strict';

(function () {
    class ApiError extends Error {
        constructor(message, status, fields, code) {
            super(message);
            this.name = 'ApiError';
            this.status = status;
            this.fields = fields || {};
            this.code = code || '';
        }
    }

    async function request(method, path, body) {
        const opts = {
            method,
            credentials: 'same-origin',
            headers: { Accept: 'application/json' },
        };
        if (method !== 'GET') {
            opts.headers['Content-Type'] = 'application/json';
            opts.headers['X-CSRF-Token'] = window.getCsrfToken ? window.getCsrfToken() : '';
            opts.body = JSON.stringify(body ?? {});
        }

        let res;
        try {
            res = await fetch('/api/v1' + path, opts);
        } catch (e) {
            throw new ApiError('Network error — check your connection.', 0);
        }

        let data = null;
        try {
            data = await res.json();
        } catch (e) {
            data = null;
        }

        if (res.status === 401) {
            // Session expired: go back through login and return here.
            window.location.href = '/login';
            throw new ApiError('Signed out.', 401);
        }
        if (!res.ok) {
            throw new ApiError((data && data.error) || `Request failed (${res.status}).`, res.status, data && data.fields, data && data.code);
        }
        return data ?? {};
    }

    async function postForm(path, form) {
        const opts = {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                Accept: 'application/json',
                'X-CSRF-Token': window.getCsrfToken ? window.getCsrfToken() : '',
            },
            body: form,
        };
        let res;
        try {
            res = await fetch('/api/v1' + path, opts);
        } catch (e) {
            throw new ApiError('Network error — check your connection.', 0);
        }
        let data = null;
        try {
            data = await res.json();
        } catch (e) {
            data = null;
        }
        if (res.status === 401) {
            window.location.href = '/login';
            throw new ApiError('Signed out.', 401);
        }
        if (!res.ok) {
            throw new ApiError((data && data.error) || `Request failed (${res.status}).`, res.status, data && data.fields);
        }
        return data ?? {};
    }

    const api = {
        get: (path) => request('GET', path),
        post: (path, body) => request('POST', path, body),
        postForm: (path, form) => postForm(path, form),
    };

    function esc(s) {
        return String(s ?? '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    const MOOD_FACES = ['😞', '😕', '😐', '🙂', '😄'];

    // Water is stored in ml and shows in the unit picked on Settings → Health. The page shell carries it.
    const ML_PER = { oz: 29.5735, ml: 1, l: 1000 };
    const water = {
        unit() {
            const shell = document.querySelector('[data-water-unit]');
            const unit = shell ? shell.getAttribute('data-water-unit') : '';
            return ML_PER[unit] ? unit : 'oz';
        },
        is(metric) { return Boolean(metric) && metric.key === 'water_ml'; },
        label(unit) { return unit === 'l' ? 'L' : unit; },
        /** ml as a number in the unit: whole oz or ml, or liters to two places. */
        amount(ml, unit) {
            const places = unit === 'l' ? 100 : 1;
            return Math.round(Number(ml) / ML_PER[unit] * places) / places;
        },
        toMl(amount, unit) { return Math.round(Number(amount) * ML_PER[unit]); },
        /** The standard quick amounts read as round ounces. Amounts a person chose are left alone. */
        quick(list, unit) {
            return unit === 'oz' && list.map(Number).join() === '250,500' ? [water.toMl(8, 'oz'), water.toMl(16, 'oz')] : list;
        },
    };

    /**
     * A flight's time where the airport is, then on this device when its clock reads differently.
     * With no zone the airport is not known, and only this device's time is given.
     * `day` is the flight's own day (YYYY-MM-DD). A time on another day names it.
     */
    function flightTime(iso, zone, day) {
        const at = new Date(iso || '');
        if (Number.isNaN(at.getTime())) return '';
        const read = (timeZone) => {
            const part = (options) => new Intl.DateTimeFormat('en-US', Object.assign({ timeZone }, options)).format(at);
            const wall = {};
            new Intl.DateTimeFormat('en-US', { timeZone, year: 'numeric', month: '2-digit', day: '2-digit' }).formatToParts(at).forEach((one) => { wall[one.type] = one.value; });
            return {
                wall: part({ dateStyle: 'short', timeStyle: 'short' }),
                day: wall.year + '-' + wall.month + '-' + wall.day,
                week: part({ weekday: 'short' }),
                clock: part({ hour: 'numeric', minute: '2-digit', timeZoneName: 'short' }).replace(/\u202f/g, ' '),
            };
        };
        const here = read(undefined);
        const stamped = String(iso || '').match(/([+-]\d{2}:\d{2}|Z)$/);
        let there = zone ? read(zone) : here;
        if (!zone && stamped) {
            // The stored offset is the airport clock when the zone name is not known.
            const local = String(iso).match(/^(\d{4}-\d{2}-\d{2})T(\d{2}):(\d{2})/);
            if (local) {
                const hour = Number(local[2]);
                const clock = ((hour + 11) % 12 + 1) + ':' + local[3] + ' ' + (hour >= 12 ? 'PM' : 'AM') + ' GMT' + (stamped[1] === 'Z' ? '' : stamped[1]);
                there = { wall: local[1] + ' ' + clock, day: local[1], week: '', clock: clock };
            }
        }
        const hm = (clock) => clock.replace(/ (GMT.*|[A-Z]{2,5})$/, '');
        const text = (day && there.day !== day ? there.week + ' ' : '') + there.clock;
        const same = there.day === here.day && hm(there.clock) === hm(here.clock);
        return same ? text : text + ' (' + (here.day !== there.day ? here.week + ' ' : '') + here.clock + ' your time)';
    }

    const fmt = {
        number(v, decimals) {
            if (v === null || v === undefined || Number.isNaN(Number(v))) return '—';
            const d = Number.isInteger(decimals) ? decimals : 1;
            return new Intl.NumberFormat(undefined, { maximumFractionDigits: d, minimumFractionDigits: 0 }).format(Number(v));
        },

        money(v) {
            if (v === null || v === undefined || Number.isNaN(Number(v))) return '—';
            return new Intl.NumberFormat(undefined, { style: 'currency', currency: 'USD' }).format(Number(v));
        },

        duration(seconds) {
            if (seconds === null || seconds === undefined) return '—';
            const s = Math.max(0, Math.round(Number(seconds)));
            const h = Math.floor(s / 3600);
            const m = Math.floor((s % 3600) / 60);
            if (h === 0 && m === 0) return `${s}s`;
            return h > 0 ? `${h}h ${String(m).padStart(2, '0')}m` : `${m}m`;
        },

        /** Display a value in the metric's own terms. */
        value(metric, v, decimals) {
            if (v === null || v === undefined) return '—';
            if (water.is(metric)) {
                const unit = water.unit();
                return `${fmt.number(water.amount(v, unit), 2)} ${water.label(unit)}`;
            }
            const cfg = (metric && metric.config) || {};
            switch (metric && metric.kind) {
                case 'habit':
                    return Number(v) > 0 ? 'Done' : 'Skipped';
                case 'duration':
                    return fmt.duration(v);
                case 'scale': {
                    const label = cfg.labels && cfg.labels[String(Math.round(v))];
                    const n = fmt.number(v, Number.isInteger(decimals) ? decimals : 1);
                    return label && Number.isInteger(Number(v)) ? `${n} · ${label}` : n;
                }
                default: {
                    const d = Number.isInteger(decimals) ? decimals : (Number.isInteger(cfg.decimals) ? cfg.decimals : 1);
                    const n = fmt.number(v, d);
                    return metric && metric.unit ? `${n} ${metric.unit}` : n;
                }
            }
        },

        /** Emoji for a 1–5 style scale position; null for other ranges. */
        face(metric, v) {
            const cfg = (metric && metric.config) || {};
            const min = cfg.min ?? 1;
            const max = cfg.max ?? 5;
            if (max - min !== 4) return null;
            return MOOD_FACES[Math.round(v) - min] ?? null;
        },

        /** "Mon 21" style short date from Y-m-d (no timezone shift). */
        shortDate(ymd) {
            const [y, m, d] = String(ymd).split('-').map(Number);
            const dt = new Date(Date.UTC(y, m - 1, d, 12));
            return dt.toLocaleDateString(undefined, { weekday: 'short', day: 'numeric', timeZone: 'UTC' });
        },

        /** First letter of the weekday. The day number comes first in some locales. */
        weekdayLetter(ymd) {
            const [y, m, d] = String(ymd).split('-').map(Number);
            return new Date(Date.UTC(y, m - 1, d, 12)).toLocaleDateString(undefined, { weekday: 'narrow', timeZone: 'UTC' });
        },

        monthDay(ymd) {
            const [y, m, d] = String(ymd).split('-').map(Number);
            const dt = new Date(Date.UTC(y, m - 1, d, 12));
            return dt.toLocaleDateString(undefined, { month: 'short', day: 'numeric', timeZone: 'UTC' });
        },

        /** Local time of a UTC "Y-m-d H:i:s" string. */
        time(utc) {
            const dt = new Date(String(utc).replace(' ', 'T') + 'Z');
            return Number.isNaN(dt.getTime()) ? '' : dt.toLocaleTimeString(undefined, { hour: 'numeric', minute: '2-digit' });
        },
    };

    let statusTimer = null;
    function status(text, kind) {
        const el = document.getElementById('ld-status');
        if (!el) return;
        el.textContent = text || '';
        el.classList.toggle('text-danger', kind === 'error');
        clearTimeout(statusTimer);
        if (text && kind !== 'sticky' && kind !== 'error') {
            statusTimer = setTimeout(() => { el.textContent = ''; }, 2500);
        }
    }

    function debounce(fn, ms) {
        let t = null;
        const wrapped = (...args) => {
            clearTimeout(t);
            t = setTimeout(() => fn(...args), ms);
        };
        wrapped.flush = (...args) => {
            clearTimeout(t);
            fn(...args);
        };
        return wrapped;
    }

    window.LD = Object.assign(window.LD || {}, { api, ApiError, esc, fmt, water, flightTime, status, debounce });
})();
