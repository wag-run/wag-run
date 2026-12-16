import { Link, usePage } from '@inertiajs/react';
import type { ReactNode } from 'react';
import { AppLogoWordmark } from '@/components/app-logo';
import { Providers } from '@/layouts/providers';
import { useBodyClass } from '@/layouts/use-body-class';
import type { SharedProps } from '@/types';

/**
 * Sign-in, sign-up, password resets, invitations, forms and the other pages
 * people reach from outside the app: the brand's navy with the film grain,
 * and the page on a card (white, or the marketing site's navy window in dark
 * mode), as layouts/auth/simple.blade.php drew it.
 */
export default function AuthLayout({ children }: { children: ReactNode }) {
    const { appUrls: urls } = usePage<SharedProps>().props;

    useBodyClass('wag-brand-backdrop wag-noise min-h-screen antialiased');

    return (
        <Providers>
            <div className="flex min-h-svh flex-col items-center justify-center gap-6 p-6 md:p-10">
                <div className="flex w-full max-w-md flex-col gap-6">
                    <Link href={urls.home} className="flex flex-col items-center gap-2 font-medium">
                        <AppLogoWordmark className="h-12 w-auto text-white" />
                    </Link>
                    <div className="wag-brand-card flex flex-col gap-6 rounded-xl border px-6 py-8 shadow-lg sm:px-10">{children}</div>
                </div>
            </div>
        </Providers>
    );
}
