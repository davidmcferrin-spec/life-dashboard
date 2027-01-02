/**
 * Grocery order import preview and imported order history.
 */
'use strict';

(function () {
    const { api, esc } = window.LD;
    const Review = window.Review;
    const body = document.getElementById('pantry-body');
    const errorEl = document.getElementById('pantry-error');
    if (!body || !api || !Review) return;

    const view = new URLSearchParams(location.search).get('view') || 'inventory';
    const icon = (name) => '<span class="g-ic" style="--g-icon:url(/assets/vendor/lucide/' + name + '.svg)" aria-hidden="true"></span>';
    const fileState = { name: '', kind: '' };

    function showError(err) {
        Review.fail(errorEl, err);
    }

    function clearError() {
        errorEl.textContent = '';
        errorEl.classList.add('hidden');
    }

    const openOrders = {};

    function storeName(store) {
        const text = String(store || '');
        if (text.toLowerCase() === 'h-e-b') return 'H-E-B';
        return text.replace(/\b\w/g, (ch) => ch.toUpperCase());
    }

    function dayLabel(value) {
        if (!value) return '';
        const day = new Date(String(value).slice(0, 10) + 'T12:00:00');
        if (Number.isNaN(day.getTime())) return String(value);
        return day.toLocaleDateString([], { month: 'short', day: 'numeric', year: 'numeric' });
    }

    function stampLabel(value) {
        if (!value) return '';
        const at = new Date(String(value).replace(' ', 'T') + (String(value).indexOf('Z') === -1 && String(value).indexOf('+') === -1 ? 'Z' : ''));
        if (Number.isNaN(at.getTime())) return String(value);
        return at.toLocaleString([], { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' });
    }

    function chips(line) {
        const approval = Review.approvalLabel(line);
        let html = '';
        if (approval.kind === 'none') html += '<span class="rv-muted">No substitution</span>';
        else html += '<span class="g-chip ' + approval.kind + '">' + esc(approval.text) + '</span>';
        if (line.salt_differs) html += '<span class="g-chip warn">Salt differs</span>';
        if (line.declined || line.added === false) html += '<span class="g-chip neutral rv-plain">Not added</span>';
        return html;
    }

    function subCell(line) {
        if (!line.substituted) return '<span class="rv-muted">None</span>';
        return '<div class="rv-sub"><span class="from">' + Review.markSalt(esc(line.original_name || '')) + '</span>'
            + '<span class="to"><span class="arw">to</span> ' + Review.markSalt(esc(line.name || '')) + '</span></div>';
    }

    function changeChip(change) {
        if (change === 'new') return '<span class="g-chip ok rv-plain">New line</span>';
        if (change === 'changed') return '<span class="g-chip warn rv-plain">Changed</span>';
        return '<span class="rv-muted">Same</span>';
    }

    function lineRow(line, extra) {
        const cls = (line.salt_differs ? 'salt' : '') + (line.declined ? ' declined' : '');
        return '<tr class="' + cls + '"' + (line.salt_differs ? ' id="salt-line"' : '') + '><td><span class="rv-item">' + esc(line.name) + '</span></td>'
            + '<td class="num">' + esc(String(line.quantity)) + '</td>'
            + '<td class="num">' + esc(Review.money(line.unit_price)) + '</td>'
            + '<td>' + subCell(line) + '</td>'
            + '<td><span class="rv-chips">' + chips(line) + '</span></td>'
            + extra + '</tr>';
    }

    function lineCard(line) {
        const cls = 'rv-mcard' + (line.salt_differs ? ' salt' : '') + (line.declined ? ' declined' : '');
        return '<div class="' + cls + '"' + (line.salt_differs ? ' id="salt-line-m"' : '') + '><div class="rv-between"><span class="rv-item">' + esc(line.name) + '</span>'
            + '<span class="rv-muted">' + esc(String(line.quantity)) + ' x ' + esc(Review.money(line.unit_price)) + '</span></div>'
            + (line.substituted ? subCell(line) : '')
            + '<div class="rv-chips">' + chips(line) + '</div></div>';
    }

    function importScreen() {
        body.innerHTML = '<div class="rv-head"><div><h1 class="g-page-title">Import grocery order</h1>'
            + '<p class="g-page-sub">Paste an order email or receipt, or upload a CSV or JSON export. Nothing is saved until you import.</p></div>'
            + '<div class="rv-head-actions"><a class="g-btn" href="/pantry?view=orders">' + icon('history') + ' Order history</a></div></div>'
            + '<div class="rv-msrc" id="import-msrc"></div>'
            + '<div class="rv-grid rv-import" id="import-grid"><div class="rv-stack rv-source"><section class="g-panel">'
            + '<div class="g-panel-head">' + icon('upload') + '<h2 class="g-panel-title">Order source</h2><span class="sub">Step 1 of 2</span></div>'
            + '<div class="rv-body"><div class="rv-row">'
            + '<label class="rv-label" style="flex:1">Store<select class="rv-select" id="import-store"><option>Walmart</option><option>Kroger</option><option>Costco</option><option>H-E-B</option></select></label>'
            + '<label class="rv-label" style="flex:1">Order number<input class="rv-input" id="import-ref" autocomplete="off"></label></div>'
            + '<div class="rv-between"><div class="rv-seg" id="import-mode"><button type="button" class="on" data-mode="text">' + icon('clipboard-list') + ' Paste text</button>'
            + '<button type="button" data-mode="file">' + icon('upload') + ' Upload CSV or JSON</button></div>'
            + '<span class="rv-muted" id="import-detected"></span></div>'
            + '<textarea class="rv-input" id="import-text" aria-label="Order text"></textarea>'
            + '<div class="rv-drop" id="import-drop">' + icon('upload') + '<div style="flex:1"><b>Drop a CSV or JSON file here</b>'
            + '<div class="rv-muted">or choose a file. Columns: item, qty, price, substitution, approved.</div></div>'
            + '<button type="button" class="g-btn" id="import-choose">Choose file</button>'
            + '<input type="file" id="import-file" accept=".csv,.json,text/csv,application/json" hidden></div>'
            + '<div class="rv-note">' + icon('history') + '<div><b>Same order number updates the existing order.</b> Importing the same number again changes that order instead of adding a second copy. Used or tossed items are never raised back up.</div></div>'
            + '<div class="rv-row" style="justify-content:flex-end"><button type="button" class="g-btn" id="import-clear">Clear</button>'
            + '<button type="button" class="g-btn primary" id="import-parse">' + icon('shopping-basket') + ' Parse and preview</button></div></div></section></div>'
            + '<div class="rv-stack"><section class="g-panel" id="import-preview"><div class="g-panel-head">' + icon('list-checks')
            + '<h2 class="g-panel-title">Preview</h2><span class="sub">Parse an order to see the lines.</span></div>'
            + '<div class="rv-empty">Nothing parsed yet.</div></section></div></div>';

        const mode = { value: 'text' };
        document.getElementById('import-mode').addEventListener('click', function (event) {
            const button = event.target.closest('button[data-mode]');
            if (!button) return;
            mode.value = button.dataset.mode;
            document.querySelectorAll('#import-mode button').forEach((el) => el.classList.toggle('on', el === button));
        });
        document.getElementById('import-choose').addEventListener('click', () => document.getElementById('import-file').click());
        document.getElementById('import-file').addEventListener('change', readFile);
        document.getElementById('import-drop').addEventListener('dragover', (event) => event.preventDefault());
        document.getElementById('import-drop').addEventListener('drop', function (event) {
            event.preventDefault();
            const file = event.dataTransfer.files[0];
            if (file) readChosen(file);
        });
        document.getElementById('import-clear').addEventListener('click', function () {
            document.getElementById('import-text').value = '';
            document.getElementById('import-ref').value = '';
            document.getElementById('import-detected').textContent = '';
            fileState.name = '';
            fileState.kind = '';
            document.getElementById('import-grid').classList.remove('is-parsed');
            document.getElementById('import-msrc').innerHTML = '';
            document.getElementById('import-preview').innerHTML = '<div class="g-panel-head">' + icon('list-checks')
                + '<h2 class="g-panel-title">Preview</h2><span class="sub">Parse an order to see the lines.</span></div><div class="rv-empty">Nothing parsed yet.</div>';
        });
        document.getElementById('import-parse').addEventListener('click', preview);
        document.getElementById('import-msrc').addEventListener('click', function () {
            document.getElementById('import-grid').classList.remove('is-parsed');
        });
    }

    function readFile() {
        const file = document.getElementById('import-file').files[0];
        if (file) readChosen(file);
    }

    function readChosen(file) {
        const reader = new FileReader();
        reader.onload = function () {
            document.getElementById('import-text').value = String(reader.result || '');
            document.getElementById('import-detected').textContent = 'Detected: ' + file.name;
            fileState.name = file.name;
            fileState.kind = /\.json$/i.test(file.name) ? 'json' : (/\.csv$/i.test(file.name) ? 'csv' : '');
        };
        reader.readAsText(file);
    }

    function payload(dry) {
        const text = document.getElementById('import-text').value;
        const store = document.getElementById('import-store').value;
        const orderRef = document.getElementById('import-ref').value.trim();
        const body = { store: store, dry_run: dry };
        if (orderRef) body.order_ref = orderRef;
        const trim = text.trim();
        if (fileState.kind === 'json' || trim[0] === '{' || trim[0] === '[') body.json = trim;
        else if (fileState.kind === 'csv') body.csv = trim;
        else body.text = text;
        return body;
    }

    function preview() {
        errorEl.textContent = '';
        errorEl.classList.add('hidden');
        api.post('/pantry/import-order', payload(true)).then(paintPreview).catch(showError);
    }

    function paintPreview(data) {
        const lines = data.lines || [];
        const salt = data.salt_changes || [];
        const totals = data.totals || {};
        const changes = data.changes || {};
        const warn = salt.length
            ? '<div class="rv-warnbar">' + icon('triangle-alert') + '<div><b>' + Review.count(salt.length, 'substitution') + (salt.length === 1 ? ' changes' : ' change') + ' salt.</b> '
                + esc(salt[0].original) + ' was replaced with ' + esc(salt[0].item)
                + (salt[0].approved === true ? ', and the order marks it approved.' : '.')
                + ' Check it before you import.</div><span class="rv-spacer"></span>'
                + '<button type="button" class="g-btn" id="import-review-salt">Review row</button></div>'
            : '';
        const rows = lines.map((line) => lineRow(line, '<td class="d-only">' + changeChip(line.change) + '</td>')).join('');
        const cards = lines.map(lineCard).join('');
        const action = data.updated
            ? 'Update order (' + (changes.new || 0) + ' new, ' + (changes.changed || 0) + ' changed, ' + (changes.dropped || 0) + ' dropped)'
            : 'Import order';
        if (data.order_ref) document.getElementById('import-ref').value = data.order_ref;
        if (data.store) {
            const store = storeName(data.store);
            const select = document.getElementById('import-store');
            if ([].some.call(select.options, (opt) => opt.value === store || opt.text === store)) select.value = store;
        }
        document.getElementById('import-grid').classList.add('is-parsed');
        document.getElementById('import-msrc').innerHTML = '<span class="rv-chips"><span class="g-chip neutral rv-plain">Store: ' + esc(storeName(data.store)) + '</span>'
            + '<span class="g-chip neutral rv-plain">Order ' + esc(data.order_ref || '') + '</span></span>'
            + '<span class="rv-muted">Same order number updates the existing order</span>';
        document.getElementById('import-preview').innerHTML = '<div class="g-panel-head">' + icon('list-checks')
            + '<h2 class="g-panel-title">Preview</h2><span class="sub">' + esc(storeName(data.store)) + ', order ' + esc(data.order_ref || '')
            + (data.purchased_at ? ', delivered ' + esc(dayLabel(data.purchased_at)) : '') + '</span></div>'
            + '<div class="rv-body">' + warn
            + '<div class="rv-summary"><div class="rv-stat"><small>Lines parsed</small><b>' + (totals.lines || 0) + '</b></div>'
            + '<div class="rv-stat"><small>Substitutions</small><b>' + (totals.substitutions || 0) + '</b></div>'
            + '<div class="rv-stat warn"><small>Approval unknown</small><b>' + (totals.unknown || 0) + '</b></div>'
            + '<div class="rv-stat"><small>Order total</small><b>' + esc(Review.money(totals.total || 0)) + '</b></div></div></div>'
            + '<div class="g-table-wrap"><table class="rv-table rv-desk"><thead><tr><th>Item</th><th class="num">Qty</th><th class="num">Price</th>'
            + '<th>Substitution (original to substituted)</th><th>Approval</th><th>Re-import change</th></tr></thead><tbody>' + rows + '</tbody></table></div>'
            + '<div class="rv-m-summary"><span>' + esc(storeName(data.store)) + ', order ' + esc(data.order_ref || '') + '</span></div>'
            + '<div class="rv-mcards">' + cards + '</div>'
            + '<div class="rv-body"><div class="rv-between"><b>Dry-run summary</b><span class="rv-muted">'
            + (data.updated ? 'This order was imported before' + (data.imported_at ? ', on ' + esc(stampLabel(data.imported_at)) : '') + '.' : 'This order is new.') + '</span></div>'
            + '<div class="rv-summary"><div class="rv-stat ok"><small>New lines</small><b>' + (changes.new || 0) + '</b></div>'
            + '<div class="rv-stat warn"><small>Changed lines</small><b>' + (changes.changed || 0) + '</b></div>'
            + '<div class="rv-stat bad"><small>Dropped lines</small><b>' + (changes.dropped || 0) + '</b></div>'
            + '<div class="rv-stat"><small>Unchanged</small><b>' + (changes.unchanged || 0) + '</b></div></div>'
            + ((changes.dropped_names || []).length ? '<div class="rv-muted">Dropped: ' + esc(changes.dropped_names.join(', ')) + '. Declined substitutions are not added to the pantry.</div>' : '<div class="rv-muted">Declined substitutions are not added to the pantry.</div>')
            + '</div><div class="rv-foot"><span class="rv-muted">Dry run only. Nothing has been saved.</span><span class="rv-spacer"></span>'
            + '<button type="button" class="g-btn" id="import-cancel">Cancel</button>'
            + '<button type="button" class="g-btn primary" id="import-apply">' + icon('check') + ' ' + esc(action) + '</button></div>';
        const review = document.getElementById('import-review-salt');
        if (review) {
            review.onclick = function () {
                const row = document.getElementById('salt-line') || document.getElementById('salt-line-m');
                if (row) row.scrollIntoView({ block: 'center' });
            };
        }
        document.getElementById('import-cancel').addEventListener('click', function () {
            document.getElementById('import-grid').classList.remove('is-parsed');
            document.getElementById('import-msrc').innerHTML = '';
            document.getElementById('import-preview').innerHTML = '<div class="g-panel-head">' + icon('list-checks')
                + '<h2 class="g-panel-title">Preview</h2><span class="sub">Parse an order to see the lines.</span></div><div class="rv-empty">Nothing parsed yet.</div>';
        });
        document.getElementById('import-apply').addEventListener('click', function () {
            api.post('/pantry/import-order', payload(false)).then(function () {
                location.href = '/pantry?view=orders';
            }).catch(showError);
        });
    }

    const filters = { store: '', days: '90' };
    let knownStores = [];

    function ordersScreen() {
        body.innerHTML = '<div class="rv-head"><div><h1 class="g-page-title">Grocery orders</h1>'
            + '<p class="g-page-sub">Imported orders by store and date, with substitutions and approval status.</p></div>'
            + '<div class="rv-head-actions"><a class="g-btn primary" href="/pantry?view=import">' + icon('upload') + ' Import order</a></div></div>'
            + '<div class="rv-msrc" id="orders-msrc"></div>'
            + '<div class="rv-grid rv-orders"><section class="g-panel"><div class="g-panel-head">' + icon('history')
            + '<h2 class="g-panel-title">Orders</h2><span class="sub" id="orders-count"></span>'
            + '<div class="rv-head-filters d-only"><div class="rv-seg" id="orders-store"></div><div class="rv-seg" id="orders-days"></div></div></div>'
            + '<div id="orders-list"><p class="rv-empty">Loading orders.</p></div></section>'
            + '<div class="rv-stack rv-side"><section class="g-panel"><div class="g-panel-head">' + icon('chart-column')
            + '<h2 class="g-panel-title" id="orders-window-title">Last 90 days</h2></div><div class="rv-body" id="orders-summary"></div></section>'
            + '<section class="g-panel"><div class="g-panel-head">' + icon('triangle-alert')
            + '<h2 class="g-panel-title">Substitutions to check</h2><span class="sub">Salt or unknown approval</span></div>'
            + '<div id="orders-check"></div></section></div></div>';
        loadOrders();
    }

    function loadOrders(background) {
        const q = [];
        if (filters.store) q.push('store=' + encodeURIComponent(filters.store));
        if (filters.days !== 'all') q.push('days=' + encodeURIComponent(filters.days));
        const all = api.get('/pantry/orders' + (filters.days !== 'all' ? '?days=' + encodeURIComponent(filters.days) : ''));
        const shown = api.get('/pantry/orders' + (q.length ? '?' + q.join('&') : ''));
        Promise.all([all, shown]).then(function (pair) {
            if (!background) clearError();
            knownStores = [];
            (pair[0].orders || []).forEach(function (order) {
                const name = storeName(order.store);
                if (knownStores.indexOf(name) === -1) knownStores.push(name);
            });
            paintOrders(pair[1]);
        }).catch(showError);
    }

    function paintOrders(data) {
        const orders = data.orders || [];
        const storeButtons = '<button type="button" data-store="" class="' + (filters.store === '' ? 'on' : '') + '">All stores</button>'
            + knownStores.map((store) => '<button type="button" data-store="' + esc(store) + '" class="' + (filters.store === store ? 'on' : '') + '">' + esc(store) + '</button>').join('');
        const dayButtons = [['30', '30 days'], ['90', '90 days'], ['all', 'All']].map(function (pair) {
            return '<button type="button" data-days="' + pair[0] + '" class="' + (filters.days === pair[0] ? 'on' : '') + '">' + pair[1] + '</button>';
        }).join('');
        document.getElementById('orders-store').innerHTML = storeButtons;
        document.getElementById('orders-days').innerHTML = dayButtons;
        document.getElementById('orders-count').textContent = Review.count(orders.length, 'order') + ', newest first';
        let salt = 0;
        orders.forEach(function (order) {
            (order.lines || []).forEach(function (line) { if (line.salt_differs) salt += 1; });
        });
        document.getElementById('orders-msrc').innerHTML = '<div class="rv-seg" id="orders-store-m">' + storeButtons + '</div>'
            + '<div class="rv-seg" id="orders-days-m">' + dayButtons + '</div>'
            + (salt ? '<span class="g-chip warn">' + Review.count(salt, 'salt change') + '</span>' : '');
        if (!orders.length) {
            document.getElementById('orders-list').innerHTML = '<p class="rv-empty">No imported orders in this range.</p>';
            document.getElementById('orders-summary').innerHTML = '<p class="rv-empty">Nothing to summarize.</p>';
            document.getElementById('orders-check').innerHTML = '<p class="rv-empty">No substitutions to check.</p>';
            bindOrders();
            return;
        }
        document.getElementById('orders-list').innerHTML = orders.map(orderBlock).join('');
        paintSummary(orders);
        bindOrders();
    }

    function orderBlock(order, index) {
        const lines = order.lines || [];
        const subs = lines.filter((line) => line.substituted).length;
        const salt = lines.some((line) => line.salt_differs);
        const total = lines.reduce((sum, line) => sum + (Number(line.unit_price) || 0) * (Number(line.quantity) || 0), 0);
        const key = String(order.id);
        const open = openOrders[key] || (index === 0 && openOrders[key] !== false) ? ' open' : '';
        return '<div class="rv-order' + open + '" data-order="' + index + '" data-id="' + key + '"><button type="button" class="rv-order-head" data-toggle="' + index + '">'
            + icon('chevron-right').replace('g-ic', 'g-ic chev')
            + '<span class="rv-order-id"><span class="rv-store"><i></i>' + esc(storeName(order.store)) + '</span>'
            + '<span class="rv-item">' + esc(order.order_ref) + '</span></span>'
            + '<span class="d-only rv-2">' + esc(dayLabel(order.purchased_at)) + '</span>'
            + '<span class="d-only">' + Review.count(lines.length, 'line') + '</span>'
            + '<span class="d-only">' + (subs ? '<span class="rv-chips"><span class="g-chip warn">' + subs + ' subs</span>' + (salt ? '<span class="g-chip warn">Salt differs</span>' : '') + '</span>' : '<span class="rv-muted">None</span>') + '</span>'
            + '<span class="num d-only">' + esc(Review.money(total)) + '</span>'
            + '<span class="d-only"><span class="g-chip ' + (order.updated_at !== order.created_at ? 'ok' : 'neutral rv-plain') + '">'
            + (order.updated_at !== order.created_at ? 'Updated' : 'Imported') + '</span></span>'
            + '<span class="m-only">' + esc(Review.money(total)) + '<br><span class="rv-muted">' + Review.count(lines.length, 'line') + ', ' + Review.count(subs, 'sub') + '</span>'
            + (salt ? '<br><span class="g-chip warn">Salt differs</span>' : '') + '</span>'
            + '</button>'
            + orderLines(order)
            + '</div>';
    }

    function orderLines(order) {
        const lines = order.lines || [];
        const rows = lines.map(function (line) {
            const pantry = line.declined || line.added === false ? '<span class="g-chip neutral rv-plain">Not added</span>' : '<span class="rv-2">In pantry</span>';
            return lineRow(line, '<td>' + pantry + '</td>');
        }).join('');
        const updated = order.updated_at !== order.created_at
            ? ' Updated ' + stampLabel(order.updated_at) + ' from a re-import of the same order number.'
            : '';
        return '<div class="rv-order-lines"><div class="rv-between rv-lines-bar"><span class="rv-muted">Imported ' + esc(stampLabel(order.created_at)) + '.' + esc(updated) + '</span>'
            + '<span class="rv-chips"><a class="g-btn" href="/pantry?view=import">' + icon('refresh-cw') + ' Re-import</a>'
            + '<a class="g-btn" href="/pantry">' + icon('shopping-basket') + ' Open in pantry</a></span></div>'
            + '<table class="rv-table rv-desk"><thead><tr><th>Item</th><th class="num">Qty</th><th class="num">Price</th><th>Substitution (original to substituted)</th><th>Approval</th><th>Pantry</th></tr></thead><tbody>'
            + rows + '</tbody></table><div class="rv-mcards">' + lines.map(lineCard).join('') + '</div></div>';
    }

    function paintSummary(orders) {
        let lines = 0, subs = 0, unknown = 0, declined = 0, salt = 0, spent = 0;
        const check = [];
        orders.forEach(function (order) {
            (order.lines || []).forEach(function (line) {
                lines += 1;
                spent += (Number(line.unit_price) || 0) * (Number(line.quantity) || 0);
                if (line.substituted) subs += 1;
                if (line.substituted && line.approved === null) unknown += 1;
                if (line.declined) declined += 1;
                if (line.salt_differs) salt += 1;
                if (line.salt_differs || (line.substituted && line.approved === null)) {
                    check.push({ order: order, line: line });
                }
            });
        });
        check.sort((a, b) => Number(b.line.salt_differs) - Number(a.line.salt_differs));
        document.getElementById('orders-window-title').textContent = filters.days === 'all' ? 'All orders' : 'Last ' + filters.days + ' days';
        document.getElementById('orders-summary').innerHTML = '<div class="rv-summary rv-summary-2">'
            + '<div class="rv-stat"><small>Orders</small><b>' + orders.length + '</b></div>'
            + '<div class="rv-stat"><small>Lines</small><b>' + lines + '</b></div>'
            + '<div class="rv-stat"><small>Substitutions</small><b>' + subs + '</b></div>'
            + '<div class="rv-stat warn"><small>Approval unknown</small><b>' + unknown + '</b></div></div>'
            + '<div class="rv-kv"><span>Approved substitutions</span><b>' + (subs - unknown - declined) + '</b></div>'
            + '<div class="rv-kv"><span>Declined substitutions</span><b>' + declined + '</b></div>'
            + '<div class="rv-kv"><span>Salt differs from original</span><b>' + salt + '</b></div>'
            + '<div class="rv-kv"><span>Spent</span><b>' + esc(Review.money(spent)) + '</b></div>';
        document.getElementById('orders-check').innerHTML = check.length
            ? check.map(function (row) {
                return '<div class="g-row warn">' + icon('triangle-alert') + '<div><b>' + esc(row.line.name) + '</b><small>'
                    + esc(storeName(row.order.store)) + ', ' + esc(dayLabel(row.order.purchased_at)) + '. Ordered ' + esc(row.line.original_name) + '.</small></div>'
                    + '<span class="end"><span class="g-chip warn">' + (row.line.salt_differs ? 'Salt differs' : 'Unknown') + '</span></span></div>';
            }).join('')
            : '<p class="rv-empty">No substitutions to check.</p>';
    }

    function bindOrders() {
        function onStore(event) {
            const button = event.target.closest('button[data-store]');
            if (!button) return;
            filters.store = button.dataset.store;
            loadOrders();
        }
        function onDays(event) {
            const button = event.target.closest('button[data-days]');
            if (!button) return;
            filters.days = button.dataset.days;
            loadOrders();
        }
        document.getElementById('orders-store').onclick = onStore;
        document.getElementById('orders-days').onclick = onDays;
        const storeM = document.getElementById('orders-store-m');
        const daysM = document.getElementById('orders-days-m');
        if (storeM) storeM.onclick = onStore;
        if (daysM) daysM.onclick = onDays;
        document.getElementById('orders-list').onclick = function (event) {
            const toggle = event.target.closest('[data-toggle]');
            if (!toggle) return;
            const block = toggle.closest('.rv-order');
            block.classList.toggle('open');
            if (block.dataset.id) openOrders[block.dataset.id] = block.classList.contains('open');
        };
    }

    function refreshPantry() {
        if (view !== 'orders') return;
        loadOrders(true);
    }
    let pantryTimer = null;
    function refreshPantrySoon() {
        clearTimeout(pantryTimer);
        pantryTimer = setTimeout(refreshPantry, 250);
    }
    window.addEventListener('lifedash:poll', refreshPantrySoon);
    window.addEventListener('lifedash:event', function (event) {
        const table = event.detail && event.detail.table;
        if (table === 'pantry_orders' || table === 'pantry_order_lines' || table === 'pantry_lots') refreshPantrySoon();
    });

    if (view === 'import') importScreen();
    else if (view === 'orders') ordersScreen();
})();
