'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const root = path.join(__dirname, '..', '..');
const script = fs.readFileSync(path.join(root, 'public/assets/js/fitness.js'), 'utf8');

test('fitness page helpers split lists, weeks, and square classes', () => {
    const sandbox = {
        window: {},
        document: { getElementById() { return null; } },
    };
    vm.runInNewContext(script, sandbox);
    const page = sandbox.window.FitnessPage;
    assert.equal(page.splitList('a, b, ,c').join(','), 'a,b,c');
    assert.equal(page.weekLabel(1), 'Week 1');
    assert.equal(page.weekLabel(14), 'Week 2');
    assert.equal(page.weekLabel(30), 'Results');
    assert.equal(page.squareClass('green'), 'fitness-square is-green');
    assert.equal(page.squareClass('yellow'), 'fitness-square is-yellow');
    assert.equal(page.squareClass('blank'), 'fitness-square');
});

test('fitness page and widget use css squares and lucide activity, not drawn icons', () => {
    const page = fs.readFileSync(path.join(root, 'templates/fitness.php'), 'utf8');
    const nav = fs.readFileSync(path.join(root, 'templates/partials/app-shell-open.php'), 'utf8');
    const render = fs.readFileSync(path.join(root, 'public/assets/js/lifedash-renderers.js'), 'utf8');
    assert.match(page, /id="fitness-app"/);
    assert.match(page, /id="fitness-error-dialog"/);
    assert.match(nav, /\['Fitness', '\/fitness', 'activity'\]/);
    assert.match(render, /function fitness\(ctx\)/);
    assert.doesNotMatch(page, /<svg/);
    assert.equal(fs.existsSync(path.join(root, 'public/assets/vendor/lucide/activity.svg')), true);
});
