import { ArrowDownTrayIcon, ArrowLeftIcon, ArrowTopRightOnSquareIcon, ArrowUturnLeftIcon, ArrowUturnRightIcon, MagnifyingGlassIcon, PlayCircleIcon, TrashIcon } from '@heroicons/react/20/solid';
import { Link, router, usePage } from '@inertiajs/react';
import {
    Background,
    BackgroundVariant,
    Controls,
    MiniMap,
    ReactFlow,
    ReactFlowProvider,
    useEdgesState,
    useNodesState,
    useReactFlow,
    type Connection,
    type Edge,
    type Node,
} from '@xyflow/react';
import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { NoteNode, reachedFrom, WagNode, type WagNodeData } from '@/canvas/nodes';
import { useConfirm } from '@/components/confirm';
import { Heading, Text } from '@/components/page-heading';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { ButtonGroup } from '@/components/ui/button-group';
import { Field, FieldLabel } from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { InputGroup, InputGroupAddon, InputGroupInput } from '@/components/ui/input-group';
import { Tooltip, TooltipContent, TooltipTrigger } from '@/components/ui/tooltip';
import { useTrans } from '@/lib/i18n';

type CanvasEdge = { id: string; source: string; sourceHandle: string; target: string; targetHandle: string; type: string; label?: string; class?: string };

type PaletteItem = { type: string; label: string; description: string; iconHtml: string; group: string; isTrigger: boolean };

type Props = {
    workflow: { id: string; name: string; publishedVersion: number | null; hasUnpublishedChanges: boolean; revision: number; savedAt: string | null };
    canvas: { nodes: Node[]; edges: CanvasEdge[] };
    palette: PaletteItem[];
    canEdit: boolean;
    canPublish: boolean;
    canUndo: boolean;
    canRedo: boolean;
    urls: { back: string; livewire: string; runs: string; export: string; base: string };
};

const nodeTypes = { wag: WagNode, note: NoteNode };

/** The props every change sends back: the canvas and what depends on it. */
const RELOAD = ['workflow', 'canvas', 'canUndo', 'canRedo', 'flash', 'errors'];

/**
 * Prototype of pages::workflows.edit on React Flow: the palette, the canvas
 * and a small inspector. Each change is one request that saves the draft
 * and returns the canvas, queued so each one sends the revision the last
 * one left, as the Livewire editor's round trips do.
 */
export default function WorkflowEditor(props: Props) {
    return (
        <ReactFlowProvider>
            <Editor {...props} />
        </ReactFlowProvider>
    );
}

function Editor({ workflow, canvas, palette, canEdit, canPublish, canUndo, canRedo, urls }: Props) {
    const __ = useTrans();
    const confirm = useConfirm();
    const flow = useReactFlow();
    const page = usePage<{ flash: { added?: string }; errors: { publish?: string | string[] } }>();
    const [nodes, setNodes, onNodesChange] = useNodesState<Node>([]);
    const [edges, setEdges, onEdgesChange] = useEdgesState<Edge>([]);
    const [selectedId, setSelectedId] = useState<string | null>(null);
    const [saving, setSaving] = useState(0);
    const revision = useRef(workflow.revision);
    const queue = useRef<Promise<void>>(Promise.resolve());
    const centerOnAdd = useRef(false);

    revision.current = workflow.revision;

    /*
     * Send one change. Changes go one after another, each with the draft
     * revision the previous one left, so quick drags don't trip over each
     * other or get cancelled.
     */
    const send = useCallback((method: 'post' | 'patch', path: string, data: Record<string, unknown> = {}) => {
        if (!canEdit) {
            return;
        }

        setSaving((count) => count + 1);
        queue.current = queue.current.then(() => new Promise<void>((resolve) => {
            router[method](`${urls.base}/${path}`, { ...data, revision: revision.current } as never, {
                only: RELOAD,
                preserveState: true,
                preserveScroll: true,
                async: true,
                onSuccess: (next) => {
                    revision.current = (next.props.workflow as Props['workflow']).revision;
                },
                onFinish: () => {
                    setSaving((count) => count - 1);
                    resolve();
                },
            });
        }));
    }, [canEdit, urls.base]);

    // Draw what the server sent, keeping the selection.
    useEffect(() => {
        const reached = reachedFrom(canvas.nodes, canvas.edges);

        setNodes((current) => {
            const selected = new Set(current.filter((node) => node.selected).map((node) => node.id));

            return canvas.nodes.map((node) => ({
                ...node,
                selected: selected.has(node.id),
                connectable: canEdit && node.connectable !== false,
                data: { ...node.data, noInput: node.type === 'wag' && !reached.has(node.id) },
            }));
        });
        setEdges(canvas.edges.map((edge) => ({
            ...edge,
            type: 'default',
            className: [edge.class, !reached.has(edge.source) && 'wag-edge-no-input'].filter(Boolean).join(' '),
            labelBgPadding: [6, 3] as [number, number],
            labelBgBorderRadius: 4,
        })));
    }, [canvas, canEdit, setNodes, setEdges]);

    // Select a node just added from the palette, and bring one added by a click into view.
    useEffect(() => {
        const added = page.props.flash?.added;

        if (added) {
            setSelectedId(added);
            setNodes((current) => current.map((node) => ({ ...node, selected: node.id === added })));

            const node = canvas.nodes.find((candidate) => candidate.id === added);

            if (node && centerOnAdd.current) {
                flow.setCenter(node.position.x + 110, node.position.y + 40, { zoom: flow.getZoom(), duration: 300 });
            }
        }
    }, [page.props.flash?.added, setNodes]);

    // Undo and redo from the keyboard, outside text fields.
    useEffect(() => {
        const onKeydown = (event: KeyboardEvent) => {
            if (!(event.metaKey || event.ctrlKey) || (event.target as HTMLElement).closest('input, textarea, [contenteditable]')) {
                return;
            }

            const key = event.key.toLowerCase();

            if (key === 'z' || key === 'y') {
                event.preventDefault();
                send('post', key === 'y' || event.shiftKey ? 'redo' : 'undo');
            }
        };

        window.addEventListener('keydown', onKeydown);

        return () => window.removeEventListener('keydown', onKeydown);
    }, [send]);

    const selected = useMemo(() => nodes.find((node) => node.id === selectedId && node.type === 'wag') as Node<WagNodeData> | undefined, [nodes, selectedId]);

    const onConnect = (connection: Connection) => send('post', 'connect', { source: connection.source, sourceHandle: connection.sourceHandle, target: connection.target });

    // The quick checks the browser can make while dragging; the server checks the rest.
    const isValidConnection = (connection: Connection | Edge) => {
        const target = nodes.find((node) => node.id === connection.target);

        return connection.source !== connection.target && target?.type === 'wag' && !(target.data as WagNodeData).isTrigger;
    };

    const onBeforeDelete = async ({ nodes: removing }: { nodes: Node[]; edges: Edge[] }) => {
        if (removing.length === 0) {
            return true;
        }

        return confirm({
            title: removing.length === 1 ? __('workflows.edit.delete_node_question') : __('workflows.edit.delete_count_nodes_question', { count: removing.length }),
            message: __('workflows.edit.delete_nodes_message'),
            confirm: __('common.delete'),
        });
    };

    const onDelete = ({ nodes: removed, edges: removedEdges }: { nodes: Node[]; edges: Edge[] }) => {
        if (removed.some((node) => node.id === selectedId)) {
            setSelectedId(null);
        }

        send('post', 'remove', {
            nodes: removed.map((node) => node.id),
            edges: removedEdges.map((edge) => ({ source: edge.source, sourceHandle: edge.sourceHandle, target: edge.target })),
        });
    };

    const onNodeDragStop = (_event: unknown, _node: Node, dragged: Node[]) => send('patch', 'positions', {
        positions: dragged.map((node) => ({ id: node.id, x: node.position.x, y: node.position.y })),
    });

    const onDrop = (event: React.DragEvent) => {
        event.preventDefault();
        const type = event.dataTransfer.getData('application/wag-node');

        if (type) {
            centerOnAdd.current = false;
            send('post', 'nodes', { type, position: flow.screenToFlowPosition({ x: event.clientX, y: event.clientY }) });
        }
    };

    const deleteSelected = async () => {
        if (selected && await onBeforeDelete({ nodes: [selected], edges: [] })) {
            onDelete({ nodes: [selected], edges: [] });
        }
    };

    const publishErrors = ([] as string[]).concat(page.props.errors?.publish ?? []);

    return (
        <div className="-m-6 flex h-screen flex-col lg:-m-8">
            {/* Top bar */}
            <div className="flex flex-wrap items-center gap-3 border-b border-zinc-200 bg-white px-4 py-2 dark:border-zinc-700 dark:bg-zinc-900">
                <Button size="icon-sm" variant="ghost" nativeButton={false} render={<Link href={urls.back} />} aria-label={__('workflows.edit.back_to_workflows')}>
                    <ArrowLeftIcon />
                </Button>
                <Heading className="min-w-0 truncate">{workflow.name}</Heading>
                {workflow.publishedVersion !== null && <Badge size="sm" variant="green">{__('common.published_vn', { n: workflow.publishedVersion })}</Badge>}
                {workflow.hasUnpublishedChanges && <Badge size="sm" variant="amber">{__('workflows.edit.unpublished_draft')}</Badge>}
                <span className="text-xs text-zinc-500 dark:text-zinc-400">
                    {saving > 0 ? __('workflows.edit.saving') : workflow.savedAt && __('workflows.edit.draft_saved_time', { time: workflow.savedAt })}
                </span>

                <div className="flex-1" />

                {canEdit && (
                    <ButtonGroup>
                        <Tooltip>
                            <TooltipTrigger render={<Button variant="outline" size="icon-sm" disabled={!canUndo} onClick={() => send('post', 'undo')} aria-label={__('workflows.edit.undo')} />}>
                                <ArrowUturnLeftIcon />
                            </TooltipTrigger>
                            <TooltipContent>{__('workflows.edit.undo_shortcut')}</TooltipContent>
                        </Tooltip>
                        <Tooltip>
                            <TooltipTrigger render={<Button variant="outline" size="icon-sm" disabled={!canRedo} onClick={() => send('post', 'redo')} aria-label={__('workflows.edit.redo')} />}>
                                <ArrowUturnRightIcon />
                            </TooltipTrigger>
                            <TooltipContent>{__('workflows.edit.redo_shortcut')}</TooltipContent>
                        </Tooltip>
                    </ButtonGroup>
                )}
                <Button size="sm" variant="outline" nativeButton={false} render={<a href={urls.runs} />}>
                    <PlayCircleIcon data-icon="inline-start" />{__('common.runs')}
                </Button>
                <Button size="sm" variant="outline" nativeButton={false} render={<a href={urls.export} />}>
                    <ArrowDownTrayIcon data-icon="inline-start" />{__('workflows.edit.export')}
                </Button>
                <Button size="sm" variant="outline" nativeButton={false} render={<a href={urls.livewire} />}>
                    <ArrowTopRightOnSquareIcon data-icon="inline-start" />{__('prototype.open_in_current_editor')}
                </Button>
                {canPublish && (
                    <Button size="sm" disabled={!workflow.hasUnpublishedChanges} onClick={() => router.post(`${urls.base}/publish`, {}, { only: RELOAD, preserveState: true })}>
                        {__('workflows.edit.publish')}
                    </Button>
                )}
            </div>

            {publishErrors.length > 0 && (
                <div className="border-b border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700 dark:border-red-500/30 dark:bg-red-500/10 dark:text-red-300" role="alert">
                    <div className="font-medium">{__('workflows.edit.fix_these_before_publishing')}</div>
                    <ul className="mt-1 list-disc ps-5">
                        {publishErrors.map((error) => <li key={error}>{error}</li>)}
                    </ul>
                </div>
            )}

            <div className="flex min-h-0 flex-1">
                {canEdit && <Palette items={palette} onAdd={(type) => { centerOnAdd.current = true; send('post', 'nodes', { type, after: selected?.id }); }} />}

                {/* Canvas */}
                <div className="relative min-w-0 flex-1" onDragOver={(event) => event.preventDefault()} onDrop={onDrop}>
                    <ReactFlow
                        nodes={nodes}
                        edges={edges}
                        nodeTypes={nodeTypes}
                        onNodesChange={onNodesChange}
                        onEdgesChange={onEdgesChange}
                        onConnect={onConnect}
                        isValidConnection={isValidConnection}
                        onBeforeDelete={onBeforeDelete}
                        onDelete={onDelete}
                        onNodeDragStop={onNodeDragStop}
                        onNodeClick={(_event, node) => setSelectedId(node.id)}
                        onPaneClick={() => setSelectedId(null)}
                        nodesDraggable={canEdit}
                        nodesConnectable={canEdit}
                        edgesReconnectable={false}
                        deleteKeyCode={canEdit ? ['Backspace', 'Delete'] : null}
                        fitView
                        fitViewOptions={{ maxZoom: 1 }}
                        proOptions={{ hideAttribution: true }}
                    >
                        <Background variant={BackgroundVariant.Dots} gap={20} size={1.5} />
                        <Controls showInteractive={false} />
                        <MiniMap pannable zoomable />
                    </ReactFlow>
                </div>

                {selected && <Inspector node={selected} canEdit={canEdit} livewireUrl={urls.livewire} onRename={(name) => send('patch', 'rename', { node: selected.id, name })} onDelete={deleteSelected} />}
            </div>
        </div>
    );
}

/**
 * The palette: every node a person can add, grouped by folder and
 * searchable. Click to add after the selected node, or drag onto the canvas.
 */
function Palette({ items, onAdd }: { items: PaletteItem[]; onAdd: (type: string) => void }) {
    const __ = useTrans();
    const [query, setQuery] = useState('');

    const groups = useMemo(() => {
        const needle = query.trim().toLowerCase();
        const matching = items.filter((item) => !needle || `${item.label} ${item.description}`.toLowerCase().includes(needle));

        return Object.entries(Object.groupBy(matching, (item) => item.group || (item.isTrigger ? __('common.triggers') : '')));
    }, [items, query, __]);

    return (
        <aside className="wag-noise flex w-64 shrink-0 flex-col gap-3 overflow-y-auto border-e border-zinc-200 bg-zinc-50 p-3 dark:border-zinc-700 dark:bg-zinc-900">
            <InputGroup>
                <InputGroupAddon>
                    <MagnifyingGlassIcon />
                </InputGroupAddon>
                <InputGroupInput
                    type="search"
                    value={query}
                    onChange={(event) => setQuery(event.target.value)}
                    placeholder={__('workflows.edit.search_nodes')}
                    aria-label={__('workflows.edit.search_nodes')}
                />
            </InputGroup>

            {groups.map(([group, groupItems]) => (
                <div key={group}>
                    {group && <div className="px-2 pb-1 text-xs font-medium text-zinc-500 dark:text-zinc-400">{group}</div>}
                    {groupItems!.map((item) => (
                        <button
                            key={item.type}
                            type="button"
                            draggable
                            onDragStart={(event) => {
                                event.dataTransfer.setData('application/wag-node', item.type);
                                event.dataTransfer.effectAllowed = 'move';
                            }}
                            onClick={() => onAdd(item.type)}
                            title={item.description}
                            className="flex w-full cursor-pointer items-center gap-2 rounded-md px-2 py-1.5 text-start text-sm text-zinc-800 hover:bg-zinc-200/70 dark:text-zinc-200 dark:hover:bg-zinc-800"
                        >
                            <span className={item.isTrigger ? 'text-amber-600 dark:text-amber-400' : 'text-zinc-500'} dangerouslySetInnerHTML={{ __html: item.iconHtml }} />
                            <span className="truncate">{item.label}</span>
                        </button>
                    ))}
                </div>
            ))}
            {groups.length === 0 && <Text className="px-2 text-xs">{__('workflows.edit.no_matching_nodes')}</Text>}

            <Text className="mt-auto px-2 text-xs">{__('workflows.edit.click_or_drag_to_add')}</Text>
        </aside>
    );
}

/**
 * The selected node: its name, type and ID. Settings stay in the Livewire
 * editor for now.
 */
function Inspector({ node, canEdit, livewireUrl, onRename, onDelete }: { node: Node<WagNodeData>; canEdit: boolean; livewireUrl: string; onRename: (name: string) => void; onDelete: () => void }) {
    const __ = useTrans();
    const [name, setName] = useState(node.data.name);

    useEffect(() => setName(node.data.name), [node.id, node.data.name]);

    const save = () => name.trim() && name !== node.data.name && onRename(name.trim());

    return (
        <aside className="flex w-80 shrink-0 flex-col gap-6 overflow-y-auto border-s border-zinc-200 bg-white p-4 dark:border-zinc-700 dark:bg-zinc-900">
            <div>
                <Heading size="lg">{node.data.name}</Heading>
                <div className="mt-1 font-mono text-xs text-zinc-500 dark:text-zinc-400">{node.data.typeLabel} · {node.id}</div>
            </div>

            <Field>
                <FieldLabel htmlFor="node-name">{__('common.name')}</FieldLabel>
                <Input
                    id="node-name"
                    className="h-8 rounded-md py-1.5"
                    value={name}
                    disabled={!canEdit}
                    onChange={(event) => setName(event.target.value)}
                    onBlur={save}
                    onKeyDown={(event) => event.key === 'Enter' && save()}
                />
            </Field>

            <div className="space-y-2">
                <Text className="text-xs">{__('prototype.settings_not_here_yet')}</Text>
                <Button size="sm" variant="outline" nativeButton={false} render={<a href={livewireUrl} />}>
                    <ArrowTopRightOnSquareIcon data-icon="inline-start" />{__('prototype.open_in_current_editor')}
                </Button>
            </div>

            {canEdit && (
                <div className="mt-auto">
                    <Button size="sm" variant="ghost" onClick={onDelete} className="text-red-600 dark:text-red-400">
                        <TrashIcon data-icon="inline-start" />{__('workflows.edit.delete_node')}
                    </Button>
                </div>
            )}
        </aside>
    );
}
