import { useState } from 'react';
import { JsonEditor, TemplateEditor } from '@/components/code';
import type { PickerGroup } from '@/components/code/types';
import { Icon } from '@/components/icon';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Checkbox, CheckboxGroup } from '@/components/ui/checkbox';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { Description, Field, Label } from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { Select, SelectOption } from '@/components/ui/select';
import { Switch } from '@/components/ui/switch';
import { Text } from '@/components/ui/text';
import { Textarea } from '@/components/ui/textarea';
import { useTrans } from '@/lib/i18n';
import { nodePath, useEditor } from './context';
import type { InspectorField, SubField } from './types';

type Row = Record<string, unknown>;

/** Change a value: right away (0), or after the person stops typing for a moment. */
export type OnFieldChange = (value: unknown, delay?: number) => void;

const TYPING = 600;

const CRON_PRESETS: Array<[string, string]> = [
    ['*/15 * * * *', 'nodes.cron.preset_every_15_minutes'],
    ['0 * * * *', 'nodes.cron.preset_every_hour'],
    ['0 9 * * *', 'nodes.cron.preset_every_day_at_9'],
    ['0 9 * * 1-5', 'nodes.cron.preset_weekdays_at_9'],
    ['0 9 * * 1', 'nodes.cron.preset_mondays_at_9'],
    ['0 0 1 * *', 'nodes.cron.preset_first_of_the_month'],
];

/**
 * One field of a node's settings, drawn for its type, as
 * partials/workflow-field drew it.
 */
export function WorkflowField({ field, value, onChange, node, disabled }: { field: InspectorField; value: unknown; onChange: OnFieldChange; node: string; disabled: boolean }) {
    const __ = useTrans();
    const editor = useEditor();
    const picker: PickerGroup[] = field.eachItem && editor.inspector && 'itemPicker' in editor.inspector ? editor.inspector.itemPicker : (editor.inspector && 'picker' in editor.inspector ? editor.inspector.picker : []);
    const preview = editor.previewField(node, field.eachItem);
    const text = value === null || value === undefined ? '' : String(value);
    const choose = <SelectOption value="">{__('common.choose')}</SelectOption>;

    switch (field.type) {
        case 'boolean':
            return <Switch checked={Boolean(value)} onCheckedChange={(checked) => onChange(checked)} label={field.label} description={field.description ?? undefined} disabled={disabled} />;

        case 'select':
            return (
                <Select value={text} onChange={(event) => onChange(event.target.value)} label={field.label} description={field.description ?? undefined} disabled={disabled}>
                    {field.options?.map(([option, label]) => <SelectOption key={option} value={option}>{label}</SelectOption>)}
                </Select>
            );

        case 'variable':
        case 'store_entry':
            return (
                <Select value={text} onChange={(event) => onChange(event.target.value)} label={field.label} description={field.description ?? undefined} disabled={disabled} data-test={field.type === 'variable' ? 'variable-field' : 'store-entry-field'}>
                    {choose}
                    {field.options?.map(([option, label]) => <SelectOption key={option} value={option}>{label}</SelectOption>)}
                </Select>
            );

        case 'credential':
        case 'secret':
        case 'workflow':
        case 'user':
            return (
                <>
                    <Select value={text} onChange={(event) => onChange(event.target.value)} label={field.label} description={field.description ?? undefined} disabled={disabled}>
                        {choose}
                        {field.options?.map(([option, label]) => <SelectOption key={option} value={option}>{label}</SelectOption>)}
                    </Select>
                    {field.account?.state === 'not_set_up' && <Text className="mt-2 text-xs" data-test="oauth-not-set-up">{field.account.text}</Text>}
                    {field.account?.state === 'connect' && (
                        <Button className="mt-2" variant="outline" size="sm" icon="link" disabled={disabled} onClick={() => editor.send('post', nodePath(node, 'connect-account'), { field: field.name })} data-test="connect-account">
                            {field.account.text}
                        </Button>
                    )}
                    {(field.account?.state === 'ask_admin' || field.account?.state === 'add_first') && <Text className="mt-2 text-xs">{field.account.text}</Text>}
                </>
            );

        case 'cron':
            return <CronField field={field} value={text} onChange={onChange} disabled={disabled} />;

        case 'ai_model':
            return <AiModelField field={field} value={text} onChange={onChange} node={node} disabled={disabled} />;

        case 'mcp_tool':
            return <McpToolField field={field} value={text} onChange={onChange} node={node} disabled={disabled} />;

        case 'timezone':
            return (
                <Select value={text} onChange={(event) => onChange(event.target.value)} label={field.label} description={field.description ?? undefined} disabled={disabled} data-test="timezone-field">
                    {field.timezones?.map((group, index) => group.label === null
                        ? group.zones.map(([zone, place]) => <SelectOption key={zone} value={zone}>{place}</SelectOption>)
                        : (
                            <optgroup key={group.label ?? index} label={group.label}>
                                {group.zones.map(([zone, place]) => <SelectOption key={zone} value={zone}>{place}</SelectOption>)}
                            </optgroup>
                        ))}
                </Select>
            );

        case 'users':
            return (
                <CheckboxGroup value={Array.isArray(value) ? value.map(String) : []} onValueChange={(chosen) => onChange(chosen)} label={field.label} description={field.description ?? undefined} disabled={disabled}>
                    <div className="max-h-48 space-y-2 overflow-y-auto rounded-lg border border-zinc-200 p-3 dark:border-zinc-700">
                        {field.options?.length
                            ? field.options.map(([option, label]) => <Checkbox key={option} value={option} label={label} />)
                            : <Text className="text-xs">{__('workflows.editor.no_people_to_choose')}</Text>}
                    </div>
                </CheckboxGroup>
            );

        case 'key_value':
            return <KeyValueField field={field} rows={rowsOf(value)} onChange={onChange} node={node} picker={picker} disabled={disabled} preview={preview} />;

        case 'list':
        case 'schema':
            return <ListField field={field} rows={rowsOf(value)} onChange={onChange} node={node} picker={picker} disabled={disabled} />;
    }

    if (field.json) {
        return (
            <JsonEditor
                value={text}
                onChange={(next) => onChange(next, TYPING)}
                label={field.label}
                description={field.help ?? undefined}
                picker={field.pickable ? picker : null}
                functions={editor.functions}
                onPreview={field.pickable ? preview : undefined}
                disabled={disabled}
            />
        );
    }

    if (field.pickable) {
        return (
            <TemplateEditor
                value={text}
                onChange={(next) => onChange(next, TYPING)}
                single={field.type !== 'textarea'}
                label={field.label}
                description={field.help ?? undefined}
                picker={picker}
                functions={editor.functions}
                onPreview={preview}
                disabled={disabled}
            />
        );
    }

    if (field.type === 'textarea') {
        return <Textarea rows={4} value={text} onChange={(event) => onChange(event.target.value, TYPING)} label={field.label} description={field.help ?? undefined} disabled={disabled} />;
    }

    return <Input type={field.type === 'number' ? 'number' : 'text'} value={text} onChange={(event) => onChange(event.target.value, TYPING)} label={field.label} description={field.help ?? undefined} disabled={disabled} />;
}

function rowsOf(value: unknown): Row[] {
    return Array.isArray(value) ? (value as Row[]) : value && typeof value === 'object' ? Object.values(value as Record<string, Row>) : [];
}

function CronField({ field, value, onChange, disabled }: { field: InspectorField; value: string; onChange: OnFieldChange; disabled: boolean }) {
    const __ = useTrans();
    const cron = field.cron;

    return (
        <div className="space-y-2" data-test="cron-field">
            <Input inputClassName="font-mono" value={value} onChange={(event) => onChange(event.target.value, 400)} label={field.label} description={field.description ?? undefined} placeholder="0 9 * * 1-5" disabled={disabled} />
            <DropdownMenu>
                <DropdownMenuTrigger render={<Button size="xs" variant="subtle" icon="clock" disabled={disabled} data-test="cron-presets" />}>{__('nodes.cron.presets')}</DropdownMenuTrigger>
                <DropdownMenuContent align="start">
                    {CRON_PRESETS.map(([expression, label]) => (
                        <DropdownMenuItem key={expression} data-cron={expression} onClick={() => onChange(expression)}>
                            <span>{__(label)}</span>
                            <span className="ms-auto ps-3 font-mono text-[10px] text-zinc-400">{expression}</span>
                        </DropdownMenuItem>
                    ))}
                </DropdownMenuContent>
            </DropdownMenu>
            {cron && cron.expression !== '' && (
                <div className="rounded-lg border border-zinc-200 bg-zinc-50 p-3 text-xs dark:border-zinc-700 dark:bg-zinc-800/50" data-test="cron-preview">
                    {!cron.valid ? (
                        <p className="text-red-600 dark:text-red-400">{__('nodes.cron.not_a_valid_cron_expression')}</p>
                    ) : (
                        <>
                            {cron.description && <p className="font-medium text-zinc-800 dark:text-zinc-100" data-test="cron-description">{cron.description}</p>}
                            {!cron.knownTimezone ? (
                                <p className="text-red-600 dark:text-red-400">{__('nodes.cron.unknown_time_zone', { timezone: cron.timezone })}</p>
                            ) : cron.nextRuns.length === 0 ? (
                                <p className="text-red-600 dark:text-red-400">{__('nodes.cron.this_schedule_never_runs')}</p>
                            ) : (
                                <>
                                    <p className={cron.description ? 'mt-2 text-zinc-500' : 'text-zinc-500'}>{__('nodes.cron.next_runs_in_timezone', { timezone: cron.timezone })}</p>
                                    <ul className="mt-1 space-y-0.5 font-mono text-zinc-600 dark:text-zinc-300">
                                        {cron.nextRuns.map((run) => <li key={run}>{run}</li>)}
                                    </ul>
                                </>
                            )}
                        </>
                    )}
                </div>
            )}
        </div>
    );
}

/** A searchable menu of the models a provider key can use. */
function AiModelField({ field, value, onChange, node, disabled }: { field: InspectorField; value: string; onChange: OnFieldChange; node: string; disabled: boolean }) {
    const __ = useTrans();
    const editor = useEditor();
    const [query, setQuery] = useState('');
    const [loading, setLoading] = useState(false);
    const loaded = editor.aiModels?.node === node ? editor.aiModels : null;
    const models = loaded?.models ?? null;
    const needle = query.trim().toLowerCase();
    const listed = models ? Object.entries(models).filter(([id, name]) => `${id} ${name}`.trim().toLowerCase().includes(needle)) : [];
    const chosen = value.trim();

    const load = () => {
        setLoading(true);
        editor.send('post', nodePath(node, 'ai-models'), { form: editor.inspector?.form ?? {} }, { onFinish: () => setLoading(false) });
    };

    return (
        <div className="space-y-2" data-test="ai-model-field">
            <Input inputClassName="font-mono" value={value} onChange={(event) => onChange(event.target.value, TYPING)} label={field.label} description={field.description ?? undefined} disabled={disabled} />
            <div className="flex flex-wrap items-center gap-2">
                <Button size="xs" variant="subtle" icon="arrow-path" onClick={load} disabled={disabled || loading} data-test="ai-load-models">
                    {models === null ? __('workflows.editor.ai_models.load_models') : __('workflows.editor.ai_models.reload_models')}
                </Button>
                {models && Object.keys(models).length > 0 && (
                    <DropdownMenu onOpenChange={(open) => open && setQuery('')}>
                        <DropdownMenuTrigger render={<Button size="xs" variant="subtle" iconTrailing="chevron-down" disabled={disabled} data-test="ai-choose-model" />}>{__('workflows.editor.ai_models.choose_a_model')}</DropdownMenuTrigger>
                        <DropdownMenuContent align="start" className="w-96 max-w-[90vw]">
                            <div className="p-1" onKeyDown={(event) => event.key.length === 1 && event.stopPropagation()}>
                                <Input size="sm" icon="magnifying-glass" value={query} onChange={(event) => setQuery(event.target.value)} clearable placeholder={__('workflows.editor.ai_models.search_models')} data-test="ai-model-search" autoFocus />
                            </div>
                            <div className="max-h-72 overflow-y-auto">
                                {listed.map(([id, name]) => (
                                    <DropdownMenuItem key={id} onClick={() => onChange(id)} data-test="ai-model-option">
                                        <span className="truncate font-mono">{id}</span>
                                        {name && <span className="ms-auto ps-3 text-xs text-zinc-500 dark:text-zinc-400">{name}</span>}
                                    </DropdownMenuItem>
                                ))}
                                {needle !== '' && listed.length === 0 && <Text className="px-2 py-1.5 text-xs">{__('workflows.editor.ai_models.no_matching_models')}</Text>}
                            </div>
                        </DropdownMenuContent>
                    </DropdownMenu>
                )}
            </div>
            {loaded?.error ? (
                <Text className="text-xs text-red-600 dark:text-red-400" data-test="ai-models-error">{loaded.error}</Text>
            ) : models && Object.keys(models).length === 0 ? (
                <Text className="text-xs">{__('workflows.editor.ai_models.no_models')}</Text>
            ) : models && chosen !== '' && !(chosen in models) ? (
                <Text className="text-xs text-amber-600 dark:text-amber-400" data-test="ai-model-not-listed">{__('workflows.editor.ai_models.not_listed')}</Text>
            ) : null}
        </div>
    );
}

/** The tools of an MCP server: load them, pick one, and read what it takes. */
function McpToolField({ field, value, onChange, node, disabled }: { field: InspectorField; value: string; onChange: OnFieldChange; node: string; disabled: boolean }) {
    const __ = useTrans();
    const editor = useEditor();
    const [loading, setLoading] = useState(false);
    const loaded = editor.mcpTools?.node === node ? editor.mcpTools : null;
    const tools = loaded?.tools ?? null;
    const chosen = tools ? tools[value.trim()] ?? null : null;

    const load = () => {
        setLoading(true);
        editor.send('post', nodePath(node, 'mcp-tools'), { form: editor.inspector?.form ?? {} }, { onFinish: () => setLoading(false) });
    };

    // Picking a tool fills in an example of its arguments, unless some are written already.
    const pick = (name: string) => {
        const form = editor.inspector?.form ?? {};
        const blank = 'arguments' in form && (form.arguments === null || String(form.arguments).trim() === '');

        editor.send('put', nodePath(node), { form: { [field.name]: name, ...(blank ? { arguments: tools?.[name]?.example ?? '' } : {}) } });
    };

    return (
        <div className="space-y-2" data-test="mcp-tool-field">
            <Input inputClassName="font-mono" value={value} onChange={(event) => onChange(event.target.value, TYPING)} label={field.label} description={field.description ?? undefined} disabled={disabled} />
            <div className="flex flex-wrap items-center gap-2">
                <Button size="xs" variant="subtle" icon="arrow-path" onClick={load} disabled={disabled || loading} data-test="mcp-load-tools">
                    {tools === null ? __('workflows.editor.mcp_tools.load_tools') : __('workflows.editor.mcp_tools.reload_tools')}
                </Button>
                {tools && Object.keys(tools).length > 0 && (
                    <DropdownMenu>
                        <DropdownMenuTrigger render={<Button size="xs" variant="subtle" iconTrailing="chevron-down" disabled={disabled} data-test="mcp-choose-tool" />}>{__('workflows.editor.mcp_tools.choose_a_tool')}</DropdownMenuTrigger>
                        <DropdownMenuContent align="start" className="max-h-80 overflow-y-auto">
                            {Object.entries(tools).map(([name, tool]) => (
                                <DropdownMenuItem key={name} onClick={() => pick(name)} data-test="mcp-tool-option">
                                    <span className="font-mono">{name}</span>
                                    {tool.title && tool.title !== name && <span className="ms-auto ps-3 text-xs text-zinc-500 dark:text-zinc-400">{tool.title}</span>}
                                </DropdownMenuItem>
                            ))}
                        </DropdownMenuContent>
                    </DropdownMenu>
                )}
            </div>
            {loaded?.error ? (
                <Text className="text-xs text-red-600 dark:text-red-400" data-test="mcp-tools-error">{loaded.error}</Text>
            ) : tools && Object.keys(tools).length === 0 ? (
                <Text className="text-xs">{__('workflows.editor.mcp_tools.no_tools')}</Text>
            ) : tools && value.trim() !== '' && !chosen ? (
                <Text className="text-xs text-amber-600 dark:text-amber-400" data-test="mcp-tool-not-listed">{__('workflows.editor.mcp_tools.not_listed')}</Text>
            ) : null}
            {chosen && (
                <div className="space-y-2 rounded-lg border border-zinc-200 bg-zinc-50 p-3 text-xs dark:border-zinc-700 dark:bg-zinc-800/50" data-test="mcp-tool-details">
                    {chosen.description && <p className="whitespace-pre-line text-zinc-700 dark:text-zinc-200">{chosen.description}</p>}
                    {chosen.parameters.length > 0 && (
                        <>
                            <p className="font-medium text-zinc-800 dark:text-zinc-100">{__('workflows.editor.mcp_tools.parameters')}</p>
                            <ul className="space-y-1">
                                {chosen.parameters.map((parameter) => (
                                    <li key={parameter.name}>
                                        <span className="font-mono text-zinc-800 dark:text-zinc-100">{parameter.name}</span>{' '}
                                        <span className="font-mono text-zinc-500 dark:text-zinc-400">{parameter.type}</span>{' '}
                                        <span className="text-zinc-500 dark:text-zinc-400">· {parameter.required ? __('workflows.editor.mcp_tools.required') : __('workflows.editor.mcp_tools.optional')}</span>
                                        {parameter.description && <span className="block text-zinc-600 dark:text-zinc-300">{parameter.description}</span>}
                                    </li>
                                ))}
                            </ul>
                        </>
                    )}
                </div>
            )}
        </div>
    );
}

type RowsProps = { field: InspectorField; rows: Row[]; onChange: OnFieldChange; node: string; picker: PickerGroup[]; disabled: boolean };

function addRow(editor: ReturnType<typeof useEditor>, node: string, path: string) {
    editor.send('post', nodePath(node, 'rows'), { field: path, form: editor.inspector?.form ?? {} });
}

function removeRow(editor: ReturnType<typeof useEditor>, node: string, path: string, index: number) {
    editor.send('delete', nodePath(node, 'rows'), { field: path, index, form: editor.inspector?.form ?? {} });
}

/** Rows of a key and a value, such as headers. */
function KeyValueField({ field, rows, onChange, node, picker, disabled, preview }: RowsProps & { preview: (text: string) => Promise<import('@/components/code/types').Preview | null> }) {
    const __ = useTrans();
    const editor = useEditor();
    const set = (index: number, key: string, next: string) => onChange(rows.map((row, at) => (at === index ? { ...row, [key]: next } : row)), TYPING);

    return (
        <Field>
            <Label>{field.label}</Label>
            {field.description && <Description>{field.description}</Description>}
            <div className="space-y-2">
                {rows.map((row, index) => (
                    <div key={index} className="flex items-start gap-2">
                        <div className="w-28 shrink-0">
                            <Input size="sm" inputClassName="font-mono" value={String(row.key ?? '')} onChange={(event) => set(index, 'key', event.target.value)} placeholder={__('workflows.editor.key')} disabled={disabled} />
                        </div>
                        <div className="min-w-0 flex-1">
                            {field.pickable ? (
                                <TemplateEditor value={String(row.value ?? '')} onChange={(next) => set(index, 'value', next)} single size="sm" picker={picker} functions={editor.functions} onPreview={preview} placeholder={__('workflows.editor.value')} disabled={disabled} />
                            ) : (
                                <Input size="sm" inputClassName="font-mono" value={String(row.value ?? '')} onChange={(event) => set(index, 'value', event.target.value)} placeholder={__('workflows.editor.value')} disabled={disabled} />
                            )}
                        </div>
                        <Button size="sm" variant="ghost" icon="x-mark" className="shrink-0" onClick={() => removeRow(editor, node, field.name, index)} aria-label={__('common.remove')} disabled={disabled} />
                    </div>
                ))}
                <Button size="sm" variant="outline" icon="plus" onClick={() => addRow(editor, node, field.name)} disabled={disabled}>{__('common.add')}</Button>
            </div>
        </Field>
    );
}

/** A list of rows, each a small form of its own, such as a form's fields or an MCP server's tools; some fold to a line. */
function ListField({ field, rows, onChange, node, picker, disabled }: RowsProps) {
    const __ = useTrans();
    const editor = useEditor();
    const fold = Boolean(field.foldRows);
    const subFields = field.fields ?? [];
    const described = field.rows ?? [];
    const set = (index: number, key: string, next: unknown, delay = TYPING) => onChange(rows.map((row, at) => (at === index ? { ...row, [key]: next } : row)), delay);
    const preview = editor.previewField(node, field.eachItem);

    return (
        <Field className={fold ? 'border-t border-zinc-200 pt-4 dark:border-zinc-700' : undefined} data-test={`list-${field.name}`}>
            <div className="flex items-center justify-between gap-2">
                <Label>
                    {field.label}
                    {fold && <Badge size="sm" className="ms-2" data-test="list-count">{described.length}</Badge>}
                </Label>
                {fold && <Button size="xs" variant="ghost" icon="plus" onClick={() => addRow(editor, node, field.name)} disabled={disabled}>{field.addLabel ?? __('common.add')}</Button>}
            </div>
            {field.description && <Description>{field.description}</Description>}
            <div className={fold ? 'space-y-2' : 'space-y-3'}>
                {rows.map((row, index) => {
                    const info = described.find((candidate) => candidate.index === index);

                    if (!row || typeof row !== 'object' || !info) {
                        return null;
                    }

                    const key = `${field.name}.${index}`;
                    const open = !fold || editor.openRows.includes(key);
                    const toggle = () => editor.toggleRow(key);

                    if (!open) {
                        return (
                            <div
                                key={index}
                                role="button"
                                tabIndex={0}
                                aria-expanded="false"
                                className="flex items-center gap-2 rounded-lg border border-zinc-200 px-3 py-2 hover:bg-zinc-50 dark:border-zinc-700 dark:hover:bg-zinc-800"
                                onClick={toggle}
                                onKeyDown={(event) => event.key === 'Enter' && toggle()}
                                data-test="folded-row"
                            >
                                <Icon name="chevron-right" variant="micro" className="size-4 shrink-0 text-zinc-400" />
                                <div className="min-w-0 flex-1">
                                    <div className="truncate text-sm font-medium">{info.title}</div>
                                    {info.summary && <div className="truncate text-xs text-zinc-500 dark:text-zinc-400">{info.summary}</div>}
                                </div>
                            </div>
                        );
                    }

                    return (
                        <div key={index} className="space-y-2 rounded-lg border border-zinc-200 p-3 dark:border-zinc-700">
                            {fold && (
                                <div role="button" tabIndex={0} aria-expanded="true" className="-m-1 flex items-center gap-2 rounded-md p-1 hover:bg-zinc-50 dark:hover:bg-zinc-800" onClick={toggle} onKeyDown={(event) => event.key === 'Enter' && toggle()} data-test="open-row">
                                    <Icon name="chevron-down" variant="micro" className="size-4 shrink-0 text-zinc-400" />
                                    <span className="min-w-0 flex-1 truncate text-sm font-medium">{info.title}</span>
                                </div>
                            )}
                            {subFields.filter((sub) => info.visible.includes(sub.name)).map((sub) => (
                                <SubFieldInput key={sub.name} sub={sub} row={row} index={index} field={field} node={node} picker={picker} disabled={disabled} set={set} preview={preview} />
                            ))}
                            <Button size="sm" variant="ghost" icon="trash" onClick={() => removeRow(editor, node, field.name, index)} disabled={disabled}>{__('common.remove')}</Button>
                        </div>
                    );
                })}
                {!fold && <Button size="sm" variant="outline" icon="plus" onClick={() => addRow(editor, node, field.name)} disabled={disabled}>{field.addLabel ?? __('common.add')}</Button>}
            </div>
        </Field>
    );
}

type SubFieldProps = {
    sub: SubField;
    row: Row;
    index: number;
    field: InspectorField;
    node: string;
    picker: PickerGroup[];
    disabled: boolean;
    set: (index: number, key: string, next: unknown, delay?: number) => void;
    preview: (text: string) => Promise<import('@/components/code/types').Preview | null>;
};

function SubFieldInput({ sub, row, index, field, node, picker, disabled, set, preview }: SubFieldProps) {
    const __ = useTrans();
    const editor = useEditor();
    const value = row[sub.name];
    const text = value === null || value === undefined ? '' : String(value);

    if (sub.type === 'key_value') {
        return field.pickable
            ? <TemplateEditor value={text} onChange={(next) => set(index, sub.name, next)} rows={2} picker={picker} functions={editor.functions} label={sub.label} description={__('workflows.editor.one_per_line_as_value')} disabled={disabled} />
            : <Textarea rows={2} className="font-mono" value={text} onChange={(event) => set(index, sub.name, event.target.value)} label={sub.label} description={__('workflows.editor.one_per_line_as_value')} disabled={disabled} />;
    }

    if (sub.type === 'boolean') {
        return <Switch checked={Boolean(value)} onCheckedChange={(checked) => set(index, sub.name, checked, 0)} label={sub.label} description={sub.description ?? undefined} disabled={disabled} />;
    }

    if (sub.type === 'select') {
        return (
            <Select size="sm" value={text} onChange={(event) => set(index, sub.name, event.target.value, 0)} label={sub.label} description={sub.description ?? undefined} disabled={disabled}>
                {sub.options.map(([option, label]) => <SelectOption key={option} value={option}>{label}</SelectOption>)}
            </Select>
        );
    }

    if (sub.type === 'textarea') {
        return <Textarea rows={3} value={text} onChange={(event) => set(index, sub.name, event.target.value)} label={sub.label} description={sub.description ?? undefined} disabled={disabled} data-test="list-sub-textarea" />;
    }

    if (sub.type === 'list') {
        return <NestedList sub={sub} rows={rowsOf(value)} path={`${field.name}.${index}.${sub.name}`} node={node} disabled={disabled} onChange={(next, delay) => set(index, sub.name, next, delay)} />;
    }

    return (
        <div data-test="list-sub-field" data-templated={field.pickable ? '' : undefined}>
            {field.pickable
                ? <TemplateEditor value={text} onChange={(next) => set(index, sub.name, next)} single size="sm" picker={picker} functions={editor.functions} onPreview={preview} label={sub.label} description={sub.description ?? undefined} disabled={disabled} />
                : <Input size="sm" value={text} onChange={(event) => set(index, sub.name, event.target.value)} label={sub.label} description={sub.description ?? undefined} disabled={disabled} />}
        </div>
    );
}

/**
 * A list inside a row, such as a tool's arguments, as compact rows: its
 * first text field, selects, and remove on one line, any other text fields
 * and switches on a second.
 */
function NestedList({ sub, rows, path, node, disabled, onChange }: { sub: SubField; rows: Row[]; path: string; node: string; disabled: boolean; onChange: OnFieldChange }) {
    const __ = useTrans();
    const editor = useEditor();
    const firstLine = sub.fields.filter((nested, at) => at === 0 || nested.type === 'select');
    const secondLine = sub.fields.filter((nested) => !firstLine.includes(nested));
    const set = (index: number, key: string, next: unknown, delay = TYPING) => onChange(rows.map((row, at) => (at === index ? { ...row, [key]: next } : row)), delay);

    return (
        <Field data-test="nested-list">
            <Label>{sub.label}</Label>
            <div className="divide-y divide-zinc-200 dark:divide-zinc-700">
                {rows.map((row, nestedIndex) => row && typeof row === 'object' && (
                    <div key={nestedIndex} className="space-y-1.5 py-2" data-test="nested-row">
                        <div className="flex items-center gap-2">
                            {firstLine.map((nested) => nested.type === 'select' ? (
                                <div key={nested.name} className="w-36 shrink-0">
                                    <Select size="sm" value={String(row[nested.name] ?? '')} onChange={(event) => set(nestedIndex, nested.name, event.target.value, 0)} aria-label={nested.label} disabled={disabled}>
                                        {nested.options.map(([option, label]) => <SelectOption key={option} value={option}>{label}</SelectOption>)}
                                    </Select>
                                </div>
                            ) : (
                                <div key={nested.name} className="min-w-0 flex-1">
                                    <Input size="sm" inputClassName="font-mono" value={String(row[nested.name] ?? '')} onChange={(event) => set(nestedIndex, nested.name, event.target.value)} aria-label={nested.label} placeholder={nested.label} disabled={disabled} />
                                </div>
                            ))}
                            <Button size="xs" variant="ghost" icon="x-mark" aria-label={__('common.remove')} onClick={() => removeRow(editor, node, path, nestedIndex)} disabled={disabled} />
                        </div>
                        {secondLine.length > 0 && (
                            <div className="flex items-center gap-3">
                                {secondLine.map((nested) => nested.type === 'boolean' ? (
                                    <Checkbox key={nested.name} checked={Boolean(row[nested.name])} onCheckedChange={(checked) => set(nestedIndex, nested.name, checked, 0)} label={nested.label} fieldClassName="shrink-0" disabled={disabled} />
                                ) : (
                                    <div key={nested.name} className="min-w-0 flex-1">
                                        <Input size="sm" value={String(row[nested.name] ?? '')} onChange={(event) => set(nestedIndex, nested.name, event.target.value)} aria-label={nested.label} placeholder={nested.label} disabled={disabled} />
                                    </div>
                                ))}
                            </div>
                        )}
                    </div>
                ))}
            </div>
            <div>
                <Button size="xs" variant="ghost" icon="plus" onClick={() => addRow(editor, node, path)} disabled={disabled} data-test="nested-list-add">{sub.addLabel ?? __('common.add')}</Button>
            </div>
        </Field>
    );
}
