import { router, usePage } from '@inertiajs/react';
import { useEffect } from 'react';
import { toast } from 'sonner';
import { Toaster } from '@/components/ui/sonner';
import type { FlashToast } from '@/types';

/**
 * flux:toast for React pages. The server flashes a toast the way it called
 * Flux::toast(), as Inertia flash data:
 *
 *     Inertia::flash('toast', ['text' => __('…'), 'variant' => 'success']);
 *
 * Flash data isn't kept in the browser's history, so a toast never shows
 * again when people go back to the page.
 */
export function FlashToasts() {
    const { flash } = usePage();

    // The first page's flash, which arrives with the HTML rather than a visit.
    useEffect(() => show((flash as { toast?: FlashToast } | undefined)?.toast), []); // eslint-disable-line react-hooks/exhaustive-deps

    useEffect(() => router.on('flash', (event) => show((event.detail.flash as { toast?: FlashToast }).toast)), []);

    return <Toaster />;
}

function show(flashed: FlashToast | undefined): void {
    if (!flashed) {
        return;
    }

    const options = flashed.heading ? { description: flashed.text } : undefined;
    const text = flashed.heading ?? flashed.text;

    switch (flashed.variant) {
        case 'success':
            toast.success(text, options);
            break;
        case 'warning':
            toast.warning(text, options);
            break;
        case 'danger':
            toast.error(text, options);
            break;
        default:
            toast(text, options);
    }
}
