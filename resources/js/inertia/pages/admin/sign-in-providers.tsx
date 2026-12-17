import { Link, useForm } from '@inertiajs/react';
import { useState, type FormEvent } from 'react';
import { SignInProviderFields, type ProviderForm } from '@/components/admin/sign-in-provider-fields';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Dialog, DialogClose, DialogContent, DialogTitle } from '@/components/ui/dialog';
import { Heading } from '@/components/ui/heading';
import { Radio, RadioGroup } from '@/components/ui/radio-group';
import { Switch } from '@/components/ui/switch';
import { Text } from '@/components/ui/text';
import { AdminLayout } from '@/layouts/admin-layout';
import { useTrans } from '@/lib/i18n';

type Provider = {
    id: string;
    name: string;
    slug: string;
    enabled: boolean;
    issuer: string;
    url: string;
    firstDomain: string | null;
    moreDomains: number;
    pendingDomains: boolean;
    createsAccounts: boolean;
    linkedUsers: number;
    delegatedAccesses: number;
    ready: number;
};

type Props = {
    passwordSignIn: boolean;
    twoFactor: string;
    twoFactorLabel: string;
    twoFactorPolicies: Array<{ value: string; label: string }>;
    peopleWithTwoFactor: number;
    providers: Provider[];
    newProvider: { id: string; callbackUrl: string; createAccountsHint: string };
    urls: { signInMethods: string; store: string };
};

const emptyProvider: ProviderForm = {
    name: '',
    issuer: '',
    clientId: '',
    clientSecret: '',
    scopes: 'openid email profile',
    enabled: true,
    allowRegistration: false,
    trustEmail: false,
};

export default function AdminSignInProviders({ passwordSignIn, twoFactor, twoFactorLabel, twoFactorPolicies, peopleWithTwoFactor, providers, newProvider, urls }: Props) {
    const __ = useTrans();
    const [passwordOpen, setPasswordOpen] = useState(false);
    const [providerOpen, setProviderOpen] = useState(false);
    const methods = useForm({ passwordSignIn, twoFactor });
    const provider = useForm<ProviderForm>(emptyProvider);

    // The dialog opens with the saved settings, so a change cancelled earlier doesn't come back.
    const editPasswordSettings = () => {
        methods.setData({ passwordSignIn, twoFactor });
        methods.clearErrors();
        setPasswordOpen(true);
    };

    const saveSignInMethods = (event: FormEvent) => {
        event.preventDefault();
        methods.put(urls.signInMethods, { preserveScroll: true, onSuccess: () => setPasswordOpen(false) });
    };

    const create = () => {
        provider.setData(emptyProvider);
        provider.clearErrors();
        setProviderOpen(true);
    };

    const saveProvider = (event: FormEvent) => {
        event.preventDefault();
        provider.transform((data) => ({ ...data, newProviderId: newProvider.id }));
        provider.post(urls.store, { preserveScroll: true });
    };

    const summary = 'text-xs text-zinc-500 dark:text-zinc-400';
    const muted = 'text-zinc-500 dark:text-zinc-400';
    const statusBadge = (enabled: boolean) =>
        enabled ? (
            <Badge size="sm" variant="green">
                {__('common.enabled')}
            </Badge>
        ) : (
            <Badge size="sm">{__('common.disabled')}</Badge>
        );

    return (
        <AdminLayout heading={__('admin.sign_in_providers.built_in_auth')} subheading={__('admin.sign_in_providers.how_people_sign_in')}>
            <section className="rounded-lg border border-zinc-200 dark:border-zinc-700" data-test="password-card">
                <div className="flex flex-wrap items-start justify-between gap-4 px-5 pt-5 pb-4">
                    <div className="min-w-0 flex-1">
                        <div className="flex items-center gap-2">
                            <Heading>{__('admin.sign_in_providers.email_and_password')}</Heading>
                            {statusBadge(passwordSignIn)}
                        </div>
                        <Text className="mt-2 max-w-3xl">{__('admin.sign_in_providers.people_sign_in_with_their')}</Text>
                    </div>
                    <Button size="sm" variant="outline" className="-my-1.5" onClick={editPasswordSettings} data-test="edit-password-settings">
                        {__('admin.sign_in_providers.manage')}
                    </Button>
                </div>

                {passwordSignIn && (
                    <dl className="grid grid-cols-2 gap-3 border-t border-zinc-100 px-5 pt-4 pb-5 text-sm md:grid-cols-4 dark:border-zinc-800">
                        <div>
                            <dt className={summary}>{__('common.two_factor_authentication')}</dt>
                            <dd data-test="two-factor-summary">{twoFactorLabel}</dd>
                        </div>
                        <div>
                            <dt className={summary}>{__('admin.sign_in_providers.set_up_two_factor')}</dt>
                            <dd>{__.choice('admin.sign_in_providers.count_users', peopleWithTwoFactor, { count: peopleWithTwoFactor })}</dd>
                        </div>
                    </dl>
                )}
            </section>

            <div className="mt-10 mb-4 flex flex-wrap items-end justify-between gap-4">
                <div>
                    <Heading size="lg" level={2}>
                        {__('common.sign_in_providers')}
                    </Heading>
                    <Text className="mt-1">{__('admin.sign_in_providers.let_people_sign_in_with')}</Text>
                </div>
                <Button variant="outline" icon="plus" onClick={create} data-test="add-provider">
                    {__('admin.sign_in_providers.add_provider')}
                </Button>
            </div>

            <div className="space-y-3">
                {providers.length ? (
                    providers.map((item) => (
                        <div key={item.id} className="rounded-lg border border-zinc-200 dark:border-zinc-700" data-test={`provider-${item.slug}`}>
                            <div className="flex flex-wrap items-center justify-between gap-3 px-5 pt-5 pb-4">
                                <div className="min-w-0">
                                    <div className="flex items-center gap-2">
                                        <span className="font-medium">{item.name}</span>
                                        {statusBadge(item.enabled)}
                                    </div>
                                    <div className="mt-1 truncate font-mono text-xs text-zinc-500 dark:text-zinc-400">{item.issuer}</div>
                                </div>
                                <Button size="sm" variant="outline" render={<Link href={item.url} />} nativeButton={false} data-test={`manage-${item.slug}`}>
                                    {__('admin.sign_in_providers.manage')}
                                </Button>
                            </div>

                            <dl className="grid grid-cols-2 gap-3 border-t border-zinc-100 px-5 pt-4 pb-5 text-sm md:grid-cols-4 dark:border-zinc-800">
                                <div>
                                    <dt className={summary}>{__('admin.sign_in_providers.email_domains')}</dt>
                                    <dd>
                                        {item.firstDomain === null ? (
                                            <span className={muted}>{__('admin.sign_in_providers.any')}</span>
                                        ) : (
                                            <>
                                                {item.firstDomain}
                                                {item.moreDomains > 0 && (
                                                    <>
                                                        {' '}
                                                        <span className={muted}>{__('admin.sign_in_providers.plus_count', { count: item.moreDomains })}</span>
                                                    </>
                                                )}
                                            </>
                                        )}
                                        {item.pendingDomains && (
                                            <span
                                                className="ms-1 inline-block size-2 rounded-full bg-amber-500 align-middle"
                                                title={__('admin.sign_in_providers.a_domain_is_waiting_on')}
                                                aria-label={__('admin.sign_in_providers.a_domain_is_waiting_on')}
                                                data-test="pending-domains"
                                            />
                                        )}
                                    </dd>
                                </div>
                                <div>
                                    <dt className={summary}>{__('admin.sign_in_providers.new_people')}</dt>
                                    <dd>{item.createsAccounts ? __('admin.sign_in_providers.get_an_account') : __('admin.sign_in_providers.need_an_invitation')}</dd>
                                </div>
                                <div>
                                    <dt className={summary}>{__('admin.sign_in_providers.linked_users')}</dt>
                                    <dd>{item.linkedUsers}</dd>
                                </div>
                                <div>
                                    <dt className={summary}>{__('delegated_access.title')}</dt>
                                    <dd>
                                        {item.delegatedAccesses === 0 ? (
                                            <span className={muted}>{__('admin.sign_in_providers.none')}</span>
                                        ) : (
                                            <>
                                                {__.choice('admin.sign_in_providers.count_services', item.delegatedAccesses, { count: item.delegatedAccesses })}{' '}
                                                <span className={item.ready < item.linkedUsers ? 'text-amber-700 dark:text-amber-300' : muted}>
                                                    · {__('admin.sign_in_providers.ready_of_total', { ready: item.ready, total: item.linkedUsers })}
                                                </span>
                                            </>
                                        )}
                                    </dd>
                                </div>
                            </dl>
                        </div>
                    ))
                ) : (
                    <div className="rounded-lg border border-dashed border-zinc-300 p-6 text-center text-sm text-zinc-500 dark:border-zinc-600 dark:text-zinc-400">
                        {__('admin.sign_in_providers.no_sign_in_providers_yet')}
                    </div>
                )}
            </div>

            <Dialog open={passwordOpen} onOpenChange={setPasswordOpen}>
                <DialogContent className="md:w-xl">
                    <form onSubmit={saveSignInMethods} className="space-y-6">
                        <DialogTitle render={<Heading size="lg" />}>{__('admin.sign_in_providers.email_and_password')}</DialogTitle>

                        <Switch
                            checked={methods.data.passwordSignIn}
                            onCheckedChange={(checked) => methods.setData('passwordSignIn', checked)}
                            label={__('admin.sign_in_providers.password_sign_in')}
                            description={__('admin.sign_in_providers.people_sign_in_with_their')}
                            error={methods.errors.passwordSignIn}
                            data-test="password-sign-in"
                        />

                        {methods.data.passwordSignIn && (
                            <div className="space-y-3 border-t border-zinc-100 pt-6 dark:border-zinc-800">
                                <div>
                                    <Heading>{__('common.two_factor_authentication')}</Heading>
                                    <Text size="sm" className="mt-1">
                                        {__('admin.sign_in_providers.for_password_sign_ins_ignored')}
                                    </Text>
                                </div>
                                <RadioGroup
                                    value={methods.data.twoFactor}
                                    onValueChange={(value) => methods.setData('twoFactor', String(value))}
                                    variant="segmented"
                                    aria-label={__('common.two_factor_authentication')}
                                    error={methods.errors.twoFactor}
                                    data-test="two-factor-policy"
                                >
                                    {twoFactorPolicies.map((policy) => (
                                        <Radio key={policy.value} value={policy.value}>
                                            {policy.label}
                                        </Radio>
                                    ))}
                                </RadioGroup>
                                {methods.data.twoFactor === 'required' ? (
                                    <Text size="sm">{__('admin.sign_in_providers.people_without_it_set_it')}</Text>
                                ) : methods.data.twoFactor === 'disabled' && peopleWithTwoFactor > 0 ? (
                                    <Text size="sm">{__.choice('admin.sign_in_providers.count_people_have_it_set', peopleWithTwoFactor, { count: peopleWithTwoFactor })}</Text>
                                ) : null}
                            </div>
                        )}

                        <div className="flex justify-end gap-2">
                            <DialogClose render={<Button variant="ghost" />}>{__('common.cancel')}</DialogClose>
                            <Button type="submit" variant="primary" loading={methods.processing} data-test="save-sign-in-methods">
                                {__('common.save')}
                            </Button>
                        </div>
                    </form>
                </DialogContent>
            </Dialog>

            <Dialog open={providerOpen} onOpenChange={setProviderOpen}>
                <DialogContent className="md:w-xl">
                    <form onSubmit={saveProvider} className="space-y-6">
                        <DialogTitle render={<Heading size="lg" />}>{__('admin.sign_in_providers.add_sign_in_provider')}</DialogTitle>

                        <SignInProviderFields form={provider} callbackUrl={newProvider.callbackUrl} editing={false} canCreateAccounts={false} createAccountsHint={newProvider.createAccountsHint} />

                        <div className="flex justify-end gap-2">
                            <DialogClose render={<Button variant="ghost" />}>{__('common.cancel')}</DialogClose>
                            <Button type="submit" variant="primary" loading={provider.processing} data-test="save-provider">
                                {__('admin.sign_in_providers.add_provider')}
                            </Button>
                        </div>
                    </form>
                </DialogContent>
            </Dialog>
        </AdminLayout>
    );
}
