<?php
/** @var array<string, mixed> $user */
$pageTitle = 'Travel map';
?>
<?php require __DIR__ . '/partials/head.php'; ?>
<body class="page glass-shell min-h-screen">
<?php require __DIR__ . '/partials/app-shell-open.php'; ?>
<main class="dash-main" id="travel-map-app">
    <header class="g-page-head">
        <div><h1 class="g-page-title">Travel map</h1><p class="g-page-sub" id="map-count">Loading…</p></div>
        <div class="g-head-actions">
            <select class="input" id="map-year" aria-label="Year"><option value="">All years</option></select>
            <button type="button" class="btn" id="map-add-flight">Add flight</button>
            <button type="button" class="btn-primary" id="map-add-stay">Add hotel</button>
        </div>
    </header>
    <p id="map-error" class="ld-error hidden" role="alert"></p>
    <section class="g-panel map-panel" aria-label="Map">
        <svg id="map" role="group" aria-label="Map of flights, hotels, and places the phone was" preserveAspectRatio="xMidYMid slice"></svg>
        <div class="map-zoom">
            <button type="button" class="btn" data-zoom="in" aria-label="Zoom in">+</button>
            <button type="button" class="btn" data-zoom="out" aria-label="Zoom out">−</button>
            <button type="button" class="btn" data-zoom="fit">Fit</button>
        </div>
        <p class="map-tip" id="map-tip" aria-live="polite" hidden></p>
        <div class="map-legend" role="group" aria-label="Show on the map">
            <label class="flight"><input type="checkbox" data-layer="flights" checked><i></i>Flights</label>
            <label class="stay"><input type="checkbox" data-layer="stays" checked><i></i>Hotels</label>
            <label class="phone"><input type="checkbox" data-layer="phone" checked><i></i>Phone</label>
        </div>
    </section>
    <div class="g-cols">
        <section class="g-panel" aria-labelledby="map-flights-title">
            <div class="g-panel-head"><h2 class="g-panel-title" id="map-flights-title">Flights</h2></div>
            <div class="g-home-list" id="map-flights"></div>
        </section>
        <section class="g-panel" aria-labelledby="map-stays-title">
            <div class="g-panel-head"><h2 class="g-panel-title" id="map-stays-title">Hotels</h2></div>
            <div class="g-home-list" id="map-stays"></div>
        </section>
    </div>
    <p class="g-page-sub">A flight you track on Flights is added here by itself about 12 hours after it lands. The map is drawn from files on this server, so no map service sees where you go.</p>

    <datalist id="airport-list"></datalist>
    <?php $modalId = 'flight-modal'; $modalTitle = 'Add a past flight'; require __DIR__ . '/partials/modal-open.php'; ?>
        <form id="flown-form" class="g-form" novalidate>
            <label>From<input class="input" name="origin" list="airport-list" maxlength="60" autocomplete="off" placeholder="HSV, or a city"></label>
            <label>To<input class="input" name="dest" list="airport-list" maxlength="60" autocomplete="off" placeholder="BNA, or a city"></label>
            <label>Day<input class="input" name="flown_on" type="date"></label>
            <label>Flight number<input class="input" name="ident" maxlength="16" autocomplete="off" placeholder="Optional"></label>
            <p class="g-form-error" role="alert" hidden></p>
            <div class="g-form-actions"><button type="button" class="btn" data-close>Cancel</button><button class="btn-primary" type="submit">Save</button></div>
        </form>
    <?php require __DIR__ . '/partials/modal-close.php'; ?>
    <?php $modalId = 'stay-modal'; $modalTitle = 'Add hotel'; require __DIR__ . '/partials/modal-open.php'; ?>
        <form id="stay-form" class="g-form" novalidate>
            <label class="full">Hotel<input class="input" name="name" maxlength="160"></label>
            <label>Chain<input class="input" name="chain" maxlength="80"></label>
            <label>Confirmation<input class="input" name="confirmation" maxlength="80"></label>
            <label>City<input class="input" name="city" maxlength="120"></label>
            <label>Nearest airport<input class="input" name="airport" list="airport-list" maxlength="60" autocomplete="off" placeholder="BNA, or a city"></label>
            <label>Check in<input class="input" name="check_in" type="date"></label>
            <label>Check out<input class="input" name="check_out" type="date"></label>
            <label class="full">Address<input class="input" name="address" maxlength="240"></label>
            <label>Paid<input class="input" name="paid_amount" inputmode="decimal"></label>
            <label>Points<input class="input" name="points_used" inputmode="numeric"></label>
            <label>Trip<input class="input" name="trip_id" inputmode="numeric"></label>
            <label class="full">Exact spot<input class="input" name="where" maxlength="2000" autocomplete="off" placeholder="Optional: a map link, or 36.16, -86.78"></label>
            <p class="full g-row-note">Without an exact spot, it goes where your phone spent the night, or at the airport.</p>
            <label class="full">Notes<textarea class="input" name="notes" rows="2" maxlength="4000"></textarea></label>
            <p class="g-form-error" role="alert" hidden></p>
            <div class="g-form-actions"><button type="button" class="btn-danger" id="stay-delete">Delete</button><button type="button" class="btn" data-close>Cancel</button><button class="btn-primary" type="submit">Save</button></div>
        </form>
    <?php require __DIR__ . '/partials/modal-close.php'; ?>
</main>
<?php require __DIR__ . '/partials/app-shell-close.php'; ?>
<?php require __DIR__ . '/partials/appearance-scripts.php'; ?>
<script src="/assets/js/lifedash-api.js?v=<?= e($assetVer) ?>"></script>
<script src="/assets/js/travel-map.js?v=<?= e($assetVer) ?>"></script>
</body>
</html>
