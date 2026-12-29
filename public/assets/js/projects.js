/**
 * Project hub list and detail. The forms post pointers. Files stay where they are.
 */
'use strict';

(function () {
    const root = document.getElementById('projects-app');
    if (!root || !window.LD) {
        return;
    }

    const errorEl = document.getElementById('project-error');

    function showError(err) {
        if (!errorEl) {
            return;
        }
        window.GlassShell.fail(errorEl, err);
    }

    function clearError() {
        if (!errorEl) {
            return;
        }
        errorEl.textContent = '';
        errorEl.classList.add('hidden');
    }

    function esc(value) {
        return window.LD.esc(value);
    }

    const kindHint = {
        github: 'owner/repo or https://github.com/owner/repo',
        vault: 'Vault page title',
        dropbox: '/Path/in/Dropbox',
        link: 'https://…',
        snippet: 'Text to keep on this hub',
    };

    function syncLinkFields() {
        const kind = document.getElementById('project-link-kind');
        const label = document.getElementById('project-link-target-label');
        const input = document.getElementById('project-link-target');
        const ref = document.getElementById('project-link-ref-wrap');
        if (!kind || !label || !input) {
            return;
        }
        const value = kind.value;
        label.textContent = value === 'snippet' ? 'Snippet' : (value === 'dropbox' ? 'Path' : (value === 'vault' ? 'Page title' : (value === 'link' ? 'URL' : 'Repository')));
        input.placeholder = kindHint[value] || '';
        if (value === 'snippet') {
            input.maxLength = 4000;
        } else {
            input.maxLength = 500;
        }
        if (ref) {
            ref.classList.toggle('hidden', value !== 'vault');
        }
    }

    function linkList(title, rows, render) {
        const items = (rows || []).map(render).join('');
        return '<section class="g-panel w2"><div class="g-panel-head"><h2 class="g-panel-title">' + esc(title) + '</h2></div>'
            + (items ? '<ul class="hub-list g-home-list">' + items + '</ul>' : '<p class="g-empty">None yet.</p>') + '</section>';
    }

    function removeButton(id) {
        return ' <button type="button" class="g-linkbtn project-link-remove" data-id="' + esc(id) + '">Remove</button>';
    }

    function renderHub(project) {
        const heading = document.getElementById('project-heading');
        const summary = document.getElementById('project-summary');
        const board = document.getElementById('project-board');
        if (heading) {
            heading.textContent = project.name;
        }
        if (summary) {
            summary.textContent = project.summary || '';
        }
        if (board) {
            board.href = '/todos?view=board&project_id=' + encodeURIComponent(project.id);
        }
        document.title = project.name + ' · Projects';
        const sections = project.sections || {};
        const hub = document.getElementById('project-hub');
        if (!hub) {
            return;
        }
        const pointer = function (row, extra) {
            const href = row.href ? '<a class="link" href="' + esc(row.href) + '">' + esc(row.label) + '</a>' : esc(row.label);
            return '<li>' + href + extra + removeButton(row.id) + '</li>';
        };
        hub.innerHTML = [
            linkList('GitHub', sections.github, function (row) {
                return pointer(row, '');
            }),
            linkList('Vault', sections.vault, function (row) {
                return pointer(row, '');
            }),
            linkList('Dropbox', sections.dropbox, function (row) {
                return '<li><span>' + esc(row.label) + '</span><p class="g-cap">' + esc(row.target || '') + '</p>' + removeButton(row.id) + '</li>';
            }),
            linkList('Links', sections.link, function (row) {
                return pointer(row, '');
            }),
            linkList('Snippets', sections.snippet, function (row) {
                return '<li><strong>' + esc(row.label) + '</strong><pre class="hub-snippet mono text-xs">' + esc(row.target || '') + '</pre>' + removeButton(row.id) + '</li>';
            }),
            linkList('Todos', project.todos, function (row) {
                const href = '/todos?view=board&project_id=' + encodeURIComponent(project.id);
                return '<li><a class="link" href="' + href + '">' + esc(row.title) + '</a> <span class="g-cap">' + esc(row.status) + '</span></li>';
            }),
        ].join('');
        hub.querySelectorAll('.project-link-remove').forEach(function (button) {
            button.addEventListener('click', function () {
                const ask = window.AppModal && window.AppModal.confirm
                    ? window.AppModal.confirm({
                        title: 'Remove link',
                        message: 'The file or page itself stays where it is.',
                        confirmLabel: 'Remove',
                        danger: true,
                    })
                    : Promise.resolve(window.confirm('Remove this link?'));
                ask.then(function (ok) {
                    if (!ok) {
                        return;
                    }
                    window.LD.api.post('/projects/' + project.id + '/links/' + button.getAttribute('data-id') + '/delete', { confirm: true })
                        .then(function (data) { renderHub(data.project); clearError(); })
                        .catch(showError);
                });
            });
        });
        const edit = document.getElementById('project-edit-form');
        if (edit) {
            edit.elements.name.value = project.name;
            edit.elements.summary.value = project.summary || '';
            edit.dataset.id = String(project.id);
        }
    }

    function loadHub() {
        const slug = root.getAttribute('data-slug') || '';
        window.LD.api.get('/projects/slug/' + encodeURIComponent(slug))
            .then(function (data) { renderHub(data.project); })
            .catch(showError);
    }

    function loadIndex() {
        const list = document.getElementById('project-list');
        window.LD.api.get('/projects')
            .then(function (data) {
                const rows = data.projects || [];
                if (!list) {
                    return;
                }
                if (!rows.length) {
                    list.innerHTML = '<p class="g-empty">No projects yet. Start one to keep its repo, notes, and tasks together.</p>';
                    return;
                }
                list.innerHTML = rows.map(function (project) {
                    return '<a class="g-panel g-card-link" href="' + esc(project.href) + '"><h2>' + esc(project.name) + '</h2>' + (project.summary ? '<p>' + esc(project.summary) + '</p>' : '')
                        + '<small>' + esc(project.open_todos) + (Number(project.open_todos) === 1 ? ' open task, ' : ' open tasks, ') + esc(project.link_count) + (Number(project.link_count) === 1 ? ' link' : ' links') + '</small></a>';
                }).join('');
            })
            .catch(showError);
    }

    if (root.getAttribute('data-page') === 'hub') {
        document.getElementById('project-link-kind')?.addEventListener('change', syncLinkFields);
        syncLinkFields();
        document.getElementById('project-edit-form')?.addEventListener('submit', function (event) {
            event.preventDefault();
            const form = event.currentTarget;
            clearError();
            window.LD.api.post('/projects/' + form.dataset.id, {
                name: form.elements.name.value,
                summary: form.elements.summary.value,
            }).then(function (data) {
                if (data.project && data.project.slug && data.project.slug !== root.getAttribute('data-slug')) {
                    window.location.href = data.project.href;
                    return;
                }
                renderHub(data.project);
                window.GlassShell.closeModal('project-edit-modal');
            }).catch(showError);
        });
        document.getElementById('project-delete')?.addEventListener('click', function () {
            const form = document.getElementById('project-edit-form');
            if (!form || !form.dataset.id) {
                return;
            }
            const ask = window.AppModal && window.AppModal.confirm
                ? window.AppModal.confirm({
                    title: 'Delete project',
                    message: 'Tasks stay on the todo lists.',
                    confirmLabel: 'Delete',
                    danger: true,
                })
                : Promise.resolve(window.confirm('Delete this project? Tasks stay on the todo lists.'));
            ask.then(function (ok) {
                if (!ok) {
                    return;
                }
                window.LD.api.post('/projects/' + form.dataset.id + '/delete', { confirm: true })
                    .then(function () { window.location.href = '/projects'; })
                    .catch(showError);
            });
        });
        document.getElementById('project-link-form')?.addEventListener('submit', function (event) {
            event.preventDefault();
            const form = event.currentTarget;
            const edit = document.getElementById('project-edit-form');
            if (!edit || !edit.dataset.id) {
                return;
            }
            const body = {
                kind: form.elements.kind.value,
                label: form.elements.label.value,
                target: form.elements.target.value,
            };
            if (form.elements.ref_id && form.elements.ref_id.value.trim() !== '') {
                body.ref_id = Number(form.elements.ref_id.value);
            }
            clearError();
            window.LD.api.post('/projects/' + edit.dataset.id + '/links', body)
                .then(function (data) {
                    form.reset();
                    syncLinkFields();
                    window.GlassShell.closeModal('project-link-modal');
                    renderHub(data.project);
                })
                .catch(showError);
        });
        loadHub();
        return;
    }

    document.getElementById('project-create')?.addEventListener('submit', function (event) {
        event.preventDefault();
        const form = event.currentTarget;
        clearError();
        window.LD.api.post('/projects', {
            name: form.elements.name.value,
            summary: form.elements.summary.value,
        }).then(function (data) {
            if (data.project && data.project.href) {
                window.location.href = data.project.href;
            }
        }).catch(showError);
    });
    loadIndex();
})();
