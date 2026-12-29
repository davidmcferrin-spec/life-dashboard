/**
 * privacy.js — the Privacy button on Home, and Alt+P.
 *
 * Settings say which kinds of information to cover. This browser remembers whether they
 * are covered now. A script at the top of the page covers them before anything is drawn.
 */
'use strict';

const PrivacyKeys = {
    STORE: 'home_privacy',
    /** Alt+P, also while typing in the search box. The code is the physical key, since a Mac types π. */
    isHotKey: function (event) {
        return event.altKey && !event.ctrlKey && !event.metaKey && !event.shiftKey && event.code === 'KeyP';
    },
    /** The kinds left on after a settings save, from the drawer's checkboxes. */
    fromSettings: function (values) {
        return Object.keys(values).filter(function (name) { return name.indexOf('privacy_') === 0 && values[name]; })
            .map(function (name) { return name.slice('privacy_'.length); });
    },
};

(function () {
    if (typeof document === 'undefined') return;
    const button = document.getElementById('glass-privacy');
    if (!button) return;
    const root = document.documentElement;
    let on = root.hasAttribute('data-hide');

    function paint() {
        const items = button.getAttribute('data-items') || '';
        if (on) root.setAttribute('data-hide', items);
        else root.removeAttribute('data-hide');
        button.setAttribute('aria-pressed', on ? 'true' : 'false');
        const what = !items ? 'Privacy covers nothing yet. Pick what it covers in Settings'
            : on ? 'Privacy is on. Show everything' : 'Privacy. Cover what I picked';
        button.title = what + ' (Alt+P)';
    }

    function set(next, remember) {
        on = next;
        paint();
        if (!remember) return;
        try { localStorage.setItem(PrivacyKeys.STORE, on ? '1' : '0'); } catch (e) { /* private window: not remembered */ }
    }

    button.addEventListener('click', function () { set(!on, true); });
    document.addEventListener('keydown', function (event) {
        if (!PrivacyKeys.isHotKey(event)) return;
        event.preventDefault();
        if (!event.repeat) set(!on, true);
    });
    // Another tab of this browser.
    window.addEventListener('storage', function (event) {
        if (event.key === PrivacyKeys.STORE) set(event.newValue === '1', false);
    });
    document.addEventListener('lifedash:tool-settings', function (event) {
        if (!event.detail || event.detail.tool !== 'home') return;
        button.setAttribute('data-items', PrivacyKeys.fromSettings(event.detail.values || {}).join(' '));
        paint();
    });
    paint();
})();

if (typeof module !== 'undefined') module.exports = PrivacyKeys;
