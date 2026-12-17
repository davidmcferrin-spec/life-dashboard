/**
 * Which speech path the command bar uses.
 * The ask itself always goes to the server, which tries a shortcut before any model.
 */
(function (root, factory) {
    const api = factory();
    if (typeof module !== 'undefined' && module.exports) {
        module.exports = api;
    }
    if (root) {
        root.AssistSpeech = api;
    }
})(typeof window !== 'undefined' ? window : null, function () {
    function plan(options) {
        const prefs = options || {};
        const server = prefs.stt_prefer === 'server';
        return {
            listen: server ? 'server' : 'browser',
            speak: prefs.tts_configured ? 'local' : 'browser',
            ask: '/api/v1/assist/ask',
        };
    }

    function speaks(channel, toggleOn) {
        return channel === 'voice' || toggleOn === true;
    }

    return { plan: plan, speaks: speaks };
});
