import { Link, router, useForm } from '@inertiajs/react';
import { useState, type FormEvent } from 'react';
import { useConfirm } from '@/components/confirm';
import { Button } from '@/components/ui/button';
import { Dialog, DialogClose, DialogContent, DialogTitle } from '@/components/ui/dialog';
import { Heading } from '@/components/ui/heading';
import { Input } from '@/components/ui/input';
import { TextLink } from '@/components/ui/link';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { AdminLayout } from '@/layouts/admin-layout';
import { useTrans } from '@/lib/i18n';

type Count = { count: number; url: string };

type Workspace = {
    id: number;
    name: string;
    slug: string;
    url: string;
    members: Count;
    storeEntries: Count;
    secrets: Count;
    credentials: Count;
    updateUrl: string;
    deleteUrl: string;
};

type Props = { workspaces: Workspace[]; storeUrl: string };

export default function AdminWorkspaces({ workspaces, storeUrl }: Props) {
    const __ = useTrans();
    const confirm = useConfirm();
    const [open, setOpen] = useState(false);
    const [editing, setEditing] = useState<Workspace | null>(null);
    const form = useForm({ name: '' });

    const create = () => {
        setEditing(null);
        form.setData('name', '');
        form.clearErrors();
        setOpen(true);
    };

    const edit = (workspace: Workspace) => {
        setEditing(workspace);
        form.setData('name', workspace.name);
        form.clearErrors();
        setOpen(true);
    };

    const save = (event: FormEvent) => {
        event.preventDefault();

        const options = { preserveScroll: true, onSuccess: () => setOpen(false) };

        if (editing) {
            form.put(editing.updateUrl, options);
        } else {
            form.post(storeUrl, options);
        }
    };

    const remove = async (workspace: Workspace) => {
        if (await confirm({ title: __('admin.workspaces.delete_workspace'), message: __('admin.workspaces.delete_name_its_workflows_run', { name: workspace.name }), confirm: __('common.delete') })) {
            router.delete(workspace.deleteUrl, { preserveScroll: true });
        }
    };

    const countLink = (count: Count) => <TextLink render={<Link href={count.url} />}>{count.count}</TextLink>;

    return (
        <AdminLayout
            heading={__('common.workspaces')}
            subheading={__('admin.workspaces.each_workspace_keeps_its_own')}
            actions={
                <Button variant="primary" icon="plus" onClick={create}>
                    {__('admin.workspaces.new_workspace')}
                </Button>
            }
        >
            <Table>
                <TableHeader>
                    <TableRow>
                        <TableHead>{__('common.name')}</TableHead>
                        <TableHead>{__('common.members')}</TableHead>
                        <TableHead>{__('admin.workspaces.data_store_entries')}</TableHead>
                        <TableHead>{__('common.secrets')}</TableHead>
                        <TableHead>{__('common.credentials')}</TableHead>
                        <TableHead />
                    </TableRow>
                </TableHeader>
                <TableBody>
                    {workspaces.length ? (
                        workspaces.map((workspace) => (
                            <TableRow key={workspace.id}>
                                <TableCell>
                                    <TextLink render={<Link href={workspace.url} />}>{workspace.name}</TextLink>
                                    <div className="font-mono text-xs text-zinc-500">{workspace.slug}</div>
                                </TableCell>
                                <TableCell>{countLink(workspace.members)}</TableCell>
                                <TableCell>{countLink(workspace.storeEntries)}</TableCell>
                                <TableCell>{countLink(workspace.secrets)}</TableCell>
                                <TableCell>{countLink(workspace.credentials)}</TableCell>
                                <TableCell align="end">
                                    <Button size="sm" variant="ghost" icon="pencil-square" onClick={() => edit(workspace)} aria-label={__('admin.workspaces.rename')} />{' '}
                                    <Button size="sm" variant="ghost" icon="trash" onClick={() => remove(workspace)} aria-label={__('common.delete')} />
                                </TableCell>
                            </TableRow>
                        ))
                    ) : (
                        <TableRow>
                            <TableCell colSpan={6} className="text-center text-zinc-500">
                                {__('admin.workspaces.no_workspaces_yet')}
                            </TableCell>
                        </TableRow>
                    )}
                </TableBody>
            </Table>

            <Dialog open={open} onOpenChange={setOpen}>
                <DialogContent className="md:w-md">
                    <form onSubmit={save} className="space-y-6">
                        <DialogTitle render={<Heading size="lg" />}>{editing ? __('admin.workspaces.rename_workspace') : __('admin.workspaces.new_workspace')}</DialogTitle>
                        <Input
                            value={form.data.name}
                            onChange={(event) => form.setData('name', event.target.value)}
                            label={__('common.name')}
                            error={form.errors.name}
                            required
                            autoFocus
                            data-test="workspace-name"
                        />
                        <div className="flex justify-end gap-2">
                            <DialogClose render={<Button variant="ghost" />}>{__('common.cancel')}</DialogClose>
                            <Button type="submit" variant="primary" loading={form.processing}>
                                {__('common.save')}
                            </Button>
                        </div>
                    </form>
                </DialogContent>
            </Dialog>
        </AdminLayout>
    );
}
