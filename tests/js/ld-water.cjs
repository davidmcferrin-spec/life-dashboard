'use strict';

const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const root = path.join(__dirname, '..', '..');

/** window.LD as a page whose shell says water shows in `unit`. */
function load(unit) {
    const document = {
        querySelector: (selector) => (selector === '[data-water-unit]' ? { getAttribute: () => unit } : null),
        getElementById: () => null,
        addEventListener() {},
    };
    const window = { document, addEventListener() {}, location: { pathname: '/' } };
    vm.runInNewContext(fs.readFileSync(path.join(root, 'public/assets/js/lifedash-api.js'), 'utf8'), { window, document, Intl, console });
    return window.LD;
}

module.exports = { load, water: load('oz').water };
