/**
 * Money overview and its tabs. The other money scripts fetch the data and send it
 * here as events, so nothing is loaded twice and a saved change repaints this too.
 */
'use strict';

(function () {
    const { esc, fmt } = window.LD;
    const safe = document.getElementById('money-safe');
    const limits = document.getElementById('money-limits');
    const due = document.getElementById('money-due');
    const latest = document.getElementById('money-latest');
    if (!safe || !limits || !due || !latest) return;

    function empty(text, button) {
        return '<div class="g-empty">' + esc(text) + (button || '') + '</div>';
    }

    function dayLabel(iso, today) {
        const days = Math.round((Date.parse(iso + 'T00:00:00Z') - Date.parse(today + 'T00:00:00Z')) / 86400000);
        if (days === 0) return 'today';
        if (days === 1) return 'tomorrow';
        if (days === -1) return 'yesterday';
        return days > 0 ? 'in ' + days + ' days' : Math.abs(days) + ' days ago';
    }

    function shortDate(iso) {
        const at = new Date(String(iso) + 'T00:00:00Z');
        return Number.isNaN(at.getTime()) ? String(iso || '') : at.toLocaleDateString(undefined, { month: 'short', day: 'numeric', timeZone: 'UTC' });
    }

    function sumRow(label, amount, sign) {
        return '<div class="g-row"><div>' + esc(label) + '</div><span class="end">' + sign + ' ' + esc(fmt.money(amount)) + '</span></div>';
    }

    function paintStale(summary) {
        const slot = document.getElementById('glass-banner');
        if (!slot) return;
        const fresh = (summary && summary.freshness) || {};
        const stale = summary && (summary.stale || fresh.stale);
        if (!stale) {
            slot.hidden = true;
            slot.innerHTML = '';
            return;
        }
        const names = (summary.stale_accounts || fresh.stale_accounts || []).map(function (row) { return row.name; }).filter(Boolean);
        const when = summary.last_balance_at || fresh.last_balance_at || 'never';
        const which = names.length ? names.join(', ') : 'one or more balances';
        slot.hidden = false;
        slot.setAttribute('role', 'alert');
        slot.innerHTML = '<div class="g-alert"><span class="g-ic" style="--g-icon:url(/assets/vendor/lucide/triangle-alert.svg)" aria-hidden="true"></span><div class="msg">Balances are stale, so safe to spend may be wrong. Last balance update: '
            + esc(String(when)) + '. Stale: ' + esc(which) + '.</div></div>';
    }

    function paintPressure(p) {
        const s = p.safe_to_spend;
        if (s && s.result != null) {
            const left = Number(s.result);
            safe.innerHTML = '<p class="g-big' + (left < 0 ? ' neg' : '') + '">' + esc(fmt.money(left)) + '</p>'
                + '<p class="g-cap">' + (p.next_payday
                    ? (left < 0 ? 'short before payday ' : 'after bills and the floor, until payday ') + esc(dayLabel(p.next_payday, p.today))
                    : (left < 0 ? 'short before the end of the month' : 'after bills and the floor, until end of month')) + '</p>'
                + '<details class="g-sum"><summary>See the sum</summary>'
                + sumRow('Balance', s.balance, '')
                + sumRow('Bills before payday', s.bills_before_payday || 0, '−')
                + sumRow('Floor', s.floor || 0, '−')
                + '<p class="g-cap">Weekly food is not taken out here. It has its own limit.</p></details>'
                + '<div class="g-actions"><button type="button" class="g-btn" data-open-payday>Payday settings</button></div>';
        } else if (p.unassigned == null) {
            const missing = p.next_payday ? 'Add your paycheck amount to see what is safe to spend.' : 'Set your payday and paycheck to see what is safe to spend.';
            safe.innerHTML = empty(missing, '<br><button type="button" class="g-btn primary" data-open-payday>Set payday</button>');
        } else {
            const left = Number(p.unassigned);
            safe.innerHTML = '<p class="g-big' + (left < 0 ? ' neg' : '') + '">' + esc(fmt.money(left)) + '</p>'
                + '<p class="g-cap">' + (p.next_payday
                    ? (left < 0 ? 'short before payday ' : 'after bills, until payday ') + esc(dayLabel(p.next_payday, p.today))
                    : (left < 0 ? 'short before the end of the month' : 'after bills, until end of month')) + '</p>'
                + '<details class="g-sum"><summary>See the sum</summary>'
                + sumRow('Paycheck', p.paycheck_amount, '')
                + sumRow('Bills before payday', p.pulls_total || 0, '−')
                + sumRow('Debt minimums not in bills', p.debt_total || 0, '−')
                + sumRow('Kept back to live on', p.living_float || 0, '−')
                + '<p class="g-cap">Weekly food is not taken out here. It has its own limit.</p></details>'
                + '<div class="g-actions"><button type="button" class="g-btn" data-open-payday>Payday settings</button></div>';
        }
        const bills = (p.bills || []).concat((p.debt_minimums || []).map(function (row) {
            return { name: row.name + ' minimum', amount: row.amount, due_on: row.due_on, status: '' };
        })).sort(function (a, b) { return String(a.due_on).localeCompare(String(b.due_on)); });
        due.innerHTML = bills.length
            ? bills.slice(0, 7).map(function (bill) {
                const late = bill.status === 'past_due';
                return '<div class="g-row"><div><b>' + esc(bill.name) + '</b><small>' + esc(shortDate(bill.due_on)) + (bill.autopay ? ', autopay' : '')
                    + '</small></div>' + (late ? '<span class="g-chip bad">Past due</span>' : '') + '<span class="end">' + esc(fmt.money(bill.amount)) + '</span></div>';
            }).join('') + (bills.length > 7 ? '<p class="g-empty">' + (bills.length - 7) + ' more in Bills and debt.</p>' : '')
            : empty(p.next_payday ? 'No bills are due before payday.' : 'Bills due before payday show here.', '<br><button type="button" class="g-btn" data-open-bill>Add a bill</button>');
    }

    function paintLimits(rows) {
        limits.innerHTML = rows.length ? rows.map(function (row) {
            const spent = Number(row.spent) || 0;
            const cap = Number(row.limit) || 0;
            const over = spent > cap;
            const note = over ? fmt.money(spent - cap) + ' over' : fmt.money(cap - spent) + ' left';
            return '<div class="g-bar-row"><div><span>' + esc(row.label) + '</span><small>' + esc(fmt.money(spent)) + ' of ' + esc(fmt.money(cap)) + ', ' + esc(note) + '</small></div>'
                + '<div class="g-bar' + (over ? ' over' : '') + '"><i style="width: ' + (cap > 0 ? Math.min(100, Math.round(spent / cap * 100)) : (spent > 0 ? 100 : 0)) + '%"></i></div></div>';
        }).join('') : empty('No weekly limits yet.');
    }

    function paintLatest(rows) {
        latest.innerHTML = rows.length ? rows.slice(0, 7).map(function (row) {
            const amount = Number(row.amount);
            return '<div class="g-row"><div><b>' + esc(row.payee || row.category || 'Transaction') + '</b><small>'
                + esc(shortDate(row.date)) + ', ' + esc(row.category || 'Uncategorized') + '</small></div><span class="end"' + (amount > 0 ? ' style="color:var(--ok)"' : '') + '>'
                + esc(fmt.money(amount)) + '</span></div>';
        }).join('') : empty('No transactions yet. Link a bank or import a CSV in Setup.', '<br><a class="g-btn" href="/money?view=setup" data-tab="setup">Open setup</a>');
    }

    document.addEventListener('money:pressure', function (event) { paintPressure(event.detail || {}); });
    document.addEventListener('money:ledger', function (event) {
        const summary = event.detail || {};
        paintLimits(summary.weekly_limits || []);
        paintStale(summary);
    });
    document.addEventListener('money:transactions', function (event) { paintLatest(event.detail || []); });

    function show(view, push) {
        document.querySelectorAll('.g-view').forEach(function (node) { node.hidden = node.getAttribute('data-view') !== view; });
        document.querySelectorAll('#money-tabs [data-tab]').forEach(function (tab) {
            const on = tab.getAttribute('data-tab') === view;
            tab.classList.toggle('on', on);
            if (on) tab.setAttribute('aria-current', 'page');
            else tab.removeAttribute('aria-current');
        });
        if (push) window.history.pushState({}, '', view === 'overview' ? '/money' : '/money?view=' + view);
    }

    document.addEventListener('click', function (event) {
        const tab = event.target.closest('[data-tab]');
        if (tab && !event.ctrlKey && !event.metaKey && !event.shiftKey) {
            event.preventDefault();
            show(tab.getAttribute('data-tab'), true);
            window.scrollTo(0, 0);
        }
        const menu = document.querySelector('.g-menu[open]');
        if (menu && !(event.target.closest('.g-menu > summary'))) menu.removeAttribute('open');
    });
    window.addEventListener('popstate', function () {
        const view = new URLSearchParams(window.location.search).get('view') || 'overview';
        show(document.querySelector('.g-view[data-view="' + view.replace(/[^a-z]/g, '') + '"]') ? view : 'overview', false);
    });
    document.getElementById('money-limits-edit').addEventListener('click', function () {
        const open = document.querySelector('.g-settings-open');
        if (open) open.click();
    });
    document.addEventListener('lifedash:tool-settings', function () { document.dispatchEvent(new CustomEvent('money:reload')); });
})();
