import type { ReactNode } from 'react';
import { ExclamationTriangleIcon } from '@heroicons/react/20/solid';
import { cn } from '@/lib/utils';

/*
 * The parts of a Flux field the code widgets are framed in: flux:field,
 * flux:label, flux:description and flux:error, with Flux's own classes, so
 * the spacing between them matches the Livewire pages exactly. Internal to
 * the code widgets.
 */

export function FluxField({ className, children }: { className?: string; children: ReactNode }) {
    return (
        <div
            data-flux-field
            className={cn(
                'block min-w-0',
                '*:data-flux-label:mb-3 [&>[data-flux-label]:has(+[data-flux-description])]:mb-2',
                '[&>[data-flux-label]+[data-flux-description]]:mt-0 [&>[data-flux-label]+[data-flux-description]]:mb-3 [&>[data-flux-description]:first-child:has(+*)]:mb-3 [&>*:not([data-flux-label])+[data-flux-description]]:mt-3',
                className,
            )}
        >
            {children}
        </div>
    );
}

export function FluxLabel({ children, htmlFor, onClick }: { children: ReactNode; htmlFor?: string; onClick?: () => void }) {
    return (
        <label data-flux-label htmlFor={htmlFor} onClick={onClick} className="inline-flex items-center text-sm font-medium text-zinc-800 dark:text-white">
            {children}
        </label>
    );
}

export function FluxDescription({ children }: { children: ReactNode }) {
    return (
        <div data-flux-description className="text-sm text-zinc-500 dark:text-white/60">
            {children}
        </div>
    );
}

export function FluxError({ message }: { message?: string | null }) {
    return (
        <div role="alert" aria-live="polite" aria-atomic="true" data-flux-error className={cn('mt-3 text-sm font-medium text-red-500 dark:text-red-400', ! message && 'hidden')}>
            {message ? (
                <>
                    <ExclamationTriangleIcon className="inline size-5" aria-hidden="true" /> {message}
                </>
            ) : null}
        </div>
    );
}

/**
 * flux:input's classes (the outline variant), at its default or sm size.
 */
export function fluxInputClasses(size?: 'sm' | null): string {
    return cn(
        'block w-full appearance-none border ps-3 pe-3 disabled:shadow-none dark:shadow-none',
        size === 'sm' ? 'h-8 rounded-md py-1.5 text-sm leading-[1.125rem]' : 'h-10 rounded-lg py-2 text-base leading-[1.375rem] sm:text-sm',
        'bg-white dark:bg-white/10 dark:disabled:bg-white/[7%]',
        'text-zinc-700 placeholder-zinc-400 disabled:text-zinc-500 disabled:placeholder-zinc-400/70 dark:text-zinc-300 dark:placeholder-zinc-400 dark:disabled:text-zinc-400 dark:disabled:placeholder-zinc-500',
        'border-zinc-200 border-b-zinc-300/80 shadow-xs disabled:border-b-zinc-200 dark:border-white/10 dark:disabled:border-white/5',
        'data-invalid:border-red-500 data-invalid:shadow-none dark:data-invalid:border-red-500',
    );
}

/**
 * flux:textarea's classes.
 */
export const fluxTextareaClasses = cn(
    'block w-full resize-y rounded-lg border p-3 shadow-xs disabled:shadow-none',
    'bg-white dark:bg-white/10 dark:disabled:bg-white/[7%]',
    'text-base text-zinc-700 placeholder-zinc-400 disabled:text-zinc-500 disabled:placeholder-zinc-400/70 sm:text-sm dark:text-zinc-300 dark:placeholder-zinc-400 dark:disabled:text-zinc-400 dark:disabled:placeholder-zinc-500',
    'border-zinc-200 border-b-zinc-300/80 dark:border-white/10',
    'data-invalid:border-red-500 data-invalid:shadow-none dark:data-invalid:border-red-500',
);

/**
 * flux:select's classes (the native variant; flux.css draws its chevron
 * from the data-flux-select-native attribute).
 */
export function fluxSelectClasses(invalid = false): string {
    return cn(
        'block w-full appearance-none ps-3 pe-10',
        'h-10 rounded-lg py-2 text-base leading-[1.375rem] sm:text-sm',
        'border shadow-xs disabled:shadow-none',
        'bg-white dark:bg-white/10 dark:disabled:bg-white/[7%]',
        'text-zinc-700 disabled:text-zinc-500 dark:text-zinc-300 dark:disabled:text-zinc-400',
        'dark:[&_option]:bg-zinc-700 dark:[&_option]:text-white',
        invalid ? 'border-red-500' : 'border-zinc-200 border-b-zinc-300/80 dark:border-white/10',
    );
}
