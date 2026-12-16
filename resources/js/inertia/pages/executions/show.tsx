import { Link, router, usePoll } from '@inertiajs/react';
import {
    Background,
    BackgroundVariant,
    BaseEdge,
    getBezierPath,
    ReactFlow,
    ReactFlowProvider,
    useNodesState,
    useReactFlow,
    useViewport,
    type Edge,
    type EdgeProps,
    type Node,
} from '@xyflow/react';
import { useEffect, useMemo, useRef, useState } from 'react';
import { NoteNode, WagNode } from '@/canvas/nodes';
import { JsonViewer } from '@/components/code';
import { useConfirm } from '@/components/confirm';
import { Icon } from '@/components/icon';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Callout, CalloutText } from '@/components/ui/callout';
import { Checkbox } from '@/components/ui/checkbox';
import { Field, Label } from '@/components/ui/field';
import { Heading } from '@/components/ui/heading';
import { TextLink } from '@/components/ui/link';
import { Select, SelectOption } from '@/components/ui/select';
import { Spacer } from '@/components/ui/spacer';
import { Text } from '@/components/ui/text';
import { useTrans } from '@/lib/i18n';

type BadgeColor = React.ComponentProps<typeof Badge>['variant'];

type RunFile = { id: string; name: string; details: string; url: string };

type Step = { id: number; nodeId: string; name: string; details: string; statusLabel: string; statusColor: BadgeColor };

type SelectedStep = Step & {
    timing: string | null;
    waiting: string | null;
    iterations: Array<{ stepId: number; label: string; current: boolean }>;
    attempts: Array<{ id: number; attempt: number }>;
    assignments: Array<{ id: string; heading: string; text: string }>;
    delegated: { label: string; tokenFrom: string | null; actsAs: { name: string; email: string } | null } | null;
    children: Array<{ id: string; text: string; url: string }>;
    error: string | null;
    errorFiles: RunFile[];
    input: { json: string; settings: string | null; files: RunFile[] } | null;
    output: { json: string; files: RunFile[] } | null;
};

type CanvasEdge = { id: string; source: string; sourceHandle: string; target: string; targetHandle: string; type: string; label?: string; class?: string };

type Props = {
    run: {
        id: string;
        heading: string;
        details: string;
        status: string;
        statusLabel: string;
        statusColor: BadgeColor;
        isTest: boolean;
        isUnfinished: boolean;
        parent: { text: string; url: string } | null;
        error: { message: string; at: string | null } | null;
        cancelledBy: string | null;
        realValuesUntil: string | null;
        output: string | null;
    };
    canCancel: boolean;
    offersRerun: boolean;
    rerunProblem: string | null;
    canvas: { nodes: Node[]; edges: CanvasEdge[] };
    statuses: Record<string, { status: string; statusLabel: string }>;
    activeEdges: string[];
    steps: Step[];
    emptySteps: string;
    notRun: { heading: string; names: string } | null;
    triggerInput: { json: string; files: RunFile[] } | null;
    variables: Array<{ name: string; type: string; value: string }>;
    selected: SelectedStep | null;
    urls: { self: string; back: string; workflow: string; cancel: string; rerun: string };
};

const nodeTypes = { wag: WagNode, note: NoteNode };

/** WireFlow fit the graph with a fifth of its size to spare: a twelfth of the canvas on each side. */
const FIT_VIEW = { padding: '8.33%' as const };
const edgeTypes = { dot: DotEdge };

/** The border a node's card takes for how its step went, as the WireFlow canvas drew it. */
const statusBorders: Record<string, string> = {
    complete: 'var(--color-green-500)',
    failed: 'var(--color-red-500)',
    waiting: 'var(--color-amber-500)',
    running: 'var(--color-sky-500)',
    pending: 'var(--color-sky-500)',
};

/** Every prop that changes while the run goes; the canvas itself doesn't. */
const LIVE = ['run', 'canCancel', 'offersRerun', 'rerunProblem', 'statuses', 'activeEdges', 'steps', 'emptySteps', 'notRun', 'variables', 'selected'];

/**
 * A run: the workflow as the run went through it, on the left, and its
 * steps or the selected step's detail on the right. While the run is going
 * the page polls every two seconds.
 */
export default function RunShow(props: Props) {
    return (
        <ReactFlowProvider>
            <Run {...props} />
        </ReactFlowProvider>
    );
}

function Run({ run, canCancel, offersRerun, rerunProblem, canvas, statuses, activeEdges, steps, emptySteps, notRun, triggerInput, variables, selected, urls }: Props) {
    const __ = useTrans();
    const confirm = useConfirm();
    const canvasRef = useRef<HTMLDivElement>(null);
    const { start, stop } = usePoll(2000, { only: LIVE }, { autoStart: false });

    useEffect(() => {
        if (run.isUnfinished) {
            start();
        } else {
            stop();
        }

        return stop;
    }, [run.isUnfinished]);

    const select = (stepId: number | null) => {
        router.get(urls.self, stepId ? { step: stepId } : {}, { only: ['selected'], preserveState: true, preserveScroll: true, replace: true });
    };

    const selectNode = (nodeId: string) => select(steps.filter((step) => step.nodeId === nodeId).at(-1)?.id ?? null);

    const cancel = () => router.post(urls.cancel, {}, { preserveScroll: true });

    const rerun = async () => {
        if (await confirm({ title: __('runs.show.rerun_question'), message: __('runs.show.rerun_message'), confirm: __('runs.show.rerun_from_failed_step'), danger: false })) {
            router.post(urls.rerun, {}, { preserveScroll: true });
        }
    };

    // The canvas as the server drew it, each node coloured by how its step went.
    const [nodes, setNodes, onNodesChange] = useNodesState<Node>(withStatuses(canvas.nodes, statuses));

    useEffect(() => {
        setNodes((current) => {
            const selectedIds = new Set(current.filter((node) => node.selected).map((node) => node.id));

            return withStatuses(canvas.nodes, statuses).map((node) => ({ ...node, selected: selectedIds.has(node.id) }));
        });
    }, [canvas, statuses, setNodes]);

    const edges = useMemo<Edge[]>(() => {
        const active = new Set(activeEdges);

        return canvas.edges.map((edge) => ({
            id: edge.id,
            source: edge.source,
            sourceHandle: edge.sourceHandle,
            target: edge.target,
            targetHandle: edge.targetHandle,
            label: edge.label,
            type: active.has(edge.id) ? 'dot' : 'default',
            className: edge.class,
            labelBgPadding: [6, 3] as [number, number],
            labelBgBorderRadius: 4,
        }));
    }, [canvas, activeEdges]);

    const [interactive, setInteractive] = useState(true);

    return (
        <div className="-m-6 flex h-screen flex-col lg:-m-8">
            {/* Top bar */}
            <div className="flex flex-wrap items-center gap-3 border-b border-zinc-200 bg-white px-4 py-2 dark:border-zinc-700 dark:bg-zinc-900">
                <Button size="sm" variant="ghost" icon="arrow-left" nativeButton={false} render={<Link href={urls.back} />} aria-label={__('runs.show.back_to_runs')} />
                <div className="min-w-0">
                    <Heading className="truncate">{run.heading}</Heading>
                    <Text className="text-xs">{run.details}</Text>
                </div>
                <Badge size="sm" variant={run.statusColor} data-test="run-status">{run.statusLabel}</Badge>
                {run.isTest && <Badge size="sm" variant="violet" icon="beaker" data-test="test-run-badge">{__('runs.test_run')}</Badge>}
                {run.parent && (
                    <TextLink className="text-sm" render={<Link href={run.parent.url} />}>{run.parent.text}</TextLink>
                )}

                <Spacer />

                <Button size="sm" variant="outline" icon="pencil-square" nativeButton={false} render={<Link href={urls.workflow} />}>{__('runs.show.open_workflow')}</Button>
                {canCancel && (
                    <Button size="sm" variant="danger" icon="stop" onClick={cancel} data-test="cancel-run-button">{__('runs.show.cancel_run')}</Button>
                )}
            </div>

            {run.error ? (
                <Callout
                    variant="danger"
                    icon="exclamation-triangle"
                    className="m-3"
                    heading={run.error.message}
                    actions={offersRerun && rerunProblem === null && (
                        <Button size="sm" variant="outline" icon="arrow-path" onClick={rerun} data-test="rerun-button">{__('runs.show.rerun_from_failed_step')}</Button>
                    )}
                >
                    {run.error.at && <CalloutText>{run.error.at}</CalloutText>}
                    {offersRerun && rerunProblem === null && run.realValuesUntil && (
                        <CalloutText className="text-xs" data-test="rerun-until">{__('runs.show.rerun_until', { time: run.realValuesUntil })}</CalloutText>
                    )}
                    {offersRerun && rerunProblem !== null && (
                        <CalloutText className="text-xs" data-test="rerun-problem">{rerunProblem}</CalloutText>
                    )}
                </Callout>
            ) : run.cancelledBy && (
                <Callout icon="stop" className="m-3" heading={run.cancelledBy} />
            )}

            <div className="flex min-h-0 flex-1">
                {/* Canvas */}
                <div ref={canvasRef} className="relative min-w-0 flex-1 overflow-hidden">
                    <ReactFlow
                        nodes={nodes}
                        edges={edges}
                        nodeTypes={nodeTypes}
                        edgeTypes={edgeTypes}
                        onNodesChange={onNodesChange}
                        onNodeClick={(_event, node) => node.type === 'wag' && selectNode(node.id)}
                        onPaneClick={() => selected && select(null)}
                        nodesDraggable={false}
                        nodesConnectable={false}
                        edgesReconnectable={false}
                        deleteKeyCode={null}
                        elementsSelectable={interactive}
                        panOnDrag={interactive}
                        zoomOnScroll={interactive}
                        zoomOnPinch={interactive}
                        zoomOnDoubleClick={interactive}
                        fitView
                        fitViewOptions={FIT_VIEW}
                        proOptions={{ hideAttribution: true }}
                    >
                        <Dots />
                    </ReactFlow>
                    <CanvasControls interactive={interactive} onToggleInteractive={() => setInteractive((value) => !value)} target={canvasRef} />
                </div>

                {/* Steps and step detail */}
                <aside className="w-[28rem] shrink-0 overflow-y-auto border-s border-zinc-200 bg-white p-4 dark:border-zinc-700 dark:bg-zinc-900" data-test="run-inspector">
                    {selected ? (
                        <StepDetail step={selected} onSelect={select} />
                    ) : (
                        <>
                            <Heading className="mb-3">{__('runs.show.steps')}</Heading>

                            {triggerInput && (
                                <details className="mb-4">
                                    <summary className="cursor-pointer text-sm text-zinc-500">{__('runs.show.trigger_input')}</summary>
                                    <div className="mt-2">
                                        <JsonViewer json={triggerInput.json} label={__('runs.show.trigger_input')} maxHeight={240} />
                                    </div>
                                    <RunFiles files={triggerInput.files} />
                                </details>
                            )}

                            {variables.length > 0 && (
                                <details className="mb-4" open data-test="run-variables">
                                    <summary className="cursor-pointer text-sm text-zinc-500">{__('runs.show.variables')}</summary>
                                    <dl className="mt-2 divide-y divide-zinc-200 rounded-lg border border-zinc-200 dark:divide-zinc-700 dark:border-zinc-700">
                                        {variables.map((variable) => (
                                            <div key={variable.name} className="px-3 py-2">
                                                <dt className="flex items-baseline gap-2">
                                                    <span className="truncate font-mono text-sm">{variable.name}</span>
                                                    <span className="shrink-0 text-xs text-zinc-500 dark:text-zinc-400">{variable.type}</span>
                                                </dt>
                                                <dd><pre className="mt-1 max-h-32 overflow-auto font-mono text-xs break-words whitespace-pre-wrap">{variable.value === '' ? __('runs.show.empty_value') : variable.value}</pre></dd>
                                            </div>
                                        ))}
                                    </dl>
                                </details>
                            )}

                            <div className="divide-y divide-zinc-200 rounded-lg border border-zinc-200 dark:divide-zinc-700 dark:border-zinc-700">
                                {steps.length ? steps.map((step) => (
                                    <button
                                        type="button"
                                        key={step.id}
                                        onClick={() => select(step.id)}
                                        data-test="step-row"
                                        className="flex w-full items-center gap-2 px-3 py-2 text-start text-sm hover:bg-zinc-50 dark:hover:bg-zinc-800"
                                    >
                                        <span className="min-w-0 flex-1">
                                            <span className="block truncate font-medium">{step.name}</span>
                                            <span className="block truncate text-xs text-zinc-500">{step.details}</span>
                                        </span>
                                        <Badge size="sm" variant={step.statusColor}>{step.statusLabel}</Badge>
                                    </button>
                                )) : (
                                    <div className="p-6 text-center text-sm text-zinc-500">{emptySteps}</div>
                                )}
                            </div>

                            {notRun && (
                                <>
                                    <Heading className="mt-6 mb-1">{notRun.heading}</Heading>
                                    <Text className="text-sm" data-test="not-run">{notRun.names}</Text>
                                </>
                            )}

                            {run.output !== null && (
                                <>
                                    <Heading className="mt-6 mb-1">{__('runs.show.run_output')}</Heading>
                                    <JsonViewer json={run.output} label={__('runs.show.run_output')} maxHeight={240} />
                                </>
                            )}
                        </>
                    )}
                </aside>
            </div>
        </div>
    );
}

/** The selected step: its status, iterations and attempts, who it's waiting on, and its error, input and output. */
function StepDetail({ step, onSelect }: { step: SelectedStep; onSelect: (stepId: number | null) => void }) {
    const __ = useTrans();
    const [written, setWritten] = useState(false);
    const position = step.iterations.findIndex((iteration) => iteration.current);

    useEffect(() => setWritten(false), [step.id]);

    return (
        <>
            <div className="mb-4 flex items-start justify-between gap-2">
                <div className="min-w-0">
                    <Heading className="truncate">{step.name}</Heading>
                    <Text className="text-xs">{step.details}</Text>
                </div>
                <Button size="sm" variant="ghost" icon="x-mark" onClick={() => onSelect(null)} aria-label={__('runs.show.back_to_all_steps')} />
            </div>

            {step.iterations.length > 1 && (
                <div className="mb-3 flex items-center gap-1" data-test="iteration-switcher">
                    <Button
                        size="sm"
                        variant="ghost"
                        icon="chevron-left"
                        disabled={position === 0}
                        onClick={() => onSelect(step.iterations[Math.max(0, position - 1)].stepId)}
                        aria-label={__('runs.show.previous_iteration')}
                        data-test="previous-iteration"
                    />
                    <Select size="sm" value={String(step.id)} onChange={(event) => onSelect(Number(event.target.value))} className="min-w-0 flex-1" data-test="iteration-select">
                        {step.iterations.map((iteration) => (
                            <SelectOption key={iteration.stepId} value={String(iteration.stepId)}>{iteration.label}</SelectOption>
                        ))}
                    </Select>
                    <Button
                        size="sm"
                        variant="ghost"
                        icon="chevron-right"
                        disabled={position === step.iterations.length - 1}
                        onClick={() => onSelect(step.iterations[Math.min(step.iterations.length - 1, position + 1)].stepId)}
                        aria-label={__('runs.show.next_iteration')}
                        data-test="next-iteration"
                    />
                </div>
            )}

            {step.attempts.length > 1 && (
                <div className="mb-3 flex flex-wrap items-center gap-1" data-test="attempt-switcher">
                    <Text className="me-1 text-xs">{__('runs.show.attempts')}</Text>
                    {step.attempts.map((attempt) => (
                        <Button key={attempt.id} size="xs" variant={attempt.id === step.id ? 'primary' : 'ghost'} onClick={() => onSelect(attempt.id)}>{attempt.attempt}</Button>
                    ))}
                </div>
            )}

            <div className="mb-4 flex flex-wrap items-center gap-2 text-sm">
                <Badge size="sm" variant={step.statusColor}>{step.statusLabel}</Badge>
                {step.timing && <Text className="text-xs">{step.timing}</Text>}
                {step.waiting && <Text className="text-xs">{step.waiting}</Text>}
            </div>

            {step.assignments.map((assignment) => (
                <Callout key={assignment.id} icon="user" className="mb-2 last-of-type:mb-4" heading={assignment.heading}>
                    <CalloutText>{assignment.text}</CalloutText>
                </Callout>
            ))}

            {step.delegated && (
                <dl className="mb-4 grid grid-cols-2 gap-3 rounded-lg border border-zinc-200 bg-zinc-50 p-3 text-sm dark:border-zinc-700 dark:bg-zinc-800/50" data-test="step-delegated-access">
                    <div>
                        <dt className="text-xs text-zinc-500 dark:text-zinc-400">{__('common.authentication')}</dt>
                        <dd className="font-medium">{step.delegated.label}</dd>
                    </div>
                    <div>
                        <dt className="text-xs text-zinc-500 dark:text-zinc-400">{__('delegated_access.run.acted_as')}</dt>
                        <dd className="font-medium">
                            {step.delegated.actsAs ? (
                                <>{step.delegated.actsAs.name} <span className="font-normal text-zinc-500 dark:text-zinc-400">· {step.delegated.actsAs.email}</span></>
                            ) : __('delegated_access.run.nobody')}
                        </dd>
                    </div>
                    {step.delegated.tokenFrom && (
                        <div className="col-span-2">
                            <dt className="text-xs text-zinc-500 dark:text-zinc-400">{__('delegated_access.run.token_from')}</dt>
                            <dd>{step.delegated.tokenFrom}</dd>
                        </div>
                    )}
                </dl>
            )}

            {step.children.map((child) => (
                <TextLink key={child.id} className="mb-4 block text-sm" render={<Link href={child.url} />}>{child.text}</TextLink>
            ))}

            {step.error !== null && (
                <>
                    <Heading className="mt-4 mb-1">{__('common.error')}</Heading>
                    <pre className="max-h-80 overflow-auto rounded-lg bg-zinc-50 p-3 text-xs break-words whitespace-pre-wrap text-red-600 dark:bg-zinc-800 dark:text-red-400" data-test="step-error">{step.error}</pre>
                    <RunFiles files={step.errorFiles} />
                </>
            )}

            {step.input && (
                <>
                    <div>
                        <div className="mt-4 mb-1 flex items-center justify-between gap-3">
                            <Heading>{__('common.input')}</Heading>
                            <Field variant="inline">
                                <Checkbox checked={written} onCheckedChange={setWritten} disabled={step.input.settings === null} data-test="step-input-toggle" />
                                <Label className="text-xs font-normal text-zinc-500 dark:text-zinc-400">{__('runs.show.show_placeholders')}</Label>
                            </Field>
                        </div>
                        {written && step.input.settings !== null
                            ? <JsonViewer key="settings" json={step.input.settings} label={__('common.input')} test="step-settings" />
                            : <JsonViewer key="input" json={step.input.json} label={__('common.input')} test="step-input" />}
                    </div>
                    <RunFiles files={step.input.files} />
                </>
            )}

            {step.output && (
                <>
                    <Heading className="mt-4 mb-1">{__('common.output')}</Heading>
                    <JsonViewer json={step.output.json} label={__('common.output')} test="step-output" />
                    <RunFiles files={step.output.files} />
                </>
            )}
        </>
    );
}

/** The canvas's dots: 2px across at any zoom, as WireFlow drew them (React Flow scales them with the zoom). */
function Dots() {
    const { zoom } = useViewport();

    return <Background variant={BackgroundVariant.Dots} gap={20} size={2 / zoom} />;
}

/** The canvas's nodes with how each one's step went: its status pill, and its card's border. */
function withStatuses(nodes: Node[], statuses: Props['statuses']): Node[] {
    return nodes.map((node) => {
        const status = statuses[node.id];

        return node.type === 'note' || !status ? node : {
            ...node,
            data: { ...node.data, ...status },
            style: statusBorders[status.status] ? { borderColor: statusBorders[status.status] } : undefined,
        };
    });
}

/**
 * The canvas controls as WireFlow drew them in the corner: zoom in and out,
 * fit the view, lock panning and zooming, and full screen.
 */
function CanvasControls({ interactive, onToggleInteractive, target }: { interactive: boolean; onToggleInteractive: () => void; target: React.RefObject<HTMLDivElement | null> }) {
    const __ = useTrans();
    const flow = useReactFlow();
    const [fullscreen, setFullscreen] = useState(false);

    useEffect(() => {
        const onChange = () => setFullscreen(document.fullscreenElement === target.current);

        document.addEventListener('fullscreenchange', onChange);

        return () => document.removeEventListener('fullscreenchange', onChange);
    }, [target]);

    const toggleFullscreen = () => {
        if (document.fullscreenElement) {
            void document.exitFullscreen();
        } else {
            void target.current?.requestFullscreen();
        }
    };

    const button = 'flex size-7 cursor-pointer items-center justify-center first:rounded-t-md last:rounded-b-md border border-zinc-200 bg-white text-zinc-700 transition-colors hover:bg-zinc-100 dark:border-zinc-700 dark:bg-zinc-800 dark:text-zinc-300 dark:hover:bg-zinc-700';
    const svg = { 'aria-hidden': true, width: 16, height: 16, viewBox: '0 0 24 24', fill: 'none', stroke: 'currentColor', strokeWidth: 2, strokeLinecap: 'round', strokeLinejoin: 'round' } as const;

    return (
        <div className="absolute bottom-3 left-3 z-10 flex flex-col gap-px" role="toolbar" aria-label={__('runs.show.canvas_controls')}>
            <button type="button" className={button} onClick={() => flow.zoomIn()} title={__('runs.show.zoom_in')} aria-label={__('runs.show.zoom_in')}>
                <svg {...svg}><line x1="12" y1="5" x2="12" y2="19" /><line x1="5" y1="12" x2="19" y2="12" /></svg>
            </button>
            <button type="button" className={button} onClick={() => flow.zoomOut()} title={__('runs.show.zoom_out')} aria-label={__('runs.show.zoom_out')}>
                <svg {...svg}><line x1="5" y1="12" x2="19" y2="12" /></svg>
            </button>
            <button type="button" className={button} onClick={() => flow.fitView(FIT_VIEW)} title={__('runs.show.fit_view')} aria-label={__('runs.show.fit_view')}>
                <svg {...svg}><polyline points="15 3 21 3 21 9" /><polyline points="9 21 3 21 3 15" /><line x1="21" y1="3" x2="14" y2="10" /><line x1="3" y1="21" x2="10" y2="14" /></svg>
            </button>
            <button type="button" className={button} onClick={onToggleInteractive} title={__('runs.show.toggle_interactivity')} aria-label={__('runs.show.toggle_interactivity')}>
                <svg {...svg}><rect x="3" y="11" width="18" height="11" rx="2" ry="2" /><path d={interactive ? 'M7 11V7a5 5 0 0 1 9.9-1' : 'M7 11V7a5 5 0 0 1 10 0v4'} /></svg>
            </button>
            <button type="button" className={button} onClick={toggleFullscreen} title={__('runs.show.full_screen')} aria-label={__('runs.show.full_screen')}>
                {fullscreen
                    ? <svg {...svg}><path d="M9 3v6H3" /><path d="M15 3v6h6" /><path d="M9 21v-6H3" /><path d="M15 21v-6h6" /></svg>
                    : <svg {...svg}><path d="M3 9V3h6" /><path d="M21 9V3h-6" /><path d="M3 15v6h6" /><path d="M21 15v6h-6" /></svg>}
            </button>
        </div>
    );
}

/** Download links for the files in a run's value (a step's input or output, or the trigger input). */
function RunFiles({ files }: { files: RunFile[] }) {
    if (files.length === 0) {
        return null;
    }

    return (
        <ul className="mt-2 space-y-1 text-sm" data-test="run-files">
            {files.map((file) => (
                <li key={file.id} className="flex items-center gap-2">
                    <Icon name="paper-clip" variant="micro" className="text-zinc-400" />
                    <TextLink href={file.url}>{file.name}</TextLink>
                    <span className="text-xs text-zinc-500">{file.details}</span>
                </li>
            ))}
        </ul>
    );
}

/**
 * A connection into a step that is queued, running or waiting: the usual
 * curve, with a dot travelling along it (WireFlow's animated: 'dot').
 */
function DotEdge({ id, sourceX, sourceY, targetX, targetY, sourcePosition, targetPosition, label, labelStyle, labelShowBg, labelBgStyle, labelBgPadding, labelBgBorderRadius, style, markerEnd, markerStart, interactionWidth }: EdgeProps) {
    const [path, labelX, labelY] = getBezierPath({ sourceX, sourceY, sourcePosition, targetX, targetY, targetPosition });

    return (
        <>
            <BaseEdge
                id={id}
                path={path}
                labelX={labelX}
                labelY={labelY}
                label={label}
                labelStyle={labelStyle}
                labelShowBg={labelShowBg}
                labelBgStyle={labelBgStyle}
                labelBgPadding={labelBgPadding}
                labelBgBorderRadius={labelBgBorderRadius}
                style={style}
                markerEnd={markerEnd}
                markerStart={markerStart}
                interactionWidth={interactionWidth}
            />
            <circle r={4} fill="var(--color-accent)" data-test="edge-dot">
                <animateMotion dur="1.2s" repeatCount="indefinite" path={path} />
            </circle>
        </>
    );
}
