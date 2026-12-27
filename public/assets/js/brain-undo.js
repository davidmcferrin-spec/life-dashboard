/**
 * Client undo stack for the vault editor. Typing coalesces; structural
 * edits land as their own step. Depth stays bounded.
 */
(function (root, factory) {
    const api = factory();
    if (typeof module !== 'undefined' && module.exports) {
        module.exports = api;
    }
    if (root) {
        root.BrainUndo = api;
    }
})(typeof window !== 'undefined' ? window : null, function () {
    const DEFAULT_LIMIT = 150;
    const DEFAULT_COALESCE_MS = 800;

    function clone(entry) {
        return entry == null ? null : JSON.parse(JSON.stringify(entry));
    }

    function sameContent(a, b) {
        return !!(a && b && a.title === b.title && a.body === b.body);
    }

    function create(options) {
        const opts = options || {};
        const limit = opts.limit > 0 ? opts.limit : DEFAULT_LIMIT;
        const coalesceMs = opts.coalesceMs == null ? DEFAULT_COALESCE_MS : opts.coalesceMs;
        const now = typeof opts.now === 'function' ? opts.now : function () { return Date.now(); };
        let undo = [];
        let redo = [];
        let present = null;
        let coalescing = false;
        let lastTypeAt = 0;

        function trim() {
            while (undo.length > limit) undo.shift();
        }

        function reset(entry) {
            undo = [];
            redo = [];
            present = clone(entry);
            coalescing = false;
            lastTypeAt = 0;
        }

        function touch(entry) {
            if (!present) {
                present = clone(entry);
                return;
            }
            present = clone(entry);
        }

        function record(entry, kind) {
            const next = clone(entry);
            if (!present) {
                present = next;
                return;
            }
            if (sameContent(present, next)) {
                present = next;
                return;
            }
            const stamp = now();
            const burst = kind === 'type' && coalescing && (stamp - lastTypeAt) <= coalesceMs;
            if (!burst) {
                undo.push(clone(present));
                trim();
                redo = [];
            }
            present = next;
            if (kind === 'type') {
                coalescing = true;
                lastTypeAt = stamp;
            } else {
                coalescing = false;
                lastTypeAt = 0;
            }
        }

        function undoOnce() {
            if (!undo.length || !present) return null;
            redo.push(clone(present));
            present = undo.pop();
            coalescing = false;
            lastTypeAt = 0;
            return clone(present);
        }

        function redoOnce() {
            if (!redo.length || !present) return null;
            undo.push(clone(present));
            trim();
            present = redo.pop();
            coalescing = false;
            lastTypeAt = 0;
            return clone(present);
        }

        function breakCoalesce() {
            coalescing = false;
            lastTypeAt = 0;
        }

        return {
            reset: reset,
            touch: touch,
            record: record,
            undo: undoOnce,
            redo: redoOnce,
            breakCoalesce: breakCoalesce,
            canUndo: function () { return undo.length > 0; },
            canRedo: function () { return redo.length > 0; },
            current: function () { return clone(present); },
            depth: function () { return { undo: undo.length, redo: redo.length }; },
        };
    }

    return {
        create: create,
        DEFAULT_LIMIT: DEFAULT_LIMIT,
        DEFAULT_COALESCE_MS: DEFAULT_COALESCE_MS,
    };
});
