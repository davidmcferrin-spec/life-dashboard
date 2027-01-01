const test = require('node:test');
const assert = require('node:assert/strict');
const { render, toggleTask } = require('../../public/assets/js/brain-markdown.js');

const sample = [
    '# Trip notes',
    '',
    'See [[Home|the house]] and [docs](https://example.com/docs).',
    '',
    '- cables',
    '- [x] packed',
    '- [ ] tickets',
    '',
    '1. First',
    '2. Second',
    '',
    '| Item | Qty |',
    '| --- | --- |',
    '| XLR | 2 |',
    '',
    '```',
    '<script>alert(1)</script>',
    '```',
    '',
    '<img src=x onerror=alert(1)>',
].join('\n');

test('preview renders sanitized html', () => {
    const html = render(sample, [{ id: 4, title: 'Home' }]);
    assert.match(html, /<h1>Trip notes<\/h1>/);
    assert.match(html, /<ul><li>cables<\/li><\/ul>/);
    assert.match(html, /<ol><li>First<\/li><li>Second<\/li><\/ol>/);
    assert.match(html, /<input type="checkbox" disabled checked>/);
    assert.match(html, /<input type="checkbox" disabled>/);
    assert.match(html, /<a class="km-wiki" data-page="4" data-title="Home" href="\/brain\?page=4">the house<\/a>/);
    assert.match(html, /<a href="https:\/\/example.com\/docs" rel="noopener noreferrer" target="_blank">docs<\/a>/);
    assert.match(html, /<table class="km-table">/);
    assert.match(html, /<th>Item<\/th>/);
    assert.match(html, /<td>XLR<\/td>/);
    assert.match(html, /<pre class="km-code"><code>&lt;script&gt;alert\(1\)&lt;\/script&gt;<\/code><\/pre>/);
    assert.doesNotMatch(html, /<script>/);
    const coded = render('Prose [[Home]] and `[[Home]]`.\n\n~~~\n[[Home]]\n~~~\n', [{ id: 4, title: 'Home' }]);
    assert.equal(coded.match(/class="km-wiki"/g).length, 1);
    assert.match(coded, /<code>\[\[Home\]\]<\/code>/);
    assert.match(coded, /<pre class="km-code"><code>\[\[Home\]\]<\/code><\/pre>/);
    assert.doesNotMatch(html, /<img/);
    assert.match(html, /&lt;img src=x onerror=alert\(1\)&gt;/);
});

test('bold, italic, and code work inside each other', () => {
    assert.equal(render('_Updated: today_', []), '<p><em>Updated: today</em></p>');
    assert.equal(render('**`scripts/run`**', []), '<p><strong><code>scripts/run</code></strong></p>');
    assert.equal(render('**[[Home]]** __loud__ ~~gone~~', [{ id: 3, title: 'Home' }]),
        '<p><strong><a class="km-wiki" data-page="3" data-title="Home" href="/brain?page=3">Home</a></strong> <strong>loud</strong> <del>gone</del></p>');
    assert.equal(render('snake_case_name and `a_b_c`', []), '<p>snake_case_name and <code>a_b_c</code></p>');
});

test('an address keeps its underscores and its full stop stays outside', () => {
    const html = render('See https://example.com/a_b_c.', []);
    assert.match(html, /href="https:\/\/example\.com\/a_b_c"/);
    assert.match(html, /<\/a>\.<\/p>$/);
});

test('two dollar amounts are not math', () => {
    assert.equal(render('from $5 to $10 each', []), '<p>from $5 to $10 each</p>');
    assert.match(render('$x + y$', []), /km-math/);
});

test('a private-use character in the text cannot reach the kept pieces', () => {
    assert.equal(render('a \uE0000\uE001 b', []), '<p>a 0 b</p>');
});

test('lists nest by their indent', () => {
    assert.equal(render('- one\n  - two\n    1. three\n- four', []),
        '<ul><li>one<ul><li>two<ol><li>three</li></ol></li></ul></li><li>four</li></ul>');
    assert.equal(render('3. c\n4. d', []), '<ol start="3"><li>c</li><li>d</li></ol>');
});

test('a live checkbox names its line, and only that line changes', () => {
    const raw = '# T\n\n- [ ] first\n  - [x] inner\r\n- [ ] last\n';
    const html = render(raw, [], { tick: true });
    assert.match(html, /data-task-line="2">/);
    assert.match(html, /data-task-line="3" checked>/);
    assert.equal(toggleTask(raw, 2, true), raw.replace('[ ] first', '[x] first'));
    assert.equal(toggleTask(raw, 3, false), raw.replace('[x] inner', '[ ] inner'));
    assert.equal(toggleTask(raw, 0, true), raw);
    assert.equal(toggleTask(raw, 99, true), raw);
});
