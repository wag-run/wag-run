import { router, useForm, usePage } from '@inertiajs/react';
import { useEffect, useState, type FormEvent } from 'react';
import { useConfirm } from '@/components/confirm';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Callout, CalloutText } from '@/components/ui/callout';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuSeparator, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { FieldError } from '@/components/ui/field';
import { Heading } from '@/components/ui/heading';
import { Input } from '@/components/ui/input';
import { Select, SelectOption } from '@/components/ui/select';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { AdminLayout } from '@/layouts/admin-layout';
import { useTrans } from '@/lib/i18n';

type User = {
    id: string;
    name: string;
    email: string;
    managed: boolean;
    admin: boolean;
    role: string;
    deactivated: boolean;
    canGenerateResetLink: boolean;
    canResetTwoFactor: boolean;
    urls: Record<'promote' | 'demote' | 'deactivate' | 'reactivate' | 'resetTwoFactor' | 'resetLink' | 'delete', string>;
};

type Invitation = { id: number; email: string; role: string; expires: string; revokeUrl: string };

type Props = {
    roles: Array<{ value: string; label: string }>;
    users: User[];
    invitations: Invitation[];
    resetLinkMinutes: number;
    inviteUrl: string;
};

type Flash = { inviteLink?: string; resetLink?: { link: string; email: string } };

export default function AdminUsers({ roles, users, invitations, resetLinkMinutes, inviteUrl }: Props) {
    const __ = useTrans();
    const confirm = useConfirm();
    const page = usePage<{ errors: Record<string, string> }>();
    const form = useForm({ email: '', orgRole: 'member' });

    // The invitation's link and a reset link come once, as flash data, and stay on the page until it reloads.
    const flash = page.flash as Flash | undefined;
    const [inviteLink, setInviteLink] = useState<string | null>(null);
    const [resetLink, setResetLink] = useState<{ link: string; email: string } | null>(null);

    useEffect(() => {
        if (flash?.inviteLink) {
            setInviteLink(flash.inviteLink);
        }
    }, [flash?.inviteLink]);

    useEffect(() => {
        if (flash?.resetLink) {
            setResetLink(flash.resetLink);
        }
    }, [flash?.resetLink]);

    const invite = (event: FormEvent) => {
        event.preventDefault();
        form.post(inviteUrl, { preserveScroll: true, preserveState: true, onSuccess: () => form.reset() });
    };

    const act = (url: string) => router.post(url, {}, { preserveScroll: true, preserveState: true });

    const ask = async (url: string, options: { title: string; message: string; confirm: string }, method: 'post' | 'delete' = 'post') => {
        if (await confirm(options)) {
            router[method](url, { preserveScroll: true, preserveState: true });
        }
    };

    return (
        <AdminLayout heading={__('common.users')} subheading={__('admin.users.everyone_with_an_account_in')}>
            <FieldError message={page.props.errors.user} className="mb-4" />

            <form onSubmit={invite} className="mb-6 flex flex-wrap items-end gap-3">
                <div className="min-w-64 flex-1">
                    <Input
                        value={form.data.email}
                        onChange={(event) => form.setData('email', event.target.value)}
                        type="email"
                        label={__('admin.users.invite_by_email')}
                        placeholder="name@example.com"
                        error={form.errors.email}
                        required
                    />
                </div>
                <Select value={form.data.orgRole} onChange={(event) => form.setData('orgRole', event.target.value)} label={__('admin.users.organization_role')} error={form.errors.orgRole} className="w-44">
                    {roles.map((role) => (
                        <SelectOption key={role.value} value={role.value}>
                            {role.label}
                        </SelectOption>
                    ))}
                </Select>
                <Button type="submit" variant="primary" icon="envelope" loading={form.processing}>
                    {__('admin.users.invite')}
                </Button>
            </form>

            {inviteLink && (
                <Callout icon="envelope" className="mb-6" heading={__('common.invitation_sent')}>
                    <CalloutText>{__('common.we_emailed_the_invitation_you')}</CalloutText>
                    <Input value={inviteLink} readOnly copyable className="mt-2" />
                </Callout>
            )}

            {resetLink && (
                <Callout icon="key" className="mb-6" heading={__('admin.users.password_reset_link_for_email', { email: resetLink.email })}>
                    <CalloutText>{__('admin.users.give_this_link_to_the', { minutes: resetLinkMinutes })}</CalloutText>
                    <Input value={resetLink.link} readOnly copyable className="mt-2" data-test="reset-link" />
                </Callout>
            )}

            <Table>
                <TableHeader>
                    <TableRow>
                        <TableHead>{__('common.name')}</TableHead>
                        <TableHead>{__('common.email')}</TableHead>
                        <TableHead>{__('admin.users.organization_role')}</TableHead>
                        <TableHead>{__('common.status')}</TableHead>
                        <TableHead />
                    </TableRow>
                </TableHeader>
                <TableBody>
                    {users.map((user) => (
                        <TableRow key={user.id}>
                            <TableCell>
                                {user.name}
                                {user.managed && (
                                    <Badge size="sm" className="ms-1">
                                        {__('common.managed')}
                                    </Badge>
                                )}
                            </TableCell>
                            <TableCell>{user.email}</TableCell>
                            <TableCell>
                                <Badge size="sm" variant={user.admin ? 'indigo' : 'zinc'}>
                                    {user.role}
                                </Badge>
                            </TableCell>
                            <TableCell>
                                {user.deactivated ? (
                                    <Badge size="sm" variant="red">
                                        {__('admin.users.deactivated')}
                                    </Badge>
                                ) : (
                                    <Badge size="sm" variant="green">
                                        {__('admin.users.active')}
                                    </Badge>
                                )}
                            </TableCell>
                            <TableCell align="end">
                                <DropdownMenu>
                                    <DropdownMenuTrigger render={<Button size="sm" variant="ghost" icon="ellipsis-horizontal" aria-label={__('common.actions')} />} />
                                    <DropdownMenuContent align="end">
                                        {user.admin ? (
                                            <DropdownMenuItem onClick={() => act(user.urls.demote)}>{__('admin.users.demote_to_member')}</DropdownMenuItem>
                                        ) : (
                                            <DropdownMenuItem onClick={() => act(user.urls.promote)}>{__('admin.users.promote_to_organization_admin')}</DropdownMenuItem>
                                        )}
                                        {user.canGenerateResetLink && (
                                            <DropdownMenuItem icon="key" onClick={() => act(user.urls.resetLink)}>
                                                {__('admin.users.generate_password_reset_link')}
                                            </DropdownMenuItem>
                                        )}
                                        {user.canResetTwoFactor && (
                                            <DropdownMenuItem
                                                icon="shield-exclamation"
                                                onClick={() =>
                                                    ask(user.urls.resetTwoFactor, {
                                                        title: __('admin.users.reset_two_factor'),
                                                        message: __('admin.users.reset_two_factor_for_name', { name: user.name }),
                                                        confirm: __('admin.users.reset_two_factor'),
                                                    })
                                                }
                                            >
                                                {__('admin.users.reset_two_factor')}
                                            </DropdownMenuItem>
                                        )}
                                        <DropdownMenuSeparator />
                                        {user.deactivated ? (
                                            <>
                                                <DropdownMenuItem onClick={() => act(user.urls.reactivate)}>{__('admin.users.reactivate')}</DropdownMenuItem>
                                                {user.managed && (
                                                    <DropdownMenuItem
                                                        variant="danger"
                                                        icon="trash"
                                                        onClick={() =>
                                                            ask(
                                                                user.urls.delete,
                                                                {
                                                                    title: __('common.delete_account'),
                                                                    message: __('admin.users.delete_name_s_account_their', { name: user.name }),
                                                                    confirm: __('common.delete_account'),
                                                                },
                                                                'delete',
                                                            )
                                                        }
                                                    >
                                                        {__('common.delete_account')}
                                                    </DropdownMenuItem>
                                                )}
                                            </>
                                        ) : (
                                            <DropdownMenuItem
                                                variant="danger"
                                                onClick={() =>
                                                    ask(user.urls.deactivate, {
                                                        title: __('admin.users.deactivate_user'),
                                                        message: __('admin.users.deactivate_name_they_are_signed', { name: user.name }),
                                                        confirm: __('admin.users.deactivate'),
                                                    })
                                                }
                                            >
                                                {__('admin.users.deactivate')}
                                            </DropdownMenuItem>
                                        )}
                                    </DropdownMenuContent>
                                </DropdownMenu>
                            </TableCell>
                        </TableRow>
                    ))}
                </TableBody>
            </Table>

            {invitations.length > 0 && (
                <>
                    <Heading className="mt-10 mb-2">{__('common.pending_invitations')}</Heading>
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>{__('common.email')}</TableHead>
                                <TableHead>{__('admin.users.organization_role')}</TableHead>
                                <TableHead>{__('common.expires')}</TableHead>
                                <TableHead />
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {invitations.map((invitation) => (
                                <TableRow key={`invitation-${invitation.id}`}>
                                    <TableCell>{invitation.email}</TableCell>
                                    <TableCell>{invitation.role}</TableCell>
                                    <TableCell>{invitation.expires}</TableCell>
                                    <TableCell align="end">
                                        <Button size="sm" variant="ghost" onClick={() => router.delete(invitation.revokeUrl, { preserveScroll: true, preserveState: true })}>
                                            {__('common.revoke')}
                                        </Button>
                                    </TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                </>
            )}
        </AdminLayout>
    );
}
