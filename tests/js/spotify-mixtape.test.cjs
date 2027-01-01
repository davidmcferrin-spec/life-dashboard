'use strict';

const assert = require('node:assert/strict');
const test = require('node:test');

global.window = {};
global.FormData = class {
    constructor(form) { this.form = form; }
    get(name) { return (this.form.elements[name] || {}).value || ''; }
};
require('../../public/assets/js/spotify-mixtape.js');

const settle = () => new Promise((done) => setTimeout(done, 5));

/** The builder on a panel that has only what it reads. */
async function builder(answers = {}) {
    const calls = [];
    const on = {};
    const elements = {};
    const saved = { textContent: '' };
    const panel = {
        innerHTML: '',
        querySelector: (what) => (what === 'form'
            ? { elements, querySelector: () => null, querySelectorAll: () => [] }
            : saved),
        addEventListener: (name, fn) => { on[name] = fn; },
    };
    let nextId = 7;
    const errors = [];
    const api = {
        get: async (path) => {
            if (answers.get) {
                const got = answers.get(path);
                if (got) return got;
            }
            return path === '/spotify/prompts' ? { prompts: answers.prompts || [] } : {};
        },
        post: async (path, body) => {
            calls.push([path, body]);
            if (answers.post) answers.post(path);
            if (answers.reply) return answers.reply(path, body);
            return { prompt: { id: path.endsWith('/update') ? Number(path.split('/')[3]) : nextId++ } };
        },
    };
    window.SpotifyMixtape.mount(panel, {
        api, esc: String, icon: () => '', arc: () => '', duration: String,
        say: () => {}, ok: () => {}, fail: (err) => errors.push(err), onCreated: () => {},
    });
    await settle();
    const click = (dataset) => on.click({ target: { closest: () => ({ dataset }) } });
    return { calls, elements, errors, on, panel, saved, click };
}

test('the prompt is saved when it is written, once, and later edits update it', async () => {
    const page = await builder();
    page.elements.theme = { value: 'Road' };
    page.on.change();
    await settle();
    assert.equal(page.calls.length, 0);

    page.elements.prompt = { value: 'Open road.' };
    page.on.change();
    page.on.submit({ preventDefault() {} });
    await settle();
    assert.deepEqual(page.calls.map((call) => call[0]), ['/spotify/prompts']);
    assert.equal(page.calls[0][1].prompt, 'Open road.');
    assert.equal(page.saved.textContent, 'Prompt saved');

    page.click({ mood: 'warm' });
    await settle();
    assert.equal(page.calls[1][0], '/spotify/prompts/7/update');
    assert.equal(page.calls[1][1].prompt, 'Open road.\nMoods: warm');
});

test('a failed save is reported and never says saved, and the next one is tried', async () => {
    let status = 500;
    const page = await builder({ post: () => { if (status) throw Object.assign(new Error('no'), { status }); } });
    page.elements.theme = { value: 'Road' };
    page.elements.prompt = { value: 'Open road.' };
    page.on.change();
    await settle();
    assert.equal(page.errors.length, 1);
    assert.equal(page.saved.textContent, '');

    status = 0;
    page.on.change();
    await settle();
    assert.equal(page.saved.textContent, 'Prompt saved');
});

test('a prompt removed elsewhere is saved again as a new one', async () => {
    const page = await builder({ post: (path) => {
        if (path.endsWith('/update')) throw Object.assign(new Error('gone'), { status: 404 });
    } });
    page.elements.theme = { value: 'Road' };
    page.elements.prompt = { value: 'Open road.' };
    page.on.change();
    await settle();
    page.elements.prompt = { value: 'Open road at night.' };
    page.on.change();
    await settle();
    assert.deepEqual(page.calls.map((call) => call[0]), ['/spotify/prompts', '/spotify/prompts/7/update', '/spotify/prompts']);
    assert.equal(page.errors.length, 0);
});

test('an unfinished prompt can be picked up without saying its moods twice', async () => {
    const page = await builder({ prompts: [
        { id: 3, name: 'Road', theme: 'Road', prompt: 'Open road.\nMoods: warm, focused', active: true, target_playlist_id: null },
        { id: 4, name: 'Finished mix', prompt: 'x', active: true, target_playlist_id: 9 },
    ] });
    assert.match(page.panel.innerHTML, /data-resume="3"/);
    assert.doesNotMatch(page.panel.innerHTML, /Finished mix/);
    page.click({ resume: '3' });
    assert.match(page.panel.innerHTML, />Open road\.<\/textarea>/);
    page.elements.theme = { value: 'Road' };
    page.elements.prompt = { value: 'Open road at night.' };
    page.on.change();
    await settle();
    assert.equal(page.calls[0][0], '/spotify/prompts/3/update');
    assert.equal(page.calls[0][1].prompt, 'Open road at night.\nMoods: warm, focused');
});

test('a later plan updates the same draft', async () => {
    const page = await builder({
        get: (path) => {
            if (path.startsWith('/spotify/search')) {
                return { tracks: [{ uri: 'spotify:track:abc', name: 'Song', artists: ['A'] }] };
            }
            if (path.startsWith('/spotify/tracks/meta')) return { tracks: [] };
            return null;
        },
        reply: (path, body) => {
            if (path === '/spotify/mixtape/plan') return { order: [{ uri: 'spotify:track:abc' }], order_signal: 'neutral' };
            if (path === '/spotify/mixtape/drafts') return { draft: { id: body.id || 11 } };
            if (path === '/spotify/mixtape/locks') return { locks: [] };
            return { prompt: { id: path.endsWith('/update') ? Number(path.split('/')[3]) : 7 } };
        },
    });
    page.elements.theme = { value: 'Road' };
    page.elements.prompt = { value: 'Open road.' };
    page.on.change();
    page.on.submit({ preventDefault() {} });
    await settle();
    page.on.submit({ preventDefault() {} });
    await settle();
    page.elements.seed_q = { value: 'song' };
    page.click({ seedSearch: '' });
    await settle();
    page.click({ seedAdd: 'spotify:track:abc' });
    await settle();
    page.on.submit({ preventDefault() {} });
    await settle();
    page.on.submit({ preventDefault() {} });
    await settle();
    const drafts = page.calls.filter((call) => call[0] === '/spotify/mixtape/drafts');
    assert.equal(drafts.length, 1);
    assert.equal(drafts[0][1].id, undefined);
    page.click({ regenerate: '' });
    await settle();
    const again = page.calls.filter((call) => call[0] === '/spotify/mixtape/drafts');
    assert.equal(again.length, 2);
    assert.equal(again[1][1].id, 11);
});
