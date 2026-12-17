import { createContext, useContext } from 'react';
import type { Preview } from '@/components/code/types';
import type { EditorProps, McpTool, TriggerCheck } from './types';

export type SendMethod = 'post' | 'put' | 'patch' | 'delete';

export type SendOptions = {
    /** Called with the validation errors when the change is refused. */
    onError?: (errors: Record<string, string>) => void;
    onSuccess?: () => void;
    onFinish?: () => void;
    /** Send as multipart, for a chosen file. */
    forceFormData?: boolean;
};

/**
 * What the editor's parts share: its props, and the one way they change
 * the draft. Every change is a request that saves it and comes back to the
 * editor, queued so each one goes after the last.
 */
export type EditorContextValue = EditorProps & {
    send: (method: SendMethod, path: string, data?: Record<string, unknown>, options?: SendOptions) => void;
    /** Open a node's settings, or the workflow's (null). */
    select: (nodeId: string | null) => void;
    /** Show the settings panel for a node, or for the workflow, until the next click on the canvas. */
    showSettingsForNode: () => void;
    /** Ask before deleting nodes, however the deletion started. */
    confirmNodeDelete: (count: number) => Promise<boolean>;
    /** Remove nodes and connections from the canvas, as the Delete key does. */
    removeNodes: (ids: string[]) => void;
    /** What a check of the selected trigger found, Load tools and Load models' results, for the node they were for. */
    triggerCheck: { node: string; result: TriggerCheck } | null;
    checking: boolean;
    setChecking: (checking: boolean) => void;
    mcpTools: { node: string; tools: Record<string, McpTool> | null; error: string | null } | null;
    aiModels: { node: string; models: Record<string, string> | null; error: string | null } | null;
    /** The rows of folding lists that are open, as "field.index". */
    openRows: string[];
    toggleRow: (key: string) => void;
    /** Fill the test run's sample data. */
    setTestPayload: (payload: string) => void;
    /** Clear the typed masking path after it was added. */
    maskPathAdded: string | null;
    errors: Record<string, string>;
    /** Works out what a node's templated field would become. */
    previewField: (node: string, each: boolean) => (text: string) => Promise<Preview | null>;
    previewStartingValue: (name: string, type: string) => (text: string) => Promise<Preview | null>;
    selection: string[];
    arrange: (how: string) => void;
};

export const EditorContext = createContext<EditorContextValue | null>(null);

export function useEditor(): EditorContextValue {
    const editor = useContext(EditorContext);

    if (!editor) {
        throw new Error('useEditor() is only for the workflow editor.');
    }

    return editor;
}

/**
 * POST JSON to the app and read JSON back, for the requests that answer
 * with data rather than a page: previews and focus.
 */
export async function postJson<T>(url: string, data: Record<string, unknown>): Promise<T | null> {
    const token = decodeURIComponent(document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]*)/)?.[1] ?? '');
    const response = await fetch(url, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-XSRF-TOKEN': token, 'X-Requested-With': 'XMLHttpRequest' },
        body: JSON.stringify(data),
    });

    if (!response.ok || response.status === 204) {
        return null;
    }

    return (await response.json()) as T | null;
}

/** A node's path under the editor's URL. */
export function nodePath(nodeId: string, rest = ''): string {
    return `nodes/${encodeURIComponent(nodeId)}${rest ? `/${rest}` : ''}`;
}
