import { useEffect, useId, useImperativeHandle, useMemo, useRef, useState, type FocusEvent, type KeyboardEvent, type ReactNode, type Ref } from 'react';
import { useTrans } from '@/lib/i18n';
import { cn } from '@/lib/utils';
import type { EditorHandle, Problem } from './codemirror';
import { DataPicker, PICKER_OWNER_ATTRIBUTE } from './data-picker';
import { ExpressionPreview } from './expression-preview';
import { FluxDescription, FluxError, FluxField, FluxLabel, fluxInputClasses, fluxTextareaClasses } from './flux-field';
import { insertFunction, insertReference, inputTarget, type InsertTarget } from './insert';
import { jsonErrorOffset, parseJson } from './json';
import { loadCodeEditor } from './load';
import { placeholderRanges } from './placeholders';
import type { CodeLanguage, HelperFunctionCategory, JsonState, PickerGroup, Preview, PreviewCallback } from './types';

/**
 * What a CodeEditor's ref gives: the editor as somewhere the data picker
 * can insert into, and a few things a page may want to do to it.
 */
export interface CodeEditorHandle extends InsertTarget {
    focus(): void;
    insertReference(path: string): void;
    insertFunction(name: string, onValue?: boolean, takesArguments?: boolean): void;
    /** Formats JSON text, as one step undo can take back. */
    format(): void;
}

/**
 * What a toolbar render function gets, to put controls beside the editor
 * (JsonEditor's Format button and status).
 */
export interface CodeEditorToolbar {
    editor: CodeEditorHandle;
    jsonState: JsonState;
    jsonError: string;
    /** The id a DataPicker in the toolbar takes as its owner. */
    pickerOwner: string;
}

export interface CodeEditorProps {
    value: string;
    /** Called with the new text as it changes, keystroke by keystroke: debounce on the page if the server needs fewer. */
    onChange: (value: string) => void;
    /** 'text' (default) or 'json'. Can change while the editor is open (as the Blade partials' jsonWhen did). */
    language?: CodeLanguage;
    /** Takes {{ }} placeholders: they are coloured, suggested and checked. */
    templated?: boolean;
    /** One line, as an input. */
    single?: boolean;
    /** The size of the input a one-line editor stands in for: Flux's default, or sm. */
    size?: 'sm' | null;
    /** The fewest lines shown, after which the editor grows with its text. Default 4. */
    rows?: number;
    /** Set in the smaller type, as JSON is. */
    small?: boolean;
    label?: string | null;
    description?: ReactNode;
    placeholder?: string | null;
    /** For screen readers; defaults to the label, then the placeholder. */
    ariaLabel?: string;
    /** A validation message, shown under the field, which also marks it red. */
    error?: string | null;
    /** Marks the field red without a message. */
    invalid?: boolean;
    disabled?: boolean;
    /** The data picker's groups, for suggestions inside placeholders, and for the Insert data menu under the field (unless a toolbar is given). Null for no picker. */
    picker?: PickerGroup[] | null;
    /** HelperFunctions::catalog(), for suggestions and the Insert data menu. */
    functions?: HelperFunctionCategory[];
    /** Works out what the text would become; with it, a preview shows under the field while it has focus. */
    onPreview?: PreviewCallback;
    /** Controls to show under the field in place of the Insert data menu. */
    toolbar?: (toolbar: CodeEditorToolbar) => ReactNode;
    /** Told whether JSON text parses, as it changes. */
    onJsonStateChange?: (state: JsonState, error: string) => void;
    ref?: Ref<CodeEditorHandle>;
    className?: string;
    'data-test'?: string;
}

/**
 * A field that is a code editor: JSON or text, over one line or several,
 * with {{ }} placeholders when it is templated. A plain input or textarea
 * holds the value until CodeMirror has loaded (or if it never does), then
 * the editor takes its place. The editor colours placeholders, suggests data
 * references and functions inside them, and underlines what is wrong: a
 * placeholder that never closes, or JSON that doesn't parse (a placeholder
 * counts as a value, so a templated body can still be checked).
 *
 * The Blade partials' wagCode (resources/js/app.js) and code-field, in one.
 */
export function CodeEditor({
    value,
    onChange,
    language = 'text',
    templated = false,
    single = false,
    size = null,
    rows = 4,
    small = false,
    label = null,
    description = null,
    placeholder = null,
    ariaLabel,
    error = null,
    invalid = false,
    disabled = false,
    picker = null,
    functions = [],
    onPreview,
    toolbar,
    onJsonStateChange,
    ref,
    className,
    'data-test': dataTest,
}: CodeEditorProps) {
    const __ = useTrans();
    const owner = useId();
    const rootRef = useRef<HTMLDivElement>(null);
    const hostRef = useRef<HTMLDivElement>(null);
    const fieldRef = useRef<HTMLInputElement & HTMLTextAreaElement>(null);
    const editorRef = useRef<EditorHandle | null>(null);
    const timers = useRef<{ check?: ReturnType<typeof setTimeout>; preview?: ReturnType<typeof setTimeout>; request: number; pulling: boolean }>({ request: 0, pulling: false });

    const [jsonState, setJsonState] = useState<JsonState>('empty');
    const [jsonError, setJsonError] = useState('');
    const [focused, setFocused] = useState(false);
    const [preview, setPreview] = useState<Preview | null>(null);
    const [previewLoading, setPreviewLoading] = useState(false);

    // The latest props, for the editor's callbacks, which are made once.
    const latest = useRef({ value, onChange, language, templated, picker, functions, onPreview, onJsonStateChange, __ });
    latest.current = { value: latest.current.value, onChange, language, templated, picker, functions, onPreview, onJsonStateChange, __ };

    const editor = useMemo<CodeEditorHandle & { check(): void; changed(): void; schedulePreview(): void }>(() => {
        const field = () => fieldRef.current;

        const handle = {
            text: () => editorRef.current?.text() ?? field()?.value ?? '',

            caret: () => {
                if (editorRef.current) {
                    return editorRef.current.selection();
                }

                const input = field();

                return input ? inputTarget(input).caret() : { start: 0, end: 0 };
            },

            moveCaret(offset: number) {
                const input = field();

                if (editorRef.current) {
                    editorRef.current.moveCursor(offset);
                } else if (input) {
                    inputTarget(input).moveCaret(offset);
                }
            },

            insert(text: string, start?: number, end?: number) {
                const current = editorRef.current;
                const input = field();

                if (! current) {
                    if (input) {
                        inputTarget(input).insert(text, start, end);
                    }

                    return;
                }

                const caret = current.selection();

                current.replace(text, start ?? caret.start, end ?? caret.end);
                current.focus();
            },

            focus: () => (editorRef.current ?? field())?.focus(),

            insertReference: (path: string) => insertReference(handle, path),

            insertFunction: (name: string, onValue = true, takesArguments = false) => insertFunction(handle, name, onValue, takesArguments),

            /**
             * Formatting goes in as if typed, so undo restores the text
             * from before.
             */
            format() {
                const text = handle.text();

                try {
                    const { value: parsed, restore } = parseJson(text, latest.current.templated);
                    const formatted = restore(JSON.stringify(parsed, null, 2));

                    if (formatted !== text) {
                        handle.insert(formatted, 0, text.length);
                    }
                } catch {
                    // check() says what is wrong.
                }

                handle.check();
            },

            /**
             * Works out what is wrong with the text, a placeholder that
             * never closes or JSON that doesn't parse, and has the editor
             * underline it.
             */
            check() {
                const text = handle.text();
                const { templated: isTemplated, language: currentLanguage, __: trans } = latest.current;
                const problems: Problem[] = [];
                let state: JsonState = 'empty';
                let message = '';

                if (isTemplated) {
                    const { unclosed } = placeholderRanges(text);

                    if (unclosed !== null) {
                        problems.push({ message: trans('workflows.editor.placeholder_never_closes'), from: unclosed, to: text.length });
                    }
                }

                if (currentLanguage === 'json' && text.trim() !== '') {
                    try {
                        parseJson(text, isTemplated, true);
                        state = 'valid';
                    } catch (exception) {
                        state = 'invalid';
                        message = exception instanceof Error ? exception.message : String(exception);
                        problems.push({ message, from: jsonErrorOffset(message, text) });
                    }
                }

                setJsonState(state);
                setJsonError(message);
                latest.current.onJsonStateChange?.(state, message);
                editorRef.current?.setProblems(problems);
            },

            changed() {
                clearTimeout(timers.current.check);
                timers.current.check = setTimeout(() => handle.check(), 200);
                handle.schedulePreview();
            },

            /**
             * What the text would become is worked out on the server as the
             * person types, a moment after they stop.
             */
            schedulePreview() {
                if (! latest.current.onPreview) {
                    return;
                }

                clearTimeout(timers.current.preview);

                if (! handle.text().includes('{{')) {
                    setPreview(null);
                    setPreviewLoading(false);

                    return;
                }

                setPreviewLoading(true);
                timers.current.preview = setTimeout(async () => {
                    const request = ++timers.current.request;
                    let result: Preview | null = null;

                    try {
                        result = (await latest.current.onPreview?.(handle.text())) ?? null;
                    } catch {
                        result = null;
                    }

                    if (request === timers.current.request) {
                        setPreview(result);
                        setPreviewLoading(false);
                    }
                }, 350);
            },
        };

        return handle;
    }, []);

    useImperativeHandle(ref, () => editor, [editor]);

    // The editor: made once CodeMirror has loaded, and again if an option it is made with changes.
    useEffect(() => {
        const host = hostRef.current;
        let made: EditorHandle | null = null;
        let cancelled = false;

        loadCodeEditor().then((code) => {
            if (cancelled || ! host?.isConnected) {
                return;
            }

            made = code.create(host, {
                value: latest.current.value,
                language: latest.current.language,
                templated,
                single,
                readOnly: disabled,
                rows,
                label: ariaLabel ?? label ?? placeholder ?? '',
                placeholder: placeholder ?? '',
                // Prose keeps the browser's spelling check; JSON and one-line values, such as URLs, don't want it.
                spellcheck: ! single && latest.current.language !== 'json',
                suggest: templated
                    ? () => ({
                        references: (latest.current.picker ?? []).flatMap((group) => group.items),
                        functions: latest.current.functions.flatMap((category) => category.items),
                    })
                    : null,
                onChange: () => {
                    if (timers.current.pulling || ! made) {
                        return;
                    }

                    const text = made.text();

                    if (text !== latest.current.value) {
                        latest.current.value = text;
                        latest.current.onChange(text);
                    }

                    editor.changed();
                },
            });
            editorRef.current = made;
            editor.check();
        }).catch(() => {
            // The input or textarea stays the field.
        });

        return () => {
            cancelled = true;
            made?.destroy();

            if (editorRef.current === made) {
                editorRef.current = null;
            }

            delete host?.dataset.ready;
        };
    }, [editor, templated, single, disabled, rows, label, ariaLabel, placeholder]);

    // The page changed the value: the editor takes it.
    const firstValue = useRef(true);

    useEffect(() => {
        latest.current.value = value;
        const current = editorRef.current;

        if (firstValue.current) {
            firstValue.current = false;
            editor.check();

            return;
        }

        if (current && current.text() !== value) {
            timers.current.pulling = true;
            current.replace(value);
            timers.current.pulling = false;
        }

        editor.changed();
    }, [editor, value]);

    // Switching between JSON and text.
    const firstLanguage = useRef(true);

    useEffect(() => {
        if (firstLanguage.current) {
            firstLanguage.current = false;

            return;
        }

        editorRef.current?.setLanguage(language);
        editor.check();
    }, [editor, language]);

    useEffect(() => () => {
        clearTimeout(timers.current.check);
        clearTimeout(timers.current.preview);
        timers.current.request++;
    }, []);

    /*
     * The preview shows only while the field, or anything beside it (the
     * Insert data menu, in its portal, included), has focus.
     */
    const focusIn = () => {
        setFocused(true);
        editor.schedulePreview();
    };

    const focusOut = (event: FocusEvent) => {
        const next = event.relatedTarget as HTMLElement | null;

        setFocused(!! next && (!! rootRef.current?.contains(next) || !! next.closest(`[${PICKER_OWNER_ATTRIBUTE}="${owner}"]`)));
    };

    /**
     * Until the editor has loaded, Enter in the JSON textarea keeps the
     * line's indentation, one level more after an opening bracket.
     */
    const newLine = (event: KeyboardEvent<HTMLTextAreaElement>) => {
        const field = event.currentTarget;

        if (event.key !== 'Enter' || editorRef.current || language !== 'json' || event.shiftKey || event.nativeEvent.isComposing) {
            return;
        }

        const before = field.value.slice(0, field.selectionStart);
        const indent = before.slice(before.lastIndexOf('\n') + 1).match(/^\s*/)?.[0] ?? '';
        const opens = /[[{]\s*$/.test(before);

        event.preventDefault();
        editor.insert('\n' + indent + (opens ? '  ' : ''));
    };

    const isInvalid = invalid || !! error;
    const hostClasses = cn('wag-code-host wag-code-edit', single && 'wag-code-single', size === 'sm' && 'wag-code-sm', small && 'wag-code-small');
    const fieldClasses = cn('font-mono', small && 'text-xs');

    return (
        <div ref={rootRef} className={className} data-test={dataTest} onFocus={focusIn} onBlur={focusOut}>
            <FluxField>
                {label ? <FluxLabel onClick={() => editor.focus()}>{label}</FluxLabel> : null}
                {description ? <FluxDescription>{description}</FluxDescription> : null}
                <div className="wag-code" data-invalid={isInvalid ? '' : undefined}>
                    {single ? (
                        <div data-flux-input className="group/input relative block w-full">
                            <input
                                ref={fieldRef}
                                type="text"
                                className={cn(fluxInputClasses(size), fieldClasses)}
                                autoComplete="off"
                                placeholder={placeholder ?? undefined}
                                disabled={disabled}
                                value={value}
                                onChange={(event) => onChange(event.target.value)}
                                aria-invalid={isInvalid || undefined}
                                data-invalid={isInvalid ? '' : undefined}
                                data-flux-control=""
                            />
                        </div>
                    ) : (
                        <textarea
                            ref={fieldRef}
                            rows={rows}
                            className={cn(fluxTextareaClasses, fieldClasses)}
                            spellCheck={false}
                            autoComplete="off"
                            placeholder={placeholder ?? undefined}
                            disabled={disabled}
                            value={value}
                            onChange={(event) => onChange(event.target.value)}
                            onKeyDown={newLine}
                            aria-invalid={isInvalid || undefined}
                            data-invalid={isInvalid ? '' : undefined}
                            data-flux-control=""
                        />
                    )}
                    <div ref={hostRef} className={hostClasses} />
                </div>
                <FluxError message={error} />
            </FluxField>
            {toolbar
                ? toolbar({ editor, jsonState, jsonError, pickerOwner: owner })
                : picker
                    ? <DataPicker groups={picker} functions={functions} target={() => editor} owner={owner} />
                    : null}
            {onPreview ? <ExpressionPreview preview={preview} loading={previewLoading} visible={focused} /> : null}
        </div>
    );
}
