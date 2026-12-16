import { Link } from '@inertiajs/react';
import { Icon } from '@/components/icon';
import { Button } from '@/components/ui/button';
import { Heading } from '@/components/ui/heading';
import { Text } from '@/components/ui/text';
import { useTrans } from '@/lib/i18n';

type Props = {
    /** Where an org admin creates the first workspace; null for everyone else. */
    createWorkspaceUrl: string | null;
};

/** Shown only to someone with no workspace to open; everyone else is sent on to theirs. */
export default function Dashboard({ createWorkspaceUrl }: Props) {
    const __ = useTrans();

    return (
        <div className="mx-auto flex max-w-xl flex-col items-center gap-4 py-24 text-center">
            <Icon name="squares-2x2" className="size-10 text-zinc-400" />
            <Heading size="lg">{__('dashboard.no_workspaces_yet')}</Heading>

            {createWorkspaceUrl ? (
                <>
                    <Text>{__('dashboard.create_a_workspace_to_start')}</Text>
                    <Button variant="primary" nativeButton={false} render={<Link href={createWorkspaceUrl} />}>
                        {__('dashboard.create_a_workspace')}
                    </Button>
                </>
            ) : (
                <Text>{__('dashboard.you_don_t_have_access')}</Text>
            )}
        </div>
    );
}
