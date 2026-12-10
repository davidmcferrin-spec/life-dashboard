const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const source = fs.readFileSync(path.join(__dirname, '../../public/assets/js/vault-replace.js'), 'utf8');
const window = {};
vm.runInNewContext(source, { window, document: { getElementById() { return null; } } });

test('match highlight escapes html and marks the replacement', () => {
    const html = window.VaultReplace.highlight('see <beta> here', 'beta');
    assert.equal(html, 'see &lt;<mark>beta</mark>&gt; here');
    assert.equal(window.VaultReplace.highlight('plain', ''), 'plain');
});
