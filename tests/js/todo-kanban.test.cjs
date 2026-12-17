'use strict';

const assert = require('node:assert/strict');
const test = require('node:test');
const board = require('../../public/assets/js/todo-kanban.js');

test('the board view is optional and the list stays the default', () => {
    assert.equal(board.chooseView('board', 'list'), 'board');
    assert.equal(board.chooseView('', 'board'), 'board');
    assert.equal(board.chooseView('grid', 'list'), 'list');
    assert.equal(board.chooseView(null, null), 'list');
    assert.equal(board.isBoard('board'), true);
    assert.equal(board.isBoard('list'), false);
});

test('a card move names the status and only the project the drop asked for', () => {
    assert.deepEqual(board.movePayload('completed', 2, false, null), {
        status: 'completed',
        sort_order: 2,
    });
    assert.deepEqual(board.movePayload('open', null, true, 4), {
        status: 'open',
        project_id: 4,
    });
    assert.deepEqual(board.movePayload('archived', '', true, ''), {
        status: 'archived',
        project_id: null,
    });
});

test('lanes and columns render the same tasks', () => {
    const html = board.boardHtml({
        columns: [
            { status: 'open', label: 'Open', items: [{ id: 9, title: 'Add the board', status: 'open', list_name: 'Work', project: 'Hub' }] },
            { status: 'completed', label: 'Done', items: [] },
            { status: 'archived', label: 'Archived', items: [] },
        ],
    });
    assert.match(html, /data-id="9"/);
    assert.match(html, /data-status="completed"/);
    assert.match(html, /Add the board/);
    assert.doesNotMatch(html, /<script/);

    const lanes = board.columnsOf({
        lanes: [{ key: 'id:4', label: 'Hub', project_id: 4, columns: [] }],
    });
    assert.equal(lanes[0].project_id, 4);
});
