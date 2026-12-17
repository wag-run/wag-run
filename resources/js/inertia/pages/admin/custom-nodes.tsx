import { Link, router, useForm, useHttp } from '@inertiajs/react';
import { useState, type FormEvent } from 'react';
import { useConfirm } from '@/components/confirm';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Callout, CalloutText } from '@/components/ui/callout';
import { Checkbox } from '@/components/ui/checkbox';
import { Dialog, DialogClose, DialogContent, DialogTitle } from '@/components/ui/dialog';
import { FieldError } from '@/components/ui/field';
import { Heading } from '@/components/ui/heading';
import { Input } from '@/components/ui/input';
import { ScrollArea } from '@/components/ui/scroll-area';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { Tabs, TabsPanel } from '@/components/ui/tabs';
import { Text } from '@/components/ui/text';
import { Tooltip, TooltipContent, TooltipTrigger } from '@/components/ui/tooltip';
import { AdminLayout } from '@/layouts/admin-layout';
import { useTrans } from '@/lib/i18n';

type Action = { key: string; method: string; path: string; label: string; status?: string };

type Trigger = { offered: boolean; list_path: string; id_path: string };

type Preview = { name: string; auth: string | null; warnings: string[]; actions: Action[] };

type Dialogue = {
    apiName: string;
    apiBaseUrl: string;
    apiActions: string[];
    apiTriggers: Record<string, Trigger>;
    preview: Preview;
};

type Import = {
    id: number;
    name: string;
    baseUrl: string;
    shown: string[];
    more: string[];
    total: number;
    actions: number;
    triggers: number;
    workflows: Array<{ id: number; name: string; url: string }>;
    edit: Dialogue;
    updateUrl: string;
    deleteUrl: string;
};

type Props = { imports: Import[]; urls: { read: string; store: string } };

type ImportForm = { importKey: string | null; apiName: string; apiBaseUrl: string; apiActions: string[]; apiTriggers: Record<string, Trigger> };

const accept = '.json,.yaml,.yml,application/json,application/yaml';

export default function AdminCustomNodes({ imports, urls }: Props) {
    const __ = useTrans();
    const confirm = useConfirm();
    const [open, setOpen] = useState(false);
    const [editing, setEditing] = useState<Import | null>(null);
    const [preview, setPreview] = useState<Preview | null>(null);
    const [fileKey, setFileKey] = useState(0);
    const form = useForm<ImportForm>({ importKey: null, apiName: '', apiBaseUrl: '', apiActions: [], apiTriggers: {} });
    const reader = useHttp<Record<string, never>, { importKey: string; preview: Preview; apiName?: string; apiBaseUrl?: string; apiActions: string[]; apiTriggers: Record<string, Trigger> }>({});
    const [readError, setReadError] = useState<string | null>(null);

    const startImport = () => {
        setEditing(null);
        setPreview(null);
        setReadError(null);
        form.setData({ importKey: null, apiName: '', apiBaseUrl: '', apiActions: [], apiTriggers: {} });
        form.clearErrors();
        setFileKey((key) => key + 1);
        setOpen(true);
    };

    const editImport = (api: Import) => {
        setEditing(api);
        setPreview(api.edit.preview);
        setReadError(null);
        form.setData({ importKey: null, apiName: api.edit.apiName, apiBaseUrl: api.edit.apiBaseUrl, apiActions: api.edit.apiActions, apiTriggers: api.edit.apiTriggers });
        form.clearErrors();
        setFileKey((key) => key + 1);
        setOpen(true);
    };

    // A file is read as soon as it's chosen.
    const readFile = async (file: File | undefined) => {
        if (! file) {
            return;
        }

        setReadError(null);
        form.clearErrors('importFile' as keyof ImportForm);
        reader.transform(() => ({
            importFile: file,
            ...(editing ? { editingImport: editing.id, apiActions: form.data.apiActions, apiTriggers: form.data.apiTriggers } : {}),
        }));

        await reader
            .post(urls.read, {
                onSuccess: (read) => {
                    setPreview(read.preview);
                    form.setData((data) => ({
                        ...data,
                        importKey: read.importKey,
                        apiName: read.apiName ?? data.apiName,
                        apiBaseUrl: read.apiBaseUrl ?? data.apiBaseUrl,
                        apiActions: read.apiActions,
                        apiTriggers: read.apiTriggers,
                    }));
                },
                onError: (errors) => setReadError((errors as Record<string, string>).importFile ?? Object.values(errors)[0] ?? null),
            })
            .catch(() => undefined);

        setFileKey((key) => key + 1);
    };

    const save = (event: FormEvent) => {
        event.preventDefault();
        form.transform((data) => ({ ...data, importKey: data.importKey ?? undefined }));

        const options = {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => setOpen(false),
            onError: (errors: Record<string, string>) => {
                // The file waited too long in the cache: a new import starts again from the file.
                if (errors.importFile && ! editing) {
                    setPreview(null);
                    setReadError(errors.importFile);
                }
            },
        };

        if (editing) {
            form.put(editing.updateUrl, options);
        } else {
            form.post(urls.store, options);
        }
    };

    const remove = async (api: Import) => {
        if (
            await confirm({
                title: __('admin.custom_nodes.delete_api', { name: api.name }),
                message: api.workflows.length === 0 ? __('admin.custom_nodes.delete_api_unused') : __.choice('admin.custom_nodes.delete_api_used', api.workflows.length, { count: api.workflows.length }),
                confirm: __('common.delete'),
            })
        ) {
            router.delete(api.deleteUrl, { preserveScroll: true });
        }
    };

    const errors = form.errors as Record<string, string>;
    const triggerKeys = Object.keys(form.data.apiTriggers);
    const importTabs = ['actions', ...(triggerKeys.length ? ['triggers'] : []), ...(editing ? ['file'] : [])];
    const tabLabels: Record<string, string> = { actions: __('common.actions'), triggers: __('common.triggers'), file: __('admin.custom_nodes.openapi_file') };
    const hasTriggerError = Object.keys(errors).some((key) => key === 'apiTriggers' || key.startsWith('apiTriggers.'));
    const invalidTab = hasTriggerError ? 'triggers' : editing && (errors.importFile || readError) ? 'file' : null;
    const fileError = readError ?? errors.importFile;

    const setTrigger = (key: string, change: Partial<Trigger>) => form.setData('apiTriggers', { ...form.data.apiTriggers, [key]: { ...form.data.apiTriggers[key], ...change } });

    const fileInput = (label: string) => (
        <div className="space-y-2">
            <Input key={fileKey} type="file" accept={accept} label={label} error={fileError ?? undefined} onChange={(event) => readFile(event.target.files?.[0])} data-test="import-file" />
            {reader.processing && <Text className="text-xs">{__('admin.custom_nodes.reading_file')}</Text>}
        </div>
    );

    return (
        <AdminLayout
            heading={__('admin.custom_nodes.imported_apis')}
            subheading={__('admin.custom_nodes.imported_apis_help')}
            actions={
                <Button variant="primary" icon="arrow-up-tray" onClick={startImport} data-test="import-api">
                    {__('admin.custom_nodes.import_an_api')}
                </Button>
            }
        >
            <div className="space-y-4" data-test="imported-apis">
                <Table>
                    <TableHeader>
                        <TableRow>
                            <TableHead>{__('admin.custom_nodes.api')}</TableHead>
                            <TableHead>{__('admin.custom_nodes.offered_as_nodes')}</TableHead>
                            <TableHead>{__('common.used_by')}</TableHead>
                            <TableHead />
                        </TableRow>
                    </TableHeader>
                    <TableBody>
                        {imports.length ? (
                            imports.map((api) => (
                                <TableRow key={`import-${api.id}`} data-test={`imported-api-${api.id}`}>
                                    <TableCell>
                                        <div className="font-medium text-zinc-800 dark:text-white">{api.name}</div>
                                        <div className="font-mono text-xs text-zinc-500 dark:text-zinc-400">{api.baseUrl}</div>
                                    </TableCell>
                                    <TableCell>
                                        <div className="flex max-w-sm flex-wrap items-center gap-1.5">
                                            {api.shown.length ? (
                                                api.shown.map((label) => (
                                                    <Badge key={label} size="sm">
                                                        {label}
                                                    </Badge>
                                                ))
                                            ) : (
                                                <Text className="text-xs">{__('admin.custom_nodes.no_actions_offered')}</Text>
                                            )}
                                            {api.more.length > 0 && (
                                                <Tooltip>
                                                    <TooltipTrigger
                                                        render={
                                                            <button type="button" className="cursor-default text-xs text-zinc-500 underline decoration-dotted underline-offset-2 dark:text-zinc-400">
                                                                {__('admin.custom_nodes.and_more', { count: api.more.length })}
                                                            </button>
                                                        }
                                                    />
                                                    <TooltipContent className="max-w-xs">
                                                        <ul className="space-y-0.5">
                                                            {api.more.map((label) => (
                                                                <li key={label}>{label}</li>
                                                            ))}
                                                        </ul>
                                                    </TooltipContent>
                                                </Tooltip>
                                            )}
                                        </div>
                                        <Text className="mt-1 text-xs">
                                            {__('admin.custom_nodes.offered_of', { offered: api.actions, total: api.total })}
                                            {api.triggers > 0 && <> · {__.choice('admin.custom_nodes.trigger_count', api.triggers, { count: api.triggers })}</>}
                                        </Text>
                                    </TableCell>
                                    <TableCell>
                                        {api.workflows.length === 0 ? (
                                            <Badge size="sm" variant="zinc">
                                                {__('common.unused')}
                                            </Badge>
                                        ) : (
                                            <Tooltip>
                                                <TooltipTrigger
                                                    render={
                                                        <Badge render={<button type="button" />} size="sm" variant="blue" icon="share">
                                                            {__.choice('admin.custom_nodes.workflow_count', api.workflows.length, { count: api.workflows.length })}
                                                        </Badge>
                                                    }
                                                />
                                                <TooltipContent className="max-w-xs">
                                                    <ul className="space-y-0.5">
                                                        {api.workflows.map((workflow) => (
                                                            <li key={`import-usage-${api.id}-${workflow.id}`}>
                                                                <Link href={workflow.url} className="wrap-anywhere hover:underline">
                                                                    {workflow.name}
                                                                </Link>
                                                            </li>
                                                        ))}
                                                    </ul>
                                                </TooltipContent>
                                            </Tooltip>
                                        )}
                                    </TableCell>
                                    <TableCell align="end">
                                        <Button size="sm" variant="ghost" icon="pencil-square" onClick={() => editImport(api)} aria-label={__('common.edit')} data-test="edit-import" />{' '}
                                        <Button size="sm" variant="ghost" icon="trash" onClick={() => remove(api)} aria-label={__('common.delete')} data-test="delete-import" />
                                    </TableCell>
                                </TableRow>
                            ))
                        ) : (
                            <TableRow>
                                <TableCell colSpan={4} className="text-center text-zinc-500">
                                    {__('admin.custom_nodes.no_imported_apis')}
                                </TableCell>
                            </TableRow>
                        )}
                    </TableBody>
                </Table>
            </div>

            <Dialog open={open} onOpenChange={setOpen}>
                <DialogContent className="md:w-xl" data-test="import-api-modal">
                    {preview === null ? (
                        <div className="space-y-6">
                            <div>
                                <DialogTitle render={<Heading size="lg" />}>{__('admin.custom_nodes.import_an_api')}</DialogTitle>
                                <Text className="mt-1">{__('admin.custom_nodes.import_help')}</Text>
                            </div>
                            {fileInput(__('admin.custom_nodes.openapi_file'))}
                            <div className="flex justify-end gap-2">
                                <DialogClose render={<Button variant="ghost" />}>{__('common.cancel')}</DialogClose>
                            </div>
                        </div>
                    ) : (
                        <form onSubmit={save} className="space-y-6">
                            <DialogTitle render={<Heading size="lg" className="pe-8" />}>{editing ? __('admin.custom_nodes.edit_api', { name: preview.name }) : __('admin.custom_nodes.import_an_api')}</DialogTitle>
                            {editing && form.data.importKey !== null && (
                                <Callout icon="information-circle" data-test="newer-file-read">
                                    <CalloutText>{__('admin.custom_nodes.newer_file_read')}</CalloutText>
                                </Callout>
                            )}

                            {preview.warnings.length > 0 && (
                                <Callout variant="warning" icon="exclamation-triangle" data-test="import-warnings">
                                    <CalloutText>
                                        <ul className="list-disc space-y-0.5 ps-4">
                                            {preview.warnings.map((warning) => (
                                                <li key={warning}>{warning}</li>
                                            ))}
                                        </ul>
                                    </CalloutText>
                                </Callout>
                            )}

                            <Input value={form.data.apiName} onChange={(event) => form.setData('apiName', event.target.value)} label={__('common.name')} error={errors.apiName} required />
                            <Input
                                value={form.data.apiBaseUrl}
                                onChange={(event) => form.setData('apiBaseUrl', event.target.value)}
                                type="url"
                                className="font-mono"
                                label={__('common.base_url')}
                                description={__('admin.custom_nodes.base_url_help')}
                                error={errors.apiBaseUrl}
                                required
                            />
                            <div>
                                <Heading>{__('admin.custom_nodes.signs_in_with')}</Heading>
                                <Text className="text-sm">{preview.auth ?? __('admin.custom_nodes.no_sign_in')}</Text>
                            </div>

                            {/* Actions, triggers, and the API's file are tabs; a tab with a problem opens when the dialog is sent */}
                            <Tabs
                                key={`import-tabs-${editing?.id ?? 'new'}-${form.data.importKey ?? 'saved'}`}
                                tabs={Object.fromEntries(importTabs.map((name) => [name, tabLabels[name]]))}
                                invalid={invalidTab ? [invalidTab] : []}
                                label={__('admin.custom_nodes.import_tabs')}
                                data-test="import-tabs"
                            >
                                <TabsPanel name="actions" className="space-y-2" data-test="import-panel-actions">
                                    <div className="flex items-end justify-between gap-2">
                                        <div>
                                            {importTabs.length === 1 && <Heading>{__('common.actions')}</Heading>}
                                            <Text className="text-xs">{__('admin.custom_nodes.actions_help')}</Text>
                                        </div>
                                        <div className="flex gap-1">
                                            <Button type="button" size="xs" variant="subtle" onClick={() => form.setData('apiActions', preview.actions.map((action) => action.key))}>
                                                {__('admin.custom_nodes.select_all')}
                                            </Button>
                                            <Button type="button" size="xs" variant="subtle" onClick={() => form.setData('apiActions', [])}>
                                                {__('admin.custom_nodes.select_none')}
                                            </Button>
                                        </div>
                                    </div>
                                    <ScrollArea className="max-h-72 rounded-lg border border-zinc-200 dark:border-zinc-700" contentClassName="space-y-1 p-2" data-test="import-actions">
                                        {preview.actions.map((action) => (
                                            <label key={`action-${action.key}`} className="flex cursor-pointer items-start gap-3 rounded-md px-2 py-1.5 hover:bg-zinc-50 dark:hover:bg-zinc-800">
                                                <Checkbox
                                                    checked={form.data.apiActions.includes(action.key)}
                                                    onCheckedChange={(checked) =>
                                                        form.setData('apiActions', checked ? [...form.data.apiActions, action.key] : form.data.apiActions.filter((key) => key !== action.key))
                                                    }
                                                    className="mt-0.5"
                                                />
                                                <span className="min-w-0">
                                                    <span className="flex flex-wrap items-center gap-1.5 text-sm text-zinc-800 dark:text-white">
                                                        {action.label}
                                                        {action.status === 'new' ? (
                                                            <Badge size="sm" data-test="action-new">
                                                                {__('admin.custom_nodes.action_new')}
                                                            </Badge>
                                                        ) : action.status === 'removed' ? (
                                                            <Tooltip>
                                                                <TooltipTrigger
                                                                    render={
                                                                        <Badge size="sm" variant="amber" data-test="action-removed">
                                                                            {__('admin.custom_nodes.action_removed')}
                                                                        </Badge>
                                                                    }
                                                                />
                                                                <TooltipContent>{__('admin.custom_nodes.action_removed_help')}</TooltipContent>
                                                            </Tooltip>
                                                        ) : null}
                                                    </span>
                                                    <span className="block truncate font-mono text-xs text-zinc-500 dark:text-zinc-400">
                                                        {action.method} {action.path}
                                                    </span>
                                                </span>
                                            </label>
                                        ))}
                                    </ScrollArea>
                                    <FieldError message={errors.apiActions ?? Object.entries(errors).find(([key]) => key.startsWith('apiActions.'))?.[1]} />
                                </TabsPanel>

                                {triggerKeys.length > 0 && (
                                    <TabsPanel name="triggers" className="space-y-2" data-test="import-panel-triggers">
                                        <Text className="text-xs">{__('admin.custom_nodes.triggers_help')}</Text>
                                        <ScrollArea className="max-h-72 rounded-lg border border-zinc-200 dark:border-zinc-700" contentClassName="space-y-1 p-2" data-test="import-triggers">
                                            {preview.actions
                                                .filter((action) => triggerKeys.includes(action.key))
                                                .map((action) => {
                                                    const trigger = form.data.apiTriggers[action.key];

                                                    return (
                                                        <div key={`trigger-${action.key}`} className="rounded-md px-2 py-1.5">
                                                            <label className="flex cursor-pointer items-start gap-3">
                                                                <Checkbox checked={trigger.offered} onCheckedChange={(checked) => setTrigger(action.key, { offered: checked })} className="mt-0.5" data-test={`trigger-${action.key}`} />
                                                                <span className="min-w-0">
                                                                    <span className="block text-sm text-zinc-800 dark:text-white">{__('imports.trigger.label', { action: action.label })}</span>
                                                                    <span className="block truncate font-mono text-xs text-zinc-500 dark:text-zinc-400">
                                                                        {action.method} {action.path}
                                                                    </span>
                                                                </span>
                                                            </label>
                                                            {trigger.offered && (
                                                                <div className="mt-2 grid grid-cols-2 gap-2 ps-7">
                                                                    <Input
                                                                        size="sm"
                                                                        className="font-mono"
                                                                        value={trigger.list_path}
                                                                        onChange={(event) => setTrigger(action.key, { list_path: event.target.value })}
                                                                        label={__('admin.custom_nodes.trigger_list')}
                                                                        placeholder={__('admin.custom_nodes.trigger_list_placeholder')}
                                                                        error={errors[`apiTriggers.${action.key}.list_path`]}
                                                                    />
                                                                    <Input
                                                                        size="sm"
                                                                        className="font-mono"
                                                                        value={trigger.id_path}
                                                                        onChange={(event) => setTrigger(action.key, { id_path: event.target.value })}
                                                                        label={__('admin.custom_nodes.trigger_item_id')}
                                                                        placeholder="id"
                                                                        error={errors[`apiTriggers.${action.key}.id_path`]}
                                                                    />
                                                                </div>
                                                            )}
                                                        </div>
                                                    );
                                                })}
                                        </ScrollArea>
                                        <FieldError message={errors.apiTriggers} />
                                    </TabsPanel>
                                )}

                                {editing && (
                                    <TabsPanel name="file" className="space-y-4" data-test="import-panel-file">
                                        <Text className="text-xs">{__('admin.custom_nodes.update_help')}</Text>
                                        {fileInput(__('admin.custom_nodes.updated_file'))}
                                    </TabsPanel>
                                )}
                            </Tabs>

                            <div className="flex justify-end gap-2">
                                <DialogClose render={<Button variant="ghost" />}>{__('common.cancel')}</DialogClose>
                                <Button type="submit" variant="primary" loading={form.processing} data-test="save-import">
                                    {editing ? __('common.save') : __('common.import')}
                                </Button>
                            </div>
                        </form>
                    )}
                </DialogContent>
            </Dialog>
        </AdminLayout>
    );
}
