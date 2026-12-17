import { useTrans } from '@/lib/i18n';
import type { Preview } from './types';

export interface ExpressionPreviewProps {
    /** What the field would become, or null before the first answer. */
    preview: Preview | null;
    /** A preview is being worked out. */
    loading?: boolean;
    /** Shown only while the field (or anything beside it) has focus. */
    visible?: boolean;
}

/**
 * What a field with placeholders would become, shown under it while it has
 * focus. TemplateEditor and JsonEditor show it themselves; use it directly
 * only for a field of your own.
 */
export function ExpressionPreview({ preview, loading = false, visible = true }: ExpressionPreviewProps) {
    const __ = useTrans();
    const shown = visible && (preview !== null || loading);

    return (
        <div
            style={shown ? undefined : { display: 'none' }}
            className="mt-1 rounded-md border border-zinc-200 bg-zinc-50 px-2 py-1.5 text-xs dark:border-zinc-700 dark:bg-zinc-800/50"
            data-test="expression-preview"
        >
            <div className="flex items-center gap-2 text-zinc-500 dark:text-zinc-400">
                <span className="font-medium">{__('workflows.editor.preview')}</span>
                {preview?.type ? <span className="font-mono text-[10px] text-zinc-400">{preview.type}</span> : null}
                {loading ? <Spinner className="ms-auto size-3" /> : null}
            </div>
            {preview ? (
                <div>
                    {preview.status === 'value' ? (
                        <pre className="mt-1 max-h-40 overflow-auto whitespace-pre-wrap wrap-anywhere font-mono text-zinc-800 dark:text-zinc-100">{preview.value}</pre>
                    ) : null}
                    {preview.status === 'empty' ? <p className="mt-1 italic text-zinc-400">{__('workflows.editor.preview_empty')}</p> : null}
                    {preview.status === 'error' ? <p className="mt-1 wrap-anywhere text-red-600 dark:text-red-400">{preview.value}</p> : null}
                    <p className="mt-1 wrap-anywhere text-[10px] text-zinc-400">{preview.source}</p>
                </div>
            ) : null}
        </div>
    );
}

/**
 * flux:icon.loading.
 */
function Spinner({ className }: { className?: string }) {
    return (
        <svg className={`${className ?? ''} animate-spin`} xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" aria-hidden="true">
            <circle className="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" strokeWidth="4" />
            <path className="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z" />
        </svg>
    );
}
