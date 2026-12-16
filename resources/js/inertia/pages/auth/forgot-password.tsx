import { Link, useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';
import { AuthHeader, AuthSessionStatus } from '@/components/auth-header';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { TextLink } from '@/components/ui/link';
import { useTrans } from '@/lib/i18n';

type Props = {
    status: string | null;
    urls: { email: string; login: string };
};

/** Asking for a password reset link. */
export default function ForgotPassword({ status, urls }: Props) {
    const __ = useTrans();
    const form = useForm({ email: '' });

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.post(urls.email, { onSuccess: () => form.reset() });
    };

    return (
        <div className="flex flex-col gap-6">
            <AuthHeader title={__('auth.forgot_password.forgot_password')} description={__('auth.forgot_password.enter_your_email_to_receive')} />

            <AuthSessionStatus className="text-center" status={status} />

            <form onSubmit={submit} className="flex flex-col gap-6">
                <Input
                    name="email"
                    value={form.data.email}
                    onChange={(event) => form.setData('email', event.target.value)}
                    error={form.errors.email}
                    label={__('common.email_address')}
                    type="email"
                    required
                    autoFocus
                    placeholder="email@example.com"
                />

                <Button variant="primary" type="submit" className="w-full" loading={form.processing} data-test="email-password-reset-link-button">
                    {__('auth.forgot_password.email_password_reset_link')}
                </Button>
            </form>

            <div className="space-x-1 text-center text-sm text-zinc-400 rtl:space-x-reverse">
                <span>{__('auth.forgot_password.or_return_to')}</span>{' '}
                <TextLink render={<Link href={urls.login} />}>{__('auth.forgot_password.log_in')}</TextLink>
            </div>
        </div>
    );
}
