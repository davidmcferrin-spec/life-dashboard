(function () {
    if (!window.LD) return;
    const esc = window.LD.esc;
    const api = window.LD.api;
    const error = document.getElementById('board-error');

    function showError(err) {
        if (!error) return;
        error.textContent = err && err.message ? err.message : 'That did not save.';
        error.classList.remove('hidden');
    }

    function clearError() {
        if (!error) return;
        error.textContent = '';
        error.classList.add('hidden');
    }

    function tags(value) {
        return String(value || '').split(',').map(function (tag) { return tag.trim(); }).filter(Boolean);
    }

    function formError(form, err) {
        const line = form.querySelector('.g-form-error');
        line.textContent = Object.values(err.fields || {})[0] || err.message || 'That did not save.';
        line.hidden = false;
    }

    function saved(form, modal) {
        form.reset();
        form.querySelector('.g-form-error').hidden = true;
        window.GlassShell.closeModal(modal);
        clearError();
    }

    const calls = document.getElementById('calls-app');
    if (calls) {
        const callList = document.getElementById('call-list');
        const returnList = document.getElementById('call-returns');
        const contactList = document.getElementById('contact-list');
        const finder = document.getElementById('contact-find');
        const labels = {
            new: 'New', needs_return: 'Call back', returned: 'Returned', waiting: 'Waiting', resolved: 'Resolved',
            spam: 'Spam', ignored: 'Ignored', escalated_to_penny: 'With Penny',
        };
        function callRow(row, actions) {
            const who = row.name || row.contact_name || row.company || row.phone_display || row.to_number || row.from_number || 'Unknown caller';
            const number = row.callback_display || row.phone_display || '';
            const tel = row.callback_tel || row.phone_tel;
            const about = row.purpose || row.reason || row.summary || '';
            const more = row.summary && row.summary !== about ? '<details><summary>Summary</summary><p>' + esc(row.summary) + '</p></details>' : '';
            const urgent = row.urgency === 'high' || row.urgency === 'urgent';
            return '<div class="g-row"><div><b>' + esc(who) + '</b><small>' + esc([row.call_at_display, number !== who ? number : ''].filter(Boolean).join(', ')) + '</small>'
                + (about ? '<p class="g-row-note">' + esc(about) + '</p>' : '') + more + '</div>'
                + (urgent ? '<span class="g-chip bad">Urgent</span>' : '')
                + (actions
                    ? (tel ? '<a class="g-btn" href="' + esc(tel) + '">Call</a>' : '') + '<button type="button" class="g-btn" data-returned="' + esc(row.id) + '">Mark returned</button>'
                    : '<span class="g-chip">' + esc(row.outcome || labels[row.status] || row.status) + '</span>') + '</div>';
        }
        function drawContacts(rows) {
            contactList.innerHTML = (rows || []).map(function (row) {
                const phone = (row.phones || [])[0];
                return '<div class="g-row"><div><b>' + esc(row.name) + '</b><small>' + esc([row.org, (row.phones || []).join(', ')].filter(Boolean).join(', ')) + '</small></div>'
                    + (phone ? '<a class="g-btn" href="tel:' + esc(String(phone).replace(/[^+\d]/g, '')) + '">Call</a>' : '') + '</div>';
            }).join('') || '<p class="g-empty">Nobody matches that.</p>';
        }
        function loadCalls() {
            return Promise.all([api.get('/calls?limit=30'), api.get('/calls?return_needed=1&limit=50')]).then(function (data) {
                clearError();
                const open = (data[1].calls || []).filter(function (row) { return row.open_return; });
                returnList.innerHTML = open.map(function (row) { return callRow(row, true); }).join('') || '<p class="g-empty">Nobody is waiting for a call back.</p>';
                callList.innerHTML = (data[0].calls || []).map(function (row) { return callRow(row, false); }).join('')
                    || '<p class="g-empty">No calls yet. Calls the dial bot places show here.</p>';
            }).catch(showError);
        }
        returnList.addEventListener('click', function (event) {
            const button = event.target.closest('[data-returned]');
            if (!button) return;
            button.disabled = true;
            api.post('/calls/' + button.dataset.returned + '/status', { status: 'returned' }).then(loadCalls).catch(function (err) {
                button.disabled = false;
                showError(err);
            });
        });
        document.getElementById('call-log').addEventListener('submit', function (event) {
            event.preventDefault();
            const form = event.target;
            const body = {
                direction: 'outbound',
                to_number: form.to_number.value,
                from_number: form.from_number.value,
                purpose: form.purpose.value,
                outcome: form.outcome.value,
                placed_by: form.placed_by.value,
                summary: form.summary.value,
            };
            if (form.duration.value !== '') body.duration = Number(form.duration.value);
            api.post('/calls', body).then(function () {
                saved(form, 'call-modal');
                loadCalls();
            }).catch(function (err) { formError(form, err); });
        });
        document.getElementById('contact-add').addEventListener('submit', function (event) {
            event.preventDefault();
            const form = event.target;
            api.post('/calls/contacts/add', {
                name: form.name.value,
                phones: tags(form.phones.value),
                emails: tags(form.emails.value),
                org: form.org.value,
                tags: tags(form.tags.value),
                notes: form.notes.value,
            }).then(function (data) {
                saved(form, 'contact-modal');
                drawContacts([data.contact]);
            }).catch(function (err) { formError(form, err); });
        });
        let asked = 0;
        const find = window.LD.debounce(function () {
            const q = finder.elements.q.value.trim();
            const turn = ++asked;
            if (q.length < 2) {
                contactList.innerHTML = '<p class="g-empty">Type at least 2 letters to find someone.</p>';
                return;
            }
            api.get('/calls/contacts/find?q=' + encodeURIComponent(q)).then(function (data) {
                if (turn !== asked) return;
                clearError();
                drawContacts(data.contacts || []);
            }).catch(showError);
        }, 250);
        finder.addEventListener('input', find);
        finder.addEventListener('submit', function (event) { event.preventDefault(); find(); });
        loadCalls();
    }

    const videos = document.getElementById('videos-app');
    if (videos) {
        const board = document.getElementById('video-board');
        const form = document.getElementById('video-add');
        const title = document.getElementById('video-modal-title');
        const statuses = [['idea', 'Idea'], ['scripted', 'Scripted'], ['voiced', 'Voiced'], ['edited', 'Edited'], ['scheduled', 'Scheduled'], ['published', 'Published']];
        let rows = [];
        function draw() {
            board.innerHTML = statuses.map(function (pair, index) {
                const mine = rows.filter(function (row) { return row.status === pair[0]; });
                const next = statuses[index + 1];
                const cards = mine.map(function (row) {
                    return '<article class="board-card"><button type="button" class="board-open" data-video="' + esc(row.id) + '">' + esc(row.title) + '</button><p>' + esc([row.channel, row.target_date ? window.LD.fmt.monthDay(row.target_date) : ''].filter(Boolean).join(', ')) + '</p>'
                        + (row.publish_url ? '<a href="' + esc(row.publish_url) + '" target="_blank" rel="noopener">Watch</a>' : '')
                        + (next ? '<button type="button" class="g-btn" data-next="' + esc(row.id) + '" data-status="' + next[0] + '">Move to ' + next[1].toLowerCase() + '</button>' : '') + '</article>';
                }).join('') || '<p class="board-empty">None</p>';
                return '<section class="board-column"><h2>' + pair[1] + ' <span>' + mine.length + '</span></h2>' + cards + '</section>';
            }).join('');
        }
        function load() {
            return api.get('/videos').then(function (data) {
                clearError();
                rows = data.videos || [];
                draw();
            }).catch(showError);
        }
        function fill(row) {
            form.reset();
            form.querySelector('.g-form-error').hidden = true;
            form.elements.id.value = row ? row.id : '';
            title.textContent = row ? 'Edit video' : 'New video';
            if (!row) return;
            ['title', 'channel', 'status', 'target_date', 'publish_url', 'notes'].forEach(function (key) { form.elements[key].value = row[key] || ''; });
            form.elements.tags.value = (row.tags || []).join(', ');
        }
        videos.addEventListener('click', function (event) {
            const open = event.target.closest('[data-video]');
            const next = event.target.closest('[data-next]');
            if (open) {
                fill(rows.find(function (row) { return row.id === Number(open.dataset.video); }));
                window.GlassShell.openModal('video-modal');
            } else if (next) {
                next.disabled = true;
                api.post('/videos/' + next.dataset.next, { status: next.dataset.status }).then(load).catch(function (err) { next.disabled = false; showError(err); });
            } else if (event.target.closest('[data-modal-open="video-modal"]')) {
                fill(null);
            }
        });
        form.addEventListener('submit', function (event) {
            event.preventDefault();
            const id = form.elements.id.value;
            const body = {
                channel: form.elements.channel.value,
                title: form.elements.title.value,
                status: form.elements.status.value,
                tags: tags(form.elements.tags.value),
                notes: form.elements.notes.value,
            };
            if (id || form.elements.target_date.value) body.target_date = form.elements.target_date.value || null;
            if (id || form.elements.publish_url.value) body.publish_url = form.elements.publish_url.value || null;
            api.post('/videos' + (id ? '/' + id : ''), body).then(function () {
                saved(form, 'video-modal');
                return load();
            }).catch(function (err) { formError(form, err); });
        });
        load();
    }
})();
