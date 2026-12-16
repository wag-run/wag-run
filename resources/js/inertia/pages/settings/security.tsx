import { router, useForm, useHttp } from '@inertiajs/react';
import { useState, type FormEvent } from 'react';
import { Icon, LoadingIcon } from '@/components/icon';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Dialog, DialogContent, DialogTitle } from '@/components/ui/dialog';
import { Heading, Subheading } from '@/components/ui/heading';
import { Input } from '@/components/ui/input';
import { Otp } from '@/components/ui/otp';
import { Text } from '@/components/ui/text';
import { SettingsLayout } from '@/layouts/settings-layout';
import { useTrans } from '@/lib/i18n';

type Urls = {
    password: string;
    enableTwoFactor: string;
    confirmTwoFactor: string;
    disableTwoFactor: string;
    recoveryCodes: string;
    regenerateRecoveryCodes: string;
};

type Props = {
    passwordRules: string;
    canManageTwoFactor: boolean;
    twoFactorEnabled: boolean;
    twoFactorRequired: boolean;
    requiresConfirmation: boolean;
    organizationName: string | null;
    urls: Urls;
};

export default function SecuritySettings({ passwordRules, canManageTwoFactor, twoFactorEnabled, twoFactorRequired, requiresConfirmation, organizationName, urls }: Props) {
    const __ = useTrans();
    const form = useForm({ current_password: '', password: '', password_confirmation: '' });

    const save = (event: FormEvent) => {
        event.preventDefault();
        form.put(urls.password, { preserveScroll: true, onFinish: () => form.reset() });
    };

    return (
        <SettingsLayout heading={__('settings.security.update_password')} subheading={__('settings.security.ensure_your_account_is_using')} srHeading={__('settings.security.security_settings')}>
            {canManageTwoFactor && twoFactorRequired && !twoFactorEnabled && (
                <Callout variant="warning" icon="shield-exclamation" className="mb-6" heading={__('settings.security.name_requires_two_factor_authentication', { name: organizationName ?? '' })} />
            )}

            <form onSubmit={save} className="mt-6 space-y-6">
                <Input
                    value={form.data.current_password}
                    onChange={(event) => form.setData('current_password', event.target.value)}
                    error={form.errors.current_password}
                    label={__('settings.security.current_password')}
                    type="password"
                    required
                    autoComplete="current-password"
                    viewable
                />
                <Input
                    value={form.data.password}
                    onChange={(event) => form.setData('password', event.target.value)}
                    error={form.errors.password}
                    label={__('settings.security.new_password')}
                    type="password"
                    required
                    autoComplete="new-password"
                    {...{ passwordrules: passwordRules }}
                    viewable
                />
                <Input
                    value={form.data.password_confirmation}
                    onChange={(event) => form.setData('password_confirmation', event.target.value)}
                    error={form.errors.password_confirmation}
                    label={__('common.confirm_password')}
                    type="password"
                    required
                    autoComplete="new-password"
                    {...{ passwordrules: passwordRules }}
                    viewable
                />

                <div className="flex items-center gap-4">
                    <Button variant="primary" type="submit" loading={form.processing} data-test="update-password-button">
                        {__('common.save')}
                    </Button>
                </div>
            </form>

            {canManageTwoFactor && (
                <section className="mt-12">
                    <Heading>{__('common.two_factor_authentication')}</Heading>
                    <Subheading>{__('settings.security.manage_your_two_factor_authentication')}</Subheading>

                    <div className="mx-auto flex w-full flex-col space-y-6 text-sm">
                        {twoFactorEnabled ? (
                            <div className="space-y-4">
                                <Text>{__('settings.security.you_will_be_prompted_for')}</Text>

                                {!twoFactorRequired && (
                                    <div className="flex justify-start">
                                        <Button variant="danger" onClick={() => router.delete(urls.disableTwoFactor, { preserveScroll: true })}>
                                            {__('settings.security.disable_2fa')}
                                        </Button>
                                    </div>
                                )}

                                <RecoveryCodes urls={urls} />
                            </div>
                        ) : (
                            <div className="space-y-4">
                                <Text variant="subtle">{__('settings.security.when_you_enable_two_factor')}</Text>

                                <TwoFactorSetup urls={urls} requiresConfirmation={requiresConfirmation} />
                            </div>
                        )}
                    </div>
                </section>
            )}
        </SettingsLayout>
    );
}

type SetupData = { enabled: boolean; qrCodeSvg?: string; manualSetupKey?: string; error?: string };

/**
 * The Enable 2FA button and its dialog (two-factor-setup-modal): scan the code
 * or copy the key, then, when Fortify wants it confirmed, enter a code from
 * the app. Setup data comes as JSON, so the page doesn't reload in between.
 */
function TwoFactorSetup({ urls, requiresConfirmation }: { urls: Urls; requiresConfirmation: boolean }) {
    const __ = useTrans();
    const [open, setOpen] = useState(false);
    const [setup, setSetup] = useState<SetupData | null>(null);
    const [failed, setFailed] = useState<string | null>(null);
    const [verifying, setVerifying] = useState(false);
    const [copied, setCopied] = useState(false);
    const http = useHttp<Record<string, never>, SetupData>({});
    const confirm = useForm({ code: '' });

    const start = async () => {
        setOpen(true);
        setSetup(null);
        setFailed(null);

        try {
            const data = await http.post(urls.enableTwoFactor);

            if (data.enabled) {
                setOpen(false);
                router.reload();

                return;
            }

            setSetup(data);
        } catch {
            setFailed(__('settings.two_factor_setup_modal.failed_to_fetch_setup_data'));
        }
    };

    const close = () => {
        setOpen(false);
        setVerifying(false);
        confirm.reset();
        confirm.clearErrors();
    };

    const next = () => {
        if (requiresConfirmation) {
            setVerifying(true);
            confirm.clearErrors();

            return;
        }

        close();
        router.reload();
    };

    const submitCode = () => confirm.post(urls.confirmTwoFactor, { preserveScroll: true, onSuccess: close });

    const copy = async () => {
        try {
            await navigator.clipboard.writeText(setup?.manualSetupKey ?? '');
            setCopied(true);
            setTimeout(() => setCopied(false), 1500);
        } catch {
            console.warn('Could not copy to clipboard');
        }
    };

    const title = verifying ? __('settings.two_factor_setup_modal.verify_authentication_code') : __('settings.two_factor_setup_modal.enable_two_factor_authentication');
    const description = verifying ? __('settings.two_factor_setup_modal.enter_the_6_digit_code') : __('settings.two_factor_setup_modal.to_finish_enabling_two_factor');

    return (
        <>
            <Button variant="primary" onClick={start}>
                {__('settings.security.enable_2fa')}
            </Button>

            <Dialog open={open} onOpenChange={(next) => !next && close()}>
                <DialogContent className="max-w-md md:min-w-md">
                    <div className="space-y-6">
                        <div className="flex flex-col items-center space-y-4">
                            <div className="w-auto rounded-full border border-stone-100 bg-white p-0.5 shadow-sm dark:border-stone-600 dark:bg-stone-800">
                                <div className="relative overflow-hidden rounded-full border border-stone-200 bg-stone-100 p-2.5 dark:border-stone-600 dark:bg-stone-200">
                                    <div className="absolute inset-0 flex h-full w-full items-stretch justify-around divide-x divide-stone-200 opacity-50 *:flex-1 dark:divide-stone-300">
                                        {[1, 2, 3, 4, 5].map((line) => (
                                            <div key={line} />
                                        ))}
                                    </div>
                                    <div className="absolute inset-0 flex h-full w-full flex-col items-stretch justify-around divide-y divide-stone-200 opacity-50 *:flex-1 dark:divide-stone-300">
                                        {[1, 2, 3, 4, 5].map((line) => (
                                            <div key={line} />
                                        ))}
                                    </div>
                                    <Icon name="qr-code" className="dark:text-accent-foreground relative z-20" />
                                </div>
                            </div>

                            <div className="space-y-2 text-center">
                                <DialogTitle render={<Heading size="lg" />}>{title}</DialogTitle>
                                <Text>{description}</Text>
                            </div>
                        </div>

                        {verifying ? (
                            <div className="space-y-6">
                                <div className="flex flex-col items-center justify-center space-y-3">
                                    <Otp
                                        name="code"
                                        length={6}
                                        value={confirm.data.code}
                                        onValueChange={(code: string) => confirm.setData('code', code)}
                                        label={__('auth.otp_code')}
                                        labelSrOnly
                                        error={confirm.errors.code}
                                        autoFocus
                                        className="mx-auto"
                                    />
                                </div>

                                <div className="flex items-center space-x-3">
                                    <Button variant="outline" className="flex-1" onClick={() => setVerifying(false)}>
                                        {__('common.back')}
                                    </Button>
                                    <Button variant="primary" className="flex-1" disabled={confirm.data.code.length < 6} loading={confirm.processing} onClick={submitCode}>
                                        {__('common.confirm')}
                                    </Button>
                                </div>
                            </div>
                        ) : (
                            <>
                                {failed && <Callout variant="danger" icon="x-circle" heading={failed} />}

                                <div className="flex justify-center">
                                    <div className="relative aspect-square w-64 overflow-hidden rounded-lg border border-stone-200 dark:border-stone-700">
                                        {setup?.qrCodeSvg ? (
                                            <div className="flex h-full items-center justify-center p-4">
                                                <div className="rounded bg-white p-3 dark:invert dark:brightness-150" dangerouslySetInnerHTML={{ __html: setup.qrCodeSvg }} />
                                            </div>
                                        ) : (
                                            <div className="absolute inset-0 flex animate-pulse items-center justify-center bg-white dark:bg-stone-700">
                                                <LoadingIcon />
                                            </div>
                                        )}
                                    </div>
                                </div>

                                <div>
                                    <Button disabled={!!failed} variant="primary" className="w-full" onClick={next}>
                                        {__('common.continue')}
                                    </Button>
                                </div>

                                <div className="space-y-4">
                                    <div className="relative flex w-full items-center justify-center">
                                        <div className="absolute inset-0 top-1/2 h-px w-full bg-stone-200 dark:bg-stone-600" />
                                        <span className="relative bg-white px-2 text-sm text-stone-600 dark:bg-stone-800 dark:text-stone-400">
                                            {__('settings.two_factor_setup_modal.or_enter_the_code_manually')}
                                        </span>
                                    </div>

                                    <div className="flex items-center space-x-2">
                                        <div className="flex w-full items-stretch rounded-xl border dark:border-stone-700">
                                            {setup?.manualSetupKey ? (
                                                <>
                                                    <input type="text" readOnly value={setup.manualSetupKey} className="w-full bg-transparent p-3 text-stone-900 outline-none dark:text-stone-100" />
                                                    <button type="button" onClick={copy} className="cursor-pointer border-l border-stone-200 px-3 transition-colors dark:border-stone-600">
                                                        {copied ? <Icon name="check" variant="solid" className="text-green-500" /> : <Icon name="document-duplicate" variant="outline" />}
                                                    </button>
                                                </>
                                            ) : (
                                                <div className="flex w-full items-center justify-center bg-stone-100 p-3 dark:bg-stone-700">
                                                    <LoadingIcon variant="mini" />
                                                </div>
                                            )}
                                        </div>
                                    </div>
                                </div>
                            </>
                        )}
                    </div>
                </DialogContent>
            </Dialog>
        </>
    );
}

/** The recovery codes card (two-factor/recovery-codes): hidden until asked for, fetched on demand. */
function RecoveryCodes({ urls }: { urls: Urls }) {
    const __ = useTrans();
    const [shown, setShown] = useState(false);
    const [codes, setCodes] = useState<string[]>([]);
    const [failed, setFailed] = useState<string | null>(null);
    const http = useHttp<Record<string, never>, { codes?: string[]; error?: string }>({});

    const load = async (request: () => Promise<{ codes?: string[] }>) => {
        try {
            setCodes((await request()).codes ?? []);
            setFailed(null);
        } catch {
            setCodes([]);
            setFailed(__('settings.two_factor.failed_to_load_recovery_codes'));
        }
    };

    const view = () => {
        setShown(true);
        load(() => http.get(urls.recoveryCodes));
    };

    return (
        <div className="space-y-6 rounded-xl border border-zinc-200 py-6 shadow-sm dark:border-white/10">
            <div className="space-y-2 px-6">
                <div className="flex items-center gap-2">
                    <Icon name="lock-closed" variant="outline" className="size-4" />
                    <Heading size="lg" level={3}>
                        {__('settings.two_factor.2fa_recovery_codes')}
                    </Heading>
                </div>
                <Text variant="subtle">{__('settings.two_factor.recovery_codes_let_you_regain')}</Text>
            </div>

            <div className="px-6">
                <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                    {shown ? (
                        <Button icon="eye-slash" iconVariant="outline" variant="primary" onClick={() => setShown(false)} aria-expanded="true" aria-controls="recovery-codes-section">
                            {__('settings.two_factor.hide_recovery_codes')}
                        </Button>
                    ) : (
                        <Button icon="eye" iconVariant="outline" variant="primary" onClick={view} aria-expanded="false" aria-controls="recovery-codes-section">
                            {__('settings.two_factor.view_recovery_codes')}
                        </Button>
                    )}

                    {shown && codes.length > 0 && (
                        <Button icon="arrow-path" variant="filled" loading={http.processing} onClick={() => load(() => http.post(urls.regenerateRecoveryCodes))}>
                            {__('settings.two_factor.regenerate_codes')}
                        </Button>
                    )}
                </div>

                <div id="recovery-codes-section" className="relative overflow-hidden" hidden={!shown} aria-hidden={!shown}>
                    <div className="mt-3 space-y-3">
                        {failed && <Callout variant="danger" icon="x-circle" heading={failed} />}

                        {codes.length > 0 && (
                            <>
                                <div className="grid gap-1 rounded-lg bg-zinc-100 p-4 font-mono text-sm dark:bg-white/5" role="list" aria-label={__('settings.two_factor.recovery_codes')}>
                                    {codes.map((code) => (
                                        <div key={code} role="listitem" className={http.processing ? 'animate-pulse opacity-50 select-text' : 'select-text'}>
                                            {code}
                                        </div>
                                    ))}
                                </div>
                                <Text variant="subtle" className="text-xs">
                                    {__('settings.two_factor.each_recovery_code_can_be')}
                                </Text>
                            </>
                        )}
                    </div>
                </div>
            </div>
        </div>
    );
}
