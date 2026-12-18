(function (root) {
    'use strict';

    function pushBody(confirmed) {
        return { confirm: confirmed === true };
    }

    function fileLists(repo) {
        return [
            ['Staged', repo.staged],
            ['Unstaged', repo.unstaged],
            ['Untracked', repo.untracked]
        ];
    }

    root.RepoDesk = {
        pushBody: pushBody,
        fileLists: fileLists
    };

    if (typeof document === 'undefined') {
        return;
    }

    var page = document.querySelector('[data-repos]');
    if (!page || !root.LD || !root.LD.api) {
        return;
    }

    var api = root.LD.api;
    var listEl = page.querySelector('[data-list]');
    var listNote = page.querySelector('[data-list-note]');
    var cloneNote = page.querySelector('[data-clone-note]');
    var openName = '';
    var icons = {};

    function esc(value) {
        return String(value == null ? '' : value)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;');
    }

    function icon(name) {
        return icons[name] || '';
    }

    function loadIcons() {
        ['folder', 'git-compare'].forEach(function (name) {
            fetch('/assets/vendor/lucide/' + name + '.svg', { credentials: 'same-origin' })
                .then(function (res) { return res.ok ? res.text() : ''; })
                .then(function (text) {
                    icons[name] = text;
                    page.querySelectorAll('[data-icon="' + name + '"]').forEach(function (slot) {
                        slot.innerHTML = text;
                    });
                })
                .catch(function () {});
        });
    }

    function meta(repo) {
        if (repo.error) {
            return esc(repo.error);
        }
        var bits = [];
        bits.push(repo.branch || 'no branch');
        bits.push(repo.dirty ? 'dirty' : 'clean');
        if (repo.head) bits.push(repo.head);
        if (repo.ahead != null || repo.behind != null) {
            bits.push((repo.ahead || 0) + ' ahead / ' + (repo.behind || 0) + ' behind');
        }
        if (repo.remote) bits.push(repo.remote);
        return bits.map(esc).join(' · ');
    }

    function card(repo) {
        var article = document.createElement('article');
        article.className = 'repo-card';
        article.setAttribute('data-repo', repo.name);
        article.innerHTML = ''
            + '<button type="button" class="repo-card-head" data-toggle>'
            + '<span class="repo-icon" data-icon="folder">' + icon('folder') + '</span>'
            + '<span><span class="repo-name">' + esc(repo.name) + '</span>'
            + '<span class="repo-meta" data-meta>' + meta(repo) + '</span></span>'
            + '</button>'
            + '<div class="repo-detail" data-detail hidden></div>';
        article.querySelector('[data-toggle]').addEventListener('click', function () {
            openName = openName === repo.name ? '' : repo.name;
            paintOpen();
        });
        return article;
    }

    function paintOpen() {
        listEl.querySelectorAll('[data-repo]').forEach(function (article) {
            var name = article.getAttribute('data-repo');
            var open = name === openName;
            article.classList.toggle('is-open', open);
            var detail = article.querySelector('[data-detail]');
            if (!open) {
                detail.hidden = true;
                return;
            }
            if (detail.getAttribute('data-built') === name) {
                detail.hidden = false;
                return;
            }
            detail.hidden = false;
            detail.setAttribute('data-built', name);
            detail.innerHTML = ''
                + '<p class="repo-note" data-status-note></p>'
                + '<div data-files></div>'
                + '<div class="repo-actions">'
                + '<button type="button" class="btn" data-act="fetch">Fetch</button>'
                + '<button type="button" class="btn" data-act="pull">Pull</button>'
                + '<input class="input" name="branch" placeholder="Branch" spellcheck="false">'
                + '<button type="button" class="btn" data-act="checkout">Checkout</button>'
                + '<button type="button" class="btn" data-act="branch">New branch</button>'
                + '</div>'
                + '<form class="platform-form" data-commit>'
                + '<label class="settings-field">Message<input class="input" name="message" autocomplete="off"></label>'
                + '<label class="settings-field">Paths<textarea class="input" name="paths" rows="3" placeholder="One file per line, or leave blank to commit what is staged"></textarea></label>'
                + '<button type="submit" class="btn">Commit</button>'
                + '</form>'
                + '<form class="repo-actions" data-push>'
                + '<label class="flex items-center gap-2 text-sm"><input type="checkbox" name="confirm"> Confirm push</label>'
                + '<button type="submit" class="btn">Push branch</button>'
                + '</form>'
                + '<pre class="repo-diff platform-card" data-diff></pre>';
            bind(article, name);
        });
    }

    function note(article, text) {
        var el = article.querySelector('[data-status-note]');
        if (el) el.textContent = text || '';
    }

    function bind(article, name) {
        article.querySelector('[data-act="fetch"]').addEventListener('click', function () {
            act(article, name, '/repos/' + encodeURIComponent(name) + '/fetch', {});
        });
        article.querySelector('[data-act="pull"]').addEventListener('click', function () {
            act(article, name, '/repos/' + encodeURIComponent(name) + '/pull', {});
        });
        article.querySelector('[data-act="checkout"]').addEventListener('click', function () {
            var branch = article.querySelector('[name="branch"]').value.trim();
            act(article, name, '/repos/' + encodeURIComponent(name) + '/checkout', { branch: branch });
        });
        article.querySelector('[data-act="branch"]').addEventListener('click', function () {
            var branch = article.querySelector('[name="branch"]').value.trim();
            act(article, name, '/repos/' + encodeURIComponent(name) + '/branch', { branch: branch });
        });
        article.querySelector('[data-commit]').addEventListener('submit', function (event) {
            event.preventDefault();
            var message = article.querySelector('[name="message"]').value;
            var raw = article.querySelector('[name="paths"]').value;
            var paths = raw.split('\n').map(function (line) { return line.trim(); }).filter(Boolean);
            var body = { message: message };
            if (paths.length) body.paths = paths;
            act(article, name, '/repos/' + encodeURIComponent(name) + '/commit', body);
        });
        article.querySelector('[data-push]').addEventListener('submit', function (event) {
            event.preventDefault();
            var confirmed = article.querySelector('[name="confirm"]').checked === true;
            if (!confirmed) {
                note(article, 'Push needs confirmation.');
                return;
            }
            act(article, name, '/repos/' + encodeURIComponent(name) + '/push', pushBody(true));
        });
    }

    function act(article, name, path, body) {
        note(article, '');
        api.post(path, body).then(function () {
            return refresh(article, name);
        }).catch(function (err) {
            note(article, err && err.message ? err.message : 'That did not work.');
        });
    }

    var refreshGen = 0;

    function refresh(article, name, quiet) {
        var gen = ++refreshGen;
        return api.get('/repos/' + encodeURIComponent(name)).then(function (repo) {
            if (gen !== refreshGen) return null;
            var metaEl = article.querySelector('[data-meta]');
            if (metaEl) metaEl.innerHTML = meta(repo);
            var files = article.querySelector('[data-files]');
            if (!files) return null;
            files.innerHTML = fileLists(repo).map(function (pair) {
                var rows = pair[1] || [];
                if (!rows.length) return '';
                return '<h3 class="section-title">' + esc(pair[0]) + '</h3><ul class="repo-files">'
                    + rows.map(function (file) { return '<li class="mono">' + esc(file) + '</li>'; }).join('')
                    + '</ul>';
            }).join('');
            return api.get('/repos/' + encodeURIComponent(name) + '/diff?which=unstaged');
        }).then(function (diff) {
            if (!diff || gen !== refreshGen) return;
            var pre = article.querySelector('[data-diff]');
            if (pre && document.activeElement !== pre) {
                pre.textContent = diff.diff || '';
            }
        }).catch(function (err) {
            if (quiet || gen !== refreshGen) return;
            note(article, err && err.message ? err.message : 'That repository could not be read.');
        });
    }

    function sync(repos) {
        var seen = {};
        repos.forEach(function (repo) {
            seen[repo.name] = true;
            var article = listEl.querySelector('[data-repo="' + CSS.escape(repo.name) + '"]');
            if (!article) {
                listEl.appendChild(card(repo));
                return;
            }
            var metaEl = article.querySelector('[data-meta]');
            if (metaEl) metaEl.innerHTML = meta(repo);
        });
        listEl.querySelectorAll('[data-repo]').forEach(function (article) {
            var name = article.getAttribute('data-repo');
            if (!seen[name]) {
                if (openName === name) openName = '';
                article.remove();
            }
        });
        listNote.textContent = repos.length ? '' : 'No repositories in /srv/dev yet.';
        paintOpen();
        if (!openName) return;
        var open = listEl.querySelector('[data-repo="' + CSS.escape(openName) + '"]');
        var detail = open && open.querySelector('[data-detail]');
        if (detail && detail.getAttribute('data-built') === openName) {
            refresh(open, openName, true);
        }
    }

    function load() {
        api.get('/repos').then(function (payload) {
            sync(payload.repos || []);
        }).catch(function (err) {
            listNote.textContent = err && err.message ? err.message : 'Repositories could not be loaded.';
        });
    }

    page.querySelector('[data-clone]').addEventListener('submit', function (event) {
        event.preventDefault();
        var form = event.currentTarget;
        cloneNote.textContent = '';
        var body = {
            owner: form.owner.value.trim(),
            repo: form.repo.value.trim()
        };
        if (form.name.value.trim()) body.name = form.name.value.trim();
        if (form.add_to_allowlist.checked) body.add_to_allowlist = true;
        api.post('/repos/clone', body).then(function () {
            cloneNote.textContent = 'Cloned.';
            form.repo.value = '';
            form.name.value = '';
            load();
        }).catch(function (err) {
            cloneNote.textContent = err && err.message ? err.message : 'Clone did not work.';
        });
    });

    loadIcons();
    load();
    root.setInterval(load, 4000);
}(typeof window !== 'undefined' ? window : globalThis));
