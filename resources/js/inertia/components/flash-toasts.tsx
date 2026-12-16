import { router } from '@inertiajs/react';
import { useEffect } from 'react';
import { toast } from 'sonner';
import { Toaster } from '@/components/ui/sonner';

/**
 * flux:toast for Inertia pages: shows the session's 'toast' and 'error'
 * flashes after each visit, through shadcn's Sonner toaster.
 */
export function FlashToasts() {
    useEffect(() => router.on('success', (event) => {
        const flash = (event.detail.page.props.flash ?? {}) as { toast?: string; error?: string };

        if (flash.toast) {
            toast.success(flash.toast);
        }

        if (flash.error) {
            toast.error(flash.error);
        }
    }), []);

    return <Toaster />;
}
