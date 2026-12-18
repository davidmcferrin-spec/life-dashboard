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

    function githubPath(query) {
        var text = String(query || '').trim();
        if (!text) return '/repos/github';
        return '/repos/github?q=' + encodeURIComponent(text);
    }

    function visibilityLabel(repo) {
        var vis = String(repo && repo.visibility || '').toLowerCase();
        if (vis === 'public') return 'Public';
        if (vis === 'internal') return 'Private';
        if (vis === 'private' || (repo && repo.private)) return 'Private';
        return 'Public';
    }

    function localPath(repo) {
        if (!repo || repo.path == null) return '';
        return String(repo.path).trim();
    }

    function manualCloneNote(result) {
        var path = localPath(result);
        return path ? 'Cloned to ' + path + '.' : 'Cloned.';
    }

    function githubCloneNote(repo, result) {
        var label = String(repo && repo.owner || '') + '/' + String(repo && repo.name || '');
        var path = localPath(result);
        return path ? 'Cloned ' + label + ' to ' + path + '.' : 'Cloned ' + label + '.';
    }

    root.RepoDesk = {
        pushBody: pushBody,
        fileLists: fileLists,
        githubPath: githubPath,
        visibilityLabel: visibilityLabel,
        localPath: localPath,
        manualCloneNote: manualCloneNote,
        githubCloneNote: githubCloneNote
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
    var githubList = page.querySelector('[data-github-list]');
    var githubNote = page.querySelector('[data-github-note]');
    var githubQuery = page.querySelector('[data-github-q]');
    var githubRefresh = page.querySelector('[data-github-refresh]');
    var deleteModal = document.querySelector('[data-delete-modal]');
    var moveModal = document.querySelector('[data-move-modal]');
    var repoRoot = page.getAttribute('data-repo-root') || '/srv/dev/sandbox';
    var openName = '';
    var icons = {};
    var githubGen = 0;
    var githubTimer = 0;
    var pendingDelete = '';
    var pendingMove = '';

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
        ['folder', 'git-compare', 'refresh-cw', 'check', 'trash-2', 'pencil'].forEach(function (name) {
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

    function showPath(article, repo) {
        var el = article.querySelector('[data-path]');
        if (!el) return;
        var path = localPath(repo);
        el.textContent = path;
        el.hidden = path === '';
    }

    function card(repo) {
        var article = document.createElement('article');
        article.className = 'repo-card';
        article.setAttribute('data-repo', repo.name);
        article.innerHTML = ''
            + '<div class="repo-card-row">'
            + '<button type="button" class="repo-card-head" data-toggle>'
            + '<span class="repo-icon" data-icon="folder">' + icon('folder') + '</span>'
            + '<span><span class="repo-name">' + esc(repo.name) + '</span>'
            + '<span class="repo-path" data-path' + (localPath(repo) ? '' : ' hidden') + '>' + esc(localPath(repo)) + '</span>'
            + '<span class="repo-meta" data-meta>' + meta(repo) + '</span></span>'
            + '</button>'
            + '<div class="repo-card-tools">'
            + '<button type="button" class="btn repo-icon-btn" data-move><span class="repo-icon" data-icon="pencil">' + icon('pencil') + '</span>Move</button>'
            + '<button type="button" class="btn repo-icon-btn" data-delete><span class="repo-icon" data-icon="trash-2">' + icon('trash-2') + '</span>Delete</button>'
            + '</div></div>'
            + '<div class="repo-detail" data-detail hidden></div>';
        article.querySelector('[data-toggle]').addEventListener('click', function () {
            openName = openName === repo.name ? '' : repo.name;
            paintOpen();
        });
        article.querySelector('[data-move]').addEventListener('click', function () {
            openMove(repo.name);
        });
        article.querySelector('[data-delete]').addEventListener('click', function () {
            openDelete(repo.name);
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
                refresh(article, name, true);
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
            refresh(article, name);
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
            showPath(article, repo);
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
            showPath(article, repo);
        });
        listEl.querySelectorAll('[data-repo]').forEach(function (article) {
            var name = article.getAttribute('data-repo');
            if (!seen[name]) {
                if (openName === name) openName = '';
                article.remove();
            }
        });
        listNote.textContent = repos.length ? '' : 'No repositories in ' + repoRoot + ' yet.';
        paintOpen();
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
        api.post('/repos/clone', body).then(function (result) {
            cloneNote.textContent = manualCloneNote(result);
            form.repo.value = '';
            form.name.value = '';
            load();
            loadGithub();
        }).catch(function (err) {
            cloneNote.textContent = err && err.message ? err.message : 'Clone did not work.';
        });
    });

    function openModal(modal) {
        if (!modal) return;
        modal.classList.remove('hidden');
        document.body.classList.add('app-modal-open');
    }

    function closeModal(modal) {
        if (!modal) return;
        modal.classList.add('hidden');
        if (!document.querySelector('.app-modal:not(.hidden)')) {
            document.body.classList.remove('app-modal-open');
        }
    }

    function bindModal(modal) {
        if (!modal) return;
        modal.addEventListener('click', function (event) {
            if (event.target.closest('[data-close]')) closeModal(modal);
        });
    }

    function openDelete(name) {
        pendingDelete = name;
        deleteModal.querySelector('[data-delete-path]').textContent = repoRoot + '/' + name;
        deleteModal.querySelector('[data-delete-note]').textContent = '';
        var confirmBtn = deleteModal.querySelector('[data-delete-confirm]');
        confirmBtn.disabled = false;
        openModal(deleteModal);
    }

    function openMove(name) {
        pendingMove = name;
        var form = moveModal.querySelector('[data-move-form]');
        form.name.value = name;
        form.destination.value = '';
        moveModal.querySelector('[data-move-note]').textContent = '';
        form.querySelector('[type="submit"]').disabled = false;
        openModal(moveModal);
    }

    deleteModal.querySelector('[data-delete-confirm]').addEventListener('click', function () {
        var button = this;
        var note = deleteModal.querySelector('[data-delete-note]');
        var name = pendingDelete;
        if (!name) return;
        button.disabled = true;
        note.textContent = '';
        api.post('/repos/' + encodeURIComponent(name) + '/delete', { confirm: true }).then(function () {
            closeModal(deleteModal);
            if (openName === name) openName = '';
            load();
            loadGithub();
        }).catch(function (err) {
            button.disabled = false;
            note.textContent = err && err.message ? err.message : 'Delete did not work.';
        });
    });

    moveModal.querySelector('[data-move-form]').addEventListener('submit', function (event) {
        event.preventDefault();
        var form = event.currentTarget;
        var note = moveModal.querySelector('[data-move-note]');
        var button = form.querySelector('[type="submit"]');
        var name = pendingMove;
        if (!name) return;
        var body = { confirm: true };
        var next = form.name.value.trim();
        var destination = form.destination.value.trim();
        if (next) body.name = next;
        if (destination) body.destination = destination;
        button.disabled = true;
        note.textContent = '';
        api.post('/repos/' + encodeURIComponent(name) + '/move', body).then(function () {
            closeModal(moveModal);
            if (openName === name) openName = '';
            load();
            loadGithub();
        }).catch(function (err) {
            button.disabled = false;
            note.textContent = err && err.message ? err.message : 'Move did not work.';
        });
    });

    function updatedLabel(value) {
        if (!value) return '';
        var date = new Date(value);
        if (isNaN(date.getTime())) return String(value);
        return date.toLocaleDateString(undefined, { year: 'numeric', month: 'short', day: 'numeric' });
    }

    function githubCard(repo) {
        var article = document.createElement('article');
        article.className = 'repo-card';
        var label = visibilityLabel(repo);
        var bits = [];
        if (repo.default_branch) bits.push(repo.default_branch);
        if (repo.updated_at) bits.push('Updated ' + updatedLabel(repo.updated_at));
        if (repo.cloned && repo.directory) bits.push(repo.directory);
        var action = repo.cloned
            ? '<span class="repo-badge is-cloned"><span class="repo-icon" data-icon="check">' + icon('check') + '</span>Cloned</span>'
            : '<button type="button" class="btn" data-github-clone>Clone</button>';
        article.innerHTML = ''
            + '<div class="repo-github-row repo-card-row">'
            + '<div class="repo-github-main">'
            + '<span class="repo-name">' + esc(repo.full_name || (repo.owner + '/' + repo.name)) + '</span>'
            + (repo.description ? '<p class="repo-desc">' + esc(repo.description) + '</p>' : '')
            + '<span class="repo-meta"><span class="repo-badge">' + esc(label) + '</span>' + esc(bits.join(' · ')) + '</span>'
            + '</div>'
            + '<div class="repo-card-tools">' + action + '</div>'
            + '</div>';
        var cloneBtn = article.querySelector('[data-github-clone]');
        if (cloneBtn) {
            cloneBtn.addEventListener('click', function () {
                cloneGithub(repo, cloneBtn);
            });
        }
        return article;
    }

    function paintGithub(payload) {
        if (payload && payload.root) repoRoot = payload.root;
        githubList.innerHTML = '';
        if (!payload || payload.configured === false) {
            var message = payload && payload.error ? payload.error : 'Save a GitHub token under Settings, AI connections.';
            githubNote.innerHTML = esc(message) + ' <a href="/settings/agents#github-repos">Settings, AI connections</a>';
            return;
        }
        var repos = payload.repos || [];
        githubNote.textContent = repos.length ? '' : (payload.q ? 'No GitHub repositories match that filter.' : 'No GitHub repositories on the allowlist.');
        repos.forEach(function (repo) {
            githubList.appendChild(githubCard(repo));
        });
    }

    function loadGithub() {
        var gen = ++githubGen;
        if (githubRefresh) githubRefresh.disabled = true;
        var path = githubPath(githubQuery ? githubQuery.value : '');
        return api.get(path).then(function (payload) {
            if (gen !== githubGen) return;
            paintGithub(payload);
        }).catch(function (err) {
            if (gen !== githubGen) return;
            githubList.innerHTML = '';
            githubNote.textContent = err && err.message ? err.message : 'GitHub repositories could not be loaded.';
        }).then(function () {
            if (gen === githubGen && githubRefresh) githubRefresh.disabled = false;
        });
    }

    function cloneGithub(repo, button) {
        button.disabled = true;
        githubNote.textContent = '';
        var cloned = null;
        api.post('/repos/clone', { owner: repo.owner, repo: repo.name }).then(function (result) {
            cloned = result;
            load();
            return loadGithub();
        }).then(function () {
            githubNote.textContent = githubCloneNote(repo, cloned);
        }).catch(function (err) {
            button.disabled = false;
            githubNote.textContent = err && err.message ? err.message : 'Clone did not work.';
        });
    }

    if (githubQuery) {
        githubQuery.addEventListener('input', function () {
            root.clearTimeout(githubTimer);
            githubTimer = root.setTimeout(loadGithub, 250);
        });
    }
    if (githubRefresh) {
        githubRefresh.addEventListener('click', function () {
            loadGithub();
        });
    }
    bindModal(deleteModal);
    bindModal(moveModal);
    document.addEventListener('keydown', function (event) {
        if (event.key !== 'Escape') return;
        if (deleteModal && !deleteModal.classList.contains('hidden')) closeModal(deleteModal);
        if (moveModal && !moveModal.classList.contains('hidden')) closeModal(moveModal);
    });

    loadIcons();
    load();
    loadGithub();
    root.setInterval(load, 4000);
}(typeof window !== 'undefined' ? window : globalThis));
