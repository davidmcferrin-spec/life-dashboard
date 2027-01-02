/**
 * Shared helpers for the grocery, workout, and trip review screens.
 */
'use strict';

(function (root) {
    function saltMark(name) {
        const text = String(name || '').toLowerCase();
        if (/\b(unsalted|no salt|without salt|salt[- ]free)\b/.test(text)) return 'unsalted';
        if (/\b(lightly salted|salted|with salt)\b/.test(text)) return 'salted';
        return '';
    }

    function saltDiffers(original, got) {
        const from = saltMark(original);
        const to = saltMark(got);
        if (from === '' && to === '') return false;
        return from !== to;
    }

    function markSalt(name) {
        return String(name || '').replace(/\b(unsalted|lightly salted|salted|no salt|without salt|salt[- ]free|with salt)\b/ig, function (word) {
            return '<mark class="salt">' + word + '</mark>';
        });
    }

    function approvalLabel(line) {
        if (!line || !line.substituted) return { kind: 'none', text: 'No substitution' };
        if (line.approved === false) return { kind: 'bad', text: 'Declined' };
        if (line.approved === true) return { kind: 'ok', text: 'Approved' };
        return { kind: 'warn', text: 'Unknown' };
    }

    function purgeReady(typed, name) {
        return String(typed || '') === String(name || '');
    }

    function sourceClass(authority) {
        const key = String(authority || '').toLowerCase();
        if (key === 'manual' || key === 'typed in') return 'mn';
        if (key.indexOf('samsung') !== -1) return 'sh';
        if (key.indexOf('withings') !== -1) return 'wi';
        if (key.indexOf('strava') !== -1) return 'st';
        return 'hc';
    }

    function sourceName(authority) {
        const key = String(authority || '').toLowerCase();
        if (key === 'manual') return 'Typed in';
        if (key.indexOf('samsung') !== -1) return 'Samsung Health';
        if (key.indexOf('withings') !== -1) return 'Withings';
        if (key.indexOf('strava') !== -1) return 'Strava';
        if (key === '' || key.indexOf('health') !== -1) return 'Health Connect';
        return authority;
    }

    function money(value) {
        if (value === null || value === undefined || value === '') return '';
        return '$' + Number(value).toFixed(2);
    }

    function count(n, one, many) {
        const value = Number(n) || 0;
        return value + ' ' + (value === 1 ? one : (many || one + 's'));
    }

    function fail(line, err) {
        if (window.GlassShell && typeof window.GlassShell.fail === 'function') {
            window.GlassShell.fail(line, err);
            return;
        }
        if (!line) return;
        line.hidden = false;
        line.classList.remove('hidden');
        line.textContent = err && err.message ? err.message : String(err || 'Something went wrong.');
    }

    const api = {
        saltMark: saltMark,
        saltDiffers: saltDiffers,
        markSalt: markSalt,
        approvalLabel: approvalLabel,
        purgeReady: purgeReady,
        sourceClass: sourceClass,
        sourceName: sourceName,
        money: money,
        count: count,
        fail: fail,
    };
    if (typeof document !== 'undefined') {
        document.addEventListener('keydown', function (event) {
            if (event.key !== 'Escape') return;
            document.querySelectorAll('.g-overlay:not([hidden]), .g-drawer:not([hidden])').forEach(function (el) {
                el.hidden = true;
            });
        });
    }
    root.Review = api;
    if (typeof module !== 'undefined' && module.exports) module.exports = api;
})(typeof window !== 'undefined' ? window : global);
