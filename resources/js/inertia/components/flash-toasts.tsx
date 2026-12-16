import { router } from '@inertiajs/react';
import { useEffect } from 'react';
import { showToast, Toaster, type ToastOptions } from '@/components/ui/sonner';

type FlashToast = string | ToastOptions;

/**
 * flux:toast.group for Inertia pages: after each visit, shows the session's
 * 'toast' flash ({ text, heading?, variant? }, as Flux::toast() takes, or
 * plain text) and its 'error' flash as a danger toast.
 */
export function FlashToasts() {
    useEffect(() => router.on('success', (event) => {
        const flash = (event.detail.page.props.flash ?? {}) as { toast?: FlashToast | null; error?: string | null };

        if (typeof flash.toast === 'string' && flash.toast !== '') {
            showToast({ text: flash.toast, variant: 'success' });
        } else if (flash.toast && typeof flash.toast === 'object' && flash.toast.text) {
            showToast(flash.toast);
        }

        if (flash.error) {
            showToast({ text: flash.error, variant: 'danger' });
        }
    }), []);

    return <Toaster />;
}
