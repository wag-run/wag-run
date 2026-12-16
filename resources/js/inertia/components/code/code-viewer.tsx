import { useEffect, useRef } from 'react';
import type { EditorHandle } from './codemirror';
import { loadCodeEditor } from './load';
import type { CodeLanguage } from './types';

export interface CodeViewerProps {
    /** The text to show. The viewer follows it as it changes. */
    value: string;
    /** 'json' (default) folds and is coloured; 'text' is shown as it is. */
    language?: CodeLanguage;
    /** What it is, for screen readers. */
    label?: string;
    /** How tall it gets, in pixels, before it scrolls. Default 320. */
    maxHeight?: number;
    /** The pre's data-test name. */
    'data-test'?: string;
}

/**
 * Code to read, such as a step's output: a pre that becomes a read-only
 * editor the first time it scrolls into view, so long data folds and can be
 * searched (Cmd/Ctrl+F). It stays a pre if the editor never loads. The
 * Blade partials' wagCodeViewer.
 */
export function CodeViewer({ value, language = 'json', label = '', maxHeight = 320, 'data-test': dataTest }: CodeViewerProps) {
    const rootRef = useRef<HTMLDivElement>(null);
    const hostRef = useRef<HTMLDivElement>(null);
    const editorRef = useRef<EditorHandle | null>(null);
    const valueRef = useRef(value);

    valueRef.current = value;

    useEffect(() => {
        const root = rootRef.current;
        const host = hostRef.current;
        let made: EditorHandle | null = null;
        let cancelled = false;

        if (! root || ! host) {
            return;
        }

        const seen = new IntersectionObserver((entries) => {
            if (! entries.some((entry) => entry.isIntersecting)) {
                return;
            }

            seen.disconnect();
            loadCodeEditor().then((code) => {
                if (cancelled || ! host.isConnected) {
                    return;
                }

                made = code.create(host, { value: valueRef.current, language, readOnly: true, maxHeight, label });
                editorRef.current = made;
            }).catch(() => {
                // The pre stays.
            });
        });

        seen.observe(root);

        return () => {
            cancelled = true;
            seen.disconnect();
            made?.destroy();
            editorRef.current = null;
            delete host.dataset.ready;
        };
    }, [language, maxHeight, label]);

    useEffect(() => {
        const editor = editorRef.current;

        if (editor && editor.text() !== value) {
            editor.replace(value);
        }
    }, [value]);

    return (
        <div ref={rootRef} className="wag-code">
            <pre className="overflow-auto rounded-lg whitespace-pre-wrap break-words bg-zinc-50 p-3 font-mono text-xs dark:bg-zinc-800" style={{ maxHeight: `${maxHeight}px` }} data-test={dataTest}>
                {value}
            </pre>
            <div ref={hostRef} className="wag-code-host wag-code-view" />
        </div>
    );
}
