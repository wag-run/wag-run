import { Link, usePage } from '@inertiajs/react';
import type { ReactNode } from 'react';
import { PageHeading } from '@/components/page-heading';
import { Heading, Subheading } from '@/components/ui/heading';
import { Navbar, NavbarItem } from '@/components/ui/navbar';
import { Spacer } from '@/components/ui/spacer';
import { useTrans } from '@/lib/i18n';

export type OrgSettingsTab = { label: string; url: string; current: boolean };

export type OrgSettings = { tabs: OrgSettingsTab[]; auditUrl: string };

type Props = {
    heading: string;
    subheading?: string | null;
    /** A link back above the heading, as the layout's back slot. */
    back?: ReactNode;
    /** Beside the heading, as the badge slot. */
    badge?: ReactNode;
    /** Under the heading in place of the subheading, as the details slot. */
    details?: ReactNode;
    actions?: ReactNode;
    children: ReactNode;
};

/**
 * The Org settings pages' frame inside the app shell, as
 * pages/admin/layout.blade.php drew it: the page title, the row of tabs the
 * controller gives (orgSettings.tabs) with the audit log link at its end,
 * and the section's heading with its actions.
 */
export function AdminLayout({ heading, subheading, back, badge, details, actions, children }: Props) {
    const __ = useTrans();
    const { orgSettings } = usePage<{ orgSettings: OrgSettings }>().props;

    return (
        <section className="w-full">
            <PageHeading heading={__('navigation.org_settings')} subheading={__('admin.layout.workspaces_users_sign_in_and')} />

            <div className="mb-8 border-b border-zinc-200 dark:border-zinc-700">
                <Navbar scrollable className="-mb-px [scrollbar-width:none]" aria-label={__('navigation.org_settings')} data-test="org-settings-tabs">
                    {orgSettings.tabs.map((tab) => (
                        <NavbarItem key={tab.url} current={tab.current} render={<Link href={tab.url} />}>
                            {tab.label}
                        </NavbarItem>
                    ))}

                    <Spacer />

                    <NavbarItem iconTrailing="arrow-up-right" render={<Link href={orgSettings.auditUrl} />}>
                        {__('common.audit_log')}
                    </NavbarItem>
                </Navbar>
            </div>

            {back && <div className="mb-2 text-sm">{back}</div>}

            <div className="mb-6 flex flex-wrap items-start justify-between gap-4">
                <div>
                    <div className="flex flex-wrap items-center gap-2">
                        <Heading size="lg" level={2}>
                            {heading}
                        </Heading>
                        {badge}
                    </div>
                    {details ? <div className="mt-1">{details}</div> : subheading ? <Subheading>{subheading}</Subheading> : null}
                </div>

                {actions && <div className="flex items-center gap-2">{actions}</div>}
            </div>

            {children}
        </section>
    );
}
