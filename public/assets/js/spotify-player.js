/**
 * Floating Spotify player. Position stays on this device, and so does a choice to show or hide it.
 * A browser with no choice yet follows the saved setting, which is on.
 * The Web Playback SDK is loaded only when the player is on, an account is connected,
 * and the saved grant includes the streaming scopes.
 */
'use strict';

/**
 * Send one playback command. With no active device, ask for one and send it there.
 * Resolves false when the person closes the question, so the caller says nothing.
 */
async function spotifySend(name, body, post, ask, settle) {
    try {
        await post(name, body);
        return true;
    } catch (err) {
        if (!err || err.code !== 'no_device') throw err;
        if (name === 'pause') throw new Error('Nothing is playing.');
    }
    const device = await ask();
    if (!device) return false;
    if (name !== 'play' && name !== 'transfer') {
        // Only play can wake a device by itself. The rest need it to be the active one.
        await post('transfer', { device_id: device });
        await settle();
    }
    await post(name, Object.assign({}, body, { device_id: device }));
    return true;
}

function spotifySdkMessage(reason, detail) {
    const extra = typeof detail === 'string' ? detail.trim() : '';
    if (reason === 'scope') {
        return 'Reconnect Spotify to enable in-browser playback.';
    }
    if (reason === 'https') {
        return 'In-browser playback needs HTTPS.';
    }
    if (reason === 'premium') {
        return 'In-browser playback needs Spotify Premium.';
    }
    if (reason === 'autoplay') {
        return 'The browser blocked audio. Click Play to start in-browser playback.';
    }
    if (reason === 'script') {
        return 'The Spotify player script did not load.';
    }
    if (reason === 'token') {
        return 'Could not get a Spotify token for this browser.';
    }
    if (reason === 'auth') {
        return extra ? 'Spotify rejected the browser player (' + extra + ').' : 'Spotify rejected the browser player token.';
    }
    if (reason === 'init') {
        return extra ? 'The browser player did not start (' + extra + ').' : 'The browser player did not start.';
    }
    return extra;
}

function spotifySdkReason(event, message) {
    const text = String(message || '').toLowerCase();
    if (event === 'account_error' || text.indexOf('premium') !== -1) {
        return 'premium';
    }
    if (event === 'authentication_error') {
        return text.indexOf('scope') !== -1 ? 'scope' : 'auth';
    }
    if (text.indexOf('autoplay') !== -1 || text.indexOf('user gesture') !== -1 || text.indexOf('not allowed') !== -1) {
        return 'autoplay';
    }
    if (event === 'initialization_error' || event === 'playback_error') {
        return 'init';
    }
    return 'failed';
}

function spotifyClip(text, limit) {
    const full = String(text == null ? '' : text);
    const max = limit || 42;
    if (full.length <= max) return full;
    return full.slice(0, max - 1) + '…';
}

function spotifyDeviceLabel(device, limit) {
    const type = String(device && device.type ? device.type : 'Device');
    const name = String(device && device.name ? device.name : 'Unnamed');
    const active = device && device.is_active ? ' (active)' : '';
    return spotifyClip(type + ' · ' + name + active, limit || 42);
}

function spotifyDeviceIcon(type) {
    const key = String(type || '').toLowerCase();
    const computer = '<rect x="1.5" y="2" width="13" height="8.5" rx="1"/><path d="M6 13.5h4M8 10.5v3"/>';
    const phone = '<rect x="5" y="1.5" width="6" height="13" rx="1"/>';
    const speaker = '<rect x="4" y="1.5" width="8" height="13" rx="1.5"/><circle cx="8" cy="6" r="1.4"/>';
    const screen = '<rect x="1.5" y="3" width="13" height="8" rx="1"/><path d="M6 13.5h4"/>';
    const car = '<path d="M2.5 9.5h11l-1.2-3.2H4.2z"/><circle cx="5" cy="12" r="1.2"/><circle cx="11" cy="12" r="1.2"/>';
    let shape = speaker;
    if (key === 'computer' || key === 'castaudio') shape = computer;
    else if (key === 'smartphone' || key === 'tablet') shape = phone;
    else if (key === 'tv' || key === 'castvideo' || key === 'gameconsole') shape = screen;
    else if (key === 'automobile') shape = car;
    return '<svg viewBox="0 0 16 16" aria-hidden="true">' + shape + '</svg>';
}

// Long enough to choose a playlist and press Play; a quiet picker should not keep a stale choice.
const SPOTIFY_PICK_HOLD_MS = 30000;

function spotifyHoldId(id, at, now, limit, ids) {
    if (id == null || id === '') return '';
    const key = String(id);
    if (!Number.isFinite(Number(at)) || now - Number(at) > limit) return '';
    if (ids && ids.indexOf(key) === -1) return '';
    return key;
}

function spotifySyncSelect(select, open, optionKey, optionsHtml, value) {
    // An open picker keeps its node, options, and value so a poll cannot close it or clear the choice.
    if (!select || open) return;
    const next = value == null ? '' : String(value);
    if (select.dataset.options !== optionKey) {
        select.innerHTML = optionsHtml;
        select.dataset.options = optionKey;
        select.value = next;
        return;
    }
    if (select.value !== next) select.value = next;
}

function spotifyClock(ms) {
    const total = Math.max(0, Math.floor((Number(ms) || 0) / 1000));
    const minutes = Math.floor(total / 60);
    const seconds = total % 60;
    return minutes + ':' + (seconds < 10 ? '0' : '') + seconds;
}

function spotifyTrackLine(now) {
    const artists = now && now.artists && now.artists.length ? now.artists.join(', ') : '';
    const album = now && now.album ? String(now.album) : '';
    if (artists && album) return artists + ' · ' + album;
    return artists || album;
}

function spotifyRecordHtml(art, playing) {
    return '<div class="sp-record' + (playing ? ' is-playing' : '') + '" aria-hidden="true">'
        + art
        + '<i class="sp-record-spindle"></i></div>';
}

// Heights draw the disc graphic. They are not measured audio levels.
function spotifyEqualizerHtml(playing) {
    const heights = [8, 15, 11, 20, 13, 18, 9, 16, 12, 19, 10, 14];
    return '<span class="sp-equalizer' + (playing ? ' is-playing' : '') + '" aria-hidden="true">'
        + heights.map(function (height) {
            return '<i style="height:' + height + 'px"></i>';
        }).join('')
        + '</span>';
}

// How long a control that was just used keeps its own value over a read.
const SPOTIFY_TOUCH_MS = 1500;

/** The song as it stands now: Spotify's last answer, moved on by the time since. */
function spotifyMoved(now, at, clock) {
    if (!now || !now.is_playing || !now.duration_ms) return now;
    const progress = Math.min(Number(now.duration_ms), Number(now.progress_ms || 0) + Math.max(0, clock - at));
    return Object.assign({}, now, { progress_ms: progress });
}

function spotifySameSong(a, b) {
    return String((a && a.uri) || '') === String((b && b.uri) || '');
}

function spotifyChangeDevice(root, refresh) {
    const openDeviceList = function () {
        const select = root && root.querySelector ? root.querySelector('[data-device]') : null;
        if (!select) return;
        select.focus();
        if (typeof select.showPicker === 'function') {
            try { select.showPicker(); } catch (err) { /* the focus still lands on the list */ }
        }
    };
    openDeviceList();
    // A refresh can replace the select, so open the list again once it is current.
    const pending = typeof refresh === 'function' ? refresh() : null;
    if (pending && typeof pending.then === 'function') {
        pending.then(openDeviceList);
    }
}

(function () {
    const STORE = 'ld_spotify_player';
    const PLAYER_NAME = 'Life Dashboard';
    let player = null;
    let pollTimer = null;
    let dragging = false;
    let sdkNote = '';
    let sdkReason = '';
    let sdkReady = false;
    let playing = false;
    let shuffleOn = false;
    let repeatMode = 'off';
    let volumeTimer = null;
    let volumeLevel = 50;
    let mutedFrom = 50;
    const SESSION = 'ld_spotify_now';
    const POLL_MS = 5000;
    const DEVICES_MS = 30000;
    const PLAYLISTS_MS = 300000;
    let view = { now: null, devices: [], playlists: [], queue: [] };
    // When Spotify said it, so the clock can run between reads.
    let nowAt = 0;
    let turn = 0;
    let quietUntil = 0;
    let devicesAt = 0;
    let playlistsAt = 0;
    let queueFor = null;
    let ending = '';
    let chasing = [];
    let touched = { volume: 0, seek: 0 };
    // A phone has no room for the open player beside the page, so it starts as the small bar.
    const startSmall = window.innerWidth < 900;
    let state = loadState();
    const lucideMarkup = {};

    function loadState() {
        try {
            const raw = JSON.parse(localStorage.getItem(STORE) || '{}');
            // An empty place is not zero. Zero would put the player in the top corner.
            const x = raw.x == null ? NaN : Number(raw.x);
            const y = raw.y == null ? NaN : Number(raw.y);
            return {
                x: Number.isFinite(x) ? x : null,
                y: Number.isFinite(y) ? y : null,
                min: typeof raw.min === 'boolean' ? raw.min : startSmall,
                // "on" was written while the top bar had no button to undo it, so it is not read.
                shown: raw.shown === true ? true : (raw.shown === false ? false : null),
            };
        } catch (err) {
            return { x: null, y: null, min: startSmall, shown: null };
        }
    }

    function saveState() {
        localStorage.setItem(STORE, JSON.stringify(state));
    }

    function csrf() {
        return window.getCsrfToken ? window.getCsrfToken() : '';
    }

    async function api(method, path, body) {
        const opts = { method: method, credentials: 'same-origin', headers: { Accept: 'application/json' } };
        if (method !== 'GET') {
            opts.headers['Content-Type'] = 'application/json';
            opts.headers['X-CSRF-Token'] = csrf();
            opts.body = JSON.stringify(body || {});
        }
        const res = await fetch('/api/v1' + path, opts);
        const data = await res.json().catch(function () { return {}; });
        if (!res.ok) {
            const error = new Error(data.error || 'Spotify request failed.');
            error.status = res.status;
            error.code = data.code || '';
            throw error;
        }
        return data;
    }

    function shell() {
        let el = document.getElementById('sp-player');
        if (el) return el;
        el = document.createElement('section');
        el.id = 'sp-player';
        el.className = 'sp-player';
        el.setAttribute('role', 'region');
        el.setAttribute('aria-label', 'Spotify player');
        document.body.appendChild(el);
        return el;
    }

    /** Put the player where it was left, or in the corner. What is saved changes only by a drag, so it comes back after it was open. */
    function clamp(el) {
        el.classList.toggle('is-min', state.min);
        const margin = 8;
        const inset = 18;
        const width = el.offsetWidth || 390;
        const height = el.offsetHeight || 62;
        // The phone tab bar stays reachable under the player.
        const tabs = document.querySelector('.g-tabbar');
        const floor = window.innerHeight - (tabs ? tabs.offsetHeight : 0);
        const maxX = Math.max(margin, window.innerWidth - width - margin);
        const maxY = Math.max(margin, floor - height - margin);
        const wantX = state.x == null ? window.innerWidth - width - inset : state.x;
        const wantY = state.y == null ? floor - height - (tabs && tabs.offsetHeight ? margin : inset) : state.y;
        const x = Math.round(Math.min(maxX, Math.max(margin, wantX)));
        const y = Math.round(Math.min(maxY, Math.max(margin, wantY)));
        // Inline edges override the narrow-screen dock so a saved position still moves.
        el.style.right = 'auto';
        el.style.bottom = 'auto';
        el.style.left = x + 'px';
        el.style.top = y + 'px';
    }

    const LUCIDE = ['chevron-up', 'chevron-down', 'volume-2', 'music-2', 'monitor', 'thumbs-up', 'thumbs-down'];

    function loadLucideIcons() {
        const names = LUCIDE;
        return Promise.all(names.map(function (name) {
            return fetch('/assets/vendor/lucide/' + name + '.svg', { credentials: 'same-origin' })
                .then(function (res) { return res.ok ? res.text() : ''; })
                .then(function (text) {
                    if (text) lucideMarkup[name] = text;
                })
                .catch(function () { /* the control label still names the button */ });
        }));
    }

    function icon(name) {
        if (LUCIDE.indexOf(name) !== -1) {
            return lucideMarkup[name] || '';
        }
        const stroke = {
            previous: '<path d="M6 5v14"/><path d="M19 6 8 12l11 6z"/>',
            next: '<path d="M18 5v14"/><path d="M5 6l11 6-11 6z"/>',
            shuffle: '<path d="M4 7h3l10 10h3"/><path d="M14 7h6v6"/><path d="M4 17h3l4.2-4.2"/><path d="M14 17h6v-6"/>',
            repeat: '<path d="M17 3v5h-5"/><path d="M7 7h8a4 4 0 0 1 4 4v1"/><path d="M7 21v-5h5"/><path d="M17 17H9a4 4 0 0 1-4-4v-1"/>',
            'speaker-off': '<path d="M4 10h3l4-3v10l-4-3H4z"/><path d="M16 10l4 4"/><path d="M20 10l-4 4"/>',
            queue: '<path d="M4 7h16"/><path d="M4 12h16"/><path d="M4 17h10"/>',
        };
        const filled = {
            play: '<path d="M8 5v14l12-7z"/>',
            pause: '<path d="M7 5h3.2v14H7zM13.8 5H17v14h-3.2z"/>',
        };
        if (name === 'repeat-one') {
            return '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M17 3v5h-5"/><path d="M7 7h8a4 4 0 0 1 4 4v1"/><path d="M7 21v-5h5"/><path d="M17 17H9a4 4 0 0 1-4-4v-1"/><path d="M12 10v5"/><path d="M10.5 11.2 12 10"/></svg>';
        }
        if (filled[name]) {
            return '<svg class="sp-fill" viewBox="0 0 24 24" aria-hidden="true">' + filled[name] + '</svg>';
        }
        return '<svg viewBox="0 0 24 24" aria-hidden="true">' + (stroke[name] || '') + '</svg>';
    }

    function volumeIcon(level) {
        return icon(level > 0 ? 'volume-2' : 'speaker-off');
    }

    function paintNote(el) {
        const note = el.querySelector('.sp-sdk-note');
        if (!note) return;
        if (!sdkNote) {
            note.hidden = true;
            note.textContent = '';
            return;
        }
        note.hidden = false;
        if (sdkReason === 'scope') {
            note.innerHTML = '<a href="/settings/spotify/connect">Reconnect Spotify to enable in-browser playback.</a>';
            return;
        }
        note.textContent = sdkNote;
    }

    function setSdk(reason, detail) {
        sdkReason = reason;
        sdkNote = spotifySdkMessage(reason, detail);
    }

    function activeDevice(devices) {
        return (devices || []).filter(function (device) { return device.is_active; })[0] || null;
    }

    let playlistHoldId = '';
    let playlistHoldAt = 0;
    let deviceHoldId = '';
    let deviceHoldAt = 0;

    function notePick(kind, value) {
        const id = value == null ? '' : String(value);
        const at = id ? Date.now() : 0;
        if (kind === 'device') {
            deviceHoldId = id;
            deviceHoldAt = at;
            return;
        }
        playlistHoldId = id;
        playlistHoldAt = at;
    }

    function touchPick(kind) {
        if (kind === 'device') {
            if (deviceHoldId) deviceHoldAt = Date.now();
            return;
        }
        if (playlistHoldId) playlistHoldAt = Date.now();
    }

    function playlistIds(playlists) {
        return (playlists || []).filter(function (row) { return row.spotify_id; }).map(function (row) {
            return String(row.id);
        });
    }

    function heldPlaylistId(playlists) {
        const next = spotifyHoldId(playlistHoldId, playlistHoldAt, Date.now(), SPOTIFY_PICK_HOLD_MS, playlistIds(playlists));
        if (playlistHoldId && !next) {
            playlistHoldId = '';
            playlistHoldAt = 0;
        }
        return next;
    }

    function heldDeviceId(devices) {
        const ids = (devices || []).map(function (device) { return String(device.id); });
        const next = spotifyHoldId(deviceHoldId, deviceHoldAt, Date.now(), SPOTIFY_PICK_HOLD_MS, ids);
        if (deviceHoldId && !next) {
            deviceHoldId = '';
            deviceHoldAt = 0;
        }
        return next;
    }

    function playlistOptionKey(playlists) {
        return JSON.stringify((playlists || []).filter(function (row) { return row.spotify_id; }).map(function (row) {
            return [Number(row.id), String(row.name || '')];
        }).sort(function (a, b) { return a[0] - b[0]; }));
    }

    function deviceOptionKey(devices) {
        return JSON.stringify((devices || []).map(function (device) {
            return [String(device.id), String(device.type || ''), String(device.name || '')];
        }).sort(function (a, b) {
            return a[0] < b[0] ? -1 : (a[0] > b[0] ? 1 : 0);
        }));
    }

    function playlistOptionsHtml(playlists, selectedId) {
        return (playlists || []).filter(function (row) { return row.spotify_id; }).map(function (row) {
            const id = String(row.id);
            const selected = selectedId && id === String(selectedId) ? ' selected' : '';
            return '<option value="' + id + '"' + selected + '>' + escapeHtml(spotifyClip(row.name, 42)) + '</option>';
        }).join('');
    }

    function deviceOptionsHtml(devices, selectedId) {
        return (devices || []).map(function (device) {
            const id = String(device.id);
            const selected = selectedId && id === String(selectedId) ? ' selected' : '';
            return '<option value="' + escapeHtml(device.id) + '"' + selected + '>' + escapeHtml(spotifyDeviceLabel(device)) + '</option>';
        }).join('');
    }

    function pickerOpen(select) {
        return !!(select && document.activeElement === select);
    }

    function artHtml(url) {
        if (url) {
            return '<img class="sp-art" alt="" data-url="' + escapeHtml(url) + '" src="' + escapeHtml(url) + '">';
        }
        return '<div class="sp-art" data-url="">' + icon('music-2') + '</div>';
    }

    function paintArt(el, now) {
        const url = now && now.image_url ? String(now.image_url) : '';
        Array.prototype.slice.call(el.querySelectorAll('.sp-art')).forEach(function (art) {
            if ((art.dataset.url || '') === url) return;
            art.outerHTML = artHtml(url);
        });
    }

    function paintIconButton(button, name, label) {
        if (!button) return;
        if (label != null) {
            button.setAttribute('aria-label', label);
            button.setAttribute('title', label);
        }
        if (button.dataset.icon !== name) {
            button.dataset.icon = name;
            button.innerHTML = icon(name);
        }
    }

    function thumbHtml(rating, now) {
        const up = rating === 'up';
        const on = !!(now && now.rating === rating);
        const label = up ? 'Thumbs up' : 'Thumbs down, not for my playlists';
        return '<button type="button" data-rate="' + rating + '" class="' + (on ? 'is-on' : '') + '" aria-pressed="' + (on ? 'true' : 'false') + '" aria-label="' + label + '" title="' + label + '"'
            + (now && now.uri ? '' : ' disabled') + '>' + icon(up ? 'thumbs-up' : 'thumbs-down') + '</button>';
    }

    function paintThumbs(root, now) {
        root.querySelectorAll('[data-rate], [data-np-rate]').forEach(function (button) {
            const on = !!(now && now.rating === (button.dataset.rate || button.dataset.npRate));
            button.classList.toggle('is-on', on);
            button.setAttribute('aria-pressed', on ? 'true' : 'false');
            button.disabled = !(now && now.uri);
        });
    }

    /** Every other place that shows the song: the Home panel, the Home widget, and the Music page. */
    function paintTiles(now) {
        document.querySelectorAll('[data-np]').forEach(function (tile) {
            const put = function (key, value) {
                const node = tile.querySelector('[data-np-' + key + ']');
                if (node && node.textContent !== value) node.textContent = value;
            };
            const has = !!(now && now.name);
            put('title', has ? String(now.name) : 'Nothing is playing');
            put('artist', has && now.artists ? now.artists.join(', ') : '');
            put('state', !has || now.is_playing ? 'Now playing' : 'Paused');
            const art = tile.querySelector('[data-np-art]');
            const url = has && /^https:\/\//i.test(String(now.image_url || '')) ? String(now.image_url) : '';
            if (art && (art.dataset.url || '') !== url) {
                art.dataset.url = url;
                art.innerHTML = url ? '<img alt="" referrerpolicy="no-referrer" src="' + escapeHtml(url) + '">' : icon('music-2');
            }
            const toggle = tile.querySelector('[data-np-cmd="toggle"]');
            if (toggle) {
                const on = !!(now && now.is_playing);
                const label = on ? 'Pause' : 'Play';
                toggle.classList.toggle('is-playing', on);
                toggle.setAttribute('aria-label', label);
                toggle.setAttribute('title', label);
            }
            paintThumbs(tile, now);
        });
    }

    function patchLive(el, now, devices, collapsed, volume, volumeFocused) {
        el.classList.toggle('is-min', collapsed);
        const spinning = !!(now && now.is_playing);
        el.querySelectorAll('.sp-record, .sp-equalizer').forEach(function (node) {
            node.classList.toggle('is-playing', spinning);
        });
        const toggleLabel = collapsed ? 'Expand player' : 'Collapse player';
        el.querySelectorAll('[data-collapse]').forEach(function (collapse) {
            collapse.setAttribute('aria-pressed', collapsed ? 'true' : 'false');
            collapse.setAttribute('aria-label', toggleLabel);
            collapse.setAttribute('title', toggleLabel);
            if (collapse.dataset.collapse === 'chevron') {
                paintIconButton(collapse, collapsed ? 'chevron-up' : 'chevron-down', null);
            }
        });
        paintArt(el, now);
        const titleText = now && now.name ? String(now.name) : 'Nothing playing';
        const artistText = spotifyTrackLine(now);
        el.querySelectorAll('.sp-title').forEach(function (title) {
            if (title.textContent !== titleText) title.textContent = titleText;
        });
        el.querySelectorAll('.sp-artists').forEach(function (artists) {
            if (artists.textContent !== artistText) artists.textContent = artistText;
        });
        const elapsed = el.querySelector('[data-elapsed]');
        const duration = el.querySelector('[data-duration]');
        const elapsedText = spotifyClock(now && now.progress_ms);
        const durationText = spotifyClock(now && now.duration_ms);
        if (elapsed && elapsed.textContent !== elapsedText) elapsed.textContent = elapsedText;
        if (duration && duration.textContent !== durationText) duration.textContent = durationText;
        paintThumbs(el, now);
        const seek = el.querySelector('[data-seek]');
        if (seek && Date.now() - touched.seek > SPOTIFY_TOUCH_MS) {
            const max = now && now.duration_ms ? String(now.duration_ms) : '0';
            const value = now && now.progress_ms ? String(now.progress_ms) : '0';
            if (seek.max !== max) seek.max = max;
            if (seek.value !== value) seek.value = value;
        }
        const shuffle = el.querySelector('[data-cmd="shuffle"]');
        if (shuffle) {
            shuffle.classList.toggle('is-on', shuffleOn);
            shuffle.setAttribute('aria-pressed', shuffleOn ? 'true' : 'false');
        }
        const playName = playing ? 'pause' : 'play';
        const play = el.querySelector('.sp-play');
        if (play) {
            play.dataset.cmd = playName;
            paintIconButton(play, playName, playing ? 'Pause' : 'Play');
        }
        const repeatText = repeatMode === 'track' ? 'Repeat track' : (repeatMode === 'context' ? 'Repeat playlist' : 'Repeat off');
        const repeat = el.querySelector('[data-cmd="repeat"]');
        if (repeat) {
            repeat.classList.toggle('is-on', repeatMode !== 'off');
            repeat.setAttribute('aria-pressed', repeatMode === 'off' ? 'false' : 'true');
            paintIconButton(repeat, repeatMode === 'track' ? 'repeat-one' : 'repeat', repeatText);
        }
        const muteLabel = volume > 0 ? 'Mute' : 'Unmute';
        const mute = el.querySelector('[data-mute]');
        if (mute) {
            mute.setAttribute('aria-pressed', volume > 0 ? 'false' : 'true');
            paintIconButton(mute, volume > 0 ? 'volume-2' : 'speaker-off', muteLabel);
        }
        if (!volumeFocused) {
            el.querySelectorAll('[data-volume]').forEach(function (slider) {
                if (slider.value !== String(volume)) slider.value = String(volume);
            });
        }
        const active = activeDevice(devices);
        const deviceLine = !devices || !devices.length
            ? 'Device'
            : (active ? 'Active: ' + active.type + ' · ' + active.name : 'No device is active.');
        const line = el.querySelector('[data-device-line]');
        const lineText = spotifyClip(deviceLine, 48);
        if (line && line.textContent !== lineText) line.textContent = lineText;
        const head = el.querySelector('[data-device-head]');
        if (!head) return;
        const iconWrap = head.querySelector('.sp-device-icon');
        if (active) {
            const mark = spotifyDeviceIcon(active.type);
            if (!iconWrap) {
                head.insertAdjacentHTML('afterbegin', '<span class="sp-device-icon" data-type="' + escapeHtml(active.type || '') + '" aria-hidden="true">' + mark + '</span>');
            } else if (iconWrap.dataset.type !== String(active.type || '')) {
                iconWrap.dataset.type = String(active.type || '');
                iconWrap.innerHTML = mark;
            }
        } else if (iconWrap) {
            iconWrap.remove();
        }
    }

    function paintPlaylistSelect(el, playlists, playlistKey, chosenId) {
        const select = el.querySelector('[data-playlist]');
        if (!select) return;
        const options = '<option value="">Choose</option>' + playlistOptionsHtml(playlists, chosenId);
        spotifySyncSelect(select, pickerOpen(select), playlistKey, options, chosenId);
    }

    function paintDeviceLabels(select, devices) {
        if (!select || pickerOpen(select) || !select.options) return;
        const labels = {};
        (devices || []).forEach(function (device) {
            labels[String(device.id)] = spotifyDeviceLabel(device);
        });
        Array.prototype.forEach.call(select.options, function (option) {
            const label = labels[option.value];
            if (!label || option.text === label) return;
            option.text = label;
        });
    }

    function paintDeviceSelect(el, devices, deviceKey, chosenId) {
        const slot = el.querySelector('[data-device-slot]');
        if (!slot) return;
        const select = slot.querySelector('[data-device]');
        if (pickerOpen(select)) return;
        if (devices && devices.length) {
            const options = '<option value="">Choose a device</option>' + deviceOptionsHtml(devices, chosenId);
            if (!select) {
                slot.innerHTML = '<select data-device aria-label="Device">' + options + '</select>';
                const created = slot.querySelector('[data-device]');
                created.dataset.options = deviceKey;
                if (created.value !== chosenId) created.value = chosenId;
                return;
            }
            spotifySyncSelect(select, false, deviceKey, options, chosenId);
            paintDeviceLabels(select, devices);
            if (select.value !== chosenId) select.value = chosenId;
            return;
        }
        if (select) {
            slot.innerHTML = '<p class="sp-note">No devices are available. Open Spotify, then refresh.</p>';
        }
    }

    function writeShell(el, now, devices, playlists, collapsed, volume, playlistId, chosenDevice) {
        const art = artHtml(now && now.image_url ? String(now.image_url) : '');
        const title = now && now.name ? escapeHtml(now.name) : 'Nothing playing';
        const artists = escapeHtml(spotifyTrackLine(now));
        const active = activeDevice(devices);
        const deviceLine = !devices || !devices.length
            ? 'Device'
            : (active ? 'Active: ' + active.type + ' · ' + active.name : 'No device is active.');
        const deviceMark = active
            ? '<span class="sp-device-icon" data-type="' + escapeHtml(active.type || '') + '" aria-hidden="true">' + spotifyDeviceIcon(active.type) + '</span>'
            : '';
        const deviceControl = !devices || !devices.length
            ? '<p class="sp-note">No devices are available. Open Spotify, then refresh.</p>'
            : '<select data-device aria-label="Device"><option value="">Choose a device</option>' + deviceOptionsHtml(devices, chosenDevice) + '</select>';
        const playName = playing ? 'pause' : 'play';
        const repeatText = repeatMode === 'track' ? 'Repeat track' : (repeatMode === 'context' ? 'Repeat playlist' : 'Repeat off');
        const toggleLabel = collapsed ? 'Expand player' : 'Collapse player';
        const muteLabel = volume > 0 ? 'Mute' : 'Unmute';
        const elapsed = spotifyClock(now && now.progress_ms);
        const total = spotifyClock(now && now.duration_ms);
        el.innerHTML = `
            <div class="sp-stage sp-expanded-only">
                <div class="sp-stage-top">
                    <span class="sp-eyebrow">Now playing</span>
                    <span class="sp-bar-gap"></span>
                    <button type="button" data-reset>Reset</button>
                    <button type="button" data-player-off>Off</button>
                </div>
                <div class="sp-stage-art sp-expanded-visual">${spotifyRecordHtml(art, playing)}${spotifyEqualizerHtml(playing)}</div>
                <div class="sp-stage-meta">
                    <p class="sp-title">${title}</p>
                    <p class="sp-artists">${artists}</p>
                    <div class="sp-progress">
                        <input class="sp-seek" type="range" min="0" max="${now && now.duration_ms ? now.duration_ms : 0}" value="${now && now.progress_ms ? now.progress_ms : 0}" data-seek aria-label="Position">
                        <span class="sp-times"><span data-elapsed>${elapsed}</span><span data-duration>${total}</span></span>
                    </div>
                </div>
                <div class="sp-controls sp-transport-extra">
                    <button type="button" data-cmd="shuffle" class="${shuffleOn ? 'is-on' : ''}" aria-pressed="${shuffleOn ? 'true' : 'false'}" aria-label="Shuffle" title="Shuffle">${icon('shuffle')}</button>
                    <button type="button" data-cmd="repeat" class="${repeatMode === 'off' ? '' : 'is-on'}" aria-pressed="${repeatMode === 'off' ? 'false' : 'true'}" aria-label="${repeatText}" title="${repeatText}">${icon(repeatMode === 'track' ? 'repeat-one' : 'repeat')}</button>
                </div>
                <div class="sp-device sp-field">
                    <div class="sp-field-head" data-device-head>
                        ${deviceMark}<span class="sp-device-copy"><small class="sp-eyebrow">Playing on</small><span data-device-line>${escapeHtml(spotifyClip(deviceLine, 48))}</span></span>
                        <button type="button" data-change-device>Change device</button>
                        <button type="button" data-refresh-devices>Refresh</button>
                    </div>
                    <div data-device-slot>${deviceControl}</div>
                </div>
                <div class="sp-field">
                    <div class="sp-field-head"><span class="sp-eyebrow">Playlist</span></div>
                    <div class="sp-field-row">
                        <select data-playlist aria-label="Playlist"><option value="">Choose</option>${playlistOptionsHtml(playlists, playlistId)}</select>
                        <button type="button" data-play-list>Play</button>
                    </div>
                </div>
                <div class="sp-up-next">
                    <span class="sp-eyebrow">Up next</span>
                    <ol data-up-next></ol>
                </div>
                <label class="sp-volume">Vol <input type="range" min="0" max="100" value="${volume}" data-volume aria-label="Volume"></label>
                <button type="button" class="sp-expanded-only" data-queue>Queue</button>
            </div>
            <div class="sp-dock">
                <button type="button" class="sp-grip" data-drag aria-label="Move music player" title="Drag to move"></button>
                <button type="button" class="sp-art-btn" data-collapse="art">${art}</button>
                <div class="sp-dock-meta">
                    <p class="sp-title">${title}</p>
                    <p class="sp-artists">${artists}</p>
                </div>
                <div class="sp-controls">
                    ${thumbHtml('down', now)}
                    <button type="button" data-cmd="previous" aria-label="Previous" title="Previous">${icon('previous')}</button>
                    <button type="button" class="sp-play" data-cmd="${playName}" aria-label="${playing ? 'Pause' : 'Play'}" title="${playing ? 'Pause' : 'Play'}">${icon(playName)}</button>
                    <button type="button" data-cmd="next" aria-label="Next" title="Next">${icon('next')}</button>
                    ${thumbHtml('up', now)}
                    <button type="button" class="sp-queue-compact" data-queue aria-label="Queue" title="Queue">${icon('queue')}</button>
                    <div class="sp-vol-pop sp-mini-only">
                        <button type="button" data-mute aria-pressed="${volume > 0 ? 'false' : 'true'}" aria-label="${muteLabel}" title="${muteLabel}">${volumeIcon(volume)}</button>
                        <input type="range" min="0" max="100" value="${volume}" data-volume aria-label="Volume">
                    </div>
                </div>
                <div class="sp-dock-more">
                    <button type="button" data-devices aria-label="Choose device" title="Choose device">${icon('monitor')}</button>
                    <button type="button" data-collapse="chevron" aria-pressed="${collapsed ? 'true' : 'false'}" aria-label="${toggleLabel}" title="${toggleLabel}">${icon(collapsed ? 'chevron-up' : 'chevron-down')}</button>
                </div>
            </div>
            <p class="sp-sdk-note"${sdkNote ? '' : ' hidden'}></p>`;
    }

    function paintQueue(el, tracks) {
        const list = el.querySelector('[data-up-next]');
        if (!list) return;
        const rows = tracks || [];
        const key = rows.map(function (track) {
            return String(track && track.id ? track.id : '') + ':' + String(track && track.duration_ms ? track.duration_ms : 0);
        }).join('|');
        if (list.dataset.key === key) return;
        list.dataset.key = key;
        if (!rows.length) {
            list.innerHTML = '<li class="sp-note">Nothing is queued.</li>';
            return;
        }
        list.innerHTML = rows.map(function (track, index) {
            const who = track && track.artists ? track.artists.join(', ') : '';
            const n = index < 9 ? '0' + (index + 1) : String(index + 1);
            return '<li><span class="sp-q-index">' + n + '</span><p><strong>' + escapeHtml(track && track.name ? track.name : '') + '</strong><small>' + escapeHtml(who) + '</small></p><time>' + spotifyClock(track && track.duration_ms) + '</time></li>';
        }).join('');
    }

    function render(config, now, devices, playlists, queue) {
        const el = shell();
        const nextQueue = queue === undefined ? (view.queue || []) : (queue || []);
        view = { now: now || null, devices: devices || [], playlists: playlists || [], queue: nextQueue };
        if (!config.connected) {
            el.classList.remove('is-min');
            el.innerHTML = '<a class="sp-pill" href="/settings/spotify">Connect Spotify</a>';
            clamp(el);
            return;
        }
        playing = !!(now && now.is_playing);
        if (now) {
            shuffleOn = !!now.shuffle;
            if (now.repeat === 'off' || now.repeat === 'context' || now.repeat === 'track') {
                repeatMode = now.repeat;
            }
        }
        const collapsed = state.min === true;
        const active = activeDevice(devices);
        const reported = active && active.volume_percent != null ? active.volume_percent : volumeLevel;
        // Only a slider in use keeps its value. One that merely has the focus must not freeze the rest.
        const volumeFocused = Date.now() - touched.volume < SPOTIFY_TOUCH_MS;
        if (!volumeFocused) {
            volumeLevel = reported;
            if (reported > 0) mutedFrom = reported;
        }
        const volume = volumeLevel;
        const playlistKey = playlistOptionKey(playlists);
        const deviceKey = deviceOptionKey(devices);
        const playlistId = heldPlaylistId(playlists);
        const chosenDevice = heldDeviceId(devices) || (active ? String(active.id) : '');
        const playlistSelect = el.querySelector('[data-playlist]');
        if (!playlistSelect) {
            el.classList.toggle('is-min', collapsed);
            writeShell(el, now, devices, playlists, collapsed, volume, playlistId, chosenDevice);
            const createdPlaylist = el.querySelector('[data-playlist]');
            const createdDevice = el.querySelector('[data-device]');
            if (createdPlaylist) {
                createdPlaylist.dataset.options = playlistKey;
                if (createdPlaylist.value !== playlistId) createdPlaylist.value = playlistId;
            }
            if (createdDevice) {
                createdDevice.dataset.options = deviceKey;
                if (createdDevice.value !== chosenDevice) createdDevice.value = chosenDevice;
            }
        } else {
            patchLive(el, now, devices, collapsed, volume, volumeFocused);
            paintPlaylistSelect(el, playlists, playlistKey, playlistId);
            paintDeviceSelect(el, devices, deviceKey, chosenDevice);
        }
        paintQueue(el, view.queue);
        paintNote(el);
        if (!pickerOpen(el.querySelector('[data-playlist]')) && !pickerOpen(el.querySelector('[data-device]'))) clamp(el);
    }

    function escapeHtml(value) {
        return String(value == null ? '' : value)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;');
    }

    function remember() {
        try {
            sessionStorage.setItem(SESSION, JSON.stringify({ at: nowAt, now: view.now, devices: view.devices, config: config }));
        } catch (err) { /* private mode: the next page starts empty */ }
    }

    /** What the last page knew, so this one opens on the same song instead of an empty player. */
    function recall() {
        try {
            const saved = JSON.parse(sessionStorage.getItem(SESSION) || 'null');
            if (!saved || Date.now() - Number(saved.at) > 600000) return null;
            return saved;
        } catch (err) {
            return null;
        }
    }

    function draw(config) {
        const now = spotifyMoved(view.now, nowAt, Date.now());
        const host = document.getElementById('sp-player');
        if (config && isShown() && host && !host.hidden) render(config, now, view.devices, view.playlists, view.queue);
        paintTiles(now);
    }

    function setNow(now) {
        const changed = !spotifySameSong(view.now, now) || !!(view.now && view.now.is_playing) !== !!(now && now.is_playing);
        view.now = now || null;
        nowAt = Date.now();
        remember();
        if (changed) document.dispatchEvent(new CustomEvent('ld-spotify-now', { detail: { now: view.now } }));
    }

    async function quietly(path) {
        try {
            return await api('GET', path);
        } catch (err) {
            // Spotify asks for a pause when it is read too often. Reading on makes the pause longer.
            if (err.status === 429) quietUntil = Date.now() + 30000;
            return null;
        }
    }

    /** Read the song first and show it at once. The slower lists follow, and only when they are due. */
    async function refresh(config, force) {
        const mine = ++turn;
        const started = Date.now();
        const answer = await quietly('/spotify/player');
        // A newer read or a tap since then knows better.
        if (mine !== turn) return;
        // With no answer, the last song known stays. An empty player would be a guess.
        if (answer) setNow(answer.now);
        draw(config);
        if (!isShown()) return;
        if (force || started - devicesAt >= DEVICES_MS) {
            const found = await quietly('/spotify/devices');
            if (found) {
                view.devices = found.devices || [];
                devicesAt = started;
            }
        }
        if (!playlistsAt || started - playlistsAt >= PLAYLISTS_MS) {
            const found = await quietly('/spotify/playlists');
            if (found) {
                view.playlists = found.playlists || [];
                playlistsAt = started;
            }
        }
        const song = String((view.now && view.now.uri) || '');
        if (!state.min && (force || queueFor !== song)) {
            const found = await quietly('/spotify/queue');
            if (found) {
                view.queue = found.queue || [];
                queueFor = song;
            }
        }
        draw(config);
    }

    /** Spotify can take a second or two to report a command, so look more than once. */
    function chase() {
        chasing.forEach(window.clearTimeout);
        chasing = [300, 1200, 3000].map(function (wait) {
            return window.setTimeout(function () { refresh(config, false); }, wait);
        });
    }

    /** Show a play or pause at once. A song change waits for its name. */
    function expect(playingNow) {
        turn += 1;
        if (view.now) {
            view.now = Object.assign({}, spotifyMoved(view.now, nowAt, Date.now()), { is_playing: playingNow });
            nowAt = Date.now();
        }
        draw(config);
    }

    async function toggle() {
        const was = !!(view.now && view.now.is_playing);
        expect(!was);
        try {
            if (!await command(was ? 'pause' : 'play')) expect(was);
        } catch (err) {
            expect(was);
            throw err;
        }
    }

    async function rate(rating) {
        const now = view.now;
        if (!now || !now.uri || now.rating === rating) return;
        const before = now.rating || null;
        const mark = function (value) {
            // The song can have changed while the answer was on its way.
            if (spotifySameSong(view.now, now)) view.now = Object.assign({}, view.now, { rating: value });
            remember();
            draw(config);
        };
        turn += 1;
        mark(rating);
        try {
            const saved = await api('POST', '/spotify/rate', { uri: now.uri, rating: rating, name: now.name, artists: now.artists, playlist_id: now.playlist_id || null });
            if (window.DashboardToast) window.DashboardToast.show(saved.summary || 'Saved.', 'ok');
        } catch (err) {
            mark(before);
            throw err;
        }
    }

    function tick() {
        if (document.hidden || dragging || !view.now || !view.now.is_playing) return;
        draw(config);
        const left = Number(view.now.duration_ms || 0) - (Number(view.now.progress_ms || 0) + Date.now() - nowAt);
        const song = String(view.now.uri || '');
        // The song is over, so do not wait for the next read to name the new one.
        if (view.now.duration_ms && left <= 0 && ending !== song + nowAt) {
            ending = song + nowAt;
            window.setTimeout(function () { refresh(config, false); }, 700);
        }
    }

    async function command(name, body) {
        const sent = await spotifySend(name, body || {}, function (action, payload) {
            return api('POST', '/spotify/playback/' + action, payload);
        }, askDevice, function () {
            return new Promise(function (done) { window.setTimeout(done, 700); });
        });
        if (sdkReason === 'command') {
            sdkNote = '';
            sdkReason = '';
            const host = document.getElementById('sp-player');
            if (host) paintNote(host);
        }
        return sent;
    }

    // The Music page sends its own play buttons through here, so both ask the same way.
    window.SpotifyDevice = { send: function (name, body) { return command(name, body).then(function (sent) { chase(); return sent; }); } };

    let answerDevice = null;

    function closeDevices(id) {
        const modal = document.getElementById('sp-device-modal');
        if (modal) modal.remove();
        if (!document.querySelector('.app-modal:not(.hidden)')) document.body.classList.remove('app-modal-open');
        const answer = answerDevice;
        answerDevice = null;
        if (answer) answer(id || '');
    }

    async function listDevices(modal) {
        const box = modal.querySelector('[data-device-choices]');
        box.innerHTML = '<p class="sp-note">Looking for devices…</p>';
        let found = [];
        try {
            found = ((await api('GET', '/spotify/devices')).devices || []).filter(function (device) { return device.id; });
        } catch (err) {
            box.innerHTML = '<p class="sp-note" role="alert">' + escapeHtml(err.message) + '</p>';
            return;
        }
        box.innerHTML = found.length
            ? found.map(function (device) {
                return '<button type="button" class="btn sp-device-choice" data-choose-device="' + escapeHtml(device.id) + '">' + escapeHtml(device.name || device.type || 'Device') + '</button>';
            }).join('')
            : '<p class="sp-note">No device is on. Open Spotify on a phone, computer, or speaker, then look again.</p>';
        const first = box.querySelector('button');
        if (first) first.focus();
    }

    function askDevice() {
        closeDevices('');
        return new Promise(function (resolve) {
            answerDevice = resolve;
            const modal = document.createElement('div');
            modal.id = 'sp-device-modal';
            modal.className = 'app-modal';
            modal.setAttribute('role', 'dialog');
            modal.setAttribute('aria-modal', 'true');
            modal.setAttribute('aria-labelledby', 'sp-device-title');
            modal.innerHTML = '<div class="app-modal-backdrop" data-close></div>'
                + '<div class="app-modal-panel surface">'
                + '<div class="sp-queue-head"><h2 id="sp-device-title">Play on which device?</h2>'
                + '<button type="button" class="app-modal-close" data-close aria-label="Close">×</button></div>'
                + '<div class="sp-device-choices" data-device-choices aria-live="polite"></div>'
                + '<button type="button" class="btn" data-look-again>Look again</button></div>';
            document.body.appendChild(modal);
            document.body.classList.add('app-modal-open');
            modal.addEventListener('click', function (event) {
                const pick = event.target.closest('[data-choose-device]');
                if (pick) {
                    wakeSdk();
                    closeDevices(pick.dataset.chooseDevice);
                } else if (event.target.closest('[data-look-again]')) {
                    listDevices(modal);
                } else if (event.target.closest('[data-close]')) {
                    closeDevices('');
                }
            });
            modal.querySelector('.app-modal-close').focus();
            listDevices(modal);
        });
    }

    function showCommandError(err) {
        const message = err && err.message ? String(err.message) : 'Spotify request failed.';
        sdkReason = 'command';
        sdkNote = message;
        const host = document.getElementById('sp-player');
        if (host) paintNote(host);
    }

    async function sendVolume(value) {
        const level = Math.max(0, Math.min(100, Math.round(Number(value))));
        if (!Number.isFinite(level)) return;
        volumeLevel = level;
        if (level > 0) mutedFrom = level;
        window.clearTimeout(volumeTimer);
        volumeTimer = null;
        await command('volume', { volume_percent: level });
    }

    function closeQueue() {
        const modal = document.getElementById('sp-queue-modal');
        if (modal) modal.remove();
        if (!document.querySelector('.app-modal')) {
            document.body.classList.remove('app-modal-open');
        }
    }

    async function openQueue() {
        const data = await api('GET', '/spotify/queue');
        closeQueue();
        const rows = (data.queue || []).map(function (track) {
            const who = track && track.artists ? track.artists.join(', ') : '';
            return '<li><span class="sp-title">' + escapeHtml(track.name) + '</span><span class="sp-artists">' + escapeHtml(who) + '</span></li>';
        }).join('');
        const modal = document.createElement('div');
        modal.id = 'sp-queue-modal';
        modal.className = 'app-modal';
        modal.setAttribute('role', 'dialog');
        modal.setAttribute('aria-modal', 'true');
        modal.setAttribute('aria-labelledby', 'sp-queue-title');
        modal.innerHTML = '<div class="app-modal-backdrop" data-close></div>'
            + '<div class="app-modal-panel surface">'
            + '<div class="sp-queue-head"><h2 id="sp-queue-title">Queue</h2>'
            + '<button type="button" class="app-modal-close" data-close aria-label="Close">×</button></div>'
            + (rows ? '<ol class="sp-queue-list">' + rows + '</ol>' : '<p class="sp-note">Nothing is queued.</p>')
            + '</div>';
        document.body.appendChild(modal);
        document.body.classList.add('app-modal-open');
        modal.addEventListener('click', function (event) {
            if (event.target.closest('[data-close]')) closeQueue();
        });
        const closeBtn = modal.querySelector('.app-modal-close');
        if (closeBtn) closeBtn.focus();
    }

    function wakeSdk() {
        if (player && typeof player.activateElement === 'function') {
            try { player.activateElement(); } catch (err) { /* already active */ }
        }
    }

    function bind(config) {
        const el = shell();
        el.addEventListener('click', async function (event) {
            const button = event.target.closest('button');
            if (!button) return;
            wakeSdk();
            if (button.dataset.drag !== undefined) return;
            if (button.dataset.collapse !== undefined) {
                state.min = !state.min;
                saveState();
                render(config, view.now, view.devices, view.playlists);
                if (!state.min) refresh(config, true);
                return;
            }
            if (button.dataset.devices !== undefined) {
                if (state.min) {
                    state.min = false;
                    saveState();
                    render(config, view.now, view.devices, view.playlists);
                }
                refresh(config, true).then(function () {
                    const select = el.querySelector('[data-device]');
                    if (select) select.focus();
                });
                return;
            }
            if (button.dataset.reset !== undefined) {
                state.x = null;
                state.y = null;
                clamp(el);
                saveState();
                return;
            }
            if (button.dataset.playerOff !== undefined) {
                setOn(false);
                return;
            }
            if (button.dataset.changeDevice !== undefined) {
                spotifyChangeDevice(el, function () { return refresh(config, true); });
                return;
            }
            if (button.dataset.refreshDevices !== undefined) {
                refresh(config, true);
                return;
            }
            try {
                if (button.dataset.rate) {
                    await rate(button.dataset.rate);
                    return;
                }
                if (button.dataset.cmd === 'play' || button.dataset.cmd === 'pause') {
                    // Without a device, Spotify uses the active one. Naming this browser would pull the music here.
                    await toggle();
                    notePick('device', '');
                } else if (button.dataset.cmd) {
                    const map = { next: 'next', previous: 'previous', shuffle: 'shuffle', repeat: 'repeat' };
                    const action = map[button.dataset.cmd];
                    if (action === 'shuffle') await command('shuffle', { state: !shuffleOn });
                    else if (action === 'repeat') {
                        const nextMode = repeatMode === 'off' ? 'context' : (repeatMode === 'context' ? 'track' : 'off');
                        await command('repeat', { state: nextMode });
                    } else if (action) await command(action);
                } else if (button.dataset.playList !== undefined) {
                    const select = el.querySelector('[data-playlist]');
                    if (select && select.value) {
                        if (!await command('play', { playlist_id: Number(select.value) })) return;
                        notePick('playlist', '');
                        notePick('device', '');
                        select.value = '';
                    }
                } else if (button.dataset.queue !== undefined) {
                    await openQueue();
                } else if (button.dataset.mute !== undefined) {
                    const next = volumeLevel > 0 ? 0 : (mutedFrom > 0 ? mutedFrom : 50);
                    if (volumeLevel > 0) mutedFrom = volumeLevel;
                    el.querySelectorAll('[data-volume]').forEach(function (slider) {
                        slider.value = String(next);
                    });
                    await sendVolume(next);
                    button.innerHTML = volumeIcon(next);
                    button.setAttribute('aria-label', next > 0 ? 'Mute' : 'Unmute');
                    button.setAttribute('title', next > 0 ? 'Mute' : 'Unmute');
                    button.setAttribute('aria-pressed', next > 0 ? 'false' : 'true');
                    return;
                }
            } catch (err) {
                showCommandError(err);
            }
            chase();
        });
        el.addEventListener('input', function (event) {
            if (event.target.matches('[data-seek]')) touched.seek = Date.now();
            if (!event.target.matches('[data-volume]')) return;
            touched.volume = Date.now();
            const value = Number(event.target.value);
            if (Number.isFinite(value)) volumeLevel = value;
            el.querySelectorAll('[data-volume]').forEach(function (slider) {
                if (slider !== event.target) slider.value = event.target.value;
            });
            const mute = el.querySelector('[data-mute]');
            if (mute && Number.isFinite(value)) {
                mute.innerHTML = volumeIcon(value);
                mute.setAttribute('aria-label', value > 0 ? 'Mute' : 'Unmute');
                mute.setAttribute('title', value > 0 ? 'Mute' : 'Unmute');
                mute.setAttribute('aria-pressed', value > 0 ? 'false' : 'true');
            }
            window.clearTimeout(volumeTimer);
            volumeTimer = window.setTimeout(function () {
                sendVolume(value).catch(showCommandError);
            }, 300);
        });
        el.addEventListener('change', async function (event) {
            try {
                if (event.target.matches('[data-seek]')) {
                    const position = Number(event.target.value);
                    touched.seek = 0;
                    turn += 1;
                    if (view.now) {
                        view.now = Object.assign({}, view.now, { progress_ms: position });
                        nowAt = Date.now();
                    }
                    await command('seek', { position_ms: position });
                } else if (event.target.matches('[data-volume]')) {
                    touched.volume = Date.now();
                    window.clearTimeout(volumeTimer);
                    await sendVolume(Number(event.target.value));
                    el.querySelectorAll('[data-volume]').forEach(function (slider) {
                        if (slider !== event.target) slider.value = event.target.value;
                    });
                    const mute = el.querySelector('[data-mute]');
                    if (mute) {
                        const level = Number(event.target.value);
                        mute.innerHTML = volumeIcon(level);
                        mute.setAttribute('aria-label', level > 0 ? 'Mute' : 'Unmute');
                        mute.setAttribute('title', level > 0 ? 'Mute' : 'Unmute');
                        mute.setAttribute('aria-pressed', level > 0 ? 'false' : 'true');
                    }
                    return;
                } else if (event.target.matches('[data-playlist]')) {
                    notePick('playlist', event.target.value);
                    return;
                } else if (event.target.matches('[data-device]')) {
                    notePick('device', event.target.value);
                    if (event.target.value) await command('transfer', { device_id: event.target.value });
                }
            } catch (err) {
                showCommandError(err);
            }
            window.setTimeout(function () { refresh(config, true); }, 400);
        });
        el.addEventListener('focusin', function (event) {
            if (event.target.matches('[data-playlist]')) touchPick('playlist');
            else if (event.target.matches('[data-device]')) touchPick('device');
        });
        el.addEventListener('pointerdown', function (event) {
            if (event.target.matches('[data-playlist]')) touchPick('playlist');
            else if (event.target.matches('[data-device]')) touchPick('device');
        });
        el.addEventListener('pointerdown', function (event) {
            const handle = event.target.closest('[data-drag]');
            if (!handle) return;
            const pressed = event.target.closest('button, a, input, select, label');
            if (pressed && pressed !== handle) return;
            event.preventDefault();
            dragging = true;
            handle.classList.add('is-dragging');
            el.classList.add('is-dragging');
            if (handle.setPointerCapture) {
                try { handle.setPointerCapture(event.pointerId); } catch (err) { /* already released */ }
            }
            const startX = event.clientX;
            const startY = event.clientY;
            const originX = el.offsetLeft;
            const originY = el.offsetTop;
            function move(ev) {
                if (!dragging) return;
                state.x = originX + ev.clientX - startX;
                state.y = originY + ev.clientY - startY;
                clamp(el);
                saveState();
            }
            function up() {
                if (!dragging) return;
                dragging = false;
                handle.classList.remove('is-dragging');
                el.classList.remove('is-dragging');
                clamp(el);
                saveState();
                handle.removeEventListener('pointermove', move);
                handle.removeEventListener('pointerup', up);
                handle.removeEventListener('pointercancel', up);
            }
            handle.addEventListener('pointermove', move);
            handle.addEventListener('pointerup', up);
            handle.addEventListener('pointercancel', up);
        });
    }

    function onSdkFailure(eventName) {
        return function (payload) {
            const message = payload && payload.message ? String(payload.message) : '';
            const reason = spotifySdkReason(eventName, message);
            if (sdkReady && reason === 'autoplay') {
                setSdk('autoplay');
            } else if (!sdkReady) {
                setSdk(reason, reason === 'auth' || reason === 'init' ? message : '');
            } else if (reason !== 'autoplay') {
                setSdk(reason, reason === 'auth' || reason === 'init' ? message : '');
            }
            const el = document.getElementById('sp-player');
            if (el) paintNote(el);
        };
    }

    function connectSdk() {
        player = new window.Spotify.Player({
            name: PLAYER_NAME,
            getOAuthToken: function (cb) {
                api('GET', '/spotify/playback/token').then(function (data) {
                    cb(data.access_token);
                }).catch(function () {
                    setSdk('token');
                    const el = document.getElementById('sp-player');
                    if (el) paintNote(el);
                });
            },
            volume: 0.5,
        });
        player.addListener('ready', function () {
            sdkReady = true;
            sdkNote = '';
            sdkReason = '';
            const el = document.getElementById('sp-player');
            if (el) paintNote(el);
            if (config) refresh(config, true);
        });
        // This browser is the speaker, so it hears of a new song before Spotify's web answer does.
        player.addListener('player_state_changed', chase);
        player.addListener('authentication_error', onSdkFailure('authentication_error'));
        player.addListener('account_error', onSdkFailure('account_error'));
        player.addListener('initialization_error', onSdkFailure('initialization_error'));
        player.addListener('playback_error', onSdkFailure('playback_error'));
        player.connect();
    }

    function startSdk(config) {
        if (player || sdkReady) return;
        const missing = config && config.missing_playback_scopes;
        if (missing && missing.length) {
            setSdk('scope');
            const el = document.getElementById('sp-player');
            if (el) paintNote(el);
            return;
        }
        if (!window.isSecureContext) {
            setSdk('https');
            const el = document.getElementById('sp-player');
            if (el) paintNote(el);
            return;
        }
        window.onSpotifyWebPlaybackSDKReady = connectSdk;
        if (window.Spotify && window.Spotify.Player) {
            connectSdk();
            return;
        }
        const script = document.createElement('script');
        script.src = 'https://sdk.scdn.co/spotify-player.js';
        script.async = true;
        script.onerror = function () {
            setSdk('script');
            const el = document.getElementById('sp-player');
            if (el) paintNote(el);
        };
        document.head.appendChild(script);
    }

    let config = null;
    let started = false;

    function isShown() {
        if (state.shown !== null) return state.shown;
        return !!(config && config.connected && config.enabled);
    }

    function paintToggles() {
        const on = isShown();
        document.querySelectorAll('[data-player-toggle]').forEach(function (btn) {
            btn.setAttribute('aria-pressed', on ? 'true' : 'false');
            if (btn.hasAttribute('data-player-icon')) {
                // The top bar offers it once there is an account to play from.
                btn.hidden = !(config && config.connected);
                btn.title = on ? 'Hide the Spotify player' : 'Show the Spotify player';
                btn.setAttribute('aria-label', btn.title);
                return;
            }
            btn.textContent = on ? 'Player on' : 'Player off';
        });
    }

    function hidePlayer() {
        const el = document.getElementById('sp-player');
        if (el) el.hidden = true;
    }

    function showPlayer() {
        if (!config) return;
        const el = shell();
        el.hidden = false;
        render(config, spotifyMoved(view.now, nowAt, Date.now()), view.devices, view.playlists);
        if (!started) {
            bind(config);
            started = true;
        }
        if (!config.connected) return;
        startSdk(config);
        refresh(config, true);
    }

    /** The song is read while something on the page shows it: the player, or a tile. */
    function wanted() {
        return !!(config && config.connected) && !document.hidden && !dragging && Date.now() >= quietUntil
            && (isShown() || !!document.querySelector('[data-np]'));
    }

    function follow() {
        if (pollTimer) return;
        pollTimer = window.setInterval(function () { if (wanted()) refresh(config, false); }, POLL_MS);
        window.setInterval(tick, 1000);
        const back = function () { if (wanted()) refresh(config, false); };
        document.addEventListener('visibilitychange', back);
        window.addEventListener('pageshow', function (event) { if (event.persisted) back(); });
        // A tile that was just put on the page has what the server knew. This has the newer answer.
        document.addEventListener('ld-now-tile', function () { if (nowAt) paintTiles(spotifyMoved(view.now, nowAt, Date.now())); });
    }

    function setOn(on) {
        state.shown = !!on;
        saveState();
        paintToggles();
        if (isShown()) showPlayer();
        else hidePlayer();
    }

    async function boot() {
        const icons = loadLucideIcons();
        const saved = recall();
        await icons;
        if (saved && saved.config) {
            config = saved.config;
            view.now = saved.now || null;
            view.devices = saved.devices || [];
            nowAt = Number(saved.at);
            paintToggles();
            paintTiles(spotifyMoved(view.now, nowAt, Date.now()));
            if (isShown()) showPlayer();
        }
        try {
            const fresh = await api('GET', '/spotify/player-config');
            const same = JSON.stringify(fresh) === JSON.stringify(config);
            config = fresh;
            remember();
            paintToggles();
            if (!same || !saved) {
                if (isShown()) showPlayer();
                else hidePlayer();
            }
        } catch (err) {
            paintToggles();
            if (!config) return;
        }
        follow();
        if (wanted() && !isShown()) refresh(config, false);
    }

    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape' && document.getElementById('sp-device-modal')) {
            event.preventDefault();
            closeDevices('');
            return;
        }
        if (event.key === 'Escape' && document.getElementById('sp-queue-modal')) {
            event.preventDefault();
            closeQueue();
        }
    });
    document.addEventListener('click', function (event) {
        const btn = event.target.closest('[data-player-toggle]');
        if (!btn) return;
        event.preventDefault();
        setOn(!isShown());
    });
    document.addEventListener('click', async function (event) {
        const button = event.target.closest('[data-np-cmd], [data-np-rate]');
        if (!button) return;
        event.preventDefault();
        wakeSdk();
        try {
            if (button.dataset.npRate) {
                await rate(button.dataset.npRate);
                return;
            }
            if (button.dataset.npCmd === 'toggle') await toggle();
            else await command(button.dataset.npCmd);
        } catch (err) {
            showCommandError(err);
            if (window.DashboardToast) window.DashboardToast.show(err.message || 'Spotify request failed.', 'error');
        }
        chase();
    });
    document.addEventListener('ld-spotify-player', function (event) {
        setOn(!!(event.detail && event.detail.on));
    });
    window.addEventListener('resize', function () {
        const el = document.getElementById('sp-player');
        if (!el || el.hidden) return;
        clamp(el);
    });

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', boot);
    } else {
        boot();
    }
})();
