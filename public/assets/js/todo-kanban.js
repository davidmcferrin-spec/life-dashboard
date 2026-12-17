/**
 * Board view for /todos. Columns are the existing statuses.
 * A move posts status (and project, when the drop lane names one) to the todo row.
 */
(function (root, factory) {
    const api = factory();
    if (typeof module !== 'undefined' && module.exports) {
        module.exports = api;
    }
    if (root) {
        root.TodoKanban = api;
    }
})(typeof window !== 'undefined' ? window : null, function () {
    const VIEW_KEY = 'todo_page_view';
    const STATUSES = ['open', 'completed', 'archived'];
    const LABELS = { open: 'Open', completed: 'Done', archived: 'Archived' };

    function chooseView(urlView, stored) {
        const url = String(urlView || '').trim();
        if (url === 'board' || url === 'list') {
            return url;
        }
        const saved = String(stored || '').trim();
        if (saved === 'board' || saved === 'list') {
            return saved;
        }
        return 'list';
    }

    function isBoard(view) {
        return view === 'board';
    }

    function movePayload(status, sortOrder, projectTouched, projectId, projectName) {
        const body = { status: status };
        if (sortOrder != null && sortOrder !== '') {
            body.sort_order = Number(sortOrder);
        }
        if (projectTouched) {
            body.project_id = projectId == null || projectId === '' ? null : Number(projectId);
        } else if (projectName) {
            body.project = String(projectName);
        }
        return body;
    }

    function columnsOf(board) {
        if (!board) {
            return [];
        }
        if (Array.isArray(board.lanes)) {
            return board.lanes;
        }
        return [{ key: 'all', label: '', project_id: null, columns: board.columns || [] }];
    }

    function readStored(storage) {
        if (!storage || typeof storage.getItem !== 'function') {
            return '';
        }
        try {
            return storage.getItem(VIEW_KEY) || '';
        } catch (err) {
            return '';
        }
    }

    function writeStored(storage, value) {
        if (!storage || typeof storage.setItem !== 'function') {
            return false;
        }
        try {
            storage.setItem(VIEW_KEY, String(value));
            return true;
        } catch (err) {
            return false;
        }
    }

    function esc(value) {
        return String(value == null ? '' : value)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;');
    }

    function cardHtml(item) {
        const options = STATUSES.map(function (status) {
            const selected = item.status === status ? ' selected' : '';
            return '<option value="' + status + '"' + selected + '>' + LABELS[status] + '</option>';
        }).join('');
        const list = item.list_name ? '<p class="mono text-xs text-faint">' + esc(item.list_name) + '</p>' : '';
        const project = item.project ? '<p class="mono text-xs text-faint">' + esc(item.project) + '</p>' : '';
        return '<article class="kanban-card" draggable="true" data-id="' + esc(item.id) + '" data-status="' + esc(item.status) + '" tabindex="0">'
            + '<h3>' + esc(item.title) + '</h3>'
            + list
            + project
            + '<div class="kanban-move"><label class="mono text-xs text-faint">Move <select class="input mono text-xs todo-move-status" aria-label="Move ' + esc(item.title) + '">'
            + options
            + '</select></label></div></article>';
    }

    function laneAssignment(lane) {
        const key = lane && lane.key ? String(lane.key) : '';
        if (key === 'none' || key.indexOf('id:') === 0) {
            return {
                touched: true,
                projectId: lane && lane.project_id != null ? String(lane.project_id) : '',
                projectName: '',
            };
        }
        if (key.indexOf('name:') === 0) {
            return {
                touched: false,
                projectId: '',
                projectName: lane && lane.label ? String(lane.label) : '',
            };
        }
        return { touched: false, projectId: '', projectName: '' };
    }

    function columnHtml(column, lane) {
        const cards = (column.items || []).map(cardHtml).join('');
        const assignment = laneAssignment(lane);
        return '<section class="kanban-column" data-status="' + esc(column.status) + '" data-project-id="' + esc(assignment.projectId) + '" data-project-touched="' + (assignment.touched ? '1' : '0') + '" data-project-name="' + esc(assignment.projectName) + '">'
            + '<h2>' + esc(column.label || LABELS[column.status] || column.status) + '</h2>'
            + '<div class="kanban-list">' + (cards || '<p class="board-empty mono text-xs">Empty</p>') + '</div>'
            + '</section>';
    }

    function boardHtml(board) {
        const lanes = columnsOf(board);
        if (board && Array.isArray(board.lanes)) {
            return '<div class="kanban-lanes">' + lanes.map(function (lane) {
                const columns = (lane.columns || []).map(function (column) {
                    return columnHtml(column, lane);
                }).join('');
                return '<section><h2 class="kanban-lane-title">' + esc(lane.label) + '</h2><div class="kanban-board">' + columns + '</div></section>';
            }).join('') + '</div>';
        }
        const columns = (board && board.columns) || [];
        return '<div class="kanban-board">' + columns.map(function (column) {
            return columnHtml(column, null);
        }).join('') + '</div>';
    }

    function fillProjects(select, projects, current) {
        if (!select) {
            return;
        }
        const options = ['<option value="">All projects</option>', '<option value="none">Unassigned</option>'];
        (projects || []).forEach(function (project) {
            options.push('<option value="' + esc(project.id) + '">' + esc(project.name) + '</option>');
        });
        select.innerHTML = options.join('');
        select.value = current || '';
        if (select.value !== (current || '')) {
            select.value = '';
        }
    }

    function bind(container, onMove) {
        if (!container) {
            return;
        }
        container.querySelectorAll('.todo-move-status').forEach(function (select) {
            select.addEventListener('change', function () {
                const card = select.closest('[data-id]');
                if (!card) {
                    return;
                }
                onMove(card.getAttribute('data-id'), movePayload(select.value, null, false, null));
            });
        });
        let dragged = null;
        container.querySelectorAll('.kanban-card').forEach(function (card) {
            card.addEventListener('dragstart', function (event) {
                dragged = card;
                if (event.dataTransfer) {
                    event.dataTransfer.setData('text/plain', card.getAttribute('data-id') || '');
                    event.dataTransfer.effectAllowed = 'move';
                }
            });
            card.addEventListener('dragend', function () {
                dragged = null;
            });
        });
        container.querySelectorAll('.kanban-column').forEach(function (column) {
            column.addEventListener('dragover', function (event) {
                event.preventDefault();
                column.classList.add('drag-over');
            });
            column.addEventListener('dragleave', function () {
                column.classList.remove('drag-over');
            });
            column.addEventListener('drop', function (event) {
                event.preventDefault();
                column.classList.remove('drag-over');
                const id = (event.dataTransfer && event.dataTransfer.getData('text/plain')) || (dragged && dragged.getAttribute('data-id'));
                if (!id) {
                    return;
                }
                const cards = column.querySelectorAll('.kanban-card');
                onMove(id, movePayload(
                    column.getAttribute('data-status'),
                    cards.length,
                    column.getAttribute('data-project-touched') === '1',
                    column.getAttribute('data-project-id'),
                    column.getAttribute('data-project-name')
                ));
            });
        });
    }

    return {
        VIEW_KEY: VIEW_KEY,
        STATUSES: STATUSES,
        LABELS: LABELS,
        chooseView: chooseView,
        isBoard: isBoard,
        movePayload: movePayload,
        columnsOf: columnsOf,
        boardHtml: boardHtml,
        fillProjects: fillProjects,
        bind: bind,
        readStored: readStored,
        writeStored: writeStored,
    };
});
