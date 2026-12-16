import { router, useForm, usePage } from '@inertiajs/react';
import { useEffect, useState, type FormEvent } from 'react';
import { useConfirm } from '@/components/confirm';
import { Button } from '@/components/ui/button';
import { Callout } from '@/components/ui/callout';
import { Checkbox, CheckboxGroup } from '@/components/ui/checkbox';
import { Dialog, DialogClose, DialogContent, DialogTitle } from '@/components/ui/dialog';
import { Heading } from '@/components/ui/heading';
import { Input } from '@/components/ui/input';
import { Text } from '@/components/ui/text';
import { SettingsLayout } from '@/layouts/settings-layout';
import { useTrans } from '@/lib/i18n';

type Token = { id: string; name: string; scopes: string; created: string | null; expires: string | null; revokeUrl: string };
type App = { clientId: string; name: string | null; connected: string | null; disconnectUrl: string };

type Props = {
    managedBy: string | null;
    apiUrl: string;
    mcpUrl: string | null;
    scopes: Array<{ value: string; description: string }>;
    defaultScopes: string[];
    tokens: Token[];
    apps: App[];
    storeUrl: string;
};

export default function ApiTokenSettings({ managedBy, apiUrl, mcpUrl, scopes, defaultScopes, tokens, apps, storeUrl }: Props) {
    const __ = useTrans();
    const confirm = useConfirm();
    const form = useForm({ name: '', scopes: defaultScopes });
    const [creating, setCreating] = useState(false);

    // A new token comes once, as flash data, and shows in the dialog until it's closed.
    const flashed = (usePage().flash as { plainToken?: string } | undefined)?.plainToken;
    const [plainToken, setPlainToken] = useState<string | null>(null);

    useEffect(() => {
        if (flashed) {
            setPlainToken(flashed);
        }
    }, [flashed]);

    const create = (event: FormEvent) => {
        event.preventDefault();
        form.post(storeUrl, {
            preserveScroll: true,
            onSuccess: () => {
                // The new token's own dialog takes over from this one.
                setCreating(false);
                form.reset();
            },
        });
    };

    const openCreate = () => {
        form.reset();
        form.clearErrors();
        setCreating(true);
    };

    const revoke = async (token: Token) => {
        if (await confirm({ title: __('settings.api_tokens.revoke_token'), message: __('settings.api_tokens.anything_using_this_token'), confirm: __('common.revoke') })) {
            router.delete(token.revokeUrl, { preserveScroll: true });
        }
    };

    const disconnect = async (app: App) => {
        if (await confirm({ title: __('settings.api_tokens.disconnect_app'), message: __('settings.api_tokens.the_app_loses_access'), confirm: __('settings.api_tokens.disconnect') })) {
            router.delete(app.disconnectUrl, { preserveScroll: true });
        }
    };

    return (
        <SettingsLayout heading={__('settings.api_tokens.heading')} subheading={__('settings.api_tokens.subheading')} srHeading={__('settings.api_tokens.title')}>
            <div className="space-y-10">
                {managedBy && (
                    <Callout variant="secondary" icon="information-circle" data-test="managed-tokens-note" text={__('settings.api_tokens.this_is_a_managed_account', { name: managedBy })} />
                )}

                <div className="space-y-3">
                    <Input label={__('settings.api_tokens.api_url')} value={apiUrl} readOnly copyable />
                    {mcpUrl && <Input label={__('settings.api_tokens.mcp_server_url')} value={mcpUrl} readOnly copyable description={__('settings.api_tokens.add_this_url_to_an')} data-test="mcp-server-url" />}
                </div>

                <div className="space-y-3">
                    <div className="flex items-center justify-between gap-4">
                        <Heading>{__('settings.api_tokens.your_tokens')}</Heading>
                        <Button size="sm" variant="outline" icon="plus" className="-my-1.5" onClick={openCreate} data-test="open-create-token">
                            {__('settings.api_tokens.create_token')}
                        </Button>
                    </div>
                    {tokens.length ? (
                        tokens.map((token) => (
                            <div key={token.id} className="flex items-center justify-between gap-4">
                                <div>
                                    <Text className="font-medium text-zinc-800 dark:text-white">{token.name}</Text>
                                    <Text className="text-xs">
                                        {token.scopes} · {__('settings.api_tokens.created_ago', { ago: token.created ?? '' })}
                                        {token.expires && <> · {__('settings.api_tokens.expires_on', { date: token.expires })}</>}
                                    </Text>
                                </div>
                                <Button size="sm" variant="ghost" icon="trash" aria-label={__('common.revoke')} onClick={() => revoke(token)} />
                            </div>
                        ))
                    ) : (
                        <Text>{__('settings.api_tokens.no_tokens_yet')}</Text>
                    )}
                </div>

                <div className="space-y-3">
                    <Heading>{__('settings.api_tokens.connected_apps')}</Heading>
                    {apps.length ? (
                        apps.map((app) => (
                            <div key={app.clientId} className="flex items-center justify-between gap-4" data-test="connected-app">
                                <div>
                                    <Text className="font-medium text-zinc-800 dark:text-white">{app.name}</Text>
                                    <Text className="text-xs">{__('settings.api_tokens.connected_ago', { ago: app.connected ?? '' })}</Text>
                                </div>
                                <Button size="sm" variant="ghost" icon="x-mark" aria-label={__('settings.api_tokens.disconnect')} onClick={() => disconnect(app)} />
                            </div>
                        ))
                    ) : (
                        <Text>{__('settings.api_tokens.no_connected_apps')}</Text>
                    )}
                </div>
            </div>

            <Dialog open={creating} onOpenChange={setCreating}>
                <DialogContent className="md:w-xl">
                    <form onSubmit={create} className="space-y-6">
                        <DialogTitle render={<Heading size="lg" />}>{__('settings.api_tokens.create_token')}</DialogTitle>
                        <Input
                            value={form.data.name}
                            onChange={(event) => form.setData('name', event.target.value)}
                            label={__('common.name')}
                            placeholder={__('settings.api_tokens.name_placeholder')}
                            error={form.errors.name}
                            required
                        />
                        <CheckboxGroup
                            value={form.data.scopes}
                            onValueChange={(value) => form.setData('scopes', value)}
                            label={__('settings.api_tokens.access')}
                            error={form.errors.scopes ?? Object.entries(form.errors).find(([key]) => key.startsWith('scopes.'))?.[1]}
                        >
                            {scopes.map((scope) => (
                                <Checkbox key={scope.value} value={scope.value} label={scope.description} description={scope.value} />
                            ))}
                        </CheckboxGroup>
                        <Text className="text-xs">{__('settings.api_tokens.tokens_act_as_you')}</Text>
                        <div className="flex justify-end gap-2">
                            <DialogClose render={<Button variant="ghost" />}>{__('common.cancel')}</DialogClose>
                            <Button type="submit" variant="primary" loading={form.processing} data-test="create-token">
                                {__('settings.api_tokens.create_token')}
                            </Button>
                        </div>
                    </form>
                </DialogContent>
            </Dialog>

            <Dialog open={plainToken !== null} onOpenChange={(open) => !open && setPlainToken(null)}>
                <DialogContent className="md:w-lg">
                    <div className="space-y-4">
                        <DialogTitle render={<Heading size="lg" />}>{__('settings.api_tokens.token_created')}</DialogTitle>
                        <Text>{__('settings.api_tokens.copy_it_now')}</Text>
                        <Input value={plainToken ?? ''} readOnly copyable inputClassName="font-mono" data-test="plain-token" />
                        <div className="flex justify-end">
                            <DialogClose render={<Button variant="primary" />}>{__('common.done')}</DialogClose>
                        </div>
                    </div>
                </DialogContent>
            </Dialog>
        </SettingsLayout>
    );
}
