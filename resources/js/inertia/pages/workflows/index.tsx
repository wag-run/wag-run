import { Link, router, useForm } from '@inertiajs/react';
import { useState } from 'react';
import { useConfirm } from '@/components/confirm';
import { PageHeading } from '@/components/page-heading';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Dialog, DialogClose, DialogContent, DialogTitle } from '@/components/ui/dialog';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuSeparator, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { FieldError } from '@/components/ui/field';
import { Heading } from '@/components/ui/heading';
import { FileInput, Input } from '@/components/ui/input';
import { TextLink } from '@/components/ui/link';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { Text } from '@/components/ui/text';
import { useTrans } from '@/lib/i18n';

type Workflow = {
    id: string;
    name: string;
    description: string | null;
    publishedVersion: number | null;
    hasUnpublishedChanges: boolean;
    isEnabled: boolean;
    triggers: string;
    runs: number;
    owner: string | null;
    urls: { edit: string; export: string; runs: string; destroy: string };
};

type Props = {
    workflows: Workflow[];
    canEdit: boolean;
    canViewRuns: boolean;
    urls: { store: string; import: string };
};

/**
 * The workspace's workflows, with creating, importing, exporting and
 * deleting them.
 */
export default function WorkflowsIndex({ workflows, canEdit, canViewRuns, urls }: Props) {
    const __ = useTrans();
    const confirm = useConfirm();
    const [creating, setCreating] = useState(false);
    const [importing, setImporting] = useState(false);
    const createForm = useForm({ name: '' });
    const importForm = useForm<{ import: File | null }>({ import: null });
    const importErrors = importForm.errors as { import?: string; file?: string; graph?: string };
    const importError = importErrors.import ?? importErrors.file ?? importErrors.graph;

    const create = (event: React.FormEvent) => {
        event.preventDefault();
        createForm.post(urls.store);
    };

    const importFile = (event: React.FormEvent) => {
        event.preventDefault();
        importForm.post(urls.import, { forceFormData: true });
    };

    const destroy = async (workflow: Workflow) => {
        const ok = await confirm({
            title: __('workflows.index.delete_workflow'),
            message: __('workflows.index.delete_name_with_its_versions', { name: workflow.name }),
            confirm: __('common.delete'),
        });

        if (ok) {
            router.delete(workflow.urls.destroy, { preserveScroll: true });
        }
    };

    return (
        <section className="w-full">
            <PageHeading
                heading={__('common.workflows')}
                subheading={__('workflows.index.build_workflows_from_triggers_and')}
                actions={canEdit && (
                    <>
                        <Button variant="outline" icon="arrow-up-tray" onClick={() => setImporting(true)}>{__('common.import')}</Button>
                        <Button variant="primary" icon="plus" onClick={() => setCreating(true)}>{__('workflows.index.new_workflow')}</Button>
                    </>
                )}
            />

            <Table>
                <TableHeader>
                    <TableRow>
                        <TableHead>{__('common.name')}</TableHead>
                        <TableHead>{__('common.status')}</TableHead>
                        <TableHead>{__('common.triggers')}</TableHead>
                        <TableHead>{__('common.runs')}</TableHead>
                        <TableHead>{__('workflows.index.owner')}</TableHead>
                        <TableHead />
                    </TableRow>
                </TableHeader>
                <TableBody>
                    {workflows.map((workflow) => (
                        <TableRow key={workflow.id}>
                            <TableCell>
                                <TextLink render={<Link href={workflow.urls.edit} />} className="font-medium">{workflow.name}</TextLink>
                                {workflow.description && <div className="max-w-md truncate text-xs text-zinc-500">{workflow.description}</div>}
                            </TableCell>
                            <TableCell>
                                <div className="flex flex-wrap items-center gap-1.5">
                                    {workflow.publishedVersion !== null ? (
                                        <>
                                            <Badge size="sm" variant="green">{__('common.published_vn', { n: workflow.publishedVersion })}</Badge>
                                            {workflow.hasUnpublishedChanges && <Badge size="sm" variant="amber">{__('workflows.index.draft_changes')}</Badge>}
                                        </>
                                    ) : (
                                        <Badge size="sm">{__('common.draft')}</Badge>
                                    )}
                                    {!workflow.isEnabled && <Badge size="sm" icon="pause-circle" data-test="workflow-disabled">{__('common.disabled')}</Badge>}
                                </div>
                            </TableCell>
                            <TableCell className="text-sm text-zinc-500">{workflow.triggers || '—'}</TableCell>
                            <TableCell>
                                {canViewRuns ? <TextLink render={<Link href={workflow.urls.runs} />}>{workflow.runs}</TextLink> : workflow.runs}
                            </TableCell>
                            <TableCell>{workflow.owner}</TableCell>
                            <TableCell align="end">
                                <DropdownMenu>
                                    <DropdownMenuTrigger render={<Button size="sm" variant="ghost" icon="ellipsis-horizontal" aria-label={__('common.actions')} />} />
                                    <DropdownMenuContent align="end">
                                        <DropdownMenuItem icon="pencil-square" onClick={() => router.visit(workflow.urls.edit)}>{__('workflows.index.open_editor')}</DropdownMenuItem>
                                        <DropdownMenuItem icon="arrow-down-tray" onClick={() => window.location.assign(workflow.urls.export)}>{__('workflows.index.export_json')}</DropdownMenuItem>
                                        {canEdit && (
                                            <>
                                                <DropdownMenuSeparator />
                                                <DropdownMenuItem variant="danger" icon="trash" onClick={() => destroy(workflow)}>{__('common.delete')}</DropdownMenuItem>
                                            </>
                                        )}
                                    </DropdownMenuContent>
                                </DropdownMenu>
                            </TableCell>
                        </TableRow>
                    ))}
                    {workflows.length === 0 && (
                        <TableRow>
                            <TableCell colSpan={6} className="py-10 text-center text-zinc-500">{__('workflows.index.no_workflows_yet')}</TableCell>
                        </TableRow>
                    )}
                </TableBody>
            </Table>

            <Dialog open={creating} onOpenChange={setCreating}>
                <DialogContent className="md:w-md">
                    <form onSubmit={create} className="space-y-6">
                        <DialogTitle render={<Heading size="lg" />}>{__('workflows.index.new_workflow')}</DialogTitle>
                        <Input label={__('common.name')} value={createForm.data.name} onChange={(event) => createForm.setData('name', event.target.value)} error={createForm.errors.name} required autoFocus />
                        <div className="flex justify-end gap-2">
                            <DialogClose render={<Button variant="ghost" />}>{__('common.cancel')}</DialogClose>
                            <Button type="submit" variant="primary" loading={createForm.processing}>{__('workflows.index.create_and_open')}</Button>
                        </div>
                    </form>
                </DialogContent>
            </Dialog>

            <Dialog open={importing} onOpenChange={setImporting}>
                <DialogContent className="md:w-md">
                    <form onSubmit={importFile} className="space-y-6">
                        <div>
                            <DialogTitle render={<Heading size="lg" />}>{__('workflows.index.import_a_workflow')}</DialogTitle>
                            <Text className="mt-1">{__('workflows.index.choose_a_workflow_json_file')}</Text>
                        </div>
                        <FileInput accept=".json,application/json" onChange={(event) => importForm.setData('import', event.target.files?.[0] ?? null)} invalid={!!importError} />
                        {importError && <FieldError>{importError}</FieldError>}
                        <div className="flex justify-end gap-2">
                            <DialogClose render={<Button variant="ghost" />}>{__('common.cancel')}</DialogClose>
                            <Button type="submit" variant="primary" loading={importForm.processing}>{__('common.import')}</Button>
                        </div>
                    </form>
                </DialogContent>
            </Dialog>
        </section>
    );
}
