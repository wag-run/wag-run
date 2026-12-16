import type { ReactNode } from 'react';
import { Providers } from '@/layouts/providers';
import { useBodyClass } from '@/layouts/use-body-class';
import { Sidebar, SidebarProvider, SidebarToggle, UserMenu } from '@/layouts/sidebar';

/**
 * The signed-in app: the sidebar beside the page, and on small screens a
 * header with the sidebar's toggle and the account menu. As Flux laid it
 * out (layouts/app/sidebar.blade.php with flux:main), so pages keep their
 * p-6 lg:p-8 padding; full-height pages such as the editor cancel it with
 * -m-6 lg:-m-8, as they did. It's a persistent layout: the sidebar stays
 * mounted, with its scroll and open menus, as people move between pages.
 */
export default function AppLayout({ children }: { children: ReactNode }) {
    useBodyClass('min-h-screen bg-white dark:bg-zinc-800');

    return (
        <Providers>
            <SidebarProvider>
                <div className="wag-app-shell min-h-screen">
                    <Sidebar />
                    <header className="z-10 flex min-h-14 items-center px-6 [grid-area:header] lg:hidden lg:px-8" data-flux-header="">
                        <SidebarToggle />
                        <div className="flex-1" />
                        <UserMenu mobile />
                    </header>
                    <main className="p-6 [grid-area:main] lg:p-8" data-flux-main="">
                        {children}
                    </main>
                </div>
            </SidebarProvider>
        </Providers>
    );
}
