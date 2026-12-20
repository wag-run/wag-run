import { Link, useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';
import { AuthHeader } from '@/components/auth-header';
import { Button } from '@/components/ui/button';
import { Select, SelectOption } from '@/components/ui/select';
import { useTrans } from '@/lib/i18n';

type Props = {
    /** The workflow the link holds, or null once the link has expired or been used. */
    workflowName: string | null;
    workspaces: { id: string; name: string }[];
    urls: { install?: string; dashboard: string };
};

/** An install link: pick the workspace to install the workflow it holds in. */
export default function WorkflowInstall({ workflowName, workspaces, urls }: Props) {
    const __ = useTrans();
    const form = useForm({ workspaceId: workspaces[0]?.id ?? '' });
    const onlyWorkspace = workspaces.length === 1 ? workspaces[0] : null;

    const submit = (event: FormEvent) => {
        event.preventDefault();

        if (urls.install) {
            form.post(urls.install);
        }
    };

    if (!workflowName) {
        return (
            <div className="flex flex-col gap-6">
                <AuthHeader title={__('workflows.install.install_link_unavailable')} description={__('workflows.install.this_install_link_has_expired')} />
                <Button variant="primary" nativeButton={false} render={<Link href={urls.dashboard} />}>
                    {__('workflows.install.go_to_dashboard')}
                </Button>
            </div>
        );
    }

    return (
        <div className="flex flex-col gap-6">
            <AuthHeader
                title={__('workflows.install.install_name', { name: workflowName })}
                description={onlyWorkspace
                    ? __('workflows.install.it_is_installed_in_workspace', { workspace: onlyWorkspace.name })
                    : __('workflows.install.choose_a_workspace_for_it')}
            />

            <form onSubmit={submit} className="flex flex-col gap-6">
                {!onlyWorkspace && <Select
                    value={form.data.workspaceId}
                    onChange={(event) => form.setData('workspaceId', event.target.value)}
                    error={form.errors.workspaceId}
                    label={__('common.workspace')}
                    data-test="install-workspace"
                >
                    {workspaces.map((workspace) => (
                        <SelectOption key={workspace.id} value={workspace.id}>
                            {workspace.name}
                        </SelectOption>
                    ))}
                </Select>}

                <div className="flex flex-col gap-2">
                    <Button type="submit" variant="primary" loading={form.processing} data-test="install-button">
                        {__('workflows.install.install')}
                    </Button>
                    <Button variant="ghost" nativeButton={false} render={<Link href={urls.dashboard} />}>
                        {__('common.cancel')}
                    </Button>
                </div>
            </form>
        </div>
    );
}
