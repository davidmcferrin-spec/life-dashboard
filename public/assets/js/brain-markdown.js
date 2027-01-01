/**
 * Vault preview. Storage stays Markdown. This returns sanitized HTML only:
 * text is escaped, and the only tags emitted are the ones built below.
 */
(function (root, factory) {
    const api = factory();
    if (typeof module !== 'undefined' && module.exports) {
        module.exports = api;
    }
    if (root) {
        root.BrainMarkdown = api;
    }
})(typeof window !== 'undefined' ? window : null, function () {
    function esc(value) {
        return String(value)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;');
    }

    function knownPages(pages) {
        const map = new Map();
        (pages || []).forEach((page) => {
            if (page && page.title) {
                map.set(String(page.title).toLowerCase(), page);
            }
        });
        return map;
    }

    // Code, links, and pictures are set aside first, so bold and italic can wrap them
    // and an underscore or a star inside an address stays as it is.
    function renderInline(text, known) {
        const kept = [];
        const keep = (html) => '\uE000' + (kept.push(html) - 1) + '\uE001';
        const re = /`([^`\n]+)`|!\[([^\]]*)\]\(((?:https?:\/\/|\/(?!\/))[^)\s]+)\)|\[\[([^\]|#]+)(?:#[^\]|]+)?(?:\|([^\]]+))?\]\]|\[([^\]\n]+)\]\((https?:\/\/[^)\s]+)\)|(https?:\/\/[^\s<>"`*\uE000\uE001]+)/g;
        let html = esc(String(text).replace(/[\uE000\uE001]/g, '').replace(re, (all, code, alt, src, wiki, label, name, href, bare) => {
            if (code !== undefined) return keep('<code>' + esc(code) + '</code>');
            if (src !== undefined) return keep(`<img class="km-img" alt="${esc(alt)}" src="${esc(src)}">`);
            if (wiki !== undefined) return keep(wikiLink(wiki.trim(), (label || wiki).trim(), known));
            if (href !== undefined) return keep(outside(href, emphasis(esc(name))));
            const end = /[.,;:!?)\]'_]+$/.exec(bare);
            const url = end ? bare.slice(0, -end[0].length) : bare;
            return keep(outside(url, esc(url))) + (end ? end[0] : '');
        }));
        html = emphasis(html);
        return html.replace(/\uE000(\d+)\uE001/g, (_, index) => kept[Number(index)]);
    }

    function outside(href, label) {
        return `<a href="${esc(href)}" rel="noopener noreferrer" target="_blank">${label}</a>`;
    }

    function wikiLink(target, label, known) {
        const page = known.get(target.toLowerCase());
        return page
            ? `<a class="km-wiki" data-page="${Number(page.id)}" data-title="${esc(target)}" href="/brain?page=${Number(page.id)}">${esc(label)}</a>`
            : `<span class="km-missing" data-title="${esc(target)}">${esc(label)}</span>`;
    }

    function emphasis(html) {
        return html
            .replace(/==([^=\n]+)==/g, '<mark>$1</mark>')
            // A dollar amount is not math: "$5 and $10" stays text.
            .replace(/\$(?![\s\d])([^$\n]*[^$\s])\$(?!\d)/g, '<span class="km-math">$1</span>')
            .replace(/\*\*([^*\n]+)\*\*/g, '<strong>$1</strong>')
            .replace(/(^|[^\w])__([^_\n]+)__(?!\w)/g, '$1<strong>$2</strong>')
            .replace(/\*([^*\n]+)\*/g, '<em>$1</em>')
            .replace(/(^|[^\w])_([^_\n]+)_(?!\w)/g, '$1<em>$2</em>')
            .replace(/~~([^~\n]+)~~/g, '<del>$1</del>');
    }

    function isTableRow(line) {
        return /^\s*\|.+\|\s*$/.test(line);
    }

    function isDivider(line) {
        return /^\s*\|?\s*:?-{3,}:?\s*(\|\s*:?-{3,}:?\s*)+\|?\s*$/.test(line);
    }

    function tableCells(line) {
        return line.trim().replace(/^\|/, '').replace(/\|$/, '').split('|').map((cell) => cell.trim());
    }

    const ITEM = /^(\s*)(?:([-*+])|\d+[.)])\s+(?:\[([ xX])\]\s+)?(.*)$/;

    function indentOf(line) {
        return /^\s*/.exec(line)[0].replace(/\t/g, '    ').length;
    }

    function itemKind(match) {
        if (match[3] !== undefined) return 'task';
        return match[2] ? 'ul' : 'ol';
    }

    /** One list, with the lists indented under its items. */
    function renderList(lines, start, known, options) {
        const indent = indentOf(lines[start]);
        const kind = itemKind(ITEM.exec(lines[start]));
        const items = [];
        let i = start;
        while (i < lines.length) {
            const match = ITEM.exec(lines[i]);
            if (!match || indentOf(lines[i]) !== indent || itemKind(match) !== kind) break;
            let inner = renderInline(match[4], known);
            if (kind === 'task') {
                const box = options && options.tick ? ` data-task-line="${i}"` : ' disabled';
                inner = `<label><input type="checkbox"${box}${match[3] === ' ' ? '' : ' checked'}> <span>${inner}</span></label>`;
            }
            i += 1;
            while (i < lines.length && lines[i].trim() !== '' && indentOf(lines[i]) > indent) {
                if (ITEM.test(lines[i])) {
                    const nested = renderList(lines, i, known, options);
                    inner += nested.html;
                    i = nested.next;
                } else {
                    inner += `<p>${renderInline(lines[i].trim(), known)}</p>`;
                    i += 1;
                }
            }
            items.push(kind === 'task' ? `<li class="km-task">${inner}</li>` : `<li>${inner}</li>`);
        }
        const first = /^\s*(\d+)/.exec(lines[start]);
        const from = kind === 'ol' && first && Number(first[1]) !== 1 ? ` start="${Number(first[1])}"` : '';
        const open = kind === 'task' ? '<ul class="km-tasks">' : `<${kind}${from}>`;
        return { html: open + items.join('') + (kind === 'ol' ? '</ol>' : '</ul>'), next: i };
    }

    /** Tick or clear the checkbox on one line of the Markdown. Every other byte stays. */
    function toggleTask(raw, line, checked) {
        const lines = String(raw).split('\n');
        if (lines[line] === undefined) return String(raw);
        lines[line] = lines[line].replace(/^(\s*(?:[-*+]|\d+[.)])\s+\[)[ xX](\])/, '$1' + (checked ? 'x' : ' ') + '$2');
        return lines.join('\n');
    }

    /** options.tick makes the checkboxes live. Each carries the line it came from. */
    function render(raw, pages, options) {
        const known = knownPages(pages);
        const lines = String(raw || '').replace(/\r\n/g, '\n').split('\n');
        const html = [];
        let i = 0;
        while (i < lines.length) {
            const line = lines[i];
            const fence = /^(```+|~~~+)/.exec(line);
            if (fence) {
                const mark = fence[1][0];
                const close = new RegExp('^' + mark + '{3,}\\s*$');
                i += 1;
                const code = [];
                while (i < lines.length && !close.test(lines[i])) {
                    code.push(lines[i]);
                    i += 1;
                }
                if (i < lines.length) i += 1;
                html.push(`<pre class="km-code"><code>${esc(code.join('\n'))}</code></pre>`);
                continue;
            }
            if (isTableRow(line) && i + 1 < lines.length && isDivider(lines[i + 1])) {
                const head = tableCells(line);
                i += 2;
                const body = [];
                while (i < lines.length && isTableRow(lines[i])) {
                    body.push(tableCells(lines[i]));
                    i += 1;
                }
                const th = head.map((cell) => `<th>${renderInline(cell, known)}</th>`).join('');
                const trs = body.map((row) => `<tr>${row.map((cell) => `<td>${renderInline(cell, known)}</td>`).join('')}</tr>`).join('');
                html.push(`<table class="km-table"><thead><tr>${th}</tr></thead><tbody>${trs}</tbody></table>`);
                continue;
            }
            const callout = line.match(/^>\s*\[!([a-z]+)\]\s*(.*)$/i);
            if (callout) {
                const kind = esc(callout[1].toLowerCase());
                const bits = [callout[2]];
                i += 1;
                while (i < lines.length && lines[i].startsWith('>')) {
                    bits.push(lines[i].replace(/^>\s?/, ''));
                    i += 1;
                }
                html.push(`<div class="km-callout km-${kind}">${bits.map((bit) => `<p>${renderInline(bit, known)}</p>`).join('')}</div>`);
                continue;
            }
            if (/^>\s?/.test(line)) {
                const bits = [];
                while (i < lines.length && /^>\s?/.test(lines[i])) {
                    bits.push(lines[i].replace(/^>\s?/, ''));
                    i += 1;
                }
                html.push(`<blockquote>${bits.map((bit) => `<p>${renderInline(bit, known)}</p>`).join('')}</blockquote>`);
                continue;
            }
            const heading = line.match(/^(#{1,6})\s+(.*)$/);
            if (heading) {
                const level = heading[1].length;
                html.push(`<h${level}>${renderInline(heading[2], known)}</h${level}>`);
                i += 1;
                continue;
            }
            if (/^(-{3,}|\*{3,})$/.test(line.trim())) {
                html.push('<hr>');
                i += 1;
                continue;
            }
            if (ITEM.test(line) && indentOf(line) < 4) {
                const list = renderList(lines, i, known, options);
                html.push(list.html);
                i = list.next;
                continue;
            }
            if (line.trim() === '') {
                i += 1;
                continue;
            }
            html.push(`<p>${renderInline(line, known)}</p>`);
            i += 1;
        }
        return html.join('') || '<p class="ld-meta">Nothing to preview.</p>';
    }

    return { render, toggleTask, esc };
});
