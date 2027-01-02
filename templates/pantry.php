<?php
/**
 * Pantry inventory, scan, purge, catalog, recipes, meal builder, and weekday plan.
 *
 * @var array<string, mixed> $user
 */

$view = (string) ($_GET['view'] ?? 'inventory');
if (!in_array($view, ['inventory', 'scan', 'purge', 'products', 'recipes', 'meals', 'orders', 'import'], true)) {
    $view = 'inventory';
}
$isMeals = $view === 'meals';
$isReview = $view === 'orders' || $view === 'import';
$pageTitle = $isMeals ? 'Meal prep' : ($view === 'orders' ? 'Grocery orders' : ($view === 'import' ? 'Import grocery order' : 'Pantry'));
$extraStyles = ['/assets/css/lifedash.css'];
$lede = match ($view) {
    'meals' => 'A practical plan built around what you already have.',
    'scan' => 'Scan a barcode, or type a UPC.',
    'purge' => 'Lots that need to be used or tossed.',
    'products' => 'The catalog behind what is on the shelf.',
    'recipes' => 'Meals you can make from what is on hand.',
    'orders' => 'Imported orders by store and date, with substitutions and approval status.',
    'import' => 'Paste an order email or receipt, or upload a CSV or JSON export. Nothing is saved until you import.',
    default => 'Know what you have, what is fresh, and what to use next.',
};
$pantryIcon = static function (string $name): void {
    $path = __DIR__ . '/../public/assets/vendor/lucide/' . $name . '.svg';
    if (is_file($path)) {
        readfile($path);
    }
};
$pantryNav = [
    ['inventory', '/pantry', 'Inventory', 'shopping-basket'],
    ['scan', '/pantry?view=scan', 'Scan', 'scan-barcode'],
    ['purge', '/pantry?view=purge', 'Purge', ''],
    ['products', '/pantry?view=products', 'Products', ''],
    ['recipes', '/pantry?view=recipes', 'Recipes', ''],
    ['meals', '/pantry?view=meals', 'Meals', 'cooking-pot'],
    ['orders', '/pantry?view=orders', 'Orders', 'history'],
    ['import', '/pantry?view=import', 'Import order', 'upload'],
];
?>
<?php require __DIR__ . '/partials/head.php'; ?>
<body class="page glass-shell min-h-screen">

<?php require __DIR__ . '/partials/app-shell-open.php'; ?>

<main class="mx-auto px-4 py-6 space-y-4<?= $isMeals ? ' is-meals' : '' ?><?= $isReview ? ' is-review' : '' ?>" id="pantry-app">
    <?php if (!$isReview): ?>
    <header class="ld-pantry-head">
        <div class="ld-pantry-head-copy">
            <?php $pageEyebrow = 'Kitchen intelligence'; $pageHeading = $isMeals ? 'Meal prep' : 'Pantry'; require __DIR__ . '/partials/page-heading.php'; ?>
            <p class="ld-pantry-lede"><?= e($lede) ?></p>
        </div>
        <?php if ($view === 'inventory'): ?>
        <button type="button" class="btn-primary" id="pantry-add">Add item</button>
        <?php elseif ($isMeals): ?>
        <button type="button" class="btn-primary" id="pantry-add-meal"><span aria-hidden="true"><?php $pantryIcon('plus'); ?></span>Add meal</button>
        <?php endif; ?>
    </header>
    <?php endif; ?>
    <nav class="ld-pantry-nav<?= $isReview ? ' rv-tabs' : '' ?>" id="pantry-nav" aria-label="Pantry">
        <?php foreach ($pantryNav as [$id, $href, $label, $icon]): ?>
        <a href="<?= e($href) ?>" data-view="<?= e($id) ?>"<?= $view === $id ? ' class="is-on" aria-current="page"' : '' ?>>
            <?php if ($icon !== ''): ?><span class="ld-pantry-nav-icon" aria-hidden="true"><?php $pantryIcon($icon); ?></span><?php endif; ?>
            <?= e($label) ?>
        </a>
        <?php endforeach; ?>
        <a href="/settings/pantry">Shelf life</a>
    </nav>
    <p id="pantry-error" class="ld-error hidden" role="alert"></p>
    <div id="pantry-body"></div>
</main>
<template id="pantry-icon-x"><?php $pantryIcon('x'); ?></template>
<template id="pantry-icon-minus"><?php $pantryIcon('minus'); ?></template>
<template id="pantry-icon-scan"><?php $pantryIcon('scan-barcode'); ?></template>
<template id="pantry-icon-basket"><?php $pantryIcon('shopping-basket'); ?></template>
<template id="pantry-icon-pot"><?php $pantryIcon('cooking-pot'); ?></template>
<template id="pantry-icon-plus"><?php $pantryIcon('plus'); ?></template>
<?php require __DIR__ . '/partials/app-shell-close.php'; ?>

<?php require __DIR__ . '/partials/appearance-scripts.php'; ?>
<script src="/assets/js/lifedash-api.js?v=<?= e($assetVer) ?>"></script>
<script src="/assets/js/lifedash-realtime.js?v=<?= e($assetVer) ?>"></script>
<?php if ($isReview): ?>
<script src="/assets/js/review.js?v=<?= e($assetVer) ?>"></script>
<script src="/assets/js/pantry-orders.js?v=<?= e($assetVer) ?>"></script>
<?php else: ?>
<script src="/assets/js/pantry.js?v=<?= e($assetVer) ?>"></script>
<?php endif; ?>
</body>
</html>
