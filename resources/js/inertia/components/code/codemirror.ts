/**
 * The CodeMirror side of the code editors and viewers. It is a chunk of its
 * own, loaded through load.ts the first time a page shows one, so pages
 * without code never pay for it. A port of resources/js/code-editor.js,
 * which the Livewire pages still use.
 *
 * The editors are styled from resources/css/app.css (the wag-code classes),
 * so they follow the app's colours and dark mode with no theme of their own.
 * JSON is checked by the component (code-editor.tsx), which knows about
 * {{ }} placeholders, and reports what is wrong through setProblems().
 */
import { acceptCompletion, autocompletion, closeBrackets, closeBracketsKeymap, pickedCompletion, type Completion, type CompletionContext, type CompletionResult } from '@codemirror/autocomplete';
import { defaultKeymap, history, historyKeymap } from '@codemirror/commands';
import { bracketMatching, foldGutter, foldKeymap, foldService, HighlightStyle, indentOnInput, indentUnit, StreamLanguage, syntaxHighlighting, type StringStream } from '@codemirror/language';
import { setDiagnostics } from '@codemirror/lint';
import { search, searchKeymap } from '@codemirror/search';
import { Compartment, EditorState, type Extension, type Range } from '@codemirror/state';
import { Decoration, EditorView, keymap, lineNumbers, placeholder as placeholderText, ViewPlugin, type DecorationSet, type ViewUpdate } from '@codemirror/view';
import { tags } from '@lezer/highlight';
import { closingBraces, expressionParts, placeholderRanges } from './placeholders';
import type { CodeLanguage, HelperFunction, PickerItem } from './types';

/**
 * What the editor suggests inside a placeholder: the data picker's items
 * and the helper functions.
 */
export interface Suggestions {
    references: PickerItem[];
    functions: HelperFunction[];
}

/**
 * Something wrong with the text, as offsets into it. A problem with no
 * place (from: null) marks nothing.
 */
export interface Problem {
    message: string;
    from: number | null;
    to?: number;
}

export interface EditorOptions {
    value?: string;
    language?: CodeLanguage;
    /** Takes {{ }} placeholders. */
    templated?: boolean;
    readOnly?: boolean;
    /** One line, like an input. */
    single?: boolean;
    /** The fewest lines shown. */
    rows?: number;
    /** Pixels, after which it scrolls. */
    maxHeight?: number;
    /** For screen readers. */
    label?: string;
    placeholder?: string;
    spellcheck?: boolean;
    /** What to suggest inside a placeholder, read each time. */
    suggest?: (() => Suggestions) | null;
    /** Called when the text changes. */
    onChange?: () => void;
}

/**
 * The handle the components work an editor through.
 */
export interface EditorHandle {
    destroyed: boolean;
    text(): string;
    focus(): void;
    hasFocus(): boolean;
    destroy(): void;
    replace(text: string, from?: number, to?: number): void;
    selection(): { start: number; end: number };
    moveCursor(offset: number): void;
    setProblems(problems: Problem[]): void;
    setLanguage(name: CodeLanguage): void;
}

interface PlaceholderState {
    placeholder: boolean;
    quote: string | null;
    braces: number;
}

interface JsonState extends PlaceholderState {
    depth: number;
    string: string | null;
}

/**
 * Reads on through a {{ }} placeholder to the "}}" that closes it, minding
 * quotes and braces the way closingBraces() does. The placeholder may run
 * over several lines.
 */
function readPlaceholder(stream: StringStream, state: PlaceholderState): void {
    while (! stream.eol()) {
        const char = stream.next();

        if (state.quote !== null) {
            if (char === '\\') {
                stream.next();
            } else if (char === state.quote) {
                state.quote = null;
            }
        } else if (char === '"' || char === "'") {
            state.quote = char;
        } else if (char === '{') {
            state.braces++;
        } else if (char === '}') {
            if (state.braces === 0 && stream.peek() === '}') {
                stream.next();
                state.placeholder = false;

                return;
            }

            state.braces = Math.max(0, state.braces - 1);
        }
    }
}

/**
 * JSON as the app's fields take it: with $templated, a {{ }} placeholder
 * may stand for a value or sit inside a string. CodeMirror's own JSON
 * grammar reads a placeholder as broken JSON and loses its place, so this
 * one steps over them. It names each part for jsonClasses, and keeps the
 * bracket depth so a new line indents itself.
 */
function jsonLanguage(templated: boolean) {
    const opensPlaceholder = (stream: StringStream, state: JsonState) => {
        if (! templated || ! stream.match('{{')) {
            return false;
        }

        Object.assign(state, { placeholder: true, quote: null, braces: 0 });

        return true;
    };

    return StreamLanguage.define<JsonState>({
        name: templated ? 'json-template' : 'json',

        startState: () => ({ depth: 0, string: null, placeholder: false, quote: null, braces: 0 }),

        token(stream, state) {
            if (state.placeholder) {
                readPlaceholder(stream, state);

                return null;
            }

            if (state.string !== null) {
                if (opensPlaceholder(stream, state)) {
                    return null;
                }

                while (! stream.eol() && ! (templated && stream.match('{{', false))) {
                    const char = stream.next();

                    if (char === '\\') {
                        stream.next();
                    } else if (char === '"') {
                        const name = state.string;
                        state.string = null;

                        return name;
                    }
                }

                return state.string;
            }

            if (stream.eatSpace() || opensPlaceholder(stream, state)) {
                return null;
            }

            const char = stream.next() ?? '';

            if (char === '"') {
                state.string = stream.match(/^(?:[^"\\]|\\.)*"\s*:/, false) ? 'propertyName' : 'string';

                return state.string;
            }

            if (char === '{' || char === '[') {
                state.depth++;

                return char === '{' ? 'brace' : 'squareBracket';
            }

            if (char === '}' || char === ']') {
                state.depth = Math.max(0, state.depth - 1);

                return char === '}' ? 'brace' : 'squareBracket';
            }

            if (char === ',' || char === ':') {
                return 'separator';
            }

            if (/[-\d]/.test(char)) {
                stream.match(/^\d*(?:\.\d+)?(?:[eE][+-]?\d+)?/);

                return 'number';
            }

            if (/[a-z]/.test(char)) {
                stream.match(/^[a-z]*/);

                return ({ true: 'bool', false: 'bool', null: 'null' } as Record<string, string>)[stream.current()] ?? null;
            }

            return null;
        },

        indent(state, textAfter, context) {
            if (state.string !== null || state.placeholder) {
                return null;
            }

            return Math.max(0, state.depth - (/^\s*[}\]]/.test(textAfter) ? 1 : 0)) * context.unit;
        },

        languageData: {
            closeBrackets: { brackets: ['[', '{', '"'] },
            indentOnInput: /^\s*[}\]]$/,
        },
    });
}

/**
 * Lets a line that ends by opening an object or array fold down to its
 * closing bracket. Strings and placeholders are stepped over. A bracket
 * that doesn't close within $reach characters doesn't fold, so a very long
 * document stays quick.
 */
const foldsBrackets = foldService.of((state, lineStart, lineEnd) => {
    const reach = 200000;
    const line = state.doc.sliceString(lineStart, lineEnd);
    const opens = /[{[]\s*$/.exec(line);

    if (! opens || line.slice(0, opens.index).endsWith('{')) {
        return null;
    }

    const from = lineStart + opens.index + 1;
    const text = state.doc.sliceString(from, Math.min(state.doc.length, from + reach));
    let depth = 0;

    for (let i = 0; i < text.length; i++) {
        const char = text[i];

        if (char === '"') {
            for (i++; i < text.length && text[i] !== '"'; i++) {
                if (text[i] === '\\') {
                    i++;
                } else if (text[i] === '{' && text[i + 1] === '{' && closingBraces(text, i + 2) !== -1) {
                    i = closingBraces(text, i + 2) + 1;
                }
            }
        } else if (char === '{' && text[i + 1] === '{') {
            const close = closingBraces(text, i + 2);

            if (close === -1) {
                return null;
            }

            i = close + 1;
        } else if (char === '{' || char === '[') {
            depth++;
        } else if (char === '}' || char === ']') {
            if (depth === 0) {
                return state.doc.lineAt(from + i).number > state.doc.lineAt(from).number ? { from, to: from + i } : null;
            }

            depth--;
        }
    }

    return null;
});

/**
 * JSON's parts by class, so the stylesheet can set them apart by shade and
 * weight: colour is kept for placeholders, as in the rest of the app.
 */
const jsonClasses = HighlightStyle.define([
    { tag: tags.propertyName, class: 'wag-code-key' },
    { tag: tags.string, class: 'wag-code-string' },
    { tag: tags.number, class: 'wag-code-number' },
    { tag: [tags.bool, tags.null], class: 'wag-code-word' },
    { tag: [tags.separator, tags.squareBracket, tags.brace], class: 'wag-code-mark' },
]);

/**
 * Marks each {{ }} placeholder, and the braces, function names and quoted
 * text inside it, with the wag-x classes.
 */
function markPlaceholders(text: string): DecorationSet {
    const marks: Array<Range<Decoration>> = [];
    const mark = (name: string, from: number, to: number) => marks.push(Decoration.mark({ class: name }).range(from, to));

    for (const [start, end] of placeholderRanges(text).closed) {
        mark('wag-x', start, end);
        mark('wag-x-brace', start, start + 2);
        mark('wag-x-brace', end - 2, end);

        for (const part of expressionParts(text.slice(start + 2, end - 2))) {
            mark(`wag-x-${part.kind}`, start + 2 + part.from, start + 2 + part.to);
        }
    }

    return Decoration.set(marks, true);
}

const placeholderMarks = ViewPlugin.fromClass(class {
    decorations: DecorationSet;

    constructor(view: EditorView) {
        this.decorations = markPlaceholders(view.state.doc.toString());
    }

    update(update: ViewUpdate) {
        if (update.docChanged) {
            this.decorations = markPlaceholders(update.state.doc.toString());
        }
    }
}, { decorations: (plugin) => plugin.decorations });

/**
 * Puts a picked suggestion in. Right after "{{" it is padded with spaces,
 * and the placeholder is closed if nothing on the line does. $cursorBack
 * leaves the cursor that many characters before the end of what went in.
 */
function applySuggestion(text: string, cursorBack = 0) {
    return (view: EditorView, completion: Completion, from: number, to: number) => {
        const line = view.state.doc.lineAt(to);
        const after = line.text.slice(to - line.from);
        const lead = view.state.sliceDoc(Math.max(0, from - 2), from) === '{{' ? ' ' : '';
        const trail = after.startsWith('}}') ? ' ' : (after.includes('}}') ? '' : ' }}');
        const end = from + lead.length + text.length;

        view.dispatch({
            changes: { from, to, insert: lead + text + trail },
            selection: { anchor: cursorBack > 0 ? end - cursorBack : end + (trail === ' }}' ? trail.length : 0) },
            annotations: pickedCompletion.of(completion),
            userEvent: 'input.complete',
        });
    };
}

/**
 * The inside of the placeholder the cursor is in, up to the cursor, or
 * null when it is not in one.
 */
function placeholderBefore(context: CompletionContext): string | null {
    const before = context.state.sliceDoc(0, context.pos);
    const open = before.lastIndexOf('{{');

    return open === -1 || before.indexOf('}}', open) !== -1 ? null : before.slice(open + 2);
}

function functionSuggestion(helper: HelperFunction, index: number): Completion {
    return {
        label: helper.name,
        detail: helper.signature,
        info: helper.description || undefined,
        boost: Math.max(-99, -1 - index),
        apply: applySuggestion(`${helper.name}()`, helper.takes_arguments ? 1 : 0),
    };
}

/**
 * Suggests data references, and the helper functions that are called on
 * their own, while the cursor is inside a placeholder. A function that
 * takes arguments leaves the cursor between its parentheses.
 */
function suggestions(read: () => Suggestions) {
    return (context: CompletionContext): CompletionResult | null => {
        const expression = placeholderBefore(context);

        if (expression === null) {
            return null;
        }

        const typed = /[A-Za-z_][\w.]*$/.exec(expression)?.[0] ?? '';

        if (typed === '' && ! context.explicit && ! /(^|[(,])\s*$/.test(expression)) {
            return null;
        }

        const offered = read();

        return {
            from: context.pos - typed.length,
            validFor: /^[\w.]*$/,
            options: [
                ...offered.references.map((reference, index) => ({
                    label: reference.path,
                    detail: reference.type,
                    info: reference.label || undefined,
                    boost: Math.max(1, 99 - index),
                    apply: applySuggestion(reference.path),
                })),
                ...offered.functions.filter((helper) => ! helper.on_value).map(functionSuggestion),
            ],
        };
    };
}

/**
 * Suggests the helper functions that are called on a value, once a dot
 * follows one inside a placeholder: after "trigger.values.name." or
 * "'a,b'.", say. They go below any data the same dot could lead to.
 */
function functionsOnAValue(read: () => Suggestions) {
    return (context: CompletionContext): CompletionResult | null => {
        const typed = /[\w)\]'"]\.([A-Za-z_]\w*)?$/.exec(placeholderBefore(context) ?? '');

        if (! typed) {
            return null;
        }

        return {
            from: context.pos - (typed[1] ?? '').length,
            validFor: /^\w*$/,
            options: read().functions.filter((helper) => helper.on_value).map(functionSuggestion),
        };
    };
}

/**
 * What changes with the language: JSON is coloured, folds, numbers its
 * lines and indents itself; text only closes the braces of a placeholder.
 */
function languageSupport(language: CodeLanguage | undefined, options: EditorOptions): Extension {
    if (language !== 'json') {
        return options.templated ? EditorState.languageData.of(() => [{ closeBrackets: { brackets: ['{'] } }]) : [];
    }

    return [
        jsonLanguage(options.templated ?? false),
        syntaxHighlighting(jsonClasses),
        indentUnit.of('  '),
        foldsBrackets,
        options.readOnly ? [] : [lineNumbers(), bracketMatching(), indentOnInput()],
        foldGutter(),
    ];
}

/**
 * Editors made in the same moment go into the page together. Each one put
 * in on its own makes the browser lay the whole page out again, which is
 * slow on a settings panel with a field per row; made off the page and
 * added in one go, thirty cost about what one did.
 */
const waiting: Array<[HTMLElement, EditorView, EditorHandle]> = [];

function attach(host: HTMLElement, view: EditorView, handle: EditorHandle): void {
    waiting.push([host, view, handle]);

    if (waiting.length > 1) {
        return;
    }

    setTimeout(() => {
        for (const [host, view, handle] of waiting.splice(0)) {
            if (! handle.destroyed && host.isConnected) {
                host.append(view.dom);
                host.dataset.ready = '';
            }
        }
    }, 0);
}

/**
 * An editor in $host, which is marked data-ready once the editor is in it.
 * Returns the handle the component works the editor through.
 */
export function create(host: HTMLElement, options: EditorOptions = {}): EditorHandle {
    const language = new Compartment();
    const single = options.single ?? false;
    const readOnly = options.readOnly ?? false;

    host.style.setProperty('--wag-code-rows', String(single ? 1 : (options.rows ?? 1)));
    host.style.setProperty('--wag-code-max', `${options.maxHeight ?? 480}px`);

    const view = new EditorView({
        state: EditorState.create({
            doc: options.value ?? '',
            extensions: [
                history(),
                keymap.of([
                    { key: 'Tab', run: acceptCompletion },
                    ...closeBracketsKeymap,
                    ...defaultKeymap,
                    ...historyKeymap,
                    ...(single ? [] : [...searchKeymap, ...foldKeymap]),
                ]),
                closeBrackets(),
                EditorState.tabSize.of(2),
                EditorView.contentAttributes.of({
                    'aria-label': options.label ?? '',
                    spellcheck: options.spellcheck ? 'true' : 'false',
                    // A viewer can't be typed in, but it still takes focus, so it can be searched and scrolled by keyboard.
                    ...(readOnly ? { tabindex: '0' } : {}),
                }),
                EditorView.updateListener.of((update) => {
                    if (update.docChanged) {
                        options.onChange?.();
                    }
                }),
                language.of(languageSupport(options.language, options)),
                options.placeholder ? placeholderText(options.placeholder) : [],
                readOnly ? [EditorState.readOnly.of(true), EditorView.editable.of(false)] : [],
                single
                    ? [
                        EditorState.transactionFilter.of((transaction) => (transaction.newDoc.lines > 1 ? [] : transaction)),
                        EditorView.clipboardInputFilter.of((text) => text.replace(/\s*[\r\n]+\s*/g, ' ')),
                    ]
                    : [EditorView.lineWrapping, search({ top: true })],
                options.templated ? placeholderMarks : [],
                options.suggest ? autocompletion({ override: [suggestions(options.suggest), functionsOnAValue(options.suggest)], icons: false }) : [],
            ],
        }),
    });

    const handle: EditorHandle = {
        destroyed: false,

        text: () => view.state.doc.toString(),

        focus: () => view.focus(),

        hasFocus: () => view.hasFocus,

        destroy() {
            handle.destroyed = true;
            view.destroy();
        },

        /**
         * Replaces the text, or the part between two offsets, as one step
         * undo can take back. The cursor lands after it.
         */
        replace(text, from = 0, to = view.state.doc.length) {
            view.dispatch({ changes: { from, to, insert: text }, selection: { anchor: from + text.length }, scrollIntoView: view.hasFocus });
        },

        selection() {
            const range = view.state.selection.main;

            return { start: range.from, end: range.to };
        },

        moveCursor(offset) {
            view.dispatch({ selection: { anchor: offset } });
        },

        /**
         * Underlines what is wrong with the text.
         */
        setProblems(problems) {
            const length = view.state.doc.length;

            view.dispatch(setDiagnostics(view.state, problems.filter((problem) => problem.from !== null && length > 0).map((problem) => {
                const from = Math.min(problem.from as number, length - 1);

                return { from, to: Math.min(Math.max(problem.to ?? from + 1, from + 1), length), severity: 'error' as const, message: problem.message };
            })));
        },

        /**
         * Switches between JSON and text.
         */
        setLanguage(name) {
            view.dispatch({ effects: language.reconfigure(languageSupport(name, options)) });
        },
    };

    attach(host, view, handle);

    return handle;
}
