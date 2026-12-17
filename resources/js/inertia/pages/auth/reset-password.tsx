import { useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';
import { AuthHeader, AuthSessionStatus } from '@/components/auth-header';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useTrans } from '@/lib/i18n';

type Props = {
    status: string | null;
    token: string;
    email: string;
    passwordRules: string;
    urls: { update: string };
};

/** Choosing a new password from a reset link. */
export default function ResetPassword({ status, token, email, passwordRules, urls }: Props) {
    const __ = useTrans();
    const form = useForm({ token, email, password: '', password_confirmation: '' });

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.post(urls.update, { onFinish: () => form.reset('password', 'password_confirmation') });
    };

    return (
        <div className="flex flex-col gap-6">
            <AuthHeader title={__('auth.reset_password.reset_password')} description={__('auth.reset_password.please_enter_your_new_password')} />

            <AuthSessionStatus className="text-center" status={status} />

            <form onSubmit={submit} className="flex flex-col gap-6">
                <Input
                    name="email"
                    value={form.data.email}
                    onChange={(event) => form.setData('email', event.target.value)}
                    error={form.errors.email}
                    label={__('common.email')}
                    type="email"
                    required
                    autoComplete="email"
                />

                <Input
                    name="password"
                    value={form.data.password}
                    onChange={(event) => form.setData('password', event.target.value)}
                    error={form.errors.password}
                    label={__('common.password')}
                    type="password"
                    required
                    autoComplete="new-password"
                    placeholder={__('common.password')}
                    {...{ passwordrules: passwordRules }}
                    viewable
                />

                <Input
                    name="password_confirmation"
                    value={form.data.password_confirmation}
                    onChange={(event) => form.setData('password_confirmation', event.target.value)}
                    error={form.errors.password_confirmation}
                    label={__('common.confirm_password')}
                    type="password"
                    required
                    autoComplete="new-password"
                    placeholder={__('common.confirm_password')}
                    {...{ passwordrules: passwordRules }}
                    viewable
                />

                <div className="flex items-center justify-end">
                    <Button type="submit" variant="primary" className="w-full" loading={form.processing} data-test="reset-password-button">
                        {__('auth.reset_password.reset_password')}
                    </Button>
                </div>
            </form>
        </div>
    );
}
