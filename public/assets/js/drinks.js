/**
 * drinks.js — water, AG1, and coffee on the Health page. AG1 and the first coffees of a day count as water.
 */
'use strict';

const DrinkView = (function () {
    /** One flag per day, oldest first: was AG1 taken. */
    function days(history) {
        const taken = {};
        history.entries.forEach(function (row) { if (row.kind === 'ag1') taken[row.date] = true; });
        const out = [];
        const day = new Date(history.from + 'T12:00:00Z');
        for (let i = 0; i < history.days; i++) {
            const name = day.toISOString().slice(0, 10);
            out.push({ day: name, on: !!taken[name] });
            day.setUTCDate(day.getUTCDate() + 1);
        }
        return out;
    }

    /** "Taken 21 of the last 30 days. 4 days in a row. Usually about 7:15 AM." */
    function steady(ag1, span) {
        if (!ag1.days_taken) return 'Not logged in the last ' + span + ' days.';
        return ['Taken ' + ag1.days_taken + ' of the last ' + span + ' days.', ag1.streak > 1 ? ag1.streak + ' days in a row.' : '',
            ag1.usual_time ? 'Usually about ' + ag1.usual_time + '.' : ''].filter(Boolean).join(' ');
    }

    /** What the next cup does to the water total. */
    function coffee(drinks) {
        const left = drinks.coffees_that_count - drinks.coffees;
        if (left > 1) return 'The first ' + left + ' cups count as water.';
        return left === 1 ? 'One more cup counts as water.' : 'More cups are logged but do not count as water.';
    }

    return { days: days, steady: steady, coffee: coffee };
})();

if (typeof module !== 'undefined') module.exports = DrinkView;

if (typeof document !== 'undefined') (function () {
    const body = document.getElementById('health-drinks-body');
    if (!body) return;
    const LD = window.LD;
    const esc = LD.esc;
    const errorLine = document.getElementById('health-drinks-error');
    let busy = false;

    function amount(ml, unit) { return LD.water.amount(ml, unit) + ' ' + LD.water.label(unit); }

    function paint(history) {
        const today = history.today;
        const drinks = today.drinks;
        const unit = today.water_unit;
        const pct = today.goal_ml > 0 ? Math.min(100, today.total_ml / today.goal_ml * 100) : 0;
        const cups = drinks.entries.filter(function (row) { return row.kind === 'coffee'; });
        const row = function (drink) {
            return '<li><span>' + esc(drink.time) + (drink.water_ml ? ', ' + amount(drink.water_ml, unit) + ' of water' : ', not counted as water') + '</span>'
                + '<button type="button" class="g-btn" data-remove="' + drink.id + '" aria-label="Remove ' + esc(drink.name + ' at ' + drink.time) + '">Remove</button></li>';
        };
        body.innerHTML = '<div><h3>Water</h3><p>' + amount(today.total_ml, unit) + ' of ' + amount(today.goal_ml, unit) + '</p><div class="g-bar"><i style="width:' + pct.toFixed(0) + '%"></i></div>'
            + '<div class="g-actions">' + LD.water.quick([250, 500], unit).map(function (ml) {
                return '<button type="button" class="g-btn" data-ml="' + ml + '">+' + amount(ml, unit) + '</button>';
            }).join('') + '</div></div>'
            + '<div><h3>AG1</h3>' + (drinks.ag1 ? '<ul>' + row(drinks.ag1) + '</ul>' : '<button type="button" class="g-btn primary" data-kind="ag1">Log AG1</button>')
            + '<div class="drink-days" role="img" aria-label="' + esc(DrinkView.steady(history.ag1, history.days)) + '">' + DrinkView.days(history).map(function (day) {
                return '<i' + (day.on ? ' class="on"' : '') + ' title="' + day.day + (day.on ? ', taken' : ', not logged') + '"></i>';
            }).join('') + '</div><p>' + esc(DrinkView.steady(history.ag1, history.days)) + '</p></div>'
            + '<div><h3>Coffee</h3><p>' + (cups.length ? cups.length + (cups.length === 1 ? ' cup' : ' cups') + ' today. ' : '') + DrinkView.coffee(drinks) + '</p>'
            + '<button type="button" class="g-btn primary" data-kind="coffee">Log a coffee</button><ul>' + cups.map(row).join('') + '</ul></div>';
    }

    function load() {
        return LD.api.get('/health/water/drinks?days=30').then(paint).catch(function (err) { window.GlassShell.fail(errorLine, err); });
    }

    body.addEventListener('click', function (event) {
        const button = event.target.closest('button');
        if (!button || busy) return;
        const drink = button.getAttribute('data-kind');
        const id = button.getAttribute('data-remove');
        busy = true;
        button.disabled = true;
        errorLine.classList.add('hidden');
        (drink ? LD.api.post('/health/water/drinks', { kind: drink })
            : id ? LD.api.post('/health/water/drinks/' + id + '/delete', {})
                : LD.api.post('/health/water', { ml: Number(button.getAttribute('data-ml')) }))
            .then(function () { return window.HealthPage ? window.HealthPage.load() : null; })
            .catch(function (err) { window.GlassShell.fail(errorLine, err); })
            .then(load)
            .then(function () { busy = false; });
    });
    document.addEventListener('visibilitychange', function () { if (!document.hidden && !busy) load(); });
    load();
})();
