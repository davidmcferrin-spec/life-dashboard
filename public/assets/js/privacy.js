/**
 * privacy.js — the Privacy button on Home, and Alt+P.
 *
 * Settings say which kinds of information to hide. This browser remembers whether they
 * are hidden now. A script at the top of the page hides them before anything is drawn.
 * Hidden items leave the page, and this file closes the gaps they leave. Needs you, Coming up,
 * and the assistant's take always stay. They lose only the rows and sentences that are hidden.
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
    /** The line under the greeting, for the rows still on the page. Same words as HomeBriefing. */
    needsLine: function (count) {
        return count === 0 ? '' : count === 1 ? 'One thing needs you.' : count + ' things need you.';
    },
    /** Widths for a run of panels, with each row's leftover columns shared out. */
    fill: function (spans, columns) {
        const out = [];
        let row = [];
        function close() {
            let left = columns - row.reduce(function (sum, span) { return sum + span; }, 0);
            for (let i = 0; row.length && left > 0; i = (i + 1) % row.length, left -= 1) row[i] += 1;
            out.push.apply(out, row);
            row = [];
        }
        spans.forEach(function (span) {
            if (row.reduce(function (sum, one) { return sum + one; }, 0) + span > columns) close();
            row.push(Math.min(span, columns));
        });
        close();
        return out;
    },
    /** Each widget goes to the highest free place it fits, in reading order. Sizes stay. */
    pack: function (items, columns) {
        const floor = new Array(columns).fill(0);
        return items.slice().sort(function (a, b) { return a.y - b.y || a.x - b.x; }).map(function (item) {
            const w = Math.min(item.w, columns);
            let best = { x: 0, y: Infinity };
            for (let x = 0; x + w <= columns; x += 1) {
                const y = Math.max.apply(null, floor.slice(x, x + w));
                if (y < best.y) best = { x: x, y: y };
            }
            floor.fill(best.y + item.h, best.x, best.x + w);
            return { id: item.id, x: best.x, y: best.y, w: w, h: item.h };
        });
    },
};

(function () {
    if (typeof document === 'undefined') return;
    const button = document.getElementById('glass-privacy');
    if (!button) return;
    const root = document.documentElement;
    const home = document.getElementById('home-briefing');
    const board = document.getElementById('home-widgets');
    const widgets = document.getElementById('ld-grid');
    const FADE_MS = 160;
    const MOVE_MS = 280;
    const places = document.head.appendChild(document.createElement('style'));
    let on = root.hasAttribute('data-hide');
    let fading = 0;

    function shown(node) { return getComputedStyle(node).display !== 'none'; }

    function setHidden(node, hidden) { if (node && node.hidden !== hidden) node.hidden = hidden; }

    /** Rows further down the list move up, and a list with nothing left says what an empty one says. */
    function refill() {
        const list = document.getElementById('home-coming');
        if (list) {
            let room = on ? Array.from(list.querySelectorAll('.g-row:not([data-spare])')).filter(function (row) { return !shown(row); }).length : 0;
            list.querySelectorAll('[data-spare]').forEach(function (row) {
                setHidden(row, room <= 0);
                if (room > 0 && shown(row)) room -= 1;
            });
        }
        home.querySelectorAll('[data-when-bare]').forEach(function (line) {
            setHidden(line, !on || Array.from(line.parentNode.children).some(function (node) { return node !== line && shown(node); }));
        });
        const parts = Array.from(document.querySelectorAll('#home-take-text > span'));
        setHidden(document.getElementById('home-take-bare'), !on || parts.length === 0 || parts.some(shown));
    }

    /** The panels left fill the rows. */
    function arrangePanels() {
        refill();
        const grid = document.getElementById('home-grid');
        const panels = Array.from(grid.children);
        panels.forEach(function (panel) {
            panel.style.gridColumn = '';
            panel.removeAttribute('data-emptied');
            // The assistant's panel also holds recent notes. With both hidden there is nothing to show.
            if (on && panel.id === 'home-take' && !Array.from(panel.querySelectorAll('.g-panel-body > *')).some(function (node) {
                return shown(node) && node.textContent.trim() !== '';
            })) panel.setAttribute('data-emptied', '');
        });
        const line = document.getElementById('home-needs-line');
        if (line && !line.hasAttribute('data-all')) line.setAttribute('data-all', line.textContent);
        if (line) {
            const rows = Array.from(document.querySelectorAll('#home-needs .g-home-need'));
            const left = rows.filter(shown).length;
            const words = !on || left === rows.length ? line.getAttribute('data-all') : PrivacyKeys.needsLine(left);
            if (line.textContent !== words) line.textContent = words;
        }
        if (!on) return;
        const kept = panels.filter(shown);
        const spans = kept.map(function (panel) { return Number((/span (\d+)/.exec(getComputedStyle(panel).gridColumn) || [])[1]); });
        // On a phone every panel is already the full width.
        if (spans.some(isNaN)) return;
        PrivacyKeys.fill(spans, 6).forEach(function (span, i) { kept[i].style.gridColumn = 'span ' + span; });
    }

    /** Packs the widgets left on the board with a style sheet. The saved layout is not touched. */
    function arrangeWidgets() {
        const cards = widgets ? Array.from(widgets.querySelectorAll(':scope > .grid-stack-item')) : [];
        const kept = cards.filter(shown);
        const gone = on && kept.length < cards.length;
        const foot = home && home.querySelector('.g-home-foot');
        const nothing = gone && kept.length === 0;
        if (board) board.toggleAttribute('data-emptied', nothing);
        if (foot) foot.toggleAttribute('data-emptied', nothing);
        const columns = Number((/gs-(\d+)/.exec(widgets ? widgets.className : '') || [])[1] || 12);
        const at = function (el, name) { return Number(el.getAttribute('gs-' + name) || (name === 'w' || name === 'h' ? 1 : 0)); };
        const items = PrivacyKeys.pack(gone ? kept.map(function (el) {
            return { id: el.getAttribute('data-widget-id'), x: at(el, 'x'), y: at(el, 'y'), w: at(el, 'w'), h: at(el, 'h') };
        }) : [], columns);
        const css = items.map(function (item) {
            return '#ld-grid>[data-widget-id="' + Number(item.id) + '"]{top:calc(' + item.y + ' * var(--gs-cell-height)) !important;left:calc('
                + item.x + ' * var(--gs-column-width)) !important}';
        });
        if (items.length) {
            const rows = Math.max.apply(null, items.map(function (item) { return item.y + item.h; }));
            css.push('#ld-grid{height:calc(' + rows + ' * var(--gs-cell-height)) !important;min-height:0 !important}');
        }
        if (places.textContent !== css.join('')) places.textContent = css.join('');
    }

    function arrange() {
        if (home) arrangePanels();
        arrangeWidgets();
    }

    function paint() {
        const items = button.getAttribute('data-items') || '';
        // An open layout edit is finished first, so what is saved is the whole board.
        if (on && window.LD && window.LD.grid && window.LD.grid.editing) document.getElementById('ld-edit').click();
        if (on) root.setAttribute('data-hide', items);
        else root.removeAttribute('data-hide');
        button.setAttribute('aria-pressed', on ? 'true' : 'false');
        const what = !items ? 'Privacy hides nothing yet. Pick what it hides in Settings'
            : on ? 'Privacy is on. Show everything' : 'Privacy. Hide what I picked';
        button.title = what + ' (Alt+P)';
        arrange();
    }

    /** Lets a change happen, then slides each tile from where it was and fades in the new ones. */
    function slide(change) {
        const tiles = '.g-home-rings > *, #home-grid > *, #home-widgets:not([data-folded]) #ld-grid > .grid-stack-item, .g-home-foot, #home-grid .g-row';
        const before = new Map();
        document.querySelectorAll(tiles).forEach(function (tile) {
            if (tile.getClientRects().length) before.set(tile, tile.getBoundingClientRect());
        });
        change();
        document.querySelectorAll(tiles).forEach(function (tile) {
            if (!tile.getClientRects().length) return;
            const was = before.get(tile);
            if (!was) {
                tile.animate([{ opacity: 0 }, { opacity: 1 }], { duration: MOVE_MS, easing: 'ease-out' });
                return;
            }
            // A row moves with its panel.
            if (tile.matches('.g-row')) return;
            const now = tile.getBoundingClientRect();
            const x = was.left - now.left;
            const y = was.top - now.top;
            if (!x && !y) return;
            tile.animate([{ transform: 'translate(' + x + 'px,' + y + 'px)' }, { transform: 'none' }], { duration: MOVE_MS, easing: 'cubic-bezier(.2,.7,.2,1)' });
        });
    }

    /** What is leaving fades out first, and then the rest closes up. */
    function animate(change) {
        clearTimeout(fading);
        root.removeAttribute('data-leaving');
        if (document.hidden || matchMedia('(prefers-reduced-motion: reduce)').matches) {
            change();
            return;
        }
        if (!on || root.hasAttribute('data-hide')) {
            slide(change);
            return;
        }
        root.setAttribute('data-leaving', button.getAttribute('data-items') || '');
        fading = setTimeout(function () {
            slide(change);
            root.removeAttribute('data-leaving');
        }, FADE_MS);
    }

    function set(next, remember) {
        on = next;
        animate(paint);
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
        animate(paint);
    });

    // New rows from the live feed, a timer that starts, and a widget that grows.
    let due = 0;
    const again = function () {
        if (!on || due) return;
        due = requestAnimationFrame(function () { due = 0; arrange(); });
    };
    const watch = new MutationObserver(again);
    if (home) watch.observe(home, { childList: true, subtree: true, attributes: true, attributeFilter: ['hidden'] });
    if (widgets) watch.observe(widgets, { childList: true, subtree: true, attributes: true, attributeFilter: ['gs-x', 'gs-y', 'gs-w', 'gs-h'] });
    window.addEventListener('resize', again);
    paint();
})();

if (typeof module !== 'undefined') module.exports = PrivacyKeys;
