import { Link } from '@inertiajs/react';
import type { ReactNode } from 'react';
import { PageHeading } from '@/components/page-heading';
import { Heading, Subheading } from '@/components/ui/heading';
import { Navbar, NavbarItem } from '@/components/ui/navbar';
import { useTrans } from '@/lib/i18n';

export type WorkspaceSettingsFrame = {
    workspaceName: string;
    tabs: { label: string; url: string; current: boolean }[];
};

type Props = {
    frame: WorkspaceSettingsFrame;
    heading?: string;
    subheading?: string | null;
    children: ReactNode;
};

/**
 * A workspace's Settings pages, drawn as Org settings draws its own: the page
 * title, the row of tabs the controller gives (settingsFrame.tabs), then the
 * tab's heading, when it has one, and its content.
 */
export function WorkspaceSettingsLayout({ frame, heading, subheading, children }: Props) {
    const __ = useTrans();

    return (
        <section className="w-full">
            <PageHeading heading={__('workspaces.settings.workspace_settings')} subheading={frame.workspaceName} />

            <div className="mb-8 border-b border-zinc-200 dark:border-zinc-700">
                <Navbar scrollable className="-mb-px [scrollbar-width:none]" aria-label={__('workspaces.settings.workspace_settings')} data-test="workspace-settings-tabs">
                    {frame.tabs.map((tab) => (
                        <NavbarItem key={tab.url} current={tab.current} render={<Link href={tab.url} />}>
                            {tab.label}
                        </NavbarItem>
                    ))}
                </Navbar>
            </div>

            {heading && (
                <div className="mb-6">
                    <Heading size="lg" level={2}>
                        {heading}
                    </Heading>
                    {subheading && <Subheading>{subheading}</Subheading>}
                </div>
            )}

            {children}
        </section>
    );
}
