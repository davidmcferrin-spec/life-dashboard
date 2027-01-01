/**
 * Vault editor. Storage stays Markdown; the preview is generated here.
 */
'use strict';

(function () {
    const { api, esc, fmt } = window.LD;
    const shell = document.querySelector('.brain-shell');
    const tree = document.getElementById('brain-tree');
    tree.setAttribute('role', 'tree');
    tree.setAttribute('aria-label', 'Vault folders');
    const titleEl = document.getElementById('brain-title');
    const bodyEl = document.getElementById('brain-body');
    const preview = document.getElementById('brain-preview');
    const kindEl = document.getElementById('brain-kind');
    const statusEl = document.getElementById('brain-status');
    const linksEl = document.getElementById('brain-links');
    const backsEl = document.getElementById('brain-backlinks');
    const revsEl = document.getElementById('brain-revs');
    const crumbsEl = document.getElementById('brain-crumbs');
    const moveEl = document.getElementById('brain-move');
    const stage = document.querySelector('.brain-stage');
    const redlineBox = document.getElementById('brain-redline');
    const redlineView = document.getElementById('brain-redline-view');
    const redlineSummary = document.getElementById('brain-redline-summary');
    const revCurrent = document.getElementById('brain-rev-current');
    const revRestore = document.getElementById('brain-rev-restore');
    const REDLINE_KEY = 'ld_vault_redline';
    const AUTOSAVE_MS = 600;

    const RECENT_SHOWN = 5;

    let pages = [];
    // Every page, while a search or a folder narrows the list. Links are checked against it.
    let everyPage = [];
    let folders = [];
    let current = null;
    let dirty = false;
    let viewing = null;
    let stash = null;
    let dirtyBeforeView = false;
    let activeFolder = null;
    let didExpand = false;
    let treeCursor = '';
    let savedSnapshot = '';
    let saveTimer = null;
    let saving = false;
    let queued = false;
    let saveTail = Promise.resolve();
    let sourceMode = false;
    let blockEditor = null;
    let applyingHistory = false;
    let composing = false;
    const undoStack = window.BrainUndo && typeof window.BrainUndo.create === 'function'
        ? window.BrainUndo.create()
        : null;
    let favorites = [];
    let recents = [];
    let switcherIndex = 0;
    let switcherTimer = null;
    let hoverTimer = null;
    const expanded = new Set();
    const expandedPages = new Set();
    let rootOpen = true;
    const pageCache = new Map();
    const split = document.getElementById('brain-split');
    try {
        redlineBox.checked = localStorage.getItem(REDLINE_KEY) === '1';
    } catch (err) {
        redlineBox.checked = false;
    }

    function blocksReady() {
        const host = optional('brain-blocks');
        return !!(host && window.BrainBlocks && typeof window.BrainBlocks.mount === 'function');
    }

    function ensureEditor() {
        const host = optional('brain-blocks');
        if (!blocksReady()) return null;
        if (!blockEditor) {
            blockEditor = window.BrainBlocks.mount(host, {
                pages: () => everyPage,
                onUploadImage(file) {
                    const form = new FormData();
                    form.append('file', file);
                    return api.postForm('/pages/images', form).then((res) => res.image);
                },
                onError(err) {
                    setStatus(err && err.message ? err.message : 'The image upload failed.');
                },
                onChange(markdown, meta) {
                    if (bodyEl.value === markdown) return;
                    bodyEl.value = markdown;
                    paintPreview(markdown);
                    paintTags(markdown);
                    paintOutline(markdown);
                    recordHistory(meta && meta.kind === 'type' ? 'type' : 'struct');
                    scheduleAutosave();
                },
            });
        }
        return blockEditor;
    }

    function setView(mode) {
        if (mode === 'source') {
            sourceMode = true;
            mode = 'edit';
        } else if (mode === 'edit' || mode === 'preview') {
            sourceMode = false;
        }
        const previewing = mode === 'preview';
        const host = optional('brain-blocks');
        const useBlocks = mode === 'edit' && !sourceMode && blocksReady();
        document.querySelectorAll('[data-brain-tab]').forEach((item) => {
            const on = item.dataset.brainTab === mode;
            item.classList.toggle('is-active', on);
            item.setAttribute('aria-pressed', on ? 'true' : 'false');
        });
        bodyEl.hidden = previewing || useBlocks;
        if (host) host.hidden = !useBlocks;
        preview.hidden = !previewing;
        stage.classList.toggle('is-preview', previewing);
        stage.classList.toggle('is-blocks', useBlocks);
        split.style.gridTemplateColumns = '1fr';
        if (previewing) renderMarkdown(bodyEl.value);
        if (useBlocks) {
            const editor = ensureEditor();
            if (editor) {
                editor.setLocked(bodyEl.readOnly === true);
                editor.load(bodyEl.value);
            }
        }
    }

    setView('preview');

    function setStatus(text) {
        statusEl.textContent = text || '';
    }

    function optional(id) {
        return typeof document.querySelector === 'function' ? document.querySelector('#' + id) : null;
    }

    function iconHtml(id) {
        const source = optional(id);
        return source && source.innerHTML ? source.innerHTML : '';
    }

    // A note that does not open with its own title gets one, so the title shows once.
    function paintPreview(raw) {
        const text = String(raw == null ? '' : raw);
        const own = /^\s*#\s+\S/.test(text);
        const title = current && !own ? '<h1 class="brain-page-title">' + esc(titleEl.value) + '</h1>' : '';
        preview.innerHTML = title + window.BrainMarkdown.render(text, everyPage, { tick: current && !viewing });
    }

    function renderMarkdown(raw) {
        paintPreview(raw);
        const host = optional('brain-blocks');
        if (blockEditor && host && host.hidden === false && blockEditor.markdown() !== String(raw == null ? '' : raw)) {
            blockEditor.load(String(raw == null ? '' : raw));
        }
        if (blockEditor && typeof blockEditor.setLocked === 'function') blockEditor.setLocked(bodyEl.readOnly === true);
        if (typeof preview.querySelectorAll === 'function') {
            preview.querySelectorAll('h2, h3, h4, h5, h6').forEach((node, index) => {
                if (typeof node.setAttribute === 'function') node.setAttribute('id', 'brain-h-' + index);
            });
        }
        paintTags(raw);
        paintOutline(raw);
    }

    function addTag(tags, seen, name) {
        const clean = String(name || '').replace(/^#/, '').trim();
        if (!/^[A-Za-z][\w-]{0,40}$/.test(clean)) return;
        const key = clean.toLowerCase();
        if (seen.has(key)) return;
        seen.add(key);
        tags.push(clean);
    }

    function tagsFrom(raw) {
        const tags = [];
        const seen = new Set();
        const text = String(raw || '').replace(/\r\n/g, '\n');
        const fm = text.match(/^---\n([\s\S]*?)\n---\n?/);
        let body = text;
        if (fm) {
            body = text.slice(fm[0].length);
            const inline = fm[1].match(/^tags:\s*(.+)$/m);
            if (inline) inline[1].split(',').forEach((name) => addTag(tags, seen, name));
            const list = fm[1].match(/^tags:\s*\n((?:[ \t]*-[ \t]+.+\n?)*)/m);
            if (list) list[1].split('\n').forEach((line) => addTag(tags, seen, line.replace(/^[ \t]*-[ \t]+/, '')));
        }
        let fence = false;
        body.split('\n').forEach((line) => {
            if (/^```/.test(line)) {
                fence = !fence;
                return;
            }
            if (fence || /^#{1,6}\s/.test(line)) return;
            const re = /(^|[\s(])#([A-Za-z][\w-]{0,40})\b/g;
            let match;
            while ((match = re.exec(line))) addTag(tags, seen, match[2]);
        });
        return tags;
    }

    function headingsOf(raw) {
        const items = [];
        let fence = false;
        String(raw || '').replace(/\r\n/g, '\n').split('\n').forEach((line) => {
            if (/^```/.test(line)) {
                fence = !fence;
                return;
            }
            if (fence) return;
            const match = /^(#{2,6})\s+(.+)$/.exec(line);
            if (!match) return;
            const text = match[2].replace(/[`*_]/g, '').trim();
            if (text) items.push({ level: match[1].length, text });
        });
        return items;
    }

    function paintTags(raw) {
        const el = optional('brain-tags');
        if (!el) return;
        const tags = tagsFrom(raw);
        el.innerHTML = tags.length
            ? tags.map((tag) => `<span class="brain-chip">${esc(tag)}</span>`).join('')
            : '<p class="ld-meta">No tags.</p>';
    }

    function paintOutline(raw) {
        const el = optional('brain-outline');
        if (!el) return;
        const items = headingsOf(raw);
        el.innerHTML = items.length
            ? items.map((item, index) => `<button type="button" class="brain-outline" data-outline="${index}" data-level="${item.level}">${esc(item.text)}</button>`).join('')
            : '<p class="ld-meta">No outline.</p>';
    }

    function paintBacklinks(links) {
        const rows = links || [];
        const count = optional('brain-back-count');
        if (count) count.textContent = rows.length ? '· ' + rows.length : '';
        const icon = iconHtml('brain-icon-link');
        const chevron = iconHtml('brain-icon-chevron');
        backsEl.innerHTML = rows.map((link) =>
            `<a class="brain-back" href="/brain?page=${Number(link.id)}"><span class="brain-ctx-icon" aria-hidden="true">${icon}</span><span class="brain-tree-label">${esc(link.title)}</span><span class="brain-ctx-chevron" aria-hidden="true">${chevron}</span></a>`
        ).join('') || '<p class="ld-meta">No backlinks.</p>';
    }

    function paintMentions(rows) {
        const el = optional('brain-mentions');
        if (!el) return;
        const items = rows || [];
        if (!items.length) {
            el.innerHTML = '';
            return;
        }
        el.innerHTML = '<p class="brain-kicker">Unlinked mentions</p>' + items.map((link) =>
            `<button type="button" class="brain-back" data-mention="${Number(link.id)}">${esc(link.title)}</button>`
        ).join('');
    }

    function paintFavorite(page) {
        const button = optional('brain-favorite');
        if (!button) return;
        const on = !!(page && page.favorite);
        button.setAttribute('aria-pressed', on ? 'true' : 'false');
        button.textContent = on ? '★' : '☆';
        button.disabled = !page;
    }

    function pinLayout() {
        let narrow = false;
        let coarse = false;
        try {
            narrow = window.matchMedia('(max-width: 900px)').matches;
            coarse = window.matchMedia('(pointer: coarse) and (max-width: 1200px)').matches;
        } catch (err) {
            narrow = false;
            coarse = false;
        }
        return { narrow: narrow, coarse: coarse };
    }

    function pinStorage() {
        try {
            return window.localStorage;
        } catch (err) {
            return null;
        }
    }

    function drawerStorage() {
        try {
            return window.localStorage;
        } catch (err) {
            return null;
        }
    }

    function drawerViewport() {
        try {
            const width = window.innerWidth || document.documentElement.clientWidth;
            return Number(width) || 1200;
        } catch (err) {
            return 1200;
        }
    }

    function drawerMeasure() {
        const pane = optional('brain-tree-pane');
        if (!pane || typeof pane.getBoundingClientRect !== 'function') return 0;
        try {
            const rect = pane.getBoundingClientRect();
            return rect && rect.width ? rect.width : 0;
        } catch (err) {
            return 0;
        }
    }

    let pinControl = null;

    function pinsControl() {
        const host = optional('brain-pins');
        if (!host || !window.BrainPins || typeof window.BrainPins.mount !== 'function') return null;
        if (!pinControl) {
            pinControl = window.BrainPins.mount(host, {
                storage: pinStorage,
                layout: pinLayout,
                favorites: () => favorites,
                recent: () => {
                    const favIds = new Set(favorites.map((page) => page.id));
                    return recents.filter((page) => !favIds.has(page.id)).slice(0, RECENT_SHOWN);
                },
                chevron: () => treeIcon('brain-icon-chevron'),
                onOpen: (id) => openPage(id).catch((err) => setStatus(err.message)),
            });
        }
        return pinControl;
    }

    function paintPins() {
        const host = optional('brain-pins');
        if (!host) return;
        const favIds = new Set(favorites.map((page) => page.id));
        const recent = recents.filter((page) => !favIds.has(page.id)).slice(0, RECENT_SHOWN);
        if (!favorites.length && !recent.length) {
            host.hidden = true;
            host.innerHTML = '';
            return;
        }
        const control = pinsControl();
        if (!control) {
            host.hidden = true;
            return;
        }
        host.hidden = false;
        control.paint(favorites, recent, treeIcon('brain-icon-chevron'));
    }

    function linksFromGraph(page, graph) {
        if (!page || !graph || !Array.isArray(graph.edges) || !Array.isArray(graph.nodes)) return null;
        const id = Number(page.id);
        const titles = new Map();
        graph.nodes.forEach((node) => titles.set(Number(node.id), node.title));
        const rows = [];
        const seen = new Set();
        graph.edges.forEach((edge) => {
            if (Number(edge.to) !== id) return;
            const from = Number(edge.from);
            if (!titles.has(from) || seen.has(from)) return;
            seen.add(from);
            rows.push({ id: from, title: titles.get(from) });
        });
        rows.sort((a, b) => String(a.title).localeCompare(String(b.title)));
        return rows;
    }

    function refreshBacklinks(page) {
        api.get('/pages/graph').then((graph) => {
            if (!current || !page || current.id !== page.id) return;
            const rows = linksFromGraph(page, graph);
            if (rows) paintBacklinks(rows);
        }).catch(() => {});
    }

    function revisionDay(stamp) {
        const at = new Date(String(stamp).replace(' ', 'T').replace(/(Z|[+-]\d\d:?\d\d)?$/, (zone) => zone || 'Z'));
        if (Number.isNaN(at.getTime())) return '';
        return at.toLocaleString(undefined, { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' });
    }

    function savedLine(page) {
        if (!page || !page.updated_at) return '';
        const day = fmt && fmt.monthDay ? fmt.monthDay(String(page.updated_at).slice(0, 10)) : String(page.updated_at).slice(0, 10);
        return 'Updated ' + day;
    }

    function paintSaved(page) {
        const line = savedLine(page);
        if (!line) {
            statusEl.textContent = '';
            return;
        }
        statusEl.innerHTML = esc(line) + ' · <span class="brain-saved">Saved automatically</span>';
    }

    function paintSaving(page) {
        const line = savedLine(page);
        statusEl.textContent = line ? line + ' · Saving…' : 'Saving…';
    }

    function snapshot() {
        return titleEl.value.trim() + '\n' + bodyEl.value + '\n' + kindEl.value;
    }

    function historyLocked() {
        return !!(viewing || bodyEl.readOnly || titleEl.readOnly);
    }

    function editorBody() {
        const host = optional('brain-blocks');
        if (blockEditor && host && host.hidden === false && typeof blockEditor.markdown === 'function') {
            return blockEditor.markdown();
        }
        return bodyEl.value;
    }

    function readCaret() {
        const active = document.activeElement;
        if (active === titleEl) {
            return { where: 'title', offset: typeof titleEl.selectionStart === 'number' ? titleEl.selectionStart : titleEl.value.length };
        }
        if (active === bodyEl) {
            return { where: 'body', offset: typeof bodyEl.selectionStart === 'number' ? bodyEl.selectionStart : bodyEl.value.length };
        }
        if (blockEditor && typeof blockEditor.caret === 'function') {
            const caret = blockEditor.caret();
            if (caret) return Object.assign({ where: 'block' }, caret);
        }
        return { where: 'none' };
    }

    function historyEntry() {
        return { title: titleEl.value, body: editorBody(), caret: readCaret() };
    }

    function paintUndoButtons() {
        const undoBtn = optional('brain-undo');
        const redoBtn = optional('brain-redo');
        const locked = historyLocked() || !undoStack;
        const canUndo = !locked && undoStack.canUndo();
        const canRedo = !locked && undoStack.canRedo();
        if (undoBtn) {
            undoBtn.disabled = !canUndo;
            undoBtn.setAttribute('aria-disabled', canUndo ? 'false' : 'true');
        }
        if (redoBtn) {
            redoBtn.disabled = !canRedo;
            redoBtn.setAttribute('aria-disabled', canRedo ? 'false' : 'true');
        }
    }

    function resetHistory() {
        if (!undoStack) return;
        undoStack.reset(historyEntry());
        paintUndoButtons();
    }

    function recordHistory(kind) {
        if (!undoStack || applyingHistory || composing || historyLocked() || !current) return;
        undoStack.record(historyEntry(), kind === 'type' ? 'type' : 'struct');
        paintUndoButtons();
    }

    function restoreCaret(caret) {
        if (!caret) return;
        if (caret.where === 'title' && typeof titleEl.focus === 'function') {
            titleEl.focus();
            if (typeof titleEl.setSelectionRange === 'function') {
                const at = Math.min(caret.offset || 0, titleEl.value.length);
                titleEl.setSelectionRange(at, at);
            }
            return;
        }
        if (caret.where === 'body' && typeof bodyEl.focus === 'function') {
            bodyEl.focus();
            if (typeof bodyEl.setSelectionRange === 'function') {
                const at = Math.min(caret.offset || 0, bodyEl.value.length);
                bodyEl.setSelectionRange(at, at);
            }
            return;
        }
        if (caret.where === 'block' && blockEditor && typeof blockEditor.restoreCaret === 'function') {
            blockEditor.restoreCaret(caret);
        }
    }

    function applyHistory(entry) {
        if (!entry) return;
        applyingHistory = true;
        titleEl.value = entry.title;
        bodyEl.value = entry.body;
        renderMarkdown(entry.body);
        const host = optional('brain-blocks');
        if (blockEditor && host && host.hidden === false) {
            blockEditor.load(entry.body);
            if (typeof blockEditor.setLocked === 'function') blockEditor.setLocked(historyLocked());
        }
        restoreCaret(entry.caret);
        applyingHistory = false;
        scheduleAutosave();
        paintUndoButtons();
    }

    function undoEdit() {
        if (!undoStack || historyLocked() || !undoStack.canUndo()) return false;
        applyHistory(undoStack.undo());
        return true;
    }

    function redoEdit() {
        if (!undoStack || historyLocked() || !undoStack.canRedo()) return false;
        applyHistory(undoStack.redo());
        return true;
    }

    function unrelatedUndoTarget(target) {
        if (!target) return false;
        if (typeof target.closest === 'function') {
            if (target.closest('#brain-search, #brain-switcher, #brain-switcher-input, .vault-switcher, .app-modal, #vault-replace, .vault-replace')) {
                return true;
            }
        }
        const tag = String(target.tagName || '').toUpperCase();
        const editable = tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT' || target.isContentEditable;
        if (!editable) return false;
        if (target === titleEl || target === bodyEl) return false;
        if (typeof target.closest === 'function' && target.closest('#brain-blocks')) return false;
        return true;
    }

    function historyHotkey(event) {
        if (!event || event.isComposing || composing) return false;
        if (!(event.metaKey || event.ctrlKey) || event.altKey) return false;
        const key = String(event.key || '').toLowerCase();
        const redo = (key === 'z' && event.shiftKey) || (key === 'y' && !event.shiftKey);
        const undo = key === 'z' && !event.shiftKey;
        if (!undo && !redo) return false;
        if (unrelatedUndoTarget(event.target)) return false;
        if (!undoStack) return false;
        if (historyLocked()) {
            if (typeof event.preventDefault === 'function') event.preventDefault();
            return true;
        }
        if (typeof event.preventDefault === 'function') event.preventDefault();
        if (undo) undoEdit();
        else redoEdit();
        return true;
    }

    function searchValue() {
        const field = document.getElementById('brain-search');
        return field && field.value ? field.value.trim() : '';
    }

    function setTreeOpen(on) {
        shell.classList.toggle('is-tree-open', on);
        const toggle = optional('brain-tree-toggle');
        const scrim = optional('brain-tree-scrim');
        if (toggle) toggle.setAttribute('aria-expanded', on ? 'true' : 'false');
        if (scrim) scrim.hidden = !on;
    }

    function flattenFolders(nodes, depth, out) {
        nodes.forEach((folder) => {
            out.push({ id: folder.id, name: folder.name, parent_id: folder.parent_id, depth });
            flattenFolders(folder.children || [], depth + 1, out);
        });
        return out;
    }

    function flatFolders() {
        return flattenFolders(folders, 0, []);
    }

    function fillMoveMenu() {
        const currentId = current && current.folder_id ? String(current.folder_id) : '';
        const options = ['<option value="">Root</option>'].concat(flatFolders().map((folder) => {
            const pad = '\u00a0'.repeat(folder.depth * 2);
            return `<option value="${folder.id}">${pad}${esc(folder.name)}</option>`;
        }));
        moveEl.innerHTML = options.join('');
        moveEl.value = currentId;
    }

    function renderCrumbs(page) {
        const crumbs = (page && page.breadcrumbs) || [];
        if (!page) {
            crumbsEl.innerHTML = '';
            return;
        }
        const bits = [`<button type="button" data-folder="">Root</button>`];
        crumbs.forEach((crumb) => {
            bits.push(`<span class="brain-crumb-sep">/</span><button type="button" data-folder="${crumb.id}">${esc(crumb.name)}</button>`);
        });
        (page.parents || []).forEach((parent) => {
            bits.push(`<span class="brain-crumb-sep">/</span><button type="button" data-page="${parent.id}">${esc(parent.title)}</button>`);
        });
        crumbsEl.innerHTML = bits.join('');
    }

    function sameId(a, b) {
        return Number(a) === Number(b);
    }

    function nestedInList(page) {
        if (!page || !page.parent_id) return false;
        return pages.some((item) => sameId(item.id, page.parent_id));
    }

    function childPages(parentId) {
        return pages.filter((page) => page.parent_id && sameId(page.parent_id, parentId))
            .slice()
            .sort((a, b) => String(a.title).localeCompare(String(b.title)));
    }

    function pagesIn(folderId) {
        return pages.filter((page) => (page.folder_id || null) === folderId && !nestedInList(page));
    }

    function treeLabel(text) {
        return `<span class="brain-tree-label">${esc(text)}</span>`;
    }

    function treeIcon(id) {
        const source = document.getElementById(id);
        return source && source.innerHTML ? source.innerHTML : '';
    }

    function rowActions(kind, id) {
        const menuId = id === null || id === undefined ? '' : String(id);
        let items = '';
        if (kind === 'page') {
            items = `<button type="button" class="brain-menu-item" role="menuitem" data-menu="subpage" data-menu-id="${menuId}">Subpage</button>`
                + `<button type="button" class="brain-menu-item is-danger" role="menuitem" data-menu="archive" data-menu-id="${menuId}">Archive</button>`;
        } else if (kind === 'root') {
            items = `<button type="button" class="brain-menu-item" role="menuitem" data-menu="new-folder" data-menu-id="">New folder</button>`;
        } else {
            items = `<button type="button" class="brain-menu-item" role="menuitem" data-menu="new-folder" data-menu-id="${menuId}">New folder</button>`
                + `<button type="button" class="brain-menu-item" role="menuitem" data-menu="rename" data-menu-id="${menuId}">Rename</button>`
                + `<button type="button" class="brain-menu-item is-danger" role="menuitem" data-menu="delete" data-menu-id="${menuId}">Delete</button>`;
        }
        return `<span class="brain-row-actions">
            <button type="button" class="brain-icon-btn" tabindex="-1" data-tree-action="add" aria-label="New note">${treeIcon('brain-icon-plus')}</button>
            <span class="brain-row-menu">
                <button type="button" class="brain-icon-btn" tabindex="-1" data-tree-action="menu" aria-haspopup="menu" aria-expanded="false" aria-label="Row actions">${treeIcon('brain-icon-ellipsis')}</button>
                <span class="brain-menu-panel" role="menu" hidden>${items}</span>
            </span>
        </span>`;
    }

    function folderHtml(nodes, parentKey) {
        return nodes.map((folder) => {
            const open = expanded.has(folder.id);
            const key = 'folder:' + folder.id;
            const kids = folderHtml(folder.children || [], key);
            const pageButtons = pagesIn(folder.id).map((page) => pageButton(page, key)).join('');
            const selected = activeFolder === folder.id;
            const verb = open ? 'Collapse' : 'Expand';
            return `<div class="brain-folder${selected ? ' is-active' : ''}" data-folder="${folder.id}">
                <div class="brain-folder-row brain-tree-row" role="treeitem" data-drop="${folder.id}" data-tree-key="${key}" data-tree-kind="folder" data-tree-id="${folder.id}" data-parent-key="${parentKey}" aria-expanded="${open ? 'true' : 'false'}" aria-selected="${selected ? 'true' : 'false'}">
                    <button type="button" class="brain-folder-toggle" tabindex="-1" data-toggle="${folder.id}" aria-expanded="${open ? 'true' : 'false'}" aria-label="${verb} ${esc(folder.name)}"><span class="brain-chevron" aria-hidden="true">${treeIcon('brain-icon-chevron')}</span></button>
                    <button type="button" class="brain-folder-name" tabindex="-1" data-folder-pick="${folder.id}" title="${esc(folder.name)}"><span class="brain-tree-folder" aria-hidden="true">${treeIcon('brain-icon-folder')}</span>${treeLabel(folder.name)}</button>
                    ${rowActions('folder', folder.id)}
                </div>
                <div class="brain-folder-children${open ? '' : ' is-collapsed'}" role="group"><div class="brain-folder-branch">${kids}${pageButtons}</div></div>
            </div>`;
        }).join('');
    }

    function pageButton(page, parentKey, stack) {
        const seen = stack || new Set();
        if (seen.has(page.id)) return '';
        const nextSeen = new Set(seen);
        nextSeen.add(page.id);
        const kids = childPages(page.id).filter((kid) => !nextSeen.has(kid.id));
        const on = current && current.id === page.id;
        const open = expandedPages.has(page.id);
        const toggle = kids.length
            ? `<button type="button" class="brain-folder-toggle" tabindex="-1" data-toggle-page="${page.id}" aria-expanded="${open ? 'true' : 'false'}" aria-label="${open ? 'Collapse' : 'Expand'} ${esc(page.title)}"><span class="brain-chevron" aria-hidden="true">${treeIcon('brain-icon-chevron')}</span></button>`
            : `<span class="brain-tree-slot" aria-hidden="true"></span>`;
        const row = `<div class="brain-node brain-tree-row${on ? ' is-active' : ''}" role="treeitem" draggable="true" data-id="${page.id}" data-tree-key="page:${page.id}" data-tree-kind="page" data-tree-id="${page.id}" data-parent-key="${parentKey}" aria-selected="${on ? 'true' : 'false'}" title="${esc(page.title)}">
            ${toggle}<span class="brain-kind brain-kind-${esc(page.kind)}" aria-hidden="true">${treeIcon('brain-icon-file')}</span>${treeLabel(page.title)}
            ${rowActions('page', page.id)}
        </div>`;
        if (!kids.length) return row;
        const nested = kids.map((kid) => pageButton(kid, 'page:' + page.id, nextSeen)).join('');
        return `<div class="brain-page-nest">${row}<div class="brain-folder-children${open ? '' : ' is-collapsed'}" role="group"><div class="brain-folder-branch">${nested}</div></div></div>`;
    }

    function focusInsideTree() {
        const active = document.activeElement;
        if (!active || typeof tree.contains !== 'function') return false;
        return tree.contains(active);
    }

    function rowConcealed(row) {
        if (!row || typeof row.closest !== 'function') return false;
        return !!(row.closest('[hidden]') || row.closest('.brain-folder-children.is-collapsed'));
    }

    function visibleRows() {
        if (typeof tree.querySelectorAll !== 'function') return [];
        return Array.from(tree.querySelectorAll('[data-tree-key]')).filter((row) => !rowConcealed(row));
    }

    function syncCollapsedGroups() {
        if (typeof tree.querySelectorAll !== 'function') return;
        tree.querySelectorAll('.brain-folder-children').forEach((group) => {
            const collapsed = group.classList.contains('is-collapsed');
            if (collapsed) group.setAttribute('inert', '');
            else if (typeof group.removeAttribute === 'function') group.removeAttribute('inert');
        });
        tree.querySelectorAll('[data-tree-key]').forEach((row) => {
            if (rowConcealed(row)) row.tabIndex = -1;
        });
    }

    function placeTreeTab(restoreFocus) {
        const rows = visibleRows();
        let row = rows.find((item) => item.dataset.treeKey === treeCursor);
        if (!row) row = rows[0] || null;
        rows.forEach((item) => { item.tabIndex = item === row ? 0 : -1; });
        syncCollapsedGroups();
        if (restoreFocus && row && typeof row.focus === 'function') row.focus();
    }

    function moveTree(row) {
        if (!row) return;
        treeCursor = row.dataset.treeKey || '';
        visibleRows().forEach((item) => { item.tabIndex = item === row ? 0 : -1; });
        if (typeof row.focus === 'function') row.focus();
        if (typeof row.scrollIntoView === 'function') row.scrollIntoView({ block: 'nearest' });
    }

    function currentTreeRow() {
        const active = document.activeElement;
        if (active && typeof active.closest === 'function' && typeof tree.contains === 'function') {
            const row = active.closest('[data-tree-key]');
            if (row && tree.contains(row)) return row;
        }
        return visibleRows().find((item) => item.tabIndex === 0) || null;
    }

    function firstChildRow(row) {
        const folder = row.closest('.brain-folder');
        if (!folder || typeof folder.querySelector !== 'function') return null;
        const group = folder.querySelector('.brain-folder-children');
        if (!group || group.hidden || group.classList.contains('is-collapsed') || typeof group.querySelector !== 'function') return null;
        const child = group.querySelector('[data-tree-key]');
        if (!child || rowConcealed(child)) return null;
        return child;
    }

    function toggleFolder(id) {
        const folderId = Number(id);
        if (!folderId) return;
        treeCursor = 'folder:' + folderId;
        const willOpen = !expanded.has(folderId);
        if (willOpen) expanded.add(folderId);
        else expanded.delete(folderId);
        const foldersInTree = typeof tree.querySelectorAll === 'function' ? Array.from(tree.querySelectorAll('.brain-folder')) : [];
        const folder = foldersInTree.find((node) => node.dataset.folder === String(folderId));
        const group = folder && folder.querySelector('.brain-folder-children');
        if (!folder || !group) {
            renderTree();
            return;
        }
        group.classList.toggle('is-collapsed', !willOpen);
        const expandedText = willOpen ? 'true' : 'false';
        const row = folder.querySelector('.brain-tree-row');
        if (row) row.setAttribute('aria-expanded', expandedText);
        const toggle = folder.querySelector('.brain-folder-toggle');
        if (toggle) {
            toggle.setAttribute('aria-expanded', expandedText);
            const name = folder.querySelector('.brain-folder-name');
            const label = name && name.getAttribute ? (name.getAttribute('title') || '') : '';
            toggle.setAttribute('aria-label', (willOpen ? 'Collapse' : 'Expand') + (label ? ' ' + label : ''));
        }
        placeTreeTab(focusInsideTree());
    }

    function toggleRoot() {
        rootOpen = !rootOpen;
        treeCursor = 'root';
        const foldersInTree = typeof tree.querySelectorAll === 'function' ? Array.from(tree.querySelectorAll('.brain-folder')) : [];
        const folder = foldersInTree.find((node) => node.dataset.folder === 'root');
        const group = folder && folder.querySelector('.brain-folder-children');
        if (!folder || !group) {
            renderTree();
            return;
        }
        group.classList.toggle('is-collapsed', !rootOpen);
        const expandedText = rootOpen ? 'true' : 'false';
        const row = folder.querySelector('.brain-tree-row');
        if (row) row.setAttribute('aria-expanded', expandedText);
        const toggle = folder.querySelector('[data-toggle-root]');
        if (toggle) {
            toggle.setAttribute('aria-expanded', expandedText);
            toggle.setAttribute('aria-label', (rootOpen ? 'Collapse' : 'Expand') + ' Root');
        }
        placeTreeTab(focusInsideTree());
    }

    function renderTree() {
        const restoreFocus = focusInsideTree();
        const open = rootOpen;
        const kids = folderHtml(folders, 'root');
        const rootPages = pagesIn(null).map((page) => pageButton(page, 'root')).join('');
        const verb = open ? 'Collapse' : 'Expand';
        const branch = kids + rootPages || window.DashboardEmpty.html({
            title: 'No pages yet',
            body: 'Create a page to start the vault.',
            actionLabel: 'New page',
            actionAttrs: 'type="button" id="brain-empty-new"',
        });
        tree.innerHTML = `<div class="brain-folder brain-root" data-folder="root">
            <div class="brain-folder-row brain-tree-row" role="treeitem" data-drop="root" data-tree-key="root" data-tree-kind="root" data-parent-key="" aria-expanded="${open ? 'true' : 'false'}" aria-selected="false">
                <button type="button" class="brain-folder-toggle" tabindex="-1" data-toggle-root aria-expanded="${open ? 'true' : 'false'}" aria-label="${verb} Root"><span class="brain-chevron" aria-hidden="true">${treeIcon('brain-icon-chevron')}</span></button>
                <span class="brain-folder-name" title="Root"><span class="brain-tree-folder" aria-hidden="true">${treeIcon('brain-icon-folder')}</span>${treeLabel('Root')}</span>
                ${rowActions('root', null)}
            </div>
            <div class="brain-folder-children${open ? '' : ' is-collapsed'}" role="group"><div class="brain-folder-branch">${branch}</div></div>
        </div>`;
        tree.querySelector('#brain-empty-new')?.addEventListener('click', () => {
            document.getElementById('brain-new')?.click();
        });
        placeTreeTab(restoreFocus);
        fillMoveMenu();
    }

    function rememberRedline(on) {
        try {
            localStorage.setItem(REDLINE_KEY, on ? '1' : '0');
        } catch (err) {
            /* private mode can reject storage; the checkbox still works this visit */
        }
    }

    function clearRevisionChrome() {
        viewing = null;
        stash = null;
        dirtyBeforeView = false;
        titleEl.readOnly = false;
        bodyEl.readOnly = false;
        kindEl.disabled = false;
        const archiveBtn = optional('brain-archive');
        if (archiveBtn) archiveBtn.disabled = !current;
        revCurrent.hidden = true;
        revRestore.hidden = true;
        redlineView.hidden = true;
        redlineView.innerHTML = '';
        redlineSummary.textContent = '';
        stage.classList.remove('is-redline');
    }

    function paintRevButtons() {
        revsEl.querySelectorAll('[data-rev]').forEach((btn) => {
            const on = viewing !== null && String(viewing.version) === btn.dataset.rev;
            btn.classList.toggle('is-active', on);
            btn.setAttribute('aria-pressed', on ? 'true' : 'false');
        });
    }

    function applyRevisionView() {
        if (!viewing) return;
        titleEl.readOnly = true;
        bodyEl.readOnly = true;
        kindEl.disabled = true;
        const archiveBtn = optional('brain-archive');
        if (archiveBtn) archiveBtn.disabled = true;
        revCurrent.hidden = false;
        revRestore.hidden = false;
        if (redlineBox.checked) {
            stage.classList.add('is-redline');
            redlineView.hidden = false;
            redlineView.innerHTML = viewing.diff.html;
            redlineSummary.textContent = viewing.diff.summary;
        } else {
            stage.classList.remove('is-redline');
            redlineView.hidden = true;
            redlineView.innerHTML = '';
            redlineSummary.textContent = '';
            titleEl.value = viewing.title;
            bodyEl.value = viewing.body;
            renderMarkdown(viewing.body);
        }
        paintRevButtons();
        paintUndoButtons();
    }

    function leaveRevision() {
        const savedTitle = stash ? stash.title : titleEl.value;
        const savedBody = stash ? stash.body : bodyEl.value;
        const savedKind = stash ? stash.kind : kindEl.value;
        const wasDirty = dirtyBeforeView;
        clearRevisionChrome();
        titleEl.value = savedTitle;
        bodyEl.value = savedBody;
        kindEl.value = savedKind;
        dirty = wasDirty;
        renderMarkdown(bodyEl.value);
        paintRevButtons();
        paintUndoButtons();
    }

    function show(page) {
        const previousId = current ? current.id : null;
        current = page;
        dirty = false;
        clearRevisionChrome();
        titleEl.value = page ? page.title : '';
        bodyEl.value = page ? (page.body || '') : '';
        kindEl.value = page ? page.kind : 'note';
        savedSnapshot = snapshot();
        linksEl.innerHTML = (page && page.links || []).map((link) =>
            link.id
                ? `<a class="brain-back" href="/brain?page=${link.id}"><span class="brain-tree-label">${esc(link.title)}</span></a>`
                : `<span class="brain-back km-missing" title="No page has this name"><span class="brain-tree-label">${esc(link.title)}</span></span>`
        ).join('') || '<p class="ld-meta">No outgoing links.</p>';
        paintBacklinks(page && page.backlinks || []);
        paintMentions(page && page.mentions || []);
        paintFavorite(page);
        if (page) refreshBacklinks(page);
        revsEl.innerHTML = (page && page.revisions || []).map((rev) =>
            `<li><button type="button" data-rev="${rev.version}" aria-pressed="false"><span>${esc(rev.edited_by || 'Version ' + rev.version)}</span><span class="ld-meta">${esc(revisionDay(rev.created_at))}</span></button></li>`
        ).join('');
        const see = optional('brain-see');
        if (see) see.href = '/brain/graph' + (page ? '?page=' + Number(page.id) : '');
        renderCrumbs(page);
        if (page) treeCursor = 'page:' + page.id;
        renderTree();
        renderMarkdown(bodyEl.value);
        if (page) paintSaved(page);
        else setStatus('');
        if (page) history.replaceState(null, '', '/brain?page=' + page.id);
        if (!page || previousId !== page.id) resetHistory();
        else syncHistoryFromShow();
    }

    function syncHistoryFromShow() {
        if (!undoStack) {
            paintUndoButtons();
            return;
        }
        const present = undoStack.current();
        const next = historyEntry();
        if (!present || present.title !== next.title || present.body !== next.body) {
            undoStack.record(next, 'struct');
        }
        paintUndoButtons();
    }

    async function loadList(q) {
        const folder = activeFolder ? '&folder_id=' + activeFolder : '';
        const narrow = q ? '?q=' + encodeURIComponent(q) + folder : '?' + folder.slice(1) + (folder ? '&' : '') + 'all=1';
        const res = await api.get('/pages' + narrow);
        pages = res.pages || [];
        if (!q && !folder) everyPage = pages;
        const treeRes = await api.get('/pages/folders');
        folders = treeRes.folders || [];
        if (!didExpand) {
            folders.forEach((folderNode) => walkExpand(folderNode));
            didExpand = true;
        }
        renderTree();
        if (optional('brain-pins')) refreshPins();
    }

    function refreshPins() {
        if (!optional('brain-pins') || document.hidden) return Promise.resolve();
        return Promise.all([
            api.get('/pages/favorites').catch(() => ({ pages: [] })),
            api.get('/pages/recent').catch(() => ({ pages: [] })),
        ]).then((pair) => {
            favorites = pair[0].pages || [];
            recents = pair[1].pages || [];
            paintPins();
        }).catch(() => {});
    }

    function walkExpand(folder) {
        expanded.add(folder.id);
        (folder.children || []).forEach(walkExpand);
    }

    async function openPage(id) {
        if (saveTimer) {
            clearTimeout(saveTimer);
            saveTimer = null;
        }
        if (dirty && current && !viewing) await flushSave();
        const res = await api.get('/pages/' + id);
        const opened = !current || current.id !== res.page.id;
        const brief = pages.find((page) => page.id === res.page.id);
        const summary = {
            id: res.page.id,
            title: res.page.title,
            kind: res.page.kind,
            slug: res.page.slug,
            folder_id: res.page.folder_id,
            parent_id: res.page.parent_id || null,
            favorite: !!res.page.favorite,
            updated_at: res.page.updated_at,
        };
        if (!brief) pages.unshift(summary);
        else Object.assign(brief, summary);
        if (everyPage !== pages && !everyPage.some((page) => page.id === summary.id)) everyPage.push(summary);
        if (optional('brain-switcher')) {
            api.post('/pages/' + id + '/open', {}).then(() => refreshPins()).catch(() => {});
        }
        show(res.page);
        setTreeOpen(false);
        // Opening another note starts in preview. Autosave and move keep the Edit toggle.
        if (opened) setView('preview');
    }

    async function saveOnce() {
        if (viewing || !current) return;
        const payload = { title: titleEl.value.trim(), body: bodyEl.value, kind: kindEl.value };
        const mark = snapshot();
        if (!payload.title) {
            dirty = true;
            setStatus('Add a title first.');
            return;
        }
        if (mark === savedSnapshot) {
            dirty = false;
            paintSaved(current);
            return;
        }
        paintSaving(current);
        const res = await api.post('/pages/' + current.id + '/update', payload);
        if (snapshot() !== mark) {
            queued = true;
            if (res.page) current = Object.assign({}, current, { updated_at: res.page.updated_at });
            return;
        }
        savedSnapshot = mark;
        dirty = false;
        await loadList(searchValue());
        if (snapshot() !== mark) {
            queued = true;
            return;
        }
        show(res.page);
    }

    function flushSave() {
        const run = saveTail.then(async () => {
            saving = true;
            try {
                do {
                    queued = false;
                    await saveOnce();
                } while (queued);
            } catch (err) {
                dirty = true;
                setStatus(err.message);
                throw err;
            } finally {
                saving = false;
            }
        });
        saveTail = run.then(() => {}, () => {});
        return run;
    }

    // One revision per pause, not per keystroke. A save already in flight queues the latest text.
    function scheduleAutosave() {
        if (viewing || !current) return;
        if (snapshot() === savedSnapshot) {
            dirty = false;
            if (saveTimer) {
                clearTimeout(saveTimer);
                saveTimer = null;
            }
            if (!saving) paintSaved(current);
            return;
        }
        dirty = true;
        paintSaving(current);
        if (saving) {
            queued = true;
            return;
        }
        if (saveTimer) clearTimeout(saveTimer);
        saveTimer = setTimeout(() => {
            saveTimer = null;
            return flushSave();
        }, AUTOSAVE_MS);
    }

    async function moveCurrent(folderId) {
        if (!current) return;
        const id = folderId === '' ? null : Number(folderId);
        setStatus('Moving…');
        const res = await api.post('/pages/' + current.id + '/move', { folder_id: id });
        await loadList(document.getElementById('brain-search').value.trim());
        show(res.page);
        setStatus('Moved.');
    }

    function closeTreeMenus() {
        if (typeof tree.querySelectorAll !== 'function') return;
        tree.querySelectorAll('.brain-row-menu').forEach((wrap) => {
            wrap.classList.remove('is-open');
            const panel = wrap.querySelector('.brain-menu-panel');
            const button = wrap.querySelector('[data-tree-action="menu"]');
            if (panel) panel.hidden = true;
            if (button) button.setAttribute('aria-expanded', 'false');
        });
    }

    function closeNoteMenu() {
        const button = document.getElementById('brain-note-menu');
        const panel = document.getElementById('brain-note-panel');
        if (panel) panel.hidden = true;
        if (button) {
            button.setAttribute('aria-expanded', 'false');
            const wrap = button.closest ? button.closest('.brain-note-menu') : null;
            if (wrap) wrap.classList.remove('is-open');
        }
    }

    // The folder branch clips overflow so it can collapse. A fixed panel stays visible.
    function placePanel(button, panel) {
        if (!button || !panel || typeof button.getBoundingClientRect !== 'function') return;
        const rect = button.getBoundingClientRect();
        const width = 200;
        panel.style.position = 'fixed';
        panel.style.top = (rect.bottom + 4) + 'px';
        panel.style.left = Math.max(8, rect.right - width) + 'px';
        panel.style.right = 'auto';
        panel.style.zIndex = '30';
    }

    function folderForRow(row) {
        if (!row) return activeFolder;
        if (row.dataset.treeKind === 'root') return null;
        if (row.dataset.treeKind === 'folder') return Number(row.dataset.treeId);
        const page = pages.find((item) => item.id === Number(row.dataset.treeId));
        return page && page.folder_id ? Number(page.folder_id) : null;
    }

    function collapseAll() {
        expanded.clear();
        expandedPages.clear();
        didExpand = true;
        renderTree();
    }

    function togglePage(id) {
        const pageId = Number(id);
        if (!pageId) return;
        treeCursor = 'page:' + pageId;
        if (expandedPages.has(pageId)) expandedPages.delete(pageId);
        else expandedPages.add(pageId);
        renderTree();
    }

    tree.addEventListener('click', (e) => {
        const menuItem = e.target.closest('[data-menu]');
        if (menuItem) {
            if (typeof e.stopPropagation === 'function') e.stopPropagation();
            const action = menuItem.dataset.menu;
            const rawId = menuItem.dataset.menuId;
            const id = rawId ? Number(rawId) : null;
            closeTreeMenus();
            if (action === 'new-folder') openFolderDialog(id);
            else if (action === 'rename') openRenameDialog(id);
            else if (action === 'delete') deleteFolder(id);
            else if (action === 'subpage') openCreateNote(folderForRow(menuItem.closest('[data-tree-key]')), id);
            else if (action === 'archive') archivePage(id).catch((err) => setStatus(err.message));
            return;
        }
        const actionBtn = e.target.closest('[data-tree-action]');
        if (actionBtn) {
            if (typeof e.stopPropagation === 'function') e.stopPropagation();
            const row = actionBtn.closest('[data-tree-key]');
            if (actionBtn.dataset.treeAction === 'add') {
                openCreateNote(folderForRow(row));
                return;
            }
            const wrap = actionBtn.closest('.brain-row-menu');
            const panel = wrap ? wrap.querySelector('.brain-menu-panel') : null;
            const willOpen = !wrap || !wrap.classList.contains('is-open');
            closeTreeMenus();
            closeNoteMenu();
            if (willOpen && wrap && panel) {
                wrap.classList.add('is-open');
                panel.hidden = false;
                actionBtn.setAttribute('aria-expanded', 'true');
                placePanel(actionBtn, panel);
            }
            return;
        }
        if (e.target.closest('.brain-row-actions')) return;
        const rootToggle = e.target.closest('[data-toggle-root]');
        if (rootToggle) {
            toggleRoot();
            return;
        }
        const toggle = e.target.closest('[data-toggle]');
        if (toggle) {
            toggleFolder(toggle.dataset.toggle);
            return;
        }
        const pageToggle = e.target.closest('[data-toggle-page]');
        if (pageToggle) {
            togglePage(pageToggle.dataset.togglePage);
            return;
        }
        const folderBtn = e.target.closest('[data-folder-pick]');
        if (folderBtn) {
            activeFolder = Number(folderBtn.dataset.folderPick);
            treeCursor = 'folder:' + activeFolder;
            loadList(document.getElementById('brain-search').value.trim()).catch((err) => setStatus(err.message));
            return;
        }
        const btn = e.target.closest('[data-id]');
        if (btn) {
            setTreeOpen(false);
            openPage(Number(btn.dataset.id)).catch((err) => setStatus(err.message));
        }
    });
    // Space is handled here so the tree does not scroll the page.
    tree.addEventListener('keydown', (e) => {
        const key = e.key;
        if (key !== 'ArrowUp' && key !== 'ArrowDown' && key !== 'ArrowLeft' && key !== 'ArrowRight' && key !== 'Enter' && key !== ' ') return;
        const row = currentTreeRow();
        if (!row) return;
        if (key === 'ArrowDown' || key === 'ArrowUp') {
            e.preventDefault();
            const rows = visibleRows();
            const index = rows.indexOf(row);
            const next = key === 'ArrowDown' ? rows[index + 1] : rows[index - 1];
            if (next) moveTree(next);
            return;
        }
        if (key === 'ArrowLeft') {
            e.preventDefault();
            if (row.dataset.treeKind === 'root') {
                if (rootOpen) toggleRoot();
                return;
            }
            if (row.dataset.treeKind === 'folder' && expanded.has(Number(row.dataset.treeId))) {
                toggleFolder(row.dataset.treeId);
                return;
            }
            const parent = visibleRows().find((item) => item.dataset.treeKey === row.dataset.parentKey);
            if (parent) moveTree(parent);
            return;
        }
        if (key === 'ArrowRight') {
            e.preventDefault();
            if (row.dataset.treeKind === 'page') {
                const pageId = Number(row.dataset.treeId);
                if (childPages(pageId).length && !expandedPages.has(pageId)) {
                    togglePage(pageId);
                    return;
                }
                const nest = row.closest('.brain-page-nest');
                const group = nest && nest.querySelector('.brain-folder-children');
                if (group && !group.classList.contains('is-collapsed')) {
                    const child = group.querySelector('[data-tree-key]');
                    if (child && !rowConcealed(child)) moveTree(child);
                }
                return;
            }
            if (row.dataset.treeKind === 'root') {
                if (!rootOpen) {
                    toggleRoot();
                    return;
                }
                const child = firstChildRow(row);
                if (child) moveTree(child);
                return;
            }
            if (row.dataset.treeKind !== 'folder') return;
            const id = Number(row.dataset.treeId);
            if (!expanded.has(id)) {
                toggleFolder(id);
                return;
            }
            const child = firstChildRow(row);
            if (child) moveTree(child);
            return;
        }
        if (key === ' ') {
            e.preventDefault();
            if (row.dataset.treeKind === 'folder') toggleFolder(row.dataset.treeId);
            else if (row.dataset.treeKind === 'root') toggleRoot();
            return;
        }
        e.preventDefault();
        if (row.dataset.treeKind === 'folder') toggleFolder(row.dataset.treeId);
        else if (row.dataset.treeKind === 'root') toggleRoot();
        else if (row.dataset.treeKind === 'page') openPage(Number(row.dataset.treeId)).catch((err) => setStatus(err.message));
    });
    tree.addEventListener('scroll', () => closeTreeMenus());
    tree.addEventListener('dragstart', (e) => {
        const btn = e.target.closest('[data-id]');
        if (!btn) return;
        e.dataTransfer.setData('text/page-id', btn.dataset.id);
        e.dataTransfer.setData('text/plain', btn.dataset.id);
        e.dataTransfer.effectAllowed = 'move';
    });
    tree.addEventListener('dragover', (e) => {
        const row = e.target.closest('[data-drop]');
        if (!row) return;
        e.preventDefault();
        row.classList.add('is-drop');
    });
    tree.addEventListener('dragleave', (e) => {
        const row = e.target.closest('[data-drop]');
        if (row) row.classList.remove('is-drop');
    });
    tree.addEventListener('drop', (e) => {
        const row = e.target.closest('[data-drop]');
        if (!row) return;
        e.preventDefault();
        row.classList.remove('is-drop');
        const pageId = Number(e.dataTransfer.getData('text/page-id') || e.dataTransfer.getData('text/plain'));
        const raw = row.dataset.drop;
        const folderId = raw === 'root' ? null : Number(raw);
        if (!pageId || (folderId !== null && !folderId)) return;
        api.post('/pages/' + pageId + '/move', { folder_id: folderId })
            .then(() => loadList(document.getElementById('brain-search').value.trim()))
            .then(() => {
                if (current && current.id === pageId) return openPage(pageId);
            })
            .then(() => setStatus('Moved.'))
            .catch((err) => setStatus(err.message));
    });
    crumbsEl.addEventListener('click', (e) => {
        const pageCrumb = e.target.closest('[data-page]');
        if (pageCrumb) {
            openPage(Number(pageCrumb.dataset.page)).catch((err) => setStatus(err.message));
            return;
        }
        const btn = e.target.closest('[data-folder]');
        if (!btn) return;
        activeFolder = btn.dataset.folder === '' ? null : Number(btn.dataset.folder);
        loadList(document.getElementById('brain-search').value.trim()).catch((err) => setStatus(err.message));
    });
    moveEl.addEventListener('change', () => {
        const next = moveEl.value;
        const pending = dirty && current && !viewing ? flushSave() : Promise.resolve();
        pending.then(() => moveCurrent(next)).catch((err) => setStatus(err.message));
    });
    function openTextModal(spec) {
        if (document.querySelector('#' + spec.id)) return;

        let settled = false;
        const modal = document.createElement('div');
        modal.id = spec.id;
        modal.className = 'app-modal';
        modal.setAttribute('role', 'dialog');
        modal.setAttribute('aria-modal', 'true');
        modal.setAttribute('aria-labelledby', spec.id + '-title');
        const description = spec.description ? '<p class="ld-meta mb-3">' + esc(spec.description) + '</p>' : '';
        modal.innerHTML = ''
            + '<div class="app-modal-backdrop" data-close aria-hidden="true"></div>'
            + '<div class="app-modal-panel surface">'
            + '<div class="flex items-center justify-between gap-2 mb-3">'
            + '<h2 id="' + spec.id + '-title" class="section-title text-sm">' + esc(spec.title) + '</h2>'
            + '<button type="button" class="app-modal-close" data-close aria-label="Close">' + (iconHtml('brain-icon-x') || '') + '</button>'
            + '</div>'
            + description
            + '<form id="' + spec.id + '-form" class="space-y-3">'
            + '<label class="block">'
            + '<span class="mono text-xs text-faint">' + esc(spec.label) + '</span>'
            + '<input type="text" id="' + spec.fieldId + '" class="input w-full mt-1 text-sm" autocomplete="off" placeholder="' + esc(spec.placeholder || '') + '" value="' + esc(spec.value || '') + '">'
            + '</label>'
            + '<p class="ld-field-error" data-error hidden></p>'
            + '<div class="flex flex-wrap gap-2">'
            + '<button type="submit" class="btn-primary text-sm">' + esc(spec.submitLabel) + '</button>'
            + '<button type="button" class="btn text-sm" data-close>Cancel</button>'
            + '</div>'
            + '</form>'
            + '</div>';

        const field = modal.querySelector('#' + spec.fieldId);
        const error = modal.querySelector('[data-error]');
        if (field) field.value = spec.value || '';

        function close() {
            modal.classList.add('hidden');
            if (typeof modal.remove === 'function') modal.remove();
            if (!document.querySelector('.app-modal:not(.hidden)')) {
                document.body.classList.remove('app-modal-open');
            }
        }

        function finish(submitted, value) {
            if (settled) return;
            const trimmed = (value || '').trim();
            if (submitted && !trimmed) {
                if (error) {
                    error.hidden = false;
                    error.textContent = 'Add a title first.';
                }
                return;
            }
            settled = true;
            close();
            if (!submitted) return;
            spec.onSubmit(trimmed);
        }

        modal.querySelector('#' + spec.id + '-form').addEventListener('submit', (event) => {
            if (event && typeof event.preventDefault === 'function') event.preventDefault();
            finish(true, field.value);
        });
        modal.addEventListener('click', (event) => {
            const target = event.target;
            if (target && typeof target.closest === 'function' && target.closest('[data-close]')) finish(false, '');
        });

        document.body.classList.add('app-modal-open');
        document.body.appendChild(modal);
        if (field && typeof field.focus === 'function') field.focus();
    }

    function openCreateNote(folderId, parentId) {
        const folder = folderId === undefined ? activeFolder : folderId;
        openTextModal({
            id: 'brain-note-modal',
            title: parentId ? 'Create subpage' : 'Create note',
            description: parentId ? 'This page is nested under the current one.' : 'Add a new note to your knowledge vault.',
            label: 'Note title',
            fieldId: 'brain-note-title',
            placeholder: 'Untitled note',
            submitLabel: 'Create',
            onSubmit(name) {
                const payload = { title: name, body: '', kind: 'note' };
                if (folder) payload.folder_id = folder;
                if (parentId) payload.parent_id = parentId;
                api.post('/pages', payload)
                    .then((res) => loadList(searchValue()).then(() => openPage(res.page.id)))
                    .catch((err) => setStatus(err.message));
            },
        });
    }

    function openFolderDialog(parentId) {
        const parent = parentId === undefined ? activeFolder : parentId;
        openTextModal({
            id: 'brain-folder-modal',
            title: 'New folder',
            label: 'Folder name',
            fieldId: 'brain-folder-name',
            submitLabel: 'Create',
            onSubmit(name) {
                api.post('/pages/folders', { name: name, parent_id: parent })
                    .then(() => loadList(searchValue()))
                    .then(() => setStatus('Folder created.'))
                    .catch((err) => setStatus(err.message));
            },
        });
    }

    function openRenameDialog(folderId) {
        const folder = flatFolders().find((item) => item.id === folderId);
        openTextModal({
            id: 'brain-rename-modal',
            title: 'Rename folder',
            label: 'Folder name',
            fieldId: 'brain-rename-name',
            value: folder ? folder.name : '',
            submitLabel: 'Rename',
            onSubmit(name) {
                api.post('/pages/folders/' + folderId, { name: name })
                    .then(() => loadList(searchValue()))
                    .then(() => setStatus('Renamed.'))
                    .catch((err) => setStatus(err.message));
            },
        });
    }

    function deleteFolder(folderId) {
        if (!folderId || !window.AppModal) return;
        const folder = flatFolders().find((item) => item.id === folderId);
        window.AppModal.confirm({
            title: 'Delete folder',
            message: 'Delete ' + (folder ? folder.name : 'this folder') + '? An empty folder can be deleted. A folder with notes stays until those notes move.',
            confirmLabel: 'Delete',
            danger: true,
        }).then((ok) => {
            if (!ok) return null;
            return api.post('/pages/folders/' + folderId + '/delete', { move_contents: false });
        }).then((res) => {
            if (!res) return null;
            if (activeFolder === folderId) activeFolder = null;
            return loadList(searchValue()).then(() => setStatus('Folder deleted.'));
        }).catch((err) => setStatus(err.message));
    }

    async function archivePage(id) {
        if (!id || !window.AppModal) return;
        const page = pages.find((item) => item.id === id) || (current && current.id === id ? current : null);
        const ok = await window.AppModal.confirm({
            title: 'Archive page',
            message: 'Archive ' + (page && page.title ? page.title : 'this page') + '? It leaves the vault list.',
            confirmLabel: 'Archive',
            danger: true,
        });
        if (!ok) return;
        setStatus('Archiving…');
        await api.post('/pages/' + id + '/archive', {});
        const wasCurrent = current && current.id === id;
        if (wasCurrent) current = null;
        await loadList(searchValue());
        if (wasCurrent) {
            if (pages[0]) await openPage(pages[0].id);
            else show(null);
        }
        setStatus('Archived.');
    }

    document.getElementById('brain-new').addEventListener('click', () => openCreateNote(activeFolder));
    const collapseBtn = document.getElementById('brain-collapse');
    if (collapseBtn) collapseBtn.addEventListener('click', () => collapseAll());
    const noteMenuBtn = document.getElementById('brain-note-menu');
    const notePanel = document.getElementById('brain-note-panel');
    if (noteMenuBtn && notePanel) {
        noteMenuBtn.addEventListener('click', (event) => {
            if (event && typeof event.stopPropagation === 'function') event.stopPropagation();
            const willOpen = notePanel.hidden !== false;
            closeTreeMenus();
            notePanel.hidden = !willOpen;
            noteMenuBtn.setAttribute('aria-expanded', willOpen ? 'true' : 'false');
            const wrap = noteMenuBtn.closest ? noteMenuBtn.closest('.brain-note-menu') : null;
            if (wrap) wrap.classList.toggle('is-open', willOpen);
            if (willOpen) placePanel(noteMenuBtn, notePanel);
        });
    }
    const archiveBtn = optional('brain-archive');
    if (archiveBtn) archiveBtn.addEventListener('click', () => {
        closeNoteMenu();
        if (current) archivePage(current.id).catch((err) => setStatus(err.message));
    });
    const sourceBtn = optional('brain-source');
    if (sourceBtn) sourceBtn.addEventListener('click', () => {
        closeNoteMenu();
        setView(sourceMode ? 'edit' : 'source');
    });
    const undoBtn = optional('brain-undo');
    const redoBtn = optional('brain-redo');
    if (undoBtn) undoBtn.addEventListener('click', () => { undoEdit(); });
    if (redoBtn) redoBtn.addEventListener('click', () => { redoEdit(); });
    paintUndoButtons();
    const favoriteBtn = optional('brain-favorite');
    if (favoriteBtn) favoriteBtn.addEventListener('click', () => {
        if (!current || viewing) return;
        const next = favoriteBtn.getAttribute('aria-pressed') !== 'true';
        api.post('/pages/' + current.id + '/favorite', { favorite: next })
            .then((res) => {
                show(res.page);
                return loadList(searchValue());
            })
            .catch((err) => setStatus(err.message));
    });
    const mentionsEl = optional('brain-mentions');
    if (mentionsEl) mentionsEl.addEventListener('click', (event) => {
        const btn = event.target && event.target.closest ? event.target.closest('[data-mention]') : null;
        if (!btn) return;
        openPage(Number(btn.dataset.mention)).catch((err) => setStatus(err.message));
    });
    if (typeof preview.addEventListener === 'function') {
        preview.addEventListener('change', (event) => {
            const box = event.target;
            if (!box || !box.dataset || box.dataset.taskLine === undefined || viewing || !current) return;
            bodyEl.value = window.BrainMarkdown.toggleTask(bodyEl.value, Number(box.dataset.taskLine), box.checked);
            recordHistory('struct');
            scheduleAutosave();
        });
    }
    // On a narrow screen the details are a panel that opens over the note.
    const detailsBtn = optional('brain-details');
    function setDetails(on) {
        shell.classList.toggle('is-details-open', on);
        if (detailsBtn) detailsBtn.setAttribute('aria-expanded', on ? 'true' : 'false');
        const scrim = optional('brain-details-scrim');
        if (scrim) scrim.hidden = !on;
    }
    if (detailsBtn) detailsBtn.addEventListener('click', () => setDetails(!shell.classList.contains('is-details-open')));
    const detailsScrim = optional('brain-details-scrim');
    if (detailsScrim) detailsScrim.addEventListener('click', () => setDetails(false));
    const quickBtn = optional('brain-quick');
    if (quickBtn) quickBtn.addEventListener('click', () => openSwitcher());
    if (typeof document.addEventListener === 'function') {
        document.addEventListener('click', (event) => {
            const target = event.target;
            if (target && typeof target.closest === 'function' && target.closest('.brain-note-menu, .brain-row-menu')) return;
            closeTreeMenus();
            closeNoteMenu();
        });
    }
    let drawerControl = null;
    function mountDrawer() {
        if (!shell || !window.BrainDrawer || typeof window.BrainDrawer.mount !== 'function') return null;
        if (!drawerControl) {
            drawerControl = window.BrainDrawer.mount(shell, {
                storage: drawerStorage,
                viewport: drawerViewport,
                measure: drawerMeasure,
                handle: optional('brain-drawer-resize'),
                hideButton: optional('brain-drawer-hide'),
                showButton: optional('brain-tree-toggle'),
                body: document.body,
                onMobileToggle() {
                    setTreeOpen(!shell.classList.contains('is-tree-open'));
                },
                mobileOpen() {
                    return shell.classList.contains('is-tree-open');
                },
            });
        }
        return drawerControl;
    }
    const drawer = mountDrawer();
    const treeToggle = optional('brain-tree-toggle');
    if (treeToggle && !drawer) treeToggle.addEventListener('click', () => setTreeOpen(!shell.classList.contains('is-tree-open')));
    const treeScrim = optional('brain-tree-scrim');
    if (treeScrim) treeScrim.addEventListener('click', () => setTreeOpen(false));
    window.addEventListener('keydown', (event) => {
        const key = String(event.key || '').toLowerCase();
        if (historyHotkey(event)) return;
        if ((event.metaKey || event.ctrlKey) && !event.altKey && key === 'p' && optional('brain-switcher')) {
            event.preventDefault();
            const sw = optional('brain-switcher');
            if (sw && sw.hidden === false) closeSwitcher();
            else openSwitcher();
            return;
        }
        if (event.key !== 'Escape') return;
        if (optional('brain-switcher') && optional('brain-switcher').hidden === false) {
            closeSwitcher();
            return;
        }
        closeTreeMenus();
        closeNoteMenu();
        if (shell.classList.contains('is-tree-open')) setTreeOpen(false);
        if (shell.classList.contains('is-details-open')) setDetails(false);
    });
    const outlineEl = optional('brain-outline');
    if (outlineEl) {
        outlineEl.addEventListener('click', (event) => {
            const btn = event.target && event.target.closest ? event.target.closest('[data-outline]') : null;
            if (!btn || typeof preview.querySelector !== 'function') return;
            if (preview.hidden) setView('preview');
            setDetails(false);
            const node = preview.querySelector('#brain-h-' + btn.dataset.outline);
            if (node && typeof node.scrollIntoView === 'function') node.scrollIntoView({ block: 'start' });
        });
    }
    titleEl.addEventListener('compositionstart', () => { composing = true; });
    titleEl.addEventListener('compositionend', () => {
        composing = false;
        recordHistory('type');
        scheduleAutosave();
    });
    bodyEl.addEventListener('compositionstart', () => { composing = true; });
    bodyEl.addEventListener('compositionend', () => {
        composing = false;
        recordHistory('type');
        scheduleAutosave();
    });
    titleEl.addEventListener('input', () => {
        recordHistory('type');
        scheduleAutosave();
    });
    bodyEl.addEventListener('input', () => {
        renderMarkdown(bodyEl.value);
        recordHistory('type');
        scheduleAutosave();
    });
    titleEl.addEventListener('blur', () => { if (undoStack) undoStack.breakCoalesce(); });
    bodyEl.addEventListener('blur', () => { if (undoStack) undoStack.breakCoalesce(); });
    const blocksHost = optional('brain-blocks');
    if (blocksHost) blocksHost.addEventListener('focusout', () => { if (undoStack) undoStack.breakCoalesce(); });
    kindEl.addEventListener('change', () => scheduleAutosave());
    document.querySelectorAll('[data-brain-tab]').forEach((btn) => {
        btn.addEventListener('click', () => setView(btn.dataset.brainTab));
    });
    async function viewRevision(version) {
        if (!current) return;
        if (!stash) {
            stash = { title: titleEl.value, body: bodyEl.value, kind: kindEl.value };
            dirtyBeforeView = dirty;
        }
        const res = await api.get('/pages/' + current.id + '/revisions/' + version);
        viewing = {
            version: res.revision.version,
            title: res.revision.title,
            body: res.revision.body,
            diff: res.diff,
        };
        dirty = false;
        applyRevisionView();
        if (undoStack) undoStack.breakCoalesce();
        paintUndoButtons();
        setStatus('Viewing version ' + version + '.');
    }

    revsEl.addEventListener('click', (e) => {
        const btn = e.target.closest('[data-rev]');
        if (!btn || !current) return;
        viewRevision(Number(btn.dataset.rev)).catch((err) => setStatus(err.message));
    });
    redlineBox.addEventListener('change', () => {
        rememberRedline(redlineBox.checked);
        if (viewing) applyRevisionView();
    });
    revCurrent.addEventListener('click', () => {
        leaveRevision();
        if (dirty) scheduleAutosave();
        else if (current) paintSaved(current);
        else setStatus('');
    });
    revRestore.addEventListener('click', () => {
        if (!viewing || !current) return;
        api.post('/pages/' + current.id + '/restore', { version: viewing.version })
            .then((res) => {
                show(res.page);
                resetHistory();
            })
            .then(() => setStatus('Restored.'))
            .catch((err) => setStatus(err.message));
    });
    let searchTimer = null;
    document.getElementById('brain-search').addEventListener('input', (e) => {
        clearTimeout(searchTimer);
        searchTimer = setTimeout(() => loadList(e.target.value.trim()).catch((err) => setStatus(err.message)), 200);
    });
    window.addEventListener('beforeunload', (e) => {
        if (dirty || dirtyBeforeView) e.preventDefault();
    });

    function openSwitcher() {
        const sw = optional('brain-switcher');
        const input = optional('brain-switcher-input');
        if (!sw || !input) return;
        sw.hidden = false;
        input.value = '';
        paintSwitcher('');
        if (typeof input.focus === 'function') input.focus();
    }

    function closeSwitcher() {
        const sw = optional('brain-switcher');
        if (sw) sw.hidden = true;
    }

    function paintSwitcher(query, extra) {
        const list = optional('brain-switcher-list');
        if (!list) return;
        const q = String(query || '').trim().toLowerCase();
        let rows = !q ? (recents.length ? recents : pages.slice(0, 8)) : pages.filter((page) => String(page.title).toLowerCase().indexOf(q) !== -1);
        (extra || []).forEach((page) => {
            if (page && !rows.some((row) => row.id === page.id)) rows.push(page);
        });
        rows = rows.slice(0, 12);
        switcherIndex = rows.length ? Math.min(switcherIndex, rows.length - 1) : 0;
        list.innerHTML = rows.length
            ? rows.map((page, index) => `<button type="button" class="vault-switcher-item${index === switcherIndex ? ' is-active' : ''}" role="option" data-id="${page.id}">${esc(page.title)}</button>`).join('')
            : '<p class="ld-meta">No pages.</p>';
    }

    function moveSwitcher(delta) {
        const list = optional('brain-switcher-list');
        if (!list) return;
        const buttons = Array.prototype.slice.call(list.querySelectorAll('[data-id]'));
        if (!buttons.length) return;
        switcherIndex = (switcherIndex + delta + buttons.length) % buttons.length;
        buttons.forEach((button, index) => button.classList.toggle('is-active', index === switcherIndex));
    }

    function openSwitcherPick() {
        const list = optional('brain-switcher-list');
        if (!list) return;
        const buttons = list.querySelectorAll('[data-id]');
        const button = buttons[switcherIndex] || buttons[0];
        if (!button) return;
        closeSwitcher();
        openPage(Number(button.dataset.id)).catch((err) => setStatus(err.message));
    }

    const switcherInput = optional('brain-switcher-input');
    if (switcherInput) {
        switcherInput.addEventListener('input', () => {
            const q = switcherInput.value.trim();
            paintSwitcher(q);
            clearTimeout(switcherTimer);
            if (q.length < 2) return;
            switcherTimer = setTimeout(() => {
                api.get('/pages?q=' + encodeURIComponent(q))
                    .then((res) => paintSwitcher(q, res.pages || []))
                    .catch(() => {});
            }, 160);
        });
        switcherInput.addEventListener('keydown', (event) => {
            if (event.key === 'ArrowDown') {
                event.preventDefault();
                moveSwitcher(1);
            } else if (event.key === 'ArrowUp') {
                event.preventDefault();
                moveSwitcher(-1);
            } else if (event.key === 'Enter') {
                event.preventDefault();
                openSwitcherPick();
            } else if (event.key === 'Escape') {
                event.preventDefault();
                closeSwitcher();
            }
        });
    }
    const switcherList = optional('brain-switcher-list');
    if (switcherList) switcherList.addEventListener('click', (event) => {
        const button = event.target && event.target.closest ? event.target.closest('[data-id]') : null;
        if (!button) return;
        closeSwitcher();
        openPage(Number(button.dataset.id)).catch((err) => setStatus(err.message));
    });
    const switcher = optional('brain-switcher');
    if (switcher) switcher.addEventListener('click', (event) => {
        if (event.target === switcher) closeSwitcher();
    });

    function showHover(anchor, title, pageId) {
        const card = optional('brain-hover');
        if (!card || !title) return;
        card.hidden = false;
        card.textContent = '';
        const heading = document.createElement('p');
        heading.className = 'vault-hover-title';
        heading.textContent = title;
        const copy = document.createElement('p');
        copy.className = 'vault-hover-copy';
        card.appendChild(heading);
        card.appendChild(copy);
        const id = Number(pageId);
        const cached = id ? pageCache.get(id) : null;
        if (cached && window.BrainBlocks) copy.textContent = window.BrainBlocks.excerpt(cached.body || '');
        else if (id) {
            api.get('/pages/' + id).then((res) => {
                pageCache.set(res.page.id, res.page);
                if (card.hidden === false && window.BrainBlocks) copy.textContent = window.BrainBlocks.excerpt(res.page.body || '');
            }).catch(() => {});
        }
        if (anchor && typeof anchor.getBoundingClientRect === 'function') {
            const rect = anchor.getBoundingClientRect();
            card.style.position = 'fixed';
            card.style.left = Math.max(8, rect.left) + 'px';
            card.style.top = (rect.bottom + 6) + 'px';
        }
    }

    function scheduleHover(anchor, title, pageId) {
        clearTimeout(hoverTimer);
        hoverTimer = setTimeout(() => showHover(anchor, title, pageId), 280);
    }

    if (optional('brain-hover') && typeof preview.addEventListener === 'function') {
        preview.addEventListener('mouseover', (event) => {
            const link = event.target && event.target.closest ? event.target.closest('.km-wiki') : null;
            if (!link) return;
            scheduleHover(link, link.dataset.title, link.dataset.page);
        });
        preview.addEventListener('mouseout', (event) => {
            const link = event.target && event.target.closest ? event.target.closest('.km-wiki') : null;
            if (!link) return;
            clearTimeout(hoverTimer);
            const card = optional('brain-hover');
            if (card) card.hidden = true;
        });
        preview.addEventListener('focusin', (event) => {
            const link = event.target && event.target.closest ? event.target.closest('.km-wiki') : null;
            if (link) scheduleHover(link, link.dataset.title, link.dataset.page);
        });
        let hold = null;
        preview.addEventListener('touchstart', (event) => {
            const link = event.target && event.target.closest ? event.target.closest('.km-wiki') : null;
            if (!link) return;
            hold = setTimeout(() => {
                link.dataset.held = '1';
                showHover(link, link.dataset.title, link.dataset.page);
            }, 450);
        });
        preview.addEventListener('touchend', () => clearTimeout(hold));
        preview.addEventListener('click', (event) => {
            const link = event.target && event.target.closest ? event.target.closest('.km-wiki') : null;
            if (link && link.dataset.held === '1') {
                event.preventDefault();
                delete link.dataset.held;
            }
        });
    }

    if (typeof setInterval === 'function') {
        setInterval(() => {
            if (!document.hidden) refreshPins();
        }, 45000);
    }

    if (window.VaultReplace) {
        window.VaultReplace.mount({
            api,
            esc,
            page() { return current; },
            folder() { return activeFolder; },
            folders: flatFolders,
            async flush() {
                if (dirty && current && !viewing) await flushSave();
            },
            show,
            setStatus,
            closeMenu: closeNoteMenu,
        });
    }

    const open = Number(shell.dataset.openPage || 0);
    loadList('').then(() => {
        if (open > 0) return openPage(open);
        if (pages[0]) return openPage(pages[0].id);
        show(null);
    }).catch((err) => setStatus(err.message));
})();
