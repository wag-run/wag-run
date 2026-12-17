import type { Node } from '@xyflow/react';
import type { FormFieldDefinition } from '@/components/form-fields';
import type { HelperFunctionCategory, PickerGroup } from '@/components/code/types';

/** [value, label] pairs, in order. */
export type Options = Array<[string, string]>;

export type CanvasEdge = { id: string; source: string; sourceHandle: string; target: string; targetHandle: string; type: string; label?: string; class?: string };

export type PaletteFolder = {
    key: string;
    name: string;
    groups: Array<{ key: string; name: string; icon: string; count: number }>;
    items: Array<{ type: string; label: string; description: string; icon: string }>;
};

export type SubField = { name: string; type: string; label: string; description?: string | null; options: Options; addLabel?: string | null; fields: Array<{ name: string; type: string; label: string; options: Options }> };

/** A field of the selected node's settings, as InspectorProps describes it. */
export type InspectorField = {
    name: string;
    type: string;
    label: string;
    description: string | null;
    help: string | null;
    pickable: boolean;
    eachItem: boolean;
    json: boolean;
    options?: Options;
    account?: { state: 'not_set_up' | 'connect' | 'ask_admin' | 'add_first'; text: string } | null;
    cron?: { expression: string; valid: boolean; description: string | null; timezone: string; knownTimezone: boolean; nextRuns: string[] };
    timezones?: Array<{ label: string | null; zones: Options }>;
    foldRows?: boolean;
    addLabel?: string | null;
    fields?: SubField[];
    rows?: Array<{ index: number; title: string; summary: string; visible: string[] }>;
};

export type TriggerUrl =
    | { kind: 'mcp_off' }
    | { kind: 'pending' }
    | { kind: 'mcp'; url: string; serverName: string; command: string; config: string }
    | { kind: 'url'; url: string; label: string }
    | { kind: 'event'; error: boolean; text: string };

export type Masking = {
    ran: boolean;
    rows: Array<{ path: string; reason: string; can_unmask: boolean; never: boolean }>;
    count: number;
    always: string[];
    never: string[];
};

export type Panel = {
    node: string;
    nodeName: string;
    form: Record<string, unknown>;
    retry: { max_retries: number | string | null; backoff_seconds: number | string | null };
    retryEnabled: boolean;
    errorPath: boolean;
    waitForAll: boolean;
};

export type Inspector = Panel & (
    | { kind: 'unknown' }
    | { kind: 'note'; label: string; description: string; colors: Options; opacities: Options }
    | {
        kind: 'trigger' | 'action';
        label: string;
        heading: string;
        description: string;
        hasErrorPort: boolean;
        canWaitForAll: boolean;
        trigger: TriggerUrl | null;
        problems: string[];
        tabs: string[];
        fields: InspectorField[];
        canCheck: boolean;
        checkFillsTestSample: boolean;
        picker: PickerGroup[];
        itemPicker: PickerGroup[];
        outputs: Array<{ name: string; type: string; label: string }>;
        masking: Masking | null;
    }
);

export type NodeInspector = Extract<Inspector, { kind: 'trigger' | 'action' }>;

export type Variable = { name: string; type: string; typeLabel: string; value: string; short: string; title: string };

export type EditorProps = {
    workflow: { id: string; name: string; publishedVersion: number | null; hasUnpublishedChanges: boolean; revision: number; savedLabel: string; draftChangedLabel: string | null };
    workspaceName: string;
    pendingInstall: boolean;
    connectionResult: { variant: 'danger' | 'success'; text: string } | null;
    can: { edit: boolean; run: boolean; test: boolean; publish: boolean };
    history: { canUndo: boolean; canRedo: boolean; hasClipboard: boolean };
    canvas: { nodes: Node[]; edges: CanvasEdge[] };
    palette: PaletteFolder[];
    functions: HelperFunctionCategory[];
    selected: string | null;
    inspector: Inspector | null;
    settings: {
        values: { name: string; description: string; concurrency: string; enabled: boolean; customRetention: boolean; retentionDays: number | string; customRunLimit: boolean; maxRunsPerMinute: number | string };
        concurrencyOptions: Options;
    };
    variables: { list: Variable[]; problems: string[]; types: Options; picker: PickerGroup[] };
    run: { fields: FormFieldDefinition[]; testFields: FormFieldDefinition[]; testTriggerName: string | null; samplePayload: string };
    versions: Array<{ id: number | string; number: number; live: boolean; meta: string; rollbackUrl: string }>;
    urls: { self: string; back: string; runs: string; export: string; base: string };
};

/** What the server flashes back after a change. */
export type EditorFlash = {
    toast?: { text: string; variant?: string };
    draftChanged?: { title: string; message: string };
    settingsChanged?: boolean;
    publishErrors?: string[];
    testErrors?: string[];
    triggerCheck?: { node: string; result: TriggerCheck };
    mcpTools?: { node: string; tools: Record<string, McpTool> | null; error: string | null };
    aiModels?: { node: string; models: Record<string, string> | null; error: string | null };
    added?: { id: string; center: { x: number; y: number } | null };
    selectNodes?: string[];
    openRow?: string;
    removedRow?: { field: string; index: number };
    maskPathAdded?: string;
    variableSaved?: boolean;
    published?: boolean;
};

export type TriggerCheck = { error: string } | { total: number; warning: string | null; events: unknown[] };

export type McpTool = {
    title?: string | null;
    description?: string | null;
    parameters: Array<{ name: string; type: string; required: boolean; description?: string | null }>;
    example: string;
    [key: string]: unknown;
};
