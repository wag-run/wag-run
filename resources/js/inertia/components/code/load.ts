/**
 * The editor's chunk (codemirror.ts), fetched the first time an editor or
 * viewer needs it, so pages without one never pay for CodeMirror. A failed
 * fetch is tried again by the next one.
 */
let chunk: Promise<typeof import('./codemirror')> | null = null;

export function loadCodeEditor(): Promise<typeof import('./codemirror')> {
    chunk ??= import('./codemirror').catch((error: unknown) => {
        chunk = null;

        throw error;
    });

    return chunk;
}
