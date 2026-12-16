import { useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';
import { Button } from '@/components/ui/button';
import { Heading } from '@/components/ui/heading';
import { Input } from '@/components/ui/input';
import { Switch } from '@/components/ui/switch';
import { AdminLayout } from '@/layouts/admin-layout';
import { useTrans } from '@/lib/i18n';

type Settings = {
    name: string;
    keepForever: boolean;
    defaultRetentionDays: number | string;
    allowAccountDeletion: boolean;
    firstWorkspaces: boolean;
    emailAnswerLinks: boolean;
    maxChainDepth: number | string;
    maxRunsPerMinute: number | string;
};

type Props = { settings: Settings; answerLinkDays: number; updateUrl: string };

export default function AdminSettings({ settings, answerLinkDays, updateUrl }: Props) {
    const __ = useTrans();
    const form = useForm<Settings>(settings);

    const save = (event: FormEvent) => {
        event.preventDefault();
        form.put(updateUrl, { preserveScroll: true });
    };

    return (
        <AdminLayout heading={__('admin.settings.title')} subheading={__('admin.settings.organization_wide_settings_workspaces_and')}>
            <form onSubmit={save} className="max-w-2xl space-y-10">
                <Input value={form.data.name} onChange={(event) => form.setData('name', event.target.value)} label={__('admin.settings.organization_name')} error={form.errors.name} required />

                <div className="space-y-3">
                    <Heading>{__('admin.settings.accounts')}</Heading>
                    <Switch
                        checked={form.data.allowAccountDeletion}
                        onCheckedChange={(checked) => form.setData('allowAccountDeletion', checked)}
                        label={__('admin.settings.let_people_delete_their_accounts')}
                        description={__('admin.settings.when_off_the_delete_account')}
                        data-test="allow-account-deletion"
                    />
                    <Switch
                        checked={form.data.firstWorkspaces}
                        onCheckedChange={(checked) => form.setData('firstWorkspaces', checked)}
                        label={__('admin.settings.give_new_people_their_own')}
                        description={__('admin.settings.someone_who_signs_in_for')}
                        data-test="first-workspaces"
                    />
                </div>

                <div className="space-y-3">
                    <Heading>{__('admin.settings.approvals_and_tasks')}</Heading>
                    <Switch
                        checked={form.data.emailAnswerLinks}
                        onCheckedChange={(checked) => form.setData('emailAnswerLinks', checked)}
                        label={__('admin.settings.let_people_answer_from_the_email')}
                        description={__('admin.settings.the_buttons_in_approval_and_task', { days: answerLinkDays })}
                        data-test="email-answer-links"
                    />
                </div>

                <div className="space-y-3">
                    <Heading>{__('admin.settings.default_run_log_retention')}</Heading>
                    <Switch checked={form.data.keepForever} onCheckedChange={(checked) => form.setData('keepForever', checked)} label={__('admin.settings.keep_run_logs_forever')} />
                    {! form.data.keepForever && (
                        <Input
                            value={form.data.defaultRetentionDays}
                            onChange={(event) => form.setData('defaultRetentionDays', event.target.value)}
                            type="number"
                            min={1}
                            max={3650}
                            label={__('common.keep_logs_for_days')}
                            error={form.errors.defaultRetentionDays}
                            className="max-w-48"
                        />
                    )}
                </div>

                <div className="space-y-3">
                    <Heading>{__('admin.settings.workflow_chains')}</Heading>
                    <Input
                        value={form.data.maxChainDepth}
                        onChange={(event) => form.setData('maxChainDepth', event.target.value)}
                        type="number"
                        min={1}
                        max={100}
                        label={__('admin.settings.maximum_chain_depth')}
                        description={__('admin.settings.how_many_runs_deep_a')}
                        error={form.errors.maxChainDepth}
                        className="max-w-48"
                        data-test="max-chain-depth"
                    />
                    <Input
                        value={form.data.maxRunsPerMinute}
                        onChange={(event) => form.setData('maxRunsPerMinute', event.target.value)}
                        type="number"
                        min={1}
                        max={10000}
                        label={__('common.maximum_runs_per_minute')}
                        description={__('admin.settings.how_many_runs_one_workflow')}
                        error={form.errors.maxRunsPerMinute}
                        className="max-w-48"
                        data-test="max-runs-per-minute"
                    />
                </div>

                <Button type="submit" variant="primary" loading={form.processing}>
                    {__('common.save_settings')}
                </Button>
            </form>
        </AdminLayout>
    );
}
