import { Link, router, usePage } from '@inertiajs/react';
import {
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
import { CanvasControls, Dots, FIT_VIEW } from '@/canvas/controls';
import { EditorContext, postJson, useEditor, type EditorContextValue, type SendMethod, type SendOptions } from '@/canvas/editor/context';
import { RunDialog, TestDialog, VersionsDialog } from '@/canvas/editor/dialogs';
import { CanvasMenu, EdgeTrash, MenuItem, MenuSeparator, type ContextMenu } from '@/canvas/editor/menus';
import { NodeInspector } from '@/canvas/editor/node-inspector';
import { Palette, PALETTE_DRAG_TYPE } from '@/canvas/editor/palette';
import { PresenceAvatars, usePresence } from '@/canvas/editor/presence';
import type { EditorFlash, EditorProps, McpTool, TriggerCheck } from '@/canvas/editor/types';
import { WorkflowSettings } from '@/canvas/editor/workflow-settings';
import { CanvasNodes, NoteNode, reachedFrom, WagNode, type WagNodeData } from '@/canvas/nodes';
import type { Preview } from '@/components/code/types';
import { useConfirm } from '@/components/confirm';
import { Icon } from '@/components/icon';
import { PanelResizeHandle, usePanelWidth } from '@/components/panel-resize-handle';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { ButtonGroup } from '@/components/ui/button-group';
import { Callout, CalloutText } from '@/components/ui/callout';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { FieldError } from '@/components/ui/field';
import { Heading } from '@/components/ui/heading';
import { Separator } from '@/components/ui/separator';
import { showToast } from '@/components/ui/sonner';
import { Spacer } from '@/components/ui/spacer';
import { Text } from '@/components/ui/text';
import { Tooltip, TooltipContent, TooltipTrigger } from '@/components/ui/tooltip';
import { useTrans } from '@/lib/i18n';
import type { SharedProps } from '@/types';

const nodeTypes = { wag: WagNode, note: NoteNode };

/** Props every change can leave as they were. */
const UNCHANGING = ['palette', 'functions', 'translations', 'sidebar'];

/**
 * The workflow editor: the palette, the canvas and the settings panel. Each
 * change is one request that saves the draft and comes back to the editor,
 * queued so each one goes after the last, as the Livewire editor's round
 * trips did.
 */
export default function WorkflowEditor(props: EditorProps) {
    return (
        <ReactFlowProvider>
            <Editor {...props} />
        </ReactFlowProvider>
    );
}

function Editor(props: EditorProps) {
    const { workflow, can, history, canvas, palette, selected, inspector, urls } = props;
    const __ = useTrans();
    const confirm = useConfirm();
    const flow = useReactFlow();
    const page = usePage<SharedProps>();
    const errors = page.props.errors ?? {};
    const me = page.props.auth.user?.id ?? null;
    const [nodes, setNodes, onNodesChange] = useNodesState<Node>([]);
    const [edges, setEdges, onEdgesChange] = useEdgesState<Edge>([]);
    const [saving, setSaving] = useState(0);
    const [menu, setMenu] = useState<ContextMenu | null>(null);
    const [settingsShown, setSettingsShown] = useState(() => localStorage.getItem('wag.settingsPanel') !== 'hidden');
    const settingsForNode = useRef(false);
    const [minimap, setMinimap] = useState(() => localStorage.getItem('wag.minimap') === 'shown');
    const paletteWidth = usePanelWidth({ storageKey: 'wag.paletteWidth', initial: 224, min: 180, max: 400 });
    const inspectorWidth = usePanelWidth({ storageKey: 'wag.settingsPanelWidth', initial: 384, min: 300, max: 720 });
    const [interactive, setInteractive] = useState(true);
    const [triggerCheck, setTriggerCheck] = useState<{ node: string; result: TriggerCheck } | null>(null);
    const [checking, setChecking] = useState(false);
    const [mcpTools, setMcpTools] = useState<{ node: string; tools: Record<string, McpTool> | null; error: string | null } | null>(null);
    const [aiModels, setAiModels] = useState<{ node: string; models: Record<string, string> | null; error: string | null } | null>(null);
    const [openRows, setOpenRows] = useState<string[]>([]);
    const [maskPathAdded, setMaskPathAdded] = useState<string | null>(null);
    const [publishErrors, setPublishErrors] = useState<string[]>([]);
    const [testErrors, setTestErrors] = useState<string[]>([]);
    const [settingsToken, setSettingsToken] = useState(0);
    const [testPayload, setTestPayload] = useState(props.run.samplePayload);
    const [runOpen, setRunOpen] = useState(false);
    const [testOpen, setTestOpen] = useState(false);
    const [versionsOpen, setVersionsOpen] = useState(false);
    const canvasRef = useRef<HTMLDivElement>(null);
    const queue = useRef<Promise<void>>(Promise.resolve());
    const latest = useRef({ selected, revision: workflow.revision });

    latest.current = { selected, revision: workflow.revision };

    const send = useCallback((method: SendMethod, path: string, data: Record<string, unknown> = {}, options: SendOptions = {}) => {
        setSaving((count) => count + 1);
        queue.current = queue.current.then(() => new Promise<void>((resolve) => {
            router.visit(path ? `${urls.base}/${path}` : urls.base, {
                method,
                data: data as never,
                preserveState: true,
                preserveScroll: true,
                async: true,
                except: UNCHANGING,
                forceFormData: options.forceFormData,
                onError: (errors) => options.onError?.(errors as Record<string, string>),
                onSuccess: () => options.onSuccess?.(),
                onFinish: () => {
                    setSaving((count) => count - 1);
                    options.onFinish?.();
                    resolve();
                },
            });
        }));
    }, [urls.base]);

    const select = useCallback((nodeId: string | null) => {
        queue.current = queue.current.then(() => new Promise<void>((resolve) => {
            router.get(urls.self, nodeId ? { node: nodeId } : {}, { preserveState: true, preserveScroll: true, replace: true, async: true, except: UNCHANGING, onFinish: () => resolve() });
        }));
    }, [urls.self]);

    // The settings panel, remembered in this browser; opened for a node, it closes again on the next click on the canvas.
    const toggleSettings = () => {
        settingsForNode.current = false;
        setSettingsShown((shown) => {
            localStorage.setItem('wag.settingsPanel', shown ? 'hidden' : 'shown');

            return !shown;
        });
    };
    const showSettingsForNode = useCallback(() => {
        setSettingsShown((shown) => {
            if (!shown) {
                settingsForNode.current = true;
            }

            return true;
        });
    }, []);
    const nodeDeselected = () => {
        if (settingsForNode.current) {
            settingsForNode.current = false;
            setSettingsShown(false);
        }
    };

    const confirmNodeDelete = useCallback((count: number) => confirm({
        title: count === 1 ? __('workflows.edit.delete_node_question') : __('workflows.edit.delete_count_nodes_question', { count }),
        message: __('workflows.edit.delete_nodes_message'),
        confirm: __('common.delete'),
    }), [confirm, __]);

    const removeNodes = useCallback((ids: string[], edgeIds: string[] = []) => {
        const removedEdges = edges.filter((edge) => edgeIds.includes(edge.id));

        send('post', 'remove', {
            nodes: ids,
            edges: removedEdges.map((edge) => ({ source: edge.source, sourceHandle: edge.sourceHandle, target: edge.target })),
        });
    }, [edges, send]);

    // Draw what the server sent, keeping the selection.
    useEffect(() => {
        const reached = reachedFrom(canvas.nodes, canvas.edges);

        setNodes((current) => {
            const selectedIds = new Set(current.filter((node) => node.selected).map((node) => node.id));

            return canvas.nodes.map((node) => ({
                ...node,
                selected: selectedIds.has(node.id),
                connectable: can.edit && node.connectable !== false,
                data: { ...node.data, noInput: node.type === 'wag' && !reached.has(node.id) },
            }));
        });
        setEdges((current) => {
            const selectedIds = new Set(current.filter((edge) => edge.selected).map((edge) => edge.id));

            return canvas.edges.map((edge) => ({
                id: edge.id,
                source: edge.source,
                sourceHandle: edge.sourceHandle,
                target: edge.target,
                targetHandle: edge.targetHandle,
                label: edge.label,
                type: 'default',
                selected: selectedIds.has(edge.id),
                className: [...(edge.class ?? '').split(' ').filter((name) => name && !['wag-edge-error', 'wag-edge-no-input'].includes(name)), edge.sourceHandle === 'error' && 'wag-edge-error', !reached.has(edge.source) && 'wag-edge-no-input'].filter(Boolean).join(' '),
                labelBgPadding: [6, 3] as [number, number],
                labelBgBorderRadius: 4,
            }));
        });
    }, [canvas, can.edit, setNodes, setEdges]);

    // What the server flashes back after a change.
    useEffect(() => router.on('flash', (event) => {
        const flash = event.detail.flash as EditorFlash;

        if (flash.draftChanged) {
            confirm({ title: flash.draftChanged.title, message: flash.draftChanged.message, confirm: __('workflows.edit.reload_draft'), danger: false }).then((ok) => ok && send('post', 'reload'));
        }

        if (flash.settingsChanged) {
            confirm({ title: __('workflows.edit.these_settings_have_changed'), message: __('workflows.edit.settings_changed_so_not_saved'), confirm: __('workflows.edit.reload_settings'), danger: false })
                .then((ok) => ok && send('post', 'settings/reload', {}, { onSuccess: () => setSettingsToken((token) => token + 1) }));
        }

        if (flash.publishErrors) {
            setPublishErrors(flash.publishErrors);
        }

        if (flash.published) {
            setPublishErrors([]);
            setSettingsToken((token) => token + 1);
        }

        if (flash.testErrors) {
            setTestErrors(flash.testErrors);
        }

        if (flash.triggerCheck) {
            setTriggerCheck(flash.triggerCheck);
        }

        if (flash.mcpTools) {
            setMcpTools(flash.mcpTools);
        }

        if (flash.aiModels) {
            setAiModels(flash.aiModels);
        }

        if (flash.openRow) {
            const opened = flash.openRow;

            setOpenRows((rows) => [...rows.filter((row) => row !== opened), opened]);
        }

        if (flash.removedRow) {
            const { field, index } = flash.removedRow;

            // Rows after the removed one move up, and keep whether they were open.
            setOpenRows((rows) => rows.flatMap((row) => {
                const match = row.match(/^(.*)\.(\d+)$/);

                if (!match || match[1] !== field) {
                    return [row];
                }

                const at = Number(match[2]);

                return at === index ? [] : [at > index ? `${field}.${at - 1}` : row];
            }));
        }

        if (flash.maskPathAdded) {
            setMaskPathAdded(flash.maskPathAdded);
            setTimeout(() => setMaskPathAdded(null));
        }

        if (flash.selectNodes) {
            const ids = new Set(flash.selectNodes);

            setNodes((current) => current.map((node) => ({ ...node, selected: ids.has(node.id) })));
        }

        if (flash.added) {
            const added = flash.added;

            setNodes((current) => current.map((node) => ({ ...node, selected: node.id === added.id })));

            if (added.center) {
                flow.setCenter(added.center.x, added.center.y, { zoom: flow.getZoom(), duration: 300 });
            }
        }
    }), [confirm, send, flow, setNodes, __]);

    const selection = useMemo(() => nodes.filter((node) => node.selected).map((node) => node.id), [nodes]);
    const latestSelection = useRef(selection);

    latestSelection.current = selection;

    const positionsOf = (ids: string[]) => ids.map((id) => flow.getNode(id)).filter((node): node is Node => !!node).map((node) => ({ id: node.id, x: node.position.x, y: node.position.y }));

    // Line the selected nodes up on an edge or centre line, or space them evenly between the first and the last, and save it.
    const arrange = (how: string) => {
        const chosen = selection.map((id) => flow.getNode(id)).filter((node): node is Node => !!node);

        if (!can.edit || chosen.length < 2) {
            return;
        }

        const width = (node: Node) => node.measured?.width ?? 220;
        const height = (node: Node) => node.measured?.height ?? 80;
        const left = Math.min(...chosen.map((node) => node.position.x));
        const right = Math.max(...chosen.map((node) => node.position.x + width(node)));
        const top = Math.min(...chosen.map((node) => node.position.y));
        const bottom = Math.max(...chosen.map((node) => node.position.y + height(node)));
        const moved = new Map(chosen.map((node) => [node.id, { ...node.position }]));

        const spread = (axis: 'x' | 'y', size: (node: Node) => number) => {
            const sorted = [...chosen].sort((a, b) => a.position[axis] - b.position[axis]);
            const gap = (sorted[sorted.length - 1].position[axis] - sorted[0].position[axis] - sorted.slice(0, -1).reduce((sum, node) => sum + size(node), 0)) / (sorted.length - 1);
            let at = sorted[0].position[axis];

            sorted.forEach((node) => {
                moved.get(node.id)![axis] = Math.round(at);
                at += size(node) + gap;
            });
        };

        const moves: Record<string, (node: Node) => void> = {
            left: (node) => (moved.get(node.id)!.x = left),
            center: (node) => (moved.get(node.id)!.x = Math.round((left + right) / 2 - width(node) / 2)),
            right: (node) => (moved.get(node.id)!.x = right - width(node)),
            top: (node) => (moved.get(node.id)!.y = top),
            middle: (node) => (moved.get(node.id)!.y = Math.round((top + bottom) / 2 - height(node) / 2)),
            bottom: (node) => (moved.get(node.id)!.y = bottom - height(node)),
        };

        if (how === 'horizontal') {
            spread('x', width);
        } else if (how === 'vertical') {
            spread('y', height);
        } else if (moves[how]) {
            chosen.forEach(moves[how]);
        } else {
            return;
        }

        setNodes((current) => current.map((node) => (moved.has(node.id) ? { ...node, position: moved.get(node.id)! } : node)));
        send('patch', 'positions', { positions: [...moved].map(([id, position]) => ({ id, ...position })) });
    };

    // The keyboard: Escape, select all, copy, cut, paste, undo and redo, outside text fields; arrow-key moves are saved once the keys rest.
    useEffect(() => {
        const isTyping = (target: EventTarget | null) => (target as Element | null)?.closest?.('input, textarea, select, [contenteditable]:not([contenteditable="false"]), .cm-editor') != null;
        let moveTimer: ReturnType<typeof setTimeout> | undefined;

        const onKeydown = (event: KeyboardEvent) => {
            if (event.altKey || isTyping(event.target) || document.querySelector('[role="dialog"], [role="alertdialog"]')) {
                return;
            }

            const chosen = latestSelection.current;

            if (event.key === 'Escape' && !(event.metaKey || event.ctrlKey) && chosen.length) {
                setNodes((current) => current.map((node) => ({ ...node, selected: false })));
                select(null);

                return;
            }

            if (!(event.metaKey || event.ctrlKey)) {
                return;
            }

            const key = event.key.toLowerCase();

            if (key === 'a' && !event.shiftKey) {
                event.preventDefault();
                setNodes((current) => current.map((node) => ({ ...node, selected: true })));

                if (flow.getNodes().length !== 1) {
                    select(null);
                }

                return;
            }

            if (key === 'c' && chosen.length && !window.getSelection()?.toString()) {
                event.preventDefault();
                send('post', 'copy', { nodes: chosen });

                return;
            }

            if (!can.edit) {
                return;
            }

            if (key === 'z' && !event.shiftKey) {
                event.preventDefault();
                send('post', 'undo');
            } else if ((key === 'z' && event.shiftKey) || (key === 'y' && !event.metaKey)) {
                event.preventDefault();
                send('post', 'redo');
            } else if (key === 'x' && chosen.length) {
                event.preventDefault();
                send('post', 'cut', { nodes: chosen });
            } else if (key === 'v') {
                event.preventDefault();
                send('post', 'paste');
            }
        };

        const onKeyup = (event: KeyboardEvent) => {
            if (!can.edit || !event.key.startsWith('Arrow') || isTyping(event.target) || !latestSelection.current.length) {
                return;
            }

            clearTimeout(moveTimer);
            moveTimer = setTimeout(() => send('patch', 'positions', { positions: positionsOf(latestSelection.current) }), 400);
        };

        window.addEventListener('keydown', onKeydown);
        window.addEventListener('keyup', onKeyup);

        return () => {
            clearTimeout(moveTimer);
            window.removeEventListener('keydown', onKeydown);
            window.removeEventListener('keyup', onKeyup);
        };
    }, [can.edit, select, send, flow, setNodes]); // eslint-disable-line react-hooks/exhaustive-deps

    const { people, editorsOn } = usePresence({
        workflowId: workflow.id,
        me,
        hasSelection: () => latest.current.selected !== null,
        announceFocus: () => void postJson(`${urls.base}/focus`, {}),
        revision: () => latest.current.revision,
        sync: () => send('post', 'sync'),
    });

    const openNode = useCallback((nodeId: string) => {
        select(nodeId);
        showSettingsForNode();
    }, [select, showSettingsForNode]);

    const canvasNodes = useMemo(() => ({ editorsOn, onOpen: openNode }), [editorsOn, openNode]);

    const previewField = useCallback((node: string, each: boolean) => async (text: string) => postJson<Preview>(`${urls.base}/preview`, { node, text, each }), [urls.base]);
    const previewStartingValue = useCallback((name: string, type: string) => async (text: string) => postJson<Preview>(`${urls.base}/preview-starting-value`, { name, type, text }), [urls.base]);

    const toggleRow = useCallback((key: string) => setOpenRows((rows) => (rows.includes(key) ? rows.filter((row) => row !== key) : [...rows, key])), []);

    const context: EditorContextValue = {
        ...props,
        send,
        select,
        showSettingsForNode,
        confirmNodeDelete,
        removeNodes: (ids) => removeNodes(ids),
        triggerCheck,
        checking,
        setChecking,
        mcpTools,
        aiModels,
        openRows,
        toggleRow,
        setTestPayload: (payload) => {
            setTestPayload(payload);
            showToast({ text: __('workflows.edit.test_sample_set'), variant: 'success' });
        },
        maskPathAdded,
        errors,
        previewField,
        previewStartingValue,
        selection,
        arrange,
    };

    const onConnect = (connection: Connection) => send('post', 'connections', { source: connection.source, sourceHandle: connection.sourceHandle, target: connection.target });

    // The quick checks the browser can make while dragging; the server checks the rest.
    const isValidConnection = (connection: Connection | Edge) => {
        const target = nodes.find((node) => node.id === connection.target);

        return connection.source !== connection.target && target?.type === 'wag' && !(target.data as WagNodeData).isTrigger;
    };

    const onBeforeDelete = async ({ nodes: removing, edges: removingEdges }: { nodes: Node[]; edges: Edge[] }) => (removing.length === 0 ? { nodes: removing, edges: removingEdges } : (await confirmNodeDelete(removing.length)) && { nodes: removing, edges: removingEdges });

    const onDelete = ({ nodes: removed, edges: removedEdges }: { nodes: Node[]; edges: Edge[] }) => send('post', 'remove', {
        nodes: removed.map((node) => node.id),
        edges: removedEdges.map((edge) => ({ source: edge.source, sourceHandle: edge.sourceHandle, target: edge.target })),
    });

    const onDrop = (event: React.DragEvent) => {
        const type = event.dataTransfer.getData(PALETTE_DRAG_TYPE);

        if (type) {
            event.preventDefault();
            send('post', 'nodes', { type, position: flow.screenToFlowPosition({ x: event.clientX, y: event.clientY }) });
        }
    };

    const menuAt = (event: React.MouseEvent | MouseEvent) => {
        event.preventDefault();
        const bounds = canvasRef.current!.getBoundingClientRect();

        return { x: event.clientX - bounds.left, y: event.clientY - bounds.top };
    };

    const menuNodes = (nodeId: string) => (selection.includes(nodeId) ? selection : [nodeId]);

    const deleteFromMenu = async (ids: string[], edgeIds: string[] = []) => {
        setMenu(null);

        if (ids.length === 0 || await confirmNodeDelete(ids.length)) {
            removeNodes(ids, edgeIds);
        }
    };

    const runButton = <Button size="sm" variant="outline" icon="play" onClick={() => setRunOpen(true)} data-test="run-button">{__('common.run')}</Button>;
    const settingsLabel = settingsShown ? __('workflows.edit.hide_settings_panel') : __('workflows.edit.show_settings_panel');

    return (
        <EditorContext.Provider value={context}>
            <div className="-m-6 flex h-screen flex-col lg:-m-8" data-editor-root>
                {/* Top bar */}
                <div className="flex flex-wrap items-center gap-3 border-b border-zinc-200 bg-white px-4 py-2 dark:border-zinc-700 dark:bg-zinc-900">
                    <Button size="sm" variant="ghost" icon="arrow-left" nativeButton={false} render={<Link href={urls.back} />} aria-label={__('workflows.edit.back_to_workflows')} />
                    <div className="min-w-0">
                        <Heading className="truncate">{workflow.name}</Heading>
                    </div>
                    {workflow.publishedVersion !== null && <Badge size="sm" variant="green">{__('common.published_vn', { n: workflow.publishedVersion ?? '' })}</Badge>}
                    {workflow.hasUnpublishedChanges && (
                        <>
                            <Badge size="sm" variant="amber" data-test="draft-badge">{__('workflows.edit.unpublished_draft')}</Badge>
                            {workflow.publishedVersion !== null && can.edit && (
                                <Button
                                    size="xs"
                                    variant="ghost"
                                    icon="arrow-uturn-left"
                                    onClick={() => confirm({
                                        title: __('workflows.edit.discard_draft_question'),
                                        message: __('workflows.edit.discard_your_changes_and_go_back', { n: workflow.publishedVersion ?? '' }),
                                        confirm: __('workflows.edit.discard_draft'),
                                    }).then((ok) => ok && send('post', 'discard'))}
                                    data-test="discard-draft"
                                >
                                    {__('workflows.edit.discard_draft')}
                                </Button>
                            )}
                        </>
                    )}
                    {workflow.draftChangedLabel && (
                        <Badge render={<button type="button" />} size="sm" variant="amber" icon="arrow-path" onClick={() => send('post', 'reload')} data-test="draft-changed-badge">{workflow.draftChangedLabel}</Badge>
                    )}
                    <Text className="text-xs">{saving > 0 ? __('workflows.edit.saving') : workflow.savedLabel}</Text>

                    <Spacer />

                    <PresenceAvatars people={people} />
                    {can.edit && (
                        <ButtonGroup>
                            <Button size="sm" variant="outline" icon="arrow-uturn-left" onClick={() => send('post', 'undo')} disabled={!history.canUndo} tooltip={__('workflows.edit.undo_shortcut')} aria-label={__('workflows.edit.undo')} data-test="undo-button" />
                            <Button size="sm" variant="outline" icon="arrow-uturn-right" onClick={() => send('post', 'redo')} disabled={!history.canRedo} tooltip={__('workflows.edit.redo_shortcut')} aria-label={__('workflows.edit.redo')} data-test="redo-button" />
                        </ButtonGroup>
                    )}
                    <Button size="sm" variant="outline" icon="play-circle" nativeButton={false} render={<Link href={urls.runs} />}>{__('common.runs')}</Button>
                    <Button size="sm" variant="outline" icon="clock" onClick={() => setVersionsOpen(true)}>{__('workflows.edit.versions')}</Button>
                    <Button size="sm" variant="outline" icon="arrow-down-tray" nativeButton={false} render={<a href={urls.export} />}>{__('workflows.edit.export')}</Button>
                    {can.run ? (
                        <ButtonGroup>
                            {workflow.hasUnpublishedChanges ? (
                                <Tooltip>
                                    <TooltipTrigger render={runButton} />
                                    <TooltipContent>{__('workflows.edit.runs_the_published_version_not')}</TooltipContent>
                                </Tooltip>
                            ) : runButton}
                            {can.test && (
                                <DropdownMenu>
                                    <DropdownMenuTrigger render={<Button size="sm" variant="outline" icon="chevron-down" aria-label={__('workflows.edit.more_ways_to_run')} data-test="run-menu" />} />
                                    <DropdownMenuContent align="end">
                                        <DropdownMenuItem icon="play" onClick={() => setRunOpen(true)}>{__('workflows.edit.run_published_version', { n: workflow.publishedVersion ?? '' })}</DropdownMenuItem>
                                        <DropdownMenuItem icon="beaker" onClick={() => setTestOpen(true)} data-test="test-draft">{__('workflows.edit.test_draft')}</DropdownMenuItem>
                                    </DropdownMenuContent>
                                </DropdownMenu>
                            )}
                        </ButtonGroup>
                    ) : can.test && (
                        <Button size="sm" variant="outline" icon="beaker" onClick={() => setTestOpen(true)} data-test="test-draft">{__('workflows.edit.test_draft')}</Button>
                    )}
                    {can.publish && (
                        <Button size="sm" variant="primary" icon="rocket-launch" onClick={() => { setPublishErrors([]); send('post', 'publish'); }} data-test="publish-button">{__('workflows.edit.publish')}</Button>
                    )}
                </div>
                {errors.run && <FieldError className="mx-4 mt-2">{errors.run}</FieldError>}

                {props.pendingInstall && (
                    <Callout
                        variant="warning"
                        icon="arrow-down-tray"
                        className="m-3"
                        heading={__('workflows.install.keep_this_workflow')}
                        data-test="pending-install"
                        actions={(
                            <>
                                <Button size="sm" variant="primary" onClick={() => send('post', 'install/keep')} data-test="keep-install">{__('workflows.install.keep_workflow')}</Button>
                                <Button size="sm" variant="ghost" onClick={() => send('post', 'install/cancel')} data-test="cancel-install">{__('workflows.install.cancel_install')}</Button>
                            </>
                        )}
                    >
                        <CalloutText>{__('workflows.install.this_workflow_was_just_installed', { workspace: props.workspaceName })}</CalloutText>
                    </Callout>
                )}

                {testErrors.length > 0 && <ErrorList heading={__('workflows.edit.fix_these_before_testing')} errors={testErrors} test="test-errors" />}
                {publishErrors.length > 0 && <ErrorList heading={__('workflows.edit.fix_these_before_publishing')} errors={publishErrors} />}

                <div className="relative flex min-h-0 flex-1">
                    {/* The settings panel's toggle stays in the same corner whether the panel is open or closed */}
                    <Button size="sm" variant="ghost" icon="panel-right" className="absolute! end-2 top-2 z-20" onClick={toggleSettings} aria-label={settingsLabel} title={settingsLabel} data-test="settings-panel-toggle" />

                    {can.edit && (
                        <>
                            <Palette width={paletteWidth.width} folders={palette} onAdd={(type) => send('post', 'nodes', { type, after: selected })} />
                            <PanelResizeHandle panel={paletteWidth} panelSide="start" label={__('workflows.edit.resize_palette')} test="palette-resize-handle" />
                        </>
                    )}

                    {/* Canvas */}
                    <div ref={canvasRef} className={minimap ? 'relative min-w-0 flex-1 overflow-hidden' : 'wag-minimap-hidden relative min-w-0 flex-1 overflow-hidden'} onDragOver={(event) => event.preventDefault()} onDrop={onDrop}>
                        <button
                            type="button"
                            className="wag-minimap-toggle"
                            onClick={() => setMinimap((shown) => {
                                localStorage.setItem('wag.minimap', shown ? 'hidden' : 'shown');

                                return !shown;
                            })}
                            title={minimap ? __('workflows.edit.hide_minimap') : __('workflows.edit.show_minimap')}
                            aria-label={minimap ? __('workflows.edit.hide_minimap') : __('workflows.edit.show_minimap')}
                            aria-pressed={minimap}
                            data-test="minimap-toggle"
                        >
                            {minimap ? <Icon name="x-mark" variant="micro" className="size-3.5" /> : <Icon name="map" variant="mini" className="size-4" />}
                        </button>
                        <CanvasNodes.Provider value={canvasNodes}>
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
                                onNodeDragStop={(_event, _node, dragged) => send('patch', 'positions', { positions: dragged.map((node) => ({ id: node.id, x: node.position.x, y: node.position.y })) })}
                                onNodeClick={(event, node) => !(event.shiftKey || event.metaKey || event.ctrlKey) && node.id !== selected && select(node.id)}
                                onPaneClick={() => {
                                    setMenu(null);
                                    nodeDeselected();

                                    if (selected) {
                                        select(null);
                                    }
                                }}
                                onNodeContextMenu={can.edit ? (event, node) => setMenu({ scope: 'node', ...menuAt(event), node: node.id }) : undefined}
                                onSelectionContextMenu={can.edit ? (event) => setMenu({ scope: 'selection', ...menuAt(event) }) : undefined}
                                onPaneContextMenu={can.edit ? (event) => setMenu({ scope: 'pane', ...menuAt(event), position: flow.screenToFlowPosition({ x: event.clientX, y: event.clientY }) }) : undefined}
                                onEdgeContextMenu={can.edit ? (event, edge) => setMenu({ scope: 'edge', ...menuAt(event), edge: edge.id }) : undefined}
                                nodesDraggable={can.edit && interactive}
                                nodesConnectable={can.edit}
                                edgesReconnectable={false}
                                deleteKeyCode={can.edit ? ['Backspace', 'Delete'] : null}
                                selectionKeyCode="Shift"
                                multiSelectionKeyCode={['Meta', 'Control', 'Shift']}
                                panOnDrag={interactive}
                                zoomOnScroll={interactive}
                                zoomOnPinch={interactive}
                                zoomOnDoubleClick={false}
                                fitView
                                fitViewOptions={FIT_VIEW}
                                proOptions={{ hideAttribution: true }}
                            >
                                <Dots />
                                {minimap && <MiniMap pannable zoomable className="flow-minimap" />}
                            </ReactFlow>
                        </CanvasNodes.Provider>
                        <CanvasControls interactive={interactive} onToggleInteractive={() => setInteractive((value) => !value)} target={canvasRef} />

                        {can.edit && <EdgeTrash edges={edges} onRemove={(id) => removeNodes([], [id])} />}

                        {menu?.scope === 'node' && (
                            <CanvasMenu menu={menu} onClose={() => setMenu(null)}>
                                <MenuItem icon="document-duplicate" label={__('workflows.edit.copy')} keys={__('workflows.edit.copy_keys')} onClick={() => { send('post', 'copy', { nodes: menuNodes(menu.node) }); setMenu(null); }} test="node-menu-copy" />
                                <MenuItem icon="scissors" label={__('workflows.edit.cut')} keys={__('workflows.edit.cut_keys')} onClick={() => { send('post', 'cut', { nodes: menuNodes(menu.node) }); setMenu(null); }} test="node-menu-cut" />
                                <MenuItem icon="trash" label={__('common.delete')} keys={__('workflows.edit.delete_keys')} danger onClick={() => deleteFromMenu(menuNodes(menu.node))} test="node-menu-delete" />
                                <MenuSeparator />
                                <MenuItem icon="adjustments-horizontal" label={__('workflows.edit.node_settings')} onClick={() => { openNode(menu.node); setMenu(null); }} test="node-menu-settings" />
                            </CanvasMenu>
                        )}
                        {menu?.scope === 'selection' && (
                            <CanvasMenu menu={menu} onClose={() => setMenu(null)}>
                                <MenuItem icon="document-duplicate" label={__('workflows.edit.copy')} keys={__('workflows.edit.copy_keys')} onClick={() => { send('post', 'copy', { nodes: selection }); setMenu(null); }} />
                                <MenuItem icon="scissors" label={__('workflows.edit.cut')} keys={__('workflows.edit.cut_keys')} onClick={() => { send('post', 'cut', { nodes: selection }); setMenu(null); }} />
                                <MenuItem icon="trash" label={__('common.delete')} keys={__('workflows.edit.delete_keys')} danger onClick={() => deleteFromMenu(selection, edges.filter((edge) => edge.selected).map((edge) => edge.id))} />
                            </CanvasMenu>
                        )}
                        {menu?.scope === 'pane' && (
                            <CanvasMenu menu={menu} onClose={() => setMenu(null)}>
                                <MenuItem icon="clipboard-document" label={__('workflows.edit.paste_here')} keys={__('workflows.edit.paste_keys')} disabled={!history.hasClipboard} onClick={() => { send('post', 'paste', { at: menu.position }); setMenu(null); }} test="pane-menu-paste" />
                                <MenuItem icon="arrow-uturn-left" label={__('workflows.edit.undo')} keys={__('workflows.edit.undo_keys')} disabled={!history.canUndo} onClick={() => { send('post', 'undo'); setMenu(null); }} />
                                <MenuItem icon="arrow-uturn-right" label={__('workflows.edit.redo')} keys={__('workflows.edit.redo_keys')} disabled={!history.canRedo} onClick={() => { send('post', 'redo'); setMenu(null); }} />
                                <MenuSeparator />
                                <MenuItem icon="pencil-square" label={__('workflows.edit.add_sticky_note')} onClick={() => { send('post', 'nodes', { type: 'core.note', position: menu.position }); setMenu(null); }} test="pane-menu-add-note" />
                                <MenuItem icon="adjustments-horizontal" label={__('workflows.edit.workflow_settings')} onClick={() => { setMenu(null); select(null); showSettingsForNode(); }} test="pane-menu-workflow-settings" />
                            </CanvasMenu>
                        )}
                        {menu?.scope === 'edge' && (
                            <CanvasMenu menu={menu} onClose={() => setMenu(null)}>
                                <MenuItem icon="trash" label={__('workflows.edit.delete_connection')} danger onClick={() => { removeNodes([], [menu.edge]); setMenu(null); }} test="edge-menu-delete" />
                            </CanvasMenu>
                        )}
                    </div>

                    {/* Inspector */}
                    {settingsShown && <PanelResizeHandle panel={inspectorWidth} panelSide="end" label={__('workflows.edit.resize_settings_panel')} onCollapse={toggleSettings} test="inspector-resize-handle" />}
                    <aside style={{ width: inspectorWidth.width }} className={settingsShown ? 'shrink-0 overflow-x-hidden overflow-y-auto border-s border-zinc-200 bg-white p-4 dark:border-zinc-700 dark:bg-zinc-900' : 'hidden'} data-test="inspector">
                        {selection.length > 1 ? (
                            <MultiSelectPanel count={selection.length} />
                        ) : (
                            <div data-test="single-inspector">
                                {inspector ? <NodeInspector key={inspector.node} inspector={inspector} /> : <WorkflowSettings reloadToken={settingsToken} />}
                            </div>
                        )}
                    </aside>
                </div>

                <RunDialog open={runOpen} onOpenChange={setRunOpen} />
                <TestDialog open={testOpen} onOpenChange={setTestOpen} payload={testPayload} onPayloadChange={setTestPayload} />
                <VersionsDialog open={versionsOpen} onOpenChange={setVersionsOpen} />
            </div>
        </EditorContext.Provider>
    );
}

function ErrorList({ heading, errors, test }: { heading: string; errors: string[]; test?: string }) {
    return (
        <Callout variant="danger" icon="exclamation-triangle" className="m-3" heading={heading} data-test={test}>
            <ul className="list-disc ps-5 text-sm">
                {errors.map((error) => <li key={error}>{error}</li>)}
            </ul>
        </Callout>
    );
}

/** Several nodes selected: what can be done to all of them. */
function MultiSelectPanel({ count }: { count: number }) {
    const __ = useTrans();
    const editor = useEditor();
    const aligns: Array<[string, string]> = [
        ['left', __('workflows.edit.align_left')],
        ['center', __('workflows.edit.align_center')],
        ['right', __('workflows.edit.align_right')],
        ['top', __('workflows.edit.align_top')],
        ['middle', __('workflows.edit.align_middle')],
        ['bottom', __('workflows.edit.align_bottom')],
    ];

    return (
        <div data-test="multi-select-panel">
            <Heading className="pe-8">{__('workflows.edit.count_nodes_selected', { count })}</Heading>
            <Text className="mb-4 text-xs">{editor.can.edit ? __('workflows.edit.several_selected_help') : __('workflows.edit.several_selected_view_only_help')}</Text>
            <div className="flex flex-wrap gap-2">
                <Button size="sm" variant="outline" icon="document-duplicate" onClick={() => editor.send('post', 'copy', { nodes: editor.selection })} data-test="multi-copy">{__('workflows.edit.copy')}</Button>
                {editor.can.edit && (
                    <>
                        <Button size="sm" variant="outline" icon="scissors" onClick={() => editor.send('post', 'cut', { nodes: editor.selection })} data-test="multi-cut">{__('workflows.edit.cut')}</Button>
                        <Button size="sm" variant="outline" icon="square-2-stack" onClick={() => editor.send('post', 'duplicate', { nodes: editor.selection })} data-test="multi-duplicate">{__('workflows.edit.duplicate')}</Button>
                        <Button size="sm" variant="danger" icon="trash" onClick={() => { const ids = [...editor.selection]; editor.confirmNodeDelete(ids.length).then((ok) => ok && editor.removeNodes(ids)); }} data-test="multi-delete">{__('common.delete')}</Button>
                    </>
                )}
            </div>
            {editor.can.edit && (
                <>
                    <Separator className="my-4" />
                    <Heading>{__('workflows.edit.align')}</Heading>
                    <div className="mt-2 grid grid-cols-3 gap-2">
                        {aligns.map(([edge, label]) => <Button key={edge} size="sm" variant="outline" onClick={() => editor.arrange(edge)} data-test={`multi-align-${edge}`}>{label}</Button>)}
                    </div>
                    <Heading className="mt-4">{__('workflows.edit.distribute')}</Heading>
                    <Text className="text-xs">{__('workflows.edit.distribute_help')}</Text>
                    <div className="mt-2 grid grid-cols-2 gap-2">
                        <Button size="sm" variant="outline" disabled={count < 3} onClick={() => editor.arrange('horizontal')} data-test="multi-distribute-horizontal">{__('workflows.edit.distribute_horizontally')}</Button>
                        <Button size="sm" variant="outline" disabled={count < 3} onClick={() => editor.arrange('vertical')} data-test="multi-distribute-vertical">{__('workflows.edit.distribute_vertically')}</Button>
                    </div>
                </>
            )}
        </div>
    );
}
