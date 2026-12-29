/**
 * theme.js — light / dark / system mode, the color scheme, and the accent.
 */
'use strict';

const THEME_STORAGE_KEY = 'dashboard_theme';
const SCHEME_STORAGE_KEY = 'dashboard_scheme';
const VALID_PREFS = ['light', 'dark', 'system'];
const ACCENT_DEFAULT = '#2f7bf0';
const ACCENT_LEGACY = ['#00e5ff', '#1aa6a6'];

function isLocalOnly() {
    return document.documentElement.getAttribute('data-theme-local') === '1';
}

/** The head script already settled which preference applies: the account's, or this browser's on sign-in. */
function getThemePref() {
    const fromHtml = document.documentElement.getAttribute('data-theme-pref');
    return fromHtml && VALID_PREFS.includes(fromHtml) ? fromHtml : 'dark';
}

function resolveEffective(pref) {
    if (pref === 'light' || pref === 'dark') {
        return pref;
    }
    return window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light';
}

function syncStarfieldWithTheme() {
    if (isLocalOnly()) {
        return;
    }
    if (window.DashboardStarfield?.syncStarfield) {
        window.DashboardStarfield.syncStarfield();
    }
}

function applyTheme(pref, persistLocal = true) {
    if (!VALID_PREFS.includes(pref)) {
        pref = 'dark';
    }

    const effective = resolveEffective(pref);
    document.documentElement.setAttribute('data-theme', effective);
    document.documentElement.setAttribute('data-theme-pref', pref);

    if (persistLocal) {
        try {
            localStorage.setItem(THEME_STORAGE_KEY, pref);
        } catch (_) { /* ignore */ }
    }

    document.querySelectorAll('[data-theme-pick]').forEach(btn => {
        const on = btn.getAttribute('data-theme-pick') === pref;
        btn.classList.toggle('is-active', on);
        btn.setAttribute('aria-pressed', on ? 'true' : 'false');
    });

    document.querySelectorAll('input[name="theme"][type="radio"]').forEach(input => {
        input.checked = input.value === pref;
    });

    syncStarfieldWithTheme();

    document.dispatchEvent(new CustomEvent('dashboard:theme-applied', {
        detail: { pref, effective },
    }));
}

function saveLook(body) {
    if (isLocalOnly() || !document.querySelector('meta[name="csrf-token"]')) {
        return;
    }

    fetch('/api/preferences', {
        method: 'POST',
        credentials: 'same-origin',
        headers: {
            'Content-Type': 'application/json',
            'X-CSRF-Token': getCsrfToken(),
        },
        body: JSON.stringify(body),
        keepalive: true,
    }).then((res) => {
        if (!res.ok) throw new Error('HTTP ' + res.status);
    }).catch(() => {
        window.GlassShell?.error?.('That look was not saved. It applies to this page only.');
    });
}

function setThemePref(pref, syncServer = true) {
    applyTheme(pref, true);
    if (syncServer) {
        saveLook({ theme: pref });
    }
}

function applyScheme(scheme) {
    if (!/^[a-z]+$/.test(String(scheme || ''))) {
        return;
    }
    document.documentElement.setAttribute('data-scheme', scheme);
    try {
        localStorage.setItem(SCHEME_STORAGE_KEY, scheme);
    } catch (_) { /* ignore */ }
    document.querySelectorAll('[data-scheme-pick]').forEach((btn) => {
        btn.setAttribute('aria-pressed', btn.getAttribute('data-scheme-pick') === scheme ? 'true' : 'false');
    });
    document.querySelectorAll('input[name="color_scheme"][type="radio"]').forEach((input) => {
        input.checked = input.value === scheme;
    });
}

function setScheme(scheme) {
    applyScheme(scheme);
    saveLook({ color_scheme: scheme });
}

function bindThemeButtons() {
    document.querySelectorAll('[data-theme-pick]').forEach(btn => {
        if (btn.dataset.themeBound === '1') {
            return;
        }
        btn.dataset.themeBound = '1';
        btn.addEventListener('click', (e) => {
            e.preventDefault();
            const pref = btn.getAttribute('data-theme-pick');
            if (pref && VALID_PREFS.includes(pref)) {
                setThemePref(pref, true);
            }
        });
    });
}

function initThemeBindings() {
    bindThemeButtons();

    document.addEventListener('click', (e) => {
        const swatch = e.target.closest('[data-scheme-pick]');
        if (swatch) {
            setScheme(swatch.getAttribute('data-scheme-pick'));
            return;
        }
        const btn = e.target.closest('[data-theme-pick]');
        if (!btn || btn.dataset.themeBound === '1') {
            return;
        }
        const pref = btn.getAttribute('data-theme-pick');
        if (pref && VALID_PREFS.includes(pref)) {
            setThemePref(pref, true);
        }
    });

    document.addEventListener('change', (e) => {
        const input = e.target;
        if (!(input instanceof HTMLInputElement)) {
            return;
        }
        if (input.name === 'color_scheme' && input.type === 'radio' && input.checked) {
            setScheme(input.value);
            return;
        }
        if (input.name !== 'theme' || input.type !== 'radio' || !input.checked) {
            return;
        }
        if (VALID_PREFS.includes(input.value)) {
            setThemePref(input.value, true);
        }
    });
}

window.DashboardTheme = { apply: applyTheme, applyScheme: applyScheme };

function initTheme() {
    initThemeBindings();
    applyTheme(getThemePref(), true);
    applyScheme(document.documentElement.getAttribute('data-scheme'));

    document.addEventListener('DOMContentLoaded', () => {
        bindThemeButtons();
        applyTheme(getThemePref(), true);
        syncStarfieldWithTheme();
    });

    window.matchMedia('(prefers-color-scheme: dark)').addEventListener('change', () => {
        if (getThemePref() === 'system') {
            applyTheme('system', true);
        }
    });

    bindAccentControls();
}

function clampByte(n) {
    return Math.max(0, Math.min(255, Math.round(Number(n) || 0)));
}

function parseHex(raw) {
    const match = /^#?([0-9a-fA-F]{6})$/.exec(String(raw || '').trim());
    return match ? '#' + match[1].toLowerCase() : null;
}

function hexToRgb(hex) {
    const n = parseInt(hex.slice(1), 16);
    return { r: (n >> 16) & 255, g: (n >> 8) & 255, b: n & 255 };
}

function rgbToHex(channels) {
    return '#' + [channels.r, channels.g, channels.b].map((v) => clampByte(v).toString(16).padStart(2, '0')).join('');
}

function mixChannel(channel, toward, amount) {
    return clampByte(channel + (toward - channel) * amount);
}

function accentLuminance(channels) {
    const lin = (v) => {
        const s = v / 255;
        return s <= 0.03928 ? s / 12.92 : Math.pow((s + 0.055) / 1.055, 2.4);
    };
    return 0.2126 * lin(channels.r) + 0.7152 * lin(channels.g) + 0.0722 * lin(channels.b);
}

function contrastRatio(hexA, hexB) {
    const hi = Math.max(accentLuminance(hexToRgb(hexA)), accentLuminance(hexToRgb(hexB)));
    const lo = Math.min(accentLuminance(hexToRgb(hexA)), accentLuminance(hexToRgb(hexB)));
    return (hi + 0.05) / (lo + 0.05);
}

function accentInk(hex) {
    const dark = '#06201f';
    const light = '#f4f7f8';
    return contrastRatio(hex, dark) >= contrastRatio(hex, light) ? dark : light;
}

function calmAccent(hex) {
    const color = parseHex(hex);
    if (!color || ACCENT_LEGACY.includes(color)) {
        return ACCENT_DEFAULT;
    }
    return color;
}

function applyAccent(hex) {
    const color = parseHex(hex);
    if (!color) {
        return null;
    }
    const rgb = hexToRgb(color);
    const bright = rgbToHex({
        r: mixChannel(rgb.r, 255, 0.32),
        g: mixChannel(rgb.g, 255, 0.32),
        b: mixChannel(rgb.b, 255, 0.32),
    });
    const dim = rgbToHex({
        r: mixChannel(rgb.r, 4, 0.45),
        g: mixChannel(rgb.g, 12, 0.45),
        b: mixChannel(rgb.b, 24, 0.45),
    });
    const ink = accentInk(color);
    const root = document.documentElement;
    root.style.setProperty('--hud-accent', color);
    root.style.setProperty('--hud-rgb', rgb.r + ',' + rgb.g + ',' + rgb.b);
    root.style.setProperty('--hud-bright', bright);
    root.style.setProperty('--hud-dim', dim);
    root.style.setProperty('--hud-ink', ink);
    root.setAttribute('data-jarvis-accent', color);
    return color;
}

function persistAccent(hex) {
    if (isLocalOnly() || !document.querySelector('meta[name="csrf-token"]')) {
        return;
    }
    fetch('/api/preferences', {
        method: 'POST',
        credentials: 'same-origin',
        headers: {
            'Content-Type': 'application/json',
            'X-CSRF-Token': getCsrfToken(),
        },
        body: JSON.stringify({ jarvis_accent: hex }),
        keepalive: true,
    }).catch(() => {});
}

let accentSaveTimer = 0;
function scheduleAccentSave(hex) {
    window.clearTimeout(accentSaveTimer);
    accentSaveTimer = window.setTimeout(() => persistAccent(hex), 280);
}

function syncAccentControls(hex) {
    const color = parseHex(hex);
    if (!color) {
        return;
    }
    const rgb = hexToRgb(color);
    const picker = document.getElementById('jarvis-accent-picker');
    const field = document.getElementById('jarvis-accent-hex');
    const red = document.getElementById('jarvis-accent-r');
    const green = document.getElementById('jarvis-accent-g');
    const blue = document.getElementById('jarvis-accent-b');
    if (picker instanceof HTMLInputElement && picker.value.toLowerCase() !== color) {
        picker.value = color;
    }
    if (field instanceof HTMLInputElement && document.activeElement !== field) {
        field.value = color;
        field.classList.remove('is-invalid');
    }
    if (red instanceof HTMLInputElement && document.activeElement !== red) red.value = String(rgb.r);
    if (green instanceof HTMLInputElement && document.activeElement !== green) green.value = String(rgb.g);
    if (blue instanceof HTMLInputElement && document.activeElement !== blue) blue.value = String(rgb.b);
}

function bindAccentControls() {
    const root = document.getElementById('jarvis-accent');
    if (!root || root.dataset.bound === '1') {
        return;
    }
    root.dataset.bound = '1';
    const picker = document.getElementById('jarvis-accent-picker');
    const field = document.getElementById('jarvis-accent-hex');
    const red = document.getElementById('jarvis-accent-r');
    const green = document.getElementById('jarvis-accent-g');
    const blue = document.getElementById('jarvis-accent-b');
    const reset = document.getElementById('jarvis-accent-reset');

    const push = (hex, save) => {
        const color = applyAccent(calmAccent(hex));
        if (!color) {
            return;
        }
        syncAccentControls(color);
        if (field instanceof HTMLInputElement) {
            field.value = color;
            field.classList.remove('is-invalid');
        }
        if (save) {
            scheduleAccentSave(color);
        }
    };

    if (picker instanceof HTMLInputElement) {
        picker.addEventListener('input', () => push(picker.value, true));
    }
    if (field instanceof HTMLInputElement) {
        field.addEventListener('input', () => {
            const color = parseHex(field.value);
            field.classList.toggle('is-invalid', color === null && field.value !== '');
            if (color) {
                push(color, true);
            }
        });
    }
    const fromRgb = () => {
        if (!(red instanceof HTMLInputElement) || !(green instanceof HTMLInputElement) || !(blue instanceof HTMLInputElement)) {
            return;
        }
        push(rgbToHex({ r: red.value, g: green.value, b: blue.value }), true);
    };
    [red, green, blue].forEach((el) => {
        if (el instanceof HTMLInputElement) {
            el.addEventListener('input', fromRgb);
        }
    });
    if (reset instanceof HTMLButtonElement) {
        reset.addEventListener('click', () => push(ACCENT_DEFAULT, true));
    }
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initTheme);
} else {
    initTheme();
}
