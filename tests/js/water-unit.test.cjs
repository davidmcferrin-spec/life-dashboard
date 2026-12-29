'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const { load, water } = require('./ld-water.cjs');

const metric = { key: 'water_ml', unit: 'ml', kind: 'number', config: { decimals: 0 } };

test('water shows in the unit the page shell carries', () => {
    assert.equal(load('oz').fmt.value(metric, 2500), '85 oz');
    assert.equal(load('ml').fmt.value(metric, 250), '250 ml');
    assert.equal(load('l').fmt.value(metric, 2500), '2.5 L');
    assert.equal(load('gallons').fmt.value(metric, 237), '8 oz');
    assert.equal(load('oz').fmt.value({ key: 'steps', unit: 'steps' }, 2500, 0), '2,500 steps');
});

test('quick amounts are round ounces unless a person chose their own', () => {
    assert.deepEqual(Array.from(water.quick([250, 500], 'oz')), [237, 473]);
    assert.deepEqual(Array.from(water.quick([250, 500], 'ml')), [250, 500]);
    assert.deepEqual(Array.from(water.quick([300], 'oz')), [300]);
    assert.equal(water.toMl(8, 'oz'), 237);
});

test('the browser, the server, and the phone use the same ounce', () => {
    const root = path.join(__dirname, '..', '..');
    for (const file of ['public/assets/js/lifedash-api.js', 'src/Health/WaterUnit.php', 'android/health-bridge/app/src/main/java/com/lifedash/healthbridge/Water.kt']) {
        assert.match(fs.readFileSync(path.join(root, file), 'utf8'), /29\.5735\b/, file);
    }
});
