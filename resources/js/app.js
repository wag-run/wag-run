import AlpineFlow from '../../vendor/getartisanflow/wireflow/dist/alpineflow.bundle.esm.js';
import './echo';
import { endsWithValue, insidePlaceholder, needsBrackets, placeholderRanges } from './placeholders';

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

    text() {
        return this.field()?.value ?? '';
    },

    /**
     * The selection, as offsets into the text.
     */
    caret() {
        const field = this.field();
        const end = field.value.length;

        return { start: field.selectionStart ?? end, end: field.selectionEnd ?? end };
    },

    moveCaret(offset) {
        this.field().setSelectionRange(offset, offset);
    },

    insert(text, start = null, end = null) {
        const field = this.field();

        if (! field) {
            return;
        }

        const caret = this.caret();

        field.focus();
        field.setSelectionRange(start ?? caret.start, end ?? caret.end);

        if (document.execCommand?.('insertText', false, text)) {
            return;
        }

        field.setRangeText(text, start ?? caret.start, end ?? caret.end, 'end');
        field.dispatchEvent(new Event('input', { bubbles: true }));
    },

    insideExpression() {
        return insidePlaceholder(this.text(), this.caret().start);
    },

    insertReference(path) {
        if (this.field()) {
            this.insert(this.insideExpression() ? path : `{{ ${path} }}`);
        }
    },

    /**
     * Inserts a call to a helper function. One that works on a value goes
     * after that value, as in name.upper(): after the selected text, after
     * what the cursor follows inside a placeholder, or onto the
     * placeholder the cursor is right behind, so picking data and then a
     * function, or one function after another, builds one expression. With
     * no value there yet, the cursor lands before the dot, ready for one;
     * otherwise between the parentheses, if the function takes more.
     */
    insertFunction(name, onValue = true, takesArguments = false) {
        if (! this.field()) {
            return;
        }

        const text = this.text();
        const caret = this.caret();
        let { start: from, end: to } = caret;
        let bare = this.insideExpression();

        if (! onValue) {
            return this.insert(bare ? `${name}()` : `{{ ${name}() }}`);
        }

        let follows = false;

        if (from === to && bare) {
            const before = text.slice(0, from).trimEnd();

            if (endsWithValue(before.slice(before.lastIndexOf('{{') + 2))) {
                follows = true;
                from = before.length;
            }
        } else if (from === to) {
            const behind = placeholderRanges(text).closed.find(([, close]) => close === from);

            if (behind) {
                const inner = text.slice(behind[0] + 2, from - 2);

                bare = true;
                from = behind[0] + 2 + inner.length - inner.trimStart().length;
                to = caret.start - 2 - (inner.length - inner.trimEnd().length);
            }
        }

        const value = text.slice(from, to).trim();
        const call = `${needsBrackets(value) ? `(${value})` : value}.${name}()`;
        const callStart = from + (bare ? 0 : 3);

        this.insert(bare ? call : `{{ ${call} }}`, from, to);

        if (value === '' && ! follows) {
            this.moveCaret(callStart);
        } else if (takesArguments) {
            this.moveCaret(callStart + call.length - 1);
        }
    },
};

/**
 * A field that takes placeholders and has a preview (x-ref="preview"): what
 * it would become is worked out on the server as the person types, while
 * the field has focus. previewWith names the Livewire method that works it
 * out.
 */
const expressionField = {
    ...insertsText,
    preview: null,
    previewLoading: false,
    focused: false,
    previewRequest: 0,
    previewTimer: null,

    /**
     * The preview shows only while the field, or anything beside it in the
     * root, has focus.
     */
    followFocus(field) {
        this.$root.addEventListener('focusin', () => {
            this.focused = true;
            this.schedulePreview(field);
        });
        this.$root.addEventListener('focusout', (event) => {
            this.focused = this.$root.contains(event.relatedTarget);
        });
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

/**
 * Swaps each {{ }} placeholder in JSON text for a stand-in that parses: a
 * placeholder inside a string becomes plain text, one in place of a value
 * becomes a string. restore() puts the placeholders back into text made
 * from the masked JSON. With $sameLength, each stand-in is as long as its
 * placeholder, so a place in the masked text is the same place in the text.
 */
function maskPlaceholders(text, sameLength = false) {
    const placeholders = [];
    let masked = '';
    let inString = false;

    for (let i = 0; i < text.length; i++) {
        const char = text[i];

        if (char === '{' && text[i + 1] === '{') {
            const close = text.indexOf('}}', i + 2);

            if (close !== -1) {
                const id = placeholders.push(text.slice(i, close + 2)) - 1;
                const length = close + 2 - i;

                if (sameLength) {
                    masked += inString ? 'x'.repeat(length) : `"${'x'.repeat(length - 2)}"`;
                } else {
                    masked += inString ? `__wagp${id}__` : `"__wagb${id}__"`;
                }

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
 * Where in $text the browser's JSON error says the problem is, or null if
 * it doesn't say: Chrome gives a position, Firefox a line and column, and
 * Safari neither.
 */
function jsonErrorOffset(message, text) {
    const last = Math.max(0, text.length - 1);
    const position = /position (\d+)/.exec(message);

    if (position) {
        return Math.min(Number(position[1]), last);
    }

    const place = /line (\d+) column (\d+)/.exec(message);

    if (place) {
        const lines = text.split('\n').slice(0, Number(place[1]) - 1);

        return Math.min(lines.reduce((offset, line) => offset + line.length + 1, 0) + Number(place[2]) - 1, last);
    }

    return /end of/i.test(message) ? last : null;
}

/**
 * The editor's chunk (code-editor.js), fetched the first time an editor or
 * viewer needs it. A failed fetch is tried again by the next one.
 */
let codeEditorChunk = null;

function loadCodeEditor() {
    codeEditorChunk ??= import('./code-editor').catch((error) => {
        codeEditorChunk = null;

        throw error;
    });

    return codeEditorChunk;
}

/**
 * A field that becomes a code editor (partials/code-field): JSON or text,
 * over one line or several, with {{ }} placeholders when it is templated.
 * The input or textarea keeps the value for Livewire, and is the field
 * itself until the editor has loaded, or if it never does. The editor
 * colours placeholders, suggests data references and functions inside them,
 * and underlines what is wrong.
 *
 * JSON is checked as it changes and formatted on request; a placeholder
 * counts as a value, so a templated body can still be checked.
 *
 * The editor is kept out of Alpine's data on purpose: wrapped in a
 * reactive proxy, it stops working.
 */
document.addEventListener('alpine:init', () => {
    window.Alpine.data('wagCode', (config = {}) => {
        let editor = null;
        let pulling = false;
        let checking = null;
        let stopWatching = null;

        return {
            ...expressionField,
            previewWith: config.previewWith ?? 'previewTemplate',
            language: config.language ?? 'text',
            templated: config.templated ?? false,
            state: 'empty',
            error: '',

            init() {
                this.$nextTick(() => this.mount());
            },

            destroy() {
                clearTimeout(checking);
                typeof stopWatching === 'function' && stopWatching();
                editor?.destroy();
                editor = null;
            },

            async mount() {
                const field = this.field();
                const host = this.$refs.editor;
                let code;

                if (! field || ! host) {
                    return;
                }

                field.addEventListener('input', () => this.changed());
                this.followFocus(field);
                this.check();

                const model = [...field.attributes].find((attribute) => attribute.name.startsWith('wire:model'))?.value;

                if (model && this.$wire) {
                    stopWatching = this.$wire.$watch(model, () => this.$nextTick(() => this.pull()));
                }

                try {
                    code = await loadCodeEditor();
                } catch {
                    return;
                }

                if (! this.$root.isConnected) {
                    return;
                }

                const single = field.tagName === 'INPUT';

                editor = code.create(host, {
                    value: field.value,
                    language: this.language,
                    templated: this.templated,
                    single,
                    readOnly: field.matches(':disabled'),
                    rows: Number(field.getAttribute('rows')) || 4,
                    label: config.label,
                    placeholder: field.getAttribute('placeholder') ?? '',
                    // Prose keeps the browser's spelling check; JSON and one-line values, such as URLs, don't want it.
                    spellcheck: ! single && this.language !== 'json',
                    suggest: this.templated ? () => this.suggestions() : null,
                    onChange: () => this.push(),
                });
                this.$root.querySelector('[data-flux-label]')?.addEventListener('click', () => editor?.focus());
                this.check();
            },

            /**
             * The editor's text goes to the field as if typed there, so
             * Livewire sends it the way wire:model says.
             */
            push() {
                const field = this.field();

                if (pulling || ! field || field.value === editor.text()) {
                    return;
                }

                field.value = editor.text();
                field.dispatchEvent(new Event('input', { bubbles: true }));
            },

            /**
             * The server changed the value: the editor takes it.
             */
            pull() {
                const field = this.field();

                if (editor && field && field.value !== editor.text()) {
                    pulling = true;
                    editor.replace(field.value);
                    pulling = false;
                }

                this.changed();
            },

            changed() {
                clearTimeout(checking);
                checking = setTimeout(() => this.check(), 200);
                this.schedulePreview(this.field());
            },

            setLanguage(language) {
                if (this.language === language) {
                    return;
                }

                this.language = language;
                editor?.setLanguage(language);
                this.check();
            },

            text() {
                return editor ? editor.text() : (this.field()?.value ?? '');
            },

            caret() {
                return editor ? editor.selection() : insertsText.caret.call(this);
            },

            moveCaret(offset) {
                return editor ? editor.moveCursor(offset) : insertsText.moveCaret.call(this, offset);
            },

            insert(text, start = null, end = null) {
                if (! editor) {
                    return insertsText.insert.call(this, text, start, end);
                }

                const caret = editor.selection();

                editor.replace(text, start ?? caret.start, end ?? caret.end);
                editor.focus();
            },

            /**
             * What the data picker beside the field offers, for the editor
             * to suggest as the person types inside a placeholder.
             */
            suggestions() {
                return {
                    references: [...this.$root.querySelectorAll('[data-path]')].map((item) => ({
                        path: item.dataset.path,
                        label: item.dataset.label ?? '',
                        type: item.dataset.type ?? '',
                    })),
                    functions: [...this.$root.querySelectorAll('[data-function]')].map((item) => ({
                        name: item.dataset.function,
                        signature: item.dataset.signature ?? '',
                        description: item.dataset.description ?? '',
                        onValue: item.dataset.onValue === 'true',
                        takesArguments: item.dataset.takesArguments === 'true',
                    })),
                };
            },

            parse(sameLength = false) {
                const text = this.text();
                const { masked, restore } = this.templated ? maskPlaceholders(text, sameLength) : { masked: text, restore: (json) => json };

                return { value: JSON.parse(masked), restore };
            },

            /**
             * Works out what is wrong with the text, a placeholder that
             * never closes or JSON that doesn't parse, and has the editor
             * underline it.
             */
            check() {
                const text = this.text();
                const problems = [];

                if (this.templated) {
                    const { unclosed } = placeholderRanges(text);

                    if (unclosed !== null) {
                        problems.push({ message: this.$root.dataset.unclosed ?? '', from: unclosed, to: text.length });
                    }
                }

                if (this.language !== 'json' || text.trim() === '') {
                    this.state = 'empty';
                } else {
                    try {
                        this.parse(true);
                        this.state = 'valid';
                    } catch (error) {
                        this.state = 'invalid';
                        this.error = error.message;
                        problems.push({ message: error.message, from: jsonErrorOffset(error.message, text) });
                    }
                }

                editor?.setProblems(problems);
            },

            /**
             * Formatting goes in as if typed, so undo restores the text
             * from before.
             */
            format() {
                const text = this.text();

                try {
                    const { value, restore } = this.parse();
                    const formatted = restore(JSON.stringify(value, null, 2));

                    if (formatted !== text) {
                        this.insert(formatted, 0, text.length);
                    }
                } catch {
                    // check() says what is wrong.
                }

                this.check();
            },

            /**
             * Until the editor has loaded, Enter in the JSON textarea keeps
             * the line's indentation, one level more after an opening
             * bracket.
             */
            newLine(event) {
                const field = this.field();

                if (editor || this.language !== 'json' || event.target !== field || event.shiftKey || event.isComposing) {
                    return;
                }

                const before = field.value.slice(0, field.selectionStart);
                const indent = before.slice(before.lastIndexOf('\n') + 1).match(/^\s*/)[0];
                const opens = /[[{]\s*$/.test(before);

                event.preventDefault();
                this.insert('\n' + indent + (opens ? '  ' : ''));
            },
        };
    });
});

/**
 * JSON to read (partials/json-viewer): the pre becomes a read-only editor
 * the first time it scrolls into view, so it folds and can be searched. The
 * pre stays the source: when Livewire changes its text, the editor follows.
 */
document.addEventListener('alpine:init', () => {
    window.Alpine.data('wagCodeViewer', (config = {}) => {
        let editor = null;
        let seen = null;
        let changes = null;

        return {
            init() {
                seen = new IntersectionObserver((entries) => {
                    if (entries.some((entry) => entry.isIntersecting)) {
                        seen.disconnect();
                        this.mount();
                    }
                });
                seen.observe(this.$root);
            },

            destroy() {
                seen?.disconnect();
                changes?.disconnect();
                editor?.destroy();
                editor = null;
            },

            async mount() {
                const source = this.$refs.source;
                const host = this.$refs.editor;
                let code;

                try {
                    code = await loadCodeEditor();
                } catch {
                    return;
                }

                if (! this.$root.isConnected || ! source || ! host) {
                    return;
                }

                editor = code.create(host, {
                    value: source.textContent,
                    language: 'json',
                    readOnly: true,
                    maxHeight: config.maxHeight ?? 320,
                    label: config.label,
                });

                changes = new MutationObserver(() => {
                    if (source.textContent !== editor.text()) {
                        editor.replace(source.textContent);
                    }
                });
                changes.observe(source, { childList: true, characterData: true, subtree: true });
            },
        };
    });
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
            // Not this.$root: the settings panel has its own Alpine scope,
            // where $root is the panel and the canvas is outside it.
            const container = document.querySelector('[data-editor-root] .flow-container');

            return container ? window.Alpine.$data(container) : null;
        },

        moveTimer: null,

        /**
         * The ids of the selected nodes, read from the canvas's own nodes
         * so the settings panel follows every way a selection changes.
         */
        get selection() {
            return (this.canvas()?.nodes ?? []).filter((node) => node.selected).map((node) => node.id);
        },

        selectedNodeIds() {
            return [...(this.canvas()?.selectedNodes ?? [])];
        },

        /**
         * Where these nodes sit on the canvas now.
         */
        positionsOf(ids) {
            const canvas = this.canvas();

            return ids.map((id) => canvas?.getNode(id)).filter(Boolean)
                .map((node) => ({ id: node.id, x: node.position.x, y: node.position.y }));
        },

        /**
         * Save every node a drag moved: the one under the pointer and the
         * rest of the selection, which moves with it.
         */
        saveDragged(detail) {
            if (! canEdit || ! detail?.node) {
                return;
            }

            const others = this.selectedNodeIds().filter((id) => id !== detail.node.id);

            this.$wire.moveNodes([
                { id: detail.node.id, x: detail.position?.x ?? detail.node.position.x, y: detail.position?.y ?? detail.node.position.y },
                ...this.positionsOf(others),
            ]);
        },

        /**
         * The arrow keys move the selected nodes on the canvas; save where
         * they end up once the keys have been still for a moment.
         */
        onKeyup(event) {
            if (! canEdit || ! event.key.startsWith('Arrow') || this.isTyping(event.target) || ! this.selectedNodeIds().length) {
                return;
            }

            clearTimeout(this.moveTimer);
            this.moveTimer = setTimeout(() => this.$wire.moveNodes(this.positionsOf(this.selectedNodeIds())), 400);
        },

        selectAllNodes() {
            const canvas = this.canvas();

            if (! canvas) {
                return;
            }

            canvas.deselectAll();
            canvas.nodes.forEach((node) => {
                canvas.selectedNodes.add(node.id);
                node.selected = true;
            });
            canvas._emitSelectionChange?.();

            if (canvas.nodes.length !== 1) {
                this.$wire.deselect();
            }
        },

        clearSelection() {
            this.canvas()?.deselectAll();
            this.$wire.deselect();
        },

        /**
         * Line the selected nodes up on an edge or centre line, or space
         * them evenly between the first and the last, and save it.
         */
        arrange(how) {
            const canvas = this.canvas();
            const nodes = this.selectedNodeIds().map((id) => canvas?.getNode(id)).filter(Boolean);

            if (! canEdit || nodes.length < 2) {
                return;
            }

            const width = (node) => node.dimensions?.width ?? 220;
            const height = (node) => node.dimensions?.height ?? 80;
            const left = Math.min(...nodes.map((node) => node.position.x));
            const right = Math.max(...nodes.map((node) => node.position.x + width(node)));
            const top = Math.min(...nodes.map((node) => node.position.y));
            const bottom = Math.max(...nodes.map((node) => node.position.y + height(node)));

            const spread = (axis, size) => {
                const sorted = [...nodes].sort((a, b) => a.position[axis] - b.position[axis]);
                const first = sorted[0];
                const last = sorted[sorted.length - 1];
                const gap = (last.position[axis] - first.position[axis] - sorted.slice(0, -1).reduce((sum, node) => sum + size(node), 0)) / (sorted.length - 1);
                let at = first.position[axis];

                sorted.forEach((node) => {
                    node.position[axis] = Math.round(at);
                    at += size(node) + gap;
                });
            };

            const moves = {
                left: (node) => (node.position.x = left),
                center: (node) => (node.position.x = Math.round((left + right) / 2 - width(node) / 2)),
                right: (node) => (node.position.x = right - width(node)),
                top: (node) => (node.position.y = top),
                middle: (node) => (node.position.y = Math.round((top + bottom) / 2 - height(node) / 2)),
                bottom: (node) => (node.position.y = bottom - height(node)),
            };

            if (how === 'horizontal') {
                spread('x', width);
            } else if (how === 'vertical') {
                spread('y', height);
            } else if (moves[how]) {
                nodes.forEach(moves[how]);
            } else {
                return;
            }

            this.$wire.moveNodes(this.positionsOf(nodes.map((node) => node.id)));
        },

        isTyping(target) {
            return target?.closest?.('input, textarea, select, [contenteditable]:not([contenteditable="false"]), .cm-editor') !== null;
        },

        onKeydown(event) {
            if (event.altKey || this.isTyping(event.target) || document.querySelector('dialog[open]')) {
                return;
            }

            const selected = this.selectedNodeIds();

            if (event.key === 'Escape' && ! (event.metaKey || event.ctrlKey) && selected.length && ! this.canvas()?.contextMenu?.show) {
                this.clearSelection();

                return;
            }

            if (! (event.metaKey || event.ctrlKey)) {
                return;
            }

            const key = event.key.toLowerCase();

            if (key === 'a' && ! event.shiftKey) {
                event.preventDefault();
                this.selectAllNodes();

                return;
            }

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
