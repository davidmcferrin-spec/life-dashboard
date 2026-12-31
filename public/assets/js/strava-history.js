/** strava-history.js — Settings → Health. Repeats one step back through Strava until there is nothing older. */
'use strict';

const StravaHistory = {
    /** at.before is kept, so a second press goes on from where a limit or an error stopped it. */
    async run(at, post, say) {
        for (;;) {
            const step = await post(at.before ? { before: at.before } : {});
            at.before = step.before;
            // Each step after the first asks for the oldest one again.
            at.count += step.activities - (at.from && step.activities ? 1 : 0);
            if (step.from) at.from = step.from;
            say(at);
            if (step.done) return 'done';
            if (step.held) return 'held';
        }
    },
};

(function () {
    const go = typeof document === 'undefined' ? null : document.getElementById('strava-go');
    if (!go) return;
    const bar = document.getElementById('strava-bar');
    const line = document.getElementById('strava-line');
    const error = document.getElementById('strava-error');
    let at = { count: 0, from: null };

    function say(end) {
        const day = at.from && new Date(at.from.slice(0, 10) + 'T12:00:00').toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' });
        line.textContent = at.count.toLocaleString('en-US') + (at.count === 1 ? ' activity' : ' activities') + (day ? ', back to ' + day : '') + end;
    }
    go.addEventListener('click', async function () {
        go.disabled = true;
        bar.hidden = false;
        error.textContent = '';
        line.textContent = 'Reading Strava.';
        try {
            const how = await StravaHistory.run(at, (body) => window.LD.api.post('/strava/history', body), () => say('. Keep this page open.'));
            if (how === 'held') {
                say(' so far. Strava allows only so many reads at a time. Wait 15 minutes, then press the button to go on.');
            } else {
                say('. That is everything on Strava.');
                at = { count: 0, from: null };
            }
        } catch (err) {
            line.textContent = '';
            error.textContent = err.message + ' What came in is kept. Press the button to go on.';
        }
        bar.hidden = true;
        go.disabled = false;
    });
})();

if (typeof module !== 'undefined') module.exports = StravaHistory;
