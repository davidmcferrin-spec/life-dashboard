/* A worker that only keeps time. Browsers slow the timers of a hidden tab, but not a worker's. */
'use strict';
setInterval(function () { postMessage(0); }, 500);
