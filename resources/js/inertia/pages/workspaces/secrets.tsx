import { router, useForm } from '@inertiajs/react';
import { useState, type FormEvent } from 'react';
import { useConfirm } from '@/components/confirm';
import { PageHeading } from '@/components/page-heading';
import { RevealableValue } from '@/components/revealable-value';
import { Button } from '@/components/ui/button';
import { Dialog, DialogClose, DialogContent, DialogTitle } from '@/components/ui/dialog';
import { Heading } from '@/components/ui/heading';
import { Input } from '@/components/ui/input';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { useTrans } from '@/lib/i18n';

type Secret = {
    id: number;
    key: string;
    description: string | null;
    updated: string | null;
    updateUrl: string;
    destroyUrl: string;
    revealUrl: string;
};

type Props = {
    canManage: boolean;
    canReveal: boolean;
    secrets: Secret[];
    storeUrl: string;
};

export default function WorkspaceSecrets({ canManage, canReveal, secrets, storeUrl }: Props) {
    const __ = useTrans();
    const confirm = useConfirm();
    const [open, setOpen] = useState(false);
    const [editing, setEditing] = useState<Secret | null>(null);
    const form = useForm({ key: '', value: '', description: '' });

    const create = () => {
        form.clearErrors();
        form.setData({ key: '', value: '', description: '' });
        setEditing(null);
        setOpen(true);
    };

    const edit = (secret: Secret) => {
        form.clearErrors();
        form.setData({ key: secret.key, value: '', description: secret.description ?? '' });
        setEditing(secret);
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

    const destroy = async (secret: Secret) => {
        if (await confirm({ title: __('workspaces.secrets.delete_secret'), message: __('workspaces.secrets.delete_this_secret_workflows_that'), confirm: __('common.delete') })) {
            router.delete(secret.destroyUrl, { preserveScroll: true });
        }
    };

    return (
        <section className="w-full">
            <PageHeading
                heading={__('common.secrets')}
                subheading={__('workspaces.secrets.sensitive_values_for_this_workspace')}
                actions={canManage && (
                    <Button variant="primary" icon="plus" onClick={create}>{__('workspaces.secrets.add_secret')}</Button>
                )}
            />

            <Table>
                <TableHeader>
                    <TableRow>
                        <TableHead>{__('common.key')}</TableHead>
                        <TableHead>{__('common.value')}</TableHead>
                        <TableHead>{__('common.description')}</TableHead>
                        <TableHead>{__('workspaces.secrets.updated')}</TableHead>
                        <TableHead />
                    </TableRow>
                </TableHeader>
                <TableBody>
                    {secrets.length ? (
                        secrets.map((secret) => (
                            <TableRow key={secret.id}>
                                <TableCell className="font-mono">{secret.key}</TableCell>
                                <TableCell>
                                    <RevealableValue revealUrl={secret.revealUrl} canReveal={canReveal} />
                                </TableCell>
                                <TableCell>{secret.description}</TableCell>
                                <TableCell className="whitespace-nowrap">{secret.updated}</TableCell>
                                <TableCell align="end">
                                    {canManage && (
                                        <>
                                            <Button size="sm" variant="ghost" icon="pencil-square" onClick={() => edit(secret)} aria-label={__('common.edit')} />
                                            {' '}
                                            <Button size="sm" variant="ghost" icon="trash" onClick={() => destroy(secret)} aria-label={__('common.delete')} />
                                        </>
                                    )}
                                </TableCell>
                            </TableRow>
                        ))
                    ) : (
                        <TableRow>
                            <TableCell colSpan={5} className="text-center text-zinc-500">{__('workspaces.secrets.no_secrets_yet')}</TableCell>
                        </TableRow>
                    )}
                </TableBody>
            </Table>

            <Dialog open={open} onOpenChange={setOpen}>
                <DialogContent className="md:w-lg">
                    <form onSubmit={save} className="space-y-6">
                        <DialogTitle render={<Heading size="lg" />}>{editing ? __('workspaces.secrets.edit_secret') : __('workspaces.secrets.add_secret')}</DialogTitle>
                        <Input
                            value={form.data.key}
                            onChange={(event) => form.setData('key', event.target.value)}
                            label={__('common.key')}
                            className="font-mono"
                            placeholder="stripe_api_key"
                            error={form.errors.key}
                            required
                        />
                        <Input
                            value={form.data.value}
                            onChange={(event) => form.setData('value', event.target.value)}
                            type="password"
                            label={__('common.value')}
                            viewable
                            autoComplete="off"
                            description={editing ? __('common.leave_empty_to_keep_the') : undefined}
                            error={form.errors.value}
                        />
                        <Input
                            value={form.data.description}
                            onChange={(event) => form.setData('description', event.target.value)}
                            label={__('common.description')}
                            error={form.errors.description}
                        />
                        <div className="flex justify-end gap-2">
                            <DialogClose render={<Button variant="ghost" />}>{__('common.cancel')}</DialogClose>
                            <Button type="submit" variant="primary" loading={form.processing}>{__('common.save')}</Button>
                        </div>
                    </form>
                </DialogContent>
            </Dialog>
        </section>
    );
}
