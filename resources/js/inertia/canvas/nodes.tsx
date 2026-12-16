import { Handle, Position, type Node, type NodeProps } from '@xyflow/react';
import { createContext, useContext } from 'react';
import { Icon } from '@/components/icon';
import { cn as cx } from '@/lib/utils';
import { useTrans } from '@/lib/i18n';

/**
 * What the page around the canvas tells its nodes, so the editor and the run
 * view can share them: who else is editing which node (the editor's presence),
 * and what a double-click on a node does (the editor opens its settings).
 */
export type CanvasNodeContext = {
    editorsOn?: (nodeId: string) => Array<{ id: string | number; name: string; initials: string }>;
    onOpen?: (nodeId: string) => void;
};

/** A handle as WireFlow drew it: a small round dot (React Flow's base styles leave it square). */
const HANDLE = 'size-2! rounded-full';

export const CanvasNodes = createContext<CanvasNodeContext>({});

/** A node's data as CanvasMapper sends it, plus the reached flag the editor adds. */
export type WagNodeData = {
    name: string;
    type: string;
    typeLabel: string;
    icon: string;
    isTrigger: boolean;
    unknown: boolean;
    ports: Array<{ id: string; label: string }>;
    hasErrorPort: boolean;
    /** Set by the editor on a node no trigger leads to. */
    noInput?: boolean;
    /** Set by the run view: how the step went (the run-* classes colour it), and its label. */
    status?: string | null;
    statusLabel?: string | null;
};

export type NoteNodeData = {
    isNote: true;
    html: string;
    color: string;
    custom: { fill: string; ink: string; line: string } | null;
    opacity: number;
};

/**
 * A step on the canvas, as partials/workflow-canvas-node draws it for
 * WireFlow: an icon tile, the name, its type and ID, an input on the left
 * (not on triggers) and one output per port on the right.
 */
export function WagNode({ id, data }: NodeProps<Node<WagNodeData>>) {
    const __ = useTrans();
    const { editorsOn, onOpen } = useContext(CanvasNodes);
    const noInput = !data.status && data.noInput;

    return (
        <div
            className={cx('wag-node', data.isTrigger && 'is-trigger', data.unknown && 'is-unknown', noInput && 'is-no-input', data.status && `run-${data.status}`)}
            onDoubleClick={(event) => {
                event.stopPropagation();
                onOpen?.(id);
            }}
        >
            {!data.isTrigger && <Handle type="target" position={Position.Left} id="in" className={HANDLE} />}
            <div className="absolute -end-2 -top-2.5 flex -space-x-1.5" data-test="node-editors">
                {editorsOn?.(id).map((person) => (
                    <span
                        key={person.id}
                        title={__('workflows.edit.name_is_editing', { name: person.name })}
                        className="relative flex size-6 items-center justify-center rounded-full bg-zinc-200 text-xs font-medium text-zinc-800 ring-2 ring-white dark:bg-zinc-600 dark:text-white dark:ring-zinc-900"
                        data-flux-avatar=""
                    >
                        {person.initials}
                    </span>
                ))}
            </div>
            <div className="wag-node-header">
                <span className="wag-node-icon">
                    <Icon name={data.icon} variant="mini" className="size-4" />
                </span>
                <div className="min-w-0">
                    <div className="truncate font-medium">{data.name}</div>
                    <div className="truncate text-xs text-zinc-500">{data.typeLabel} · {id}</div>
                </div>
                {data.status && <span className="wag-run-status ms-auto">{data.statusLabel}</span>}
                {noInput && (
                    <span className="wag-run-status ms-auto" data-test="no-input" title={__('workflows.editor.no_trigger_leads_to_this')}>
                        {__('workflows.editor.no_input')}
                    </span>
                )}
            </div>
            <div className="py-1">
                {data.ports.map((port) => (
                    <div key={port.id} className="wag-port">
                        <span>{port.label}</span>
                        <Handle type="source" position={Position.Right} id={port.id} className={HANDLE} />
                    </div>
                ))}
                {data.hasErrorPort && (
                    <div className="wag-port wag-port-error">
                        <span>{__('workflows.editor.on_error')}</span>
                        <Handle type="source" position={Position.Right} id="error" className={cx(HANDLE, 'wag-handle-error')} />
                    </div>
                )}
            </div>
        </div>
    );
}

/** A sticky note: markdown on the person's chosen colour, with no handles. */
export function NoteNode({ id, data }: NodeProps<Node<NoteNodeData>>) {
    const __ = useTrans();
    const { onOpen } = useContext(CanvasNodes);

    return (
        <div
            data-test="sticky-note"
            onDoubleClick={(event) => {
                event.stopPropagation();
                onOpen?.(id);
            }}
            className={cx('wag-note', data.custom ? 'wag-note-custom' : `wag-note-${data.color}`)}
            style={{ opacity: (data.opacity ?? 50) / 100, ...(data.custom ? { backgroundColor: data.custom.fill, color: data.custom.ink, ['--tw-ring-color' as string]: data.custom.line } : {}) }}
        >
            {data.html
                ? <div className="wag-note-text" dangerouslySetInnerHTML={{ __html: data.html }} />
                : <div className="wag-note-text is-empty">{__('workflows.edit.empty_note')}</div>}
        </div>
    );
}

/**
 * The ids of the nodes a run can get to: the triggers, and every node some
 * trigger leads to.
 */
export function reachedFrom(nodes: Node[], edges: Array<{ source: string; target: string }>): Set<string> {
    const reached = new Set(nodes.filter((node) => (node.data as Partial<WagNodeData>).isTrigger).map((node) => node.id));
    const queue = [...reached];

    while (queue.length) {
        const current = queue.pop();

        for (const edge of edges) {
            if (edge.source === current && !reached.has(edge.target)) {
                reached.add(edge.target);
                queue.push(edge.target);
            }
        }
    }

    return reached;
}
