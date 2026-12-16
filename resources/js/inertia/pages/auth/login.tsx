import { Link, router, useForm, usePage } from '@inertiajs/react';
import { useRef, type FormEvent } from 'react';
import { AuthHeader, AuthSessionStatus } from '@/components/auth-header';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Checkbox } from '@/components/ui/checkbox';
import { FieldError } from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { TextLink } from '@/components/ui/link';
import { Separator } from '@/components/ui/separator';
import { useTrans } from '@/lib/i18n';
import type { SharedProps } from '@/types';

type Provider = { name: string; slug: string; url: string; claiming: boolean };

type Urls = {
    email: string;
    forgetEmail: string;
    organization: string;
    login: string;
    forgotPassword: string | null;
    register: string;
};

type Props = {
    email: string | null;
    status: string | null;
    organizations: { id: string; name: string }[];
    providers: Provider[];
    /** A provider claims the email's domain: it's the main way in, and the password second. */
    claimed: boolean;
    passwordAllowed: boolean;
    canRegister: boolean;
    urls: Urls;
};

/**
 * Signing in, email first: the email, then the ways in for it (its
 * organizations to pick from, its sign-in providers, the password).
 */
export default function Login(props: Props) {
    return <div className="flex flex-col gap-6">{props.email ? <WaysIn {...props} email={props.email} /> : <EmailStep {...props} />}</div>;
}

function EmailStep({ status, canRegister, urls }: Props) {
    const __ = useTrans();
    const form = useForm({ email: '' });
    const emailRef = useRef<HTMLInputElement>(null);

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.post(urls.email, { onError: () => emailRef.current?.focus() });
    };

    return (
        <>
            <AuthHeader title={__('auth.login.log_in_to_your_account')} description={__('auth.login.enter_your_email_to_continue')} />

            <AuthSessionStatus className="text-center" status={status} />

            <form onSubmit={submit} className="flex flex-col gap-6">
                <Input
                    ref={emailRef}
                    name="email"
                    value={form.data.email}
                    onChange={(event) => form.setData('email', event.target.value)}
                    error={form.errors.email}
                    label={__('common.email_address')}
                    type="email"
                    required
                    autoFocus
                    autoComplete="username"
                    placeholder="email@example.com"
                />

                <Button variant="primary" type="submit" className="w-full" loading={form.processing} data-test="continue-button">
                    {__('common.continue')}
                </Button>
            </form>

            {canRegister && (
                <div className="space-x-1 text-center text-sm text-zinc-600 rtl:space-x-reverse dark:text-zinc-400">
                    <span>{__('auth.login.don_t_have_an_account')}</span>{' '}
                    <TextLink render={<Link href={urls.register} />}>{__('auth.login.sign_up')}</TextLink>
                </div>
            )}
        </>
    );
}

function WaysIn({ email, status, organizations, providers, claimed, passwordAllowed, urls }: Props & { email: string }) {
    const __ = useTrans();
    const { errors } = usePage<SharedProps>().props;

    const forget = (event: FormEvent) => {
        event.preventDefault();
        router.delete(urls.forgetEmail);
    };

    return (
        <>
            <AuthHeader
                title={__('auth.login.log_in_to_your_account')}
                description={organizations.length > 0 ? __('auth.login.choose_an_organization') : __('auth.login.choose_how_to_sign_in')}
            />

            <AuthSessionStatus className="text-center" status={status} />

            {/* Looks like a Flux input, so it lines up with the password field under it */}
            <div className="flex h-10 items-center justify-between gap-3 rounded-lg border border-zinc-200 border-b-zinc-300/80 bg-white px-3 text-base text-zinc-700 shadow-xs sm:text-sm dark:border-white/10 dark:bg-white/10 dark:text-zinc-300 dark:shadow-none">
                <span className="truncate" data-test="sign-in-email">
                    {email}
                </span>
                <form onSubmit={forget}>
                    <TextLink render={<button type="submit" />} className="shrink-0 text-sm" data-test="not-you">
                        {__('auth.login.not_you')}
                    </TextLink>
                </form>
            </div>

            <FieldError message={errors.email} />

            {organizations.length > 0 ? (
                <div className="flex flex-col gap-2" data-test="organization-picker">
                    {organizations.map((organization) => (
                        <form
                            key={organization.id}
                            onSubmit={(event) => {
                                event.preventDefault();
                                router.post(urls.organization, { organization: organization.id });
                            }}
                        >
                            <Button type="submit" className="w-full" variant="outline" icon="building-office" data-test={`choose-${organization.id}`}>
                                {organization.name}
                            </Button>
                        </form>
                    ))}
                </div>
            ) : (
                <>
                    {providers.length === 0 && !passwordAllowed && <Callout variant="secondary" icon="information-circle" heading={__('auth.login.there_s_no_way_for')} />}

                    {providers.length > 0 && (
                        <>
                            <div className="flex flex-col gap-2">
                                {providers.map((provider) => (
                                    <Button
                                        key={provider.url}
                                        nativeButton={false}
                                        render={<a href={provider.url} />}
                                        variant={provider.claiming ? 'primary' : 'outline'}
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

                    {passwordAllowed && <PasswordForm email={email} claimed={claimed} urls={urls} />}
                </>
            )}
        </>
    );
}

function PasswordForm({ email, claimed, urls }: { email: string; claimed: boolean; urls: Urls }) {
    const __ = useTrans();
    const form = useForm({ email, password: '', remember: false });
    const passwordRef = useRef<HTMLInputElement>(null);

    // Blade reloaded the page after a failed attempt, which put the focus back in the field; so does this.
    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.post(urls.login, { onFinish: () => form.reset('password'), onError: () => passwordRef.current?.focus() });
    };

    return (
        <form onSubmit={submit} className="flex flex-col gap-6">
            {/* Lets password managers save and fill the right email with the password */}
            <input type="email" name="email" value={email} autoComplete="username" readOnly tabIndex={-1} aria-hidden="true" className="sr-only" />

            <div className="relative">
                <Input
                    ref={passwordRef}
                    name="password"
                    value={form.data.password}
                    onChange={(event) => form.setData('password', event.target.value)}
                    error={form.errors.password}
                    label={__('common.password')}
                    type="password"
                    required
                    autoFocus={!claimed}
                    autoComplete="current-password"
                    placeholder={__('common.password')}
                    viewable
                />

                {urls.forgotPassword && (
                    <TextLink className="absolute end-0 top-0 text-sm" render={<Link href={urls.forgotPassword} />}>
                        {__('auth.login.forgot_your_password')}
                    </TextLink>
                )}
            </div>

            <Checkbox name="remember" label={__('auth.login.remember_me')} checked={form.data.remember} onCheckedChange={(checked) => form.setData('remember', checked)} />

            <Button variant={claimed ? 'filled' : 'primary'} type="submit" className="w-full" loading={form.processing} data-test="login-button">
                {__('common.log_in')}
            </Button>
        </form>
    );
}
