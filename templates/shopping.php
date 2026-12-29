<?php
/** @var array<string, mixed> $user */

use Dashboard\Shopping\ShoppingText;

$pageTitle = 'Shopping';
?>
<?php require __DIR__ . '/partials/head.php'; ?>
<body class="page glass-shell min-h-screen">
<?php require __DIR__ . '/partials/app-shell-open.php'; ?>
<main class="dash-main" id="shopping-app">
    <header class="g-page-head">
        <div><h1 class="g-page-title">Shopping</h1><p class="g-page-sub" id="shop-count">Loading…</p></div>
        <div class="g-head-actions"><button type="button" class="btn" data-modal-open="shop-new-list">New list</button></div>
    </header>
    <p id="shop-error" class="ld-error hidden" role="alert"></p>
    <div class="shop-bar">
        <nav class="g-seg shop-lists" id="shop-lists" aria-label="Lists"></nav>
        <details class="g-menu" id="shop-list-menu" hidden>
            <summary class="btn">List options</summary>
            <div class="g-menu-list">
                <button type="button" id="shop-rename">Rename list</button>
                <button type="button" id="shop-delete-list">Delete list</button>
            </div>
        </details>
    </div>
    <form id="shop-add" class="shop-add">
        <input class="input" name="text" maxlength="160" autocomplete="off" aria-label="Item to add" placeholder="Add an item, such as 2 lb chicken" required>
        <select class="input" name="list_id" aria-label="Add to list"></select>
        <button type="submit" class="btn-primary">Add</button>
    </form>
    <div id="shop-groups" class="shop-groups" aria-live="polite"></div>
    <details class="g-panel shop-fold" id="shop-later" hidden>
        <summary>Later <span></span></summary>
        <div class="g-home-list"></div>
    </details>
    <details class="g-panel shop-fold" id="shop-bought" hidden>
        <summary>Bought <span></span></summary>
        <div class="g-home-list"></div>
        <div class="shop-clear"><button type="button" class="btn" id="shop-clear">Clear bought items</button><small>Bought items also leave on their own after a day.</small></div>
    </details>

    <?php $modalId = 'shop-new-list'; $modalTitle = 'New list'; require __DIR__ . '/partials/modal-open.php'; ?>
        <form id="shop-list-form" class="g-form">
            <label class="full">Name<input class="input" name="name" maxlength="80" placeholder="Costco" required></label>
            <p class="g-form-error" role="alert" hidden></p>
            <div class="g-form-actions"><button type="button" class="btn" data-close>Cancel</button><button class="btn-primary" type="submit">Create list</button></div>
        </form>
    <?php require __DIR__ . '/partials/modal-close.php'; ?>

    <?php $modalId = 'shop-rename-list'; $modalTitle = 'Rename list'; require __DIR__ . '/partials/modal-open.php'; ?>
        <form id="shop-rename-form" class="g-form">
            <label class="full">Name<input class="input" name="name" maxlength="80" required></label>
            <p class="g-form-error" role="alert" hidden></p>
            <div class="g-form-actions"><button type="button" class="btn" data-close>Cancel</button><button class="btn-primary" type="submit">Save</button></div>
        </form>
    <?php require __DIR__ . '/partials/modal-close.php'; ?>

    <?php $modalId = 'shop-item'; $modalTitle = 'Edit item'; require __DIR__ . '/partials/modal-open.php'; ?>
        <form id="shop-item-form" class="g-form">
            <label class="full">Item<input class="input" name="name" maxlength="160" required></label>
            <label>Quantity<input class="input" name="quantity" type="number" min="0.001" max="9999" step="any" inputmode="decimal" required></label>
            <label>Unit<input class="input" name="unit" maxlength="16" placeholder="lb, bag, dozen"></label>
            <label>Aisle<select class="input" name="category"><?php foreach (ShoppingText::CATEGORIES as $category): ?><option><?= e($category) ?></option><?php endforeach; ?></select></label>
            <label>List<select class="input" name="list_id"></select></label>
            <label>Store<input class="input" name="store" maxlength="80"></label>
            <label>Needed by<input class="input" name="needed_by" type="date"></label>
            <label class="full">Notes<input class="input" name="notes" maxlength="500"></label>
            <label class="check full"><input type="checkbox" name="later"> Leave it for a later trip</label>
            <p class="g-form-error" role="alert" hidden></p>
            <div class="g-form-actions"><button type="button" class="btn-danger shop-remove" id="shop-remove">Remove</button><button type="button" class="btn" data-close>Cancel</button><button class="btn-primary" type="submit">Save</button></div>
        </form>
    <?php require __DIR__ . '/partials/modal-close.php'; ?>
</main>
<?php require __DIR__ . '/partials/app-shell-close.php'; ?>
<?php require __DIR__ . '/partials/appearance-scripts.php'; ?>
<script src="/assets/js/lifedash-api.js?v=<?= e($assetVer) ?>"></script>
<script src="/assets/js/lifedash-realtime.js?v=<?= e($assetVer) ?>"></script>
<script src="/assets/js/shopping.js?v=<?= e($assetVer) ?>"></script>
</body>
</html>
