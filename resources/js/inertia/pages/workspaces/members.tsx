import { router, useForm, usePage } from '@inertiajs/react';
import { useEffect, useState, type FormEvent } from 'react';
import { useConfirm } from '@/components/confirm';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Callout, CalloutText } from '@/components/ui/callout';
import { Heading } from '@/components/ui/heading';
import { Input } from '@/components/ui/input';
import { Select, SelectOption } from '@/components/ui/select';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { WorkspaceSettingsLayout, type WorkspaceSettingsFrame } from '@/layouts/workspace-settings-layout';
import { useTrans } from '@/lib/i18n';

type Role = { value: string; label: string };

type Member = { id: string; name: string; email: string; role: string; roleLabel: string; updateUrl: string; removeUrl: string };

type Invitation = { id: number; email: string; roleLabel: string | null; expires: string; revokeUrl: string };

type Props = {
    settingsFrame: WorkspaceSettingsFrame;
    canManage: boolean;
    roles: Role[];
    members: Member[];
    invitations: Invitation[];
    storeUrl: string;
};

export default function WorkspaceMembers({ settingsFrame, canManage, roles, members, invitations, storeUrl }: Props) {
    const __ = useTrans();
    const confirm = useConfirm();
    const form = useForm({ email: '', role: 'editor' });

    // An invitation's link comes once, as flash data, and stays until the next add.
    const flashed = (usePage().flash as { inviteLink?: string } | undefined)?.inviteLink;
    const [inviteLink, setInviteLink] = useState<string | null>(null);

    useEffect(() => {
        if (flashed) {
            setInviteLink(flashed);
        }
    }, [flashed]);

    const add = (event: FormEvent) => {
        event.preventDefault();
        form.post(storeUrl, {
            preserveScroll: true,
            onSuccess: (page) => {
                setInviteLink((page.flash as { inviteLink?: string } | undefined)?.inviteLink ?? null);
                form.reset('email');
            },
        });
    };

    const changeRole = (member: Member, role: string) => {
        router.patch(member.updateUrl, { role }, { preserveScroll: true });
    };

    const remove = async (member: Member) => {
        if (await confirm({ title: __('workspaces.members.remove_member'), message: __('workspaces.members.remove_name_from_this_workspace', { name: member.name }), confirm: __('common.remove') })) {
            router.delete(member.removeUrl, { preserveScroll: true });
        }
    };

    return (
        <WorkspaceSettingsLayout frame={settingsFrame} heading={__('common.members')} subheading={__('workspaces.members.who_can_use_this_workspace')}>

            {canManage && (
                <>
                    <form onSubmit={add} className="mb-6 flex flex-wrap items-end gap-3">
                        <div className="min-w-64 flex-1">
                            <Input
                                value={form.data.email}
                                onChange={(event) => form.setData('email', event.target.value)}
                                type="email"
                                label={__('workspaces.members.add_or_invite_by_email')}
                                placeholder="name@example.com"
                                error={form.errors.email}
                                required
                            />
                        </div>
                        <Select value={form.data.role} onChange={(event) => form.setData('role', event.target.value)} label={__('workspaces.members.role')} error={form.errors.role} className="w-40">
                            {roles.map((option) => (
                                <SelectOption key={option.value} value={option.value}>{option.label}</SelectOption>
                            ))}
                        </Select>
                        <Button type="submit" variant="primary" icon="user-plus" loading={form.processing}>{__('common.add')}</Button>
                    </form>

                    {inviteLink && (
                        <Callout icon="envelope" className="mb-6" heading={__('common.invitation_sent')}>
                            <CalloutText>{__('common.we_emailed_the_invitation_you')}</CalloutText>
                            <Input value={inviteLink} readOnly copyable className="mt-2" data-test="invite-link" />
                        </Callout>
                    )}
                </>
            )}

            <Table>
                <TableHeader>
                    <TableRow>
                        <TableHead>{__('common.name')}</TableHead>
                        <TableHead>{__('common.email')}</TableHead>
                        <TableHead>{__('workspaces.members.role')}</TableHead>
                        <TableHead />
                    </TableRow>
                </TableHeader>
                <TableBody>
                    {members.length ? (
                        members.map((member) => (
                            <TableRow key={member.id}>
                                <TableCell>{member.name}</TableCell>
                                <TableCell>{member.email}</TableCell>
                                <TableCell>
                                    {canManage ? (
                                        <Select size="sm" className="w-32" value={member.role} onChange={(event) => changeRole(member, event.target.value)}>
                                            {roles.map((option) => (
                                                <SelectOption key={option.value} value={option.value}>{option.label}</SelectOption>
                                            ))}
                                        </Select>
                                    ) : (
                                        <Badge size="sm">{member.roleLabel}</Badge>
                                    )}
                                </TableCell>
                                <TableCell align="end">
                                    {canManage && <Button size="sm" variant="ghost" icon="trash" onClick={() => remove(member)} aria-label={__('common.remove')} />}
                                </TableCell>
                            </TableRow>
                        ))
                    ) : (
                        <TableRow>
                            <TableCell colSpan={4} className="text-center text-zinc-500">{__('workspaces.members.no_members_yet')}</TableCell>
                        </TableRow>
                    )}
                </TableBody>
            </Table>

            {canManage && invitations.length > 0 && (
                <>
                    <Heading className="mt-10 mb-2">{__('common.pending_invitations')}</Heading>
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>{__('common.email')}</TableHead>
                                <TableHead>{__('workspaces.members.role')}</TableHead>
                                <TableHead>{__('common.expires')}</TableHead>
                                <TableHead />
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {invitations.map((invitation) => (
                                <TableRow key={`invitation-${invitation.id}`}>
                                    <TableCell>{invitation.email}</TableCell>
                                    <TableCell>{invitation.roleLabel}</TableCell>
                                    <TableCell>{invitation.expires}</TableCell>
                                    <TableCell align="end">
                                        <Button size="sm" variant="ghost" onClick={() => router.delete(invitation.revokeUrl, { preserveScroll: true })}>{__('common.revoke')}</Button>
                                    </TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                </>
            )}
        </WorkspaceSettingsLayout>
    );
}
