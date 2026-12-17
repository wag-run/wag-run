import { usePage } from '@inertiajs/react';
import type { ReactNode } from 'react';
import { AppLogoWordmark } from '@/components/app-logo';
import { Providers } from '@/layouts/providers';
import { useBodyClass } from '@/layouts/use-body-class';
import type { SharedProps } from '@/types';

/** The error pages' frame, as layouts/error.blade.php drew it: the wordmark top left, the page centred. */
export default function ErrorLayout({ children }: { children: ReactNode }) {
    const { appUrls: urls, dashboardUrl } = usePage<SharedProps & { dashboardUrl?: string }>().props;

    useBodyClass('min-h-screen bg-zinc-50 antialiased dark:bg-zinc-900');

    return (
        <Providers>
            <div className="flex min-h-svh flex-col">
                <header className="flex h-20 shrink-0 items-center px-6 md:px-10">
                    <a href={urls?.home ?? dashboardUrl}>
                        <AppLogoWordmark className="h-8 w-auto text-black dark:text-white" />
                    </a>
                </header>
                <main className="flex flex-1 flex-col items-center justify-center gap-6 px-6 pb-20 text-center">{children}</main>
            </div>
        </Providers>
    );
}
