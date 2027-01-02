<?php
/** @var array<string, mixed> $user */

$pageTitle = 'Food log';
?>
<?php require __DIR__ . '/partials/head.php'; ?>
<body class="page glass-shell min-h-screen">
<?php require __DIR__ . '/partials/app-shell-open.php'; ?>
<main class="dash-main food" id="food-app">
    <header class="g-page-head">
        <div><h1 class="g-page-title">Food log</h1><p class="g-page-sub">What you ate, when, and what was in it.</p></div>
        <div class="g-head-actions"><button type="button" class="btn-primary" id="food-new">Log a meal</button></div>
    </header>
    <p id="food-error" class="ld-error hidden" role="alert"></p>

    <section class="g-panel" id="food-again" aria-labelledby="food-again-title" hidden>
        <header class="g-panel-head"><h2 class="g-panel-title" id="food-again-title">Have it again</h2></header>
        <div class="g-panel-body"><div class="g-tags" id="food-recent"></div><p class="mc-note" id="food-said" role="status"></p></div>
    </section>

    <div id="food-days"><p class="g-empty">Loading…</p></div>
    <div class="g-actions"><button type="button" class="g-btn" id="food-older">Older</button><button type="button" class="g-btn" id="food-newer" hidden>Newer</button></div>

    <?php $modalId = 'food-modal'; $modalTitle = 'Meal'; require __DIR__ . '/partials/modal-open.php'; ?>
        <form id="food-form" class="g-form" novalidate>
            <label class="full">What you ate<textarea class="input" name="description" rows="2" maxlength="500" placeholder="Two eggs, toast with butter, black coffee" required></textarea></label>
            <label><span id="food-when">When</span><input class="input" type="datetime-local" name="eaten_at"></label>
            <label>Meal
                <select class="input" name="meal_type">
                    <option value="">By the time</option><option value="breakfast">Breakfast</option><option value="lunch">Lunch</option><option value="dinner">Dinner</option><option value="snack">Snack</option><option value="other">Other</option>
                </select>
            </label>
            <label>From a Pantry recipe<select class="input" name="recipe_id"><option value="">None</option></select></label>
            <label>Servings you ate<input class="input" type="number" name="servings" min="0.25" max="20" step="0.25" value="1"></label>
            <fieldset class="full food-numbers">
                <legend>Nutrition</legend>
                <label>Calories<input class="input" type="number" name="kcal" min="0" max="10000" step="any"></label>
                <label>Protein, g<input class="input" type="number" name="protein_g" min="0" max="1000" step="any"></label>
                <label>Carbs, g<input class="input" type="number" name="carb_g" min="0" max="2000" step="any"></label>
                <label>Fat, g<input class="input" type="number" name="fat_g" min="0" max="1000" step="any"></label>
                <label>Fiber, g<input class="input" type="number" name="fiber_g" min="0" max="300" step="any"></label>
                <div class="food-estimate"><button type="button" class="btn" id="food-estimate">Estimate with AI</button><span class="mc-note" id="food-estimate-said" role="status"></span></div>
            </fieldset>
            <label class="check full"><input type="checkbox" name="eaten_out"> Eaten out</label>
            <label>Place<input class="input" name="place" maxlength="160" autocomplete="off"></label>
            <label>Cost<input class="input" type="number" name="cost" min="0" max="100000" step="0.01"></label>
            <p class="g-form-error" role="alert" hidden></p>
            <div class="g-form-actions"><button type="button" class="btn-danger" id="food-delete">Delete</button><button type="button" class="btn" data-close>Cancel</button><button class="btn-primary" type="submit">Save</button></div>
        </form>
    <?php require __DIR__ . '/partials/modal-close.php'; ?>
</main>
<?php require __DIR__ . '/partials/app-shell-close.php'; ?>
<?php require __DIR__ . '/partials/appearance-scripts.php'; ?>
<script src="/assets/js/lifedash-api.js?v=<?= e($assetVer) ?>"></script>
<script src="/assets/js/food-log.js?v=<?= e($assetVer) ?>"></script>
</body>
</html>
