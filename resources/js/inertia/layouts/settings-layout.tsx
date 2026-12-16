import { Link, usePage } from '@inertiajs/react';
import type { ReactNode } from 'react';
import { Heading, Subheading } from '@/components/ui/heading';
import { Navlist, NavlistItem } from '@/components/ui/navbar';
import { Separator } from '@/components/ui/separator';
import { useTrans } from '@/lib/i18n';

export type SettingsLink = { label: string; url: string; current: boolean };

/**
 * The Preferences pages' frame inside the app shell, as partials/settings-heading
 * and pages/settings/layout.blade.php drew it: the page title, the side menu
 * the controller gives (settingsLinks), and the section's heading over a
 * max-w-lg column.
 */
export function SettingsLayout({ heading, subheading, srHeading, children }: { heading: string; subheading: string; srHeading: string; children: ReactNode }) {
    const __ = useTrans();
    const { settingsLinks } = usePage<{ settingsLinks: SettingsLink[] }>().props;

    return (
        <section className="w-full">
            <div className="relative mb-6 w-full">
                <Heading size="xl" level={1}>
                    {__('navigation.preferences')}
                </Heading>
                <Subheading size="lg" className="mb-6">
                    {__('ui.manage_your_profile_and_account')}
                </Subheading>
                <Separator variant="subtle" />
            </div>

            <Heading level={2} className="sr-only">
                {srHeading}
            </Heading>

            <div className="flex items-start max-md:flex-col">
                <div className="me-10 w-full pb-4 md:w-[220px]">
                    <Navlist aria-label={__('navigation.preferences')}>
                        {settingsLinks.map((link) => (
                            <NavlistItem key={link.url} current={link.current} render={<Link href={link.url} />}>
                                {link.label}
                            </NavlistItem>
                        ))}
                    </Navlist>
                </div>

                <Separator className="md:hidden" />

                <div className="flex-1 self-stretch max-md:pt-6">
                    <Heading>{heading}</Heading>
                    <Subheading>{subheading}</Subheading>

                    <div className="mt-5 w-full max-w-lg">{children}</div>
                </div>
            </div>
        </section>
    );
}
