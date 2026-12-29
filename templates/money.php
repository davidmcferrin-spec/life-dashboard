<?php
/**
 * Accounts, transactions, and the weekly review.
 *
 * @var array<string, mixed> $user
 * @var string $assetVer
 */

$pageTitle = 'Money';
$moneyView = (string) ($_GET['view'] ?? 'overview');
if (!in_array($moneyView, ['overview', 'transactions', 'bills', 'setup'], true)) {
    $moneyView = 'overview';
}

$finIcon = static function (string $name): void {
    $path = __DIR__ . '/../public/assets/vendor/lucide/' . $name . '.svg';
    if (is_file($path)) {
        readfile($path);
    }
};
?>
<?php require __DIR__ . '/partials/head.php'; ?>
<body class="page glass-shell min-h-screen">
<?php require __DIR__ . '/partials/app-shell-open.php'; ?>

<main class="fin-page">
    <template id="fin-icon-wallet"><?php $finIcon('wallet-cards'); ?></template>
    <template id="fin-icon-funnel"><?php $finIcon('funnel'); ?></template>
    <template id="fin-icon-ellipsis"><?php $finIcon('ellipsis'); ?></template>

    <header class="g-page-head">
        <div>
            <h1 class="g-page-title">Money</h1>
        </div>
        <div class="g-head-actions">
            <nav class="g-seg" id="money-tabs" aria-label="Money sections">
                <?php foreach (['overview' => 'Overview', 'transactions' => 'Transactions', 'bills' => 'Bills and debt'] as $key => $label): ?>
                <a href="/money<?= $key === 'overview' ? '' : '?view=' . $key ?>" data-tab="<?= e($key) ?>" class="<?= $moneyView === $key ? 'on' : '' ?>"<?= $moneyView === $key ? ' aria-current="page"' : '' ?>><?= e($label) ?></a>
                <?php endforeach; ?>
                <a href="/investing">Investing</a>
                <a href="/money?view=setup" data-tab="setup" class="<?= $moneyView === 'setup' ? 'on' : '' ?>"<?= $moneyView === 'setup' ? ' aria-current="page"' : '' ?>>Setup</a>
            </nav>
            <details class="g-menu">
                <summary class="btn-primary"><span class="fin-upload-icon" aria-hidden="true"><?php $finIcon('plus'); ?></span>Add</summary>
                <div class="g-menu-list">
                    <button type="button" data-open-bill>Bill</button>
                    <button type="button" data-open-envelope>Envelope</button>
                    <button type="button" id="money-account-open">Account</button>
                    <button type="button" data-modal-open="money-inflow-modal">Money coming in</button>
                    <button type="button" data-modal-open="money-pot-modal">FSA or HSA</button>
                </div>
            </details>
        </div>
    </header>

    <div id="money-account-modal" class="app-modal hidden" role="dialog" aria-modal="true" aria-labelledby="money-account-title">
        <div class="app-modal-backdrop" data-close aria-hidden="true"></div>
        <div class="app-modal-panel surface">
            <div class="fin-modal-head">
                <h2 id="money-account-title" class="fin-modal-title">Add account</h2>
                <button type="button" class="app-modal-close" data-close aria-label="Close"><?php $finIcon('x'); ?></button>
            </div>
            <form id="money-account" class="space-y-3">
                <label class="block ld-field"><span>Name</span><input name="name" class="input w-full" required maxlength="80"></label>
                <label class="block ld-field"><span>Kind</span>
                    <select name="kind" class="input w-full">
                        <option value="checking">Checking</option>
                        <option value="savings">Savings</option>
                        <option value="credit">Credit</option>
                        <option value="cash">Cash</option>
                        <option value="investment">Investment</option>
                        <option value="other">Other</option>
                    </select>
                </label>
                <label class="block ld-field"><span>Balance</span><input name="balance" type="number" step="0.01" class="input w-full" value="0"></label>
                <label class="block ld-field"><span>Last 4</span><input name="last4" class="input w-full" inputmode="numeric" maxlength="8" autocomplete="off" placeholder="Optional"></label>
                <p id="money-account-error" class="ld-field-error hidden" role="alert"></p>
                <div class="fin-modal-actions">
                    <button type="submit" class="btn-primary">Add account</button>
                    <button type="button" class="btn" data-close>Cancel</button>
                </div>
            </form>
        </div>
    </div>

    <div id="money-edit-modal" class="app-modal hidden" role="dialog" aria-modal="true" aria-labelledby="money-edit-title">
        <div class="app-modal-backdrop" data-close aria-hidden="true"></div>
        <div class="app-modal-panel surface">
            <div class="fin-modal-head">
                <h2 id="money-edit-title" class="fin-modal-title">Edit balance</h2>
                <button type="button" class="app-modal-close" data-close aria-label="Close"><?php $finIcon('x'); ?></button>
            </div>
            <form id="money-edit" class="space-y-3">
                <input type="hidden" name="id" id="money-edit-id" value="">
                <label class="block ld-field"><span>Balance</span><input id="money-edit-balance" name="balance" type="number" step="0.01" class="input w-full"></label>
                <p id="money-edit-error" class="ld-field-error hidden" role="alert"></p>
                <div class="fin-modal-actions">
                    <button type="submit" class="btn-primary">Save</button>
                    <button type="button" class="btn" data-close>Cancel</button>
                </div>
            </form>
        </div>
    </div>

    <div class="g-view g-cols" data-view="overview"<?= $moneyView === 'overview' ? '' : ' hidden' ?>>
        <section class="g-panel" aria-labelledby="money-safe-title">
            <div class="g-panel-head"><h2 class="g-panel-title" id="money-safe-title">Safe to spend</h2></div>
            <div class="g-panel-body" id="money-safe" aria-live="polite"><p class="g-empty">Loading…</p></div>
        </section>
        <section class="g-panel" aria-labelledby="money-limits-title">
            <div class="g-panel-head"><h2 class="g-panel-title" id="money-limits-title">This week’s limits</h2><button type="button" class="g-head-link g-linkbtn" id="money-limits-edit">Change</button></div>
            <div class="g-panel-body" id="money-limits"><p class="g-empty">Loading…</p></div>
        </section>
        <section class="g-panel" aria-labelledby="money-due-title">
            <div class="g-panel-head"><h2 class="g-panel-title" id="money-due-title">Bills before payday</h2><a class="g-head-link" href="/money?view=bills" data-tab="bills">All bills</a></div>
            <div class="g-home-list" id="money-due"><p class="g-empty">Loading…</p></div>
        </section>
        <section class="g-panel" aria-labelledby="money-latest-title">
            <div class="g-panel-head"><h2 class="g-panel-title" id="money-latest-title">Latest transactions</h2><a class="g-head-link" href="/money?view=transactions" data-tab="transactions">See all</a></div>
            <div class="g-home-list" id="money-latest"><p class="g-empty">Loading…</p></div>
        </section>
        <section class="fin-card" aria-labelledby="money-accounts-title">
            <header class="fin-card-head">
                <div class="fin-card-title">
                    <span class="fin-icon" aria-hidden="true"><?php $finIcon('wallet-cards'); ?></span>
                    <div>
                        <h2 id="money-accounts-title">Accounts</h2>
                    </div>
                </div>
                <button type="button" class="btn" id="money-refresh">Refresh</button>
            </header>
            <p id="money-refresh-status" class="fin-status" role="status"></p>
            <div id="money-accounts"></div>
        </section>
    <section class="fin-card" id="money-ledger" aria-labelledby="money-ledger-title">
        <header class="fin-card-head">
            <div class="fin-card-title">
                <div>
                    <h2 id="money-ledger-title">Where you stand</h2>
                </div>
            </div>
        </header>
        <div id="money-ledger-body" aria-live="polite"></div>
    </section>
    </div>

    <div class="g-view" data-view="transactions"<?= $moneyView === 'transactions' ? '' : ' hidden' ?>>
        <div id="money-stats" class="fin-stats" aria-live="polite"></div>
        <section class="fin-card" aria-labelledby="money-chart-title">
            <header class="fin-card-head">
                <div class="fin-card-title">
                    <span class="fin-icon" aria-hidden="true"><?php $finIcon('chart-column'); ?></span>
                    <div>
                        <h2 id="money-chart-title">Cash flow</h2>
                    </div>
                </div>
            </header>
            <div id="money-chart" class="fin-chart"></div>
        </section>
    <section class="fin-card" aria-labelledby="money-tx-title">
        <header class="fin-card-head">
            <div class="fin-card-title">
                <span class="fin-icon" aria-hidden="true"><?php $finIcon('list-filter'); ?></span>
                <div>
                    <h2 id="money-tx-title">Transactions</h2>
                </div>
            </div>
            <div class="fin-table-actions">
                <button type="button" id="money-replaced" class="btn" aria-pressed="false">Show replaced</button>
                <button type="button" id="money-filter" class="btn fin-filter" aria-expanded="false" aria-controls="money-filter-input">
                    <span class="fin-filter-icon" aria-hidden="true"><?php $finIcon('funnel'); ?></span>
                    Filter
                </button>
                <button type="button" id="money-review" class="btn">Write weekly review to the vault</button>
            </div>
        </header>
        <div class="fin-filter-row" id="money-filter-row" hidden>
            <input id="money-filter-input" class="input fin-filter-input" type="search" placeholder="Date, merchant, or category" aria-label="Filter transactions">
        </div>
        <p class="fin-note">A pending charge that the bank later posts stays stored and is hidden here. Show replaced lists it. It is left out of totals.</p>
        <div id="money-tx"></div>
    </section>
    </div>

    <div class="g-view" data-view="bills"<?= $moneyView === 'bills' ? '' : ' hidden' ?>>
    <section class="fin-card" aria-labelledby="money-bills-title">
        <header class="fin-card-head">
            <div class="fin-card-title">
                <span class="fin-icon" aria-hidden="true"><?php $finIcon('landmark'); ?></span>
                <div>
                    <h2 id="money-bills-title">Bills and autopays</h2>
                </div>
            </div>
            <button type="button" class="btn-primary" data-open-bill>Add bill</button>
        </header>
        <p class="fin-note">Grouped by the account that pays them. A bill linked to a debt is this cycle’s payment. The balance stays on the snowball.</p>
        <div id="money-bills" aria-live="polite"></div>
    </section>
    <section class="fin-card" aria-labelledby="money-pressure-title">
        <header class="fin-card-head">
            <div class="fin-card-title">
                <span class="fin-icon" aria-hidden="true"><?php $finIcon('calendar-days'); ?></span>
                <div>
                    <h2 id="money-pressure-title">How the payday number is made</h2>
                </div>
            </div>
            <button type="button" class="btn" data-open-payday>Payday settings</button>
        </header>
        <div id="money-pressure" aria-live="polite"></div>
    </section>
    <section class="fin-card" aria-labelledby="money-envelopes-title">
        <header class="fin-card-head">
            <div class="fin-card-title">
                <span class="fin-icon" aria-hidden="true"><?php $finIcon('piggy-bank'); ?></span>
                <div>
                    <h2 id="money-envelopes-title">Envelopes</h2>
                </div>
            </div>
            <button type="button" class="btn-primary" data-open-envelope>Add envelope</button>
        </header>
        <p class="fin-note">Link a real account, such as an X Money bucket, when the money is there. Weekly food stays a weekly cap.</p>
        <div id="money-proposal"></div>
        <div id="money-envelopes" aria-live="polite"></div>
    </section>
    <section class="fin-card" aria-labelledby="money-snowball-title">
        <header class="fin-card-head">
            <div class="fin-card-title">
                <span class="fin-icon" aria-hidden="true"><?php $finIcon('landmark'); ?></span>
                <div>
                    <h2 id="money-snowball-title">Debt snowball</h2>
                </div>
            </div>
        </header>
        <p class="fin-note">Balances, APR, and payoff order. This list is not bills and not envelopes.</p>
        <div id="money-snowball" aria-live="polite"></div>
    </section>
    <section class="fin-card" aria-labelledby="money-inflows-title">
        <header class="fin-card-head">
            <div class="fin-card-title">
                <div>
                    <h2 id="money-inflows-title">Money coming in</h2>
                </div>
            </div>
            <button type="button" class="btn" data-modal-open="money-inflow-modal">Add inflow</button>
        </header>
        <div id="money-inflows" aria-live="polite"></div>
    </section>
    <section class="fin-card" aria-labelledby="money-pots-title">
        <header class="fin-card-head">
            <div class="fin-card-title">
                <div>
                    <h2 id="money-pots-title">Benefit pots</h2>
                </div>
            </div>
            <button type="button" class="btn" data-modal-open="money-pot-modal">Add pot</button>
        </header>
        <div id="money-pots" aria-live="polite"></div>
    </section>
    </div>

    <div class="g-view" data-view="setup"<?= $moneyView === 'setup' ? '' : ' hidden' ?>>
    <section class="fin-card" id="money-plaid" aria-labelledby="money-plaid-title">
        <header class="fin-card-head">
            <div class="fin-card-title">
                <div>
                    <h2 id="money-plaid-title">Bank connection</h2>
                </div>
            </div>
            <button type="button" class="btn" id="money-plaid-link" hidden>Link a bank</button>
        </header>
        <p class="fin-note">The client id and secret are stored encrypted. Leave a field blank to keep the saved value. Link, then map each bank account. Refresh reads the balance after that.</p>
        <form id="money-plaid-settings" class="space-y-3">
            <?php
            $secretId = 'plaid-client-id';
            $secretName = 'client_id';
            $secretLabel = 'Client id';
            $secretHint = '';
            $secretValue = '';
            $secretPlaceholder = '';
            $secretAutocomplete = 'off';
            $secretHidden = false;
            require __DIR__ . '/partials/secret-field.php';
            $secretId = 'plaid-secret';
            $secretName = 'secret';
            $secretLabel = 'Secret';
            $secretHint = '';
            $secretValue = '';
            $secretPlaceholder = '';
            $secretAutocomplete = 'new-password';
            $secretHidden = false;
            require __DIR__ . '/partials/secret-field.php';
            ?>
            <label class="block ld-field"><span>Environment</span>
                <select name="environment" class="input w-full">
                    <option value="sandbox">Sandbox</option>
                    <option value="development">Development</option>
                    <option value="production">Production</option>
                </select>
            </label>
            <button type="submit" class="btn">Save Plaid keys</button>
            <p id="money-plaid-settings-error" class="ld-field-error hidden" role="alert"></p>
        </form>
        <div id="money-plaid-items" aria-live="polite"></div>
    </section>
    <section class="fin-card" aria-labelledby="money-import-title">
        <header class="fin-card-head">
            <div class="fin-card-title">
                <div>
                    <h2 id="money-import-title">Import</h2>
                </div>
            </div>
        </header>
        <p class="fin-note">Columns: Date, Amount, Merchant, Category, Account.</p>
        <div class="fin-tools">
            <label class="btn fin-upload">
                <span class="fin-upload-icon" aria-hidden="true"><?php $finIcon('upload'); ?></span>
                Import CSV
                <input id="money-csv" class="fin-file" type="file" accept=".csv,text/csv">
            </label>
        </div>
        <p id="money-import-status" class="fin-status" role="status"></p>
    </section>
    </div>
    <?php $modalId = 'money-pot-modal'; $modalTitle = 'Add a benefit pot'; require __DIR__ . '/partials/modal-open.php'; ?>
        <form id="money-pot-form" class="g-form">
            <label>Kind
                <select name="kind" class="input">
                    <option value="fsa">FSA</option>
                    <option value="hsa">HSA</option>
                </select>
            </label>
            <label>Name<input name="name" class="input" maxlength="80" required></label>
            <label>Balance<input name="balance" type="number" min="0" step="0.01" class="input" value="0"></label>
            <label>Plan year<input name="plan_year" type="number" min="2000" max="2100" class="input" required></label>
            <label>Deadline<input name="deadline" type="date" class="input"></label>
            <label>Use it or lose it<input name="use_it_or_lose_it" type="number" min="0" step="0.01" class="input"></label>
            <p id="money-pot-error" class="ld-field-error hidden" role="alert"></p>
            <div class="g-form-actions"><button type="button" class="btn" data-close>Cancel</button><button type="submit" class="btn-primary">Add pot</button></div>
        </form>
    <?php require __DIR__ . '/partials/modal-close.php'; ?>
    <?php $modalId = 'money-inflow-modal'; $modalTitle = 'Add money coming in'; require __DIR__ . '/partials/modal-open.php'; ?>
        <form id="money-inflow-form" class="g-form">
            <label>Kind
                <select name="kind" class="input">
                    <option value="reimbursement">Reimbursement</option>
                    <option value="paycheck">Paycheck</option>
                    <option value="refund">Refund</option>
                    <option value="other">Other</option>
                </select>
            </label>
            <label>Source<input name="source" class="input" maxlength="160" required></label>
            <label>Amount<input name="amount" type="number" min="0" step="0.01" class="input" required></label>
            <label>Expected<input name="expected_on" type="date" class="input" required></label>
            <p id="money-inflow-error" class="ld-field-error hidden" role="alert"></p>
            <div class="g-form-actions"><button type="button" class="btn" data-close>Cancel</button><button type="submit" class="btn-primary">Add inflow</button></div>
        </form>
    <?php require __DIR__ . '/partials/modal-close.php'; ?>

    <div id="money-bill-modal" class="app-modal hidden" role="dialog" aria-modal="true" aria-labelledby="money-bill-title">
        <div class="app-modal-backdrop" data-close aria-hidden="true"></div>
        <div class="app-modal-panel surface">
            <div class="fin-modal-head">
                <h2 id="money-bill-title" class="fin-modal-title">Add bill</h2>
                <button type="button" class="app-modal-close" data-close aria-label="Close"><?php $finIcon('x'); ?></button>
            </div>
            <form id="money-bill-form" class="space-y-3 fin-modal-scroll">
                <input type="hidden" name="id" value="">
                <label class="block ld-field"><span>Name</span><input name="name" class="input w-full" required maxlength="80"></label>
                <label class="block ld-field"><span>Amount</span><input name="amount" type="number" step="0.01" min="0" class="input w-full" value="0"></label>
                <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="estimated"> Estimated</label>
                <label class="block ld-field"><span>Cadence</span>
                    <select name="cadence" class="input w-full">
                        <option value="monthly">Monthly</option>
                        <option value="biweekly">Biweekly</option>
                        <option value="yearly">Yearly</option>
                    </select>
                </label>
                <label class="block ld-field" data-bill-field="due_day"><span>Due day</span><input name="due_day" type="number" min="1" max="31" class="input w-full"></label>
                <label class="block ld-field" data-bill-field="due_month"><span>Due month</span><input name="due_month" type="number" min="1" max="12" class="input w-full"></label>
                <label class="block ld-field" data-bill-field="anchor_on"><span>Known due date</span><input name="anchor_on" type="date" class="input w-full"></label>
                <label class="block ld-field"><span>Pay from account</span><select name="pay_from_account_id" class="input w-full"></select></label>
                <label class="block ld-field"><span>Pay-from label</span><input name="pay_from_label" class="input w-full" maxlength="80" placeholder="Used when no account is linked"></label>
                <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="autopay"> Autopay</label>
                <label class="block ld-field"><span>Linked debt</span><select name="debt_id" class="input w-full"></select></label>
                <label class="block ld-field"><span>Statement minimum</span><input name="statement_min" type="number" step="0.01" min="0" class="input w-full" placeholder="Optional"></label>
                <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="default_notice"> Default notice</label>
                <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="cancelled_charging"> Cancelled subscription charged again</label>
                <label class="block ld-field"><span>Notes</span><textarea name="notes" class="input w-full" rows="2" maxlength="2000"></textarea></label>
                <div id="money-bill-history" class="fin-note"></div>
                <p id="money-bill-error" class="ld-field-error hidden" role="alert"></p>
                <div class="fin-modal-actions">
                    <button type="submit" class="btn-primary">Save bill</button>
                    <button type="button" class="btn" id="money-bill-archive" hidden>Archive</button>
                    <button type="button" class="btn" data-close>Cancel</button>
                </div>
            </form>
            <p class="fin-note">Saving records the bill. Mark paid on the list records the cycle and does not move money.</p>
        </div>
    </div>

    <div id="money-paid-modal" class="app-modal hidden" role="dialog" aria-modal="true" aria-labelledby="money-paid-title">
        <div class="app-modal-backdrop" data-close aria-hidden="true"></div>
        <div class="app-modal-panel surface">
            <div class="fin-modal-head">
                <h2 id="money-paid-title" class="fin-modal-title">Bill paid</h2>
                <button type="button" class="app-modal-close" data-close aria-label="Close"><?php $finIcon('x'); ?></button>
            </div>
            <form id="money-paid-form" class="space-y-3">
                <input type="hidden" name="bill_id" value="">
                <input type="hidden" name="cycle_due_on" value="">
                <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="paid" checked> Paid</label>
                <label class="block ld-field"><span>Paid date</span><input name="paid_on" type="date" class="input w-full"></label>
                <label class="block ld-field"><span>Transaction id</span><input name="transaction_id" type="number" min="1" class="input w-full" placeholder="Optional"></label>
                <p id="money-paid-error" class="ld-field-error hidden" role="alert"></p>
                <div class="fin-modal-actions">
                    <button type="submit" class="btn-primary">Save confirmation</button>
                    <button type="button" class="btn" data-close>Cancel</button>
                </div>
            </form>
            <p class="fin-note">This records the confirmation. It does not pay the bill or move money.</p>
        </div>
    </div>

    <div id="money-envelope-modal" class="app-modal hidden" role="dialog" aria-modal="true" aria-labelledby="money-envelope-title">
        <div class="app-modal-backdrop" data-close aria-hidden="true"></div>
        <div class="app-modal-panel surface">
            <div class="fin-modal-head">
                <h2 id="money-envelope-title" class="fin-modal-title">Add envelope</h2>
                <button type="button" class="app-modal-close" data-close aria-label="Close"><?php $finIcon('x'); ?></button>
            </div>
            <form id="money-envelope-form" class="space-y-3">
                <input type="hidden" name="id" value="">
                <label class="block ld-field"><span>Name</span><input name="name" class="input w-full" required maxlength="80"></label>
                <label class="block ld-field"><span>Job</span>
                    <select name="job_type" class="input w-full">
                        <option value="sinking">Sinking fund</option>
                        <option value="buffer">Buffer</option>
                        <option value="gifts">Christmas gifts</option>
                        <option value="trip">Trip</option>
                        <option value="escrow">Escrow</option>
                        <option value="deep_clean">Deep clean</option>
                        <option value="other">Other</option>
                    </select>
                </label>
                <label class="block ld-field"><span>Target</span><input name="target_amount" type="number" step="0.01" min="0" class="input w-full" value="0"></label>
                <label class="block ld-field"><span>Manual funded</span><input name="funded_amount" type="number" step="0.01" min="0" class="input w-full" value="0"></label>
                <label class="block ld-field"><span>Target date</span><input name="target_on" type="date" class="input w-full"></label>
                <label class="block ld-field"><span>Linked account</span><select name="account_id" class="input w-full"></select></label>
                <label class="block ld-field"><span>Notes</span><textarea name="notes" class="input w-full" rows="2" maxlength="2000"></textarea></label>
                <p class="fin-note">A linked account balance is what this page shows. Saving does not transfer money.</p>
                <p id="money-envelope-error" class="ld-field-error hidden" role="alert"></p>
                <div class="fin-modal-actions">
                    <button type="submit" class="btn-primary">Save envelope</button>
                    <button type="button" class="btn" id="money-envelope-archive" hidden>Archive</button>
                    <button type="button" class="btn" data-close>Cancel</button>
                </div>
            </form>
        </div>
    </div>

    <div id="money-payday-modal" class="app-modal hidden" role="dialog" aria-modal="true" aria-labelledby="money-payday-title">
        <div class="app-modal-backdrop" data-close aria-hidden="true"></div>
        <div class="app-modal-panel surface">
            <div class="fin-modal-head">
                <h2 id="money-payday-title" class="fin-modal-title">Payday</h2>
                <button type="button" class="app-modal-close" data-close aria-label="Close"><?php $finIcon('x'); ?></button>
            </div>
            <form id="money-payday-form" class="space-y-3">
                <label class="block ld-field"><span>Next payday</span><input name="next_on" type="date" class="input w-full"></label>
                <label class="block ld-field"><span>Cadence</span>
                    <select name="cadence" class="input w-full">
                        <option value="weekly">Weekly</option>
                        <option value="biweekly" selected>Biweekly</option>
                        <option value="monthly">Monthly</option>
                    </select>
                </label>
                <label class="block ld-field"><span>A known payday</span><input name="anchor_on" type="date" class="input w-full"></label>
                <label class="block ld-field"><span>Paycheck</span><input name="paycheck_amount" type="number" step="0.01" min="0" class="input w-full"></label>
                <label class="block ld-field"><span>Living float</span><input name="living_float" type="number" step="0.01" min="0" class="input w-full"></label>
                <p class="fin-note">Living float is a reserve on this check. Weekly food stays on its own cap and is not part of this number.</p>
                <p id="money-payday-error" class="ld-field-error hidden" role="alert"></p>
                <div class="fin-modal-actions">
                    <button type="submit" class="btn-primary">Save payday</button>
                    <button type="button" class="btn" data-close>Cancel</button>
                </div>
            </form>
        </div>
    </div>

    <div id="money-propose-modal" class="app-modal hidden" role="dialog" aria-modal="true" aria-labelledby="money-propose-title">
        <div class="app-modal-backdrop" data-close aria-hidden="true"></div>
        <div class="app-modal-panel surface">
            <div class="fin-modal-head">
                <h2 id="money-propose-title" class="fin-modal-title">Propose assignment</h2>
                <button type="button" class="app-modal-close" data-close aria-label="Close"><?php $finIcon('x'); ?></button>
            </div>
            <form id="money-propose-form" class="space-y-3">
                <input type="hidden" name="envelope_id" value="">
                <p id="money-propose-name" class="fin-note"></p>
                <label class="block ld-field"><span>Amount</span><input name="amount" type="number" step="0.01" min="0.01" class="input w-full" required></label>
                <p class="fin-note">This returns a proposal. It does not move money.</p>
                <p id="money-propose-error" class="ld-field-error hidden" role="alert"></p>
                <div class="fin-modal-actions">
                    <button type="submit" class="btn-primary">Show proposal</button>
                    <button type="button" class="btn" data-close>Cancel</button>
                </div>
            </form>
        </div>
    </div>





</main>

<?php require __DIR__ . '/partials/app-shell-close.php'; ?>
<?php require __DIR__ . '/partials/appearance-scripts.php'; ?>
<script src="/assets/js/lifedash-api.js?v=<?= e($assetVer) ?>"></script>
<script src="/assets/js/fin-table.js?v=<?= e($assetVer) ?>"></script>
<script src="/assets/js/money-overview.js?v=<?= e($assetVer) ?>"></script>
<script src="/assets/js/settings-money.js?v=<?= e($assetVer) ?>"></script>
<script src="/assets/js/money-bills.js?v=<?= e($assetVer) ?>"></script>
<script src="/assets/js/money-ledger.js?v=<?= e($assetVer) ?>"></script>
<script src="/assets/js/money-plaid.js?v=<?= e($assetVer) ?>"></script>
</body>
</html>
