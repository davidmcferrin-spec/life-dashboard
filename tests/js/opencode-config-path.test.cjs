'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');

const root = path.join(__dirname, '..', '..');
const legacyAssign = 'Environment=OPENCODE_CONFIG=/etc/lifedash/opencode.json';

function read(rel) {
    return fs.readFileSync(path.join(root, rel), 'utf8');
}

test('OpenCode serve, the CLI wrapper, and PHP share the dedicated config path', () => {
    const unit = read('deploy/systemd/opencode-serve.service');
    const wrapper = read('deploy/bin/lifedash-opencode');
    const command = read('src/Agents/Command.php');
    const sync = read('src/Agents/OpenCodeConfigSync.php');
    const agents = read('deploy/lib/local-agents.sh');

    assert.match(unit, /^Environment=OPENCODE_CONFIG=\/etc\/lifedash\/opencode\/opencode\.json$/m);
    assert.equal(unit.includes(legacyAssign), false);
    assert.match(unit, /test ! -L \/etc\/lifedash\/opencode && test ! -L \/etc\/lifedash\/opencode\/opencode\.json/);
    assert.match(unit, /^ReadWritePaths=\/var\/lib\/lifedash\/opencode -\/srv\/dev -\/var\/lib\/lifedash\/repos$/m);
    assert.equal(unit.includes('ReadWritePaths=/etc/lifedash'), false);
    assert.match(unit, /^User=lifedash$/m);
    assert.match(unit, /^Group=lifedash$/m);

    assert.match(wrapper, /OPENCODE_CONFIG="\$\{OPENCODE_CONFIG:-\/etc\/lifedash\/opencode\/opencode\.json\}"/);
    assert.match(command, /public const OPENCODE_CONFIG = '\/etc\/lifedash\/opencode\/opencode\.json';/);
    assert.match(command, /public const REVIEW_CONFIG = '\/etc\/lifedash\/opencode-review';/);
    assert.match(sync, /public const DEFAULT_PATH = Command::OPENCODE_CONFIG;/);

    assert.match(agents, /chmod 2750 "\$dir"/);
    assert.match(agents, /chmod 0640 "\$dest"/);
    assert.match(agents, /chown lifedash:lifedash "\$dir" "\$dest"/);
    assert.equal(agents.includes('chown www-data'), false);
    assert.equal(agents.includes('chown root:lifedash /etc/lifedash/opencode.json'), false);
    assert.equal(agents.includes('chmod 0775 /etc/lifedash'), false);
    assert.match(agents, /lifedash_opencode_refuse_symlink "\$etc"/);
    assert.match(agents, /lifedash_opencode_refuse_symlink "\$legacy"/);
    assert.match(agents, /lifedash_opencode_refuse_symlink "\$dest"/);
});
