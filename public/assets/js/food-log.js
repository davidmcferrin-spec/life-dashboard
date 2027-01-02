/**
 * food-log.js — meals by day, with what each day adds up to.
 */
'use strict';

const FoodView = (function () {
    const NUTRIENTS = ['kcal', 'protein_g', 'carb_g', 'fat_g', 'fiber_g'];
    const NAMES = { breakfast: 'Breakfast', lunch: 'Lunch', dinner: 'Dinner', snack: 'Snack', other: 'Meal' };

    function round(value) { return Math.round(Number(value)).toLocaleString('en-US'); }

    /** "610 kcal, 42 g protein, 55 g carbs" */
    function numbers(nutrition) {
        if (!nutrition) return '';
        const has = function (key) { return nutrition[key] !== null && nutrition[key] !== undefined; };
        return [
            has('kcal') ? round(nutrition.kcal) + ' kcal' : '', has('protein_g') ? round(nutrition.protein_g) + ' g protein' : '', has('carb_g') ? round(nutrition.carb_g) + ' g carbs' : '',
            has('fat_g') ? round(nutrition.fat_g) + ' g fat' : '', has('fiber_g') ? round(nutrition.fiber_g) + ' g fiber' : '',
        ].filter(Boolean).join(', ');
    }

    function dayTotal(day) {
        const total = numbers(day.total);
        const left = day.protein_target_g && day.total.protein_g !== null ? Math.round(day.protein_target_g - day.total.protein_g) : null;
        const goal = left === null ? '' : (left > 0 ? left + ' g protein to go' : 'Protein target met');
        return { total: total, goal: goal, waiting: numbers(day.estimated) };
    }

    /** "118 mg/dL after 1 h 30 min" */
    function glucose(reading) {
        const hours = Math.floor(reading.minutes_after / 60);
        const minutes = reading.minutes_after % 60;
        return Math.round(reading.mg_dl) + ' mg/dL after ' + [hours ? hours + ' h' : '', minutes || !hours ? minutes + ' min' : ''].filter(Boolean).join(' ') + (reading.from ? ' (' + reading.from + ')' : '');
    }

    /**
     * The numbers as they go to the server. One the person changed is theirs, so it is no longer an estimate.
     */
    function nutrition(values, filled) {
        const out = {};
        NUTRIENTS.forEach(function (key) { if (values[key] !== '') out[key] = Number(values[key]); });
        if (!Object.keys(out).length) return null;
        const same = Boolean(filled) && NUTRIENTS.every(function (key) {
            const before = filled[key] === null || filled[key] === undefined ? '' : String(filled[key]);
            return before === '' ? values[key] === '' : Number(before) === Number(values[key]) && values[key] !== '';
        });
        out.from = same ? filled.from : 'typed';
        out.estimated = same ? Boolean(filled.estimated) : false;
        return out;
    }

    return { NUTRIENTS: NUTRIENTS, NAMES: NAMES, numbers: numbers, dayTotal: dayTotal, glucose: glucose, nutrition: nutrition };
})();

if (typeof module !== 'undefined') module.exports = FoodView;

if (typeof document !== 'undefined') (function () {
    const app = document.getElementById('food-app');
    if (!app) return;
    const V = FoodView;
    const esc = window.LD.esc;
    const api = window.LD.api;
    const $ = function (id) { return document.getElementById(id); };
    const errorLine = $('food-error');
    const form = $('food-form');
    const REFRESH_MS = 60000;
    const SPAN = 14;
    let meals = [];
    let recipes = [];
    let editing = null;
    let filled = null;
    let end = null;
    let today = null;
    let busy = false;
    let asked = 0;

    function fail(err) { window.GlassShell.fail(errorLine, err); }

    function dayName(day) {
        return new Date(day + 'T12:00:00Z').toLocaleDateString('en-US', { timeZone: 'UTC', weekday: 'long', month: 'short', day: 'numeric' });
    }

    function shift(day, delta) {
        const date = new Date(day + 'T12:00:00Z');
        date.setUTCDate(date.getUTCDate() + delta);
        return date.toISOString().slice(0, 10);
    }

    function row(meal) {
        const where = meal.eaten_out || meal.place ? (meal.place || 'Eaten out') : '';
        const more = [V.numbers(meal.nutrition), where, meal.cost === null ? '' : '$' + meal.cost.toFixed(2)].filter(Boolean).join('. ');
        const guess = meal.nutrition && meal.nutrition.estimated;
        const foods = meal.items.map(function (item) { return (item.quantity ? item.quantity + ' ' : '') + item.name; }).join(', ');
        return '<div class="g-row food-row"><span class="when">' + esc(meal.time || 'No time') + '<small>' + V.NAMES[meal.meal_type] + '</small></span>'
            + '<button type="button" class="food-what" data-meal="' + meal.id + '"><b>' + esc(meal.description) + '</b>' + (foods ? '<small>' + esc(foods) + '</small>' : '')
            + (more ? '<small>' + (guess ? 'About ' : '') + esc(more) + '</small>' : '')
            + meal.glucose.map(function (one) { return '<small>Glucose ' + esc(V.glucose(one)) + '</small>'; }).join('') + '</button>'
            + (guess ? '<button type="button" class="g-btn" data-right="' + meal.id + '">Looks right</button>' : '')
            + '</div>';
    }

    function paint(listed) {
        meals = listed.meals;
        $('food-days').innerHTML = listed.days.length ? listed.days.map(function (day) {
            const sum = V.dayTotal(day);
            return '<section class="g-panel"><header class="g-panel-head"><h2 class="g-panel-title">' + esc(dayName(day.date)) + '</h2><span class="food-goal">' + esc(sum.goal) + '</span></header>'
                + (sum.total || sum.waiting ? '<p class="food-total">' + esc(sum.total || 'Nothing counted yet') + (sum.waiting ? '<small>Not counted yet: about ' + esc(sum.waiting) + '</small>' : '') + '</p>' : '')
                + meals.filter(function (meal) { return meal.date === day.date; }).map(row).join('') + '</section>';
        }).join('') : '<p class="g-empty">No meals from ' + esc(dayName(listed.from)) + ' to ' + esc(dayName(listed.to)) + '.</p>';
        if (!end) today = listed.to;
        $('food-newer').hidden = !end;
    }

    /** 14 days at a time. `end` is the last of them, or null for today, and `today` comes from the server. */
    function listed() {
        return api.get('/health/meal-log?limit=500' + (end ? '&from=' + shift(end, -SPAN + 1) + '&to=' + end : ''));
    }

    function load() {
        return Promise.all([listed(), api.get('/health/meal-log/recent')]).then(function (parts) {
            paint(parts[0]);
            $('food-again').hidden = !parts[1].meals.length;
            $('food-recent').innerHTML = parts[1].meals.map(function (meal) {
                return '<button type="button" class="g-btn" data-again="' + meal.id + '">' + esc(meal.description) + '</button>';
            }).join('');
        }).catch(fail);
    }

    /** One write at a time, so a double tap is one meal. */
    function save(work, after) {
        if (busy) return;
        busy = true;
        app.setAttribute('aria-busy', 'true');
        errorLine.classList.add('hidden');
        work().then(function (answer) {
            if (after) after(answer);
            return load();
        }).catch(fail).then(function () {
            busy = false;
            app.removeAttribute('aria-busy');
        });
    }

    function fillNumbers(nutrition) {
        filled = nutrition;
        V.NUTRIENTS.forEach(function (key) { form[key].value = nutrition && nutrition[key] !== undefined && nutrition[key] !== null ? nutrition[key] : ''; });
    }

    function open(meal) {
        editing = meal;
        asked += 1;
        form.reset();
        $('food-modal-title').textContent = meal ? 'Change meal' : 'Log a meal';
        $('food-delete').hidden = !meal;
        $('food-when').textContent = meal ? 'When' : 'When, if it was not now';
        $('food-estimate').disabled = false;
        $('food-estimate-said').textContent = '';
        form.recipe_id.closest('label').hidden = Boolean(meal) || !recipes.length;
        form.servings.closest('label').hidden = true;
        form.eaten_at.value = meal ? (meal.eaten_at ? meal.eaten_at.slice(0, 16) : '') : '';
        fillNumbers(meal ? meal.nutrition : null);
        if (meal) {
            form.description.value = meal.description;
            form.meal_type.value = meal.meal_type;
            form.eaten_out.checked = meal.eaten_out;
            form.place.value = meal.place || '';
            form.cost.value = meal.cost === null ? '' : meal.cost;
        }
        window.GlassShell.openModal('food-modal');
        form.description.focus();
    }

    function useRecipe() {
        const recipe = recipes.find(function (one) { return String(one.id) === form.recipe_id.value; });
        form.servings.closest('label').hidden = !recipe;
        if (!recipe) return;
        form.description.value = recipe.name;
        fillNumbers(recipe.protein_g === null || recipe.protein_g === undefined ? null
            : { protein_g: Math.round(recipe.protein_g * (Number(form.servings.value) || 1) * 10) / 10, from: 'recipe', estimated: false });
    }

    $('food-new').addEventListener('click', function () { open(null); });
    form.recipe_id.addEventListener('change', useRecipe);
    form.servings.addEventListener('change', useRecipe);
    $('food-estimate').addEventListener('click', function () {
        const button = $('food-estimate');
        const said = $('food-estimate-said');
        const mine = asked += 1;
        button.disabled = true;
        said.textContent = 'Asking the AI on your server. This can take a minute.';
        api.post('/health/meal-log/estimate', { description: form.description.value }).then(function (answer) {
            // The form can be closed, or open on another meal, by the time this comes back.
            if (mine !== asked) return;
            fillNumbers(answer.nutrition);
            said.textContent = 'An estimate. It counts once you tap Looks right, or change a number here.';
        }).catch(function (err) {
            if (mine === asked) said.textContent = err.message;
        }).then(function () { if (mine === asked) button.disabled = false; });
    });
    form.addEventListener('submit', function (event) {
        event.preventDefault();
        const values = {};
        V.NUTRIENTS.forEach(function (key) { values[key] = form[key].value.trim(); });
        const body = {
            description: form.description.value, meal_type: form.meal_type.value, nutrition: V.nutrition(values, filled),
            eaten_out: form.eaten_out.checked, place: form.place.value, cost: form.cost.value,
        };
        if (!body.meal_type) delete body.meal_type;
        // A meal with no known time keeps its day unless a time was given.
        if (form.eaten_at.value && (!editing || !editing.eaten_at || editing.eaten_at.slice(0, 16) !== form.eaten_at.value)) body.eaten_at = form.eaten_at.value;
        const path = editing ? '/health/meal-log/' + editing.id + '/update' : '/health/meal-log';
        save(function () { return api.post(path, body); }, function () { window.GlassShell.closeModal('food-modal'); });
    });
    $('food-delete').addEventListener('click', function () {
        const meal = editing;
        if (!window.confirm('Delete "' + meal.description + '"?')) return;
        save(function () { return api.post('/health/meal-log/' + meal.id + '/delete', {}); }, function () { window.GlassShell.closeModal('food-modal'); });
    });
    $('food-recent').addEventListener('click', function (event) {
        const button = event.target.closest('[data-again]');
        if (!button) return;
        save(function () { return api.post('/health/meal-log', { repeat_id: Number(button.getAttribute('data-again')) }); }, function (answer) {
            $('food-said').textContent = 'Logged ' + answer.meal.description + ' at ' + answer.meal.time + '.';
        });
    });
    $('food-days').addEventListener('click', function (event) {
        const right = event.target.closest('[data-right]');
        if (right) {
            save(function () { return api.post('/health/meal-log/' + right.getAttribute('data-right') + '/update', { confirmed: true }); });
            return;
        }
        const what = event.target.closest('[data-meal]');
        if (what) open(meals.find(function (meal) { return meal.id === Number(what.getAttribute('data-meal')); }));
    });
    function turn(days) {
        const next = shift(end || today, days);
        end = next >= today ? null : next;
        load();
        window.scrollTo({ top: 0 });
    }
    $('food-older').addEventListener('click', function () { if (today) turn(-SPAN); });
    $('food-newer').addEventListener('click', function () { turn(SPAN); });
    setInterval(function () { if (!document.hidden && !busy) load(); }, REFRESH_MS);
    document.addEventListener('visibilitychange', function () { if (!document.hidden && !busy) load(); });

    api.get('/pantry/recipes').then(function (answer) {
        recipes = answer.recipes || [];
        form.recipe_id.innerHTML = '<option value="">None</option>' + recipes.map(function (one) { return '<option value="' + one.id + '">' + esc(one.name) + '</option>'; }).join('');
    }).catch(function () { /* Without Pantry there is no recipe to pick. */ });
    load();
})();
