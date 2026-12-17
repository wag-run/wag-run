import { Link, router, useForm, usePage } from '@inertiajs/react';
import { useState, type FormEvent } from 'react';
import { AuthHeader } from '@/components/auth-header';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { FieldError } from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { Separator } from '@/components/ui/separator';
import { Text } from '@/components/ui/text';
import { useTrans } from '@/lib/i18n';
import type { SharedProps } from '@/types';

type Props = {
    /** The pending invitation, or null when it has expired, been revoked, or been used. */
    invitation: { email: string; target: string; inviter: string } | null;
    signedInEmail: string | null;
    signedInAsInvited: boolean;
    accountExists: boolean;
    passwordAllowed: boolean;
    providers: { name: string; slug: string; url: string }[];
    urls: { login: string; accept: string; register: string };
};

/** An invitation link: sign in, create an account, or accept, to join a workspace or organization. */
export default function Invitation({ invitation, signedInEmail, signedInAsInvited, accountExists, passwordAllowed, providers, urls }: Props) {
    const __ = useTrans();
    const { errors } = usePage<SharedProps>().props;
    const [accepting, setAccepting] = useState(false);

    if (!invitation) {
        return (
            <div className="flex flex-col gap-6">
                <AuthHeader title={__('invitations.show.invitation_unavailable')} description={__('invitations.show.this_invitation_has_expired_was')} />
                <Button variant="primary" nativeButton={false} render={<Link href={urls.login} />}>
                    {__('invitations.show.go_to_sign_in')}
                </Button>
            </div>
        );
    }

    const accept = () => router.post(urls.accept, {}, { onStart: () => setAccepting(true), onFinish: () => setAccepting(false) });

    return (
        <div className="flex flex-col gap-6">
            <AuthHeader
                title={__('invitations.show.join_target', { target: invitation.target })}
                description={__('invitations.show.inviter_invited_email', { inviter: invitation.inviter, email: invitation.email })}
            />

            <FieldError message={errors.invitation} />

            {signedInEmail ? (
                signedInAsInvited ? (
                    <Button variant="primary" onClick={accept} loading={accepting} data-test="accept-invitation-button">
                        {__('common.accept_invitation')}
                    </Button>
                ) : (
                    <Callout variant="warning" icon="exclamation-triangle">
                        {__('invitations.show.you_are_signed_in_as', { email: signedInEmail, invited: invitation.email })}
                    </Callout>
                )
            ) : (
                <>
                    {providers.length === 0 && !passwordAllowed && <Callout variant="secondary" icon="information-circle" heading={__('invitations.show.there_s_no_way_to_sign')} />}

                    {accountExists && (providers.length > 0 || passwordAllowed) && <Text className="text-center">{__('invitations.show.you_already_have_an_account')}</Text>}

                    {providers.length > 0 && (
                        <>
                            <div className="flex flex-col gap-2">
                                {providers.map((provider) => (
                                    <Button
                                        key={provider.url}
                                        nativeButton={false}
                                        render={<a href={provider.url} />}
                                        variant={passwordAllowed ? 'outline' : 'primary'}
                                        icon="finger-print"
                                        className="w-full"
                                        data-test={`oidc-${provider.slug}`}
                                    >
                                        {__('common.sign_in_with_name', { name: provider.name })}
                                    </Button>
                                ))}
                            </div>
                            {passwordAllowed && <Separator text={__('common.or')} />}
                        </>
                    )}

                    {passwordAllowed && accountExists ? (
                        <Button variant="primary" nativeButton={false} render={<a href={urls.login} />}>
                            {__('invitations.show.sign_in')}
                        </Button>
                    ) : (
                        passwordAllowed && <RegisterForm email={invitation.email} url={urls.register} />
                    )}
                </>
            )}
        </div>
    );
}

function RegisterForm({ email, url }: { email: string; url: string }) {
    const __ = useTrans();
    const form = useForm({ name: '', password: '', password_confirmation: '' });

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.post(url);
    };

    return (
        <form onSubmit={submit} className="flex flex-col gap-6">
            <Input value={email} label={__('common.email_address')} disabled />
            <Input
                value={form.data.name}
                onChange={(event) => form.setData('name', event.target.value)}
                error={form.errors.name}
                label={__('common.name')}
                required
                autoFocus
                autoComplete="name"
            />
            <Input
                value={form.data.password}
                onChange={(event) => form.setData('password', event.target.value)}
                error={form.errors.password}
                type="password"
                label={__('common.password')}
                required
                autoComplete="new-password"
                viewable
            />
            <Input
                value={form.data.password_confirmation}
                onChange={(event) => form.setData('password_confirmation', event.target.value)}
                error={form.errors.password_confirmation}
                type="password"
                label={__('common.confirm_password')}
                required
                autoComplete="new-password"
                viewable
            />
            <Button type="submit" variant="primary" className="w-full" loading={form.processing} data-test="register-invitation-button">
                {__('invitations.show.create_account_and_join')}
            </Button>
        </form>
    );
}
