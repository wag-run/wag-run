import { ArrowDownTrayIcon, EllipsisHorizontalIcon, PauseCircleIcon, PencilSquareIcon, PlusIcon, TrashIcon } from '@heroicons/react/20/solid';
import { Link, router, useForm } from '@inertiajs/react';
import { useState } from 'react';
import { useConfirm } from '@/components/confirm';
import { PageHeading } from '@/components/page-heading';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Dialog, DialogClose, DialogContent, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuSeparator, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { Field, FieldError, FieldLabel } from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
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
    urls: { store: string };
};

/**
 * Prototype of pages::workflows.index on shadcn/ui: the workspace's
 * workflows, with creating and deleting. Importing stays on the Livewire page.
 */
export default function WorkflowsIndex({ workflows, canEdit, canViewRuns, urls }: Props) {
    const __ = useTrans();
    const confirm = useConfirm();
    const [creating, setCreating] = useState(false);
    const form = useForm({ name: '' });

    const create = (event: React.FormEvent) => {
        event.preventDefault();
        form.post(urls.store);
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
                    <Button onClick={() => setCreating(true)}>
                        <PlusIcon data-icon="inline-start" />
                        {__('workflows.index.new_workflow')}
                    </Button>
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
                                <Link href={workflow.urls.edit} className="font-medium text-zinc-800 underline decoration-zinc-800/20 underline-offset-[6px] hover:decoration-current dark:text-white dark:decoration-white/20">
                                    {workflow.name}
                                </Link>
                                {workflow.description && <div className="max-w-md truncate text-xs text-zinc-500 dark:text-zinc-400">{workflow.description}</div>}
                            </TableCell>
                            <TableCell>
                                <div className="flex gap-1">
                                    {workflow.publishedVersion !== null ? (
                                        <>
                                            <Badge size="sm" variant="green">{__('common.published_vn', { n: workflow.publishedVersion })}</Badge>
                                            {workflow.hasUnpublishedChanges && <Badge size="sm" variant="amber">{__('workflows.index.draft_changes')}</Badge>}
                                        </>
                                    ) : (
                                        <Badge size="sm">{__('common.draft')}</Badge>
                                    )}
                                    {!workflow.isEnabled && <Badge size="sm"><PauseCircleIcon />{__('common.disabled')}</Badge>}
                                </div>
                            </TableCell>
                            <TableCell className="text-zinc-500 dark:text-zinc-400">{workflow.triggers || '—'}</TableCell>
                            <TableCell>
                                {canViewRuns ? (
                                    <a href={workflow.urls.runs} className="font-medium underline decoration-zinc-800/20 underline-offset-[6px] hover:decoration-current dark:decoration-white/20">{workflow.runs}</a>
                                ) : workflow.runs}
                            </TableCell>
                            <TableCell>{workflow.owner}</TableCell>
                            <TableCell className="text-end">
                                <DropdownMenu>
                                    <DropdownMenuTrigger render={<Button variant="ghost" size="icon-sm" aria-label={__('common.actions')} />}>
                                        <EllipsisHorizontalIcon />
                                    </DropdownMenuTrigger>
                                    <DropdownMenuContent align="end">
                                        <DropdownMenuItem onClick={() => router.visit(workflow.urls.edit)}>
                                            <PencilSquareIcon />{__('workflows.index.open_editor')}
                                        </DropdownMenuItem>
                                        <DropdownMenuItem onClick={() => window.location.assign(workflow.urls.export)}>
                                            <ArrowDownTrayIcon />{__('workflows.index.export_json')}
                                        </DropdownMenuItem>
                                        {canEdit && (
                                            <>
                                                <DropdownMenuSeparator />
                                                <DropdownMenuItem variant="destructive" onClick={() => destroy(workflow)}>
                                                    <TrashIcon />{__('common.delete')}
                                                </DropdownMenuItem>
                                            </>
                                        )}
                                    </DropdownMenuContent>
                                </DropdownMenu>
                            </TableCell>
                        </TableRow>
                    ))}
                    {workflows.length === 0 && (
                        <TableRow>
                            <TableCell colSpan={6} className="py-10 text-center text-zinc-500 dark:text-zinc-400">{__('workflows.index.no_workflows_yet')}</TableCell>
                        </TableRow>
                    )}
                </TableBody>
            </Table>

            <Dialog open={creating} onOpenChange={setCreating}>
                <DialogContent>
                    <form onSubmit={create} className="space-y-6">
                        <DialogHeader>
                            <DialogTitle>{__('workflows.index.new_workflow')}</DialogTitle>
                        </DialogHeader>
                        <Field data-invalid={!!form.errors.name}>
                            <FieldLabel htmlFor="workflow-name">{__('common.name')}</FieldLabel>
                            <Input id="workflow-name" value={form.data.name} onChange={(event) => form.setData('name', event.target.value)} aria-invalid={!!form.errors.name} required autoFocus />
                            {form.errors.name && <FieldError>{form.errors.name}</FieldError>}
                        </Field>
                        <DialogFooter>
                            <DialogClose render={<Button variant="ghost" />}>{__('common.cancel')}</DialogClose>
                            <Button type="submit" disabled={form.processing}>{__('workflows.index.create_and_open')}</Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>
        </section>
    );
}
