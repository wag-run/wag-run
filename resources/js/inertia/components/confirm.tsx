import { createContext, useCallback, useContext, useRef, useState, type ReactNode } from 'react';
import {
    AlertDialog,
    AlertDialogAction,
    AlertDialogCancel,
    AlertDialogContent,
    AlertDialogDescription,
    AlertDialogFooter,
    AlertDialogHeader,
    AlertDialogTitle,
} from '@/components/ui/alert-dialog';
import { useTrans } from '@/lib/i18n';

type ConfirmOptions = { title?: string; message?: string; confirm?: string; danger?: boolean };

const ConfirmContext = createContext<(options: ConfirmOptions) => Promise<boolean>>(async () => false);

/**
 * The app's one confirmation dialog, as partials/confirm-dialog is for
 * Livewire, on shadcn's AlertDialog: confirm({ title, message, confirm,
 * danger }) resolves to true when the person confirms. Danger is the
 * default. Never the browser's confirm().
 */
export function ConfirmProvider({ children }: { children: ReactNode }) {
    const [options, setOptions] = useState<ConfirmOptions | null>(null);
    const settle = useRef<(ok: boolean) => void>(() => {});
    const __ = useTrans();

    const confirm = useCallback((next: ConfirmOptions) => {
        setOptions({ danger: true, ...next });

        return new Promise<boolean>((resolve) => {
            settle.current = resolve;
        });
    }, []);

    const close = (ok: boolean) => {
        settle.current(ok);
        setOptions(null);
    };

    return (
        <ConfirmContext.Provider value={confirm}>
            {children}
            <AlertDialog open={options !== null} onOpenChange={(open) => !open && close(false)}>
                <AlertDialogContent data-test="confirm-dialog">
                    <AlertDialogHeader>
                        <AlertDialogTitle>{options?.title || __('common.are_you_sure')}</AlertDialogTitle>
                        {options?.message && <AlertDialogDescription>{options.message}</AlertDialogDescription>}
                    </AlertDialogHeader>
                    <AlertDialogFooter>
                        <AlertDialogCancel>{__('common.cancel')}</AlertDialogCancel>
                        <AlertDialogAction variant={options?.danger ? 'destructive' : 'default'} onClick={() => close(true)}>
                            {options?.confirm || __('common.confirm')}
                        </AlertDialogAction>
                    </AlertDialogFooter>
                </AlertDialogContent>
            </AlertDialog>
        </ConfirmContext.Provider>
    );
}

export function useConfirm() {
    return useContext(ConfirmContext);
}
