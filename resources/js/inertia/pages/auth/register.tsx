import { Link, useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';
import { AuthHeader, AuthSessionStatus } from '@/components/auth-header';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { TextLink } from '@/components/ui/link';
import { useTrans } from '@/lib/i18n';

type Props = {
    status: string | null;
    passwordRules: string;
    urls: { register: string; login: string };
};

/** Signing up: a name, an email, an organization and a password. */
export default function Register({ status, passwordRules, urls }: Props) {
    const __ = useTrans();
    const form = useForm({ name: '', email: '', organization: '', password: '', password_confirmation: '' });

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.post(urls.register, { onFinish: () => form.reset('password', 'password_confirmation') });
    };

    return (
        <div className="flex flex-col gap-6">
            <AuthHeader title={__('auth.register.create_an_account')} description={__('auth.register.enter_your_details_below_to')} />

            <AuthSessionStatus className="text-center" status={status} />

            <form onSubmit={submit} className="flex flex-col gap-6">
                <Input
                    name="name"
                    value={form.data.name}
                    onChange={(event) => form.setData('name', event.target.value)}
                    error={form.errors.name}
                    label={__('common.name')}
                    type="text"
                    required
                    autoFocus
                    autoComplete="name"
                    placeholder={__('auth.register.full_name')}
                />

                <Input
                    name="email"
                    value={form.data.email}
                    onChange={(event) => form.setData('email', event.target.value)}
                    error={form.errors.email}
                    label={__('common.email_address')}
                    type="email"
                    required
                    autoComplete="email"
                    placeholder="email@example.com"
                />

                <Input
                    name="organization"
                    value={form.data.organization}
                    onChange={(event) => form.setData('organization', event.target.value)}
                    error={form.errors.organization}
                    label={__('auth.register.organization_name')}
                    type="text"
                    maxLength={100}
                    autoComplete="organization"
                    placeholder={__('auth.register.organization_name_placeholder')}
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
                    <Button type="submit" variant="primary" className="w-full" loading={form.processing} data-test="register-user-button">
                        {__('auth.register.create_account')}
                    </Button>
                </div>
            </form>

            <div className="space-x-1 text-center text-sm text-zinc-600 rtl:space-x-reverse dark:text-zinc-400">
                <span>{__('auth.register.already_have_an_account')}</span>{' '}
                <TextLink render={<Link href={urls.login} />}>{__('common.log_in')}</TextLink>
            </div>
        </div>
    );
}
