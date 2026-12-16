import { useEffect, useRef, useState } from 'react';
import { JsonViewer } from '@/components/code';
import { Badge, BadgeClose } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Callout, CalloutText } from '@/components/ui/callout';
import { Checkbox } from '@/components/ui/checkbox';
import { Dialog, DialogClose, DialogContent, DialogTitle } from '@/components/ui/dialog';
import { FieldError } from '@/components/ui/field';
import { Heading } from '@/components/ui/heading';
import { Input } from '@/components/ui/input';
import { Select, SelectOption } from '@/components/ui/select';
import { Separator } from '@/components/ui/separator';
import { Tabs, TabsPanel } from '@/components/ui/tabs';
import { Text } from '@/components/ui/text';
import { Textarea } from '@/components/ui/textarea';
import { useTrans } from '@/lib/i18n';
import { nodePath, useEditor } from './context';
import type { Inspector, NodeInspector as NodeInspectorProps, Panel, TriggerUrl } from './types';
import { WorkflowField } from './workflow-field';

const TYPING = 600;

/**
 * The panel's values as the person edits them: what the server last sent,
 * with what the person changed since laid over it until the server has it.
 * Each change saves after a pause in typing, or at once.
 */
function usePanel(inspector: Inspector) {
    const editor = useEditor();
    const [panel, setPanel] = useState<Panel>(inspector);
    const pending = useRef(new Map<string, unknown>());
    const timers = useRef(new Map<string, ReturnType<typeof setTimeout>>());
    const node = useRef(inspector.node);

    useEffect(() => {
        if (node.current !== inspector.node) {
            node.current = inspector.node;
            pending.current.clear();
            timers.current.forEach(clearTimeout);
            timers.current.clear();
        }

        let next: Panel = { ...inspector, form: { ...inspector.form }, retry: { ...inspector.retry } };

        pending.current.forEach((value, path) => {
            next = withValue(next, path, value);
        });
        setPanel(next);
    }, [inspector]);

    const change = (path: string, value: unknown, delay = 0) => {
        const nodeId = inspector.node;

        pending.current.set(path, value);
        setPanel((current) => withValue(current, path, value));
        clearTimeout(timers.current.get(path));
        timers.current.set(path, setTimeout(() => {
            timers.current.delete(path);
            editor.send('put', nodePath(nodeId), payloadFor(path, value), {
                onFinish: () => {
                    if (pending.current.get(path) === value) {
                        pending.current.delete(path);
                    }
                },
            });
        }, delay));
    };

    return { panel, change };
}

/** "form.url", "nodeName" or "retry.max_retries" set on the panel. */
function withValue(panel: Panel, path: string, value: unknown): Panel {
    const [head, key] = path.split(/\.(.*)/s);

    if (head === 'form' && key !== undefined) {
        return { ...panel, form: { ...panel.form, [key]: value } };
    }

    if (head === 'retry' && key !== undefined) {
        return { ...panel, retry: { ...panel.retry, [key]: value } };
    }

    return { ...panel, [head]: value };
}

function payloadFor(path: string, value: unknown): Record<string, unknown> {
    const [head, key] = path.split(/\.(.*)/s);

    return key === undefined ? { [head]: value } : { [head]: { [key]: value } };
}

/**
 * The settings panel for the selected node: a sticky note's text and
 * colour, or a step's name, ID, settings, behaviour, outputs and masking.
 */
export function NodeInspector({ inspector }: { inspector: Inspector }) {
    const __ = useTrans();
    const editor = useEditor();

    if (inspector.kind === 'unknown') {
        return (
            <>
                <Callout variant="danger" icon="exclamation-triangle" className="mt-8">{__('workflows.edit.this_node_s_type_is')}</Callout>
                {editor.can.edit && (
                    <Button className="mt-3" variant="outline" size="sm" icon="trash" onClick={() => editor.confirmNodeDelete(1).then((ok) => ok && editor.removeNodes([inspector.node]))}>
                        {__('workflows.edit.delete_node')}
                    </Button>
                )}
            </>
        );
    }

    return inspector.kind === 'note' ? <NoteInspector inspector={inspector} /> : <StepInspector inspector={inspector} />;
}

function NoteInspector({ inspector }: { inspector: Extract<Inspector, { kind: 'note' }> }) {
    const __ = useTrans();
    const editor = useEditor();
    const { panel, change } = usePanel(inspector);
    const presets = inspector.colors.map(([color]) => color);
    const color = String(panel.form.color ?? '');
    const preset = presets.includes(color) ? color : 'custom';
    const disabled = !editor.can.edit;

    return (
        <>
            <div className="mb-4 flex items-start justify-between gap-2 pe-8" data-test="note-inspector">
                <div>
                    <Heading>{inspector.label}</Heading>
                    <Text className="text-xs">{inspector.description}</Text>
                </div>
            </div>
            <fieldset className="min-w-0 space-y-4" disabled={disabled}>
                <Textarea value={String(panel.form.text ?? '')} onChange={(event) => change('form.text', event.target.value, TYPING)} label={__('nodes.note.text')} description={__('nodes.note.markdown_works')} rows={8} data-test="note-text" />
                <div className="space-y-2">
                    <Select
                        label={__('nodes.note.color')}
                        value={preset}
                        onChange={(event) => change('form.color', event.target.value === 'custom' ? (presets.includes(color) ? '#fde68a' : color) : event.target.value)}
                        data-test="note-color"
                    >
                        {inspector.colors.map(([value, label]) => <SelectOption key={value} value={value}>{label}</SelectOption>)}
                        <SelectOption value="custom">{__('nodes.note.custom')}</SelectOption>
                    </Select>
                    {preset === 'custom' && (
                        <div className="flex items-center gap-2">
                            <input
                                type="color"
                                className="h-10 w-12 shrink-0 cursor-pointer rounded-lg border border-zinc-200 bg-transparent p-1 dark:border-white/10"
                                value={/^#[0-9a-f]{6}$/i.test(color) ? color : '#fde68a'}
                                onChange={(event) => change('form.color', event.target.value, 300)}
                                aria-label={__('nodes.note.color')}
                            />
                            <NoteHex value={color} onChange={(next) => change('form.color', next)} />
                        </div>
                    )}
                </div>
                <Select value={String(panel.form.opacity ?? '')} onChange={(event) => change('form.opacity', event.target.value)} label={__('nodes.note.opacity')} data-test="note-opacity">
                    {inspector.opacities.map(([value, label]) => <SelectOption key={value} value={value}>{label}</SelectOption>)}
                </Select>
            </fieldset>
        </>
    );
}

/** The hex code of a custom note colour, saved when it is left. */
function NoteHex({ value, onChange }: { value: string; onChange: (value: string) => void }) {
    const __ = useTrans();
    const [text, setText] = useState(value);

    useEffect(() => setText(value), [value]);

    return <Input inputClassName="font-mono" value={text} onChange={(event) => setText(event.target.value)} onBlur={() => text.trim() !== value && onChange(text.trim())} aria-label={__('nodes.note.hex_code')} placeholder="#fde68a" data-test="note-hex" />;
}

function StepInspector({ inspector }: { inspector: NodeInspectorProps }) {
    const __ = useTrans();
    const editor = useEditor();
    const { panel, change } = usePanel(inspector);
    const [tab, setTab] = useState('settings');
    const disabled = !editor.can.edit;
    const masking = inspector.masking;
    const labels: Record<string, string> = {
        settings: __('common.settings'),
        behavior: __('workflows.edit.behavior'),
        outputs: __('workflows.edit.outputs'),
        masking: (masking?.count ?? 0) > 0 ? __('workflows.edit.masking.tab_with_count', { count: masking!.count }) : __('workflows.edit.masking.tab'),
    };
    const shownTab = inspector.tabs.includes(tab) ? tab : inspector.tabs[0];

    return (
        <>
            <div className="mb-4 flex items-start justify-between gap-2 pe-8">
                <div>
                    <Heading data-test="inspector-heading">{inspector.heading}</Heading>
                    <Text className="text-xs">{inspector.description}</Text>
                </div>
            </div>

            {editor.connectionResult && (
                <Callout
                    className="mb-4"
                    variant={editor.connectionResult.variant}
                    icon={editor.connectionResult.variant === 'danger' ? 'exclamation-triangle' : 'check-circle'}
                    heading={editor.connectionResult.text}
                    data-test="connection-result"
                />
            )}

            <fieldset className="min-w-0 space-y-4" disabled={disabled}>
                <Input value={panel.nodeName} onChange={(event) => change('nodeName', event.target.value, TYPING)} label={__('common.name')} error={editor.errors.nodeName} />
                {inspector.kind === 'trigger' ? (
                    <Text className="text-xs" data-test="trigger-reference">
                        {__('workflows.edit.reference_its_data_as')} <code className="rounded bg-zinc-100 px-1 dark:bg-zinc-800">trigger</code>
                    </Text>
                ) : (
                    <NodeId node={inspector.node} />
                )}
            </fieldset>

            {inspector.trigger && <TriggerAddress trigger={inspector.trigger} />}

            {inspector.problems.length > 0 && (
                <Callout className="mt-4" variant="danger" icon="exclamation-triangle" data-test="node-problems">
                    <CalloutText>
                        <ul className="list-disc ps-4">
                            {inspector.problems.map((problem) => <li key={problem}>{problem}</li>)}
                        </ul>
                    </CalloutText>
                </Callout>
            )}

            <div className="mt-4">
                <Tabs
                    key={`${inspector.node}-${inspector.tabs.join('-')}`}
                    tabs={Object.fromEntries(inspector.tabs.map((name) => [name, labels[name]]))}
                    value={shownTab}
                    onValueChange={setTab}
                    label={__('workflows.edit.node_settings')}
                    data-test="inspector-tabs"
                >
                    {inspector.tabs.includes('settings') && (
                        <TabsPanel name="settings" data-test="inspector-panel-settings">
                            <fieldset className="min-w-0 space-y-4" disabled={disabled}>
                                {inspector.fields.map((field) => (
                                    <div key={`${inspector.node}-${field.name}`}>
                                        <WorkflowField field={field} value={panel.form[field.name]} onChange={(value, delay) => change(`form.${field.name}`, value, delay)} node={inspector.node} disabled={disabled} />
                                    </div>
                                ))}
                            </fieldset>
                            {inspector.canCheck && editor.can.edit && <CheckNow inspector={inspector} form={panel.form} />}
                        </TabsPanel>
                    )}

                    {inspector.tabs.includes('behavior') && (
                        <TabsPanel name="behavior" data-test="inspector-panel-behavior">
                            <fieldset className="min-w-0 space-y-4" disabled={disabled}>
                                {inspector.kind === 'action' && (
                                    <>
                                        <Checkbox checked={panel.retryEnabled} onCheckedChange={(checked) => change('retryEnabled', checked)} label={__('workflows.edit.retry_on_failure')} data-test="retry-toggle" />
                                        {panel.retryEnabled && (
                                            <>
                                                <div className="grid grid-cols-2 gap-3" data-test="retry-settings">
                                                    <Input type="number" min={1} max={25} value={String(panel.retry.max_retries ?? '')} onChange={(event) => change('retry.max_retries', event.target.value, TYPING)} label={__('workflows.edit.retries')} error={editor.errors['retry.max_retries']} />
                                                    <Input type="number" min={0} value={String(panel.retry.backoff_seconds ?? '')} onChange={(event) => change('retry.backoff_seconds', event.target.value, TYPING)} label={__('workflows.edit.backoff_s')} error={editor.errors['retry.backoff_seconds']} />
                                                </div>
                                                <Text className="text-xs">{__('workflows.edit.each_retry_waits_twice_as')}</Text>
                                            </>
                                        )}
                                    </>
                                )}
                                {inspector.hasErrorPort && (
                                    <Checkbox checked={panel.errorPath} onCheckedChange={(checked) => change('errorPath', checked)} label={__('workflows.edit.add_an_on_error_output')} description={__('workflows.edit.add_an_on_error_output_help')} data-test="error-path-checkbox" />
                                )}
                                {inspector.canWaitForAll && (
                                    <Checkbox checked={panel.waitForAll} onCheckedChange={(checked) => change('waitForAll', checked)} label={__('workflows.edit.wait_for_all_incoming_branches')} description={__('workflows.edit.wait_for_all_incoming_branches_help')} data-test="wait-for-all-checkbox" />
                                )}
                            </fieldset>
                        </TabsPanel>
                    )}

                    <TabsPanel name="outputs" data-test="inspector-panel-outputs">
                        <ul className="space-y-1 text-xs" data-test="node-outputs">
                            {inspector.outputs.length > 0
                                ? inspector.outputs.map((output) => (
                                    <li key={output.name} className="wrap-anywhere"><code>{output.name}</code> <span className="text-zinc-500">· {output.type} · {output.label}</span></li>
                                ))
                                : <li className="text-zinc-500">{__('workflows.edit.this_node_has_no_outputs')}</li>}
                        </ul>
                    </TabsPanel>

                    {masking && (
                        <TabsPanel name="masking" data-test="inspector-panel-masking">
                            <MaskingPanel node={inspector.node} masking={masking} />
                        </TabsPanel>
                    )}
                </Tabs>
            </div>
        </>
    );
}

/** "Reference its output as nodes.x.output", and changing the ID. */
function NodeId({ node }: { node: string }) {
    const __ = useTrans();
    const editor = useEditor();
    const [editing, setEditing] = useState(false);
    const [newId, setNewId] = useState(node);

    useEffect(() => {
        setEditing(false);
        setNewId(node);
    }, [node]);

    if (editing) {
        return (
            <form
                className="space-y-2"
                data-test="node-id-form"
                onSubmit={(event) => {
                    event.preventDefault();
                    editor.send('patch', nodePath(node, 'id'), { newNodeId: newId });
                }}
            >
                <Input
                    inputClassName="font-mono"
                    value={newId}
                    onChange={(event) => setNewId(event.target.value)}
                    onKeyDown={(event) => event.key === 'Escape' && setEditing(false)}
                    label={__('workflows.edit.node_id')}
                    maxLength={64}
                    autoFocus
                    error={editor.errors.newNodeId}
                    data-test="node-id-input"
                />
                <div className="flex justify-end gap-2">
                    <Button size="sm" variant="ghost" onClick={() => setEditing(false)}>{__('common.cancel')}</Button>
                    <Button size="sm" variant="primary" type="submit" data-test="node-id-save">{__('common.save')}</Button>
                </div>
            </form>
        );
    }

    return (
        <div className="flex items-center gap-1">
            <Text className="min-w-0 text-xs">
                {__('workflows.edit.reference_its_output_as')} <code className="rounded bg-zinc-100 px-1 break-all dark:bg-zinc-800">nodes.{node}.output</code>
            </Text>
            {editor.can.edit && (
                <Button size="xs" variant="subtle" icon="pencil-square" onClick={() => { setNewId(node); setEditing(true); }} tooltip={__('workflows.edit.change_id')} aria-label={__('workflows.edit.change_id')} data-test="node-id-edit" />
            )}
        </div>
    );
}

/** Where the published trigger listens, outside the fieldset so viewers can still copy its URL, or how its events are arriving. */
function TriggerAddress({ trigger }: { trigger: TriggerUrl }) {
    const __ = useTrans();
    const [connecting, setConnecting] = useState(false);

    if (trigger.kind === 'event') {
        return (
            <div className="mt-4" data-test="event-trigger-status">
                <Text className={trigger.error ? 'text-xs text-red-600 dark:text-red-400' : 'text-xs'}>{trigger.text}</Text>
            </div>
        );
    }

    if (trigger.kind === 'url') {
        return (
            <div className="mt-4" data-test="trigger-url">
                <Input size="sm" inputClassName="font-mono" label={trigger.label} value={trigger.url} readOnly copyable />
            </div>
        );
    }

    return (
        <div className={trigger.kind === 'pending' ? 'mt-4' : 'mt-4 space-y-2'} data-test="trigger-url">
            {trigger.kind === 'mcp_off' && <Text className="text-xs">{__('workflows.edit.mcp_servers_are_turned_off')}</Text>}
            {trigger.kind === 'pending' && <Text className="text-xs">{__('workflows.edit.gets_its_url_when_published')}</Text>}
            {trigger.kind === 'mcp' && (
                <>
                    <Input size="sm" inputClassName="font-mono" label={__('common.server_url')} value={trigger.url} readOnly copyable description={__('workflows.edit.mcp_server_url_help')} />
                    <Button size="sm" variant="outline" icon="link" onClick={() => setConnecting(true)} data-test="connect-mcp-client">{__('workflows.edit.connect_a_client')}</Button>
                    <Dialog open={connecting} onOpenChange={setConnecting}>
                        <DialogContent className="md:w-xl">
                            <div className="space-y-6">
                                <div>
                                    <DialogTitle render={<Heading size="lg" />}>{__('workflows.edit.connect_a_client_to', { name: trigger.serverName })}</DialogTitle>
                                    <Text className="mt-2">{__('workflows.edit.connect_a_client_help')}</Text>
                                </div>
                                <Textarea className="font-mono text-xs" rows={2} readOnly label={__('workflows.edit.from_a_terminal')} value={trigger.command} />
                                <Textarea className="font-mono text-xs" rows={8} readOnly label={__('workflows.edit.in_a_config_file')} value={trigger.config} />
                                <div className="flex justify-end">
                                    <DialogClose render={<Button variant="primary" />}>{__('common.done')}</DialogClose>
                                </div>
                            </div>
                        </DialogContent>
                    </Dialog>
                </>
            )}
        </div>
    );
}

/** Check now: what a check of the trigger would find with these settings. */
function CheckNow({ inspector, form }: { inspector: NodeInspectorProps; form: Record<string, unknown> }) {
    const __ = useTrans();
    const editor = useEditor();
    const result = editor.triggerCheck?.node === inspector.node ? editor.triggerCheck.result : null;

    const check = () => {
        editor.setChecking(true);
        editor.send('post', nodePath(inspector.node, 'check'), { form }, { onFinish: () => editor.setChecking(false) });
    };

    return (
        <>
            <Separator className="my-4" />
            <div className="flex items-center justify-between gap-2">
                <Heading>{__('workflows.edit.what_a_check_finds')}</Heading>
                <Button size="sm" variant="outline" icon="arrow-path" onClick={check} disabled={editor.checking} data-test="check-now">{__('common.check_now')}</Button>
            </div>
            <Text className="mt-1 text-xs">{__('workflows.edit.check_now_help')}</Text>
            {editor.checking && <div className="mt-2"><Text className="text-xs">{__('workflows.edit.checking')}</Text></div>}
            {result && !editor.checking && (
                <div data-test="check-result">
                    {'error' in result ? (
                        <Callout className="mt-3" variant="danger" icon="exclamation-triangle" heading={result.error} data-test="check-error" />
                    ) : (
                        <>
                            <Text className="mt-3 text-xs" data-test="check-summary">{__.choice('workflows.edit.check_found_items', result.total, { count: result.total.toLocaleString() })}</Text>
                            {result.warning && <Callout className="mt-2" variant="warning" icon="exclamation-triangle" heading={result.warning} data-test="check-warning" />}
                            {result.events.map((event, index) => {
                                const json = JSON.stringify(event, null, 4);

                                return (
                                    <div key={index} className="mt-3">
                                        <div className="flex items-center justify-between gap-2">
                                            <Text className="text-xs">{index === 0 ? __('workflows.edit.newest_item_as_trigger') : __('workflows.edit.item_n_as_trigger', { n: index + 1 })}</Text>
                                            {inspector.checkFillsTestSample && (
                                                <Button size="xs" variant="subtle" icon="beaker" onClick={() => editor.setTestPayload(json)} data-test="use-as-test-sample">{__('workflows.edit.use_as_test_sample')}</Button>
                                            )}
                                        </div>
                                        <div className="mt-1">
                                            <JsonViewer json={json} label={__('workflows.edit.item_n_as_trigger', { n: index + 1 })} test="check-item" maxHeight={240} />
                                        </div>
                                    </div>
                                );
                            })}
                        </>
                    )}
                </div>
            )}
        </>
    );
}

/** What was masked in the last run, and the node's Always mask and Never mask lists. */
function MaskingPanel({ node, masking }: { node: string; masking: NonNullable<NodeInspectorProps['masking']> }) {
    const __ = useTrans();
    const editor = useEditor();
    const disabled = !editor.can.edit;
    const lists = [['always', __('workflows.edit.masking.always_mask')], ['never', __('workflows.edit.masking.never_mask')]] as const;

    return (
        <fieldset className="min-w-0 space-y-6" disabled={disabled}>
            <Text className="text-xs">{__('workflows.edit.masking.explainer')}</Text>

            <div className="space-y-2" data-test="masked-last-run">
                <Heading>{__('workflows.edit.masking.masked_in_the_last_run')}</Heading>
                {masking.rows.length === 0 ? (
                    <Text className="text-xs">{masking.ran ? __('workflows.edit.masking.nothing_masked') : __('workflows.edit.masking.no_run_yet')}</Text>
                ) : (
                    <ul className="divide-y divide-zinc-200 rounded-lg border border-zinc-200 dark:divide-zinc-700 dark:border-zinc-700">
                        {masking.rows.map((row, index) => (
                            <li key={row.path} className="flex items-center justify-between gap-2 px-3 py-2">
                                <div className="min-w-0">
                                    <code className="text-xs break-all">{row.path}</code>
                                    <Text className="text-xs">{row.never ? __('workflows.edit.masking.turned_off_by_never_mask') : row.reason}</Text>
                                </div>
                                {row.can_unmask && !row.never && editor.can.edit && (
                                    <Button size="xs" variant="ghost" onClick={() => editor.send('post', nodePath(node, 'dont-mask'), { index })} data-test="dont-mask">{__('workflows.edit.masking.dont_mask')}</Button>
                                )}
                            </li>
                        ))}
                    </ul>
                )}
            </div>

            {lists.map(([list, heading]) => <MaskList key={list} node={node} list={list} heading={heading} paths={masking[list]} />)}
        </fieldset>
    );
}

function MaskList({ node, list, heading, paths }: { node: string; list: 'always' | 'never'; heading: string; paths: string[] }) {
    const __ = useTrans();
    const editor = useEditor();
    const [path, setPath] = useState('');

    useEffect(() => {
        if (editor.maskPathAdded === list) {
            setPath('');
        }
    }, [editor.maskPathAdded, list]);

    const add = () => editor.send('post', nodePath(node, 'masking'), { list, path });
    const error = editor.errors[`newMaskPath.${list}`];

    return (
        <div className="space-y-2" data-test={`mask-${list}`}>
            <Heading>{heading}</Heading>
            {paths.length > 0 && (
                <div className="flex flex-wrap gap-1.5">
                    {paths.map((current, index) => (
                        <Badge key={current} size="sm" className="h-auto max-w-full font-mono">
                            <span className="min-w-0 text-start break-all whitespace-normal">{current}</span>
                            {editor.can.edit && (
                                <BadgeClose onClick={() => editor.send('delete', nodePath(node, 'masking'), { list, index })} aria-label={__('workflows.edit.masking.remove_path', { path: current })} />
                            )}
                        </Badge>
                    ))}
                </div>
            )}
            {editor.can.edit && (
                <>
                    <div className="flex items-start gap-2">
                        <Input
                            inputClassName="font-mono"
                            value={path}
                            onChange={(event) => setPath(event.target.value)}
                            onKeyDown={(event) => {
                                if (event.key === 'Enter') {
                                    event.preventDefault();
                                    add();
                                }
                            }}
                            placeholder={list === 'always' ? 'body.items[*].key' : 'body.next_page_token'}
                            aria-label={heading}
                            invalid={!!error}
                            data-test={`mask-${list}-input`}
                        />
                        <Button variant="outline" onClick={add} data-test={`mask-${list}-add`}>{__('common.add')}</Button>
                    </div>
                    {error && <FieldError>{error}</FieldError>}
                </>
            )}
            <Text className="text-xs">{__(`workflows.edit.masking.${list}_help`)}</Text>
        </div>
    );
}
