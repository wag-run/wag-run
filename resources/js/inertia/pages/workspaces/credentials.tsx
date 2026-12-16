import { Link, router, useForm } from '@inertiajs/react';
import { useState, type FormEvent } from 'react';
import { useConfirm } from '@/components/confirm';
import { PageHeading } from '@/components/page-heading';
import { RevealableValue } from '@/components/revealable-value';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Dialog, DialogClose, DialogContent, DialogTitle } from '@/components/ui/dialog';
import { Heading } from '@/components/ui/heading';
import { Input } from '@/components/ui/input';
import { Select, SelectOption } from '@/components/ui/select';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { Text } from '@/components/ui/text';
import { Textarea } from '@/components/ui/textarea';
import { Tooltip, TooltipContent, TooltipTrigger } from '@/components/ui/tooltip';
import { useTrans } from '@/lib/i18n';
import { cn } from '@/lib/utils';

/** flux:table's sticky on the last column: it stays in view while the table scrolls sideways. */
const stickyLast = 'z-10 last:sticky last:right-0 last:after:pointer-events-none last:after:absolute last:after:inset-y-0 last:after:left-0 last:after:w-8 last:after:-translate-x-full';

type TypeField = {
    name: string;
    label: string;
    type: string;
    secret: boolean;
    multiline: boolean;
    help: string | null;
    options: Array<{ value: string; label: string }>;
};

type CredentialType = {
    key: string;
    label: string;
    description: string;
    fields: TypeField[];
    defaults: Record<string, string | null>;
    isOAuth: boolean;
    connectsWithoutDetails: boolean;
    isConfigured: boolean;
    environmentKeys: string | null;
    callbackUrl: string | null;
};

type ShownField = { name: string; label: string; secret: boolean; value: string | null; isSelect: boolean; revealUrl: string | null };

type Credential = {
    id: string;
    description: string;
    type: string;
    typeLabel: string;
    fields: ShownField[];
    isOAuth: boolean;
    connected: boolean;
    account: string | null;
    usedBy: Array<{ id: string; name: string; url: string }>;
    connectUrl: string | null;
    updateUrl: string;
    destroyUrl: string;
    editConfig: Record<string, string | null> | null;
};

type Props = {
    canManage: boolean;
    oauthStatus: string | null;
    oauthError: string | null;
    credentials: Credential[];
    types: Record<string, CredentialType>;
    creatableTypes: string[];
    storeUrl: string;
    connectUrl: string;
};

type FormData = { type: string; description: string; config: Record<string, string> };

/** Config values as the form edits them: text, with nothing as ''. */
function asText(config: Record<string, string | null> | null | undefined): Record<string, string> {
    return Object.fromEntries(Object.entries(config ?? {}).map(([name, value]) => [name, value ?? '']));
}

export default function WorkspaceCredentials({ canManage, oauthStatus, oauthError, credentials, types, creatableTypes, storeUrl, connectUrl }: Props) {
    const __ = useTrans();
    const confirm = useConfirm();
    const [open, setOpen] = useState(false);
    const [editing, setEditing] = useState<Credential | null>(null);
    const form = useForm<FormData>({ type: 'api_token', description: '', config: asText(types.api_token?.defaults) });
    const connecting = useForm({ type: '' });

    const selectedType = types[form.data.type] ?? types.api_token;
    const connectsNewAccount = ! editing && selectedType.isOAuth && selectedType.connectsWithoutDetails;
    const typeOptions = editing && ! creatableTypes.includes(editing.type) ? [...creatableTypes, editing.type] : creatableTypes;

    const create = () => {
        form.clearErrors();
        form.setData({ type: 'api_token', description: '', config: asText(types.api_token?.defaults) });
        setEditing(null);
        setOpen(true);
    };

    const edit = (credential: Credential) => {
        form.clearErrors();
        form.setData({ type: credential.type, description: credential.description ?? '', config: asText(credential.editConfig) });
        setEditing(credential);
        setOpen(true);
    };

    const changeType = (type: string) => {
        form.setData({ ...form.data, type, config: asText((types[type] ?? types.api_token).defaults) });
        form.clearErrors();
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

    const connect = () => {
        connecting.transform(() => ({ type: form.data.type }));
        connecting.post(connectUrl);
    };

    const destroy = async (credential: Credential) => {
        if (await confirm({ title: __('workspaces.credentials.delete_credential'), message: __('workspaces.credentials.delete_this_credential_workflows'), confirm: __('common.delete') })) {
            router.delete(credential.destroyUrl, { preserveScroll: true });
        }
    };

    const setConfig = (name: string, value: string) => form.setData('config', { ...form.data.config, [name]: value });
    const configError = (name: string) => (form.errors as Record<string, string | undefined>)[`config.${name}`];
    const secretDescription = (field: TypeField) => (editing ? __('common.leave_empty_to_keep_the') : (field.help ?? undefined));

    return (
        <section className="w-full">
            <PageHeading
                heading={__('common.credentials')}
                subheading={__('workspaces.credentials.reusable_credentials_this_workspace_s')}
                actions={canManage && (
                    <Button variant="primary" icon="plus" onClick={create}>{__('workspaces.credentials.add_credential')}</Button>
                )}
            />

            {oauthStatus && <Callout className="mb-4" variant="success" icon="check-circle" heading={oauthStatus} data-test="oauth-status" />}
            {oauthError && <Callout className="mb-4" variant="danger" icon="exclamation-triangle" heading={__('oauth.could_not_connect')} text={oauthError} data-test="oauth-error" />}

            <Table>
                <TableHeader>
                    <TableRow>
                        <TableHead>{__('common.description')}</TableHead>
                        <TableHead>{__('common.type')}</TableHead>
                        <TableHead>{__('common.settings')}</TableHead>
                        <TableHead>{__('common.used_by')}</TableHead>
                        <TableHead className={cn(stickyLast, 'bg-white dark:bg-zinc-800')} />
                    </TableRow>
                </TableHeader>
                <TableBody>
                    {credentials.length ? (
                        credentials.map((credential) => (
                            <TableRow key={credential.id}>
                                <TableCell className="min-w-32 whitespace-normal">
                                    <span className="font-medium text-zinc-800 wrap-anywhere dark:text-white">{credential.description}</span>
                                </TableCell>
                                <TableCell><Badge size="sm">{credential.typeLabel}</Badge></TableCell>
                                <TableCell className="min-w-64 whitespace-normal">
                                    <dl className="grid max-w-md grid-cols-[auto_minmax(0,1fr)] items-center gap-x-3 gap-y-1 text-sm">
                                        {credential.fields.map((field) => (
                                            <FieldRow key={field.name} label={field.label}>
                                                {field.secret ? (
                                                    canManage && field.revealUrl ? (
                                                        <RevealableValue revealUrl={field.revealUrl} canReveal />
                                                    ) : (
                                                        <span className="font-mono">••••••••••••</span>
                                                    )
                                                ) : field.isSelect ? (
                                                    field.value
                                                ) : (
                                                    <span className="font-mono">{field.value}</span>
                                                )}
                                            </FieldRow>
                                        ))}
                                        {credential.isOAuth && (
                                            <FieldRow label={__('oauth.account')}>
                                                {credential.connected ? (
                                                    <span data-test="oauth-account">{credential.account ?? __('oauth.connected_short')}</span>
                                                ) : (
                                                    <Badge size="sm" variant="amber">{__('oauth.not_connected_short')}</Badge>
                                                )}
                                            </FieldRow>
                                        )}
                                    </dl>
                                </TableCell>
                                <TableCell data-test="credential-usage">
                                    {credential.usedBy.length === 0 ? (
                                        <Badge size="sm" variant="zinc">{__('common.unused')}</Badge>
                                    ) : (
                                        <Tooltip>
                                            <TooltipTrigger render={<Badge render={<button type="button" />} size="sm" variant="blue" icon="share" />}>
                                                {__.choice('workspaces.credentials.workflow_count', credential.usedBy.length, { count: credential.usedBy.length })}
                                            </TooltipTrigger>
                                            <TooltipContent className="max-w-xs">
                                                <ul className="space-y-0.5">
                                                    {credential.usedBy.map((workflow) => (
                                                        <li key={workflow.id}>
                                                            <Link href={workflow.url} className="wrap-anywhere hover:underline">{workflow.name}</Link>
                                                        </li>
                                                    ))}
                                                </ul>
                                            </TooltipContent>
                                        </Tooltip>
                                    )}
                                </TableCell>
                                <TableCell align="end" className={cn(stickyLast, 'whitespace-nowrap bg-white dark:bg-zinc-800')}>
                                    {canManage && (
                                        <>
                                            {credential.isOAuth && credential.connectUrl && (
                                                <Button
                                                    size="sm"
                                                    variant="ghost"
                                                    icon="arrow-path"
                                                    render={<a href={credential.connectUrl} />}
                                                    nativeButton={false}
                                                    tooltip={credential.connected ? __('oauth.reconnect') : __('oauth.connect')}
                                                    aria-label={credential.connected ? __('oauth.reconnect') : __('oauth.connect')}
                                                    data-test="oauth-connect"
                                                />
                                            )}
                                            {' '}
                                            <Button size="sm" variant="ghost" icon="pencil-square" onClick={() => edit(credential)} aria-label={__('common.edit')} />
                                            {' '}
                                            <Button size="sm" variant="ghost" icon="trash" onClick={() => destroy(credential)} aria-label={__('common.delete')} />
                                        </>
                                    )}
                                </TableCell>
                            </TableRow>
                        ))
                    ) : (
                        <TableRow>
                            <TableCell colSpan={5} className="text-center text-zinc-500">{__('workspaces.credentials.no_credentials_yet')}</TableCell>
                        </TableRow>
                    )}
                </TableBody>
            </Table>

            <Dialog open={open} onOpenChange={setOpen}>
                <DialogContent className="md:w-lg">
                    <form onSubmit={save} className="space-y-6">
                        <DialogTitle render={<Heading size="lg" />}>{editing ? __('workspaces.credentials.edit_credential') : __('workspaces.credentials.add_credential')}</DialogTitle>

                        <Select value={form.data.type} onChange={(event) => changeType(event.target.value)} label={__('common.type')} disabled={!! editing} error={form.errors.type}>
                            {typeOptions.map((key) => (
                                <SelectOption key={key} value={key}>{types[key]?.label}</SelectOption>
                            ))}
                        </Select>
                        <Text className="-mt-4 text-sm">{selectedType.description}</Text>

                        {connectsNewAccount ? (
                            selectedType.isConfigured ? (
                                <>
                                    <Text className="text-sm">{__('oauth.connect_from_here', { provider: selectedType.label })}</Text>
                                    <div className="flex justify-end gap-2">
                                        <DialogClose render={<Button variant="ghost" />}>{__('common.cancel')}</DialogClose>
                                        <Button variant="primary" icon="link" onClick={connect} loading={connecting.processing} data-test="connect-account">
                                            {__('workflows.editor.connect_provider', { provider: selectedType.label })}
                                        </Button>
                                    </div>
                                </>
                            ) : (
                                <>
                                    <Callout
                                        variant="warning"
                                        icon="exclamation-triangle"
                                        heading={__('workflows.editor.provider_not_set_up', { provider: selectedType.label, keys: selectedType.environmentKeys ?? '' })}
                                        data-test="oauth-not-set-up"
                                    />
                                    <div className="flex justify-end">
                                        <DialogClose render={<Button variant="ghost" />}>{__('common.cancel')}</DialogClose>
                                    </div>
                                </>
                            )
                        ) : (
                            <>
                                <Input
                                    value={form.data.description}
                                    onChange={(event) => form.setData('description', event.target.value)}
                                    label={__('common.description')}
                                    placeholder={__('workspaces.credentials.description_placeholder')}
                                    error={form.errors.description}
                                    required
                                />

                                {selectedType.fields.map((field) => (
                                    <div key={`${form.data.type}-${field.name}`}>
                                        {field.type === 'select' ? (
                                            <Select value={form.data.config[field.name] ?? ''} onChange={(event) => setConfig(field.name, event.target.value)} label={field.label} error={configError(field.name)}>
                                                {field.options.map((option) => (
                                                    <SelectOption key={option.value} value={option.value}>{option.label}</SelectOption>
                                                ))}
                                            </Select>
                                        ) : field.secret && field.multiline ? (
                                            <Textarea
                                                value={form.data.config[field.name] ?? ''}
                                                onChange={(event) => setConfig(field.name, event.target.value)}
                                                rows={6}
                                                className="font-mono text-xs"
                                                spellCheck={false}
                                                autoComplete="off"
                                                label={field.label}
                                                description={secretDescription(field)}
                                                error={configError(field.name)}
                                            />
                                        ) : field.secret ? (
                                            <Input
                                                value={form.data.config[field.name] ?? ''}
                                                onChange={(event) => setConfig(field.name, event.target.value)}
                                                type="password"
                                                viewable
                                                autoComplete="off"
                                                label={field.label}
                                                description={secretDescription(field)}
                                                error={configError(field.name)}
                                            />
                                        ) : (
                                            <Input
                                                value={form.data.config[field.name] ?? ''}
                                                onChange={(event) => setConfig(field.name, event.target.value)}
                                                type={field.type === 'url' ? 'url' : 'text'}
                                                label={field.label}
                                                description={field.help ?? undefined}
                                                error={configError(field.name)}
                                            />
                                        )}
                                    </div>
                                ))}

                                {selectedType.isOAuth && (
                                    <>
                                        <Text className="text-sm">{__('oauth.after_saving_you_go_to', { provider: selectedType.label })}</Text>
                                        {selectedType.callbackUrl && (
                                            <Input label={__('oauth.callback_url')} value={selectedType.callbackUrl} readOnly copyable description={__('oauth.register_this_callback_url')} />
                                        )}
                                    </>
                                )}

                                <div className="flex justify-end gap-2">
                                    <DialogClose render={<Button variant="ghost" />}>{__('common.cancel')}</DialogClose>
                                    <Button type="submit" variant="primary" loading={form.processing}>{__('common.save')}</Button>
                                </div>
                            </>
                        )}
                    </form>
                </DialogContent>
            </Dialog>
        </section>
    );
}

function FieldRow({ label, children }: { label: string; children: React.ReactNode }) {
    return (
        <>
            <dt className="whitespace-nowrap text-zinc-500">{label}</dt>
            <dd className="min-w-0 wrap-anywhere">{children}</dd>
        </>
    );
}
