import { Handle, Position, type Node, type NodeProps } from '@xyflow/react';
import { cn as cx } from '@/lib/utils';
import { useTrans } from '@/lib/i18n';

/** A node's data as CanvasMapper sends it, plus the reached flag the editor adds. */
export type WagNodeData = {
    name: string;
    type: string;
    typeLabel: string;
    iconHtml: string;
    isTrigger: boolean;
    unknown: boolean;
    ports: Array<{ id: string; label: string }>;
    hasErrorPort: boolean;
    noInput?: boolean;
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

    return (
        <div className={cx('wag-node', data.isTrigger && 'is-trigger', data.unknown && 'is-unknown', data.noInput && 'is-no-input')}>
            {!data.isTrigger && <Handle type="target" position={Position.Left} id="in" />}
            <div className="wag-node-header">
                <span className="wag-node-icon" dangerouslySetInnerHTML={{ __html: data.iconHtml }} />
                <div className="min-w-0">
                    <div className="truncate font-medium">{data.name}</div>
                    <div className="truncate text-xs text-zinc-500">{data.typeLabel} · {id}</div>
                </div>
                {data.noInput && (
                    <span className="wag-run-status ms-auto" title={__('workflows.editor.no_trigger_leads_to_this')}>{__('workflows.editor.no_input')}</span>
                )}
            </div>
            <div className="py-1">
                {data.ports.map((port) => (
                    <div key={port.id} className="wag-port">
                        <span>{port.label}</span>
                        <Handle type="source" position={Position.Right} id={port.id} />
                    </div>
                ))}
                {data.hasErrorPort && (
                    <div className="wag-port wag-port-error">
                        <span>{__('workflows.editor.on_error')}</span>
                        <Handle type="source" position={Position.Right} id="error" className="wag-handle-error" />
                    </div>
                )}
            </div>
        </div>
    );
}

/** A sticky note: markdown on the person's chosen colour, with no handles. */
export function NoteNode({ data }: NodeProps<Node<NoteNodeData>>) {
    const __ = useTrans();

    return (
        <div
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
 * trigger leads to. The same walk as window.wagReached in app.js.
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
