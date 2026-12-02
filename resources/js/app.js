import AlpineFlow from '../../vendor/getartisanflow/wireflow/dist/alpineflow.bundle.esm.js';
import './echo';

document.addEventListener('alpine:init', () => {
    window.Alpine.plugin(AlpineFlow);
});

/**
 * Inserts a data reference at the cursor of the field marked x-ref="input".
 * It goes in as if typed, through the browser's insertText command, so the
 * field's own undo and redo (Cmd/Ctrl+Z) include it, and the input event
 * that command fires tells Livewire the value changed. Where the command is
 * unavailable, the text is set directly, which undo does not see.
 *
 * A reference or function picked while the cursor is already inside a
 * {{ }} placeholder goes in bare, so it becomes part of that expression.
 */
const insertsText = {
    field() {
        const root = this.$refs.input;

        return root?.matches('input, textarea') ? root : root?.querySelector('input, textarea');
    },

    insert(text, start = null, end = null) {
        const field = this.field();

        if (! field) {
            return;
        }

        start ??= field.selectionStart ?? field.value.length;
        end ??= field.selectionEnd ?? field.value.length;

        field.focus();
        field.setSelectionRange(start, end);

        if (document.execCommand?.('insertText', false, text)) {
            return;
        }

        field.setRangeText(text, start, end, 'end');
        field.dispatchEvent(new Event('input', { bubbles: true }));
    },

    insideExpression(field) {
        const before = field.value.slice(0, field.selectionStart ?? field.value.length);
        const open = before.lastIndexOf('{{');

        return open !== -1 && before.indexOf('}}', open) === -1;
    },

    insertReference(path) {
        const field = this.field();

        if (field) {
            this.insert(this.insideExpression(field) ? path : `{{ ${path} }}`);
        }
    },

    /**
     * Inserts a call to a helper function. Selected text becomes its
     * argument; otherwise the cursor lands between the parentheses.
     */
    insertFunction(name, takesArguments = true) {
        const field = this.field();

        if (! field) {
            return;
        }

        const selected = field.value.slice(field.selectionStart, field.selectionEnd);
        const inside = this.insideExpression(field);
        const call = `${name}(${selected})`;

        this.insert(inside ? call : `{{ ${call} }}`);

        if (takesArguments && selected === '') {
            const cursor = field.selectionEnd - (inside ? 1 : 4);
            field.setSelectionRange(cursor, cursor);
        }
    },
};

const escapeHtml = (text) => text.replace(/[&<>"']/g, (char) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[char]);

/**
 * The position of the "}}" that closes a placeholder opened before $from,
 * minding quotes and braces the way the server does
 * (ExpressionTemplateEngine::closingBraces), or -1.
 */
function closingBraces(text, from) {
    let quote = null;
    let depth = 0;

    for (let i = from; i < text.length; i++) {
        const char = text[i];

        if (quote !== null) {
            if (char === '\\') {
                i++;
            } else if (char === quote) {
                quote = null;
            }

            continue;
        }

        if (char === '"' || char === "'") {
            quote = char;
        } else if (char === '{') {
            depth++;
        } else if (char === '}') {
            if (depth === 0 && text[i + 1] === '}') {
                return i;
            }

            depth = Math.max(0, depth - 1);
        }
    }

    return -1;
}

/**
 * The inside of a placeholder as HTML: strings and function names get
 * their own colour.
 */
function highlightExpression(expression) {
    return expression.replace(
        /("(?:\\.|[^"\\])*"?|'(?:\\.|[^'\\])*'?)|([A-Za-z_][A-Za-z0-9_]*)(?=\s*\()|([^"'A-Za-z_]+|[A-Za-z_][A-Za-z0-9_]*)/g,
        (match, string, call, other) => {
            if (string) {
                return `<span class="wag-x-string">${escapeHtml(string)}</span>`;
            }

            if (call) {
                return `<span class="wag-x-function">${escapeHtml(call)}</span>`;
            }

            return escapeHtml(other);
        },
    );
}

/**
 * Text with each {{ }} placeholder marked, as HTML. A placeholder that is
 * never closed is marked as a problem up to the end.
 */
function highlightTemplate(text) {
    let html = '';
    let offset = 0;
    let start;

    while ((start = text.indexOf('{{', offset)) !== -1) {
        html += escapeHtml(text.slice(offset, start));
        const close = closingBraces(text, start + 2);

        if (close === -1) {
            return html + `<span class="wag-x-unclosed">${escapeHtml(text.slice(start))}</span>`;
        }

        html += `<span class="wag-x"><span class="wag-x-brace">{{</span>${highlightExpression(text.slice(start + 2, close))}<span class="wag-x-brace">}}</span></span>`;
        offset = close + 2;
    }

    return html + escapeHtml(text.slice(offset));
}

/**
 * A field that takes placeholders: the text is drawn again, with the
 * placeholders coloured, in a layer (x-ref="highlight") laid exactly over
 * the field, whose own text turns transparent once the layer is ready. If
 * the field has a preview (x-ref="preview"), what it would become is
 * worked out on the server as the person types, while the field has focus.
 * previewWith names the Livewire method that works it out.
 */
const expressionField = {
    ...insertsText,
    preview: null,
    previewLoading: false,
    focused: false,
    previewRequest: 0,
    previewTimer: null,

    setUpExpressionField() {
        const field = this.field();
        const layer = this.$refs.highlight;

        if (! field || ! layer) {
            return;
        }

        const refresh = () => this.drawHighlight(field, layer);
        field.addEventListener('input', () => {
            refresh();
            this.schedulePreview(field);
        });
        field.addEventListener('scroll', () => this.followScroll(field, layer));
        new ResizeObserver(() => this.placeHighlight(field, layer)).observe(field);
        document.fonts?.ready.then(() => this.placeHighlight(field, layer));

        const model = [...field.attributes].find((attribute) => attribute.name.startsWith('wire:model'))?.value;

        if (model && this.$wire) {
            this.$wire.$watch(model, () => this.$nextTick(() => {
                refresh();
                this.schedulePreview(field);
            }));
        }

        this.$root.addEventListener('focusin', () => {
            this.focused = true;
            this.schedulePreview(field);
        });
        this.$root.addEventListener('focusout', (event) => {
            this.focused = this.$root.contains(event.relatedTarget);
        });

        this.placeHighlight(field, layer);
        layer.dataset.ready = '';
    },

    /**
     * Where the field sits inside the root, in layout pixels. A modal scales
     * as it opens, and everything measured on screen scales with it, so the
     * distance on screen is divided by how much the root is scaled.
     */
    fieldOffset(field) {
        const rootStyle = getComputedStyle(this.$root);
        const rootBox = this.$root.getBoundingClientRect();
        const fieldBox = field.getBoundingClientRect();
        const scaleX = rootBox.width / parseFloat(rootStyle.width) || 1;
        const scaleY = rootBox.height / parseFloat(rootStyle.height) || 1;

        return {
            top: (fieldBox.top - rootBox.top) / scaleY,
            left: (fieldBox.left - rootBox.left) / scaleX,
        };
    },

    placeHighlight(field, layer) {
        const style = getComputedStyle(field);
        const offset = this.fieldOffset(field);
        const isInput = field.tagName === 'INPUT';
        const borders = parseFloat(style.borderLeftWidth) + parseFloat(style.borderRightWidth);
        const scrollbar = isInput ? 0 : Math.max(0, field.offsetWidth - field.clientWidth - borders);

        for (const property of ['fontFamily', 'fontSize', 'fontWeight', 'fontStyle', 'letterSpacing', 'wordSpacing', 'textIndent', 'textTransform', 'tabSize',
            'paddingTop', 'paddingLeft', 'paddingBottom', 'borderTopWidth', 'borderRightWidth', 'borderBottomWidth', 'borderLeftWidth', 'boxSizing', 'textAlign']) {
            layer.style[property] = style[property];
        }

        Object.assign(layer.style, {
            top: `${offset.top}px`,
            left: `${offset.left}px`,
            width: `${field.offsetWidth}px`,
            height: `${field.offsetHeight}px`,
            paddingRight: `${parseFloat(style.paddingRight) + scrollbar}px`,
            whiteSpace: isInput ? 'pre' : 'pre-wrap',
            overflowWrap: isInput ? 'normal' : 'break-word',
            lineHeight: isInput ? `${field.clientHeight - parseFloat(style.paddingTop) - parseFloat(style.paddingBottom)}px` : style.lineHeight,
        });

        this.drawHighlight(field, layer);
    },

    drawHighlight(field, layer) {
        const value = field.value;
        layer.innerHTML = highlightTemplate(value) + (field.tagName === 'TEXTAREA' && value.endsWith('\n') ? ' ' : '');
        this.followScroll(field, layer);
    },

    followScroll(field, layer) {
        layer.scrollTop = field.scrollTop;
        layer.scrollLeft = field.scrollLeft;
    },

    schedulePreview(field) {
        if (! this.$refs.preview || ! this.$wire) {
            return;
        }

        clearTimeout(this.previewTimer);

        if (! field.value.includes('{{')) {
            this.preview = null;
            this.previewLoading = false;

            return;
        }

        this.previewLoading = true;
        this.previewTimer = setTimeout(async () => {
            const request = ++this.previewRequest;
            const preview = await this.$wire[this.previewWith ?? 'previewTemplate'](field.value);

            if (request === this.previewRequest) {
                this.preview = preview;
                this.previewLoading = false;
            }
        }, 350);
    },
};

/**
 * The ids of the nodes on the workflow canvas that a run can get to: the
 * triggers, and every node some trigger leads to.
 */
window.wagReached = (nodes, edges) => {
    const reached = new Set(nodes.filter((node) => node.data?.isTrigger).map((node) => node.id));
    const queue = [...reached];

    while (queue.length) {
        const current = queue.pop();

        for (const edge of edges) {
            if (edge.source === current && ! reached.has(edge.target)) {
                reached.add(edge.target);
                queue.push(edge.target);
            }
        }
    }

    return reached;
};

/**
 * Whether no trigger leads to a node on the workflow canvas, so a run can
 * never reach it. Read by the canvas node template, which redraws as
 * connections are added and removed.
 */
window.wagHasNoInput = (id, nodes, edges) => ! window.wagReached(nodes, edges).has(id);

/**
 * Keeps the look of the workflow editor's connections in step as they are
 * added and removed: one leaving an "on error" output is red and dashed, and
 * one leaving a node with no input is dashed.
 */
document.addEventListener('alpine:init', () => {
    window.Alpine.data('wagEdgeClasses', () => ({
        effect: null,

        init() {
            const canvas = window.Alpine.$data(this.$el.closest('.flow-container'));

            this.effect = window.Alpine.effect(() => {
                const reached = window.wagReached(canvas.nodes, canvas.edges);

                for (const edge of canvas.edges) {
                    const classes = (edge.class ?? '').split(' ').filter((name) => name && ! ['wag-edge-error', 'wag-edge-no-input'].includes(name));

                    if (edge.sourceHandle === 'error') {
                        classes.push('wag-edge-error');
                    }

                    if (! reached.has(edge.source)) {
                        classes.push('wag-edge-no-input');
                    }

                    if ((edge.class ?? '') !== classes.join(' ')) {
                        edge.class = classes.join(' ');
                    }
                }
            });
        },

        destroy() {
            if (this.effect) {
                window.Alpine.release(this.effect);
            }
        },
    }));
});

document.addEventListener('alpine:init', () => {
    window.Alpine.data('wagInsert', (previewWith = 'previewTemplate') => ({
        ...expressionField,
        previewWith,

        init() {
            this.$nextTick(() => this.setUpExpressionField());
        },
    }));
});

/**
 * Swaps each {{ }} placeholder in JSON text for a stand-in that parses: a
 * placeholder inside a string becomes plain text, one in place of a value
 * becomes a string. restore() puts the placeholders back into text made
 * from the masked JSON.
 */
function maskPlaceholders(text) {
    const placeholders = [];
    let masked = '';
    let inString = false;

    for (let i = 0; i < text.length; i++) {
        const char = text[i];

        if (char === '{' && text[i + 1] === '{') {
            const close = text.indexOf('}}', i + 2);

            if (close !== -1) {
                const id = placeholders.push(text.slice(i, close + 2)) - 1;
                masked += inString ? `__wagp${id}__` : `"__wagb${id}__"`;
                i = close + 1;

                continue;
            }
        }

        if (inString && char === '\\') {
            masked += char + (text[i + 1] ?? '');
            i++;

            continue;
        }

        if (char === '"') {
            inString = ! inString;
        }

        masked += char;
    }

    return {
        masked,
        restore: (json) => json
            .replace(/"__wagb(\d+)__"/g, (match, id) => placeholders[id])
            .replace(/__wagp(\d+)__/g, (match, id) => placeholders[id]),
    };
}

/**
 * A textarea for JSON (partials/json-editor): it checks the JSON as it
 * changes, keeps the line's indentation on Enter (one level more after an
 * opening bracket) and formats it on request. Formatting goes in as if
 * typed, so undo restores the text from before.
 */
document.addEventListener('alpine:init', () => {
    window.Alpine.data('wagJsonEditor', () => ({
        ...expressionField,
        state: 'empty',
        error: '',

        init() {
            this.$nextTick(() => {
                this.check();
                this.setUpExpressionField();
            });
        },

        parse() {
            const { masked, restore } = maskPlaceholders(this.field()?.value ?? '');

            return { value: JSON.parse(masked), restore };
        },

        check() {
            if ((this.field()?.value ?? '').trim() === '') {
                this.state = 'empty';

                return;
            }

            try {
                this.parse();
                this.state = 'valid';
            } catch (error) {
                this.state = 'invalid';
                this.error = error.message;
            }
        },

        format() {
            const field = this.field();

            try {
                const { value, restore } = this.parse();
                const formatted = restore(JSON.stringify(value, null, 2));

                if (formatted !== field.value) {
                    this.insert(formatted, 0, field.value.length);
                }

                this.check();
            } catch (error) {
                this.state = 'invalid';
                this.error = error.message;
            }
        },

        newLine(event) {
            const field = this.field();

            if (event.target !== field || event.shiftKey || event.isComposing) {
                return;
            }

            const before = field.value.slice(0, field.selectionStart);
            const indent = before.slice(before.lastIndexOf('\n') + 1).match(/^\s*/)[0];
            const opens = /[[{]\s*$/.test(before);

            event.preventDefault();
            this.insert('\n' + indent + (opens ? '  ' : ''));
        },
    }));
});

/**
 * WireFlow reports refused connections as a "flux-toast" event; show them
 * with Flux's toast.
 */
window.addEventListener('flux-toast', (event) => {
    const detail = Array.isArray(event.detail) ? event.detail[0] : event.detail;

    window.Flux?.toast({ variant: detail?.variant ?? 'warning', text: detail?.text ?? '' });
});

/**
 * Workflow editor shortcuts: undo and redo (Cmd/Ctrl+Z, Cmd/Ctrl+Shift+Z or
 * Ctrl+Y), and copy, cut and paste of the selected nodes (Cmd/Ctrl+C, X, V).
 * The server keeps the history and the clipboard, so they never run while
 * the user is typing in a field or a dialog is open.
 */
document.addEventListener('alpine:init', () => {
    window.Alpine.data('wagEditorShortcuts', (canEdit, deleteLabels = {}) => ({
        /**
         * Ask before deleting nodes, however the deletion started: the
         * Delete key, a context menu or the settings panel.
         */
        confirmNodeDelete(count) {
            return this.$confirm({
                title: count === 1 ? deleteLabels.one : deleteLabels.many.replace(':count', count),
                message: deleteLabels.message,
                confirm: deleteLabels.confirm,
            });
        },

        canvas() {
            const container = this.$root.querySelector('.flow-container');

            return container ? window.Alpine.$data(container) : null;
        },

        selectedNodeIds() {
            return [...(this.canvas()?.selectedNodes ?? [])];
        },

        isTyping(target) {
            return target?.closest?.('input, textarea, select, [contenteditable]:not([contenteditable="false"])') !== null;
        },

        onKeydown(event) {
            if (! (event.metaKey || event.ctrlKey) || event.altKey || this.isTyping(event.target) || document.querySelector('dialog[open]')) {
                return;
            }

            const key = event.key.toLowerCase();
            const selected = this.selectedNodeIds();

            if (key === 'c' && selected.length && ! window.getSelection()?.toString()) {
                event.preventDefault();
                this.$wire.copyNodes(selected);

                return;
            }

            if (! canEdit) {
                return;
            }

            if (key === 'z' && ! event.shiftKey) {
                event.preventDefault();
                this.$wire.undo();
            } else if ((key === 'z' && event.shiftKey) || (key === 'y' && ! event.metaKey)) {
                event.preventDefault();
                this.$wire.redo();
            } else if (key === 'x' && selected.length) {
                event.preventDefault();
                this.$wire.cutNodes(selected);
            } else if (key === 'v') {
                event.preventDefault();
                this.$wire.pasteNodes();
            }
        },
    }));
});

/**
 * Whether the workflow editor shows its settings panel (the workflow's
 * settings, or the selected node's). The choice is remembered in this
 * browser. Opening a node's settings (or the workflow's, from the canvas
 * menu) while the panel is hidden shows it only until the next click on
 * the canvas; using the panel's own button keeps the choice.
 */
document.addEventListener('alpine:init', () => {
    window.Alpine.store('editorLayout', {
        settings: localStorage.getItem('wag.settingsPanel') !== 'hidden',
        settingsForNode: false,

        toggleSettings() {
            this.settings = ! this.settings;
            this.settingsForNode = false;
            localStorage.setItem('wag.settingsPanel', this.settings ? 'shown' : 'hidden');
        },

        showSettingsForNode() {
            if (! this.settings) {
                this.settings = true;
                this.settingsForNode = true;
            }
        },

        nodeDeselected() {
            if (this.settingsForNode) {
                this.settings = false;
                this.settingsForNode = false;
            }
        },
    });
});

/**
 * A delete button that sits on each selected connection in the workflow
 * editor, following it as the canvas pans, zooms or nodes move.
 */
document.addEventListener('alpine:init', () => {
    window.Alpine.data('wagEdgeTrash', () => ({
        buttons: [],
        effect: null,

        init() {
            const canvas = window.Alpine.$data(this.$el.closest('.flow-container'));

            this.effect = window.Alpine.effect(() => {
                const ids = [...(canvas.selectedEdges ?? [])];
                const { x, y, zoom } = canvas.viewport;

                for (const id of ids) {
                    const edge = canvas.edges.find((candidate) => candidate.id === id);

                    for (const node of canvas.nodes.filter((candidate) => candidate.id === edge?.source || candidate.id === edge?.target)) {
                        void node.position.x;
                        void node.position.y;
                    }
                }

                requestAnimationFrame(() => this.place(canvas, ids, x, y, zoom));
            });
        },

        destroy() {
            if (this.effect) {
                window.Alpine.release(this.effect);
            }
        },

        place(canvas, ids, x, y, zoom) {
            this.buttons = ids.flatMap((id) => {
                const path = canvas.getEdgePathElement?.(id);
                const length = path?.getTotalLength?.();

                if (! length) {
                    return [];
                }

                const point = path.getPointAtLength(length / 2);

                return [{ id, left: x + point.x * zoom, top: y + point.y * zoom }];
            });
        },

        remove(id) {
            window.Alpine.$data(this.$el.closest('.flow-container')).removeEdges([id]);
        },
    }));
});

/**
 * $confirm({ title, message, confirm, danger }) opens the app's confirmation
 * modal (partials/confirm-dialog) and resolves to true when the person
 * confirms, false when they cancel or close it. Use it instead of
 * wire:confirm, which shows the browser's native dialog:
 *
 *     x-on:click="$confirm({ title: '…', message: '…' }).then((ok) => ok && $wire.delete(id))"
 */
document.addEventListener('alpine:init', () => {
    window.Alpine.store('confirmDialog', {
        title: '',
        message: '',
        confirmLabel: '',
        danger: true,
        resolver: null,

        ask({ title = '', message = '', confirm = '', danger = true } = {}) {
            this.settle(false);
            Object.assign(this, { title, message, confirmLabel: confirm, danger });

            return new Promise((resolve) => {
                this.resolver = resolve;
                window.Flux.modal('confirm-dialog').show();
            });
        },

        settle(answer) {
            const resolve = this.resolver;
            this.resolver = null;
            resolve?.(answer);
        },
    });

    window.Alpine.magic('confirm', () => (options) => window.Alpine.store('confirmDialog').ask(options));
});

/**
 * The handle on the desktop sidebar's edge, a sibling of the sidebar so its
 * knob can straddle the border. Dragging it sets the sidebar's
 * width, which is remembered in this browser. Dragging narrower than
 * snapWidth collapses the sidebar to Flux's icon rail, and dragging out from
 * the rail opens it again. Double-clicking the handle, or pressing Enter on
 * it, collapses or expands the sidebar, and the arrow keys change its width.
 * Collapsing by dragging keeps the width it had before, for when it opens
 * again. Flux remembers whether the sidebar is collapsed.
 *
 * The handle is the one place that collapses and expands the sidebar, so
 * Flux's own single click on the collapsed rail's padding is stopped here,
 * and the sidebar's markup turns off the expand cursor Flux shows for it.
 *
 * resources/views/partials/sidebar-width.blade.php applies the saved width
 * before the page paints, with the same storage key and limits.
 */
document.addEventListener('alpine:init', () => {
    const storageKey = 'wag.sidebar-width';
    const defaultWidth = 256;

    window.Alpine.data('wagSidebarResize', () => ({
        minWidth: 200,
        maxWidth: 360,
        snapWidth: 180,
        keyStep: 16,
        width: defaultWidth,
        dragging: false,
        drag: null,
        railClick: null,

        init() {
            let saved = null;

            try {
                saved = Number(window.localStorage.getItem(storageKey));
            } catch {}

            this.width = saved ? this.clamp(saved) : defaultWidth;
            this.apply();

            this.railClick = (event) => {
                if (event.target === event.currentTarget) {
                    event.stopImmediatePropagation();
                }
            };
            this.sidebar()?.addEventListener('click', this.railClick, { capture: true });
        },

        destroy() {
            this.sidebar()?.removeEventListener('click', this.railClick, { capture: true });
            document.body.classList.remove('wag-sidebar-resizing');
        },

        sidebar() {
            return document.querySelector('ui-sidebar[data-flux-sidebar]');
        },

        isCollapsed() {
            return this.sidebar()?.hasAttribute('data-flux-sidebar-collapsed-desktop') ?? false;
        },

        setCollapsed(collapsed) {
            if (this.isCollapsed() !== collapsed) {
                document.dispatchEvent(new CustomEvent('flux-sidebar-toggle'));
            }
        },

        clamp(width) {
            return Math.round(Math.min(this.maxWidth, Math.max(this.minWidth, width)));
        },

        apply() {
            document.documentElement.style.setProperty('--wag-sidebar-width', `${this.width}px`);
        },

        save() {
            try {
                window.localStorage.setItem(storageKey, String(this.width));
            } catch {}
        },

        start(event) {
            if (event.button !== 0) {
                return;
            }

            event.preventDefault();
            event.currentTarget.setPointerCapture(event.pointerId);

            const sidebar = this.sidebar();

            this.drag = {
                x: event.clientX,
                from: sidebar.getBoundingClientRect().width,
                width: this.width,
                direction: getComputedStyle(sidebar).direction === 'rtl' ? -1 : 1,
                moved: false,
            };
        },

        move(event) {
            const drag = this.drag;

            if (! drag) {
                return;
            }

            const distance = (event.clientX - drag.x) * drag.direction;

            if (! drag.moved && Math.abs(distance) < 3) {
                return;
            }

            if (! drag.moved) {
                drag.moved = true;
                this.dragging = true;
                document.body.classList.add('wag-sidebar-resizing');
            }

            const width = drag.from + distance;

            if (width < this.snapWidth) {
                this.setCollapsed(true);

                return;
            }

            this.setCollapsed(false);
            this.width = this.clamp(width);
            this.apply();
        },

        end() {
            if (this.drag?.moved) {
                if (this.isCollapsed()) {
                    this.width = this.drag.width;
                    this.apply();
                } else {
                    this.save();
                }
            }

            this.drag = null;
            this.dragging = false;
            document.body.classList.remove('wag-sidebar-resizing');
        },

        toggle() {
            this.setCollapsed(! this.isCollapsed());
        },

        key(event) {
            if (event.key === 'Enter' || event.key === ' ') {
                event.preventDefault();
                this.toggle();

                return;
            }

            const step = { ArrowLeft: -this.keyStep, ArrowRight: this.keyStep }[event.key];

            if (! step) {
                return;
            }

            event.preventDefault();

            const direction = getComputedStyle(this.sidebar()).direction === 'rtl' ? -1 : 1;
            const grow = step * direction > 0;

            if (this.isCollapsed()) {
                if (grow) {
                    this.setCollapsed(false);
                }

                return;
            }

            if (! grow && this.width <= this.minWidth) {
                this.setCollapsed(true);

                return;
            }

            this.width = this.clamp(this.width + step * direction);
            this.apply();
            this.save();
        },
    }));
});


/**
 * Who else has the open workflow in the editor, and which node's settings
 * each of them has open. The editor's toolbar and the canvas nodes read it.
 */
document.addEventListener('alpine:init', () => {
    window.Alpine.store('presence', {
        people: [],
        focus: {},

        show(people, me) {
            const others = new Map(people.filter((person) => person.id !== me).map((person) => [person.id, person]));

            this.people = [...others.values()].sort((a, b) => Number(a.view_only) - Number(b.view_only) || a.name.localeCompare(b.name));
            this.focus = Object.fromEntries(Object.entries(this.focus).filter(([id]) => others.has(id)));
        },

        on(nodeId) {
            return this.people.filter((person) => this.focus[person.id] === nodeId);
        },
    });

    /**
     * Joins the workflow's channel while the editor is open. It keeps the
     * presence store current, and when someone else saves the draft it has
     * the editor catch up, waiting until the person stops dragging or typing.
     */
    window.Alpine.data('wagPresence', (workflowId, me) => ({
        channel: `workflows.${workflowId}`,
        members: [],
        pointerDown: false,
        syncTimer: null,

        init() {
            if (! window.Echo) {
                return;
            }

            this.onPointerDown = (event) => { this.pointerDown = event.target.closest?.('.flow-container') !== null; };
            this.onPointerUp = () => { this.pointerDown = false; };
            this.onConnected = () => this.syncSoon();
            window.addEventListener('pointerdown', this.onPointerDown, true);
            window.addEventListener('pointerup', this.onPointerUp, true);
            window.Echo.connector.pusher.connection.bind('connected', this.onConnected);

            window.Echo.join(this.channel)
                .here((members) => this.setMembers(members))
                .joining((member) => {
                    this.setMembers([...this.members, member]);

                    if (this.$wire.selected) {
                        this.$wire.announceFocus();
                    }
                })
                .leaving((member) => this.setMembers(this.members.filter((other) => other.id !== member.id)))
                .listen('.draft.changed', (event) => event.revision > this.$wire.seenRevision && this.syncSoon())
                .listen('.focus.changed', (event) => {
                    if (event.user !== me) {
                        this.$store.presence.focus = { ...this.$store.presence.focus, [event.user]: event.node };
                    }
                });
        },

        destroy() {
            if (! window.Echo) {
                return;
            }

            clearTimeout(this.syncTimer);
            window.removeEventListener('pointerdown', this.onPointerDown, true);
            window.removeEventListener('pointerup', this.onPointerUp, true);
            window.Echo.connector.pusher.connection.unbind('connected', this.onConnected);
            window.Echo.leave(this.channel);
            this.$store.presence.show([], me);
        },

        setMembers(members) {
            this.members = members;
            this.$store.presence.show(members, me);
        },

        busy() {
            return this.pointerDown || document.activeElement?.closest?.('input, textarea, select, [contenteditable]:not([contenteditable="false"])') != null;
        },

        syncSoon() {
            clearTimeout(this.syncTimer);
            this.syncTimer = setTimeout(() => (this.busy() ? this.syncSoon() : this.$wire.syncDraft()), 400);
        },
    }));
});
