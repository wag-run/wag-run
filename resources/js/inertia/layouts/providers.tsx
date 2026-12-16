import type { ReactNode } from 'react';
import { ConfirmProvider } from '@/components/confirm';
import { FlashToasts } from '@/components/flash-toasts';
import { TooltipProvider } from '@/components/ui/tooltip';

/** What every layout puts around its page: tooltips, the confirm dialog and toasts. */
export function Providers({ children }: { children: ReactNode }) {
    return (
        <TooltipProvider>
            <ConfirmProvider>
                {children}
                <FlashToasts />
            </ConfirmProvider>
        </TooltipProvider>
    );
}
