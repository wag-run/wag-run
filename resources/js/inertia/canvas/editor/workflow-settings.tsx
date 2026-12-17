import { usePage } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import { TemplateEditor } from '@/components/code';
import { useConfirm } from '@/components/confirm';
import { Button } from '@/components/ui/button';
import { Callout, CalloutText } from '@/components/ui/callout';
import { Dialog, DialogClose, DialogContent, DialogTitle } from '@/components/ui/dialog';
import { Heading } from '@/components/ui/heading';
import { Input } from '@/components/ui/input';
import { Select, SelectOption } from '@/components/ui/select';
import { Separator } from '@/components/ui/separator';
import { Switch } from '@/components/ui/switch';
import { Text } from '@/components/ui/text';
import { Textarea } from '@/components/ui/textarea';
import { useTrans } from '@/lib/i18n';
import { useEditor } from './context';
import type { EditorFlash, EditorProps } from './types';

type Values = EditorProps['settings']['values'];

/**
 * The workflow's own settings, shown while no node is selected, and its
 * variables.
 */
export function WorkflowSettings({ reloadToken }: { reloadToken: number }) {
    const __ = useTrans();
    const editor = useEditor();
    const [values, setValues] = useState<Values>(editor.settings.values);
    const [saving, setSaving] = useState(false);
    const disabled = !editor.can.edit;
    const set = <K extends keyof Values>(key: K, value: Values[K]) => setValues((current) => ({ ...current, [key]: value }));

    // The saved settings, when the panel opens and after reloading them.
    useEffect(() => setValues(editor.settings.values), [reloadToken]); // eslint-disable-line react-hooks/exhaustive-deps

    const save = (event: React.FormEvent) => {
        event.preventDefault();
        setSaving(true);
        editor.send('put', 'settings', { ...values }, { onFinish: () => setSaving(false) });
    };

    return (
        <>
            <Heading className="pe-8">{__('workflows.edit.workflow_settings')}</Heading>
            <Text className="mb-4 text-xs">{__('workflows.edit.select_a_node_to_configure')}</Text>
            <form onSubmit={save} className="space-y-4">
                <fieldset className="min-w-0 space-y-4" disabled={disabled}>
                    <Switch checked={values.enabled} onCheckedChange={(checked) => set('enabled', checked)} label={__('common.enabled')} description={__('workflows.edit.enabled_help')} disabled={!editor.can.publish} data-test="workflow-enabled" />
                    <Input value={values.name} onChange={(event) => set('name', event.target.value)} label={__('common.name')} required error={editor.errors.name} />
                    <Textarea value={values.description} onChange={(event) => set('description', event.target.value)} label={__('common.description')} rows={2} error={editor.errors.description} />
                    <Select value={values.concurrency} onChange={(event) => set('concurrency', event.target.value)} label={__('workflows.edit.concurrent_runs')} error={editor.errors.concurrency}>
                        {editor.settings.concurrencyOptions.map(([value, label]) => <SelectOption key={value} value={value}>{label}</SelectOption>)}
                    </Select>
                    <Switch checked={values.customRetention} onCheckedChange={(checked) => set('customRetention', checked)} label={__('workflows.edit.override_log_retention')} />
                    {values.customRetention && (
                        <Input type="number" min={1} value={String(values.retentionDays ?? '')} onChange={(event) => set('retentionDays', event.target.value)} label={__('workflows.edit.keep_run_logs_for_days')} error={editor.errors.retentionDays} />
                    )}
                    <Switch checked={values.customRunLimit} onCheckedChange={(checked) => set('customRunLimit', checked)} label={__('workflows.edit.override_run_limit')} />
                    {values.customRunLimit && (
                        <Input
                            type="number"
                            min={1}
                            max={10000}
                            value={String(values.maxRunsPerMinute ?? '')}
                            onChange={(event) => set('maxRunsPerMinute', event.target.value)}
                            label={__('common.maximum_runs_per_minute')}
                            description={__('workflows.edit.runs_past_it_are_queued')}
                            error={editor.errors.maxRunsPerMinute}
                            data-test="max-runs-per-minute"
                        />
                    )}
                    {editor.can.edit && <Button type="submit" size="sm" variant="primary" loading={saving}>{__('common.save_settings')}</Button>}
                </fieldset>
            </form>

            <Separator className="my-4" />
            <Variables />
        </>
    );
}

function Variables() {
    const __ = useTrans();
    const editor = useEditor();
    const confirm = useConfirm();
    const [editing, setEditing] = useState<{ name: string | null } | null>(null);
    const { list, problems } = editor.variables;

    const remove = async (name: string) => {
        const ok = await confirm({ title: __('workflows.edit.delete_variable'), message: __('workflows.edit.delete_variable_message', { name }), confirm: __('common.delete'), danger: true });

        if (ok) {
            editor.send('delete', `variables/${encodeURIComponent(name)}`);
        }
    };

    return (
        <div data-test="workflow-variables">
            <div className="flex items-center justify-between gap-2">
                <Heading>{__('workflows.edit.variables')}</Heading>
                {editor.can.edit && <Button size="xs" variant="subtle" icon="plus" onClick={() => setEditing({ name: null })} data-test="add-variable">{__('workflows.edit.add_variable')}</Button>}
            </div>
            <Text className="mt-1 text-xs">{__('workflows.edit.variables_help')}</Text>

            {problems.length > 0 && (
                <Callout variant="danger" icon="exclamation-triangle" className="mt-3" data-test="variable-problems">
                    <CalloutText>
                        <ul className="list-disc ps-4">
                            {problems.map((problem) => <li key={problem}>{problem}</li>)}
                        </ul>
                    </CalloutText>
                </Callout>
            )}

            {list.length > 0 && (
                <div className="mt-3 divide-y divide-zinc-200 rounded-lg border border-zinc-200 dark:divide-zinc-700 dark:border-zinc-700">
                    {list.map((variable) => (
                        <div key={variable.name} className="flex items-center gap-2 px-3 py-2" data-test="variable-row">
                            <div className="min-w-0 flex-1">
                                <div className="flex items-baseline gap-2">
                                    <span className="truncate font-mono text-sm">{variable.name}</span>
                                    <span className="shrink-0 text-xs text-zinc-500 dark:text-zinc-400">{variable.typeLabel}</span>
                                </div>
                                {variable.value !== '' && <div className="truncate font-mono text-xs text-zinc-500 dark:text-zinc-400" title={variable.title}>{variable.short}</div>}
                            </div>
                            {editor.can.edit && (
                                <>
                                    <Button size="xs" variant="ghost" icon="pencil-square" onClick={() => setEditing({ name: variable.name })} aria-label={__('common.edit')} data-test="edit-variable" />
                                    <Button size="xs" variant="ghost" icon="trash" onClick={() => remove(variable.name)} aria-label={__('common.delete')} data-test="delete-variable" />
                                </>
                            )}
                        </div>
                    ))}
                </div>
            )}

            <VariableDialog editing={editing} onClose={() => setEditing(null)} />
        </div>
    );
}

function VariableDialog({ editing, onClose }: { editing: { name: string | null } | null; onClose: () => void }) {
    const __ = useTrans();
    const editor = useEditor();
    const { flash } = usePage() as unknown as { flash?: EditorFlash };
    const [form, setForm] = useState({ name: '', type: 'string', value: '' });
    const adding = editing?.name === null;

    useEffect(() => {
        if (!editing) {
            return;
        }

        const variable = editor.variables.list.find((candidate) => candidate.name === editing.name);

        setForm(variable ? { name: variable.name, type: variable.type, value: variable.value } : { name: '', type: 'string', value: '' });
    }, [editing]); // eslint-disable-line react-hooks/exhaustive-deps

    useEffect(() => {
        if (flash?.variableSaved) {
            onClose();
        }
    }, [flash]); // eslint-disable-line react-hooks/exhaustive-deps

    const save = (event: React.FormEvent) => {
        event.preventDefault();
        editor.send(adding ? 'post' : 'put', adding ? 'variables' : `variables/${encodeURIComponent(editing?.name ?? '')}`, { variableForm: form });
    };

    return (
        <Dialog open={editing !== null} onOpenChange={(open) => !open && onClose()}>
            <DialogContent className="md:w-lg">
                <form onSubmit={save} className="space-y-6">
                    <DialogTitle render={<Heading size="lg" />}>{adding ? __('workflows.edit.add_variable') : __('workflows.edit.edit_variable')}</DialogTitle>
                    <Input
                        value={form.name}
                        onChange={(event) => setForm({ ...form, name: event.target.value })}
                        label={__('common.name')}
                        inputClassName="font-mono"
                        placeholder="attempts"
                        disabled={!adding}
                        description={adding ? __('workflows.edit.variable_name_help') : __('workflows.edit.variable_name_fixed')}
                        error={editor.errors['variableForm.name']}
                    />
                    <Select value={form.type} onChange={(event) => setForm({ ...form, type: event.target.value })} label={__('common.type')} error={editor.errors['variableForm.type']}>
                        {editor.variables.types.map(([value, label]) => <SelectOption key={value} value={value}>{label}</SelectOption>)}
                    </Select>
                    <div data-test="starting-value-field">
                        <TemplateEditor
                            value={form.value}
                            onChange={(value) => setForm((current) => ({ ...current, value }))}
                            rows={3}
                            picker={editor.variables.picker}
                            functions={editor.functions}
                            label={__('workflows.edit.starting_value')}
                            description={__('workflows.edit.starting_value_help')}
                            onPreview={editor.previewStartingValue(form.name, form.type)}
                            json={['object', 'array'].includes(form.type)}
                            error={editor.errors['variableForm.value']}
                        />
                    </div>
                    <div className="flex justify-end gap-2">
                        <DialogClose render={<Button variant="ghost" />}>{__('common.cancel')}</DialogClose>
                        <Button type="submit" variant="primary" data-test="save-variable">{__('common.save')}</Button>
                    </div>
                </form>
            </DialogContent>
        </Dialog>
    );
}
