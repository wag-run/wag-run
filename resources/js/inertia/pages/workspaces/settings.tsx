import { useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';
import { Button } from '@/components/ui/button';
import { FieldError } from '@/components/ui/field';
import { Heading } from '@/components/ui/heading';
import { Input } from '@/components/ui/input';
import { Switch } from '@/components/ui/switch';
import { Text } from '@/components/ui/text';
import { Textarea } from '@/components/ui/textarea';
import { WorkspaceSettingsLayout, type WorkspaceSettingsFrame } from '@/layouts/workspace-settings-layout';
import { useTrans } from '@/lib/i18n';

type Props = {
    settingsFrame: WorkspaceSettingsFrame;
    customRetention: boolean;
    retentionDays: number | null;
    organizationDefaultDays: number | null;
    allowlist: string;
    canAllowInternalAddresses: boolean;
    updateUrl: string;
};

export default function WorkspaceSettings({ settingsFrame, customRetention, retentionDays, organizationDefaultDays, allowlist, canAllowInternalAddresses, updateUrl }: Props) {
    const __ = useTrans();
    const form = useForm({ customRetention, retentionDays: retentionDays === null ? '' : String(retentionDays), allowlist });

    const save = (event: FormEvent) => {
        event.preventDefault();
        form.put(updateUrl, {
            preserveScroll: true,
            // The allowlist comes back normalized.
            onSuccess: (page) => form.setData('allowlist', (page.props as unknown as Props).allowlist),
        });
    };

    return (
        <WorkspaceSettingsLayout frame={settingsFrame}>

            <form onSubmit={save} className="max-w-2xl space-y-10">
                <div className="space-y-4">
                    <Heading>{__('workspaces.settings.run_log_retention')}</Heading>
                    <Text>{__('workspaces.settings.how_long_run_logs_are')}</Text>

                    <Switch
                        checked={form.data.customRetention}
                        onCheckedChange={(checked) => form.setData('customRetention', checked)}
                        label={__('workspaces.settings.use_a_workspace_specific_retention')}
                    />

                    {form.data.customRetention ? (
                        <Input
                            value={form.data.retentionDays}
                            onChange={(event) => form.setData('retentionDays', event.target.value)}
                            type="number"
                            min={1}
                            max={3650}
                            label={__('common.keep_logs_for_days')}
                            error={form.errors.retentionDays}
                            className="max-w-48"
                        />
                    ) : (
                        <Text className="text-sm">
                            {organizationDefaultDays
                                ? __('workspaces.settings.using_the_organization_default_days', { days: organizationDefaultDays })
                                : __('workspaces.settings.using_the_organization_default_keep')}
                        </Text>
                    )}
                </div>

                {canAllowInternalAddresses && <div className="space-y-4">
                    <Heading>{__('workspaces.settings.internal_address_allowlist')}</Heading>
                    <Text>{__('workspaces.settings.http_call_nodes_cannot_reach')}</Text>
                    <Textarea
                        value={form.data.allowlist}
                        onChange={(event) => form.setData('allowlist', event.target.value)}
                        rows={6}
                        className="font-mono"
                        placeholder={'10.0.0.0/8\n*.corp.internal\n192.168.1.20'}
                        invalid={!! form.errors.allowlist}
                    />
                    <FieldError message={form.errors.allowlist} />
                </div>}

                <Button type="submit" variant="primary" loading={form.processing}>{__('common.save_settings')}</Button>
            </form>
        </WorkspaceSettingsLayout>
    );
}
