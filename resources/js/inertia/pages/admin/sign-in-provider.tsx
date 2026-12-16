import { Link, router, useForm, usePage } from '@inertiajs/react';
import { useEffect, useState, type FormEvent } from 'react';
import { SignInProviderFields, type ProviderForm } from '@/components/admin/sign-in-provider-fields';
import { useConfirm } from '@/components/confirm';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Callout, CalloutText } from '@/components/ui/callout';
import { Checkbox, CheckboxGroup } from '@/components/ui/checkbox';
import { Dialog, DialogClose, DialogContent, DialogTitle } from '@/components/ui/dialog';
import { Field, FieldError, Label } from '@/components/ui/field';
import { Heading } from '@/components/ui/heading';
import { Input } from '@/components/ui/input';
import { TextLink } from '@/components/ui/link';
import { Radio, RadioGroup } from '@/components/ui/radio-group';
import { Switch } from '@/components/ui/switch';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { Text } from '@/components/ui/text';
import { Textarea } from '@/components/ui/textarea';
import { AdminLayout } from '@/layouts/admin-layout';
import { useTrans } from '@/lib/i18n';

type Provider = {
    id: string;
    name: string;
    enabled: boolean;
    issuer: string;
    clientId: string;
    scopes: string;
    createsAccounts: boolean;
    trustEmail: boolean;
    callbackUrl: string;
};

type Domain = {
    id: string;
    domain: string;
    verified: boolean;
    recordMissingSince: string | null;
    verificationRemovedOn: string | null;
    txtRecordName: string | null;
    txtRecordValue: string | null;
    checkUrl: string;
    deleteUrl: string;
};

type Entry = {
    id: string;
    name: string;
    description: string | null;
    method: string;
    methodLabel: string;
    addresses: string[];
    audience: string | null;
    resource: string | null;
    scopes: string | null;
    workspaceIds: string[] | null;
    used: number;
    updateUrl: string;
    deleteUrl: string;
};

type DelegatedAccess = {
    entries: Entry[];
    readiness: { ready: number; total: number };
    workspaces: Array<{ id: string; name: string }>;
    methods: Array<{ value: string; label: string; help: string; usesAudience: boolean }>;
    storeUrl: string;
    tryUrl: string;
};

type Props = {
    selfHosted: boolean;
    provider: Provider;
    form: Omit<ProviderForm, 'clientSecret' | 'enabled'>;
    canCreateAccounts: boolean;
    createAccountsHint: string;
    domains: Domain[];
    delegatedAccess: DelegatedAccess;
    urls: { back: string; update: string; enabled: string; test: string; delete: string; addDomain: string };
};

export default function AdminSignInProvider({ selfHosted, provider, form: saved, canCreateAccounts, createAccountsHint, domains, delegatedAccess, urls }: Props) {
    const __ = useTrans();
    const confirm = useConfirm();
    const { errors } = usePage<{ errors: Record<string, string> }>().props;
    const [editOpen, setEditOpen] = useState(false);
    const [addingDomain, setAddingDomain] = useState(false);
    const [verifyingId, setVerifyingId] = useState<string | null>(null);
    const form = useForm<ProviderForm>({ ...saved, clientSecret: '', enabled: provider.enabled });
    const domainForm = useForm({ newDomain: '' });

    const openEdit = () => {
        form.setData({ ...saved, clientSecret: '', enabled: provider.enabled });
        form.clearErrors();
        setEditOpen(true);
    };

    const save = (event: FormEvent) => {
        event.preventDefault();
        // The switch beside the name turns the provider on and off, so the form leaves it alone.
        form.transform(({ enabled: _enabled, ...data }) => data);
        form.put(urls.update, { preserveScroll: true, onSuccess: () => setEditOpen(false) });
    };

    // The switch asks first; it sends nothing until the dialog is confirmed, and stays as it was if it's cancelled.
    const toggle = async (on: boolean) => {
        const ok = await confirm(
            on
                ? { title: __('admin.sign_in_providers.turn_on_name', { name: provider.name }), message: __('admin.sign_in_providers.turn_on_name_message', { name: provider.name }), confirm: __('admin.sign_in_providers.turn_on') }
                : { title: __('admin.sign_in_providers.turn_off_name', { name: provider.name }), message: __('admin.sign_in_providers.turn_off_name_message', { name: provider.name }), confirm: __('admin.sign_in_providers.turn_off'), danger: true },
        );

        if (ok) {
            router.patch(urls.enabled, { enabled: on }, { preserveScroll: true });
        }
    };

    const remove = async () => {
        if (await confirm({ title: __('admin.sign_in_providers.delete_sign_in_provider'), message: __('admin.sign_in_providers.delete_name_people_who_signed', { name: provider.name }), confirm: __('common.delete'), danger: true })) {
            router.delete(urls.delete);
        }
    };

    const addDomain = (event: FormEvent) => {
        event.preventDefault();
        domainForm.post(urls.addDomain, {
            preserveScroll: true,
            onSuccess: () => {
                domainForm.reset();
                setAddingDomain(false);
            },
        });
    };

    const removeDomain = async (domain: Domain) => {
        if (
            domain.verified &&
            ! (await confirm({
                title: __('admin.sign_in_providers.remove_verified_domain'),
                message: __(selfHosted ? 'admin.sign_in_providers.remove_domain_name_from_provider' : 'admin.sign_in_providers.remove_domain_name_from_provider_hosted', { domain: domain.domain, provider: provider.name }),
                confirm: __('common.remove'),
                danger: true,
            }))
        ) {
            return;
        }

        router.delete(domain.deleteUrl, { preserveScroll: true });
    };

    const checkDomain = (domain: Domain) => router.post(domain.checkUrl, {}, { preserveScroll: true, onSuccess: () => setVerifyingId(null) });

    const verifying = domains.find((domain) => domain.id === verifyingId && ! domain.verified);
    const label = 'text-xs text-zinc-500 dark:text-zinc-400';

    return (
        <AdminLayout
            heading={provider.name}
            back={
                <TextLink variant="subtle" render={<Link href={urls.back} />}>
                    ← {__('admin.sign_in_providers.return_to_sign_in')}
                </TextLink>
            }
            badge={
                provider.enabled ? (
                    <Badge size="sm" variant="green">
                        {__('common.enabled')}
                    </Badge>
                ) : (
                    <Badge size="sm">{__('common.disabled')}</Badge>
                )
            }
            details={<div className="font-mono text-xs text-zinc-500 dark:text-zinc-400">{provider.issuer}</div>}
            actions={
                <>
                    <Button
                        size="sm"
                        variant="ghost"
                        icon="signal"
                        onClick={() => router.post(urls.test, {}, { preserveScroll: true })}
                        tooltip={__('admin.sign_in_providers.check_discovery')}
                        aria-label={__('admin.sign_in_providers.check_discovery_help', { name: provider.name })}
                        data-test="check-discovery"
                    />
                    <Switch checked={provider.enabled} onCheckedChange={toggle} aria-label={__('admin.sign_in_providers.name_sign_in', { name: provider.name })} data-test="provider-enabled" />
                </>
            }
        >
            <div className="space-y-4">
                <section className="rounded-lg border border-zinc-200 p-5 dark:border-zinc-700" data-test="provider-settings">
                    <div className="flex flex-wrap items-center justify-between gap-4">
                        <Heading>{__('common.settings')}</Heading>
                        <Button size="sm" variant="outline" icon="pencil-square" className="-my-1.5" onClick={openEdit} data-test="edit-provider">
                            {__('common.edit')}
                        </Button>
                    </div>
                    <dl className="mt-4 grid grid-cols-1 gap-4 text-sm sm:grid-cols-2 lg:grid-cols-4">
                        <div>
                            <dt className={label}>{__('common.client_id')}</dt>
                            <dd className="mt-1 font-mono text-xs break-all">{provider.clientId}</dd>
                        </div>
                        <div>
                            <dt className={label}>{__('common.scopes')}</dt>
                            <dd className="mt-1 font-mono text-xs break-all">{provider.scopes}</dd>
                        </div>
                        <div>
                            <dt className={label}>{__('admin.sign_in_providers.new_people')}</dt>
                            <dd className="mt-1">{provider.createsAccounts ? __('admin.sign_in_providers.get_an_account') : __('admin.sign_in_providers.need_an_invitation')}</dd>
                        </div>
                        <div>
                            <dt className={label}>{__('admin.sign_in_providers.trusts_email_addresses')}</dt>
                            <dd className="mt-1">{provider.trustEmail ? __('common.yes') : __('common.no')}</dd>
                        </div>
                        <div className="sm:col-span-2 lg:col-span-4">
                            <dt className={label}>{__('admin.sign_in_providers.redirect_uri')}</dt>
                            <dd className="mt-1 font-mono text-xs break-all">{provider.callbackUrl}</dd>
                        </div>
                    </dl>
                </section>

                <section id="email-domains" className="rounded-lg border border-zinc-200 p-5 dark:border-zinc-700" data-test="provider-domains">
                    <div className="mb-2 flex flex-wrap items-center justify-between gap-4">
                        <Heading>{__('admin.sign_in_providers.email_domains')}</Heading>
                        {! addingDomain && (
                            <Button size="sm" variant="outline" icon="plus" className="-my-1.5" onClick={() => setAddingDomain(true)} data-test="add-domain">
                                {__('admin.sign_in_providers.add_domain')}
                            </Button>
                        )}
                    </div>
                    <div className="space-y-6">
                        <Text className="max-w-2xl">{__('admin.sign_in_providers.name_accepts_only_email_addresses', { name: provider.name })}</Text>

                        {addingDomain && (
                            <form onSubmit={addDomain} className="flex items-start gap-2">
                                <div className="flex-1">
                                    <Input
                                        value={domainForm.data.newDomain}
                                        onChange={(event) => domainForm.setData('newDomain', event.target.value)}
                                        placeholder="acme.com"
                                        aria-label={__('admin.sign_in_providers.domain')}
                                        invalid={!! domainForm.errors.newDomain}
                                        autoFocus
                                    />
                                    <FieldError message={domainForm.errors.newDomain} />
                                </div>
                                <Button
                                    type="button"
                                    variant="ghost"
                                    onClick={() => {
                                        setAddingDomain(false);
                                        domainForm.clearErrors();
                                    }}
                                >
                                    {__('common.cancel')}
                                </Button>
                                <Button type="submit" variant="primary" loading={domainForm.processing} data-test="save-domain">
                                    {__('admin.sign_in_providers.add_domain')}
                                </Button>
                            </form>
                        )}

                        {! selfHosted && <Text>{__('admin.sign_in_providers.pending_domains_already_turn_away')}</Text>}

                        <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead>{__('admin.sign_in_providers.domain')}</TableHead>
                                    {! selfHosted && <TableHead>{__('common.status')}</TableHead>}
                                    <TableHead />
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {domains.length ? (
                                    domains.map((domain) => (
                                        <TableRow key={domain.id}>
                                            <TableCell>{domain.domain}</TableCell>
                                            {! selfHosted && (
                                                <TableCell>
                                                    {domain.verified && domain.recordMissingSince ? (
                                                        <>
                                                            <Badge size="sm" variant="amber" icon="exclamation-triangle" data-test={`record-missing-${domain.domain}`}>
                                                                {__('admin.sign_in_providers.record_missing_since_date', { date: domain.recordMissingSince })}
                                                            </Badge>
                                                            <Text size="sm" className="mt-1">
                                                                {__('admin.sign_in_providers.verification_is_removed_on', { date: domain.verificationRemovedOn ?? '' })}
                                                            </Text>
                                                        </>
                                                    ) : domain.verified ? (
                                                        <Badge size="sm" variant="green">
                                                            {__('admin.sign_in_providers.verified')}
                                                        </Badge>
                                                    ) : (
                                                        <Badge size="sm" variant="amber">
                                                            {__('admin.sign_in_providers.pending_verification')}
                                                        </Badge>
                                                    )}
                                                </TableCell>
                                            )}
                                            <TableCell align="end">
                                                {! domain.verified && (
                                                    <Button size="sm" variant="outline" onClick={() => setVerifyingId(verifyingId === domain.id ? null : domain.id)} data-test={`verify-${domain.domain}`}>
                                                        {verifyingId === domain.id ? __('admin.sign_in_providers.hide') : __('admin.sign_in_providers.verify')}
                                                    </Button>
                                                )}{' '}
                                                <Button size="sm" variant="ghost" icon="trash" onClick={() => removeDomain(domain)} aria-label={__('admin.sign_in_providers.remove_domain', { domain: domain.domain })} />
                                            </TableCell>
                                        </TableRow>
                                    ))
                                ) : (
                                    <TableRow>
                                        <TableCell colSpan={3} className="text-center text-zinc-500">
                                            {__('admin.sign_in_providers.no_domains_name_accepts_any', { name: provider.name })}
                                        </TableCell>
                                    </TableRow>
                                )}
                            </TableBody>
                        </Table>

                        {verifying && (
                            <div className="space-y-3 rounded-lg border border-zinc-200 p-4 dark:border-zinc-700">
                                <Heading>{__('admin.sign_in_providers.verify_domain', { domain: verifying.domain })}</Heading>
                                <Text>{__('admin.sign_in_providers.add_this_txt_record_at', { domain: verifying.domain })}</Text>
                                <Input label={__('common.name')} value={verifying.txtRecordName ?? ''} readOnly copyable />
                                <Input label={__('common.value')} value={verifying.txtRecordValue ?? ''} readOnly copyable />
                                <div className="flex flex-wrap items-center gap-3">
                                    <Button size="sm" variant="primary" onClick={() => checkDomain(verifying)} data-test="check-domain">
                                        {__('common.check_now')}
                                    </Button>
                                    <FieldError message={errors.verify} />
                                </div>
                            </div>
                        )}
                    </div>
                </section>

                <section id="delegated-access" className="rounded-lg border border-zinc-200 p-5 dark:border-zinc-700" data-test="provider-delegated-access">
                    <DelegatedAccessSection providerName={provider.name} {...delegatedAccess} />
                </section>

                <section className="flex flex-wrap items-center justify-between gap-4 rounded-lg border border-zinc-200 p-5 dark:border-zinc-700">
                    <div>
                        <Heading>{__('admin.sign_in_providers.delete_provider')}</Heading>
                        <Text className="mt-2">{__('admin.sign_in_providers.delete_name_people_who_signed', { name: provider.name })}</Text>
                    </div>
                    <Button size="sm" variant="danger" onClick={remove} data-test="delete-provider">
                        {__('common.delete')}
                    </Button>
                </section>
            </div>

            <Dialog open={editOpen} onOpenChange={setEditOpen}>
                <DialogContent className="md:w-xl">
                    <form onSubmit={save} className="space-y-6">
                        <DialogTitle render={<Heading size="lg" />}>{__('admin.sign_in_providers.edit_sign_in_provider')}</DialogTitle>

                        <SignInProviderFields form={form} callbackUrl={provider.callbackUrl} editing canCreateAccounts={canCreateAccounts} createAccountsHint={createAccountsHint} withEnabled={false} />

                        <div className="flex justify-end gap-2">
                            <DialogClose render={<Button variant="ghost" />}>{__('common.cancel')}</DialogClose>
                            <Button type="submit" variant="primary" loading={form.processing} data-test="save-provider">
                                {__('common.save')}
                            </Button>
                        </div>
                    </form>
                </DialogContent>
            </Dialog>
        </AdminLayout>
    );
}

type EntryForm = {
    name: string;
    description: string;
    method: string;
    scopes: string;
    audience: string;
    resource: string;
    addresses: string;
    allWorkspaces: boolean;
    workspaceIds: string[];
};

const emptyEntry: EntryForm = {
    name: '',
    description: '',
    method: 'refresh_token',
    scopes: '',
    audience: '',
    resource: '',
    addresses: '',
    allWorkspaces: true,
    workspaceIds: [],
};

/**
 * The Delegated access section (pages/admin/⚡delegated-access): the
 * services runs may call as the members who sign in with the provider.
 */
function DelegatedAccessSection({ providerName, entries, readiness, workspaces, methods, storeUrl, tryUrl }: DelegatedAccess & { providerName: string }) {
    const __ = useTrans();
    const confirm = useConfirm();
    const [open, setOpen] = useState(false);
    const [editing, setEditing] = useState<Entry | null>(null);
    const form = useForm<EntryForm>(emptyEntry);
    const tryForm = useForm<EntryForm & { editingId: string | null }>({ ...emptyEntry, editingId: null });

    // What "Try it as me" got comes once, as flash data, and holds until the form changes.
    const flashed = (usePage().flash as { tried?: { ok: boolean; message: string } } | undefined)?.tried;
    const [tried, setTried] = useState<{ ok: boolean; message: string } | null>(null);
    const dataKey = JSON.stringify(form.data);

    useEffect(() => setTried(null), [dataKey]);

    useEffect(() => {
        if (flashed) {
            setTried(flashed);
        }
    }, [flashed]);

    const method = methods.find((option) => option.value === form.data.method);

    const create = () => {
        setEditing(null);
        form.setData(emptyEntry);
        form.clearErrors();
        setOpen(true);
    };

    const edit = (entry: Entry) => {
        setEditing(entry);
        form.setData({
            name: entry.name,
            description: entry.description ?? '',
            method: entry.method,
            scopes: entry.scopes ?? '',
            audience: entry.audience ?? '',
            resource: entry.resource ?? '',
            addresses: entry.addresses.join('\n'),
            allWorkspaces: entry.workspaceIds === null,
            workspaceIds: entry.workspaceIds ?? [],
        });
        form.clearErrors();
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

    // Try the form as it is, without saving; its problems show under its fields.
    const tryAsMe = () => {
        tryForm.setData({ ...form.data, editingId: editing?.id ?? null });
        tryForm.transform(() => ({ ...form.data, editingId: editing?.id ?? null }));
        tryForm.post(tryUrl, {
            preserveScroll: true,
            preserveState: true,
            onError: (errors) => form.setError(errors as Partial<Record<keyof EntryForm, string>>),
            onSuccess: () => form.clearErrors(),
        });
    };

    const remove = async (entry: Entry) => {
        if (await confirm({ title: __('delegated_access.admin.delete_title'), message: __('delegated_access.admin.delete_message', { name: entry.name }), confirm: __('common.delete'), danger: true })) {
            router.delete(entry.deleteUrl, { preserveScroll: true });
        }
    };

    const text = (name: 'name' | 'description' | 'scopes' | 'audience' | 'resource') => ({
        value: form.data[name],
        onChange: (event: React.ChangeEvent<HTMLInputElement>) => form.setData(name, event.target.value),
        error: form.errors[name],
    });

    const trimmedName = form.data.name.trim();
    const workspaceError = form.errors.workspaceIds ?? Object.entries(form.errors).find(([key]) => key.startsWith('workspaceIds.'))?.[1];

    return (
        <div>
            <div className="mb-2 flex flex-wrap items-center justify-between gap-4">
                <Heading>{__('delegated_access.title')}</Heading>
                <Button size="sm" variant="outline" icon="plus" className="-my-1.5" onClick={create} data-test="add-delegated-access">
                    {__('delegated_access.admin.add')}
                </Button>
            </div>
            <Text className="mb-4 max-w-2xl">{__('delegated_access.admin.subheading', { provider: providerName })}</Text>

            {entries.length > 0 && readiness.ready < readiness.total && (
                <Callout variant="warning" icon="exclamation-triangle" className="mb-4" data-test="readiness">
                    <CalloutText>{__.choice('delegated_access.admin.readiness', readiness.total, { ready: readiness.ready, total: readiness.total, provider: providerName })}</CalloutText>
                </Callout>
            )}

            <Table>
                <TableHeader>
                    <TableRow>
                        <TableHead>{__('common.name')}</TableHead>
                        <TableHead>{__('common.method')}</TableHead>
                        <TableHead>{__('delegated_access.admin.issues_tokens_for')}</TableHead>
                        <TableHead>{__('common.used_by')}</TableHead>
                        <TableHead />
                    </TableRow>
                </TableHeader>
                <TableBody>
                    {entries.length ? (
                        entries.map((entry) => (
                            <TableRow key={entry.id}>
                                <TableCell>
                                    <div className="font-medium">{entry.name}</div>
                                    {entry.description && <Text size="sm">{entry.description}</Text>}
                                </TableCell>
                                <TableCell>
                                    <Badge size="sm">{entry.methodLabel}</Badge>
                                </TableCell>
                                <TableCell className="max-w-xs break-all whitespace-normal">
                                    {entry.addresses.map((address) => (
                                        <div key={address} className="font-mono text-xs">
                                            {address}
                                        </div>
                                    ))}
                                    {entry.audience && <div className="font-mono text-xs">{entry.audience}</div>}
                                    {entry.scopes && <div className="font-mono text-xs text-zinc-500 dark:text-zinc-400">{entry.scopes}</div>}
                                </TableCell>
                                <TableCell>
                                    <span className={entry.used === 0 ? 'text-zinc-500 dark:text-zinc-400' : ''}>
                                        {entry.used === 0 ? __('delegated_access.admin.not_used_yet') : __.choice('delegated_access.admin.count_workflows', entry.used, { count: entry.used })}
                                    </span>
                                </TableCell>
                                <TableCell align="end">
                                    <Button size="sm" variant="ghost" icon="pencil-square" onClick={() => edit(entry)} aria-label={__('common.edit')} />{' '}
                                    <Button size="sm" variant="ghost" icon="trash" onClick={() => remove(entry)} aria-label={__('common.delete')} />
                                </TableCell>
                            </TableRow>
                        ))
                    ) : (
                        <TableRow>
                            <TableCell colSpan={5} className="text-center text-zinc-500">
                                {__('delegated_access.admin.none_yet')}
                            </TableCell>
                        </TableRow>
                    )}
                </TableBody>
            </Table>

            <Text size="sm" className="mt-4">
                {__('delegated_access.admin.footnote', { provider: providerName })}
            </Text>

            <Dialog open={open} onOpenChange={setOpen}>
                <DialogContent className="md:w-xl">
                    <form onSubmit={save} className="space-y-6">
                        <div>
                            <DialogTitle render={<Heading size="lg" />}>{editing ? __('delegated_access.admin.edit') : __('delegated_access.admin.add')}</DialogTitle>
                            <Text className="mt-1">{__('delegated_access.admin.for_provider', { provider: providerName })}</Text>
                        </div>

                        <Input
                            {...text('name')}
                            label={__('common.name')}
                            description={__('delegated_access.admin.name_help', { name: trimmedName !== '' ? trimmedName : __('delegated_access.admin.name_placeholder') })}
                            required
                        />
                        <Input {...text('description')} label={__('common.description')} description={__('delegated_access.admin.description_help')} />

                        <RadioGroup value={form.data.method} onValueChange={(value) => form.setData('method', String(value))} label={__('delegated_access.admin.how_to_get_a_token')} error={form.errors.method} data-test="method">
                            {methods.map((option) => (
                                <Radio key={option.value} value={option.value} label={option.label} description={option.help} />
                            ))}
                        </RadioGroup>

                        {method?.usesAudience && (
                            <>
                                <Input {...text('audience')} className="font-mono" label={__('delegated_access.admin.audience')} description={__('delegated_access.admin.audience_help')} placeholder="api://orders" required />
                                <Input {...text('resource')} className="font-mono" label={__('delegated_access.admin.resource')} description={__('delegated_access.admin.resource_help')} placeholder="https://orders.example.com" />
                            </>
                        )}

                        <Input
                            {...text('scopes')}
                            className="font-mono"
                            label={__('common.scopes')}
                            description={
                                form.data.method === 'google_scopes'
                                    ? __('delegated_access.admin.scopes_help_google')
                                    : form.data.method === 'token_exchange'
                                      ? __('delegated_access.admin.scopes_help_exchange')
                                      : __('delegated_access.admin.scopes_help')
                            }
                        />

                        <Textarea
                            className="font-mono"
                            rows={2}
                            value={form.data.addresses}
                            onChange={(event) => form.setData('addresses', event.target.value)}
                            label={__('delegated_access.admin.addresses')}
                            description={__('delegated_access.admin.addresses_help')}
                            placeholder="https://graph.microsoft.com"
                            error={form.errors.addresses}
                            required
                        />

                        <Field>
                            <Label>{__('delegated_access.admin.workspaces')}</Label>
                            <Switch checked={form.data.allWorkspaces} onCheckedChange={(checked) => form.setData('allWorkspaces', checked)} label={__('delegated_access.admin.all_workspaces')} />
                            {! form.data.allWorkspaces && (
                                <CheckboxGroup value={form.data.workspaceIds} onValueChange={(value) => form.setData('workspaceIds', value)} className="mt-3">
                                    {workspaces.map((workspace) => (
                                        <Checkbox key={workspace.id} value={workspace.id} label={workspace.name} />
                                    ))}
                                </CheckboxGroup>
                            )}
                            <FieldError message={workspaceError} />
                        </Field>

                        <div className="flex flex-wrap items-center gap-3 rounded-lg border border-zinc-200 p-3 dark:border-zinc-700">
                            <Button type="button" size="sm" variant="outline" onClick={tryAsMe} loading={tryForm.processing} data-test="try-as-me">
                                {__('delegated_access.admin.try_as_me')}
                            </Button>
                            {tried ? (
                                <Text size="sm" className={tried.ok ? 'text-green-700 dark:text-green-300' : 'text-red-700 dark:text-red-300'} data-test="try-result">
                                    {tried.message}
                                </Text>
                            ) : (
                                <Text size="sm">{__('delegated_access.admin.try_help')}</Text>
                            )}
                        </div>

                        <div className="flex justify-end gap-2">
                            <DialogClose render={<Button variant="ghost" />}>{__('common.cancel')}</DialogClose>
                            <Button type="submit" variant="primary" loading={form.processing} data-test="save-delegated-access">
                                {editing ? __('common.save') : __('delegated_access.admin.add')}
                            </Button>
                        </div>
                    </form>
                </DialogContent>
            </Dialog>
        </div>
    );
}
