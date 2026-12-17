'use strict';

const assert = require('node:assert/strict');
const test = require('node:test');
const speech = require('../../public/assets/js/assist-speech.js');

test('voice uses the browser until a local speech URL is saved', () => {
    assert.deepEqual(speech.plan({}), {
        listen: 'browser',
        speak: 'browser',
        ask: '/api/v1/assist/ask',
    });
    assert.deepEqual(speech.plan({ stt_prefer: 'server', tts_configured: true }), {
        listen: 'server',
        speak: 'local',
        ask: '/api/v1/assist/ask',
    });
});

test('typed replies stay quiet unless the speak toggle is on', () => {
    assert.equal(speech.speaks('voice', false), true);
    assert.equal(speech.speaks('command', false), false);
    assert.equal(speech.speaks('command', true), true);
});

test('every voice and typed question uses the ask endpoint', () => {
    assert.equal(speech.plan({ stt_prefer: 'browser' }).ask, '/api/v1/assist/ask');
    assert.equal(speech.plan({ stt_prefer: 'server' }).ask, '/api/v1/assist/ask');
});
