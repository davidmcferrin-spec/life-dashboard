<?php
/** @var array<string, mixed> $user */
$pageTitle = 'Trips';
?>
<?php require __DIR__ . '/partials/head.php'; ?>
<body class="page glass-shell min-h-screen">
<?php require __DIR__ . '/partials/app-shell-open.php'; ?>
<main class="dash-main platform-page" id="trips-app">
    <header class="g-page-head">
        <div><h1 class="g-page-title">Travel</h1></div>
        <div class="g-head-actions"><button type="button" class="btn-primary" data-modal-open="trip-modal">New trip</button></div>
    </header>
    <p id="board-error" class="ld-error hidden" role="alert"></p>
    <p id="travel-saved" class="g-cap" hidden></p>
    <div id="travel-day"></div>
    <div class="g-cols" id="travel-board">
        <section class="g-panel w4" aria-labelledby="travel-next-title">
            <div class="g-panel-head"><h2 class="g-panel-title" id="travel-next-title">Next trip</h2><a class="g-head-link" id="travel-page" href="/trips" hidden>Open trip page</a></div>
            <div class="g-panel-body" id="travel-next" aria-live="polite"><p class="g-empty">Loading…</p></div>
        </section>
        <section class="g-panel w2" aria-labelledby="travel-pack-title">
            <div class="g-panel-head"><h2 class="g-panel-title" id="travel-pack-title">Packing</h2><small id="travel-pack-count"></small></div>
            <div class="g-panel-body" id="travel-pack"><p class="g-empty">Loading…</p></div>
        </section>
        <section class="g-panel w4" aria-labelledby="travel-later-title">
            <div class="g-panel-head"><h2 class="g-panel-title" id="travel-later-title">Other trips</h2></div>
            <div class="g-home-list" id="trip-list"><p class="g-empty">Loading…</p></div>
        </section>
        <section class="g-panel w2" aria-labelledby="travel-away-title">
            <div class="g-panel-head"><h2 class="g-panel-title" id="travel-away-title">While you’re away</h2><a class="g-head-link" href="/wake">Open Wake</a></div>
            <div class="g-panel-body" id="travel-away"><p class="g-empty">Loading…</p></div>
        </section>
    </div>
    <?php $modalId = 'trip-modal'; $modalTitle = 'New trip'; require __DIR__ . '/partials/modal-open.php'; ?>
        <form class="g-form" id="trip-create">
            <input type="hidden" name="id">
            <label class="full">Name<input class="input" name="name" required maxlength="200"></label>
            <label class="full">Destination<input class="input" name="destination" maxlength="200"></label>
            <label>Leaves<input class="input" name="start_date" type="date"></label>
            <label>Back<input class="input" name="end_date" type="date"></label>
            <label>Status
                <select class="input" name="status">
                    <option value="idea">Idea</option>
                    <option value="planning">Planning</option>
                    <option value="booked">Booked</option>
                    <option value="done">Done</option>
                </select>
            </label>
            <label>Tags<input class="input" name="tags" placeholder="work, family" maxlength="200"></label>
            <label>Confirmation<input class="input" name="confirmation" maxlength="80"></label>
            <label class="full">Lodging address<input class="input" name="address" maxlength="240"></label>
            <label>Check in<input class="input" name="check_in" type="date"></label>
            <label>Check out<input class="input" name="check_out" type="date"></label>
            <label class="full">Notes<textarea class="input" name="notes" rows="3" maxlength="8000"></textarea></label>
            <label class="check full" id="trip-template"><input type="checkbox" name="template" checked> Start a vault page with my packing list</label>
            <p class="g-form-error" hidden></p>
            <div class="g-form-actions"><button type="button" class="btn" data-close>Cancel</button><button class="btn-primary" type="submit">Save trip</button></div>
        </form>
    <?php require __DIR__ . '/partials/modal-close.php'; ?>
</main>
<?php require __DIR__ . '/partials/app-shell-close.php'; ?>
<?php require __DIR__ . '/partials/appearance-scripts.php'; ?>
<script src="/assets/js/lifedash-api.js?v=<?= e($assetVer) ?>"></script>
<script src="/assets/js/travel.js?v=<?= e($assetVer) ?>"></script>
</body>
</html>
