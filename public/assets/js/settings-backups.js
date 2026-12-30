/**
 * settings-backups.js — shows the fields of the place that is picked, and how the last backup went.
 */
'use strict';

const BackupView = (function () {
    function line(data, asked) {
        if (data.running) return 'A backup is running now.';
        if (asked) return 'The backup starts in a moment.';
        if (!data.last) return 'No backup has run on this server yet.';
        const when = new Date(data.last.at).toLocaleString('en-US', { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' });
        if (!data.last.ok) return 'The last backup failed, ' + when + ': ' + data.last.message + '.';
        return 'Last backup worked, ' + when + '. ' + (data.last.offsite ? 'It was copied off this server.' : 'It is on this server only.');
    }

    return { line };
})();

(function () {
    if (typeof document === 'undefined' || !document.getElementById('backup-app')) return;
    const where = document.getElementById('backup-where');
    const last = document.getElementById('backup-last');
    const button = document.getElementById('backup-run');
    let before;
    // Set when the page comes back from Save or Back up now.
    let asked = new URLSearchParams(location.search).has('started') ? 12 : 0;

    function fields() {
        document.querySelectorAll('[data-backup-for]').forEach(function (part) {
            part.hidden = !part.dataset.backupFor.split(' ').includes(where.value);
        });
    }

    function read() {
        window.LD.api.get('/system/backup').then(function (data) {
            const at = data.last ? data.last.at : '';
            if (before === undefined) before = at;
            if (data.running || at !== before) asked = 0;
            last.textContent = BackupView.line(data, asked > 0);
            button.disabled = data.running || asked > 0;
            if (asked > 0) asked--;
            if (data.running || asked > 0) setTimeout(read, 5000);
        }).catch(function (err) { last.textContent = err.message; });
    }

    where.addEventListener('change', fields);
    fields();
    read();
})();

if (typeof module !== 'undefined') module.exports = BackupView;
