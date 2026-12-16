import { router } from '@inertiajs/react';
import { useConfirm } from '@/components/confirm';
import { Button } from '@/components/ui/button';
import { Heading } from '@/components/ui/heading';
import { Input } from '@/components/ui/input';
import { Text } from '@/components/ui/text';
import { SettingsLayout } from '@/layouts/settings-layout';
import { useTrans } from '@/lib/i18n';

type App = { clientId: string; name: string | null; connected: string | null; access: string | null; disconnectUrl: string };

type Props = {
    mcpUrl: string | null;
    apps: App[];
};

/**
 * Preferences → MCP servers: wag.run's own MCP server address, and the AI
 * assistants connected through OAuth, each with what it may do.
 */
export default function McpServerSettings({ mcpUrl, apps }: Props) {
    const __ = useTrans();
    const confirm = useConfirm();

    const disconnect = async (app: App) => {
        if (await confirm({ title: __('settings.mcp_servers.disconnect_app'), message: __('settings.mcp_servers.the_app_loses_access'), confirm: __('settings.mcp_servers.disconnect') })) {
            router.delete(app.disconnectUrl, { preserveScroll: true });
        }
    };

    return (
        <SettingsLayout heading={__('settings.mcp_servers.heading')} subheading={__('settings.mcp_servers.subheading')} srHeading={__('settings.mcp_servers.title')}>
            <div className="space-y-10">
                {mcpUrl && (
                    <Input label={__('settings.mcp_servers.mcp_server_url')} value={mcpUrl} readOnly copyable description={__('settings.mcp_servers.add_this_url_to_an')} data-test="mcp-server-url" />
                )}

                <div className="space-y-3">
                    <Heading>{__('settings.mcp_servers.connected_apps')}</Heading>
                    {apps.length ? (
                        apps.map((app) => (
                            <div key={app.clientId} className="flex items-center justify-between gap-4" data-test="connected-app">
                                <div>
                                    <Text className="font-medium text-zinc-800 dark:text-white">{app.name}</Text>
                                    {app.access && (
                                        <Text className="text-sm" data-test="connected-app-access">
                                            {app.access}
                                        </Text>
                                    )}
                                    <Text className="text-xs">{__('settings.mcp_servers.connected_ago', { ago: app.connected ?? '' })}</Text>
                                </div>
                                <Button size="sm" variant="ghost" icon="x-mark" aria-label={__('settings.mcp_servers.disconnect')} onClick={() => disconnect(app)} />
                            </div>
                        ))
                    ) : (
                        <Text>{__('settings.mcp_servers.no_connected_apps')}</Text>
                    )}
                </div>
            </div>
        </SettingsLayout>
    );
}
